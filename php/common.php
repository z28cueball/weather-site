<?php
/* Shared helpers for the refresh-on-load PHP scripts. No cron needed:
   each request serves the cached copy while it is fresh, otherwise fetches
   from the source, saves it in ../cache and serves it. */

define('WX_CACHE_DIR', dirname(__DIR__) . '/cache');

function wx_cache_path($name) {
  if (!is_dir(WX_CACHE_DIR)) @mkdir(WX_CACHE_DIR, 0775, true);
  return WX_CACHE_DIR . '/' . $name;
}

/* Download a URL. Returns the body or null. */
function wx_fetch($url, $timeout = 25) {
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
    return ($body !== false && $code >= 200 && $code < 300) ? $body : null;
  }
  $ctx = stream_context_create(array('http' => array('timeout' => $timeout, 'user_agent' => 'weather-site (robnoll.com)')));
  $body = @file_get_contents($url, false, $ctx);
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
  readfile($path);
  exit;
}

/* Send $path, then let the script keep running after the browser has the file
   (used to refresh a stale cached image in the background). */
function wx_serve_later($path, $type, $state) {
  header('Content-Type: ' . $type);
  header('Cache-Control: no-cache');
  header('X-WX-Cache: ' . $state);
  header('X-WX-Cache-Time: ' . gmdate('c', filemtime($path)));
  header('Content-Length: ' . filesize($path));
  header('Connection: close');
  readfile($path);
  while (ob_get_level() > 0) @ob_end_flush();
  @flush();
  if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
  elseif (function_exists('litespeed_finish_request')) @litespeed_finish_request();
  ignore_user_abort(true);
}

/* True if this request may refresh $name now (no other refresh of it started in the last 2 minutes). */
function wx_lock_refresh($name) {
  $lk = wx_cache_path($name . '.refresh');
  $lf = @fopen($lk, 'c+');
  if (!$lf) return true;
  if (!flock($lf, LOCK_EX)) return false;
  $last = intval(trim(stream_get_contents($lf)));
  $ok = (time() - $last) > 120;
  if ($ok) { ftruncate($lf, 0); rewind($lf); fwrite($lf, strval(time())); fflush($lf); }
  flock($lf, LOCK_UN);
  fclose($lf);
  return $ok;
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
