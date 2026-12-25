<?php
/* Cumulus realtime.txt for the "At my place (Charlestown)" line on the Now page.
   php/stationnow.php -> the contents of realtime.txt as text/plain, not cached.
   The file is found on this server only, so the site works the same at the web root,
   in a subfolder, or on a subdomain whose document root is the site folder:
     1. DOCUMENT_ROOT/realtime.txt
     2. realtime.txt in the folder above the site folder
     3. realtime.txt in the folder two levels above the site folder
   Only a file named realtime.txt is read; no path is taken from the request.
   Returns 404 if the file is not found. */

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

function station_read($path) {
  if (basename($path) !== 'realtime.txt') return null;
  if (!@is_file($path) || !@is_readable($path)) return null;
  $real = @realpath($path);
  if ($real === false || basename($real) !== 'realtime.txt') return null;
  $body = @file_get_contents($real);
  return $body === false ? null : $body;
}

$site = dirname(__DIR__);
$candidates = array();
if (!empty($_SERVER['DOCUMENT_ROOT'])) $candidates[] = rtrim($_SERVER['DOCUMENT_ROOT'], '/\\') . '/realtime.txt';
$candidates[] = dirname($site) . '/realtime.txt';
$candidates[] = dirname(dirname($site)) . '/realtime.txt';

foreach ($candidates as $p) {
  $body = station_read($p);
  if ($body !== null) { echo $body; exit; }
}

http_response_code(404);
