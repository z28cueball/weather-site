<?php
/* Precipitation type radar from NOAA MRMS, for the radar cards.
   php/ptype.php?view=local|ne|conus -> PNG map: MRMS composite reflectivity colored by MRMS precipitation type,
   on the site's Lambert conformal projection (same frame as js/site.js WX.setupCanvas), with the site's
   plain basemap, a short legend, the valid time and the source credit.
   Sources (raw GRIB2 files, whose data section is a PNG of the grid values):
     https://mrms.ncep.noaa.gov/2D/PrecipFlag/MRMS_PrecipFlag_00.00_YYYYMMDD-HHMMSS.grib2.gz
       MRMS PrecipFlag, 0.01 degree, every 2 min. Values (UserTable_MRMS_PrecipFlags):
       -3 no coverage, 0 no precipitation, 1 warm stratiform rain, 3 snow, 6 convective rain,
       7 rain mixed with hail, 10 cold stratiform rain, 91 tropical/stratiform rain mix,
       96 tropical/convective rain mix. There is no mixed-precipitation or freezing-rain flag.
     https://mrms.ncep.noaa.gov/2D/MergedReflectivityQCComposite/MRMS_MergedReflectivityQCComposite_00.50_YYYYMMDD-HHMMSS.grib2.gz
       MRMS quality controlled composite reflectivity, same grid; the file closest in time to the PrecipFlag file.
   Grid: 7000 x 3500, first pixel center 54.995N 129.995W, 0.01 degree steps, rows north to south.
   Colors: snow in blues, all rain types (and rain mixed with hail) in greens/yellows/reds, by reflectivity.
   Shown where reflectivity is at least 5 dBZ and the type is a precipitation type.
   Saved in cache/ and served while MRMS has no newer file; otherwise redrawn before serving.
   An older copy is served, with a warning drawn on it, only if MRMS cannot be reached. Needs GD and zlib. */
require __DIR__ . '/common.php';

$view = isset($_GET['view']) ? $_GET['view'] : 'ne';
if (!in_array($view, array('local', 'ne', 'conus'), true)) { http_response_code(400); exit('bad parameters'); }
if (!function_exists('imagecreatetruecolor')) wx_fail('PHP GD extension not available');

$maxAge = 180;
$path = wx_cache_path('ptype_' . $view . '.png');

define('PTYPE_BASE', 'https://mrms.ncep.noaa.gov/2D/');

/* Latest file names in an MRMS directory, newest last: array of array(stamp 'YYYYMMDD-HHMMSS', name). */
function ptype_list($dir, $prefix) {
  $html = wx_fetch(PTYPE_BASE . $dir . '/', 20);
  if ($html === null) return array();
  if (!preg_match_all('/' . preg_quote($prefix, '/') . '(\d{8}-\d{6})\.grib2\.gz/', $html, $m, PREG_SET_ORDER)) return array();
  $out = array();
  foreach ($m as $x) $out[$x[1]] = $x[0];
  ksort($out);
  $res = array();
  foreach ($out as $stamp => $name) $res[] = array($stamp, $name);
  return $res;
}
function ptype_stamp_time($stamp) {
  return gmmktime(intval(substr($stamp, 9, 2)), intval(substr($stamp, 11, 2)), intval(substr($stamp, 13, 2)),
                  intval(substr($stamp, 4, 2)), intval(substr($stamp, 6, 2)), intval(substr($stamp, 0, 4)));
}

/* Extract the PNG from GRIB2 (section 7, data representation template 41 = PNG packing) and the
   scaling from section 5. Returns array(png, reference, binaryScale, decimalScale) or null. */
function ptype_grib_png($gz) {
  $g = @gzdecode($gz);
  if ($g === false || substr($g, 0, 4) !== 'GRIB') return null;
  $p = 16; $png = null; $ref = null; $bs = 0; $ds = 0;
  $n = strlen($g);
  while ($p + 5 <= $n) {
    $len = unpack('N', substr($g, $p, 4))[1];
    $sec = ord($g[$p + 4]);
    if ($len < 5) break;
    if ($sec === 5) {
      $tmpl = unpack('n', substr($g, $p + 9, 2))[1];
      if ($tmpl !== 41) return null;
      $ref = unpack('G', substr($g, $p + 11, 4))[1];
      $bs = unpack('n', substr($g, $p + 15, 2))[1]; if ($bs >= 32768) $bs -= 65536;
      $ds = unpack('n', substr($g, $p + 17, 2))[1]; if ($ds >= 32768) $ds -= 65536;
    } elseif ($sec === 7) {
      $png = substr($g, $p + 5, $len - 5);
    }
    $p += $len;
  }
  if ($png === null || $ref === null) return null;
  return array($png, $ref, $bs, $ds);
}

function ptype_add($a, $b) {
  $s = ''; $n = strlen($a);
  for ($i = 0; $i < $n; $i++) $s .= chr((ord($a[$i]) + ord($b[$i])) & 255);
  return $s;
}

/* Decode a non-interlaced 8- or 16-bit grayscale PNG, keeping only rows $y0..$y1 and columns $x0..$x1.
   Returns array of cropped rows, each a string of samples (1 byte, or 2 big-endian bytes, per sample). */
function ptype_png_crop($png, $x0, $x1, $y0, $y1) {
  if (substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n") return null;
  $p = 8; $idat = ''; $w = 0; $h = 0; $depth = 0;
  $n = strlen($png);
  while ($p + 8 <= $n) {
    $len = unpack('N', substr($png, $p, 4))[1];
    $type = substr($png, $p + 4, 4);
    if ($type === 'IHDR') {
      $hd = unpack('Nw/Nh/Cdepth/Ccolor/Ccomp/Cfilt/Cinter', substr($png, $p + 8, 13));
      if ($hd['color'] !== 0 || $hd['inter'] !== 0 || ($hd['depth'] !== 8 && $hd['depth'] !== 16)) return null;
      $w = $hd['w']; $h = $hd['h']; $depth = $hd['depth'];
    } elseif ($type === 'IDAT') {
      $idat .= substr($png, $p + 8, $len);
    } elseif ($type === 'IEND') break;
    $p += 12 + $len;
  }
  if (!$w || $x0 < 0 || $y0 < 0 || $x1 >= $w || $y1 >= $h) return null;
  $raw = @zlib_decode($idat);
  if ($raw === false) return null;
  $bpp = $depth === 16 ? 2 : 1;
  $stride = $w * $bpp;
  $prev = str_repeat("\0", $stride);
  $pos = 0; $rows = array();
  for ($y = 0; $y < $h && $y <= $y1; $y++) {
    $f = ord($raw[$pos]);
    $line = substr($raw, $pos + 1, $stride);
    $pos += $stride + 1;
    if ($f === 0) {
      $cur = $line;
    } elseif ($f === 2) {
      $cur = ptype_add($line, $prev);
    } else {
      $cur = '';
      for ($i = 0; $i < $stride; $i++) {
        $x = ord($line[$i]);
        $a = $i >= $bpp ? ord($cur[$i - $bpp]) : 0;
        if ($f === 1) {
          $x += $a;
        } else {
          $b = ord($prev[$i]);
          if ($f === 3) {
            $x += ($a + $b) >> 1;
          } else {
            $c = $i >= $bpp ? ord($prev[$i - $bpp]) : 0;
            $pp = $a + $b - $c; $pa = abs($pp - $a); $pb = abs($pp - $b); $pc = abs($pp - $c);
            $x += ($pa <= $pb && $pa <= $pc) ? $a : ($pb <= $pc ? $b : $c);
          }
        }
        $cur .= chr($x & 255);
      }
    }
    if ($y >= $y0) $rows[] = substr($cur, $x0 * $bpp, ($x1 - $x0 + 1) * $bpp);
    $prev = $cur;
  }
  return array($rows, $bpp);
}


function ptype_font() {
  foreach (array('/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf', '/usr/share/fonts/dejavu/DejaVuSans.ttf',
                 '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf', '/usr/share/fonts/liberation/LiberationSans-Regular.ttf') as $f) if (is_file($f)) return $f;
  return null;
}
/* Text with the top-left at ($x, $y); $size in pixels. Falls back to the built-in GD font. */
function ptype_text($im, $size, $x, $y, $text, $color, $font) {
  if ($font && function_exists('imagettftext')) imagettftext($im, $size * 0.75, 0, $x, $y + intval(round($size * 0.78)), $color, $font, $text);
  else imagestring($im, $size >= 15 ? 5 : ($size >= 12 ? 4 : 2), $x, $y, $text, $color);
}
function ptype_text_width($size, $text, $font) {
  if ($font && function_exists('imagettfbbox')) { $bb = imagettfbbox($size * 0.75, 0, $font, $text); return abs($bb[2] - $bb[0]); }
  return imagefontwidth($size >= 15 ? 5 : ($size >= 12 ? 4 : 2)) * strlen($text);
}

/* ---------------- projection and canvas size (same as js/site.js WX.setupCanvas) ---------------- */
function ptype_lcc($lon, $lat) {
  $R = 6378137.0; $D = M_PI / 180;
  $p1 = 33 * $D; $p2 = 45 * $D;
  $n = log(cos($p1) / cos($p2)) / log(tan(M_PI / 4 + $p2 / 2) / tan(M_PI / 4 + $p1 / 2));
  $F = cos($p1) * pow(tan(M_PI / 4 + $p1 / 2), $n) / $n;
  $rho0 = $R * $F / pow(tan(M_PI / 4 + 39 * $D / 2), $n);
  $rho = $R * $F / pow(tan(M_PI / 4 + $lat * $D / 2), $n);
  $th = $n * ($lon + 96) * $D;
  return array($rho * sin($th), $rho0 - $rho * cos($th));
}
function ptype_lcc_inv($x, $y) {
  $R = 6378137.0; $D = M_PI / 180;
  $p1 = 33 * $D; $p2 = 45 * $D;
  $n = log(cos($p1) / cos($p2)) / log(tan(M_PI / 4 + $p2 / 2) / tan(M_PI / 4 + $p1 / 2));
  $F = cos($p1) * pow(tan(M_PI / 4 + $p1 / 2), $n) / $n;
  $rho0 = $R * $F / pow(tan(M_PI / 4 + 39 * $D / 2), $n);
  $rho = sqrt($x * $x + ($rho0 - $y) * ($rho0 - $y));
  $th = atan2($x, $rho0 - $y);
  $lon = ($th / $n) / $D - 96;
  $lat = (2 * atan(pow($R * $F / $rho, 1 / $n)) - M_PI / 2) / $D;
  return array($lon, $lat);
}
function ptype_frame($view) {
  if ($view === 'local') $b = array(-73.85, 42.45, -70.30, 45.60);
  elseif ($view === 'conus') $b = array(-125.0, 24.0, -66.0, 50.0);
  else $b = array(-80.8, 40.3, -66.7, 47.6);
  $w = $view === 'conus' ? 1200 : 1000;
  $xs = array(); $ys = array();
  for ($i = 0; $i <= 50; $i++) {
    $t = $i / 50;
    foreach (array(array($b[0] + ($b[2] - $b[0]) * $t, $b[1]), array($b[0] + ($b[2] - $b[0]) * $t, $b[3]),
                   array($b[0], $b[1] + ($b[3] - $b[1]) * $t), array($b[2], $b[1] + ($b[3] - $b[1]) * $t)) as $p) {
      $q = ptype_lcc($p[0], $p[1]); $xs[] = $q[0]; $ys[] = $q[1];
    }
  }
  return array(min($xs), max($ys), $w / (max($xs) - min($xs)), $w, intval(round($w * (max($ys) - min($ys)) / (max($xs) - min($xs)))), $b);
}

function ptype_load_js_geojson($file) {
  $p = dirname(__DIR__) . '/data/' . $file;
  if (!is_file($p)) return null;
  $s = file_get_contents($p);
  $k = strpos($s, '{');
  if ($k === false) return null;
  $s = preg_replace('/;\s*$/', '', trim(substr($s, $k)));
  return json_decode($s, true);
}

/* Color ramp: $stops = array(dBZ => array(r, g, b)), linear between stops. */
function ptype_ramp($stops, $dbz) {
  $keys = array_keys($stops);
  if ($dbz <= $keys[0]) return $stops[$keys[0]];
  for ($i = 1; $i < count($keys); $i++) {
    if ($dbz <= $keys[$i]) {
      $a = $stops[$keys[$i - 1]]; $b = $stops[$keys[$i]];
      $t = ($dbz - $keys[$i - 1]) / ($keys[$i] - $keys[$i - 1]);
      return array(intval(round($a[0] + ($b[0] - $a[0]) * $t)), intval(round($a[1] + ($b[1] - $a[1]) * $t)), intval(round($a[2] + ($b[2] - $a[2]) * $t)));
    }
  }
  return $stops[$keys[count($keys) - 1]];
}

function ptype_render($view, &$validStamp) {
  @set_time_limit(180);
  @ini_set('memory_limit', '512M');
  $flags = ptype_list('PrecipFlag', 'MRMS_PrecipFlag_00.00_');
  if (!$flags) return null;
  $refls = ptype_list('MergedReflectivityQCComposite', 'MRMS_MergedReflectivityQCComposite_00.50_');
  if (!$refls) return null;

  /* Newest PrecipFlag that has a reflectivity file within 3 minutes; try the newest three. */
  $flag = null; $refl = null;
  for ($k = count($flags) - 1; $k >= max(0, count($flags) - 3) && $flag === null; $k--) {
    $ft = ptype_stamp_time($flags[$k][0]);
    $best = null; $bd = 1e9;
    foreach ($refls as $r) { $d = abs(ptype_stamp_time($r[0]) - $ft); if ($d < $bd) { $bd = $d; $best = $r; } }
    if ($best !== null && $bd <= 180) { $flag = $flags[$k]; $refl = $best; }
  }
  if ($flag === null) return null;

  list($xmin, $ymax, $scale, $w, $h, $bbox) = ptype_frame($view);

  /* Source window: lat/lon range covered by the output frame. The frame is the projected bounding box of
     the view, so its corners can lie outside the view's lon/lat box (the top edge bulges north). */
  list($xminF, $ymaxF, $scaleF, $wF, $hF, $bboxF) = ptype_frame($view);
  $lonMin = 999; $lonMax = -999; $latMin = 999; $latMax = -999;
  for ($i = 0; $i <= 100; $i++) {
    $t = $i / 100;
    foreach (array(array($t * ($wF - 1), 0), array($t * ($wF - 1), $hF - 1), array(0, $t * ($hF - 1)), array($wF - 1, $t * ($hF - 1))) as $p) {
      list($lon, $lat) = ptype_lcc_inv($xminF + ($p[0] + 0.5) / $scaleF, $ymaxF - ($p[1] + 0.5) / $scaleF);
      $lonMin = min($lonMin, $lon); $lonMax = max($lonMax, $lon); $latMin = min($latMin, $lat); $latMax = max($latMax, $lat);
    }
  }
  $GW = 7000; $GH = 3500; $LON0 = -129.995; $LAT0 = 54.995;
  $x0 = max(0, intval(floor(($lonMin - $LON0) / 0.01)) - 2);
  $x1 = min($GW - 1, intval(ceil(($lonMax - $LON0) / 0.01)) + 2);
  $y0 = max(0, intval(floor(($LAT0 - $latMax) / 0.01)) - 2);
  $y1 = min($GH - 1, intval(ceil(($LAT0 - $latMin) / 0.01)) + 2);

  $fg = wx_fetch(PTYPE_BASE . 'PrecipFlag/' . $flag[1], 60);
  $rg = wx_fetch(PTYPE_BASE . 'MergedReflectivityQCComposite/' . $refl[1], 60);
  if ($fg === null || $rg === null) return null;
  $fp = ptype_grib_png($fg); unset($fg);
  $rp = ptype_grib_png($rg); unset($rg);
  if (!$fp || !$rp) return null;
  $fc = ptype_png_crop($fp[0], $x0, $x1, $y0, $y1); unset($fp[0]);
  $rc = ptype_png_crop($rp[0], $x0, $x1, $y0, $y1); unset($rp[0]);
  if (!$fc || !$rc) return null;
  list($frows, $fbpp) = $fc; list($rrows, $rbpp) = $rc;
  $cw = $x1 - $x0 + 1;

  /* value = reference / 10^decimalScale + sample * 2^binaryScale / 10^decimalScale */
  $fmul = pow(2, $fp[2]) / pow(10, $fp[3]); $fref = $fp[1] / pow(10, $fp[3]);
  $rmul = pow(2, $rp[2]) / pow(10, $rp[3]); $rref = $rp[1] / pow(10, $rp[3]);

  $top = 48;
  $im = imagecreatetruecolor($w, $h + $top);
  $water = imagecolorallocate($im, 214, 230, 242);
  $land = imagecolorallocate($im, 244, 244, 240);
  $white = imagecolorallocate($im, 255, 255, 255);
  imagefill($im, 0, 0, $white);
  imagefilledrectangle($im, 0, $top, $w - 1, $h + $top - 1, $water);

  $toPx = function ($lon, $lat) use ($xmin, $ymax, $scale, $top) { $q = ptype_lcc($lon, $lat); return array(($q[0] - $xmin) * $scale, $top + ($ymax - $q[1]) * $scale); };
  $states = ptype_load_js_geojson('states.js');
  if ($states) {
    foreach ($states['features'] as $f) {
      $g = $f['geometry']; if (!$g) continue;
      $polys = $g['type'] === 'Polygon' ? array($g['coordinates']) : ($g['type'] === 'MultiPolygon' ? $g['coordinates'] : array());
      foreach ($polys as $poly) foreach ($poly as $i => $ring) {
        $pts = array();
        foreach ($ring as $pt) { $p = $toPx($pt[0], $pt[1]); $pts[] = intval(round($p[0])); $pts[] = intval(round($p[1])); }
        if (count($pts) >= 6) imagefilledpolygon($im, $pts, $i === 0 ? $land : $water);
      }
    }
  }

  /* Rain types: greens through yellow and orange to red. Snow: light to dark blues, then violet for very heavy. */
  $rainStops = array(5 => array(150, 225, 150), 15 => array(40, 180, 40), 25 => array(0, 120, 0), 35 => array(240, 230, 0), 45 => array(255, 150, 0), 55 => array(230, 0, 0), 65 => array(150, 0, 0));
  $snowStops = array(5 => array(200, 225, 255), 15 => array(130, 180, 250), 25 => array(60, 120, 235), 35 => array(20, 60, 190), 45 => array(10, 25, 130), 55 => array(70, 0, 140), 65 => array(120, 0, 170));
  $rainTypes = array(1 => 1, 6 => 1, 7 => 1, 10 => 1, 91 => 1, 96 => 1);
  $cols = array();
  $thr = 5.0;
  for ($py = 0; $py < $h; $py++) {
    $Y = $ymax - ($py + 0.5) / $scale;
    for ($px = 0; $px < $w; $px++) {
      $X = $xmin + ($px + 0.5) / $scale;
      list($lon, $lat) = ptype_lcc_inv($X, $Y);
      $gx = intval(round(($lon - $LON0) / 0.01)) - $x0;
      $gy = intval(round(($LAT0 - $lat) / 0.01)) - $y0;
      if ($gx < 0 || $gx >= $cw || $gy < 0 || $gy >= count($frows) || $gy >= count($rrows)) continue;
      if ($rbpp === 2) { $o = $gx * 2; $rs = (ord($rrows[$gy][$o]) << 8) | ord($rrows[$gy][$o + 1]); }
      else $rs = ord($rrows[$gy][$gx]);
      $dbz = $rref + $rs * $rmul;
      if ($dbz < $thr) continue;
      $fv = $fref + ord($frows[$gy][$gx]) * $fmul;
      $fv = intval(round($fv));
      if ($fv === 3) $kind = 's';
      elseif (isset($rainTypes[$fv])) $kind = 'r';
      else continue;
      $key = $kind . intval(floor($dbz * 2));
      if (!isset($cols[$key])) {
        $c = ptype_ramp($kind === 's' ? $snowStops : $rainStops, $dbz);
        $cols[$key] = imagecolorallocate($im, $c[0], $c[1], $c[2]);
      }
      imagesetpixel($im, $px, $py + $top, $cols[$key]);
    }
  }
  unset($frows, $rrows, $fc, $rc);

  /* boundaries over the data, as on the Local radar cards */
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
            if (!(($p[0] < -50 && $prev[0] < -50) || ($p[0] > $w + 50 && $prev[0] > $w + 50) || ($p[1] < $top - 50 && $prev[1] < $top - 50) || ($p[1] > $h + $top + 50 && $prev[1] > $h + $top + 50)))
              imageline($im, intval(round($prev[0])), intval(round($prev[1])), intval(round($p[0])), intval(round($p[1])), $color);
          }
          $prev = $p;
        }
      }
    }
    imagesetthickness($im, 1);
  };
  if ($view !== 'conus') $drawFc(ptype_load_js_geojson('counties.js'), imagecolorallocate($im, 180, 180, 180), 1);
  $drawFc($states, imagecolorallocate($im, 80, 80, 80), 2);
  imagefilledrectangle($im, 0, 0, $w - 1, $top - 1, $white);

  /* title, valid time, credit */
  $black = imagecolorallocate($im, 0, 0, 0);
  $font = ptype_font();
  $vt = ptype_stamp_time($flag[0]);
  $tz = new DateTimeZone('America/New_York');
  $dt = new DateTime('@' . $vt);
  $dt->setTimezone($tz);
  $vname = $view === 'local' ? 'Local' : ($view === 'conus' ? 'Nationwide' : 'Northeast');
  ptype_text($im, 19, 8, 4, 'Precipitation type radar, ' . $vname . ' (NOAA MRMS)', $black, $font);
  ptype_text($im, 14, 8, 27, 'Valid ' . $dt->format('g:i A T D M j Y') . '.  Radar data: NOAA MRMS.', $black, $font);

  /* legend: Rain and Snow gradient bars with dBZ labels */
  $lf = max(14, intval(round($w / 56))); /* legend text, same size as the winter chance map legends */
  $barW = intval($lf * 12); $barH = $lf;
  $lx = 10; $ly = $top + 10;
  $panel = imagecolorallocatealpha($im, 255, 255, 255, 19);
  imagealphablending($im, true);
  $labW = $lf * 3;
  imagefilledrectangle($im, 6, $top + 6, $lx + $labW + $barW + 14, $ly + 2 * ($barH + $lf + 12) + $lf + 2, $panel);
  $gray = imagecolorallocate($im, 60, 60, 60);
  $box = imagecolorallocate($im, 102, 102, 102);
  foreach (array(array('Rain', $rainStops), array('Snow', $snowStops)) as $i => $it) {
    $yy = $ly + $i * ($barH + $lf + 12);
    ptype_text($im, $lf + 2, $lx, $yy - 1, $it[0], $black, $font);
    $bx = $lx + $labW;
    for ($x = 0; $x < $barW; $x++) {
      $dbz = 5 + (65 - 5) * $x / max(1, $barW - 1);
      $c = ptype_ramp($it[1], $dbz);
      imageline($im, $bx + $x, $yy, $bx + $x, $yy + $barH, imagecolorallocate($im, $c[0], $c[1], $c[2]));
    }
    imagerectangle($im, $bx, $yy, $bx + $barW - 1, $yy + $barH, $box);
    foreach (array(5, 15, 25, 35, 45, 55, 65) as $d) {
      $x = $bx + intval(round(($d - 5) / 60 * ($barW - 1)));
      $tw = ptype_text_width(11, strval($d), $font);
      ptype_text($im, 11, max($bx, min($bx + $barW - $tw, $x - intval($tw / 2))), $yy + $barH + 2, strval($d), $gray, $font);
    }
  }
  ptype_text($im, 11, $lx, $ly + 2 * ($barH + $lf + 12) - 2, 'dBZ', $gray, $font);

  ob_start();
  imagepng($im, null, 6);
  $png = ob_get_clean();
  imagedestroy($im);
  $validStamp = $flag[0];
  return $png;
}

/* Freshness: the newest PrecipFlag file stamp in MRMS's directory listing (cached 60 s). */
function ptype_newest() {
  return wx_signal('ptype_newest', function () {
    $flags = ptype_list('PrecipFlag', 'MRMS_PrecipFlag_00.00_');
    return $flags ? $flags[count($flags) - 1][0] : null;
  });
}
function ptype_is_current($path) {
  $n = ptype_newest();
  if ($n === null) return wx_fresh($path, 180) ? true : null;
  $m = wx_meta_read($path);
  if (!isset($m['newest'])) return false;
  /* The drawn file can be a little older than the newest listed if it had no matching reflectivity file. */
  return $m['newest'] === $n || (isset($m['stamp']) && $m['stamp'] === $n);
}
function ptype_refresh_checked($path) {
  global $view;
  $n = ptype_newest();
  $vs = null;
  $png = ptype_render($view, $vs);
  if (!$png) return false;
  wx_save($path, $png);
  $meta = array('newest' => $n, 'stamp' => $vs);
  if ($vs) {
    $d = new DateTime('@' . ptype_stamp_time($vs));
    $d->setTimezone(new DateTimeZone('America/New_York'));
    $meta['label'] = $d->format('g:i A M j');
  }
  wx_meta_write($path, $meta);
  return true;
}
wx_serve_checked($path, 'image/png', 'ptype_' . $view, 'ptype_is_current', 'ptype_refresh_checked', 'MRMS unavailable', 180);
