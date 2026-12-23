<?php
/* NHC current tropical cyclones. php/nhc.php -> CurrentStorms.json */
require __DIR__ . '/common.php';

$maxAge = 900; /* 15 minutes */
$path = wx_cache_path('nhc_current_storms.json');
if (wx_fresh($path, $maxAge)) wx_serve($path, 'application/json', 'fresh');

$lf = @fopen(wx_cache_path('nhc.lock'), 'c');
if ($lf) flock($lf, LOCK_EX);
if (wx_fresh($path, $maxAge)) { flock($lf, LOCK_UN); wx_serve($path, 'application/json', 'fresh'); }

$body = wx_fetch('https://www.nhc.noaa.gov/CurrentStorms.json');
$ok = false;
if ($body !== null) { $j = json_decode($body, true); $ok = is_array($j) && array_key_exists('activeStorms', $j); }
if ($ok) {
  wx_save($path, $body);
  if ($lf) flock($lf, LOCK_UN);
  wx_serve($path, 'application/json', 'refreshed');
}
if ($lf) flock($lf, LOCK_UN);
if (is_file($path) && filesize($path) > 0) wx_serve($path, 'application/json', 'stale');
wx_fail('NHC current storms data not available');
