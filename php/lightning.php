<?php
/* Lightning map for the Now page, fetched by this server so it loads where lightningmaps.org is blocked.
   php/lightning.php -> PNG copy of https://images.lightningmaps.org/blitzortung/america/index.php?map=usa
   Saved in cache/lightning_usa.png with the image's Last-Modified time. Each request checks that time
   (HEAD, cached 60 s): if the saved copy has it, it is served at once; if LightningMaps has a newer image,
   it is fetched first, then served. If LightningMaps cannot be reached, the older copy is served with a
   short warning drawn on it. */
require __DIR__ . '/common.php';

$path = wx_cache_path('lightning_usa.png');
$url = 'https://images.lightningmaps.org/blitzortung/america/index.php?map=usa';

function lightning_upstream() {
  global $url;
  return wx_signal('lightning', function () use ($url) {
    $h = wx_head($url);
    if ($h === null || $h['code'] < 200 || $h['code'] >= 300) return null;
    if ($h['mtime'] !== null) return 'lm:' . $h['mtime'];
    return $h['etag'] !== null ? 'etag:' . $h['etag'] : null;
  });
}

function lightning_refresh($path) {
  global $url;
  $sig = lightning_upstream();
  $img = wx_fetch($url, 20);
  if ($img === null || (substr($img, 1, 3) !== 'PNG' && substr($img, 0, 3) !== 'GIF')) return false;
  wx_save($path, $img);
  wx_meta_write($path, array('sig' => $sig));
  return true;
}

function lightning_is_current($path) {
  $sig = lightning_upstream();
  if ($sig === null) return wx_fresh($path, 300) ? true : null; /* no Last-Modified: 5 minutes */
  $m = wx_meta_read($path);
  return isset($m['sig']) && $m['sig'] === $sig;
}

wx_serve_checked($path, 'image/png', 'lightning', 'lightning_is_current', 'lightning_refresh', 'LightningMaps unavailable', 300);
