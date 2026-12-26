<?php
/* WPC Day 4-7 Winter Weather Outlook: probability of snow/sleet exceeding 0.25 inch liquid equivalent
   in 24 hours (12Z-12Z), as GeoJSON polygons (with holes) for the browser to draw.
   php/winterd47.php?day=4..7 -> GeoJSON FeatureCollection; each feature has properties prob (10, 30, 50, 70, 90),
   and the collection has valid_start, valid_end (from the KML "Valid 12Z ..." text) and updated (file time, UTC).
   Source: WPC KMZ files https://www.wpc.ncep.noaa.gov/wwd/pwpf_d47/kml/medr_pwpf_24h_fFFF_60pct_latest.kmz
   (filled probability areas). WPC runs at 00Z and 12Z, so the forecast hour for a day differs by cycle:
     00Z cycle: Day 4 = f096, Day 5 = f120, Day 6 = f144, Day 7 = f168
     12Z cycle: Day 4 = f084, Day 5 = f108, Day 6 = f132, Day 7 = f156
   The cycle whose Day 4 file is newer is used.
   Saved in cache/d47_dayN.geojson and served while WPC's KMZ file has not changed (Last-Modified);
   otherwise fetched again before serving. The older copy is served, with wx_warning, only if WPC cannot be reached. */
require __DIR__ . '/common.php';

$day = isset($_GET['day']) ? intval($_GET['day']) : 0;
if ($day < 4 || $day > 7) { http_response_code(400); exit('day must be 4-7'); }

$maxAge = 1800;
$path = wx_cache_path('d47_day' . $day . '.geojson');

define('D47_BASE', 'https://www.wpc.ncep.noaa.gov/wwd/pwpf_d47/kml/');

/* GET a URL and its Last-Modified time. Returns array(body, epoch or null) or null. */
function d47_fetch($url, $headOnly = false) {
  if (!function_exists('curl_init')) {
    if ($headOnly) return null;
    $b = wx_fetch($url, 60);
    return $b === null ? null : array($b, null);
  }
  $c = curl_init($url);
  $lm = null;
  curl_setopt_array($c, array(
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT => 60,
    CURLOPT_USERAGENT => 'weather-site (robnoll.com)',
    CURLOPT_NOBODY => $headOnly,
    CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$lm) {
      if (stripos($line, 'Last-Modified:') === 0) { $t = strtotime(trim(substr($line, 14))); if ($t) $lm = $t; }
      return strlen($line);
    },
  ));
  $body = curl_exec($c);
  $code = curl_getinfo($c, CURLINFO_RESPONSE_CODE);
  curl_close($c);
  if ($body === false || $code < 200 || $code >= 300) return null;
  return array($body, $lm);
}

/* Extract the .kml entry from a KMZ (zip) without the zip extension. */
function d47_kmz_kml($bin) {
  $o = 0; $n = strlen($bin);
  while ($o + 30 <= $n && substr($bin, $o, 4) === "PK\x03\x04") {
    $h = unpack('vflag/vmeth/Vskip1/Vskip2/Vcs/Vus/vnl/vel', substr($bin, $o + 6, 24));
    $name = substr($bin, $o + 30, $h['nl']);
    $start = $o + 30 + $h['nl'] + $h['el'];
    if ($h['flag'] & 8) return null; /* sizes in a data descriptor: not used by WPC's files */
    $data = substr($bin, $start, $h['cs']);
    if (preg_match('/\.kml$/i', $name)) {
      if ($h['meth'] == 0) return $data;
      if ($h['meth'] == 8) { $k = @gzinflate($data); return $k === false ? null : $k; }
      return null;
    }
    $o = $start + $h['cs'];
  }
  return null;
}

function d47_ring($text) {
  $ring = array();
  foreach (preg_split('/\s+/', trim($text)) as $p) {
    if ($p === '') continue;
    $xy = explode(',', $p);
    if (count($xy) < 2) continue;
    $ring[] = array(round(floatval($xy[0]), 3), round(floatval($xy[1]), 3));
  }
  return wx_dedupe_ring($ring);
}

/* KML -> GeoJSON features. Each Polygon keeps its holes as inner rings. */
function d47_features($kml) {
  $features = array();
  if (!preg_match_all('/<Placemark\b.*?\/Placemark>/s', $kml, $pms)) return $features;
  foreach ($pms[0] as $pm) {
    if (!preg_match('/<name>\s*(\d+)%?\s*<\/name>/', $pm, $m)) continue;
    $prob = intval($m[1]);
    if (!in_array($prob, array(10, 30, 50, 70, 90), true)) continue;
    if (!preg_match_all('/<Polygon\b.*?\/Polygon>/s', $pm, $polys)) continue;
    foreach ($polys[0] as $poly) {
      if (!preg_match('/<outerBoundaryIs>.*?<coordinates>(.*?)<\/coordinates>/s', $poly, $om)) continue;
      $rings = array(d47_ring($om[1]));
      if (preg_match_all('/<innerBoundaryIs>.*?<coordinates>(.*?)<\/coordinates>/s', $poly, $im)) {
        foreach ($im[1] as $inner) $rings[] = d47_ring($inner);
      }
      $rings = array_values(array_filter($rings, function ($r) { return count($r) >= 4; }));
      if (!$rings) continue;
      $features[] = array('type' => 'Feature', 'properties' => array('prob' => $prob),
        'geometry' => array('type' => 'Polygon', 'coordinates' => $rings));
    }
  }
  return $features;
}

function d47_url($fh) {
  return D47_BASE . 'medr_pwpf_24h_f' . sprintf('%03d', $fh) . '_60pct_latest.kmz';
}

/* Forecast hours for Days 4-7 of the newer cycle. */
function d47_cycle_hours() {
  $a = d47_fetch(d47_url(96), true);
  $b = d47_fetch(d47_url(84), true);
  $ta = $a ? $a[1] : null; $tb = $b ? $b[1] : null;
  if ($ta === null && $tb === null) return $a ? array(96, 120, 144, 168) : array(84, 108, 132, 156);
  if ($tb !== null && ($ta === null || $tb > $ta)) return array(84, 108, 132, 156);
  return array(96, 120, 144, 168);
}

function d47_refresh($day, $path) {
  @set_time_limit(120);
  $hours = d47_cycle_hours();
  $fh = $hours[$day - 4];
  $got = d47_fetch(d47_url($fh));
  if (!$got) {
    /* try the other cycle's file for this day */
    $alt = ($fh % 24 == 0) ? $fh - 12 : $fh + 12;
    $got = d47_fetch(d47_url($alt));
  }
  if (!$got) return false;
  $kml = d47_kmz_kml($got[0]);
  if ($kml === null || strpos($kml, '<kml') === false) return false;
  $vs = null; $ve = null;
  if (preg_match('/Valid\s+\d+Z\s+(\d\d)\/(\d\d)\/(\d{4})\s*-\s*\d+Z\s+(\d\d)\/(\d\d)\/(\d{4})/', $kml, $m)) {
    $vs = $m[3] . '-' . $m[1] . '-' . $m[2];
    $ve = $m[6] . '-' . $m[4] . '-' . $m[5];
  }
  $fc = array('type' => 'FeatureCollection', 'day' => $day, 'valid_start' => $vs, 'valid_end' => $ve,
    'updated' => $got[1] ? gmdate('Hi\Z D M j Y', $got[1]) : null,
    'features' => d47_features($kml));
  wx_save($path, json_encode($fc));
  return true;
}

/* Freshness: Last-Modified (HEAD) of the Day 4-7 KMZ files. The newer of the 00Z (f096) and 12Z (f084)
   Day 4 files tells which cycle is current; the file for this day of that cycle gives the signal. */
function d47_signal($day) {
  return wx_signal('d47_day' . $day, function () use ($day) {
    $a = wx_head(d47_url(96));
    $b = wx_head(d47_url(84));
    $oka = $a !== null && $a['code'] >= 200 && $a['code'] < 300;
    $okb = $b !== null && $b['code'] >= 200 && $b['code'] < 300;
    if (!$oka && !$okb) return null;
    $twelve = $okb && (!$oka || ($b['mtime'] !== null && $a['mtime'] !== null && $b['mtime'] > $a['mtime']));
    $fh = ($twelve ? 84 : 96) + 24 * ($day - 4);
    $h = ($day == 4) ? ($twelve ? $b : $a) : wx_head(d47_url($fh));
    if ($h === null || $h['code'] < 200 || $h['code'] >= 300) return null;
    if ($h['mtime'] === null && $h['etag'] === null) return null;
    return $fh . ':' . ($h['mtime'] !== null ? $h['mtime'] : $h['etag']);
  });
}
function d47_is_current($path) {
  global $day;
  $sig = d47_signal($day);
  if ($sig === null) return wx_fresh($path, 1800) ? true : null;
  $m = wx_meta_read($path);
  return isset($m['sig']) && $m['sig'] === $sig;
}
function d47_refresh_checked($path) {
  global $day;
  $sig = d47_signal($day);
  if (!d47_refresh($day, $path)) return false;
  wx_meta_write($path, array('sig' => $sig));
  return true;
}
wx_serve_checked($path, 'application/json', 'd47_day' . $day, 'd47_is_current', 'd47_refresh_checked', 'WPC unavailable', 1800);
