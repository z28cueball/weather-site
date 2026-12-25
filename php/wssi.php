<?php
/* WPC Winter Storm Severity Index, overall impacts, Days 1-3, as GeoJSON.
   php/wssi.php?day=N -> GeoJSON FeatureCollection (properties: impact, issue_time, start_time, end_time).
   Source: NOAA map service
   https://mapservices.weather.noaa.gov/vector/rest/services/outlooks/wpc_wssi/MapServer
   Overall impact layers: Day 1 = 1, Day 2 = 2, Day 3 = 3. The service returns at most 2000 features
   per query, so pages are requested with resultOffset until the last page.
   Cached 30 minutes in cache/wssi_dayN.geojson; the older copy is served if the service cannot be reached. */
require __DIR__ . '/common.php';

$day = isset($_GET['day']) ? intval($_GET['day']) : 0;
if ($day < 1 || $day > 3) { http_response_code(400); exit('day must be 1-3'); }

$maxAge = 1800;
$path = wx_cache_path('wssi_day' . $day . '.geojson');

function wssi_refresh($day, $path) {
  @set_time_limit(120);
  $layer = $day;
  $features = array();
  for ($offset = 0; $offset < 20000; $offset += 2000) {
    $url = 'https://mapservices.weather.noaa.gov/vector/rest/services/outlooks/wpc_wssi/MapServer/' . $layer .
      '/query?where=1%3D1&outFields=impact,issue_time,start_time,end_time&outSR=4326&f=geojson&resultOffset=' . $offset . '&resultRecordCount=2000';
    $body = wx_fetch($url, 60);
    if ($body === null) return false;
    $j = json_decode($body, true);
    if (!is_array($j) || !isset($j['features']) || isset($j['error'])) return false;
    $features = array_merge($features, $j['features']);
    if (count($j['features']) < 2000 && empty($j['properties']['exceededTransferLimit'])) break;
  }
  /* A day with no winter storm impacts still returns a valid empty collection. */
  wx_save($path, json_encode(array('type' => 'FeatureCollection', 'features' => wx_compact_features($features, array('impact', 'issue_time', 'start_time', 'end_time')))));
  return true;
}

/* A saved copy is always served right away; if it is older than 30 minutes it is refreshed after sending. */
if (is_file($path) && filesize($path) > 0) {
  $stale = !wx_fresh($path, $maxAge);
  wx_serve_later($path, 'application/json', $stale ? 'stale-refreshing' : 'fresh');
  if ($stale && wx_lock_refresh('wssi_day' . $day)) wssi_refresh($day, $path);
  exit;
}
if (wssi_refresh($day, $path)) wx_serve($path, 'application/json', 'refreshed');
wx_fail('WPC Winter Storm Severity Index data not available');
