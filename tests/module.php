<?php
// Run with PHP CLI; these host doubles do not replace an IP-Symcon integration test.
class IPSModuleStrict
{
    public array $buffers = [];
    protected function GetBufferList() { return array_keys($this->buffers); }
    protected function GetBuffer($name) { return $this->buffers[$name] ?? ''; }
    protected function SetBuffer($name, $value) { $this->buffers[$name] = $value; return true; }
    protected function UpdateFormField($name, $field, $value) { $this->formUpdates[$name][$field] = $value; }
    public array $formUpdates = [];
    public array $timers = [];
    public array $values = [];
    protected function RegisterTimer($id, $ms, $script) { $this->timers[$id] = $ms; }
    protected function SetTimerInterval($id, $ms) { $this->timers[$id] = $ms; }
    protected function RegisterVariableBoolean($id, ...$args) { $this->values[$id] ??= false; }
    protected function RegisterVariableFloat($id, ...$args) { $this->values[$id] ??= 0.0; }
    protected function RegisterVariableInteger($id, ...$args) { $this->values[$id] ??= 0; }
    protected function RegisterVariableString($id, ...$args) { $this->values[$id] ??= ''; }
    protected function GetIDForIdent($id) { return isset($this->values[$id]) ? 1 : false; }
    protected function GetValue($id) { return $this->values[$id]; }
    protected function SetValue($id, $value) { $this->values[$id] = $value; }
    public int $InstanceID = 12345;
    public array $properties = [];
    public array $attributes = [];
    public array $calls = [];
    public array $messages = [];
    public function Create(): void { $this->calls[] = 'parent::Create'; }
    public function ApplyChanges(): void { $this->calls[] = 'parent::ApplyChanges'; }
    protected function RegisterPropertyInteger($name, $value) { $this->properties[$name] = $value; }
    protected function RegisterPropertyString($name, $value) { $this->properties[$name] = $value; }
    protected function RegisterPropertyBoolean($name, $value) { $this->properties[$name] = $value; }
    protected function RegisterAttributeString($name, $value) { $this->attributes[$name] = $value; }
    protected function ReadPropertyInteger($name) { return $this->properties[$name]; }
    protected function ReadPropertyString($name) { return $this->properties[$name]; }
    protected function ReadPropertyBoolean($name) { return $this->properties[$name]; }
    protected function ReadAttributeString($name) { return $this->attributes[$name]; }
    protected function WriteAttributeString($name, $value) { $this->attributes[$name] = $value; }
    protected function SetVisualizationType($value) { $this->calls[] = ['visualization', $value]; }
    protected function UpdateVisualizationValue($value) { $this->messages[] = json_decode($value, true, 512, JSON_THROW_ON_ERROR); }
    protected function SendDebug(...$args) {}
}
function IPS_SemaphoreEnter($name, $timeout) { return true; }
function IPS_SemaphoreLeave($name) {}
function IPS_GetInstanceListByModuleID($id) { return isset($GLOBALS['testLocation']) ? [50001] : []; }
function IPS_GetProperty($id, $name) { return json_encode($GLOBALS['testLocation']); }
function IPS_SetProperty($id, $name, $value) {
    global $module;
    check($id === $module->InstanceID, 'Wrong target instance');
    $module->properties[$name] = $value;
}
function IPS_ApplyChanges($id) {
    global $module;
    check($id === $module->InstanceID, 'Wrong target instance');
    $module->ApplyChanges();
}
function IPS_RunScriptTextEx(string $script, array $params): bool {
    if (!empty($GLOBALS['rejectWorker'])) return false;
    $GLOBALS['workers'][] = [$script, $params];
    return true;
}
function runWorker($instance): void {
    check(count($GLOBALS['workers']) === 1, 'Exactly one pending request');
    [$script, $params] = array_shift($GLOBALS['workers']);
    check($params['RadarID'] === $instance->InstanceID, 'Correct instance');
    check(!str_contains(json_encode($params), 'TEST_KEY'), 'No API key in worker arguments');
    if (isset($params['RadarTile'])) {
        check($script === 'RGR_SendRainbowTile($_IPS["RadarID"], $_IPS["RadarTile"]);', 'Static tile worker');
        $instance->SendRainbowTile($params['RadarTile']);
    } else {
        check($script === 'RGR_UpdateRadar($_IPS["RadarID"]);', 'Static metadata worker');
        $instance->UpdateRadar();
    }
}
function requestTile($instance, string $tile): void {
    $before = count($instance->requests);
    $instance->RequestAction('RainbowTile', $tile);
    check(count($instance->requests) === $before, 'No HTTP in tile action');
    runWorker($instance);
}
function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
if (($argv[1] ?? '') === 'fullscreen') define('INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN', 2);
require __DIR__ . '/../RGR/module.php';
$module = new Regenradar();
$module->Create();
$type = defined('INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN') ? 2 : 1;
check(array_slice($module->calls, 0, 2) === ['parent::Create', ['visualization', $type]], 'Create must enable supported visualization after parent');
$module->properties['RadarProvider'] = 'rainbow'; // Exercise missing-key handling without remote calls.
for ($i = 0; $i < 2; $i++) {
    $module->calls = [];
    $module->ApplyChanges();
    check(array_slice($module->calls, 0, 2) === ['parent::ApplyChanges', ['visualization', $type]], 'ApplyChanges must restore visualization after parent');
    $last = end($module->messages);
    check($last['type'] === 'reload' && $last['data']['radar']['error'] === 'Rainbow API-Key fehlt', 'ApplyChanges reload/error payload');
}
$form = json_decode($module->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
check(count($form['elements']) > 0, 'Configuration form missing');
check(!str_contains(json_encode($form), '"name":"Theme"'), 'Theme follows Symcon automatically');
$mapConfig = new ReflectionMethod(Regenradar::class, 'BuildClientConfig');
check($module->properties['MapStyle'] === 'street', 'Preserve Street default');
$street = $mapConfig->invoke($module)['mapTileUrl'];
foreach (['ofm-auto', 'ofm-dark', 'ofm-fiord'] as $legacy) {
    $module->properties['MapStyle'] = $legacy;
    check(!str_contains(json_encode($form), $legacy), 'Removed style still selectable');
    check($mapConfig->invoke($module)['openFreeMapStyle'] === 'positron', 'Legacy style uses Positron');
    $legacyForm = json_decode($module->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
    $items = array_merge(...array_column($legacyForm['elements'], 'items'));
    check(array_column($items, 'value', 'name')['MapStyle'] === 'ofm-positron', 'Form shows Positron');
}
foreach (['liberty', 'bright', 'positron'] as $style) {
    $module->properties['MapStyle'] = 'ofm-' . $style;
    check(str_contains(json_encode($form), '"value":"ofm-' . $style . '"'), 'Missing OpenFreeMap option ' . $style);
    $map = $mapConfig->invoke($module);
    check($map['openFreeMapStyle'] === $style && $map['mapTileUrl'] === $street, 'Vector style and Street fallback');
}
foreach (['ofm-unknown', 'topo', 'natgeo', 'satellite', 'hot', 'osmfr', 'opentopo', 'street'] as $style) {
    $module->properties['MapStyle'] = $style;
    $map = $mapConfig->invoke($module);
    check($map['openFreeMapStyle'] === null && !empty($map['mapTileUrl']), 'Raster style ' . $style);
}
$buttons = array_values(array_filter($form['actions'], static fn(array $item): bool => $item['type'] === 'Button'));
check(!$buttons, 'No manual connection button');
check(str_contains(json_encode($form, JSON_UNESCAPED_UNICODE), 'API-Schlüssel fehlt'), 'Missing key shown automatically');
try { $module->RequestAction('SetRadarProvider', 'invalid'); throw new RuntimeException('Invalid provider accepted'); }
catch (Exception $e) { check(str_contains($e->getMessage(), 'Ungültiger Radar-Provider'), 'Unexpected provider error'); }
$method = new ReflectionMethod(Regenradar::class, 'BuildRainbowTileUrl');
$url = $method->invoke($module, 'precip-global', 1791889800, 14400, 8, 'test key&');
check($url === 'https://api.rainbow.ai/tiles/v1/precip-global/1791889800/14400/{z}/{x}/{y}?color=8&token=test%20key%26', 'Rainbow URL/credential encoding');
$legendMethod = new ReflectionMethod(Regenradar::class, 'BuildRadarLegendPayload');
$referenceEntries = null;
foreach (['rainviewer', 'rainbow', 'meteoswiss'] as $provider) {
    $module->properties['RadarProvider'] = $provider;
    $legend = $legendMethod->invoke($module);
    if ($referenceEntries === null) $referenceEntries = $legend['entries'];
    check($legend['entries'] === $referenceEntries, 'Provider legends must be identical');
    check(!isset($legend['note']), 'No explanatory footer in radar legend');
    check(str_starts_with($legend['entries'][0]['label'], '≈ '), 'Estimated mm/h remain marked as approximate');
    $configMethod = new ReflectionMethod(Regenradar::class, 'BuildClientConfig');
    $module->properties['Zoom'] = 18;
    $config = $configMethod->invoke($module);
    check($config['zoom'] === 18 && $config['radarMaxZoom'] === 18, 'Overzoom to 18');
}
$module->properties['RadarProvider'] = 'rainbow';
$html = $module->GetVisualizationTile();
check(str_contains($html, 'Rainbow API-Key fehlt'), 'Missing-key visualization');
preg_match_all('~<script\b[^>]*>(.*?)</script>~s', $html, $scripts);
$output = $argv[2] ?? (sys_get_temp_dir() . '/regenradar-test.js');
file_put_contents($output, implode("\n", $scripts[1]));
file_put_contents($output . ".html", $html);
echo "PASS lifecycle, configuration, provider validation, URL encoding and rendering (visualization=$type)\n";

$module->properties['RadarProvider'] = 'rainviewer';
$module->RequestAction('SetRadarProvider', ' RAINBOW ');
check($module->properties['RadarProvider'] === 'rainbow', 'Provider action must update configuration');
$last = end($module->messages);
check($last['type'] === 'reload' && $last['data']['config']['radarProvider'] === 'rainbow', 'Provider switch must send the new configuration');
echo "PASS provider switch action and updated visualization payload\n";

check(!isset($module->properties['RadarRefreshSeconds']), 'No configurable radar interval');
check(!str_contains(json_encode($form), 'RadarRefreshSeconds'), 'No interval field in the form');
foreach (['rainviewer', 'rainbow', 'meteoswiss'] as $provider) {
    $module->properties['RadarProvider'] = $provider;
    check(!isset($configMethod->invoke($module)['radarRefreshSeconds']), 'Interval is fixed in the visualization');
}
echo "PASS fixed radar interval for every provider\n";

class RainbowDiagnosticFixture extends Regenradar
{
    public array $responses = [];
    public array $requests = [];
    public array $debug = [];
    protected function HttpGetResult(string $url, array $headers = [], int $timeout = 10): array
    {
        $this->requests[] = ['url' => $url, 'headers' => $headers];
        if (!$this->responses) throw new RuntimeException('Unexpected HTTP request');
        return array_shift($this->responses);
    }
    protected function SendDebug(...$args) { $this->debug[] = $args; }
}
$diagnostic = new RainbowDiagnosticFixture();
$diagnostic->Create();
check(str_contains($diagnostic->CheckRainbowConnection(), 'API-Key fehlt'), 'Missing key diagnostic');
check($diagnostic->requests === [], 'No HTTP call without a configured key');
$diagnostic->properties['RainbowApiKey'] = 'TEST_KEY_DO_NOT_PRINT';
foreach ([401 => 'abgelehnt', 403 => 'verweigert', 404 => 'nicht verfügbar', 429 => 'Anfragelimit', 503 => 'Anbieterfehler', 0 => 'Timeoutfehler'] as $status => $reason) {
    $diagnostic->responses = [['status' => $status, 'error' => $status === 0 ? 28 : 0, 'body' => 'TEST_KEY_DO_NOT_PRINT']];
    $result = $diagnostic->CheckRainbowConnection();
    check(str_contains($result, $reason), 'Diagnostic must classify snapshot failures');
    check(!str_contains($result, 'TEST_KEY_DO_NOT_PRINT'), 'Diagnostic must not expose response bodies or keys');
}
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLbtAAAAABJRU5ErkJggg==');
$diagnostic->responses = [
    ['status' => 200, 'error' => 0, 'body' => '{"snapshot":1792957800}'],
    ['status' => 200, 'error' => 0, 'body' => $png]
];
$result = $diagnostic->CheckRainbowConnection();
check(str_contains($result, 'PNG-Bild empfangen'), 'Diagnostic must validate a real PNG response');
check(!str_contains($result, 'TEST_KEY_DO_NOT_PRINT'), 'Successful diagnostic must not expose the key');
$request = end($diagnostic->requests);
check(str_contains($request['url'], '/tiles/v1/precip-global/1792957800/0/7/64/64?color=8&token='), 'Diagnostic must test the same tile API/query authentication as the browser');
$diagnostic->responses = [
    ['status' => 200, 'error' => 0, 'body' => '{"snapshot":1792957800}'],
    ['status' => 429, 'error' => 0, 'body' => 'private response']
];
check(str_contains($diagnostic->CheckRainbowConnection(), 'Anfragelimit'), 'Tile limits must remain distinguishable from snapshot success');
$diagnostic->responses = [
    ['status' => 200, 'error' => 0, 'body' => '{"snapshot":1792957800}'],
    ['status' => 200, 'error' => 0, 'body' => 'not a PNG']
];
check(str_contains($diagnostic->CheckRainbowConnection(), 'kein gültiges PNG'), 'Invalid image response must fail');
$diagnostic->responses = [['status' => 401, 'error' => 0, 'body' => 'private response']];
$http = new ReflectionMethod(Regenradar::class, 'HttpGet');
check($http->invoke($diagnostic, 'https://api.rainbow.ai/test?token=TEST_KEY_DO_NOT_PRINT') === '', 'Failed HTTP must not become application data');
check(!str_contains(json_encode($diagnostic->debug), 'TEST_KEY_DO_NOT_PRINT'), 'HTTP debug output must redact query credentials');
echo "PASS separate snapshot/tile diagnostics, PNG validation, HTTP classifications and credential redaction\n";


// MeteoSwiss daily STAC items can exist before their first RZC asset appears.
function meteoResponse(array $assets): array {
    return ['status' => 200, 'error' => 0, 'body' => json_encode(['assets' => $assets])];
}
function meteoAsset(int $timestamp): array {
    $name = 'rzc' . gmdate('y', $timestamp) . sprintf('%03d', (int) gmdate('z', $timestamp) + 1) . gmdate('Hi', $timestamp) . 'rl.001.h5';
    return [$name => ['href' => 'https://example.invalid/' . $name]];
}
$midnight = gmmktime(0, 0, 0, (int) gmdate('m'), (int) gmdate('d'), (int) gmdate('Y'));
$previousFrame = $midnight - 300;
$meteoMethod = new ReflectionMethod(Regenradar::class, 'BuildMeteoswissPayload');
foreach ([[], ['cpc-test.h5' => ['href' => 'https://example.invalid/cpc.h5']],
    ['rzc263190000rl.001.h5' => ['href' => ''], 'rzc263190005rl.001.h5' => ['href' => []]]] as $todayAssets) {
    $fixture = new RainbowDiagnosticFixture();
    $fixture->Create();
    $fixture->responses = [meteoResponse($todayAssets), meteoResponse(meteoAsset($previousFrame))];
    $payload = $meteoMethod->invoke($fixture);
    check(count($payload['frames']) === 1 && $payload['frames'][0]['time'] === $previousFrame, 'Empty or unusable current day must fall back to yesterday');
    check(count($fixture->requests) === 2, 'Fallback must request yesterday exactly once');
    check(str_contains($fixture->requests[0]['url'], '/items/' . gmdate('Ymd', $midnight) . '-ch'), 'First STAC item must use today in UTC');
    check(str_contains($fixture->requests[1]['url'], '/items/' . gmdate('Ymd', $previousFrame) . '-ch'), 'Second STAC item must use yesterday in UTC');
}
$assets = [];
for ($i = 26; $i >= 0; $i--) $assets += meteoAsset($midnight + $i * 300);
$fixture = new RainbowDiagnosticFixture();
$fixture->Create();
$fixture->responses = [meteoResponse($assets)];
$payload = $meteoMethod->invoke($fixture);
check(count($fixture->requests) === 1, 'Current RZC assets must avoid unnecessary fallback requests');
check(count($payload['frames']) === 25 && $payload['frames'][0]['time'] === $midnight + 600 && $payload['frames'][24]['time'] === $midnight + 7800, 'Keep the latest 25 frames in chronological order');
$fixture = new RainbowDiagnosticFixture();
$fixture->Create();
$fixture->responses = [meteoResponse([]), meteoResponse([]), meteoResponse([])];
$payload = $meteoMethod->invoke($fixture);
check(count($fixture->requests) === 3 && $payload['frames'] === [] && isset($payload['error']), 'No data must produce an error after bounded fallback');
$fixture = new RainbowDiagnosticFixture();
$fixture->Create();
$fixture->responses = [
    ['status' => 404, 'error' => 0, 'body' => ''], meteoResponse([]), meteoResponse(meteoAsset($midnight - 86400 - 300))
];
$payload = $meteoMethod->invoke($fixture);
check(count($fixture->requests) === 3 && count($payload['frames']) === 1, 'Missing current item and empty yesterday must still allow the last supported fallback day');
echo "PASS MeteoSwiss rollover, missing/unusable RZC assets, UTC day selection, sorting and bounded fallback\n";

$fixture = new RainbowDiagnosticFixture();
$fixture->Create();
$yesterday = [];
for ($i = 1; $i <= 25; $i++) $yesterday += meteoAsset($midnight - $i * 300);
$fixture->responses = [meteoResponse(meteoAsset($midnight)), meteoResponse($yesterday)];
$payload = $meteoMethod->invoke($fixture);
check(array_column($payload['frames'], 'time') === range($midnight - 7200, $midnight, 300), 'Merge 25 frames across UTC midnight');
echo "PASS exact two-hour history across UTC midnight\n";
$proxy = new RainbowDiagnosticFixture();
$proxy->Create();
$proxy->properties['RadarProvider'] = 'rainbow';
$proxy->properties['RainbowApiKey'] = 'TEST_KEY_DO_NOT_PRINT';
$proxy->properties['RainbowForecastHours'] = 4;
$proxy->responses = [
    ['status' => 200, 'error' => 0, 'body' => '{"snapshot":1792957800}'],
    ['status' => 200, 'error' => 0, 'body' => $png]
];
$page = $proxy->GetVisualizationTile();
$proxy->ReloadHtml();
check(count($proxy->requests) === 0, 'Preparing or reloading a hidden tile must not contact Rainbow');
$proxy->RequestAction('RefreshRadar', true);
check(!$proxy->requests, 'No HTTP in refresh action');
runWorker($proxy);
$frames = end($proxy->messages)['data']['frames'];
check(count($proxy->requests) === 1 && count($frames) === 37, 'First visible refresh fetches metadata once');
check(str_contains($proxy->GetVisualizationTile(), '1792957800') && count($proxy->requests) === 1, 'Fresh metadata reused on reopen');
check($frames[0]['snapshot'] === 1792950600 && $frames[36]['offset'] === 14400, 'Rainbow history and forecast');
$tile = ['id'=>'a-1', 'snapshot'=>1792957800, 'offset'=>0, 'z'=>7, 'x'=>64, 'y'=>64];
$rejectWorker = true;
$proxy->RequestAction('RainbowTile', json_encode($tile));
check(end($proxy->messages)['data']['status'] === 503 && count($proxy->requests) === 1, 'Worker failure without HTTP fallback');
$rejectWorker = false;
foreach ([['x'=>128], ['z'=>13], ['offset'=>1], ['snapshot'=>123]] as $invalid) {
    requestTile($proxy, json_encode($invalid + $tile));
    check(end($proxy->messages)['data']['status'] >= 400, 'Reject tiles outside timeline or grid');
}
for ($i = 0; $i < 2; $i++) {
    requestTile($proxy, json_encode($tile));
    check(end($proxy->messages)['data']['png'] === base64_encode($png), 'Unchanged native PNG via SDK');
}
check(count($proxy->requests) === 2, 'PNG cache missed');
check(!str_contains($page . json_encode([$proxy->attributes, $proxy->messages, $proxy->debug]), 'TEST_KEY_DO_NOT_PRINT'), 'No key in HTML, messages, attributes or debug');
$proxy->responses = [['status'=>429, 'error'=>0, 'body'=>'']];
foreach ([65,66] as $x) {
    requestTile($proxy, json_encode(['x'=>$x] + $tile));
    check(end($proxy->messages)['data']['status'] === 429, 'Observe server cooldown');
}
echo "PASS Rainbow server-side tiles, cache, scope, cooldown and key isolation\n";

$budget = new RainbowDiagnosticFixture();
$budget->Create();
$budget->properties['RadarProvider'] = 'rainbow';
$budget->properties['RainbowApiKey'] = 'TEST_KEY';
$budget->buffers = ['PNG.00' => str_repeat('x', 220000), 'PNG.ff' => 'old', 'unrelated' => 'keep'];
$budget->responses = [['status'=>200, 'error'=>0, 'body'=>'{"snapshot":1792957800}']];
$budget->ApplyChanges();
check(!$budget->requests, 'ApplyChanges does not fetch radar metadata');
$budget->UpdateRadar();
check($budget->buffers['PNG.00'] === '' && $budget->buffers['PNG.ff'] === '' && $budget->buffers['unrelated'] === 'keep', 'Clear legacy PNGs only');
$small = str_pad($png, 2900, 'x');
$budget->responses = array_fill(0, 128, ['status'=>200, 'error'=>0, 'body'=>$small]);
for ($x = 0; $x < 128; $x++) {
    requestTile($budget, json_encode(['x'=>$x] + $tile));
    check(end($budget->messages)['data']['status'] === 200, 'Tile delivery under cache pressure');
    check(array_sum(array_map('strlen', $budget->buffers)) < 100000, 'Total buffer budget exceeded');
}
$before = $budget->buffers;
$large = str_pad($png, 48000, 'x');
$budget->responses = [['status'=>200, 'error'=>0, 'body'=>$large]];
requestTile($budget, json_encode(['y'=>63] + $tile));
check(end($budget->messages)['data']['png'] === base64_encode($large) && $before === $budget->buffers, 'Large images must bypass cache intact');
echo "PASS legacy cleanup, 128 tiles, large PNG bypass, buffer bytes: " . array_sum(array_map('strlen', $budget->buffers)) . PHP_EOL;

check(str_ends_with($proxy->requests[0]['url'], 'snapshot?layer=precip-global'), 'Use Global snapshots');
check(str_contains($proxy->requests[1]['url'], '/tiles/v1/precip-global/'), 'Use Global PNGs');
$counts = json_decode($proxy->attributes['RainbowUsage'], true);
check($counts['snapshots'] === 1 && $counts['tiles'] === 2, 'Count attempts excluding cache and local rate limits');
check($module->timers['RainbowNowcast'] === 0 && !$module->values, 'No background service by default');

$point = new RainbowDiagnosticFixture();
$point->Create();
$point->properties['RadarProvider'] = 'rainbow';
$point->properties['EnableRainbowNowcast'] = true;
$point->ApplyChanges();
$point->UpdateNowcast();
check(!$point->values['ForecastValid'] && !$point->requests, 'No request without key');
$point->properties['RainbowApiKey'] = 'PRIVATE_NOWCAST';
$point->UpdateNowcast();
check(!$point->requests && $point->values['ForecastStatus'] === 'Standort fehlt', 'No request to null island');
$testLocation = ['latitude'=>47.37, 'longitude'=>8.54];
$now = time();
$forecast = [];
for ($i=0; $i<240; $i++) {
    $wet = $i >= 10 && $i < 20;
    $forecast[] = ['timestampBegin'=>$now+$i*60, 'timestampEnd'=>$now+($i+1)*60,
        'precipRate'=>$wet ? 6 : 0, 'precipType'=>$wet ? 'rain' : 'no_precipitation'];
}
$point->responses = [['status'=>200,'error'=>0,'body'=>json_encode(['forecast'=>$forecast])]];
$point->UpdateNowcast();
$point->UpdateNowcast();
check(count($point->requests) === 1 && $point->timers['RainbowNowcast'] === 60000, 'Local countdown must reuse forecast');
check($point->requests[0]['url'] === 'https://api.rainbow.ai/nowcast/v1/precip-global/8.540000/47.370000', 'Send longitude before latitude');
check(!str_contains(json_encode([$point->buffers,$point->debug,$point->attributes,$point->values]), 'PRIVATE_NOWCAST'), 'Never persist key in forecast data');
$v = $point->values;
check($v['ForecastValid'] && !$v['RainNow'] && $v['RainIn'] === 10 && $v['RainStart'] === $now+600 && $v['RainEnd'] === $now+1200, 'First rain interval');
check($v['PrecipMax'] == 6 && $v['PrecipAmount'] === 1.0 && $v['RainDuration'] === 10 && $v['ForecastUntil'] === $now+14400, 'Integrate mm/h across four hours');
$cache = json_decode($point->buffers['PointForecast'], true);
$values = new ReflectionMethod(Regenradar::class, 'ForecastValues');
$active = $values->invoke($point, $cache['rows'], $now+900);
check($active['RainNow'] && $active['RainStart'] === $now+600 && $active['RainIn'] === 0 && $active['RainDuration'] === 5, 'Ongoing rain keeps original start');
$dry = $values->invoke($point, $cache['rows'], $now+1200);
check(!$dry['RainNow'] && $dry['RainIn'] === -1 && $dry['PrecipAmount'] === 0.0, 'Rain ends on boundary');
$snow = $values->invoke($point, [[$now,$now+60,6,'snow']], $now);
check(!$snow['RainNow'] && $snow['PrecipType'] === 'Schnee', 'Snow alone is not rain');
$mixed = $values->invoke($point, [[$now,$now+60,6,'mixed']], $now);
check($mixed['RainNow'] && !$mixed['RainEnd'] && $mixed['RainDuration'] === -1, 'Open end is unknown');
$parse = new ReflectionMethod(Regenradar::class, 'ForecastRows');
check(!$parse->invoke($point, [$forecast[0],$forecast[2]], $now), 'Reject gaps');
$next = new ReflectionMethod(Regenradar::class, 'NextForecastRequest');
foreach ([0=>300,3600=>900,7200=>1800] as $offset=>$delay) {
    $rows = [[$now+$offset,$now+14400,$offset===7200?0:1,'rain']];
    check($next->invoke($point,$rows,$now) === $now+$delay, 'Adaptive refresh');
}
$cache['next'] = 0;
$point->buffers['PointForecast'] = json_encode($cache);
$point->responses = [['status'=>429,'error'=>0,'body'=>'{"code":"quota_exceeded"}']];
$point->UpdateNowcast();
$point->UpdateNowcast();
check(str_contains($point->values['ForecastStatus'], 'Monatskontingent'), 'Report exhausted quota for point forecasts');
check(!$point->values['ForecastValid'] && $point->values['RainStart'] === $now+600 && count($point->requests) === 2, 'Cooldown without false dry data');
check(json_decode($point->attributes['RainbowUsage'],true)['nowcasts'] === 2, 'Count nowcast requests');
$point->attributes['RainbowUsage'] = '{"month":"2000-01","nowcasts":7}';
check((new ReflectionMethod(Regenradar::class,'RainbowUsage'))->invoke($point)['nowcasts'] === 0, 'Monthly rollover');
$point->properties['EnableRainbowNowcast'] = false;
$point->properties['RainbowApiKey'] = '';
$point->ApplyChanges();
$point->UpdateNowcast();
check(!$point->timers['RainbowNowcast'] && !$point->values['ForecastValid'] && $point->values['ForecastStatus'] === 'Deaktiviert', 'Disable without deleting variables');
echo "PASS Global, optional nowcast, schedule, rain, snow, missing data, usage and cooldown\n";

$automatic = new RainbowDiagnosticFixture();
$automatic->Create();
$automatic->properties['RadarProvider'] = 'rainbow';
$automatic->properties['RainbowApiKey'] = 'TEST_KEY_DO_NOT_PRINT';
foreach ([[401, 'ungültig'], [403, 'Tarif'], [429, 'Anfragelimit'], [429, 'Monatskontingent']] as [$code, $expected]) {
    $body = $expected === 'Monatskontingent' ? '{"code":"quota_exceeded"}' : 'PRIVATE_RESPONSE';
    $automatic->responses = [['status'=>$code, 'error'=>0, 'body'=>$body]];
    $automatic->UpdateRadar();
    check(str_contains(end($automatic->messages)['data']['error'], $expected), 'Automatic snapshot error');
    check(str_contains($automatic->formUpdates['RainbowUsageInfo']['caption'], $expected), 'Automatic configuration hint');
}
$automatic->responses = [
    ['status'=>200,'error'=>0,'body'=>'{"snapshot":1792957800}'],
    ['status'=>429,'error'=>0,'body'=>'{"detail":{"code":"quota_exceeded"}}'],
    ['status'=>200,'error'=>0,'body'=>$png]
];
$automatic->UpdateRadar();
check(!str_contains($automatic->formUpdates['RainbowUsageInfo']['caption'], 'Monatskontingent'), 'Clear recovered snapshot error');
foreach ([1,2] as $attempt) {
    requestTile($automatic, json_encode($tile));
    check(str_contains(end($automatic->messages)['data']['message'], 'Monatskontingent'), 'Tile error survives cooldown');
}
$automatic->buffers['RainbowPause'] = '';
requestTile($automatic, json_encode($tile));
check(!str_contains($automatic->formUpdates['RainbowUsageInfo']['caption'], 'Monatskontingent'), 'Clear recovered tile error');
check(count($automatic->requests) === 7, 'No extra diagnostic request');
$public = json_encode([$automatic->messages, $automatic->formUpdates, $automatic->debug]);
check(!str_contains($public, 'PRIVATE_RESPONSE') && !str_contains($public, 'TEST_KEY_DO_NOT_PRINT'), 'Error messages must not leak secrets');
echo "PASS automatic Rainbow access, quota, form updates and recovery\n";
