import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import {startProcess, waitForDevTools, waitForFixture, stopProcess, processDiagnostics} from './browser-startup.mjs';

const fakeBrowser = String.raw`
const fs = require('node:fs');
const http = require('node:http');
const {createHash} = require('node:crypto');
const [profile, mode] = process.argv.slice(1);
const browserPath = '/devtools/browser/test-browser';
const pagePath = '/devtools/page/test-page';
if (mode === 'exit') {
    console.error('No usable sandbox! synthetic-private-marker');
    process.exitCode = 23;
} else {
    const server = http.createServer((request, response) => {
        if (mode === 'unavailable') {
            response.writeHead(503).end();
            return;
        }
        const address = 'ws://127.0.0.1:' + server.address().port;
        if (mode === 'fixture') response.end(JSON.stringify({revision: 0, audit: 0}));
        else if (request.url === '/json/version') response.end(JSON.stringify({webSocketDebuggerUrl:address+browserPath}));
        else if (request.url === '/json/list') response.end(JSON.stringify(mode === 'no-page' ? [] : [
            {type:'page',webSocketDebuggerUrl:address+pagePath}
        ]));
        else response.writeHead(404).end();
    });
    server.on('upgrade',(request,socket)=>{
        if(request.url!==pagePath||mode==='no-websocket'){
            socket.end('HTTP/1.1 403 Forbidden\r\nConnection: close\r\nContent-Length: 0\r\n\r\n');
            return;
        }
        const accept=createHash('sha1').update(request.headers['sec-websocket-key']+'258EAFA5-E914-47DA-95CA-C5AB0DC85B11').digest('base64');
        socket.write('HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: '+accept+'\r\n\r\n');
    });
    server.listen(0,'127.0.0.1',()=>{
        const port=server.address().port;
        if (mode === 'fixture') console.error('PHP Development Server (http://127.0.0.1:'+port+') started');
        else if (mode !== 'missing') setTimeout(()=>{
            fs.writeFileSync(profile+'/DevToolsActivePort',mode === 'invalid' ? 'invalid' : port+'\n'+browserPath+'\n');
            console.log('DevTools listening');
        },350);
    });
}
`;

async function launch(t, mode) {
    const temp = await fs.realpath(os.tmpdir());
    const profile = await fs.mkdtemp(path.join(temp, 'fog-startup-test-'));
    const processState = mode === 'spawn-error'
        ? startProcess(path.join(profile,'missing-browser'),[])
        : startProcess(process.execPath,['-e',fakeBrowser,profile,mode]);
    t.after(async ()=>{
        await stopProcess(processState);
        const resolved = await fs.realpath(profile);
        assert.equal(path.dirname(resolved),temp);
        assert.ok(path.basename(resolved).startsWith('fog-startup-test-'));
        await fs.rm(resolved,{recursive:true});
    });
    return {profile,processState};
}

test('waits for delayed DevTools and connects to the page WebSocket',async t=>{
    const {profile,processState}=await launch(t,'ready');
    const before=performance.now();
    const {socket}=await waitForDevTools(processState,profile,5000);
    socket.close();
    assert.ok(performance.now()-before>=300);
    assert.deepEqual(processDiagnostics(processState).output.stdout.categories,['DevTools listener announced']);
});

test('reports browser process exit and classifies stderr without exposing its content',async t=>{
    const {profile,processState}=await launch(t,'exit');
    await assert.rejects(waitForDevTools(processState,profile,5000),/exited before readiness \(code=23/);
    const diagnostics=processDiagnostics(processState);
    assert.deepEqual(diagnostics.output.stderr.categories,['sandbox or namespace']);
    assert.ok(!JSON.stringify(diagnostics).includes('synthetic-private-marker'));
});

for (const [mode, reason] of [
    ['missing',/missing DevToolsActivePort/],
    ['invalid',/invalid DevToolsActivePort/],
    ['unavailable',/DevTools HTTP endpoint unavailable/],
    ['no-page',/no loopback DevTools page target/],
    ['no-websocket',/DevTools page WebSocket unavailable/],
    ['spawn-error',/spawn failed \(ENOENT\)/],
]) {
    test('reports startup condition: '+mode,async t=>{
        const {profile,processState}=await launch(t,mode);
        await assert.rejects(waitForDevTools(processState,profile,1500),reason);
    });
}

test('waits for the loopback PHP fixture state rather than only the listen message',async t=>{
    const {processState}=await launch(t,'fixture');
    const {origin}=await waitForFixture(processState,5000);
    const response=await fetch(origin+'/fixture-state');
    assert.deepEqual(await response.json(),{revision:0,audit:0});
});
