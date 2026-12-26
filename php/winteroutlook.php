<?php
/* WPC experimental Winter Storm Outlook, snow and freezing rain, Days 1-4, as GeoJSON.
   php/winteroutlook.php?type=snow|ice&day=N -> GeoJSON FeatureCollection (properties: outlook, issue_time, valid_time).
   Source: NOAA experimental map service
   https://mapservices.weather.noaa.gov/experimental/rest/services/wpc_winter_storm_outlook/MapServer
   Snowfall layers: Day 1 = 1, Day 2 = 2, Day 3 = 3, Day 4 = 4. Freezing rain layers: Day 1 = 7, Day 2 = 8, Day 3 = 9, Day 4 = 10.
   Saved in cache/wso_<type>_dayN.geojson and served while its issue time is the service's current issue time;
   otherwise fetched again before serving. The older copy is served, with wx_warning, only if the service cannot be reached. */
require __DIR__ . '/common.php';

$day = isset($_GET['day']) ? intval($_GET['day']) : 0;
$type = isset($_GET['type']) ? $_GET['type'] : '';
if ($day < 1 || $day > 4 || !in_array($type, array('snow', 'ice'), true)) { http_response_code(400); exit('bad parameters'); }

$maxAge = 1800;
$path = wx_cache_path('wso_' . $type . '_day' . $day . '.geojson');

function wso_refresh($type, $day, $path) {
  @set_time_limit(120);
  $layer = ($type === 'snow' ? 0 : 6) + $day;
  $features = array();
  for ($offset = 0; $offset < 20000; $offset += 2000) {
    $url = 'https://mapservices.weather.noaa.gov/experimental/rest/services/wpc_winter_storm_outlook/MapServer/' . $layer .
      '/query?where=1%3D1&outFields=outlook,issue_time,valid_time&outSR=4326&f=geojson&resultOffset=' . $offset . '&resultRecordCount=2000';
    $body = wx_fetch($url, 60);
    if ($body === null) return false;
    $j = json_decode($body, true);
    if (!is_array($j) || !isset($j['features']) || isset($j['error'])) return false;
    $features = array_merge($features, $j['features']);
    if (count($j['features']) < 2000 && empty($j['properties']['exceededTransferLimit'])) break;
  }
  /* A day with no outlook areas still returns a valid (possibly empty) collection. */
  wx_save($path, json_encode(array('type' => 'FeatureCollection', 'features' => wx_compact_features($features, array('outlook', 'issue_time', 'valid_time')))));
  return true;
}

/* Issue time of the current outlook for this layer, from a small query without geometry. */
function wso_issue($type, $day) {
  $layer = ($type === 'snow' ? 0 : 6) + $day;
  return wx_signal('wso_issue_' . $type . '_day' . $day, function () use ($layer) {
    $url = 'https://mapservices.weather.noaa.gov/experimental/rest/services/wpc_winter_storm_outlook/MapServer/' . $layer .
      '/query?where=1%3D1&outFields=issue_time&returnGeometry=false&returnDistinctValues=true&f=json';
    $b = wx_fetch($url, 20);
    if ($b === null) return null;
    $j = json_decode($b, true);
    if (!is_array($j) || isset($j['error'])) return null;
    $t = array();
    if (!empty($j['features'])) foreach ($j['features'] as $f) {
      if (isset($f['attributes']['issue_time'])) $t[] = $f['attributes']['issue_time'];
      elseif (isset($f['properties']['issue_time'])) $t[] = $f['properties']['issue_time'];
    }
    sort($t);
    return $t ? implode('|', $t) : 'empty';
  });
}
function wso_is_current($path) {
  global $type, $day;
  $up = wso_issue($type, $day);
  if ($up === null || $up === 'empty') return wx_fresh($path, 1800);
  $m = wx_meta_read($path);
  return isset($m['issue']) && $m['issue'] === $up;
}
function wso_refresh_checked($path) {
  global $type, $day;
  if (!wso_refresh($type, $day, $path)) return false;
  $j = json_decode(file_get_contents($path), true);
  $t = array();
  if (isset($j['features'])) foreach ($j['features'] as $f) if (isset($f['properties']['issue_time'])) $t[$f['properties']['issue_time']] = 1;
  $t = array_keys($t); sort($t);
  wx_meta_write($path, array('issue' => $t ? implode('|', $t) : 'empty'));
  return true;
}
wx_serve_checked($path, 'application/json', 'wso_' . $type . '_day' . $day, 'wso_is_current', 'wso_refresh_checked', 'WPC unavailable', 1800);
