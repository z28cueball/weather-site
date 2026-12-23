<?php
/* WPC Excessive Rainfall Outlook GeoJSON, Days 1-5.
   php/ero.php?day=N  -> GeoJSON (same format as WPC's Day N_Latest.geojson). */
require __DIR__ . '/common.php';

$day = isset($_GET['day']) ? intval($_GET['day']) : 0;
if ($day < 1 || $day > 5) { http_response_code(400); exit('day must be 1-5'); }

$maxAge = 1800; /* 30 minutes; WPC issues the ERO a few times a day */
$path = wx_cache_path('ero_day' . $day . '.geojson');
if (wx_fresh($path, $maxAge)) wx_serve($path, 'application/json', 'fresh');

$lock = wx_cache_path('ero_day' . $day . '.lock');
$lf = @fopen($lock, 'c');
if ($lf) flock($lf, LOCK_EX);
if (wx_fresh($path, $maxAge)) { if ($lf) flock($lf, LOCK_UN); wx_serve($path, 'application/json', 'fresh'); }

$body = wx_fetch('https://www.wpc.ncep.noaa.gov/exper/eromap/geojson/Day' . $day . '_Latest.geojson');
$ok = false;
if ($body !== null) { $j = json_decode($body, true); $ok = is_array($j) && isset($j['features']); }
if ($ok) {
  wx_save($path, $body);
  if ($lf) flock($lf, LOCK_UN);
  wx_serve($path, 'application/json', 'refreshed');
}
if ($lf) flock($lf, LOCK_UN);
if (is_file($path) && filesize($path) > 0) wx_serve($path, 'application/json', 'stale');
wx_fail('WPC Excessive Rainfall Outlook data not available');
