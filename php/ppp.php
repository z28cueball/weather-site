<?php
/* WPC snow/ice probability maps (Days 1-3), recolored in the old WPC PWPF colors:
     Slight   at least 10%: blue  (0,0,255)
     Moderate at least 40%: green (0,139,0)
     High     at least 70%: red   (255,0,0)
   php/ppp.php?day=1..3&prod=pw24ige4p00|pw24ige8p00|pw24ige12p0|pz24ige0p25&view=local|ne|conus -> PNG
   Reads WPC's GeoTIFF (32-bit float, deflate) directly with zlib; needs the GD extension to draw. */
require __DIR__ . '/common.php';

$PRODS = array(
  'pw24ige4p00' => '4" Snow or More',
  'pw24ige8p00' => '8" Snow or More',
  'pw24ige12p0' => '12" Snow or More',
  'pz24ige0p25' => '0.25" Ice or More',
);
$day = isset($_GET['day']) ? intval($_GET['day']) : 0;
$prod = isset($_GET['prod']) ? $_GET['prod'] : '';
$view = isset($_GET['view']) ? $_GET['view'] : 'ne';
if ($day < 1 || $day > 3 || !isset($PRODS[$prod]) || !in_array($view, array('local', 'ne', 'conus'), true)) {
  http_response_code(400); exit('bad parameters');
}
if (!function_exists('imagecreatetruecolor')) wx_fail('PHP GD extension not available');

$maxAge = 1800; /* 30 minutes; WPC updates the probabilities hourly */
$path = wx_cache_path('ppp_v2_' . $view . '_d' . $day . '_' . $prod . '.png'); /* v2: shared filled-map style */

function ppp_refresh($day, $prod, $label, $view, $path) {
  @set_time_limit(120);
  $png = null;
  try {
    $js = wx_fetch('https://www.wpc.ncep.noaa.gov/Prob_Precip/current_cycle_co.js', 15);
    if ($js !== null && preg_match("/cycle\s*=\s*'(\d{10})'/", $js, $m)) {
      $latest = $m[1];
      /* WPC posts the later forecast hours some time after a new cycle is announced (Day 3 can be missing
         for a while). If this cycle does not have the file yet, use the newest of the previous 6 hourly cycles that does. */
      $t0 = gmmktime(intval(substr($latest, 8, 2)), 0, 0, intval(substr($latest, 4, 2)), intval(substr($latest, 6, 2)), intval(substr($latest, 0, 4)));
      for ($back = 0; $back <= 6 && $png === null; $back++) {
        $cycle = gmdate('YmdH', $t0 - $back * 3600);
        /* 24 h periods end at 00/06/12/18Z, so fhour = 24*day - (cycleHour mod 6). */
        $fh = 24 * $day - (intval(substr($cycle, 8, 2)) % 6);
        $url = 'https://www.wpc.ncep.noaa.gov/Prob_Precip/hourly-data/co/' . $cycle . '/geotiff/ppp_ndfd_co_' . $prod . '_' . $cycle . 'f' . sprintf('%03d', $fh) . '.geotiff';
        $tif = wx_fetch($url, 60);
        if ($tif !== null && strlen($tif) > 1000 && (substr($tif, 0, 2) === 'II' || substr($tif, 0, 2) === 'MM')) {
          $png = wx_render_ppp($tif, $day, $prod, $label, $view, $cycle);
        }
      }
    }
  } catch (Exception $e) {
    $png = null;
  }
  if ($png !== null) wx_save($path, $png);
  return $png !== null;
}

/* A saved copy is always served right away; if it is older than 30 minutes it is refreshed after sending. */
if (is_file($path) && filesize($path) > 0) {
  $stale = !wx_fresh($path, $maxAge);
  wx_serve_later($path, 'image/png', $stale ? 'stale-refreshing' : 'fresh');
  if ($stale && wx_lock_refresh('ppp_' . $view . '_d' . $day . '_' . $prod)) ppp_refresh($day, $prod, $PRODS[$prod], $view, $path);
  exit;
}
if (ppp_refresh($day, $prod, $PRODS[$prod], $view, $path)) wx_serve($path, 'image/png', 'refreshed');
wx_fail('WPC probability map not available');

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

function wx_font() {
  $c = array(
    dirname(__DIR__) . '/fonts/DejaVuSans.ttf',
    '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
    '/usr/share/fonts/dejavu/DejaVuSans.ttf',
    '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf',
    '/usr/share/fonts/liberation/LiberationSans-Regular.ttf',
    '/Library/Fonts/Arial.ttf', 'C:/Windows/Fonts/arial.ttf',
  );
  foreach ($c as $f) if (is_file($f)) return $f;
  return null;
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

function wx_render_ppp($tif, $day, $prod, $label, $view, $cycle) {
  list($SW, $SH, $data, $le) = wx_read_geotiff($tif);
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
  $top = intval($h * 0.07) + 10;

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
  $fillStates(wx_load_js_geojson('states.js', 'WX_STATES'), $white, $water);

  /* source grid: web mercator, 1000 m pixels */
  $R = 6378137.0;
  $X0 = -13891219.958231343; $Y0 = 6341223.357938636;
  for ($py = 0; $py < $h; $py++) {
    $Y = $ymax - ($py + 0.5) * $scale;
    for ($px = 0; $px < $w; $px++) {
      $X = $xmin + ($px + 0.5) * $scale;
      list($lon, $lat) = wx_lcc_inv($X, $Y);
      $mx = $R * deg2rad($lon);
      $my = $R * log(tan(M_PI / 4 + deg2rad($lat) / 2));
      $c = intval(floor(($mx - $X0) / 1000.0));
      $r = intval(floor(($Y0 - $my) / 1000.0));
      if ($c < 0 || $c >= $SW || $r < 0 || $r >= $SH) continue;
      $v = unpack($unpackFmt, substr($data, 4 * ($r * $SW + $c), 4));
      $v = $v[1];
      if ($v < 0.10) continue;
      imagesetpixel($im, $px, $py + $top, $v >= 0.70 ? $red : ($v >= 0.40 ? $green : $blue));
    }
  }
  unset($data);

  imagefilledrectangle($im, 0, 0, $w - 1, $top - 1, $white); /* clear title area in case lines ran into it */
  if ($counties) $drawFc(wx_load_js_geojson('counties.js', 'WX_COUNTIES'), imagecolorallocate($im, 160, 160, 160), 1);
  $drawFc(wx_load_js_geojson('states.js', 'WX_STATES'), imagecolorallocate($im, 64, 64, 64), 1);
  imagefilledrectangle($im, 0, 0, $w - 1, $top - 1, $white);

  /* titles and legend */
  $font = wx_font();
  $black = imagecolorallocate($im, 0, 0, 0);
  $gray = imagecolorallocate($im, 60, 60, 60);
  $fs = max(14, intval($w / 45));
  wx_text($im, $fs, 8, 4 + $fs, 'Day ' . $day . ': Chance of ' . $label . '  (' . ($view === 'ne' ? 'Northeast' : ($view === 'local' ? 'Local' : 'Nationwide')) . ')', $black, $font);
  $cyc = substr($cycle, 0, 4) . '-' . substr($cycle, 4, 2) . '-' . substr($cycle, 6, 2) . ' ' . substr($cycle, 8, 2) . 'Z';
  wx_text($im, intval($fs * 0.7), 8, 6 + $fs + intval($fs * 0.7) + 2, 'WPC probability data, cycle ' . $cyc, $gray, $font);
  /* legend: same as the browser-drawn filled maps (WX.legend): font max(11, w/70), swatch 1.4 x fs by fs,
     white panel behind, upper left */
  $lf = max(11, intval(round($w / 70)));
  $items = array(array($blue, 'Slight: at least 10%'), array($green, 'Moderate: at least 40%'), array($red, 'High: at least 70%'));
  $lw = 0;
  foreach ($items as $it) {
    if ($font) { $bb = imagettfbbox($lf, 0, $font, $it[1]); $tw = abs($bb[2] - $bb[0]); } else { $tw = imagefontwidth(3) * strlen($it[1]); }
    $lw = max($lw, $tw);
  }
  $panel = imagecolorallocatealpha($im, 255, 255, 255, 19); /* about 85% opaque */
  imagealphablending($im, true);
  imagefilledrectangle($im, 6, $top + 6, intval(6 + $lw + $lf * 1.4 + 20), intval($top + 6 + count($items) * ($lf + 6) + 8), $panel);
  $box = imagecolorallocate($im, 102, 102, 102);
  $lx = 10;
  foreach ($items as $i => $it) {
    $ly = $top + 10 + $i * ($lf + 6);
    imagefilledrectangle($im, $lx, $ly, intval($lx + $lf * 1.4), $ly + $lf, $it[0]);
    imagerectangle($im, $lx, $ly, intval($lx + $lf * 1.4), $ly + $lf, $box);
    wx_text($im, $lf, intval($lx + $lf * 1.4 + 6), $ly + $lf, $it[1], $black, $font);
  }
  ob_start();
  imagepng($im, null, 6);
  $png = ob_get_clean();
  imagedestroy($im);
  return $png;
}
