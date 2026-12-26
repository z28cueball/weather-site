<?php
/* Shared helpers for the refresh-on-load PHP scripts. No cron needed:
   each request checks whether the saved copy in ../cache is from the newest upstream data and serves it
   if so; otherwise it redraws or refetches first, then serves. The older copy is served only if the
   upstream cannot be reached or the redraw fails, with a short warning. */

define('WX_CACHE_DIR', dirname(__DIR__) . '/cache');

function wx_cache_path($name) {
  if (!is_dir(WX_CACHE_DIR)) @mkdir(WX_CACHE_DIR, 0775, true);
  return WX_CACHE_DIR . '/' . $name;
}

$GLOBALS['wx_t_fetch'] = 0.0; /* TEMP timing */
/* Download a URL. Returns the body or null. */
function wx_fetch($url, $timeout = 25) {
  $t0 = microtime(true);
  if (function_exists('curl_init')) {
    $c = curl_init($url);
    curl_setopt_array($c, array(
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_FOLLOWLOCATION => true,
      CURLOPT_CONNECTTIMEOUT => 10,
      CURLOPT_TIMEOUT => $timeout,
      CURLOPT_USERAGENT => 'weather-site (robnoll.com)',
    ));
    $body = curl_exec($c);
    $code = curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    curl_close($c);
    $GLOBALS['wx_t_fetch'] += microtime(true) - $t0;
    return ($body !== false && $code >= 200 && $code < 300) ? $body : null;
  }
  $ctx = stream_context_create(array('http' => array('timeout' => $timeout, 'user_agent' => 'weather-site (robnoll.com)')));
  $body = @file_get_contents($url, false, $ctx);
  $GLOBALS['wx_t_fetch'] += microtime(true) - $t0;
  return $body === false ? null : $body;
}

function wx_fresh($path, $maxAge) {
  return is_file($path) && filesize($path) > 0 && (time() - filemtime($path)) < $maxAge;
}

function wx_save($path, $data) {
  $tmp = $path . '.' . getmypid() . '.' . mt_rand() . '.tmp';
  if (@file_put_contents($tmp, $data) !== false) @rename($tmp, $path);
  @unlink($tmp);
}

/* Serve $path with headers. $state is fresh, refreshed or stale (upstream failed, older copy served). */
function wx_serve($path, $type, $state) {
  header('Content-Type: ' . $type);
  header('Cache-Control: no-cache');
  header('X-WX-Cache: ' . $state);
  header('X-WX-Cache-Time: ' . gmdate('c', filemtime($path)));
  header('X-WX-Timing: fetch=' . round($GLOBALS['wx_t_fetch'], 3) . ' total=' . round(microtime(true) - $_SERVER['REQUEST_TIME_FLOAT'], 3) . (isset($GLOBALS['wx_t_lut']) ? ' lut=' . $GLOBALS['wx_t_lut'] : '')); /* TEMP */
  readfile($path);
  exit;
}

/* Check-then-redraw-then-serve.
   $isCurrent($path) returns true if the saved copy is from the newest upstream data, false if it is older,
   or null if the upstream could not be checked.
   $refresh($path) redraws or refetches the saved copy and returns true on success.
   A current copy is served at once. An older copy is redrawn first, then served. Other requests for the
   same file wait (up to $wait seconds) for a redraw already running instead of redrawing again.
   The older copy is served, marked stale, only if the upstream cannot be reached or the redraw fails;
   $warn is then a short warning such as 'WPC unavailable', shown on images (drawn on the image) or,
   for JSON, sent in the X-WX-Warning header. */
function wx_serve_checked($path, $type, $name, $isCurrent, $refresh, $warn, $maxAge = 0, $wait = 90) {
  @set_time_limit(240);
  $have = is_file($path) && filesize($path) > 0;
  $state = wx_check_state($path, $have, $isCurrent, $maxAge);
  if ($state === 'fresh') wx_serve($path, $type, 'fresh');
  $lock = wx_lock_wait($name, $wait);
  if ($lock === false) {
    /* Another request is still redrawing this file after the wait. */
    if ($have) wx_serve_stale($path, $type, $warn);
    wx_fail('Data not available yet');
  }
  /* The copy may have been redrawn while this request waited for the lock. */
  clearstatcache();
  $have = is_file($path) && filesize($path) > 0;
  $state = wx_check_state($path, $have, $isCurrent, $maxAge);
  if ($state === 'fresh') { wx_unlock($lock); wx_serve($path, $type, 'fresh'); }
  $before = $have ? filemtime($path) . ':' . filesize($path) : '';
  $ok = false;
  if ($state !== 'unknown' || !$have || ($maxAge > 0 && !wx_fresh($path, $maxAge)) || $maxAge == 0) {
    $ok = (bool)call_user_func($refresh, $path);
  }
  wx_unlock($lock);
  clearstatcache();
  if ($ok && is_file($path) && filesize($path) > 0) wx_serve($path, $type, 'refreshed');
  if (is_file($path) && filesize($path) > 0) wx_serve_stale($path, $type, $warn);
  wx_fail('Data not available');
}

/* 'fresh', 'old' or 'unknown'. With no upstream signal ($isCurrent null), fresh means younger than $maxAge. */
function wx_check_state($path, $have, $isCurrent, $maxAge) {
  if ($isCurrent === null) return ($have && wx_fresh($path, $maxAge)) ? 'fresh' : 'old';
  $cur = call_user_func($isCurrent, $path);
  if ($cur === null) {
    /* Upstream check failed. A copy younger than $maxAge is still served as is; otherwise try the redraw,
       which fails too if the upstream is down, and then the older copy is served with the warning. */
    if ($maxAge > 0 && $have && wx_fresh($path, $maxAge)) return 'fresh';
    return 'unknown';
  }
  return ($have && $cur) ? 'fresh' : 'old';
}

/* Serve the older saved copy with the warning. Images get the warning drawn along the bottom. */
function wx_serve_stale($path, $type, $warn) {
  $text = $warn . ', showing ' . wx_saved_text($path);
  header('X-WX-Warning: ' . $text);
  if (strpos($type, 'image/') === 0 && function_exists('imagecreatefromstring')) {
    $im = @imagecreatefromstring(file_get_contents($path));
    if ($im) {
      if (!imageistruecolor($im)) imagepalettetotruecolor($im);
      wx_draw_warning($im, $text);
      header('Content-Type: image/png');
      header('Cache-Control: no-cache');
      header('X-WX-Cache: stale');
      header('X-WX-Cache-Time: ' . gmdate('c', filemtime($path)));
      imagepng($im);
      exit;
    }
  }
  if (strpos($type, 'json') !== false) {
    $j = json_decode(file_get_contents($path), true);
    if (is_array($j)) {
      $j['wx_warning'] = $text;
      header('Content-Type: ' . $type);
      header('Cache-Control: no-cache');
      header('X-WX-Cache: stale');
      header('X-WX-Cache-Time: ' . gmdate('c', filemtime($path)));
      echo json_encode($j);
      exit;
    }
  }
  wx_serve($path, $type, 'stale');
}

/* When the saved copy was made, in ET, e.g. '3:41 AM Dec 26'. Uses the copy's saved-time meta if present. */
function wx_saved_text($path) {
  $m = wx_meta_read($path);
  $t = isset($m['saved']) ? intval($m['saved']) : filemtime($path);
  if (!empty($m['label'])) return $m['label'];
  $d = new DateTime('@' . $t);
  $d->setTimezone(new DateTimeZone('America/New_York'));
  return $d->format('g:i A M j');
}

/* Fonts for text drawn on server-made images. The bundled DejaVu Sans files in ../fonts are used first,
   because the web host has no system TrueType fonts; without them GD falls back to its small built-in font.
   Returns a font file path, or null if none is available or GD has no FreeType support. */
function wx_font($bold = false) {
  if (!function_exists('imagettftext')) return null;
  $name = $bold ? 'DejaVuSans-Bold.ttf' : 'DejaVuSans.ttf';
  $lib = $bold ? 'LiberationSans-Bold.ttf' : 'LiberationSans-Regular.ttf';
  $c = array(
    dirname(__DIR__) . '/fonts/' . $name,
    '/usr/share/fonts/truetype/dejavu/' . $name,
    '/usr/share/fonts/dejavu/' . $name,
    '/usr/share/fonts/truetype/liberation/' . $lib,
    '/usr/share/fonts/liberation/' . $lib,
  );
  foreach ($c as $f) if (is_file($f)) return $f;
  return null;
}

function wx_draw_warning($im, $text) {
  $w = imagesx($im); $h = imagesy($im);
  imagealphablending($im, true);
  $size = max(14, intval($w / 45));
  $font = wx_font(true);
  $bh = intval($size * 1.8);
  $bg = imagecolorallocate($im, 255, 236, 179);
  $fg = imagecolorallocate($im, 120, 0, 0);
  imagefilledrectangle($im, 0, $h - $bh, $w - 1, $h - 1, $bg);
  if ($font) imagettftext($im, $size, 0, 10, $h - intval($bh / 2) + intval($size / 2), $fg, $font, $text);
  else imagestring($im, 5, 10, $h - $bh + intval($bh / 4), $text, $fg);
}

/* Small sidecar file next to a saved copy: cycle, stamp, span and so on. */
function wx_meta_read($path) {
  $p = $path . '.meta';
  if (!is_file($p)) return array();
  $j = json_decode(file_get_contents($p), true);
  return is_array($j) ? $j : array();
}
function wx_meta_write($path, $meta) {
  $meta['saved'] = time();
  wx_save($path . '.meta', json_encode($meta));
}

/* Short-lived cache of an upstream freshness check (default 60 s), so several files on one page share it.
   $fn returns a string signal, or null if the upstream could not be checked (failures are cached 20 s). */
function wx_signal($name, $fn, $ttl = 60) {
  $p = wx_cache_path('sig_' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $name));
  if (is_file($p)) {
    $age = time() - filemtime($p);
    $v = file_get_contents($p);
    if ($v === '' && $age < 20) return null;
    if ($v !== '' && $age < $ttl) return $v;
  }
  $v = call_user_func($fn);
  wx_save($p, $v === null ? '' : strval($v));
  return $v;
}

/* HEAD request. Returns array('code' => HTTP code, 'mtime' => Last-Modified epoch or null, 'etag' => ETag or null), or null on failure. */
function wx_head($url, $timeout = 15) {
  $t0 = microtime(true);
  if (!function_exists('curl_init')) return null;
  $lm = null; $etag = null;
  $c = curl_init($url);
  curl_setopt_array($c, array(
    CURLOPT_NOBODY => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT => $timeout,
    CURLOPT_USERAGENT => 'weather-site (robnoll.com)',
    CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$lm, &$etag) {
      if (stripos($line, 'Last-Modified:') === 0) { $t = strtotime(trim(substr($line, 14))); if ($t) $lm = $t; }
      if (stripos($line, 'ETag:') === 0) $etag = trim(substr($line, 5));
      return strlen($line);
    },
  ));
  curl_exec($c);
  $code = curl_getinfo($c, CURLINFO_RESPONSE_CODE);
  curl_close($c);
  $GLOBALS['wx_t_fetch'] += microtime(true) - $t0;
  if (!$code) return null;
  return array('code' => $code, 'mtime' => $lm, 'etag' => $etag);
}

/* Take the redraw lock for $name, waiting up to $wait seconds for another request that holds it.
   Returns the lock handle, or false if the wait ran out. */
function wx_lock_wait($name, $wait) {
  $lf = @fopen(wx_cache_path($name . '.lock'), 'c');
  if (!$lf) return true;
  $end = microtime(true) + $wait;
  do {
    if (flock($lf, LOCK_EX | LOCK_NB)) return $lf;
    usleep(250000);
  } while (microtime(true) < $end);
  fclose($lf);
  return false;
}
function wx_unlock($lf) {
  if ($lf && $lf !== true) { flock($lf, LOCK_UN); fclose($lf); }
}

function wx_fail($msg) {
  http_response_code(503);
  header('Content-Type: text/plain');
  echo $msg;
  exit;
}

/* Round coordinates to 3 decimals (about 100 m) and drop consecutive duplicate points, to keep the files small. */
function wx_round_coords($c) {
  if (isset($c[0]) && is_numeric($c[0])) return array(round($c[0], 3), round($c[1], 3));
  $out = array();
  foreach ($c as $part) $out[] = wx_round_coords($part);
  return $out;
}
function wx_dedupe_ring($ring) {
  $out = array();
  foreach ($ring as $p) if (!count($out) || $p !== $out[count($out) - 1]) $out[] = $p;
  return $out;
}
function wx_compact_features($features, $keep) {
  $out = array();
  foreach ($features as $f) {
    if (empty($f['geometry'])) continue;
    $g = $f['geometry'];
    if ($g['type'] === 'Polygon') {
      $g['coordinates'] = array_map('wx_dedupe_ring', wx_round_coords($g['coordinates']));
    } elseif ($g['type'] === 'MultiPolygon') {
      foreach ($g['coordinates'] as $i => $poly) $g['coordinates'][$i] = array_map('wx_dedupe_ring', wx_round_coords($poly));
    }
    $props = array();
    foreach ($keep as $k) if (isset($f['properties'][$k])) $props[$k] = $f['properties'][$k];
    $out[] = array('type' => 'Feature', 'properties' => $props, 'geometry' => $g);
  }
  return $out;
}
