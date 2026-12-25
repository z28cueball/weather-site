<?php
/* Last-Modified times of the NWS office storm total snow and ice maps shown on the Winter page.
   php/officeage.php -> JSON {"btv-snow": {"modified": "2026-12-25T09:05:09+00:00", "epoch": 1798...}, ...}
   A map whose time could not be read has modified and epoch null.
   Only these four fixed NWS images are checked (HEAD request). Cached 10 minutes in cache/officeage.json;
   if NWS cannot be reached, the last known time for that map is kept. */
require __DIR__ . '/common.php';

$MAPS = array(
  'btv-snow' => 'https://www.weather.gov/images/btv/winter/StormTotalSnow.jpg',
  'btv-ice'  => 'https://www.weather.gov/images/btv/winter/StormTotalIce.jpg',
  'gyx-snow' => 'https://www.weather.gov/images/gyx/winter/StormTotalSnow.jpg',
  'gyx-ice'  => 'https://www.weather.gov/images/gyx/winter/StormTotalIce.jpg',
);
$maxAge = 600;
$path = wx_cache_path('officeage.json');

function office_last_modified($url) {
  if (!function_exists('curl_init')) return null;
  $c = curl_init($url);
  curl_setopt_array($c, array(
    CURLOPT_NOBODY => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_CONNECTTIMEOUT => 8,
    CURLOPT_TIMEOUT => 15,
    CURLOPT_USERAGENT => 'weather-site (robnoll.com)',
    CURLOPT_FILETIME => true,
  ));
  curl_exec($c);
  $code = curl_getinfo($c, CURLINFO_RESPONSE_CODE);
  $t = curl_getinfo($c, CURLINFO_FILETIME);
  curl_close($c);
  return ($code >= 200 && $code < 300 && $t > 0) ? $t : null;
}

header('Content-Type: application/json');
header('Cache-Control: no-cache');
if (wx_fresh($path, $maxAge)) { readfile($path); exit; }

$old = is_file($path) ? json_decode(file_get_contents($path), true) : null;
$out = array();
foreach ($MAPS as $k => $url) {
  $t = office_last_modified($url);
  if ($t === null && is_array($old) && isset($old[$k]['epoch']) && $old[$k]['epoch']) $t = intval($old[$k]['epoch']);
  $out[$k] = $t ? array('modified' => gmdate('c', $t), 'epoch' => $t) : array('modified' => null, 'epoch' => null);
}
$json = json_encode($out);
wx_save($path, $json);
echo $json;
