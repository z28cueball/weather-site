<?php
/* Current WPC Probabilistic Precipitation Portal cycle, for the Winter page's "Same grid as WPC draws it now" images.
   php/cycle.php -> JavaScript "window.cycle = 'YYYYMMDDHH';", a copy of
   https://www.wpc.ncep.noaa.gov/Prob_Precip/current_cycle_co.js
   That file is served with Access-Control-Allow-Origin: https://www.weather.gov, and Chrome blocks it
   on other sites (net::ERR_BLOCKED_BY_ORB), so it is fetched here on the server instead.
   Cached 10 minutes in cache/ppp_cycle.js; the older copy is served if WPC cannot be reached. */
require __DIR__ . '/common.php';

$maxAge = 600;
$path = wx_cache_path('ppp_cycle.js');
if (wx_fresh($path, $maxAge)) wx_serve($path, 'application/javascript', 'fresh');

$body = wx_fetch('https://www.wpc.ncep.noaa.gov/Prob_Precip/current_cycle_co.js', 15);
if ($body !== null && preg_match("/cycle\s*=\s*'(\d{10})'/", $body, $m)) {
  wx_save($path, "window.cycle = '" . $m[1] . "';\n");
  wx_serve($path, 'application/javascript', 'refreshed');
}
if (is_file($path) && filesize($path) > 0) wx_serve($path, 'application/javascript', 'stale');
wx_fail('WPC cycle not available');
