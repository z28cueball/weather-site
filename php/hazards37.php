<?php
/* WPC Day 3-7 Hazards Outlook areas as GeoJSON, for checking Sullivan County NH and Windsor County VT.
   php/hazards37.php -> GeoJSON FeatureCollection; each feature has properties kind (precipitation, temperature,
   soils, wildfire, flooding), hazard (for example "Heavy Snow", "High Winds", "Flooding Likely"),
   start and end (YYYY-MM-DD, the hazard's Start Date and End Date). Collection has created and valid (from the KML name).
   Sources: the KML files behind the WPC Day 3-7 Hazards Outlook map
   https://www.wpc.ncep.noaa.gov/threats/final/Prcp_D3_7.kml, Temp_D3_7.kml, Soils_D3_7.kml, Wildfires_D3_7.kml, FloodingHazards.kml
   Saved in cache/hazards37.geojson and served while WPC's KML files have not changed (Last-Modified);
   otherwise fetched again before serving. The older copy is served, with wx_warning, only if WPC cannot be reached.
   If some KML files cannot be read, "missing" lists them. */
require __DIR__ . '/common.php';

$maxAge = 1800;
$path = wx_cache_path('hazards37.geojson');
$KINDS = array(
  'precipitation' => 'https://www.wpc.ncep.noaa.gov/threats/final/Prcp_D3_7.kml',
  'temperature' => 'https://www.wpc.ncep.noaa.gov/threats/final/Temp_D3_7.kml',
  'soils' => 'https://www.wpc.ncep.noaa.gov/threats/final/Soils_D3_7.kml',
  'wildfire' => 'https://www.wpc.ncep.noaa.gov/threats/final/Wildfires_D3_7.kml',
  'flooding' => 'https://www.wpc.ncep.noaa.gov/threats/final/FloodingHazards.kml',
);

function h37_ring($text) {
  $ring = array();
  foreach (preg_split('/\s+/', trim($text)) as $p) {
    if ($p === '') continue;
    $xy = explode(',', $p);
    if (count($xy) < 2) continue;
    $ring[] = array(round(floatval($xy[0]), 3), round(floatval($xy[1]), 3));
  }
  return wx_dedupe_ring($ring);
}
function h37_date($s) {
  if (preg_match('#^(\d\d)/(\d\d)/(\d{4})$#', trim($s), $m)) return $m[3] . '-' . $m[1] . '-' . $m[2];
  return null;
}

function h37_refresh($path) {
  global $KINDS;
  @set_time_limit(120);
  $features = array(); $missing = array(); $created = null; $valid = null;
  foreach ($KINDS as $kind => $url) {
    $kml = wx_fetch($url, 60);
    if ($kml === null || strpos($kml, '<kml') === false) { $missing[] = $kind; continue; }
    if ($created === null && preg_match('/Created:\s*(\d\d-\d\d-\d{4})\s*Valid:\s*(\d\d-\d\d-\d{4})\s*-\s*(\d\d-\d\d-\d{4})/', $kml, $m)) {
      $created = $m[1]; $valid = $m[2] . ' - ' . $m[3];
    }
    if (!preg_match_all('/<Placemark\b.*?<\/Placemark>/s', $kml, $pms)) continue;
    foreach ($pms[0] as $pm) {
      if (!preg_match('/<name>\s*(.*?)\s*<\/name>/s', $pm, $nm)) continue;
      $hazard = trim(html_entity_decode(strip_tags($nm[1]), ENT_QUOTES, 'UTF-8'));
      if ($hazard === '') continue;
      $start = null; $end = null;
      if (preg_match('/Start Date<\/td>\s*<td[^>]*>\s*([^<]*?)\s*<\/td>/s', $pm, $sm)) $start = h37_date($sm[1]);
      if (preg_match('/End Date<\/td>\s*<td[^>]*>\s*([^<]*?)\s*<\/td>/s', $pm, $em)) $end = h37_date($em[1]);
      if (!preg_match_all('/<Polygon\b.*?<\/Polygon>/s', $pm, $polys)) continue;
      $mp = array();
      foreach ($polys[0] as $poly) {
        if (!preg_match('/<outerBoundaryIs>.*?<coordinates>(.*?)<\/coordinates>/s', $poly, $om)) continue;
        $rings = array(h37_ring($om[1]));
        if (preg_match_all('/<innerBoundaryIs>.*?<coordinates>(.*?)<\/coordinates>/s', $poly, $im)) {
          foreach ($im[1] as $inner) $rings[] = h37_ring($inner);
        }
        $rings = array_values(array_filter($rings, function ($r) { return count($r) >= 4; }));
        if ($rings) $mp[] = $rings;
      }
      if (!$mp) continue;
      $features[] = array('type' => 'Feature',
        'properties' => array('kind' => $kind, 'hazard' => $hazard, 'start' => $start, 'end' => $end),
        'geometry' => count($mp) === 1 ? array('type' => 'Polygon', 'coordinates' => $mp[0]) : array('type' => 'MultiPolygon', 'coordinates' => $mp));
    }
  }
  if (count($missing) === count($KINDS)) return false;
  $fc = array('type' => 'FeatureCollection', 'created' => $created, 'valid' => $valid, 'missing' => $missing, 'features' => $features);
  wx_save($path, json_encode($fc));
  return true;
}

/* Freshness: Last-Modified (HEAD) of the five KML files. */
function h37_signal() {
  global $KINDS;
  return wx_signal('hazards37', function () use ($KINDS) {
    $parts = array();
    foreach ($KINDS as $kind => $url) {
      $h = wx_head($url);
      if ($h === null) return null;
      $parts[] = $kind . '=' . ($h['code'] >= 200 && $h['code'] < 300 ? ($h['mtime'] !== null ? $h['mtime'] : $h['etag']) : 'missing');
    }
    return implode(';', $parts);
  });
}
function h37_is_current($path) {
  $sig = h37_signal();
  if ($sig === null) return wx_fresh($path, 1800) ? true : null;
  $m = wx_meta_read($path);
  return isset($m['sig']) && $m['sig'] === $sig;
}
function h37_refresh_checked($path) {
  $sig = h37_signal();
  if (!h37_refresh($path)) return false;
  wx_meta_write($path, array('sig' => $sig));
  return true;
}
wx_serve_checked($path, 'application/json', 'hazards37', 'h37_is_current', 'h37_refresh_checked', 'WPC unavailable', 1800);
