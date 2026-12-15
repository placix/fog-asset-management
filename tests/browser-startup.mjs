import {execFile, spawn} from 'node:child_process';
import fs from 'node:fs/promises';
import path from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';

const LOOPBACK = '127.0.0.1';
const LOG_LIMIT = 16 * 1024;

export class StartupError extends Error {
    constructor(message, reason) {
        super(message);
        this.reason = reason;
    }
}

export function startProcess(executable, args, options = {}) {
    const child = spawn(executable, args, {
        ...options,
        detached: process.platform !== 'win32',
        windowsHide: true,
        stdio: ['ignore', 'pipe', 'pipe']
    });
    const state = {child, stdout: '', stderr: '', spawnError: null, exit: null};
    for (const stream of ['stdout', 'stderr']) {
        child[stream].setEncoding('utf8');
        child[stream].on('data', data => {
            state[stream] = (state[stream] + data).slice(-LOG_LIMIT);
        });
    }
    child.on('error', error => { state.spawnError = error.code || 'UNKNOWN'; });
    child.on('exit', (code, signal) => { state.exit = {code, signal}; });
    state.closed = new Promise(resolve => child.once('close', resolve));
    return state;
}

// Logs are captured in memory. Publish only predefined categories and process status.
export function processDiagnostics(state) {
    if (!state) return null;
    return {
        spawnError: state.spawnError,
        exit: state.exit,
        output: Object.fromEntries(['stdout', 'stderr'].map(stream => {
            const output = state[stream];
            const categories = [];
            if (/sandbox|user namespace|apparmor/i.test(output)) categories.push('sandbox or namespace');
            if (/processsingleton|profile in use|user.data.dir.*in use/i.test(output)) categories.push('profile lock');
            if (/out of memory|no space left|resource temporarily unavailable|too many open files/i.test(output)) categories.push('resource limit');
            if (/error while loading shared libraries|library not loaded|failed to load.*dll/i.test(output)) categories.push('shared library');
            if (/address already in use|failed to bind/i.test(output)) categories.push('bind failure');
            if (/devtools listening/i.test(output)) categories.push('DevTools listener announced');
            if (/fatal|crash|segmentation fault/i.test(output)) categories.push('fatal or crash');
            return [stream, {captured: output.length > 0, categories}];
        }))
    };
}

async function waitFor(state, label, timeoutMs, probe) {
    const started = performance.now();
    const remaining = () => Math.max(0, timeoutMs - (performance.now() - started));
    let reason = 'no readiness signal';
    while (remaining() > 0) {
        if (state.spawnError) throw new StartupError(label + ' spawn failed (' + state.spawnError + ')', 'spawn failed');
        if (state.exit) {
            throw new StartupError(label + ' exited before readiness (code=' + state.exit.code + ', signal=' + state.exit.signal + ')', 'process exited');
        }
        const result = await probe(Math.max(1, Math.min(1000, Math.ceil(remaining()))));
        if (typeof result !== 'string') return result;
        // An almost-expired final probe can fail before reaching the previously observed stage.
        if (remaining() > 0 || reason === 'no readiness signal') reason = result;
        await delay(Math.min(100, remaining()));
    }
    throw new StartupError(label + ' was not ready after ' + timeoutMs + ' ms (' + reason + ')', reason);
}

async function readJson(url, timeoutMs) {
    const response = await fetch(url, {redirect: 'error', signal: AbortSignal.timeout(timeoutMs)});
    if (!response.ok) throw Error('HTTP probe failed');
    return await response.json();
}

export function waitForFixture(state, timeoutMs = 15000) {
    return waitFor(state, 'PHP fixture', timeoutMs, async probeMs => {
        const match = /Development Server \(http:\/\/127\.0\.0\.1:(\d{1,5})\) started/.exec(state.stderr);
        if (!match || Number(match[1]) < 1 || Number(match[1]) > 65535) return 'no bound loopback port';
        const origin = 'http://' + LOOPBACK + ':' + Number(match[1]);
        try {
            const fixture = await readJson(origin + '/fixture-state', probeMs);
            return Number.isInteger(fixture.revision) && Number.isInteger(fixture.audit)
                ? {origin} : 'unexpected fixture state';
        } catch {
            return 'fixture endpoint unavailable';
        }
    });
}

function connect(url, timeoutMs) {
    return new Promise((resolve, reject) => {
        const socket = new WebSocket(url);
        const timer = setTimeout(() => {
            socket.close();
            reject(Error('DevTools WebSocket timeout'));
        }, timeoutMs);
        socket.addEventListener('open', () => {
            clearTimeout(timer);
            resolve(socket);
        }, {once: true});
        socket.addEventListener('error', () => {
            clearTimeout(timer);
            socket.close();
            reject(Error('DevTools WebSocket failed'));
        }, {once: true});
    });
}

export function waitForDevTools(state, profile, timeoutMs = 45000) {
    return waitFor(state, 'Chrome', timeoutMs, async probeMs => {
        let content;
        try {
            content = await fs.readFile(path.join(profile, 'DevToolsActivePort'), 'utf8');
        } catch (error) {
            if (error.code !== 'ENOENT') throw new StartupError('Could not read the Chrome port file (' + error.code + ')', 'port file read failed');
            return 'missing DevToolsActivePort';
        }
        const [port, browserPath, ...extra] = content.trim().split(/\r?\n/);
        if (!/^\d{1,5}$/.test(port) || Number(port) < 1 || Number(port) > 65535 ||
            !/^\/devtools\/browser\/[a-z0-9-]+$/i.test(browserPath) || extra.length) {
            return 'invalid DevToolsActivePort';
        }

        const address = LOOPBACK + ':' + Number(port);
        const endpoint = 'http://' + address;
        const socketBase = 'ws://' + address;
        const deadline = performance.now() + probeMs;
        const timeLeft = () => Math.max(1, Math.ceil(deadline - performance.now()));
        let version, pages;
        try {
            version = await readJson(endpoint + '/json/version', timeLeft());
            if (version.webSocketDebuggerUrl !== socketBase + browserPath) return 'unexpected DevTools browser endpoint';
            pages = await readJson(endpoint + '/json/list', timeLeft());
        } catch {
            return 'DevTools HTTP endpoint unavailable';
        }
        const page = Array.isArray(pages) && pages.find(item => item.type === 'page' &&
            typeof item.webSocketDebuggerUrl === 'string' &&
            item.webSocketDebuggerUrl.startsWith(socketBase + '/devtools/page/') &&
            /^\/devtools\/page\/[a-z0-9-]+$/i.test(item.webSocketDebuggerUrl.slice(socketBase.length)));
        if (!page) return 'no loopback DevTools page target';
        try {
            return {socket: await connect(page.webSocketDebuggerUrl, timeLeft())};
        } catch {
            return 'DevTools page WebSocket unavailable';
        }
    });
}

export async function stopProcess(state, graceMs = 0) {
    if (!state?.child.pid) return;
    if (graceMs) await Promise.race([state.closed, delay(graceMs, undefined, {ref: false})]);
    const pid = state.child.pid;
    if (process.platform === 'win32') {
        if (state.exit) return;
        // The process tree is the one created by this fixture.
        await new Promise(resolve => {
            execFile('taskkill.exe', ['/PID', String(pid), '/T', '/F'],
                {timeout: 3000, windowsHide: true}, resolve);
        });
        if (!state.exit) state.child.kill();
    } else {
        for (const signal of ['SIGTERM', 'SIGKILL']) {
            try {
                process.kill(-pid, signal);
            } catch (error) {
                if (error.code !== 'ESRCH') throw error;
                break;
            }
            await Promise.race([state.closed, delay(1000, undefined, {ref: false})]);
        }
    }
    await Promise.race([state.closed, delay(1000, undefined, {ref: false})]);
    if (!state.exit) throw Error('Fixture process did not exit after cleanup');
}
