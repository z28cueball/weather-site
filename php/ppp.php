<?php
/* WPC snow/ice probability maps (Days 1-3), recolored in the old WPC PWPF colors:
     Slight   at least 10%: blue  (0,0,255)
     Moderate at least 40%: green (0,139,0)
     High     at least 70%: red   (255,0,0)
   php/ppp.php?day=1..3&prod=pw24ige4p00|pw24ige8p00|pw24ige12p0|pz24ige0p25&view=local|ne|conus -> PNG
   Reads WPC's GeoTIFF (32-bit float, deflate) directly with zlib; needs the GD extension to draw. */
require __DIR__ . '/common.php';
require __DIR__ . '/pppperiods.php';

$PRODS = array(
  'pw24ige4p00' => '4" Snow or More',
  'pw24ige8p00' => '8" Snow or More',
  'pw24ige12p0' => '12" Snow or More',
  'pz24ige0p25' => '0.25" Ice or More',
);
$day = isset($_GET['day']) ? intval($_GET['day']) : 0;
$prod = isset($_GET['prod']) ? $_GET['prod'] : '';
$view = isset($_GET['view']) ? $_GET['view'] : 'ne';
/* Spans of Days 1-3 for the captions and the Overview hazard lines:
   php/ppp.php?spans=1 -> JSON {cycle, days: {1: {cycle, fh, span}, ...}, wx_warning if WPC is unavailable} */
if (isset($_GET['spans'])) {
  header('Content-Type: application/json');
  header('Cache-Control: no-cache');
  $plan = ppp_plan('pw24ige4p00');
  $sp = wx_cache_path('ppp_v4_spans.json');
  if (is_array($plan)) {
    $out = array('cycle' => $plan['cycle'], 'days' => array());
    foreach ($plan['steps'] as $d => $fh) $out['days'][$d] = array('cycle' => $plan['cycle'], 'fh' => $fh, 'span' => ppp_span_text($plan['cycle'], $fh));
    wx_save($sp, json_encode($out));
    echo json_encode($out);
    exit;
  }
  if (is_file($sp)) {
    $out = json_decode(file_get_contents($sp), true);
    $out['wx_warning'] = 'WPC unavailable, showing ' . ppp_saved_label($sp, $out['cycle']);
    header('X-WX-Cache: stale');
    echo json_encode($out);
    exit;
  }
  http_response_code(503);
  echo json_encode(array('error' => 'WPC probability data not available'));
  exit;
}

if ($day < 1 || $day > 3 || !isset($PRODS[$prod]) || !in_array($view, array('local', 'ne', 'conus'), true)) {
  http_response_code(400); exit('bad parameters');
}
if (!function_exists('imagecreatetruecolor')) wx_fail('PHP GD extension not available');


$path = wx_cache_path('ppp_v4_' . $view . '_d' . $day . '_' . $prod . '.png'); /* v4: bundled TrueType font, larger title, run, span and legend text */

function ppp_refresh($day, $prod, $label, $view, $path) {
  @set_time_limit(120);
  $plan = ppp_plan($prod);
  if (!is_array($plan)) return false;
  $png = null;
  $cycle = $plan['cycle'];
  $fh = $plan['steps'][$day];
  try {
    /* If this run does not have this day's file, use the same period from the newest of the previous runs that has it. */
    $t0 = ppp_cycle_time($cycle);
    for ($back = 0; $back <= 3 && $png === null; $back++) {
      $c = gmdate('YmdH', $t0 - $back * 3600);
      $f = $fh + $back; /* same valid period: one hour earlier in the run, one step later */
      if ($back > 0 && ppp_has_file($c, $prod, $f) !== true) continue;
      $tif = wx_fetch(ppp_file_url($c, $prod, $f), 60);
      if ($tif !== null && strlen($tif) > 1000 && (substr($tif, 0, 2) === 'II' || substr($tif, 0, 2) === 'MM')) {
        $png = wx_render_ppp($tif, $day, $prod, $label, $view, $c, $f);
        if ($png !== null) { $cycle = $c; $fh = $f; }
      }
    }
  } catch (Exception $e) {
    $png = null;
  }
  if ($png === null) return false;
  wx_save($path, $png);
  $meta = array('cycle' => $cycle, 'fh' => $fh, 'span' => ppp_span_text($cycle, $fh));
  $lab = ppp_saved_label($path, $cycle);
  if ($lab) $meta['label'] = $lab . ' run';
  wx_meta_write($path, $meta);
  return true;
}

/* Current if the saved copy is from the run and period the newest run gives for this day. */
function ppp_is_current($path) {
  global $day, $prod;
  if (isset($_GET['gb76t'])) return false; /* TEMP timing: force a redraw */
  $plan = ppp_plan($prod);
  if ($plan === null) return null;
  if ($plan === false) return null;
  $m = wx_meta_read($path);
  if (!isset($m['cycle'], $m['fh'])) return false;
  if ($m['cycle'] === $plan['cycle'] && intval($m['fh']) === $plan['steps'][$day]) return true;
  /* A copy drawn from an earlier run for the same valid period, because this run's file was not posted then:
     current only while this run still lacks the file. */
  $endSaved = ppp_cycle_time($m['cycle']) + intval($m['fh']) * 3600;
  $endPlan = ppp_cycle_time($plan['cycle']) + $plan['steps'][$day] * 3600;
  if ($endSaved === $endPlan && $m['cycle'] < $plan['cycle']) return ppp_has_file($plan['cycle'], $prod, $plan['steps'][$day]) !== true;
  return false;
}

wx_serve_checked($path, 'image/png', 'ppp_v4_' . $view . '_d' . $day . '_' . $prod,
  'ppp_is_current',
  function ($path) use ($day, $prod, $view, $PRODS) { return ppp_refresh($day, $prod, $PRODS[$prod], $view, $path); },
  'WPC unavailable');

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
      elseif ($typ == 12) { $v = unpack($le ? 'e' : 'E', substr($b, $start + 8 * $i, 8)); $out[] = $v[1]; }
      elseif ($typ == 2) $out[] = substr($b, $start, $cnt);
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
  /* Grid definition from the header: size, ModelPixelScale (33550), ModelTiepoint (33922), projection name (34737). */
  $scale = isset($tags[33550]) ? $vals(33550) : array();
  $tie = isset($tags[33922]) ? $vals(33922) : array();
  $ascii = isset($tags[34737]) ? $vals(34737) : array();
  $grid = array('w' => $W, 'h' => $H, 'scale' => $scale, 'tie' => $tie, 'name' => isset($ascii[0]) ? $ascii[0] : '');
  return array($W, $H, $data, $le, $grid);
}

/* ---------------- projection (same as the site's browser maps) ---------------- */
function wx_lcc_fwd($lon, $lat) {
  $R = 6378137.0; $D = M_PI / 180;
  $p1 = 33 * $D; $p2 = 45 * $D;
  $n = log(cos($p1) / cos($p2)) / log(tan(M_PI / 4 + $p2 / 2) / tan(M_PI / 4 + $p1 / 2));
  $F = cos($p1) * pow(tan(M_PI / 4 + $p1 / 2), $n) / $n;
  $rho0 = $R * $F / pow(tan(M_PI / 4 + 39 * $D / 2), $n);
  $rho = $R * $F / pow(tan(M_PI / 4 + $lat * $D / 2), $n);
  $th = $n * ($lon + 96) * $D;
  return array($rho * sin($th), $rho0 - $rho * cos($th));
}
function wx_lcc_inv($x, $y) {
  static $R = 6378137.0, $D = null, $n = null, $F = null, $rho0 = null;
  if ($n === null) { /* fixed projection constants, computed once */
    $D = M_PI / 180;
    $p1 = 33 * $D; $p2 = 45 * $D;
    $n = log(cos($p1) / cos($p2)) / log(tan(M_PI / 4 + $p2 / 2) / tan(M_PI / 4 + $p1 / 2));
    $F = cos($p1) * pow(tan(M_PI / 4 + $p1 / 2), $n) / $n;
    $rho0 = $R * $F / pow(tan(M_PI / 4 + 39 * $D / 2), $n);
  }
  $rho = ($n < 0 ? -1 : 1) * sqrt($x * $x + ($rho0 - $y) * ($rho0 - $y));
  $th = atan2($x, $rho0 - $y);
  $lon = ($th / $n) / $D - 96;
  $lat = (2 * atan(pow($R * $F / $rho, 1 / $n)) - M_PI / 2) / $D;
  return array($lon, $lat);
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

function wx_text($im, $size, $x, $y, $text, $color, $font, $stroke = null) {
  if ($font) {
    if ($stroke !== null) {
      for ($dx = -2; $dx <= 2; $dx++) for ($dy = -2; $dy <= 2; $dy++) if ($dx || $dy) imagettftext($im, $size, 0, $x + $dx, $y + $dy, $stroke, $font, $text);
    }
    imagettftext($im, $size, 0, $x, $y, $color, $font, $text);
  } else {
    $f = $size >= 20 ? 5 : 3;
    imagestring($im, $f, $x, $y - imagefontheight($f) + 2, $text, $color);
  }
}

function wx_render_ppp($tif, $day, $prod, $label, $view, $cycle, $fh) {
  list($SW, $SH, $data, $le, $grid) = wx_read_geotiff($tif);
  $unpackFmt = $le ? 'g' : 'G';

  if ($view === 'ne') { $bbox = array(-80.8, 40.3, -66.7, 47.6); $scale = 700.0; $counties = true; }
  elseif ($view === 'local') { $bbox = array(-73.85, 42.45, -70.30, 45.60); $scale = 200.0; $counties = true; }
  else { $bbox = array(-125.0, 24.0, -66.0, 50.0); $scale = 3000.0; $counties = false; }

  /* projected extent of the view, sampled along its edges */
  $xs = array(); $ys = array();
  list($x0, $y0, $x1, $y1) = $bbox;
  for ($i = 0; $i <= 199; $i++) {
    $t = $i / 199;
    foreach (array(array($x0 + ($x1 - $x0) * $t, $y0), array($x0 + ($x1 - $x0) * $t, $y1)) as $p) { $q = wx_lcc_fwd($p[0], $p[1]); $xs[] = $q[0]; $ys[] = $q[1]; }
  }
  for ($i = 0; $i <= 99; $i++) {
    $t = $i / 99;
    foreach (array(array($x0, $y0 + ($y1 - $y0) * $t), array($x1, $y0 + ($y1 - $y0) * $t)) as $p) { $q = wx_lcc_fwd($p[0], $p[1]); $xs[] = $q[0]; $ys[] = $q[1]; }
  }
  $xmin = min($xs); $xmax = max($xs); $ymin = min($ys); $ymax = max($ys);
  $w = intval(($xmax - $xmin) / $scale); $h = intval(($ymax - $ymin) / $scale);
  $fs = 24; /* title size in points (bundled DejaVu Sans Bold); the band above the map holds three lines */
  $top = 186;

  $im = imagecreatetruecolor($w, $h + $top);
  /* Shared look of the site's filled maps: light blue water, white land (states filled below, before the data). */
  $white = imagecolorallocate($im, 255, 255, 255);
  $water = imagecolorallocate($im, 214, 230, 242);
  imagefill($im, 0, 0, $white);
  imagefilledrectangle($im, 0, $top, $w - 1, $h + $top - 1, $water);
  $blue = imagecolorallocate($im, 0, 0, 255);
  $green = imagecolorallocate($im, 0, 139, 0);
  $red = imagecolorallocate($im, 255, 0, 0);

  /* boundaries */
  $toPx = function ($lon, $lat) use ($xmin, $ymax, $scale, $top) { $q = wx_lcc_fwd($lon, $lat); return array(($q[0] - $xmin) / $scale, $top + ($ymax - $q[1]) / $scale); };
  $drawFc = function ($fc, $color, $thick) use ($im, $toPx, $w, $h, $top) {
    if (!$fc) return;
    imagesetthickness($im, $thick);
    foreach ($fc['features'] as $f) {
      $g = $f['geometry']; if (!$g) continue;
      $polys = $g['type'] === 'Polygon' ? array($g['coordinates']) : ($g['type'] === 'MultiPolygon' ? $g['coordinates'] : array());
      foreach ($polys as $poly) foreach ($poly as $ring) {
        $prev = null;
        foreach ($ring as $pt) {
          $p = $toPx($pt[0], $pt[1]);
          if ($prev !== null) {
            /* clip roughly: skip segments far outside */
            if (!(($p[0] < -50 && $prev[0] < -50) || ($p[0] > $w + 50 && $prev[0] > $w + 50) || ($p[1] < $top - 50 && $prev[1] < $top - 50) || ($p[1] > $h + $top + 50 && $prev[1] > $h + $top + 50)))
              imageline($im, intval(round($prev[0])), intval(round($prev[1])), intval(round($p[0])), intval(round($p[1])), $color);
          }
          $prev = $p;
        }
      }
    }
    imagesetthickness($im, 1);
  };
  /* land: fill each state white (holes such as lakes stay water) */
  $fillStates = function ($fc, $landColor, $waterColor) use ($im, $toPx) {
    if (!$fc) return;
    foreach ($fc['features'] as $f) {
      $g = $f['geometry']; if (!$g) continue;
      $polys = $g['type'] === 'Polygon' ? array($g['coordinates']) : ($g['type'] === 'MultiPolygon' ? $g['coordinates'] : array());
      foreach ($polys as $poly) foreach ($poly as $i => $ring) {
        $pts = array();
        foreach ($ring as $pt) { $p = $toPx($pt[0], $pt[1]); $pts[] = intval(round($p[0])); $pts[] = intval(round($p[1])); }
        if (count($pts) >= 6) imagefilledpolygon($im, $pts, $i === 0 ? $landColor : $waterColor);
      }
    }
  };
  $statesFc = wx_load_js_geojson('states.js', 'WX_STATES');
  $fillStates($statesFc, $white, $water);

  /* source grid: web mercator. Each output pixel's source cell is looked up in a table saved per view
     (built on the first draw, rebuilt if the WPC grid definition in the file header changes). */
  $GLOBALS['wx_lut_mtime_before'] = @filemtime(wx_cache_path('ppp_lut_' . $view . '.bin'));
  $lut = wx_ppp_lookup($view, $w, $h, $xmin, $ymax, $scale, $SW, $SH, $grid);
  $GLOBALS['wx_t_lut'] = (@filemtime(wx_cache_path('ppp_lut_' . $view . '.bin')) !== $GLOBALS['wx_lut_mtime_before'] || !is_file(wx_cache_path('ppp_lut_' . $view . '.bin'))) ? 'built' : 'reused'; /* TEMP */
  $lutBase = $lut['base'];
  $lutData = $lut['data'];
  $rowBytes = $w * 4;
  for ($py = 0; $py < $h; $py++) {
    $row = unpack('V*', substr($lutData, $lutBase + $py * $rowBytes, $rowBytes));
    $pyTop = $py + $top;
    for ($px = 0; $px < $w; $px++) {
      $idx = $row[$px + 1];
      if ($idx === 0xFFFFFFFF) continue;
      $v = unpack($unpackFmt, substr($data, 4 * $idx, 4));
      $v = $v[1];
      if ($v < 0.10) continue;
      imagesetpixel($im, $px, $pyTop, $v >= 0.70 ? $red : ($v >= 0.40 ? $green : $blue));
    }
  }
  unset($lut, $lutData, $row);
  unset($data);

  imagefilledrectangle($im, 0, 0, $w - 1, $top - 1, $white); /* clear title area in case lines ran into it */
  if ($counties) $drawFc(wx_load_js_geojson('counties.js', 'WX_COUNTIES'), imagecolorallocate($im, 160, 160, 160), 1);
  $drawFc($statesFc, imagecolorallocate($im, 64, 64, 64), 1);
  imagefilledrectangle($im, 0, 0, $w - 1, $top - 1, $white);

  /* titles and legend: larger and bold, in the band above the map (title, run, valid span) and a compact legend panel */
  $font = wx_font(true);
  $black = imagecolorallocate($im, 0, 0, 0);
  $gray = imagecolorallocate($im, 40, 40, 40);
  $vname = $view === 'ne' ? 'Northeast' : ($view === 'local' ? 'Local' : 'Nationwide');
  wx_text($im, $fs, 8, 44, 'Day ' . $day . ': Chance of ' . $label . '  (' . $vname . ')', $black, $font);
  $cyc = substr($cycle, 0, 4) . '-' . substr($cycle, 4, 2) . '-' . substr($cycle, 6, 2) . ' ' . substr($cycle, 8, 2) . 'Z';
  $cs = 20;
  wx_text($im, $cs, 8, 100, 'WPC probability data, cycle ' . $cyc, $gray, $font);
  wx_text($im, $cs, 8, 156, 'Valid ' . ppp_span_text($cycle, $fh), $black, $font);
  /* legend: upper left of the map, white panel behind */
  $lf = 20; /* legend text in points */
  $bh = 26; /* legend color box height */
  $items = array(array($blue, 'Slight: at least 10%'), array($green, 'Moderate: at least 40%'), array($red, 'High: at least 70%'));
  $lw = 0;
  foreach ($items as $it) {
    if ($font) { $bb = imagettfbbox($lf, 0, $font, $it[1]); $tw = abs($bb[2] - $bb[0]); } else { $tw = imagefontwidth(5) * strlen($it[1]); }
    $lw = max($lw, $tw);
  }
  $rowH = $bh + 12;
  $panel = imagecolorallocatealpha($im, 255, 255, 255, 19); /* about 85% opaque */
  imagealphablending($im, true);
  imagefilledrectangle($im, 6, $top + 6, intval(6 + $lw + $bh * 1.4 + 22), intval($top + 6 + count($items) * $rowH + 6), $panel);
  $box = imagecolorallocate($im, 102, 102, 102);
  $lx = 10;
  foreach ($items as $i => $it) {
    $ly = $top + 10 + $i * $rowH;
    imagefilledrectangle($im, $lx, $ly, intval($lx + $bh * 1.4), $ly + $bh, $it[0]);
    imagerectangle($im, $lx, $ly, intval($lx + $bh * 1.4), $ly + $bh, $box);
    wx_text($im, $lf, intval($lx + $bh * 1.4 + 8), $ly + $bh - 4, $it[1], $black, $font);
  }
  ob_start();
  imagepng($im, null, 6);
  $png = ob_get_clean();
  imagedestroy($im);
  return $png;
}

/* ---------------- saved per-pixel lookup of the WPC source grid ----------------
   File cache/ppp_lut_<view>.bin:
     'PPPLUT1\n' (8 bytes), header length (uint32 LE), header JSON, then w*h source cell indexes
     (uint32 LE, row by row; 0xFFFFFFFF = outside the source grid).
   The header holds the output size and the GeoTIFF grid definition the table was built for:
   width, height, ModelPixelScale, ModelTiepoint and the GeoAsciiParams projection name. */

/* Grid definition as a comparable string, or null if the file lacks a usable one. */
function wx_ppp_grid_key($grid) {
  if (count($grid['scale']) < 2 || count($grid['tie']) < 6) return null;
  if (!($grid['scale'][0] > 0) || !($grid['scale'][1] > 0)) return null;
  return json_encode(array($grid['w'], $grid['h'], $grid['scale'], $grid['tie'], $grid['name']), JSON_PRESERVE_ZERO_FRACTION);
}

/* Returns array('data' => string, 'base' => offset of the indexes). */
function wx_ppp_lookup($view, $w, $h, $xmin, $ymax, $scale, $SW, $SH, $grid) {
  $key = wx_ppp_grid_key($grid);
  $want = json_encode(array('w' => $w, 'h' => $h, 'grid' => $key));
  $path = wx_cache_path('ppp_lut_' . $view . '.bin');
  $need = 12 + $w * $h * 4;
  if ($key !== null) {
    $got = wx_ppp_lookup_read($path, $want, $need);
    if ($got !== null) return $got;
  }
  $lock = $key !== null ? wx_lock_wait('ppp_lut_' . $view, 60) : false;
  if ($lock !== false && $lock !== true) {
    /* Built by another request while this one waited? */
    $got = wx_ppp_lookup_read($path, $want, $need);
    if ($got !== null) { wx_unlock($lock); return $got; }
  }
  $body = wx_ppp_lookup_build($w, $h, $xmin, $ymax, $scale, $SW, $SH, $grid, $key !== null);
  if ($key !== null && $lock !== false) {
    $hdr = json_encode(array('w' => $w, 'h' => $h, 'grid' => $key));
    wx_save($path, "PPPLUT1\n" . pack('V', strlen($hdr)) . $hdr . $body);
  }
  if ($lock !== false) wx_unlock($lock);
  return array('data' => $body, 'base' => 0);
}

function wx_ppp_lookup_read($path, $want, $need) {
  if (!is_file($path) || filesize($path) < $need) return null;
  $s = @file_get_contents($path);
  if ($s === false || substr($s, 0, 8) !== "PPPLUT1\n") return null;
  $hl = unpack('V', substr($s, 8, 4)); $hl = $hl[1];
  if ($hl > 4096 || strlen($s) !== 12 + $hl + ($need - 12)) return null;
  if (substr($s, 12, $hl) !== $want) return null;
  return array('data' => $s, 'base' => 12 + $hl);
}

/* Builds the indexes. With a usable grid definition, the file's own tiepoint and pixel scale are used;
   otherwise the earlier fixed values (tiepoint -13891219.958231343, 6341223.357938636, 1000 m cells). */
function wx_ppp_lookup_build($w, $h, $xmin, $ymax, $scale, $SW, $SH, $grid, $fromFile) {
  $R = 6378137.0;
  if ($fromFile) {
    $sx = $grid['scale'][0]; $sy = $grid['scale'][1];
    $ti = $grid['tie'][0]; $tj = $grid['tie'][1];
    $X0 = $grid['tie'][3]; $Y0 = $grid['tie'][4];
  } else {
    $sx = 1000.0; $sy = 1000.0; $ti = 0.0; $tj = 0.0;
    $X0 = -13891219.958231343; $Y0 = 6341223.357938636;
  }
  $parts = array();
  for ($py = 0; $py < $h; $py++) {
    $Y = $ymax - ($py + 0.5) * $scale;
    $row = '';
    for ($px = 0; $px < $w; $px++) {
      $X = $xmin + ($px + 0.5) * $scale;
      list($lon, $lat) = wx_lcc_inv($X, $Y);
      $mx = $R * deg2rad($lon);
      $my = $R * log(tan(M_PI / 4 + deg2rad($lat) / 2));
      $c = intval(floor(($mx - $X0) / $sx + $ti));
      $r = intval(floor(($Y0 - $my) / $sy + $tj));
      $row .= pack('V', ($c < 0 || $c >= $SW || $r < 0 || $r >= $SH) ? 0xFFFFFFFF : $r * $SW + $c);
    }
    $parts[] = $row;
  }
  return implode('', $parts);
}
