<?php
/* WPC experimental Winter Storm Outlook from WPC's current static PNG overlays, for when the polygon
   map service is behind WPC's latest update (see php/winteroutlook.php ?status=1).
   php/wsoimg.php?type=snow|ice&day=1..4&view=local|ne|conus
     -> transparent PNG of the outlook areas, recolored to the site's WSO colors and redrawn on the
        site's Lambert conformal projection at the same pixel size as the browser-drawn WSO map area
        (js/site.js WX.setupCanvas), so the browser draws it under its own outlines.
   php/wsoimg.php?type=snow|ice&day=1..4&status=1
     -> JSON {issue_time, valid_time, cats} from WPC's wso_last_update.txt and wso_valid_dN.txt;
        cats lists the probability categories present (10, 30, 50, 80) for the legend.
   Sources: https://www.wpc.ncep.noaa.gov/wwd/wso/images/WSO_sn_dN.png and WSO_ice_dN.png
     5000x3717 RGBA, transparent except the colored cells; placed by WPC's Leaflet page as an image overlay
     over the lon/lat corners xmin -125.811668332, ymin 24.714103649, xmax -64.964629385, ymax 57.560767331,
     so columns are linear in longitude and rows are linear in Web Mercator y (not in latitude).
   PNG colors: 10-30% (1,191,206), 30-50% (247,255,3), 50-80% (255,0,0), >80% (153,0,153).
   Saved in cache/ with WPC's Last Update text, and served while that text is unchanged;
   otherwise redrawn before serving. Older copies are served, with a warning, only if WPC cannot be reached. Needs the GD extension. */
require __DIR__ . '/common.php';

$day = isset($_GET['day']) ? intval($_GET['day']) : 0;
$type = isset($_GET['type']) ? $_GET['type'] : '';
$view = isset($_GET['view']) ? $_GET['view'] : 'ne';
$status = isset($_GET['status']);
if ($day < 1 || $day > 4 || !in_array($type, array('snow', 'ice'), true) ||
    (!$status && !in_array($view, array('local', 'ne', 'conus'), true))) {
  http_response_code(400); exit('bad parameters');
}

define('WSOIMG_BASE', 'https://www.wpc.ncep.noaa.gov/wwd/wso/images/');
$maxAge = 1800;

/* WPC's "Last Update" text, cached 60 s. Null if WPC cannot be reached. */
function wsoimg_update_text() {
  return wx_signal('wso_last_update', function () {
    $b = wx_fetch(WSOIMG_BASE . 'wso_last_update.txt', 20);
    if ($b === null || !preg_match('/Last Update:\s*(\d{4}Z\s+\w{3}\s+\w{3}\s+\d{1,2}\s+\d{4})/i', $b, $m)) return null;
    wx_save(wx_cache_path('wsoimg_last_update.txt'), $b);
    return trim($m[1]);
  });
}

/* Download $url into the cache unless the cached copy was saved for WPC's current "Last Update".
   Returns the cache path if a copy (fresh, refreshed or older) exists, else null. */
function wsoimg_cached($name, $url, $check) {
  $path = wx_cache_path($name);
  $have = is_file($path) && filesize($path) > 0;
  $up = wsoimg_update_text();
  $m = wx_meta_read($path);
  if ($have && $up !== null && isset($m['update']) && $m['update'] === $up) return $path;
  if ($have && $up === null && wx_fresh($path, 1800)) return $path;
  if ($have && $up === null) return $path;
  $body = wx_fetch($url, 60);
  if ($body !== null && $check($body)) { wx_save($path, $body); wx_meta_write($path, array('update' => $up)); return $path; }
  return $have ? $path : null;
}
function wsoimg_is_png($b) { return strlen($b) > 1000 && substr($b, 0, 8) === "‰PNG

"; }
function wsoimg_src($type, $day) {
  $n = 'WSO_' . ($type === 'snow' ? 'sn' : 'ice') . '_d' . $day;
  return wsoimg_cached('wsoimg_src_' . $n . '.png', WSOIMG_BASE . $n . '.png', 'wsoimg_is_png');
}

/* "Winter Storm Outlook - Last Update: 1734Z Thu Dec 24 2026" -> "1734Z Thu Dec 24 2026" */
function wsoimg_issue() {
  $u = wsoimg_update_text();
  if ($u !== null) return $u;
  $p = wx_cache_path('wsoimg_last_update.txt');
  $p = is_file($p) ? $p : null;
  if ($p && preg_match('/Last Update:\s*(\d{4}Z\s+\w{3}\s+\w{3}\s+\d{1,2}\s+\d{4})/i', file_get_contents($p), $m)) return trim($m[1]);
  return null;
}
/* "Winter Storm Outlook - Valid for the 24h ending 12Z Fri Dec 25 2026" -> "12Z Fri Dec 25 2026" */
function wsoimg_valid($day) {
  $p = wsoimg_cached('wsoimg_valid_d' . $day . '.txt', WSOIMG_BASE . 'wso_valid_d' . $day . '.txt', function ($b) { return stripos($b, 'ending') !== false; });
  if ($p && preg_match('/ending\s+(\d{2}Z\s+\w{3}\s+\w{3}\s+\d{1,2}\s+\d{4})/i', file_get_contents($p), $m)) return trim($m[1]);
  return null;
}

/* ---------------- projection and canvas size (same as js/site.js WX.setupCanvas) ---------------- */
function wsoimg_lcc($lon, $lat) {
  $R = 6378137.0; $D = M_PI / 180;
  $p1 = 33 * $D; $p2 = 45 * $D;
  $n = log(cos($p1) / cos($p2)) / log(tan(M_PI / 4 + $p2 / 2) / tan(M_PI / 4 + $p1 / 2));
  $F = cos($p1) * pow(tan(M_PI / 4 + $p1 / 2), $n) / $n;
  $rho0 = $R * $F / pow(tan(M_PI / 4 + 39 * $D / 2), $n);
  $rho = $R * $F / pow(tan(M_PI / 4 + $lat * $D / 2), $n);
  $th = $n * ($lon + 96) * $D;
  return array($rho * sin($th), $rho0 - $rho * cos($th));
}
function wsoimg_lcc_inv($x, $y) {
  $R = 6378137.0; $D = M_PI / 180;
  $p1 = 33 * $D; $p2 = 45 * $D;
  $n = log(cos($p1) / cos($p2)) / log(tan(M_PI / 4 + $p2 / 2) / tan(M_PI / 4 + $p1 / 2));
  $F = cos($p1) * pow(tan(M_PI / 4 + $p1 / 2), $n) / $n;
  $rho0 = $R * $F / pow(tan(M_PI / 4 + 39 * $D / 2), $n);
  $rho = ($n < 0 ? -1 : 1) * sqrt($x * $x + ($rho0 - $y) * ($rho0 - $y));
  $th = atan2($x, $rho0 - $y);
  $lon = ($th / $n) / $D - 96;
  $lat = (2 * atan(pow($R * $F / $rho, 1 / $n)) - M_PI / 2) / $D;
  return array($lon, $lat);
}
function wsoimg_frame($view) {
  if ($view === 'local') $b = array(-73.85, 42.45, -70.30, 45.60);
  elseif ($view === 'conus') $b = array(-125.0, 24.0, -66.0, 50.0);
  else $b = array(-80.8, 40.3, -66.7, 47.6);
  $w = $view === 'conus' ? 1200 : 1000;
  $xs = array(); $ys = array();
  for ($i = 0; $i <= 50; $i++) {
    $t = $i / 50;
    foreach (array(array($b[0] + ($b[2] - $b[0]) * $t, $b[1]), array($b[0] + ($b[2] - $b[0]) * $t, $b[3]),
                   array($b[0], $b[1] + ($b[3] - $b[1]) * $t), array($b[2], $b[1] + ($b[3] - $b[1]) * $t)) as $p) {
      $q = wsoimg_lcc($p[0], $p[1]); $xs[] = $q[0]; $ys[] = $q[1];
    }
  }
  $xmin = min($xs); $xmax = max($xs); $ymin = min($ys); $ymax = max($ys);
  $h = intval(round($w * ($ymax - $ymin) / ($xmax - $xmin)));
  return array($xmin, $ymax, $w / ($xmax - $xmin), $w, $h);
}

/* Render the overlay; returns array(png, cats) or null. */
function wsoimg_render($type, $day, $view) {
  @set_time_limit(120);
  $src = wsoimg_src($type, $day);
  if (!$src) return null;
  $s = @imagecreatefrompng($src);
  if (!$s) return null;
  $SW = imagesx($s); $SH = imagesy($s);
  $XMIN = -125.811668332; $YMIN = 24.714103649; $XMAX = -64.964629385; $YMAX = 57.560767331;
  $MTOP = log(tan(M_PI / 4 + deg2rad($YMAX) / 2)); $MBOT = log(tan(M_PI / 4 + deg2rad($YMIN) / 2));

  /* WPC PNG color -> category, site WSO_FILL color */
  $map = array(
    (1 << 16) | (191 << 8) | 206 => array(10, array(0x04, 0xBC, 0xCA)),
    (247 << 16) | (255 << 8) | 3 => array(30, array(0xF7, 0xFF, 0x03)),
    (255 << 16) | (0 << 8) | 0   => array(50, array(0xFF, 0x00, 0x00)),
    (153 << 16) | (0 << 8) | 153 => array(80, array(0x99, 0x00, 0x99)),
  );
  list($xmin, $ymax, $scale, $w, $h) = wsoimg_frame($view);
  $im = imagecreatetruecolor($w, $h);
  imagealphablending($im, false);
  imagesavealpha($im, true);
  imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
  $cols = array();
  foreach ($map as $k => $v) $cols[$k] = imagecolorallocatealpha($im, $v[1][0], $v[1][1], $v[1][2], 0);
  $seen = array();
  for ($py = 0; $py < $h; $py++) {
    $Y = $ymax - ($py + 0.5) / $scale;
    for ($px = 0; $px < $w; $px++) {
      $X = $xmin + ($px + 0.5) / $scale;
      list($lon, $lat) = wsoimg_lcc_inv($X, $Y);
      $c = intval(floor(($lon - $XMIN) / ($XMAX - $XMIN) * $SW));
      $r = intval(floor(($MTOP - log(tan(M_PI / 4 + deg2rad($lat) / 2))) / ($MTOP - $MBOT) * $SH));
      if ($c < 0 || $c >= $SW || $r < 0 || $r >= $SH) continue;
      $v = imagecolorat($s, $c, $r);
      if ((($v >> 24) & 0x7F) >= 64) continue; /* transparent */
      $k = $v & 0xFFFFFF;
      if (!isset($map[$k])) continue;
      imagesetpixel($im, $px, $py, $cols[$k]);
      $seen[$map[$k][0]] = true;
    }
  }
  imagedestroy($s);
  ob_start();
  imagepng($im, null, 6);
  $png = ob_get_clean();
  imagedestroy($im);
  $cats = array_keys($seen); sort($cats);
  return array($png, $cats);
}

header('Cache-Control: no-cache');

if ($status) {
  /* Categories present, from the rendered Nationwide overlay (cached with its category list). */
  $cats = null;
  $cp = wx_cache_path('wsoimgm_cats_' . $type . '_d' . $day . '.json');
  $rp = wx_cache_path('wsoimgm_conus_' . $type . '_d' . $day . '.png');
  $up = wsoimg_update_text();
  $rm = wx_meta_read($rp);
  $catsOk = is_file($cp) && is_file($rp) && ($up !== null ? (isset($rm['update']) && $rm['update'] === $up) : wx_fresh($rp, $maxAge));
  if (!$catsOk && function_exists('imagecreatetruecolor')) {
    $out = wsoimg_render($type, $day, 'conus');
    if ($out) { wx_save($rp, $out[0]); wx_save($cp, json_encode($out[1])); wx_meta_write($rp, array('update' => wsoimg_update_text())); }
  }
  if (is_file($cp)) $cats = json_decode(file_get_contents($cp), true);
  $issue = wsoimg_issue();
  header('Content-Type: application/json');
  if ($issue === null || $cats === null) { http_response_code(503); echo json_encode(array('error' => 'WPC Winter Storm Outlook image not available')); exit; }
  echo json_encode(array('issue_time' => $issue, 'valid_time' => wsoimg_valid($day), 'cats' => $cats));
  exit;
}

if (!function_exists('imagecreatetruecolor')) wx_fail('PHP GD extension not available');
$path = wx_cache_path('wsoimgm_' . $view . '_' . $type . '_d' . $day . '.png');

function wsoimg_is_current($path) {
  $up = wsoimg_update_text();
  if ($up === null) return wx_fresh($path, 1800) ? true : null;
  $m = wx_meta_read($path);
  return isset($m['update']) && $m['update'] === $up;
}
function wsoimg_refresh_checked($path) {
  global $type, $day, $view;
  $up = wsoimg_update_text();
  if ($up === null) return false; /* WPC cannot be reached: keep the older copy and warn */
  $out = wsoimg_render($type, $day, $view);
  if (!$out) return false;
  wx_save($path, $out[0]);
  wx_meta_write($path, array('update' => $up));
  if ($view === 'conus') wx_save(wx_cache_path('wsoimgm_cats_' . $type . '_d' . $day . '.json'), json_encode($out[1]));
  return true;
}
wx_serve_checked($path, 'image/png', 'wsoimg_' . $view . '_' . $type . '_d' . $day, 'wsoimg_is_current', 'wsoimg_refresh_checked', 'WPC unavailable', 1800);
