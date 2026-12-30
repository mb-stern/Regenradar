// Requires a local Chromium CDP endpoint and a downloaded Leaflet 1.9.4 script.
// node tests/browser.cjs /tmp/regenradar-test.js /tmp/leaflet.js
const {readFileSync} = require('node:fs');
(async () => {
    const source = readFileSync(process.argv[2] || '/tmp/regenradar-test.js', 'utf8');
    const theme = source.slice(source.indexOf('function wrFollowTheme('), source.indexOf('function wrInitMap('));
    if (theme.includes('matchMedia')) throw Error('Theme must only use Symcon colors');
    const functions = source.slice(source.indexOf('function wrRadarColor('), source.indexOf('// Leaflet imageOverlay'));
    const tileFunctions = source.slice(source.indexOf('const wrPending'), source.indexOf('function wrAttachTileDebug(')) + source.slice(source.indexOf('function wrBuildRadarLayer('), source.indexOf('function wrRadarCacheKey('));
    const legendFunctions = source.slice(source.indexOf('function wrEscapeHtml('), source.indexOf('function wrRenderWeather('));
    const payloadFunction = source.slice(source.indexOf('function wrHandlePayload('), source.indexOf('function handleMessage('))
        .replace('window.location.reload();', 'testReloadCount++;'); // Observe a navigation request without destroying the test page.
    const palette = readFileSync(__dirname + '/../RGR/radar-palette.json', 'utf8');
    const leaflet = readFileSync(process.argv[3] || '/tmp/leaflet.js', 'utf8');
    const viewport = 'window.count=0;let wrRadarRefreshTimer=null,wrRadarReady=false,wrConfig={},wrMap=null;function wrStopAnimation(){} function wrInitMap(){} function requestAction(){window.count++;}\n'
        +source.slice(source.indexOf('const WR_RADAR_REFRESH_MS'),source.indexOf('function wrPlaceControlsOnPhone('))
        +source.slice(source.indexOf("document.addEventListener('visibilitychange', wrHandleRadarVisibilityChange)"));
    const html = `<html><body><div id="wetterradar-root"></div><pre id="result">PENDING</pre><div id="wr-legend"></div><span id="wr-frame-time"></span><script>${leaflet}</script><script>
let wrConfig={radarPalette:${palette},radarProvider:"rainviewer",radarMaxZoom:18};
${theme}
${functions}
${tileFunctions}
${legendFunctions}
${payloadFunction}
const wrRadarPayload={provider:'rainbow'};
function wrRadarCacheKey(){return 'test';} function wrAttachTileDebug(layer){return layer;}
let testReloadCount=0, wrRadarReady=true, wrSlowStartUntil=0;
function wrVisible(){return true;}
let wrAnimationTimer=null, wrColors=null, wrData, wrBaseLayer, removed=0, refreshes=0, actions=[], failAction=false;
const initialCenter={lat:47.3,lng:8.5};
function makeMap() {return {getCenter:()=>initialCenter,getZoom:()=>15,remove:()=>removed++,setView:(center,zoom)=>{
 if(center.lat!==initialCenter.lat || center.lng!==initialCenter.lng || zoom!==15)throw Error('Map position lost');
}};}
let wrMap=makeMap();
function wrStopAnimation() {} function wrStopRadarRefreshTimer() {}
function wrStartRadarRefreshTimer() { refreshes++; }
function wrClearRadarLayers() {} function wrSetTileDebugVisible() {}
function wrInitMap() {wrMap=makeMap();} function wrRenderWeather() {} function wrRenderRadar() {}
function wrSetText(id,text) {document.getElementById(id).textContent=text;}
function requestAction(ident,value) {if(ident==='RainbowTile'){
 const req=JSON.parse(value);
 if(req.snapshot!==123 || req.offset!==0 || req.z!==0)throw Error('Invalid tile request');
 setTimeout(()=>wrHandlePayload({type:'tile',data:{id:req.id,status:200,png:input.toDataURL().split(',')[1]}}),750);
 return Promise.resolve(true);
}if(failAction)throw Error('Test transport failure');actions.push([ident,value]);}
async function testViewport(){
 const frame=document.createElement('iframe');
 frame.style.cssText='position:fixed;left:0;top:120vh;width:300px;height:300px;border:none';
 document.body.appendChild(frame);
 const doc=frame.contentDocument;
 doc.body.style.margin='0';
 doc.body.innerHTML='<div id="wetterradar-root" style="height:100vh"></div>';
 const script=doc.createElement('script');
 script.textContent=${JSON.stringify(viewport)};
 doc.body.appendChild(script);
 const wait=()=>new Promise(resolve=>setTimeout(resolve,200));
 await wait();
 if(frame.contentWindow.count!==0)throw Error('Radar started below viewport');
 frame.style.top='100vh';
 await wait();
 if(frame.contentWindow.count!==0)throw Error('Radar started at boundary');
 frame.style.top='0';
 await wait();
 if(frame.contentWindow.count!==1)throw Error('Expected one refresh when visible');
 frame.style.top='120vh';
 await wait();
 if(frame.contentWindow.wrVisible())throw Error('Radar still visible after scroll');
 frame.remove();
}
async function testTheme() {
 const root=document.getElementById('wetterradar-root');
 const style=document.documentElement.style;
 async function check(light) {
  await Promise.resolve();
  if(root.classList.contains('wr-light')!==light)throw Error('Wrong theme: '+light);
 }
 style.setProperty('--card-color','#fff');
 wrFollowTheme();
 await check(true);
 style.setProperty('--card-color','rgb(32, 40, 48)');
 await check(false);
 const sheet=document.createElement('style');
 document.head.appendChild(sheet);
 sheet.textContent=':root { --card-color: #fefefe !important }';
 await check(true);
 sheet.remove();
 style.removeProperty('--card-color');
 document.body.style.setProperty('--content-color','#fff');
 await check(false);
 document.body.style.setProperty('--content-color','#111');
 await check(true);
 document.body.style.removeProperty('--content-color');
 await check(true);
 style.setProperty('--card-color','#111');
 await check(false);
 style.removeProperty('--card-color');
 await check(false);
 if(actions.length || testReloadCount)throw Error('Theme must not reload the map');
}
function testProviders() {
 const legend={type:'entries',provider:'RainViewer',title:'Universal Blue',entries:[],note:'Approximate'};
 wrRenderLegend(legend);
 for(const provider of ['rainbow','meteoswiss','rainviewer']) {
  const select=document.querySelector('.wr-provider-select');select.value=provider;select.dispatchEvent(new Event('change'));
  if(!select.disabled || JSON.stringify(actions.at(-1))!==JSON.stringify(['SetRadarProvider',provider]))throw Error('Switch action missing');
  wrHandlePayload({type:'reload',data:{config:{...wrConfig,radarProvider:provider,legend},weather:{},radar:{provider,frames:[]}}});
  const updated=document.querySelector('.wr-provider-select');
  if(updated.value!==provider || updated.disabled)throw Error('Selection not restored');
 }
 if(testReloadCount!==3)throw Error('Expected the original HTML reload request');
 failAction=true;const select=document.querySelector('.wr-provider-select');select.value='rainbow';select.dispatchEvent(new Event('change'));
 if(select.disabled || select.value!=='rainviewer' || !document.getElementById('wr-frame-time').textContent.includes('fehlgeschlagen'))throw Error('Switch recovery failed');
}
const input=document.createElement('canvas');input.width=3;input.height=1;
const ctx=input.getContext('2d'), pixels=ctx.createImageData(3,1);
pixels.data.set([193,0,0,255,193,0,0,255,0,0,0,0]);ctx.putImageData(pixels,0,0);
const layer=wrBuildRadarLayer({time:123,snapshot:123,offset:0});layer._tileZoom=0;
layer.createTile({x:0,y:0,z:0},async (error,tile)=>{
 try {
  if(error)throw error;
  if(!(tile instanceof HTMLImageElement) || tile.crossOrigin!==null)throw Error('Rainbow must use native image tiles without Canvas/CORS');
  await testViewport();
  await testTheme();
  testProviders();
  document.getElementById('result').textContent='PASS offscreen iframe, automatic theme switching, real Chromium + Leaflet native Rainbow tiles and provider selection/reload/recovery';
 } catch(e){document.getElementById('result').textContent='FAIL '+e.message;}
});
</script></body></html>`;
    const base = process.argv[4] || 'http://127.0.0.1:9222';
    const browser = await (await fetch(base + '/json/version')).json();
    const ws = new WebSocket(browser.webSocketDebuggerUrl);
    await new Promise(resolve => ws.addEventListener('open', resolve, {once: true}));
    let id = 0;
    const pending = new Map();
    ws.addEventListener('message', event => {
        const message = JSON.parse(event.data);
        if (pending.has(message.id)) {
            pending.get(message.id)(message);
            pending.delete(message.id);
        }
    });
    const send = (method, params = {}, sessionId) => new Promise(resolve => {
        pending.set(++id, resolve);
        ws.send(JSON.stringify({id, method, params, sessionId}));
    });
    let target;
    try {
        const created = await send('Target.createTarget', {url: 'about:blank'});
        target = created.result.targetId;
        const attached = await send('Target.attachToTarget', {targetId: target, flatten: true});
        const session = attached.result.sessionId;
        const frame = await send('Page.getFrameTree', {}, session);
        await send('Page.setDocumentContent', {frameId: frame.result.frameTree.frame.id, html}, session);
        for (let i = 0; i < 40; i++) {
            await new Promise(resolve => setTimeout(resolve, 250));
            const result = await send('Runtime.evaluate', {expression: "document.getElementById('result')?.textContent", returnByValue: true}, session);
            const value = result.result?.result?.value;
            if (value && value !== 'PENDING') {
                if (!value.startsWith('PASS')) throw new Error(value);
                console.log(value);
                return;
            }
        }
        throw new Error('Browser rendering timed out');
    } finally {
        if (target) await send('Target.closeTarget', {targetId: target});
        ws.close();
    }
})().catch(error => {console.error(error); process.exitCode = 1;});
