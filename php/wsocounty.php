<?php
/* Highest WPC experimental Winter Storm Outlook category over Sullivan County NH and Windsor County VT,
   read from WPC's current static PNG overlays (the source php/wsoimg.php draws when the polygon service is behind).
   php/wsocounty.php -> JSON {issue_time, snow: {day: {"33019": cat, "50027": cat}}, ice: {...}}
   cat is 10, 30, 50 or 80 (lower edge of the 10-30, 30-50, 50-80, >80% bands), 0 if no band of 10% or more, or null if not read.
   Placement as documented in php/wsoimg.php: columns linear in longitude, rows linear in Web Mercator y,
   corners xmin -125.811668332, ymin 24.714103649, xmax -64.964629385, ymax 57.560767331.
   Saved in cache/wsocounty.json and served while WPC's Last Update text is unchanged; otherwise recomputed before serving. Needs the GD extension. */
require __DIR__ . '/common.php';

if (!function_exists('imagecreatetruecolor')) wx_fail('PHP GD extension not available');
$maxAge = 1800;
$path = wx_cache_path('wsocounty.json');
$COUNTIES = array('33019', '50027');

function wc_cached($name, $url) {
  $p = wx_cache_path($name);
  $have = is_file($p) && filesize($p) > 0;
  $up = wsoimg_update_text_wc();
  $m = wx_meta_read($p);
  if ($have && (($up !== null && isset($m['update']) && $m['update'] === $up) || ($up === null))) return $p;
  $body = wx_fetch($url, 60);
  if ($body !== null && strlen($body) > 1000 && substr($body, 0, 8) === "\x89PNG\r\n\x1a\n") { wx_save($p, $body); wx_meta_write($p, array('update' => $up)); return $p; }
  return $have ? $p : null;
}

function wc_counties($ids) {
  $p = dirname(__DIR__) . '/data/counties.js';
  if (!is_file($p)) return array();
  $s = file_get_contents($p);
  $s = substr($s, strpos($s, '{'));
  $fc = json_decode(preg_replace('/;\s*$/', '', trim($s)), true);
  $out = array();
  if (!$fc) return $out;
  foreach ($fc['features'] as $f) {
    $id = $f['properties']['id'];
    if (!in_array($id, $ids, true)) continue;
    $g = $f['geometry'];
    $polys = $g['type'] === 'Polygon' ? array($g['coordinates']) : $g['coordinates'];
    $bb = array(180, 90, -180, -90);
    foreach ($polys as $poly) foreach ($poly[0] as $pt) {
      $bb[0] = min($bb[0], $pt[0]); $bb[1] = min($bb[1], $pt[1]);
      $bb[2] = max($bb[2], $pt[0]); $bb[3] = max($bb[3], $pt[1]);
    }
    $out[$id] = array('polys' => $polys, 'bb' => $bb);
  }
  return $out;
}
function wc_in_ring($x, $y, $ring) {
  $inside = false;
  $n = count($ring);
  for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
    $xi = $ring[$i][0]; $yi = $ring[$i][1]; $xj = $ring[$j][0]; $yj = $ring[$j][1];
    if ((($yi > $y) !== ($yj > $y)) && ($x < ($xj - $xi) * ($y - $yi) / ($yj - $yi) + $xi)) $inside = !$inside;
  }
  return $inside;
}
function wc_in_county($x, $y, $c) {
  $bb = $c['bb'];
  if ($x < $bb[0] || $x > $bb[2] || $y < $bb[1] || $y > $bb[3]) return false;
  foreach ($c['polys'] as $poly) {
    if (!wc_in_ring($x, $y, $poly[0])) continue;
    $hole = false;
    for ($h = 1; $h < count($poly); $h++) if (wc_in_ring($x, $y, $poly[$h])) { $hole = true; break; }
    if (!$hole) return true;
  }
  return false;
}
function wc_seg_hit($a, $b, $c, $d) {
  $cr = function ($p, $q, $r) { return ($q[0] - $p[0]) * ($r[1] - $p[1]) - ($q[1] - $p[1]) * ($r[0] - $p[0]); };
  $d1 = $cr($c, $d, $a); $d2 = $cr($c, $d, $b); $d3 = $cr($a, $b, $c); $d4 = $cr($a, $b, $d);
  return (($d1 > 0 && $d2 < 0) || ($d1 < 0 && $d2 > 0)) && (($d3 > 0 && $d4 < 0) || ($d3 < 0 && $d4 > 0));
}
function wc_crosses($a, $b, $c) {
  foreach ($c['polys'] as $poly) foreach ($poly as $ring) {
    $n = count($ring);
    for ($i = 0; $i < $n - 1; $i++) if (wc_seg_hit($a, $b, $ring[$i], $ring[$i + 1])) return true;
  }
  return false;
}
function wc_my($lat) { return log(tan(M_PI / 4 + deg2rad($lat) / 2)); }
function wc_lat($my) { return rad2deg(2 * atan(exp($my)) - M_PI / 2); }

function wc_county_max($s, $c) {
  $map = array(
    (1 << 16) | (191 << 8) | 206 => 10,
    (247 << 16) | (255 << 8) | 3 => 30,
    (255 << 16) | (0 << 8) | 0   => 50,
    (153 << 16) | (0 << 8) | 153 => 80,
  );
  $SW = imagesx($s); $SH = imagesy($s);
  $XMIN = -125.811668332; $YMIN = 24.714103649; $XMAX = -64.964629385; $YMAX = 57.560767331;
  $MTOP = wc_my($YMAX); $MBOT = wc_my($YMIN);
  $bb = $c['bb'];
  $c0 = max(0, intval(floor(($bb[0] - $XMIN) / ($XMAX - $XMIN) * $SW)) - 1);
  $c1 = min($SW - 1, intval(floor(($bb[2] - $XMIN) / ($XMAX - $XMIN) * $SW)) + 1);
  $r0 = max(0, intval(floor(($MTOP - wc_my($bb[3])) / ($MTOP - $MBOT) * $SH)) - 1);
  $r1 = min($SH - 1, intval(floor(($MTOP - wc_my($bb[1])) / ($MTOP - $MBOT) * $SH)) + 1);
  $best = 0;
  for ($r = $r0; $r <= $r1; $r++) {
    for ($col = $c0; $col <= $c1; $col++) {
      $v = imagecolorat($s, $col, $r);
      if ((($v >> 24) & 0x7F) >= 64) continue;
      $k = $v & 0xFFFFFF;
      if (!isset($map[$k]) || $map[$k] <= $best) continue;
      $xa = $XMIN + $col / $SW * ($XMAX - $XMIN); $xb = $XMIN + ($col + 1) / $SW * ($XMAX - $XMIN);
      $ya = wc_lat($MTOP - $r / $SH * ($MTOP - $MBOT)); $yb = wc_lat($MTOP - ($r + 1) / $SH * ($MTOP - $MBOT));
      $pts = array(array(($xa + $xb) / 2, ($ya + $yb) / 2), array($xa, $ya), array($xb, $ya), array($xa, $yb), array($xb, $yb));
      $hit = false;
      foreach ($pts as $p) if (wc_in_county($p[0], $p[1], $c)) { $hit = true; break; }
      if (!$hit) {
        $edges = array(array($pts[1], $pts[2]), array($pts[2], $pts[4]), array($pts[4], $pts[3]), array($pts[3], $pts[1]));
        foreach ($edges as $e) if (wc_crosses($e[0], $e[1], $c)) { $hit = true; break; }
      }
      if ($hit) $best = $map[$k];
    }
  }
  return $best;
}

function wc_refresh($path) {
  global $COUNTIES;
  @set_time_limit(120);
  $counties = wc_counties($COUNTIES);
  if (count($counties) < count($COUNTIES)) return false;
  $base = 'https://www.wpc.ncep.noaa.gov/wwd/wso/images/';
  $issue = null;
  $lp = wx_cache_path('wsoimg_last_update.txt');
  $lb = wx_fetch($base . 'wso_last_update.txt', 30);
  if ($lb !== null && preg_match('/Last Update:\s*(\d{4}Z\s+\w{3}\s+\w{3}\s+\d{1,2}\s+\d{4})/i', $lb, $m)) $issue = trim($m[1]);
  elseif (is_file($lp) && preg_match('/Last Update:\s*(\d{4}Z\s+\w{3}\s+\w{3}\s+\d{1,2}\s+\d{4})/i', file_get_contents($lp), $m)) $issue = trim($m[1]);
  $out = array('issue_time' => $issue);
  $any = false;
  foreach (array('snow' => 'sn', 'ice' => 'ice') as $type => $code) {
    $out[$type] = array();
    foreach (array(1, 2, 3, 4) as $day) {
      $n = 'WSO_' . $code . '_d' . $day;
      $src = wc_cached('wsoimg_src_' . $n . '.png', $base . $n . '.png');
      $s = $src ? @imagecreatefrompng($src) : null;
      if (!$s) { $out[$type][$day] = null; continue; }
      $row = array();
      foreach ($counties as $id => $c) $row[$id] = wc_county_max($s, $c);
      imagedestroy($s);
      $out[$type][$day] = $row;
      $any = true;
    }
  }
  if (!$any) return false;
  wx_save($path, json_encode($out));
  return true;
}

/* WPC's Winter Storm Outlook "Last Update" text, cached 60 s (same signal file as php/wsoimg.php). */
function wsoimg_update_text_wc() {
  return wx_signal('wso_last_update', function () {
    $b = wx_fetch('https://www.wpc.ncep.noaa.gov/wwd/wso/images/wso_last_update.txt', 20);
    if ($b === null || !preg_match('/Last Update:\s*(\d{4}Z\s+\w{3}\s+\w{3}\s+\d{1,2}\s+\d{4})/i', $b, $m)) return null;
    return trim($m[1]);
  });
}
function wc_is_current($path) {
  $up = wsoimg_update_text_wc();
  if ($up === null) return wx_fresh($path, 1800) ? true : null;
  $m = wx_meta_read($path);
  return isset($m['update']) && $m['update'] === $up;
}
function wc_refresh_checked($path) {
  $up = wsoimg_update_text_wc();
  if ($up === null) return false; /* WPC cannot be reached: keep the older copy and warn */
  if (!wc_refresh($path)) return false;
  wx_meta_write($path, array('update' => $up));
  return true;
}
wx_serve_checked($path, 'application/json', 'wsocounty', 'wc_is_current', 'wc_refresh_checked', 'WPC unavailable', 1800);
