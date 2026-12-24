<?php
/* Lightning map for the Now page, fetched by this server so it loads where lightningmaps.org is blocked.
   php/lightning.php -> PNG copy of https://images.lightningmaps.org/blitzortung/america/index.php?map=usa
   Cached 5 minutes in cache/lightning_usa.png. If the cached copy is older, it is served right away and
   refreshed afterwards. If LightningMaps cannot be reached, the older copy is served. */
require __DIR__ . '/common.php';

$maxAge = 300;
$path = wx_cache_path('lightning_usa.png');
$url = 'https://images.lightningmaps.org/blitzortung/america/index.php?map=usa';

function lightning_refresh($url, $path) {
  $img = wx_fetch($url, 20);
  if ($img !== null && (substr($img, 1, 3) === 'PNG' || substr($img, 0, 3) === 'GIF')) wx_save($path, $img);
}

if (is_file($path) && filesize($path) > 0) {
  $stale = !wx_fresh($path, $maxAge);
  wx_serve_later($path, 'image/png', $stale ? 'stale-refreshing' : 'fresh');
  if ($stale && wx_lock_refresh('lightning')) lightning_refresh($url, $path);
  exit;
}
lightning_refresh($url, $path);
if (is_file($path) && filesize($path) > 0) wx_serve($path, 'image/png', 'refreshed');
wx_fail('Lightning map not available');
