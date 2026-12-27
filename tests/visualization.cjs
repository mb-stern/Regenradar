const {readFileSync} = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const palette = JSON.parse(readFileSync(__dirname + '/../RGR/radar-palette.json', 'utf8'));
const source = readFileSync(process.argv[2] || '/tmp/regenradar-test.js', 'utf8');
function extract(start, end) { return source.slice(source.indexOf(start), source.indexOf(end, source.indexOf(start))); }
const calls = [];
const context = vm.createContext({
    wrRadarReady:true, wrVisible:()=>true, Math, Number, console, setTimeout:() => 1, clearTimeout() {}, wrRadarPayload:null,
    wrColors:null, wrFrames:[], wrRadarLayer:null,
    document: {visibilityState: 'hidden', getElementById() { return null; }},
    wrMap: {attributionControl: {
        addAttribution(value) { calls.push(['add', value]); },
        removeAttribution(value) { calls.push(['remove', value]); }
    }},
    wrAnimationTimer: null, wrConfig: {enableAutoplay: true, radarPalette: palette},
    wrStopAnimation() {}, wrPruneRadarLayerCache() {}, wrSetText() {},
    wrRadarCacheKey(f) { return String(f.time); }, wrShowFrame() {},
    wrPlayAnimation() { calls.push(['play']); }
});
vm.runInContext(extract('let wrLastImage', 'function wrSetPlayState('), context);
vm.runInContext(extract('const wrPending', 'function wrAttachTileDebug('), context);
vm.runInContext(extract('function wrMeteoswissLatitude(', 'async function wrBuildMeteoswissImage('), context);
vm.runInContext(extract('function wrLv95FromWgs84(', 'function wrMeteoswissColor('), context);
vm.runInContext(extract('function wrRadarColor(', '// Leaflet imageOverlay'), context);
vm.runInContext(extract('function wrRenderRadar(', 'function wrHandlePayload('), context);
const lat = context.wrMeteoswissLatitude(0, 1, 43.619, 49.3744);
const mercator = d => Math.log(Math.tan(Math.PI / 4 + d * Math.PI / 360));
assert.ok(Math.abs(mercator(lat) - (mercator(43.619) + mercator(49.3744)) / 2) < 1e-12);
assert.ok(Math.abs(lat - (43.619 + 49.3744) / 2) > 0.05, 'must correct linear latitude interpolation');
const [east, north] = context.wrLv95FromWgs84(46.95108, 7.438637);
assert.ok(Math.abs(east - 2600000) < 2 && Math.abs(north - 1200000) < 2, 'Swiss projection reference');
for (const n of [NaN, 0, -9999]) assert.deepEqual(Array.from(context.wrMeteoswissColor(n)), [0, 0, 0, 0]);
context.wrRenderRadar({provider: 'rainviewer', frames: [{time: 1}, {time: 2}]});
assert.equal(context.wrFrameIndex, 1);
assert.ok(calls.some(([op, value]) => op === 'add' && value.includes('https://www.rainviewer.com/')));
assert.ok(!calls.some(([op]) => op === 'play'), 'hidden visualization must not autoplay');
context.document.visibilityState = 'visible';
context.wrRenderRadar({provider: 'rainbow', snapshot: 2, frames: [{time: 1}, {time: 2}, {time: 3}]});
assert.equal(context.wrFrameIndex, 1, 'Rainbow starts at current snapshot');
assert.ok(calls.some(([op]) => op === 'play'));
assert.ok(calls.some(([op, value]) => op === 'remove' && value.includes('rainviewer.com')));
context.wrRenderRadar({provider: 'meteoswiss', frames: []});
assert.equal(context.wrFrames.length, 0);
console.log('PASS Mercator sampling, Swiss projection, nodata colors, attribution, frame selection and visibility');

// Official Universal Blue sample points, not the former invented intensity bins.
assert.equal(palette.colors.length, 128);
for (const [dbz, rgba] of [[15, [136,221,238,255]], [35, [255,238,0,255]], [50, [193,0,0,255]], [60, [255,119,255,255]]]) {
    assert.deepEqual(Array.from(context.wrRadarColor(dbz)), rgba);
    const rate = Math.pow(Math.pow(10, dbz / 10) / 200, 1 / 1.6);
    assert.deepEqual(Array.from(context.wrMeteoswissColor(rate)), rgba, 'mm/h must use the same palette after Z-R conversion');
}
console.log('PASS official palette and physical conversion');

const now = Math.floor(Date.now()/1000);
context.wrRenderRadar({provider:'rainbow', snapshot:now-3600, frames:[{time:now+3600}]});
assert.match(context.wrFrameTime({time:now+3600}), /Veraltet/);
context.wrRenderRadar({provider:'rainbow', frames:[]});
assert.equal(context.wrFrames.length,1,'Keep last timeline on metadata failure');
console.log('PASS stale snapshot and metadata fallback');

const tileEvents = {};
const tileLayer = {on(name, callback) { tileEvents[name] = callback; }};
context.wrRadarLayer = tileLayer;
context.wrTileDebugStats = {};
context.wrRadarLoadedAtCache = {};
context.wrUpdateTileDebug = () => {};
context.wrFrameTime = () => '20:50:00';
const statusMessages = [];
context.wrSetText = (id, value) => statusMessages.push(value);
vm.runInContext(extract('function wrAttachTileDebug(', 'let wrH5Queue'), context);
context.wrAttachTileDebug(tileLayer, {time:1}, 'tile', 'test');
tileEvents.tileerror({coords:{z:7,x:65,y:44}});tileEvents.load();
assert.equal(tileLayer.wrLoadError, true);
assert.ok(statusMessages.at(-1).includes('nicht erreichbar'), 'Failed tile set must not appear as dry weather');
tileEvents.tileload({coords:{z:7,x:65,y:44}});tileEvents.load();
assert.equal(tileLayer.wrLoadError, false);
assert.equal(statusMessages.at(-1), '20:50:00', 'Successful retry clears the error');
const coords = {z:7,x:65,y:44};
tileEvents.tileerror({coords, error:{rainbowMessage:'Rainbow: Monatskontingent erschöpft'}});
tileEvents.tileload({coords:{...coords,x:66}});
tileEvents.load();
assert.match(statusMessages.at(-1), /Monatskontingent/);
tileEvents.tileload({coords});
tileEvents.load();
assert.equal(statusMessages.at(-1),'20:50:00');
context.wrRenderRadar({provider:'rainbow',frames:[],error:'Rainbow: API-Schlüssel ungültig'});
assert.match(statusMessages.at(-1), /ungültig/);
context.wrRenderRadar({provider:'rainbow',frames:[{time:1}],snapshot:1});
tileEvents.load();
assert.equal(statusMessages.at(-1),'20:50:00');
console.log('PASS tile failure visibility, Rainbow errors and recovery');

// A success on another tile or later viewport must not clear an unresolved failure.
tileEvents.tileload({coords:{z:7,x:64,y:44}});
tileEvents.tileerror({coords:{z:7,x:65,y:44}});
tileEvents.tileload({coords:{z:7,x:66,y:44}});
tileEvents.load();
assert.equal(tileLayer.wrLoadError, true, 'Partial failures must be eligible for retry');
tileEvents.tileload({coords:{z:7,x:67,y:44}});
tileEvents.load();
assert.equal(tileLayer.wrLoadError, true, 'Unrelated successful requests must preserve the failure');
tileEvents.tileload({coords:{z:7,x:65,y:44}});
tileEvents.load();
assert.equal(tileLayer.wrLoadError, false, 'Only a successful retry of the failed tile clears its failure');
tileEvents.tileerror({coords:{z:7,x:65,y:44}});
tileEvents.tileunload({coords:{z:7,x:65,y:44}});
assert.equal(tileLayer.wrLoadError, false, 'An unloaded tile no longer leaves a hole in the current viewport');
tileEvents.tileerror({coords:{z:7,x:65,y:44}});
tileEvents.tileload({coords:{z:7,x:66,y:44}});
tileEvents.load();
console.log('PASS partial tile failure tracking by coordinates across load cycles');

const healthy = {wrLoadError: false};
const failed = {wrLoadError: true};
const removedLayers = [];
context.wrMap.removeLayer = layer => removedLayers.push(layer);
context.wrRadarLayerCache = {healthy, failed, partial:tileLayer};
context.wrRadarObjectUrlCache = {};
context.wrRadarLoadedAtCache = {healthy: 'time', failed: 'time', partial: 'time'};
context.wrRadarLayer = failed;
vm.runInContext(extract('function wrPruneRadarLayerCache(', 'function wrShowFrame('), context);
context.wrPruneRadarLayerCache({healthy:true, failed:true, partial:true});
assert.equal(context.wrRadarLayerCache.healthy, healthy, 'Keep successful layers cached');
assert.equal(context.wrRadarLayerCache.failed, undefined, 'Failed layers must be rebuilt even if the snapshot is unchanged');
assert.equal(context.wrRadarLayer, null);
assert.equal(removedLayers.length, 2);
assert.equal(context.wrRadarLayerCache.partial, undefined, 'Partially loaded layers must also be evicted for retry');
assert.equal(context.wrRadarLoadedAtCache.partial, undefined);
assert.equal(context.wrRadarLoadedAtCache.failed, undefined);
console.log('PASS retry unchanged frames after tile failure without discarding healthy cache');

let reloadRequests = 0;
context.window = {location:{reload(){reloadRequests++;}}};
context.wrRenderLegend = () => {};
context.wrSetTileDebugVisible = () => {};
vm.runInContext(extract('function wrHandlePayload(', 'function handleMessage('), context);
context.wrHandlePayload({type:'reload',data:{config:context.wrConfig}});
assert.equal(reloadRequests, 1, 'HTML reload must refresh the embedded document, not only map configuration');
console.log('PASS original HTML reload behavior restored');

// Simulate throttling and failures without making upstream requests.
const delays = [];
const scheduler = vm.createContext({
    wrRadarReady:true, wrVisible:()=>true, wrSlowStartUntil:0, document:{visibilityState:'visible'}, setTimeout(fn,ms){delays.push(ms);return 1;},
    clearTimeout(){}, wrRadarLayer:null, wrShowStatus(){}, wrMap:{removeLayer(){}},
    wrRadarObjectUrlCache:{}, wrRadarLoadedAtCache:{}, wrRadarLayerCache:{}
});
vm.runInContext(extract('const wrPending', 'function wrAttachTileDebug('), scheduler);
vm.runInContext(`
    wrRequests.push(...Array(90).fill(Date.now()));
    wrJobs.push({url:'tile'});
    wrPump();
`, scheduler);
assert.ok(delays[0] > 59000 && delays[0] <= 60000);
assert.equal(vm.runInContext('wrJobs.length',scheduler), 1);
vm.runInContext(`
    wrRadarLayer = {};
    for(let i=0;i<4;i++) {
        wrRetries.set('a',i);
        wrRadarLayer.wrRetryTimer=null;
        wrRetry(wrRadarLayer,{},'a');
    }
`,scheduler);
assert.deepEqual(delays.slice(1),[5000,15000,60000]);
console.log('PASS RainViewer rolling limit and bounded retry schedule');

(async () => {
    const events = {};
    const layer = {on(name,fn){events[name]=fn;},fire(name){events[name]();}};
    const cleanup = [];
    const h5 = {
        ready:Promise.resolve({FS:{writeFile(){},unlink(path){cleanup.push(path);}}}),
        File:class {get(){throw Error('damaged dataset');} close(){cleanup.push('closed');}}
    };
    Object.assign(context, {h5wasm:h5, wrH5ReadyPromise:null, AbortController,
        fetch:async()=>({ok:true,arrayBuffer:async()=>new ArrayBuffer(1)}),
        wrRadarLayer:layer, wrRadarPayload:{provider:'meteoswiss'}});
    context.window.h5wasm=h5;
    context.document.createElement=()=>({});
    vm.runInContext(extract('let wrH5Queue', 'let wrColors') + extract('function wrGetH5Module(', 'function wrLv95FromWgs84(')
        + extract('async function wrBuildMeteoswissImage(', 'function wrBuildRadarLayer('),context);
    const frame={time:123,url:'fake'};
    context.wrAttachTileDebug(layer,frame,'image','ms');
    context.wrQueueImage(frame,layer,'ms');
    events.load();
    assert.equal(layer.wrLoading,true,'Transparent placeholder cannot complete a frame');
    await vm.runInContext('wrH5Queue',context);
    assert.deepEqual(cleanup,['closed','/tmp/rzc-123.h5']);
    assert.ok(layer.wrLoadError && layer.wrRetryTimer,'Broken HDF5 frame must be retried');
    console.log('PASS damaged HDF5, placeholder, cleanup and retry');
})().catch(error=>{console.error(error); process.exitCode=1;});

// Advance a deterministic clock through foreground/background and reconnect events.
let clockMs = 100000, seq = 0, attempts = 0, renders = 0;
const pending = new Map();
function advance(ms) {
    const end = clockMs + ms;
    while (pending.size) {
        const [id, task] = [...pending].sort((a,b)=>a[1].at-b[1].at)[0];
        if (task.at > end) break;
        pending.delete(id);
        clockMs = task.at;
        task.fn();
    }
    clockMs = end;
}
const timer = vm.createContext({
    document:{visibilityState:'visible'}, window:{}, navigator:{onLine:true}, Date:{now:()=>clockMs},
    wrRadarRefreshTimer:null, wrRadarReady:false, wrSlowStartUntil:0, wrConfig:{},
    setTimeout(fn,ms){pending.set(++seq,{fn,at:clockMs+ms});return seq;},
    clearTimeout(id){pending.delete(id);}, wrStopAnimation(){}, wrMap:null, wrInitMap(){}, wrSetText(){},
    wrRenderRadar(){renders++;}, wrPump(){},
    requestAction(name,value){
        assert.equal(name,'RefreshRadar'); assert.equal(value,true);
        attempts++;
        if(attempts===1)throw Error('disconnected');
        if(attempts===2)return false;
    }
});
vm.runInContext(extract('function wrHandlePayload(', 'function handleMessage(')
    +extract('const WR_RADAR_REFRESH_MS','function wrPlaceControlsOnPhone('),timer);
const sync=timer.wrHandleRadarVisibilityChange;
const reply=()=>timer.wrHandlePayload({type:'radar',data:{frames:[]}});
timer.wrRenderWeather=()=>{};
const init=updatedAt=>timer.wrHandlePayload({type:'init',data:{radar:{updatedAt,frames:[{time:1}]}}});
init(40); // Exactly 60 seconds old, must refresh.
timer.document.visibilityState='hidden';sync();advance(3000);
assert.equal(attempts,0);
timer.document.visibilityState='visible';sync();sync();assert.equal(attempts,1,'Start immediately, only once');
advance(4999);assert.equal(attempts,1);
advance(1);assert.equal(attempts,2);
advance(15000);assert.equal(attempts,3);
assert.equal(timer.wrRadarReady,false);
reply();assert.equal(timer.wrRadarReady,true);
assert.equal(renders,1);
vm.runInContext('wrInView=false',timer);sync();advance(3000);
vm.runInContext('wrInView=true',timer);sync();assert.equal(timer.wrRadarReady,true);
assert.equal(attempts,3,'Recent radar data remains valid after resuming');
advance(56999);assert.equal(attempts,3);
advance(1);assert.equal(attempts,4);
advance(15000);assert.equal(timer.wrRadarReady,false,'No reply');
advance(5000);assert.equal(attempts,5);
timer.navigator.onLine=false;sync();reply();advance(70000);
assert.equal(attempts,5);
assert.equal(timer.wrRadarReady,false);
timer.navigator.onLine=true;sync();advance(2000);assert.equal(attempts,6);
timer.document.visibilityState='hidden';sync();
timer.document.visibilityState='visible';sync();advance(2500);
assert.equal(attempts,6,'In-flight request must survive a fast resume without a duplicate');
reply();assert.equal(pending.size,1);
timer.wrStopRadarRefreshTimer();
init((clockMs-15000)/1000);
const before=renders;
sync();
assert.equal(renders,before+1,'Fresh initial data must render synchronously');
assert.equal(attempts,6,'Skip redundant request');
advance(44999);assert.equal(attempts,6);
advance(1);assert.equal(attempts,7);
console.log('PASS immediate start, visibility, duplicate suppression, transport retries and 60-second refresh');
