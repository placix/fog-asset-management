import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import {StartupError, startProcess, waitForFixture, waitForDevTools, stopProcess, processDiagnostics} from './browser-startup.mjs';
import {readColumnMenu, menuTextContrast, observeTagDraws} from './browser-observations.mjs';
import {fileURLToPath} from 'node:url';
// Optional Node 22+ / Chrome fixture; synthetic loopback service only.
const project=path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const php=process.argv[2];
const chrome=process.argv[4];
if(!php||!process.argv[3]||!chrome)throw Error('Usage: node tests/browser.test.mjs /path/to/php /path/to/pinned/packages/web /path/to/chrome');
if(![php,chrome].every(file=>path.isAbsolute(file)&&fs.existsSync(file)))throw Error('PHP and Chrome must be existing absolute executable paths');
const reference=path.resolve(process.argv[3]);
const profileName=process.argv[5] ?? 'full';
if(!['full','startup','assets','tags','models','dropdown','responsive'].includes(profileName)) {
 throw Error('Browser profile must be full, startup, assets, tags, models, dropdown or responsive');
}
const diagnostics={profile:profileName};
let captureFailureEvidence;
const work=fs.mkdtempSync(path.join(os.tmpdir(),'fog-asset-browser-'));
fs.writeFileSync(path.join(work,'fixture.marker'),'synthetic browser fixture');
const phpOptions=process.platform==='win32'?['-d','extension_dir='+path.dirname(php)+'/ext','-d','extension=pdo_sqlite']:[];
const delay=ms=>new Promise(r=>setTimeout(r,ms));
let server, browser, ws, closeBrowser, failure;
let phase='PHP fixture startup';
const startupMs={};
const errors=[], cspErrors=[];
let cleanupPromise;
const cleanup=()=>cleanupPromise??=(async()=>{
 const graceful=ws?.readyState===WebSocket.OPEN && closeBrowser;
 if(graceful) {
   try{closeBrowser();}catch{} // The process-tree fallback also handles a closed session.
 }
 const results=await Promise.allSettled([stopProcess(browser,graceful?1500:0),stopProcess(server)]);
 ws?.close();
 return results.every(result=>result.status==='fulfilled');
})();
const onSignal=signal=>{
 cleanup().then(()=>process.exit(signal==='SIGINT'?130:143));
};
process.once('SIGINT',onSignal);
process.once('SIGTERM',onSignal);
try{
 let started=performance.now();
 server=startProcess(php,[...phpOptions,'-S','127.0.0.1:0',path.join(project,'tests/browser-fixture.php')],
   {env:{...process.env,ASSET_BROWSER_WORK:work,ASSET_BROWSER_REFERENCE:reference}});
 const {origin}=await waitForFixture(server);
 startupMs.php=Math.round(performance.now()-started);
 phase='Chrome startup';
 started=performance.now();
 const profile=fs.mkdtempSync(path.join(work,'chrome-'));
 browser=startProcess(chrome,['--headless=new','--disable-gpu','--no-first-run','--disable-background-networking',
   '--remote-debugging-address=127.0.0.1','--remote-debugging-port=0','--user-data-dir='+profile,'about:blank']);
 ({socket:ws}=await waitForDevTools(browser,profile));
 startupMs.chrome=Math.round(performance.now()-started);
 console.log('Browser fixture ready',JSON.stringify(startupMs));
 let id=0;
 const pending=new Map(), browserEvents=new Map();
 ws.onmessage=event=>{
   const message=JSON.parse(event.data);
   browserEvents.get(message.method)?.(message.params);
   if(pending.has(message.id)){
     pending.get(message.id)(message);
     pending.delete(message.id);
   }
   if(message.method==='Runtime.exceptionThrown'){
     const details=message.params.exceptionDetails;
     const description=(details.exception?.description??details.text).split('\n',1)[0].slice(0,200);
     const url=new URL(details.url||'about:blank');
     errors.push({description,source:url.origin===origin?url.pathname:undefined,line:details.lineNumber+1});
   }
   if(message.method==='Log.entryAdded'&&message.params.entry.source==='security') cspErrors.push(message.params.entry.text);
 };
 const send=(method,params={})=>new Promise((resolve,reject)=>{const key=++id;const timer=setTimeout(()=>{pending.delete(key);reject(Error('Timeout '+method));},10000);pending.set(key,m=>{clearTimeout(timer);m.error?reject(Error(JSON.stringify(m.error))):resolve(m.result);});ws.send(JSON.stringify({id:key,method,params}));});
 const evaluate=async expression=>{const r=await send('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});if(r.exceptionDetails)throw Error(r.exceptionDetails.exception?.description||r.exceptionDetails.text);return r.result.value;};
 const wait=async(expression,label)=>{for(let i=0;i<100;i++){try{if(await evaluate('!document.querySelector(".toast.showing") && ('+expression+')'))return;}catch{}await delay(100);}throw Error('Wait failed '+label+': '+await evaluate('document.body.innerText.slice(0,1500)'));};
 closeBrowser=()=>ws.send(JSON.stringify({id:++id,method:'Browser.close'}));
 await send('Page.enable');await send('Runtime.enable');await send('Log.enable');
 phase='browser regression';
 captureFailureEvidence=async()=>{
   if(diagnostics.menu) {
     try {
       await menuDiagnostics(diagnostics.menu.table,diagnostics.menu.stage);
       diagnostics.menu.pointer=await evaluate('window.columnPointerTrace');
     }
     catch { diagnostics.menu.readFailed=true; }
     try {
       const png=await send('Page.captureScreenshot',{format:'png'});
       const filename=process.env.ASSET_BROWSER_DIAGNOSTICS
         ? path.join(path.dirname(process.env.ASSET_BROWSER_DIAGNOSTICS),'asset-browser-menu.png')
         : path.join(work,'asset-browser-menu.png');
       fs.writeFileSync(filename,Buffer.from(png.data,'base64'));
       diagnostics.menu.screenshot='asset-browser-menu.png';
     } catch { diagnostics.menu.screenshotFailed=true; }
   }
   if(diagnostics.tags) {
     try { Object.assign(diagnostics.tags,await evaluate('({table:window.readTagTable?.(),trace:window.tagDrawTrace})')); }
     catch { diagnostics.tags.readFailed=true; }
   }
 };
 await send('Emulation.setDeviceMetricsOverride',{width:1440,height:1100,deviceScaleFactor:1,mobile:false});
 const navigation=await send('Page.navigate',{url:origin+'/?node=fogassetmanagement&sub=list'});
 if(navigation.errorText) throw Error('Fixture navigation failed: '+navigation.errorText);
 await wait('window.jQuery && $.fn.dataTable && $.fn.dataTable.isDataTable("#asset-data-table") && $("#asset-data-table").DataTable().page.info().recordsTotal===119','initial table');


 const menuDiagnostics=async (table,stage)=>{
   const selector='#'+table+'_wrapper .buttons-colvis';
   diagnostics.menu={...diagnostics.menu,stage,layout:await evaluate('('+readColumnMenu.toString()+')('+JSON.stringify(selector)+')')};
   return diagnostics.menu.layout;
 };
 const openColumnMenu=async table=>{
   const selector='#'+table+'_wrapper .buttons-colvis';
   diagnostics.menu={table,stage:'trigger'};
   await evaluate('new Promise(resolve=>{document.querySelector('+JSON.stringify(selector)+').scrollIntoView({block:"center",behavior:"instant"});requestAnimationFrame(()=>requestAnimationFrame(()=>resolve(true)));})');
   await evaluate('(()=>{window.columnPointerTrace=[];for(const type of ["pointerdown","click"]) document.addEventListener(type,event=>window.columnPointerTrace.push({type,trusted:event.isTrusted,trigger:Boolean(event.target.closest(".buttons-colvis")),target:event.target.localName,classes:[...event.target.classList],x:event.clientX,y:event.clientY,scroll:scrollY}),{capture:true,once:true});})()');
   await wait('(()=>{const b=document.querySelector('+JSON.stringify(selector)+');const r=b.getBoundingClientRect();return b.contains(document.elementFromPoint(r.left+r.width/2,r.top+r.height/2));})()','column visibility trigger reachable '+table);
   const {button}=await menuDiagnostics(table,'opening');
   const {x,y}=button.pointer;
   await send('Input.dispatchMouseEvent',{type:'mouseMoved',x,y});
   await send('Input.dispatchMouseEvent',{type:'mousePressed',x,y,button:'left',clickCount:1});
   await send('Input.dispatchMouseEvent',{type:'mouseReleased',x,y,button:'left',clickCount:1});
   await wait('window.columnPointerTrace.some(event=>event.type==="click" && event.trusted && event.trigger)','trusted click reaches column visibility trigger '+table);
   await wait('(()=>{const menu=document.querySelector(".dt-button-collection");return menu && !jQuery(menu).is(":animated") && menu.getAnimations({subtree:true}).every(a=>a.playState!=="running") && getComputedStyle(menu).opacity==="1";})()','visible column collection '+table);
 };
 const keyPress=async(key,code)=>{
   await send('Input.dispatchKeyEvent',{type:'keyDown',key,windowsVirtualKeyCode:code});
   await send('Input.dispatchKeyEvent',{type:'keyUp',key,windowsVirtualKeyCode:code});
 };
 const assertColumnMenu=async(table,label)=>{
   await openColumnMenu(table);
   const {viewport,menu,items}=await menuDiagnostics(table,'open');
   const {left,right,top,bottom}=menu.rect;
   assert(items.length>0,'column visibility menu contains entries '+label);
   assert(left>=-1&&right<=viewport.width+1&&top>=0&&bottom<=viewport.height+1,'column visibility menu fits the viewport '+label);
   assert(items.every(item=>item.element.classes.includes('dropdown-item')),'native dropdown item classes '+label);
   assert(items.every(item=>item.style.textDecorationLine==='none'&&parseFloat(item.style.paddingInlineStart)>0),'native dropdown item decoration and spacing '+label);
   assert(items.every(item=>item.pointer.reaches),'all column visibility options receive pointer input '+label);
   const minimumContrast=Math.min(...items.map(item=>menuTextContrast(item.style.color,menu.style.backgroundColor)));
   assert(minimumContrast>=4.5,'column visibility text contrast '+label+' '+minimumContrast.toFixed(2));
   await keyPress('Escape',27);
   await wait('!document.querySelector(".dt-button-collection")','Escape closes the column collection');
   await openColumnMenu(table);
   await keyPress('Tab',9);
   assert(await evaluate('(()=>{const item=document.activeElement, style=getComputedStyle(item);return item.matches(".dt-button-collection .dropdown-item:focus")&&(style.backgroundColor!=="rgba(0, 0, 0, 0)"||style.outlineStyle!=="none");})()'),'column visibility item is keyboard-focusable '+label);
   await keyPress('Escape',27);
   await wait('!document.querySelector(".dt-button-collection")','reopened collection closes');
   delete diagnostics.menu;
 };
 const modelGridReady='window.jQuery && $.fn.dataTable?.isDataTable("#asset-model-table") && $("#asset-model-table").DataTable().ready()';
 const assert=(value,label)=>{if(!value)throw Error(label);console.log('PASS',label);};
 const assertFooterSpacing=async(selector,label)=>{
   const layout=await evaluate(`(()=>{
     const table=document.querySelector(${JSON.stringify(selector)});
     const wrapper=table.closest('.dt-container');
     const info=wrapper.querySelector('.dt-info');
     const pager=wrapper.querySelector('.dt-paging');
     const tableArea=wrapper.querySelector('.dt-scroll') || table;
     return {
       gap:info.getBoundingClientRect().top-tableArea.getBoundingClientRect().bottom,
       expected:0.75*parseFloat(getComputedStyle(document.documentElement).fontSize),
       pagerRight:pager.getBoundingClientRect().right,
       wrapperRight:wrapper.getBoundingClientRect().right
     };
   })()`);
   assert(Math.abs(layout.gap-layout.expected)<1 &&
       layout.pagerRight<=layout.wrapperRight+1,'native footer spacing and visible pager '+label+' '+JSON.stringify(layout));
 };
 const grid='$(' + JSON.stringify('#asset-data-table') + ').DataTable()';
 const search=async value=>{await evaluate('var el=document.querySelector("#asset-data-table_wrapper input[type=search]");el.value='+JSON.stringify(value)+';el.dispatchEvent(new Event("input",{bubbles:true}));el.dispatchEvent(new KeyboardEvent("keyup",{bubbles:true,key:"x"}));');};
 const assetGridReady='window.jQuery && $.fn.dataTable.isDataTable("#asset-data-table") && '+grid+'.ready() && '+grid+'.data().count()>0';
 const runTagEditing=async()=>{
   await wait(assetGridReady,'asset grid before tag edit');
   await evaluate('$("#asset-search-mode").val("hostname").trigger("change")');
   await search('fixture-host');
   await wait('document.querySelector("#asset-table-request")?.value.includes(\'"searchBy":"hostname"\') && '+grid+'.search()==="fixture-host" && !document.querySelector("#asset-preview-page").disabled','hostname draw before tag edit');
   await evaluate('document.querySelector("a[href*=editHost]").click()');
   await wait('document.querySelector("#asset-tag-editor input[name=asset]") && '+assetGridReady,'initialized native tag editor');
   await evaluate('('+observeTagDraws.toString()+')()');
   const host=await evaluate('Number(document.querySelector("#asset-tag-editor input[name=hostID]").value)');
   const hostName='fixture-host-'+String(host).padStart(3,'0');
   const stored=()=>evaluate('fetch("/fixture-state?host='+host+'").then(r=>r.json())');
   const before=await stored();
   assert(before.tags.asset!=='009999','tag editing starts with the original fixture inventory');
   diagnostics.tags={host};
   await evaluate('document.querySelector("#asset-tag-editor input[name=asset]").value="009999";document.querySelector("#asset-tag-editor input[name=deviceType]").value="MANUAL_BROWSER";document.querySelector("#asset-tag-editor button[type=submit]").click()');
   await wait('document.body.innerText.includes("Inventory tags updated.") && window.readTagTable?.()?.replaced && window.readTagTable()?.initialized && !document.querySelector("#asset-tag-editor") && !document.querySelector("#asset-preview-page").disabled','native tag response, replacement and completed asset draw');
   await wait('window.tagDrawTrace.some(event=>event.event==="tag response" && event.status>=200 && event.status<300)','native AJAX tag response completed');
   const saved=await stored();
   diagnostics.tags.saved=saved;
   assert(saved.tagAttempts===before.tagAttempts+1 && saved.tags.asset==='009999' && saved.tags.type==='MANUAL_BROWSER','exactly one native tag POST persisted both values');
   assert(await evaluate('window.readTagTable().mode==="hostname" && window.readTagTable().filter===""'),'tag reload preserves the existing hostname mode and type filter');
   await search(hostName);
   await wait('(()=>{const data=window.readTagTable();return data.request?.search==='+JSON.stringify(hostName)+' && data.request.mode==="hostname" && data.rows.length===1 && data.rows[0].id==='+host+';})()','saved host found in retained hostname mode');
   await evaluate('$("#asset-search-mode").val("asset").trigger("change")');

   // Pause the old search response until after the newer result has rendered.
   const staleSearch='000000';
   let staleResponse, fetchFailure;
   browserEvents.set('Fetch.requestPaused',event=>{
     const url=new URL(event.request.url);
     const wire=JSON.parse(url.searchParams.get('parameters') || '{}');
     if(wire.search?.value===staleSearch && !staleResponse) {
       staleResponse=event.requestId;
     } else {
       send('Fetch.continueRequest',{requestId:event.requestId}).catch(error=>{fetchFailure=error;});
     }
   });
   await send('Fetch.enable',{patterns:[{urlPattern:origin+'/*table=assets*',requestStage:'Response'}]});
   try {
     await search(staleSearch);
     for(let attempt=0;!staleResponse&&!fetchFailure&&attempt<100;attempt++) await delay(50);
     if(fetchFailure) throw fetchFailure;
     assert(staleResponse,'older asset search response is held at the browser protocol');
     await search('009999');
     const expected='(()=>{const data=window.readTagTable();return data.mode==="asset" && data.request?.mode==="asset" && data.request.search==="009999" && data.counts.recordsDisplay===1 && data.rows[0]?.id==='+host+' && data.rows[0]?.asset==="009999" && data.rows[0]?.type==="MANUAL_BROWSER";})()';
     await wait(expected,'tag reload in exact asset-number mode');
     await send('Fetch.continueRequest',{requestId:staleResponse});
     staleResponse=null;
     await wait('window.tagDrawTrace.some(event=>event.event==="response" && event.request.search==="'+staleSearch+'")','older search response delivered after the new draw');
     assert(await evaluate(expected),'late older draw preserves the latest row and request');
   } finally {
     browserEvents.delete('Fetch.requestPaused');
     await send('Fetch.disable');
   }
   delete diagnostics.tags;
 };
 const runLayoutMatrix=async()=>{
 // Match full-page management behavior at intermediate widths and in both themes.
 for(const theme of ['light','dark'])for(const width of [1920,1440,1024,768,430,344]){
   await send('Emulation.setDeviceMetricsOverride',{width,height:1000,deviceScaleFactor:1,mobile:false});
   for(const [view,table,ready] of [
     ['assets','asset-data-table',grid+'.data().count()>0'],
     ['mappings','asset-model-table',modelGridReady],
     ['transfer',null,'document.querySelector("input[type=file]")'],
   ]){
     await send('Page.navigate',{url:origin+'/?node=fogassetmanagement&sub=list&view='+view+'&theme='+theme});
     await wait((table?'window.jQuery && $.fn.dataTable?.isDataTable("#'+table+'") && ':'')+ready+' && document.documentElement.dataset.bsTheme==="'+theme+'"','UI matrix '+view+' '+theme+' '+width);
     if(view==='mappings'){
       const toolbar=await evaluate(`(()=>{
         const select=document.querySelector('#asset-editor-type');
         select.add(new Option('Portable engineering workstation with extended display and memory','FIXTURE-LONG-TYPE'));
         select.value='FIXTURE-LONG-TYPE';
         const label=select.labels[0];
         const button=document.querySelector('[data-asset-open-editor]');
         const status=document.querySelector('#asset-model-selection');
         const rect=select.getBoundingClientRect();
         const css=getComputedStyle(select);
         const center=element=>{const box=element.getBoundingClientRect();return box.top+box.height/2;};
         const canvas=document.createElement('canvas').getContext('2d');
         canvas.font=css.fontWeight+' '+css.fontSize+' '+css.fontFamily;
         return {
           aligned:[button,label,status].every(element=>Math.abs(center(element)-center(select))<2),
           inlineSpace:select.clientWidth-parseFloat(css.paddingLeft)-parseFloat(css.paddingRight),
           optionWidth:canvas.measureText(select.selectedOptions[0].textContent).width,
           right:rect.right, containerRight:select.closest('.card-body').getBoundingClientRect().right,
           padding:parseFloat(css.paddingRight),
           arrowRoom:parseFloat(css.backgroundSize)+Number(css.backgroundPositionX.match(/- ([0-9.]+)px/)?.[1]||0)
         };
       })()`);
       assert(toolbar.right<=toolbar.containerRight+1 && toolbar.padding>toolbar.arrowRoom,
         'device type fits its toolbar and clears the dropdown arrow '+theme+' '+width+' '+JSON.stringify(toolbar));
       if(width>=1440) assert(toolbar.aligned && toolbar.inlineSpace>=toolbar.optionWidth-1,
         'model toolbar aligns with room for a long option '+theme+' '+width+' '+JSON.stringify(toolbar));
     }
     assert(await evaluate('document.documentElement.scrollWidth<=innerWidth'),'no page overflow '+view+' '+theme+' '+width);
     if(table){
       await assertFooterSpacing('#'+table,view+' '+theme+' '+width);
       if(profileName!=='responsive') await assertColumnMenu(table,view+' '+theme+' '+width);
     }
   }
 }
 };
 const runAssetTable=async()=>{
 assert(await evaluate('fetch(location.href).then(r=>r.headers.get("Content-Security-Policy")).then(c=>c.includes("script-src \'self\';"))'), 'fixture enforces script CSP without inline or eval exceptions');
 await evaluate('window.fixtureNavigationMarker=true;document.querySelector("#fixture-nav-mappings").click()');
 await wait(modelGridReady,'native AJAX mappings');
 assert(await evaluate('window.fixtureNavigationMarker===true && !document.querySelector("#asset-data-table")'),'native AJAX replaces content and initializes mapping table without full navigation');
 await evaluate('document.querySelector("#fixture-nav-assets").click()');
 await wait('$.fn.dataTable.isDataTable("#asset-data-table") && $("#asset-data-table").DataTable().page.info().recordsTotal===119','native AJAX assets');
 assert(await evaluate('document.querySelectorAll("#asset-data-table_wrapper").length===1'),'AJAX revisit initializes one native asset grid');
 await evaluate('var el=document.querySelector("#asset-data-table_wrapper select");el.value="10";el.dispatchEvent(new Event("change",{bubbles:true}));');
 await wait(grid+'.page.info().length===10 && '+grid+'.data().count()===10','native length selector');
 await evaluate('document.querySelector("#asset-data-table_wrapper .next").click()');
 await wait(grid+'.page.info().page===1','native next button');
 assert(await evaluate(grid+'.page.info().start===10'),'native page size and next controls');
 await evaluate('document.querySelector("#asset-data-table thead th[data-col=assetNumber]").click()');
 await wait(grid+'.order()[0][0]===1','asset sort');
 await evaluate('document.querySelector("#asset-data-table thead th[data-col=assetNumber]").click()');
 await wait(grid+'.order()[0][1]==="desc" && '+grid+'.data()[0].assetNumber==="000120"','descending sort');
 assert(true,'native header sorting requests the complete server inventory');
 await evaluate('document.querySelector("#asset-data-table_wrapper .buttons-colvis").click()');
 await wait('document.querySelector(".buttons-columnVisibility")','column visibility menu');
 assert(await evaluate('document.querySelector(".buttons-columnVisibility.dt-button-active-a > a.dropdown-item")'),'visible column has the native active marker');
 await evaluate('[...document.querySelectorAll(".buttons-columnVisibility")].find(b=>b.textContent.includes("Serial Number")).click()');
 assert(await evaluate('[...document.querySelectorAll(".buttons-columnVisibility")].some(item=>item.textContent.includes("Serial Number")&&!item.classList.contains("dt-button-active-a"))'),'hidden column loses its active marker');
 await delay(300);
 await send('Page.navigate',{url:origin+'/?node=fogassetmanagement&sub=list'});
 await wait('window.jQuery && $.fn.dataTable.isDataTable("#asset-data-table") && '+grid+'.data().count()>0 && !'+grid+'.column(6).visible() && '+grid+'.page.len()===10','native preference reload');
 assert(await evaluate('!'+grid+'.column(6).visible() && '+grid+'.page.len()===10'),'native column visibility and page size persist on reload');
 await search('000119');await wait(grid+'.page.info().recordsDisplay===1','exact search');
 assert(await evaluate(grid+'.data()[0].assetNumber==="000119"'),'exact leading-zero search across complete inventory');
 await evaluate('$("#asset-search-mode").val("hostname").trigger("change")');await search('fixture-host');
 await wait(grid+'.page.info().recordsDisplay===119','hostname search');
 assert(await evaluate(grid+'.page.info().start===0'),'filter changes reset to first page');
 await evaluate('document.querySelector("#asset-data-table_wrapper .next").click()');await wait(grid+'.page.info().start===10','second preview page');
 await wait('!document.querySelector("#asset-preview-page").disabled','preview enabled');
 const expected=await evaluate(grid+'.data().toArray().map(r=>r.id)');
 await evaluate('document.querySelector("#asset-preview-page").click()');
 await wait('document.querySelector("input[name=previewToken]")','preview POST');
 const names=await evaluate('[...document.querySelectorAll("form input[name=previewToken]")][0].form.innerText');
 assert(expected.every(id=>names.includes('fixture-host-'+String(id).padStart(3,'0'))),'preview POST contains the displayed page only');
 await wait(assetGridReady,'grid after POST');
 };
 const runModelTable=async()=>{
 await send('Page.navigate',{url:origin+'/?node=fogassetmanagement&sub=list&view=mappings'});
 await wait(modelGridReady,'model grid');
 await evaluate('document.querySelector("#asset-model-table input[type=checkbox]").click()');
 await evaluate('document.querySelector("#asset-model-table_wrapper .next").click()');
 await wait('$("#asset-model-table").DataTable().page.info().page===1','model page two');
 await evaluate('document.querySelector("#asset-model-table input[type=checkbox]").click()');
 assert(await evaluate('document.querySelector("#asset-model-selection").textContent.startsWith("2 selected:")'),'model selection survives native pagination with explicit review summary');
 await evaluate('document.querySelector("[data-asset-add]").click();window.assetEditorMarker="same-document"');
 assert(await evaluate('document.querySelectorAll("form:has(input[name=action][value=saveModels])").length===1 && !document.querySelector("form input[name=action][value=type]")'),'one create/edit/assignment form replaces all duplicate type forms');
 await evaluate('var f=document.querySelector("#asset-model-table").closest("form");f.querySelector("input[name=code]").value="BROWSER";f.querySelector("input[name=alias]").value="Browser alias";f.querySelector("input[name=expectedRamGiB]").value="16";f.querySelector("input[name=expectedDiskGB]").value="512";f.querySelector("button[type=submit]").click()');
 await wait('document.body.innerText.includes("associations saved")','mapping POST');
 assert(await evaluate('document.body.innerText.includes("Browser alias")'),'cross-page model assignment persists through real form POST');
 assert(await evaluate('window.assetEditorMarker==="same-document"'),'native processForm saves without complete page navigation');
 };
 if(profileName==='assets'||profileName==='full') await runAssetTable();
 if(profileName==='tags'||profileName==='full') await runTagEditing();
 if(profileName==='models'||profileName==='full') await runModelTable();
 if(profileName==='dropdown'||profileName==='responsive') await runLayoutMatrix();
 if(profileName==='full'){
 const state=()=>evaluate('fetch("/fixture-state").then(r=>r.json())');
 const control=mode=>evaluate('fetch("/fixture-control?mode='+mode+'").then(r=>r.json())');
 const edit=async(code='BROWSER')=>{
   await evaluate('(()=>{const b=[...document.querySelectorAll("[data-asset-edit]")].find(b=>b.getAttribute("data-asset-edit")==='+JSON.stringify(code)+');b.click();})()');
   await wait('!document.querySelector("#asset-type-editor").hidden && document.querySelector("#asset-editor-code").value==='+JSON.stringify(code),'open unified existing editor');
 };
 const add=async()=>{await evaluate('document.querySelector("[data-asset-add]").click()');};
 const fields=async values=>evaluate('(()=>{const f=document.querySelector("#asset-type-form"),v='+JSON.stringify(values)+';Object.keys(v).forEach(k=>{const e=f.querySelector("[name="+k+"]");if(e.type==="checkbox")e.checked=v[k];else e.value=v[k];e.dispatchEvent(new Event("input",{bubbles:true}));});})()');
 const save=async()=>{
   await evaluate('document.querySelector("#asset-type-form button[type=submit]").click()');
   await wait('!$("#asset-type-form").data("assetSubmitting")','native editor response');
 };
 const reject=async(values,field,label)=>{
   const before=await state();await fields(values);await save();
   await wait('!document.querySelector("#asset-type-errors").hidden','same-page '+label);
   const after=await state();
   assert(before.revision===after.revision && before.audit===after.audit,'no committed change for '+label);
   assert(await evaluate('window.assetEditorMarker==="same-document" && !document.querySelector("#asset-type-editor").hidden && document.querySelector("nav a[aria-current=page]").textContent==="Device Types & Models"'),'editor/tab remain open for '+label);
   assert(await evaluate('(()=>{const v='+JSON.stringify(values)+';return Object.keys(v).every(k=>{const e=document.querySelector("#asset-type-form [name="+k+"]");return e.type==="checkbox"?e.checked===v[k]:e.value===v[k];});})()'),'entered values preserved for '+label);
   if(field) assert(await evaluate('document.querySelector("#asset-editor-'+field+'").getAttribute("aria-invalid")==="true"'),'inline accessible field error for '+label);
 };
 await edit();
 await reject({alias:'Uncommitted alias',manualModels:'MANUAL-REVIEW',modelManufacturer:'Fixture Manufacturer',reviewModels:false},'reviewModels','missing manufacturer review');
 assert(await evaluate('!document.querySelector("#asset-manufacturer-review").hidden && !document.querySelector("[name=reviewModels]").checked'),'manufacturer review is explained, adjacent and never auto-checked');
 await reject({manualModels:'20*N5',reviewModels:true},'manualModels','invalid wildcard');
 await reject({manualModels:'VALID-MODEL',modelManufacturer:'UNKNOWN',reviewModels:true},'modelManufacturer','unknown manufacturer');
 await add();await reject({code:'',alias:''},'code','missing type');
 await reject({code:'QA-MISSING-ALIAS',alias:''},'alias','missing new alias');
 await reject({code:'QA-AMBIGUOUS',alias:'Ambiguous',manualModels:'VALID-MODEL',modelManufacturer:'',reviewModels:true},'modelManufacturer','missing manufacturer context');
 const defined=await evaluate('fetch("?node=fogassetmanagement&sub=list&download=configuration").then(r=>r.json())');
 const existingModel=defined.rules.find(r=>r.type==='BROWSER'&&r.mode==='exact').pattern;
 await reject({code:'QA-CONFLICT',alias:'Conflict',manualModels:existingModel,modelManufacturer:'Fixture Manufacturer',reviewModels:true},'manualModels','conflicting exact association');
 await edit();await fields({alias:'Edited browser alias',description:'One atomic editor transaction',manualModels:'',modelManufacturer:'',reviewModels:false});
 const beforeDouble=await state();
 await evaluate('var f=document.querySelector("#asset-type-form");f.dispatchEvent(new Event("submit",{bubbles:true,cancelable:true}));f.dispatchEvent(new Event("submit",{bubbles:true,cancelable:true}));');
 await wait('document.querySelector("#asset-type-table").textContent.includes("Edited browser alias")','existing type edit');
 assert((await state()).attempts===beforeDouble.attempts+1,'pending duplicate submit sends one native POST');
 assert(await evaluate('fetch("?node=fogassetmanagement&sub=list&download=configuration").then(r=>r.json()).then(c=>c.types.some(t=>t.code==="BROWSER"&&t.description==="One atomic editor transaction"))'),'same editor updates alias and existing description atomically');
 for(const mode of ['denied','impersonating','expired','database']){
   await edit();await control(mode);
   await reject({alias:'Must stay unsaved '+mode},null,mode+' write failure');
   await control('reset');
 }
 await edit();await control('stale');await reject({alias:'Stale edit'},null,'stale revision');
 await control('reset');
 await send('Page.navigate',{url:origin+'/?node=fogassetmanagement&sub=list&view=mappings'});
 await wait(modelGridReady,'fresh revision');
 await evaluate('window.assetEditorMarker="same-document"');
 await add();await fields({code:'QA-PREFIX-CONFLICT',alias:'Prefix conflict',manualModels:' MODEL-0* \n',modelManufacturer:'Fixture Manufacturer',reviewModels:true});await save();
 await wait('document.querySelector("#asset-prefix-preview") && !document.querySelector("#asset-type-errors").hidden','blocked prefix preview');
 assert(await evaluate('document.querySelector("#asset-editor-manualModels").value==='+JSON.stringify(' MODEL-0* \n')+' && !document.querySelector("input[name=confirmPrefixes]")'),'prefix conflicts retain exact entered text and cannot be confirmed');
 await evaluate('document.querySelector("[data-asset-model-action=cancelModels]").click()');
 await wait('!document.querySelector("#asset-prefix-preview")','cancel blocked preview');
 await control('cross');
 await send('Page.navigate',{url:origin+'/?node=fogassetmanagement&sub=list&view=mappings'});
 await wait(modelGridReady,'cross-manufacturer discovery');
 await evaluate('window.assetEditorMarker="same-document";$("#asset-model-table").DataTable().search("MODEL-001").draw();document.querySelector("[data-asset-edit=BROWSER]").click();');
 await evaluate('[...document.querySelectorAll("#asset-model-table input[type=checkbox]")].find(e=>e.getAttribute("data-manufacturer")==="Fixture Manufacturer").click()');
 await reject({manualModels:'',reviewModels:false},'reviewModels','selected cross-manufacturer identifier');
 assert(await evaluate('document.querySelector("#asset-model-selection").textContent.startsWith("1 selected:")'),'selected model survives server rejection and DataTables search');
 await fields({reviewModels:true});await save();await wait('document.body.innerText.includes("associations saved")','reviewed existing association');
 const duplicateCheck=await evaluate('fetch("?node=fogassetmanagement&sub=list&download=configuration").then(r=>r.json())');
 assert(duplicateCheck.rules.filter(r=>r.type==='BROWSER'&&r.mode==='exact'&&r.pattern==='MODEL-001').length===1,'reselecting an existing association creates no duplicate rule');
 await evaluate('$("#asset-model-table").DataTable().search("MISSING-MANUFACTURER").draw();void 0');
 assert(await evaluate('document.querySelector("#asset-model-table input[type=checkbox]").disabled'),'unknown manufacturer entry remains disabled after native form enable/disable');
 await evaluate('$("#asset-model-table").DataTable().search("").draw();void 0');
 await evaluate('document.querySelector("#asset-pxe-filter").click();document.querySelector("#asset-pxe-filter").form.querySelector("button[type=submit]").click()');
 await wait('document.body.innerText.includes("PXE image filtering setting saved")','PXE settings POST');
 assert(await evaluate('document.querySelector("#asset-pxe-filter").checked'),'PXE setting save remains operational');
 await evaluate('document.querySelector("#asset-pxe-filter").form.scrollIntoView({block:"center"})');
 fs.writeFileSync(path.join(work,'pxe-settings.png'),Buffer.from((await send('Page.captureScreenshot',{format:'png'})).data,'base64'));

 await send('Page.navigate',{url:origin+'/?node=fogassetmanagement&sub=list'});
 await wait('window.jQuery && $.fn.dataTable.isDataTable("#asset-data-table") && '+grid+'.data().count()>0','reconcile view');
 await evaluate('var l=document.querySelector("#asset-data-table_wrapper select");l.value="100";l.dispatchEvent(new Event("change",{bubbles:true}));');
 await wait(grid+'.page.len()===100 && '+grid+'.data().count()===100 && !document.querySelector("#asset-preview-page").disabled','large preview page');
 await evaluate('document.querySelector("#asset-preview-page").click()');
 await wait('document.querySelector("input[name=previewToken]")','updated preview');
 await evaluate('var c=document.querySelector("input[name=previewToken]").form.querySelector("input[type=checkbox][name^=selected]");c.click();c.form.querySelector("button[type=submit]").click()');
 await wait('document.body.innerText.includes("Updated hosts: 1")','apply reviewed host');
 assert(true,'reviewed reconciliation apply survives native pagination and form interception');
 const exported=await evaluate('fetch("?node=fogassetmanagement&sub=list&view=transfer&download=configuration").then(async r=>({attachment:r.headers.get("Content-Disposition"),body:await r.json()}))');
 assert(exported.attachment.includes('attachment')&&exported.body.types.some(t=>t.code==='BROWSER'),'native JSON attachment response and saved mappings export');
 assert(exported.body.version===2 && exported.body.types.some(t=>t.code==='BROWSER'&&t.expectedRamGiB===16&&t.expectedDiskGB===512),'exported format 2 includes numeric expected capacities');
 const incoming=exported.body;
 incoming.types.push({code:'BROWSER_IMPORT',alias:'Browser imported type',description:'',expectedRamGiB:null,expectedDiskGB:null});
 for(let i=1;i<=10;i++) incoming.types.push({code:'FIXTURE-IMPORT-'+i,alias:'Fixture import '+i,description:'',expectedRamGiB:null,expectedDiskGB:null});
 const upload=path.join(work,'configuration.json');fs.writeFileSync(upload,JSON.stringify(incoming));
 await send('Page.navigate',{url:origin+'/?node=fogassetmanagement&sub=list&view=transfer'});
 await wait('document.querySelector("input[type=file]")','import view');
 const dom=await send('DOM.getDocument');const input=await send('DOM.querySelector',{nodeId:dom.root.nodeId,selector:'input[type=file]'});await send('DOM.setFileInputFiles',{nodeId:input.nodeId,files:[upload]});
 await evaluate('document.querySelector("input[type=file]").form.querySelector("button[type=submit]").click()');
 await wait('document.body.innerText.includes("Import preview prepared")','multipart preview POST');
 await evaluate('document.querySelector("#asset-import-table").closest("details").open=true');
 await wait('jQuery.fn.dataTable.isDataTable("#asset-import-table") && jQuery("#asset-import-table").DataTable().ready()','import preview grid');
 await assertFooterSpacing('#asset-import-table','import preview');
 await assertColumnMenu('asset-import-table','import preview');
 await evaluate('var c=document.querySelector("input[name=confirmConfiguration]");c.click();c.form.querySelector("button[type=submit]").click()');
 await wait('document.body.innerText.includes("Configuration imported atomically")','import commit POST');
 assert(await evaluate('fetch("?node=fogassetmanagement&sub=list&download=configuration").then(r=>r.json()).then(c=>c.types.some(t=>t.code==="BROWSER_IMPORT"))'),'real multipart preview and confirmed JSON merge persist');
 assert(await evaluate('fetch("?node=fogassetmanagement&sub=list&download=configuration").then(r=>r.json()).then(c=>c.types.some(t=>t.code==="BROWSER"&&t.expectedRamGiB===16&&t.expectedDiskGB===512))'),'multipart merge preserves expected capacities');

 await send('Page.navigate',{url:origin+'/?node=fogassetmanagement&sub=list&view=mappings'});
 await wait(modelGridReady,'prefix model grid');
 // A bound draft belongs to its editor target, including selections on hidden pages.
 await edit();
 await evaluate('$("#asset-model-table").DataTable().search("").draw();document.querySelector("#asset-model-table input[type=checkbox]:not(:disabled)").click();void 0');
 await fields({manualModels:'SWITCH-ONLY',modelManufacturer:'Fixture Manufacturer',reviewModels:true});
 const beforeSwitch=await state();
 await evaluate('var p=document.querySelector("#asset-editor-type");p.value="BROWSER_IMPORT";p.dispatchEvent(new Event("change",{bubbles:true}));');
 assert(await evaluate('document.querySelector("#asset-model-selection").textContent.startsWith("0 selected:") && $("#asset-model-table").DataTable().rows().nodes().to$().find("input:checked").length===0'),'changing an existing editor target clears selected models across every table page');
 assert(await evaluate('document.querySelector("#asset-editor-code").value==="BROWSER_IMPORT" && document.querySelector("#asset-editor-alias").value==="Browser imported type" && document.querySelector("#asset-editor-manualModels").value==="" && !document.querySelector("[name=reviewModels]").checked'),'target switch loads the selected type and clears manual draft and acknowledgement');
 assert((await state()).revision===beforeSwitch.revision,'changing editor target does not write catalog or inventory');
 await save();await wait('document.body.innerText.includes("associations saved")','save switched editor');
 assert(await evaluate('fetch("?node=fogassetmanagement&sub=list&download=configuration").then(r=>r.json()).then(c=>!c.rules.some(r=>r.type==="BROWSER_IMPORT"))'),'saving the new target cannot assign models selected for the previous target');
 await edit();
 await evaluate('document.querySelector("#asset-model-table input[type=checkbox]:not(:disabled)").click();document.querySelector("[data-asset-add]").click();');
 assert(await evaluate('document.querySelector("#asset-editor-code").value==="" && document.querySelector("#asset-model-selection").textContent.startsWith("0 selected:")'),'Add Device Type clears a previous existing-type selection');
 await evaluate('document.querySelector("#asset-model-table input[type=checkbox]:not(:disabled)").click();var p=document.querySelector("#asset-editor-type");p.value="BROWSER";p.dispatchEvent(new Event("change",{bubbles:true}));');
 assert(await evaluate('document.querySelector("#asset-model-selection").textContent.startsWith("1 selected:")'),'first target choice preserves deliberately selected discovered models');
 // Reset the new selections before the independent prefix regression below.
 await add();
 // Native preference loading can redraw/reorder the grid between protocol calls.
 // Read and click the same button in one browser task.
 const prepared=await evaluate('(()=>{const b=[...document.querySelectorAll("[data-asset-prefix-model]")].find(b=>b.getAttribute("data-asset-prefix-manufacturer")==="Fixture Manufacturer");const expected=b.getAttribute("data-asset-prefix-model")+"*";b.click();return {expected,actual:b.closest("form").querySelector("textarea[name=manualModels]").value};})()');
 assert(prepared.actual===prepared.expected,'discovered prefix preparation never assumes a four-character prefix: '+JSON.stringify(prepared));
 await evaluate('var p=document.querySelector("#asset-editor-type");p.value="BROWSER";p.dispatchEvent(new Event("change",{bubbles:true}));');
 assert(await evaluate('document.querySelector("#asset-editor-manualModels").value.endsWith("*")'),'choosing an existing type retains the prepared manual prefix');
 await fields({manualModels:'MODEL-0*',reviewModels:true});await save();
 await wait('document.querySelector("#asset-prefix-preview")','prefix preview form');
 const beforePrefix=await evaluate('fetch("?node=fogassetmanagement&sub=list&download=configuration").then(r=>r.json())');
 assert(!beforePrefix.rules.some(r=>r.mode==='prefix'&&r.pattern==='MODEL-0'),'prefix preview performs no catalog write');
 assert(await evaluate('document.querySelector("#asset-prefix-preview").innerText.includes("Existing compatible mapping") && document.querySelector("#asset-prefix-preview").innerText.includes("Matching hardware model")'),'prefix preview distinguishes compatible and newly matching hardware');
 await evaluate('var c=document.querySelector("input[name=confirmPrefixes]");c.click();c.form.querySelector("button[type=submit]").click()');
 await wait('document.body.innerText.includes("associations saved")','prefix confirmation');
 const afterPrefix=await evaluate('fetch("?node=fogassetmanagement&sub=list&download=configuration").then(r=>r.json())');
 assert(afterPrefix.rules.some(r=>r.mode==='prefix'&&r.pattern==='MODEL-0')&&afterPrefix.rules.some(r=>r.mode==='exact'&&r.pattern=== 'MODEL-001'),'confirmed prefix persists without silently converting exact associations');
 await wait(modelGridReady,'post-prefix grid');
 await edit();await fields({manualModels:'CONVERTME',modelManufacturer:'Fixture Manufacturer',reviewModels:true});await save();
 await wait('document.querySelector("#asset-type-table").textContent.includes("CONVERTME")','exact conversion fixture saved');
 await edit();
 await evaluate('var c=[...document.querySelectorAll("input[name^=convertAssociations]")].find(c=>c.closest("div.border-bottom").textContent.includes("CONVERTME"));c.click();c.form.querySelector("button[type=submit]").click()');
 await wait('document.querySelector("#asset-prefix-preview")','explicit conversion preview');
 await evaluate('var c=document.querySelector("input[name=confirmPrefixes]");c.click();c.form.querySelector("button[type=submit]").click()');
 await wait('document.body.innerText.includes("associations saved")','conversion commit');
 const converted=await evaluate('fetch("?node=fogassetmanagement&sub=list&download=configuration").then(r=>r.json())');
 assert(converted.rules.some(r=>r.mode==='prefix'&&r.pattern==='CONVERTME')&&!converted.rules.some(r=>r.mode==='exact'&&r.pattern==='CONVERTME'),'explicit normal-interface exact-to-prefix conversion commits after preview');
 await edit();
 await evaluate('var c=[...document.querySelectorAll("input[name^=removeAssociations]")].find(c=>c.closest("div.border-bottom").textContent.includes("CONVERTME"));c.click()');
 assert(await evaluate('document.querySelector("#asset-manufacturer-review").hidden'),'removing a reviewed existing association does not require unrelated manufacturer confirmation');
 await save();await wait('!document.querySelector("#asset-type-table").textContent.includes("CONVERTME")','association removed');
 assert(await evaluate('fetch("?node=fogassetmanagement&sub=list&download=configuration").then(r=>r.json()).then(c=>!c.rules.some(r=>r.pattern==="CONVERTME")&&c.types.some(t=>t.code==="BROWSER"&&t.description==="One atomic editor transaction"))'),'same editor removes a model while retaining type metadata');
 // Required fictional Q11 / Z9QT* flow, using the actual native submit/feedback path.
 await control('contextual');
 await add();await fields({code:'Q11',alias:'Fixture Q11',description:'Contextual preview fixture',expectedRamGiB:'32',expectedDiskGB:'512'});await save();
 await wait('document.querySelector("#asset-editor-code").value==="Q11" && document.querySelector("#asset-type-editor").dataset.state==="editing"','new Q11 saved editor');
 assert(await evaluate('document.querySelector("#asset-type-table").textContent.includes("32 GiB") && document.querySelector("#asset-type-table").textContent.includes("512 GB")'),'overview shows expected RAM and decimal disk units');
 await evaluate('window.assetEditorMarker="same-document"');
 await reject({expectedRamGiB:'-1'},'expectedRamGiB','negative expected RAM');
 await reject({expectedRamGiB:'32',expectedDiskGB:'0'},'expectedDiskGB','zero expected disk');
 const rawPrefix=' Z9QT* \n';
 await evaluate('$("#asset-model-table").DataTable().search("Z9QT999").draw();document.querySelector("#asset-model-table input[type=checkbox]:not(:disabled)").click();void 0');
 await fields({manualModels:rawPrefix,modelManufacturer:'Fixture Manufacturer',reviewModels:true,expectedRamGiB:'64',expectedDiskGB:'1000.5'});
 const beforeReview=await state();await save();
 await wait('document.querySelector("#asset-type-editor").dataset.state==="reviewing"','Q11 review state');
 assert(await evaluate('document.querySelector("#asset-prefix-preview").closest("#asset-type-editor")!==null && document.querySelector("#asset-type-table").compareDocumentPosition(document.querySelector("#asset-prefix-preview"))&Node.DOCUMENT_POSITION_FOLLOWING'),'Q11 preview is inside its editor after the overview');
 assert(await evaluate('document.querySelectorAll("#asset-type-form").length===1 && document.querySelectorAll("#asset-type-editor button[type=submit].btn-primary").length===1 && ![...document.querySelectorAll("#asset-type-editor button")].some(b=>b.textContent==="Review Changes")'),'review state contains one Confirm and Save and no competing primary save');
 assert((await state()).revision===beforeReview.revision,'Q11 preview leaves stored definitions unchanged');
 assert(await evaluate('document.querySelector("#asset-prefix-preview").textContent.includes("Z9QT999") && document.querySelector("#asset-model-selection").textContent.startsWith("1 selected:")'),'detected exact model and manual prefix share the same contextual preview');
 const reviewScreenshots=path.join(work,'review-screenshots');fs.mkdirSync(reviewScreenshots);
 for(const width of [1440,430]){
   await send('Emulation.setDeviceMetricsOverride',{width,height:1100,deviceScaleFactor:1,mobile:width===430});
   await evaluate('document.querySelector("#asset-prefix-preview").scrollIntoView({block:"end"})');await delay(200);
   assert(await evaluate('document.documentElement.scrollWidth<=innerWidth'),'contextual preview has no page overflow '+width);
   fs.writeFileSync(path.join(reviewScreenshots,'preview-'+width+'.png'),Buffer.from((await send('Page.captureScreenshot',{format:'png'})).data,'base64'));
 }
 await send('Emulation.setDeviceMetricsOverride',{width:1440,height:1100,deviceScaleFactor:1,mobile:false});
 await save();await wait('!document.querySelector("#asset-type-errors").hidden','missing final prefix acknowledgement');
 assert(await evaluate('document.querySelector("[name=confirmPrefixes]").getAttribute("aria-invalid")==="true" && document.querySelector("#asset-type-editor").dataset.state==="reviewing"'),'missing final acknowledgement stays in the contextual review with inline feedback');
 assert((await state()).revision===beforeReview.revision,'missing final acknowledgement does not commit or consume the review');
 assert(await evaluate('$("#asset-model-table").DataTable().rows().nodes().to$().find("[data-asset-prefix-model]:enabled").length===0'),'native error handling retains the review lock on prefix actions across all table pages');
 const cancelledToken=await evaluate('document.querySelector("input[name=modelToken]").value');
 await evaluate('document.querySelector("[data-asset-model-action=cancelModels]").click()');
 await wait('document.querySelector("#asset-type-editor").dataset.state==="editing" && !document.querySelector("#asset-prefix-preview")','Q11 back to editing');
 assert(await evaluate('document.querySelector("#asset-editor-code").value==="Q11" && document.querySelector("#asset-editor-manualModels").value==='+JSON.stringify(rawPrefix)+' && document.querySelector("#asset-editor-modelManufacturer").value==="Fixture Manufacturer"'),'Back to Editing preserves Q11, exact raw prefix text and manufacturer');
 assert((await state()).revision===beforeReview.revision,'returning to Q11 editing commits no mappings');
 assert(await evaluate('document.querySelector("#asset-editor-expectedRamGiB").value==="64" && document.querySelector("#asset-editor-expectedDiskGB").value==="1000.5"'),'Back to Editing preserves proposed capacities');
 assert(await evaluate('document.querySelector("#asset-model-selection").textContent.startsWith("1 selected:")'),'Back to Editing preserves the proposed discovered model selection');
 const oldConfirmation=async token=>evaluate('(()=>{const f=document.querySelector("#asset-type-form"),d=new FormData();for(const [k,v] of Object.entries({action:"confirmModels",_assetFeedback:"1",_csrf:f.querySelector("input[name=_csrf]").value,revision:f.querySelector("input[name=revision]").value,modelToken:'+JSON.stringify(token)+',confirmPrefixes:"yes"}))d.set(k,v);return fetch(f.action,{method:"POST",body:d}).then(async r=>({status:r.status,data:await r.json()}));})()');
 const cancelledReply=await oldConfirmation(cancelledToken);
 assert(cancelledReply.status===409 && cancelledReply.data.error,'cancelled Q11 preview token cannot be confirmed');
 await save();await wait('document.querySelector("#asset-type-editor").dataset.state==="reviewing"','Q11 preview again');
 const confirmedToken=await evaluate('document.querySelector("input[name=modelToken]").value');
 await evaluate('var c=document.querySelector("input[name=confirmPrefixes]");c.checked=true;var f=c.form;f.dispatchEvent(new Event("submit",{bubbles:true,cancelable:true}));f.dispatchEvent(new Event("submit",{bubbles:true,cancelable:true}));');
 await wait('document.querySelector("#asset-type-editor").dataset.state==="editing" && document.body.innerText.includes("associations saved")','Q11 committed editor');
 assert(await evaluate('document.querySelector("#asset-editor-code").value==="Q11" && document.querySelector("#asset-editor-manualModels").value==="" && document.querySelector("#asset-editor-associations").textContent.includes("Z9QT*")'),'successful confirmation shows persisted Q11 associations and clears temporary identifiers');
 const savedQ11=await state();
 assert(savedQ11.revision===beforeReview.revision+1 && savedQ11.audit===beforeReview.audit+1,'double Q11 confirmation commits and audits once');
 const consumedReply=await oldConfirmation(confirmedToken);
 assert(consumedReply.status===409 && consumedReply.data.error,'consumed Q11 confirmation token is rejected');
 await send('Page.navigate',{url:origin+'/?node=fogassetmanagement&sub=list&view=mappings&editType=Q11'});
 await wait(modelGridReady + ' && document.querySelector("#asset-editor-code").value==="Q11"','persisted Q11 reload');
 assert(await evaluate('fetch("?node=fogassetmanagement&sub=list&download=configuration").then(r=>r.json()).then(c=>c.rules.filter(r=>r.type==="Q11"&&r.mode==="prefix"&&r.pattern==="Z9QT").length===1)'),'reload reads exactly one saved Q11 / Z9QT* association');
 assert(await evaluate('document.querySelector("#asset-editor-expectedRamGiB").value==="64" && document.querySelector("#asset-editor-expectedDiskGB").value==="1000.5"'),'reload reads the committed capacities from the signed prefix plan');
 await fields({expectedRamGiB:'',expectedDiskGB:''});await save();
 await wait('document.querySelector("#asset-editor-expectedRamGiB").value==="" && document.querySelector("#asset-editor-expectedDiskGB").value===""','cleared capacities');
 assert(await evaluate('fetch("?node=fogassetmanagement&sub=list&download=configuration").then(r=>r.json()).then(c=>c.types.some(t=>t.code==="Q11"&&t.expectedRamGiB===null&&t.expectedDiskGB===null)&&c.rules.some(r=>r.type==="Q11"&&r.mode==="prefix"&&r.pattern==="Z9QT"))'),'clearing capacities stores null and preserves existing model rules');
 await fields({manualModels:'Z9QU*',modelManufacturer:'Fixture Manufacturer',reviewModels:true});await save();
 await wait('document.querySelector("#asset-type-editor").dataset.state==="reviewing"','Q11 pending target switch');
 const switchedToken=await evaluate('document.querySelector("input[name=modelToken]").value');
 await edit('BROWSER_IMPORT');
 await wait('document.querySelector("#asset-type-editor").dataset.state==="editing" && document.querySelector("#asset-editor-manualModels").value===""','pending preview cancelled before target switch');
 const switchedReply=await oldConfirmation(switchedToken);
 assert(switchedReply.status===409 && switchedReply.data.error,'switching type invalidates the pending Q11 preview before opening another editor target');
 assert(await evaluate('document.querySelector("#asset-editor-code").value==="BROWSER_IMPORT" && !document.querySelector("#asset-prefix-preview")'),'pending Q11 additions never transfer to the new type');
 const screenshots=path.join(work,'screenshots');fs.mkdirSync(screenshots);
 for(const width of [1440,430])for(const view of ['assets','mappings','transfer']){
   await send('Emulation.setDeviceMetricsOverride',{width,height:1100,deviceScaleFactor:1,mobile:width===430});
   await send('Page.navigate',{url:origin+'/?node=fogassetmanagement&sub=list&view='+view+'&theme='+(width===430?'dark':'light')});
   await wait(view==='assets'?'window.jQuery && $.fn.dataTable.isDataTable("#asset-data-table") && '+grid+'.data().count()>0':view==='mappings'?modelGridReady:'document.querySelector("input[type=file]")','layout '+view);
   if(view==='mappings') {
     await edit();
     if(width===430) { await evaluate('window.assetEditorMarker="same-document"');await reject({manualModels:'NARROW-MODEL',modelManufacturer:'Fixture Manufacturer',reviewModels:false},'reviewModels','narrow manufacturer review'); }
   }
   await delay(200);const metrics=await evaluate('({width:innerWidth,scroll:document.documentElement.scrollWidth})');
   assert(metrics.scroll<=width,'no page overflow '+view+' '+width);
   if(view!=='transfer') await assertFooterSpacing(view==='assets'?'#asset-data-table':'#asset-model-table',view+' '+width);
   if(view==='assets') assert(await evaluate('[...document.querySelectorAll("#asset-data-table td .badge")].every(b=>{const cell=b.closest("td").getBoundingClientRect(),badge=b.getBoundingClientRect();return cell.width===0||badge.right<=cell.right+1;})'),'mapping status stays inside its native table cell '+width);
   fs.writeFileSync(path.join(screenshots,view+'-'+width+'.png'),Buffer.from((await send('Page.captureScreenshot',{format:'png'})).data,'base64'));
 }

 await runLayoutMatrix();
 // New modes use the same editor, native submit feedback and signed contextual review.
 await control('wildcards');await send('Page.navigate',{url:origin+'/?node=fogassetmanagement&sub=list&view=mappings'});
 await wait(modelGridReady + ' && document.querySelector("#asset-type-form")','wildcard editor');
 await add();await fields({code:'FIXTURE-S7010',alias:'FUTRO S7010',manualModels:'*S7010',modelManufacturer:'FUJITSU',reviewModels:true,expectedRamGiB:'4',expectedDiskGB:'64'});await save();
 await wait('document.querySelector("#asset-prefix-preview")','suffix contextual preview');
 assert(await evaluate('document.querySelector("#asset-prefix-preview").textContent.includes("FUTRO S7010") && document.querySelector("#asset-prefix-preview").textContent.includes("Different manufacturer; not matched")'),'suffix preview shows inventoried hardware and excludes foreign manufacturer');
 assert(await evaluate('document.querySelector("#asset-prefix-preview").textContent.includes("future inventoried models")'),'wildcard preview warns about future inventoried models');
 assert(await evaluate('fetch("?node=fogassetmanagement&sub=list&download=configuration").then(r=>r.json()).then(c=>!c.types.some(t=>t.code==="FIXTURE-S7010"))'),'suffix review does not save before confirmation');
 await evaluate('var c=document.querySelector("input[name=confirmPrefixes]");c.click();c.form.querySelector("button[type=submit]").click()');
 await wait('document.body.innerText.includes("associations saved")','suffix save');
 assert(await evaluate('document.querySelector("#asset-type-table").textContent.includes("*S7010 — Suffix")'),'overview displays suffix notation and mode');
 await edit('FIXTURE-S7010');
 await evaluate('document.querySelector("input[name^=removeAssociations]").checked=true');
 await fields({manualModels:'*S7010*',modelManufacturer:'FUJITSU',reviewModels:true});await save();
 await wait('document.querySelector("#asset-prefix-preview")','contains replacement preview');
 assert(await evaluate('document.querySelector("#asset-prefix-preview").textContent.includes("*S7010* (contains)")'),'contains replacement appears in signed preview');
 await evaluate('var c=document.querySelector("input[name=confirmPrefixes]");c.click();c.form.querySelector("button[type=submit]").click()');
 await wait('document.body.innerText.includes("associations saved")','contains save');
 await send('Page.navigate',{url:origin+'/?node=fogassetmanagement&sub=list&view=mappings'});
 await wait(modelGridReady + ' && document.querySelector("#asset-type-form")','wildcard reload');
 await edit('FIXTURE-S7010');
 assert(await evaluate('document.querySelector("#asset-editor-associations").textContent.includes("*S7010* — Contains")'),'contains association survives reload in unified editor');
 assert(await evaluate('fetch("?node=fogassetmanagement&sub=list&download=configuration").then(r=>r.json()).then(c=>c.rules.some(r=>r.type==="FIXTURE-S7010"&&r.mode==="contains"&&r.pattern==="S7010")&&!c.rules.some(r=>r.type==="FIXTURE-S7010"&&r.mode==="suffix")&&c.types.some(t=>t.code==="FIXTURE-S7010"&&t.expectedRamGiB===4&&t.expectedDiskGB===64))'),'contains edit retains expected capacities and removes suffix');
 await evaluate('document.querySelector("input[name^=removeAssociations]").checked=true');await save();
 await wait('document.body.innerText.includes("associations saved")','remove contains');
 assert(await evaluate('fetch("?node=fogassetmanagement&sub=list&download=configuration").then(r=>r.json()).then(c=>!c.rules.some(r=>r.type==="FIXTURE-S7010"))'),'contains association removed through unified editor');
 await control('hidden-hosts');await send('Page.navigate',{url:origin+'/?node=fogassetmanagement&sub=list&view=mappings'});
 await wait(modelGridReady + ' && $("#asset-model-table").DataTable().page.info().recordsTotal===0','empty scoped model grid');
 assert(await evaluate('document.querySelectorAll("#asset-model-table_wrapper").length===1'),'empty native model table initializes without placeholder/column errors');
 await control('denied');await send('Page.navigate',{url:origin+'/?node=fogassetmanagement&sub=list&view=mappings'});
 await wait(modelGridReady,'view-only grid');
 assert(await evaluate('!document.querySelector("#asset-type-form") && !document.querySelector("[data-asset-add]") && $("#asset-model-table").DataTable().columns().count()===7'),'view-only users retain the native model table without edit controls');
 }
 assert(errors.length===0,'no browser JavaScript exceptions');
 assert(cspErrors.length===0,'no CSP violations during direct loads, native AJAX navigation and form workflows');
}catch(error){
 failure=error;
 await captureFailureEvidence?.();
}finally{
 const exitedBeforeCleanup={chrome:browser?.exit??null,php:server?.exit??null};
 const stopped=await cleanup();
 process.off('SIGINT',onSignal);
 process.off('SIGTERM',onSignal);
 if(!stopped) failure??=Error('Fixture process cleanup failed');
 if(failure){
   let message=String(failure.message).split(path.sep).join('/');
   for(const directory of [work,project,reference,path.dirname(chrome),path.dirname(php)]) {
     message=message.replaceAll(directory.split(path.sep).join('/'),'[local path]');
   }
   const evidence={...diagnostics,phase,startupMs,exitedBeforeCleanup,cleanupSucceeded:stopped,
     startupFailure:failure instanceof StartupError ? failure.reason : null,
     chrome:processDiagnostics(browser),php:processDiagnostics(server),
     browserExceptions:errors.length,
     exceptions:errors.slice(0,5).map(error=>({...error,description:error.description
       .replace(/(?:https?:\/\/[^\s)]+|file:\/\/[^\s)]+)/g,'[url]')})),cspErrors:cspErrors.length};
   console.error(phase+': '+message.slice(0,1600));
   console.error(JSON.stringify(evidence));
   if(process.env.ASSET_BROWSER_DIAGNOSTICS){
     fs.writeFileSync(process.env.ASSET_BROWSER_DIAGNOSTICS,JSON.stringify(evidence,null,2));
   }
   process.exitCode=1;
 }
}
