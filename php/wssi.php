<?php
/* WPC Winter Storm Severity Index, overall impacts, Days 1-3, as GeoJSON.
   php/wssi.php?day=N -> GeoJSON FeatureCollection (properties: impact, issue_time, start_time, end_time).
   Source: NOAA map service
   https://mapservices.weather.noaa.gov/vector/rest/services/outlooks/wpc_wssi/MapServer
   Overall impact layers: Day 1 = 1, Day 2 = 2, Day 3 = 3. The service returns at most 2000 features
   per query, so pages are requested with resultOffset until the last page.
   Saved in cache/wssi_dayN.geojson and served while its issue time is the service's current issue time;
   otherwise fetched again before serving. The older copy is served, with wx_warning, only if the service cannot be reached. */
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

/* Issue time of the current WSSI Day $day, from a small query without geometry. Null if it cannot be read
   (for example a day with no impact areas has no issue time); then the copy is current for 30 minutes. */
function wssi_issue($day) {
  return wx_signal('wssi_issue_day' . $day, function () use ($day) {
    $url = 'https://mapservices.weather.noaa.gov/vector/rest/services/outlooks/wpc_wssi/MapServer/' . $day .
      '/query?where=1%3D1&outFields=issue_time&returnGeometry=false&returnDistinctValues=true&f=json';
    $b = wx_fetch($url, 20);
    if ($b === null) return null;
    $j = json_decode($b, true);
    if (!is_array($j) || isset($j['error'])) return null;
    if (empty($j['features'])) return 'empty';
    $t = array();
    foreach ($j['features'] as $f) if (isset($f['properties']['issue_time'])) $t[] = $f['properties']['issue_time'];
    elseif (isset($f['attributes']['issue_time'])) $t[] = $f['attributes']['issue_time'];
    sort($t);
    return $t ? implode('|', $t) : 'empty';
  });
}
function wssi_is_current($path) {
  global $day;
  $up = wssi_issue($day);
  if ($up === null || $up === 'empty') return wx_fresh($path, 1800);
  $m = wx_meta_read($path);
  return isset($m['issue']) && $m['issue'] === $up;
}
function wssi_refresh_checked($path) {
  global $day;
  if (!wssi_refresh($day, $path)) return false;
  $j = json_decode(file_get_contents($path), true);
  $t = array();
  if (isset($j['features'])) foreach ($j['features'] as $f) if (isset($f['properties']['issue_time'])) $t[$f['properties']['issue_time']] = 1;
  $t = array_keys($t); sort($t);
  wx_meta_write($path, array('issue' => $t ? implode('|', $t) : 'empty'));
  return true;
}
wx_serve_checked($path, 'application/json', 'wssi_day' . $day, 'wssi_is_current', 'wssi_refresh_checked', 'WPC unavailable', 1800);
