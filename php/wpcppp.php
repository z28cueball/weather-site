<?php
/* WPC Probabilistic Precipitation Portal images, as WPC draws them (Winter page, "Same grid as WPC draws it now").
   php/wpcppp.php?day=1..3&product=4p00|8p00|12p0|0p25&ptype=prob_sn|prob_ice&office=GYX|None -> PNG
   Copies WPC's mapgen.php image:
   https://www.wpc.ncep.noaa.gov/Prob_Precip/idss-map/mapgen.php?office=...&product=...&ptype=...&accum_period=24&fhour=...
   WPC serves those images with Access-Control-Allow-Origin: https://www.weather.gov, and Chrome blocks them
   on other sites (net::ERR_BLOCKED_BY_ORB), so they are fetched here on the server.
   The cycle comes from cache/ppp_cycle.js (see php/cycle.php) or WPC's current_cycle_co.js.
   24 h periods end at 00/06/12/18Z, so fhour = 24*day - (cycleHour mod 6).
   Cached 30 minutes in cache/wpcppp_<office>_d<day>_<product>.png; the older copy is served if WPC cannot be reached. */
require __DIR__ . '/common.php';

$day = isset($_GET['day']) ? intval($_GET['day']) : 0;
$product = isset($_GET['product']) ? $_GET['product'] : '';
$ptype = isset($_GET['ptype']) ? $_GET['ptype'] : '';
$office = isset($_GET['office']) ? $_GET['office'] : 'None';
if ($day < 1 || $day > 3 || !in_array($product, array('4p00', '8p00', '12p0', '0p25'), true) ||
    !in_array($ptype, array('prob_sn', 'prob_ice'), true) || !in_array($office, array('GYX', 'None'), true)) {
  http_response_code(400); exit('bad parameters');
}

$maxAge = 1800;
$path = wx_cache_path('wpcppp_' . $office . '_d' . $day . '_' . $product . '.png');
$stamp = wx_cache_path('wpcppp_' . $office . '_d' . $day . '_' . $product . '.cycle');

function wpcppp_cycle() {
  /* Use the cycle file saved by php/cycle.php while it is under 10 minutes old, instead of asking WPC on every image. */
  $cp = wx_cache_path('ppp_cycle.js');
  if (wx_fresh($cp, 600) && preg_match("/'(\d{10})'/", file_get_contents($cp), $m)) return $m[1];
  $cb = wx_fetch('https://www.wpc.ncep.noaa.gov/Prob_Precip/current_cycle_co.js', 15);
  if ($cb !== null && preg_match("/cycle\s*=\s*'(\d{10})'/", $cb, $m)) {
    wx_save($cp, "window.cycle = '" . $m[1] . "';\n");
    return $m[1];
  }
  if (is_file($cp) && preg_match("/'(\d{10})'/", file_get_contents($cp), $m)) return $m[1];
  return null;
}

function wpcppp_refresh($day, $product, $ptype, $office, $path, $stamp) {
  $cycle = wpcppp_cycle();
  if ($cycle === null) return false;
  $savedCycle = is_file($stamp) ? trim(file_get_contents($stamp)) : '';
  if ($savedCycle === $cycle && is_file($path) && filesize($path) > 0) { touch($path); return true; }
  $f = 24 * $day - (intval(substr($cycle, 8, 2)) % 6);
  $pref = $office === 'None' ? 'CONUS' : $office;
  $url = 'https://www.wpc.ncep.noaa.gov/Prob_Precip/idss-map/mapgen.php?office=' . $office .
    '&dataRegion=co&pointpreferences=' . $pref . '&product=' . $product . '&ptype=' . $ptype .
    '&accum_period=24&fhour=' . $f . '&theme=light';
  $png = wx_fetch($url, 60);
  if ($png !== null && substr($png, 1, 3) === 'PNG') {
    wx_save($path, $png);
    wx_save($stamp, $cycle);
    return true;
  }
  return false;
}

/* A saved copy is always served right away; if it is older than 30 minutes it is checked/refreshed after sending. */
if (is_file($path) && filesize($path) > 0) {
  $stale = !wx_fresh($path, $maxAge);
  wx_serve_later($path, 'image/png', $stale ? 'stale-refreshing' : 'fresh');
  if ($stale && wx_lock_refresh('wpcppp_' . $office . '_d' . $day . '_' . $product)) wpcppp_refresh($day, $product, $ptype, $office, $path, $stamp);
  exit;
}
if (wpcppp_refresh($day, $product, $ptype, $office, $path, $stamp)) wx_serve($path, 'image/png', 'refreshed');
wx_fail('WPC portal image not available');
