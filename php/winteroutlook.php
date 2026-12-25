<?php
/* WPC experimental Winter Storm Outlook, snow and freezing rain, Days 1-4, as GeoJSON.
   php/winteroutlook.php?type=snow|ice&day=N -> GeoJSON FeatureCollection (properties: outlook, issue_time, valid_time).
   Source: NOAA experimental map service
   https://mapservices.weather.noaa.gov/experimental/rest/services/wpc_winter_storm_outlook/MapServer
   Snowfall layers: Day 1 = 1, Day 2 = 2, Day 3 = 3, Day 4 = 4. Freezing rain layers: Day 1 = 7, Day 2 = 8, Day 3 = 9, Day 4 = 10.
   Cached 30 minutes in cache/wso_<type>_dayN.geojson; the older copy is served if the service cannot be reached. */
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

if (is_file($path) && filesize($path) > 0) {
  $stale = !wx_fresh($path, $maxAge);
  wx_serve_later($path, 'application/json', $stale ? 'stale-refreshing' : 'fresh');
  if ($stale && wx_lock_refresh('wso_' . $type . '_day' . $day)) wso_refresh($type, $day, $path);
  exit;
}
if (wso_refresh($type, $day, $path)) wx_serve($path, 'application/json', 'refreshed');
wx_fail('WPC Winter Storm Outlook data not available');
