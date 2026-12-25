<?php
/* Highest WPC snow/ice probability (Days 1-3 chance maps) over Sullivan County NH and Windsor County VT.
   php/pppcounty.php -> JSON {days: {"1": {prod: {cycle: "YYYYMMDDHH", "33019": max, "50027": max} | null}}}
   max is the highest probability (0-1) of any source grid cell that touches the county, or null if the county
   has no data. Products: pw24ige4p00, pw24ige8p00, pw24ige12p0 (4/8/12 inch snow or more), pz24ige0p25 (0.25 inch ice or more).
   Same source, cycle choice and grid as the maps drawn by php/ppp.php (WPC GeoTIFF, web mercator, 1000 m cells).
   Cached 30 minutes in cache/pppcounty.json; the older copy is served if WPC cannot be reached. */
require __DIR__ . '/common.php';

$PRODS = array('pw24ige4p00', 'pw24ige8p00', 'pw24ige12p0', 'pz24ige0p25');
$COUNTIES = array('33019', '50027');
$maxAge = 1800;
$path = wx_cache_path('pppcounty.json');

/* ---------------- GeoTIFF reader (classic TIFF, little or big endian) ---------------- */
function wx_read_geotiff($b) {
  $le = substr($b, 0, 2) === 'II';
  $u16 = function ($o) use ($b, $le) { $v = unpack($le ? 'v' : 'n', substr($b, $o, 2)); return $v[1]; };
  $u32 = function ($o) use ($b, $le) { $v = unpack($le ? 'V' : 'N', substr($b, $o, 4)); return $v[1]; };
  if ($u16(2) != 42) throw new Exception('not classic TIFF');
  $ifd = $u32(4);
  $n = $u16($ifd);
  $tags = array();
  for ($i = 0; $i < $n; $i++) {
    $o = $ifd + 2 + 12 * $i;
    $tags[$u16($o)] = array($u16($o + 2), $u32($o + 4), $o + 8);
  }
  $sizes = array(1 => 1, 2 => 1, 3 => 2, 4 => 4, 5 => 8, 11 => 4, 12 => 8);
  $vals = function ($tag) use ($b, $tags, $sizes, $u16, $u32, $le) {
    if (!isset($tags[$tag])) return array();
    list($typ, $cnt, $vo) = $tags[$tag];
    $size = $sizes[$typ] * $cnt;
    $start = $size <= 4 ? $vo : $u32($vo);
    $out = array();
    for ($i = 0; $i < $cnt; $i++) {
      if ($typ == 3) $out[] = $u16($start + 2 * $i);
      elseif ($typ == 4) $out[] = $u32($start + 4 * $i);
      else throw new Exception('tag type ' . $typ);
    }
    return $out;
  };
  $W = $vals(256)[0]; $H = $vals(257)[0];
  $bits = $vals(258)[0]; $comp = $vals(259)[0];
  $fmt = isset($tags[339]) ? $vals(339)[0] : 1;
  $pred = isset($tags[317]) ? $vals(317)[0] : 1;
  if ($bits != 32 || $fmt != 3) throw new Exception('expected 32-bit float samples');
  if (isset($tags[322])) throw new Exception('tiled TIFF not supported');
  $offs = $vals(273); $cnts = $vals(279);
  $rps = isset($tags[278]) ? $vals(278)[0] : $H;
  $data = '';
  foreach ($offs as $i => $off) {
    $s = substr($b, $off, $cnts[$i]);
    if ($comp == 8 || $comp == 32946) { $s = gzuncompress($s); if ($s === false) throw new Exception('inflate failed'); }
    elseif ($comp != 1) throw new Exception('compression ' . $comp);
    $data .= $s;
  }
  if ($pred == 3) { /* floating point predictor, rare; undo per row */
    $row = $W * 4;
    for ($r = 0; $r < $H; $r++) {
      $base = $r * $row;
      for ($k = 1; $k < $row; $k++) $data[$base + $k] = chr((ord($data[$base + $k]) + ord($data[$base + $k - 1])) & 0xFF);
    }
    throw new Exception('floating point predictor not supported');
  } elseif ($pred != 1) throw new Exception('predictor ' . $pred);
  if (strlen($data) < $W * $H * 4) throw new Exception('short image data');
  return array($W, $H, $data, $le);
}

function wx_load_js_geojson($file, $var) {
  $p = dirname(__DIR__) . '/data/' . $file;
  if (!is_file($p)) return null;
  $s = file_get_contents($p);
  $k = strpos($s, '{');
  if ($k === false) return null;
  $s = substr($s, $k);
  $s = preg_replace('/;\s*$/', '', trim($s));
  return json_decode($s, true);
}

/* County polygons from data/counties.js, with lon/lat bounding boxes. */
function pc_counties($ids) {
  $fc = wx_load_js_geojson('counties.js', 'WX_COUNTIES');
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
function pc_in_ring($x, $y, $ring) {
  $inside = false;
  $n = count($ring);
  for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
    $xi = $ring[$i][0]; $yi = $ring[$i][1]; $xj = $ring[$j][0]; $yj = $ring[$j][1];
    if ((($yi > $y) !== ($yj > $y)) && ($x < ($xj - $xi) * ($y - $yi) / ($yj - $yi) + $xi)) $inside = !$inside;
  }
  return $inside;
}
function pc_in_county($x, $y, $c) {
  $bb = $c['bb'];
  if ($x < $bb[0] || $x > $bb[2] || $y < $bb[1] || $y > $bb[3]) return false;
  foreach ($c['polys'] as $poly) {
    if (!pc_in_ring($x, $y, $poly[0])) continue;
    $hole = false;
    for ($h = 1; $h < count($poly); $h++) if (pc_in_ring($x, $y, $poly[$h])) { $hole = true; break; }
    if (!$hole) return true;
  }
  return false;
}
function pc_seg_hit($a, $b, $c, $d) {
  $cr = function ($p, $q, $r) { return ($q[0] - $p[0]) * ($r[1] - $p[1]) - ($q[1] - $p[1]) * ($r[0] - $p[0]); };
  $d1 = $cr($c, $d, $a); $d2 = $cr($c, $d, $b); $d3 = $cr($a, $b, $c); $d4 = $cr($a, $b, $d);
  return (($d1 > 0 && $d2 < 0) || ($d1 < 0 && $d2 > 0)) && (($d3 > 0 && $d4 < 0) || ($d3 < 0 && $d4 > 0));
}
/* True if the lon/lat segment a-b crosses or touches any edge of the county. */
function pc_crosses($a, $b, $c) {
  foreach ($c['polys'] as $poly) foreach ($poly as $ring) {
    $n = count($ring);
    for ($i = 0; $i < $n - 1; $i++) if (pc_seg_hit($a, $b, $ring[$i], $ring[$i + 1])) return true;
  }
  return false;
}

function pc_merc($lon, $lat) {
  $R = 6378137.0;
  return array($R * deg2rad($lon), $R * log(tan(M_PI / 4 + deg2rad($lat) / 2)));
}
function pc_merc_inv($x, $y) {
  $R = 6378137.0;
  return array(rad2deg($x / $R), rad2deg(2 * atan(exp($y / $R)) - M_PI / 2));
}

/* Highest cell value over the county. Source cells are 1000 m squares in web mercator, columns from $X0,
   rows down from $Y0 (same as php/ppp.php). A cell counts if its center or any corner is in the county,
   or if a county edge crosses the cell. */
function pc_county_max($W, $H, $data, $le, $c) {
  $fmt = $le ? 'g' : 'G';
  $X0 = -13891219.958231343; $Y0 = 6341223.357938636;
  $bb = $c['bb'];
  list($mx0, $my0) = pc_merc($bb[0], $bb[1]);
  list($mx1, $my1) = pc_merc($bb[2], $bb[3]);
  $c0 = max(0, intval(floor(($mx0 - $X0) / 1000.0)) - 1); $c1 = min($W - 1, intval(floor(($mx1 - $X0) / 1000.0)) + 1);
  $r0 = max(0, intval(floor(($Y0 - $my1) / 1000.0)) - 1); $r1 = min($H - 1, intval(floor(($Y0 - $my0) / 1000.0)) + 1);
  $best = null;
  for ($r = $r0; $r <= $r1; $r++) {
    for ($col = $c0; $col <= $c1; $col++) {
      $v = unpack($fmt, substr($data, 4 * ($r * $W + $col), 4));
      $v = $v[1];
      if (!is_finite($v) || $v < 0) continue; /* negative: no data */
      if ($best !== null && $v <= $best) continue;
      $xa = $X0 + $col * 1000.0; $xb = $xa + 1000.0;
      $ya = $Y0 - $r * 1000.0; $yb = $ya - 1000.0;
      $corners = array();
      foreach (array(array(($xa + $xb) / 2, ($ya + $yb) / 2), array($xa, $ya), array($xb, $ya), array($xa, $yb), array($xb, $yb)) as $p)
        $corners[] = pc_merc_inv($p[0], $p[1]);
      $hit = false;
      foreach ($corners as $p) if (pc_in_county($p[0], $p[1], $c)) { $hit = true; break; }
      if (!$hit) {
        $k = $corners;
        $edges = array(array($k[1], $k[2]), array($k[2], $k[4]), array($k[4], $k[3]), array($k[3], $k[1]));
        foreach ($edges as $e) if (pc_crosses($e[0], $e[1], $c)) { $hit = true; break; }
      }
      if ($hit) $best = $v;
    }
  }
  return $best === null ? null : round($best, 4);
}

function pc_refresh($path) {
  global $PRODS, $COUNTIES;
  @set_time_limit(180);
  $counties = pc_counties($COUNTIES);
  if (count($counties) < count($COUNTIES)) return false;
  $js = wx_fetch('https://www.wpc.ncep.noaa.gov/Prob_Precip/current_cycle_co.js', 15);
  if ($js === null || !preg_match("/cycle\\s*=\\s*'(\\d{10})'/", $js, $m)) return false;
  $latest = $m[1];
  $t0 = gmmktime(intval(substr($latest, 8, 2)), 0, 0, intval(substr($latest, 4, 2)), intval(substr($latest, 6, 2)), intval(substr($latest, 0, 4)));
  $out = array('days' => array());
  $any = false;
  foreach (array(1, 2, 3) as $day) {
    $out['days'][$day] = array();
    foreach ($PRODS as $prod) {
      $res = null;
      /* Same choice as php/ppp.php: this cycle, else the newest of the previous 6 hourly cycles that has the file. */
      for ($back = 0; $back <= 6 && $res === null; $back++) {
        $cycle = gmdate('YmdH', $t0 - $back * 3600);
        $fh = 24 * $day - (intval(substr($cycle, 8, 2)) % 6);
        $url = 'https://www.wpc.ncep.noaa.gov/Prob_Precip/hourly-data/co/' . $cycle . '/geotiff/ppp_ndfd_co_' . $prod . '_' . $cycle . 'f' . sprintf('%03d', $fh) . '.geotiff';
        $tif = wx_fetch($url, 60);
        if ($tif === null || strlen($tif) <= 1000 || (substr($tif, 0, 2) !== 'II' && substr($tif, 0, 2) !== 'MM')) continue;
        try {
          list($W, $H, $data, $le) = wx_read_geotiff($tif);
        } catch (Exception $e) { continue; }
        $res = array('cycle' => $cycle);
        foreach ($counties as $id => $c) $res[$id] = pc_county_max($W, $H, $data, $le, $c);
      }
      if ($res !== null) $any = true;
      $out['days'][$day][$prod] = $res;
    }
  }
  if (!$any) return false;
  wx_save($path, json_encode($out));
  return true;
}

if (is_file($path) && filesize($path) > 0) {
  $stale = !wx_fresh($path, $maxAge);
  wx_serve_later($path, 'application/json', $stale ? 'stale-refreshing' : 'fresh');
  if ($stale && wx_lock_refresh('pppcounty')) pc_refresh($path);
  exit;
}
if (pc_refresh($path)) wx_serve($path, 'application/json', 'refreshed');
wx_fail('WPC snow/ice probability data not available');
