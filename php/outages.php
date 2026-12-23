<?php
/* Power outages for New Hampshire and Vermont, combined into one small JSON file.
   php/outages.php -> JSON: counties (NH and VT) with customers out, and the towns with outages.

   Sources (all public JSON that the utilities' own outage maps load, no login, no keys):
     VT  Vermont Outages (vtoutages.org), all VT electric utilities:
         https://api.vtoutages.com/outage/county?utilityType=electric
         https://api.vtoutages.com/outage/town?utilityType=electric&expand=utility
     NH  Eversource NH town report (Kubra Storm Center):
         https://outagemap.eversource.com/resources/data/external/interval_generation_data/metadata.json
         .../interval_generation_data/<directory>/report_hampshire.json
     NH  NH Electric Co-op town summary (NISC outage map):
         https://outagemap-data.cloud.coop/nhec/Hosted_Outage_Map/summary.json
   Liberty Utilities NH has no public feed we could reach (its map is on the My Account portal,
   which refused requests from outside), so Liberty outages are not counted. Unitil is not included.

   Towns are placed in counties with data/towncounties.json (US Census 2020 county subdivisions).
   Eversource hides small counts (cust_a "masked": true); those are counted as "masked" towns,
   not as an exact number. */

require __DIR__ . '/common.php';

$maxAge = 900; /* 15 minutes */
$path = wx_cache_path('outages.json');
if (wx_fresh($path, $maxAge)) wx_serve($path, 'application/json', 'fresh');

$lf = @fopen(wx_cache_path('outages.lock'), 'c');
if ($lf) flock($lf, LOCK_EX);
if (wx_fresh($path, $maxAge)) { if ($lf) flock($lf, LOCK_UN); wx_serve($path, 'application/json', 'fresh'); }

$TC = json_decode(@file_get_contents(dirname(__DIR__) . '/data/towncounties.json'), true);
if (!is_array($TC)) $TC = array('NH' => array(), 'VT' => array(), 'counties' => array());

function wx_norm_town($n) {
  $n = strtoupper(str_replace(array("'", "’", "."), '', $n));
  return trim(preg_replace('/\s+/', ' ', $n));
}
function wx_town_county($state, $town) {
  global $TC;
  $n = wx_norm_town($town);
  if ($n === 'WENTWORTHS LOCATION') $n = 'WENTWORTH LOCATION';
  return isset($TC[$state][$n]) ? $TC[$state][$n] : null;
}
function wx_json($url) {
  $b = wx_fetch($url, 20);
  if ($b === null) return null;
  $j = json_decode($b, true);
  return is_array($j) ? $j : null;
}

$counties = array();
foreach ($TC['counties'] as $fips => $name) {
  $counties[$fips] = array('fips' => (string)$fips, 'state' => substr($fips, 0, 2) === '33' ? 'NH' : 'VT',
    'name' => $name, 'out' => 0, 'maskedTowns' => 0, 'served' => 0);
}
$towns = array();      /* towns with outages */
$unplaced = array();   /* towns with outages whose county was not found */
$sources = array();

function wx_add_town($state, $town, $utility, $out, $masked, $served) {
  global $towns, $unplaced, $counties;
  $fips = wx_town_county($state, $town);
  $row = array('state' => $state, 'town' => $town, 'county' => $fips === null ? null : (string)$fips, 'utility' => $utility,
    'out' => $out, 'masked' => $masked, 'served' => $served);
  if ($fips === null || !isset($counties[$fips])) { $unplaced[] = $row; return; }
  $towns[] = $row;
  if ($masked) $counties[$fips]['maskedTowns']++;
  else $counties[$fips]['out'] += $out;
}

/* ---- Vermont: vtoutages.org ---- */
$vtCounty = wx_json('https://api.vtoutages.com/outage/county?utilityType=electric');
$vtTown = wx_json('https://api.vtoutages.com/outage/town?utilityType=electric&expand=utility');
$vtOk = is_array($vtCounty) && is_array($vtTown) && count($vtCounty) >= 14;
$sources['vtoutages'] = array('ok' => $vtOk, 'name' => 'Vermont Outages (vtoutages.org)');
if ($vtOk) {
  $vtCountyFips = array();
  foreach ($counties as $fips => $c) if ($c['state'] === 'VT') $vtCountyFips[strtoupper($c['name'])] = $fips;
  foreach ($vtCounty as $c) {
    $k = strtoupper($c['name']);
    if (isset($vtCountyFips[$k])) $counties[$vtCountyFips[$k]]['out'] = intval($c['totalCustomers']);
  }
  foreach ($vtTown as $t) {
    $out = intval($t['totalCustomers']);
    if ($out <= 0) continue;
    $utils = array();
    foreach ((isset($t['utilities']) ? $t['utilities'] : array()) as $u) {
      if (isset($u['description'])) $utils[] = $u['description'];
      elseif (isset($u['name'])) $utils[] = $u['name'];
    }
    $fips = wx_town_county('VT', $t['name']);
    $row = array('state' => 'VT', 'town' => $t['name'], 'county' => $fips === null ? null : (string)$fips, 'utility' => implode(', ', $utils),
      'out' => $out, 'masked' => false, 'served' => null);
    if ($fips === null) $unplaced[] = $row; else $towns[] = $row;
  }
}

/* ---- New Hampshire: Eversource ---- */
$evOk = false;
$evUpdated = null;
$meta = wx_json('https://outagemap.eversource.com/resources/data/external/interval_generation_data/metadata.json');
if ($meta && isset($meta['directory']) && preg_match('/^[0-9_]+$/', $meta['directory'])) {
  $base = 'https://outagemap.eversource.com/resources/data/external/interval_generation_data/' . $meta['directory'];
  $rep = wx_json($base . '/report_hampshire.json');
  $dat = wx_json($base . '/data.json');
  if ($dat && isset($dat['summaryFileData']['date_generated'])) $evUpdated = $dat['summaryFileData']['date_generated'];
  if ($rep && isset($rep['file_data']['areas'][0]['areas'][0]['areas'][0]['areas'])) {
    $evOk = true;
    foreach ($rep['file_data']['areas'][0]['areas'][0]['areas'][0]['areas'] as $t) {
      $served = isset($t['cust_s']) ? intval($t['cust_s']) : 0;
      $fips = wx_town_county('NH', $t['area_name']);
      if ($fips !== null && isset($counties[$fips])) $counties[$fips]['served'] += $served;
      $out = isset($t['cust_a']['val']) ? intval($t['cust_a']['val']) : 0;
      $masked = !empty($t['cust_a']['masked']);
      if ($out <= 0 && !$masked) continue;
      wx_add_town('NH', ucwords(strtolower($t['area_name'])), 'Eversource', $masked ? null : $out, $masked, $served);
    }
  }
}
$sources['eversource'] = array('ok' => $evOk, 'name' => 'Eversource NH', 'updated' => $evUpdated);

/* ---- New Hampshire: NH Electric Co-op ---- */
$nhecOk = false;
$nhecUpdated = null;
$nh = wx_json('https://outagemap-data.cloud.coop/nhec/Hosted_Outage_Map/summary.json');
if ($nh && isset($nh['regionDataSets'])) {
  foreach ($nh['regionDataSets'] as $set) {
    if ($set['id'] !== 'tshp') continue;
    $nhecOk = true;
    if (isset($nh['lastUpdate'])) $nhecUpdated = gmdate('c', intval($nh['lastUpdate'] / 1000));
    foreach ($set['regions'] as $t) {
      $served = isset($t['numberServed']) ? intval($t['numberServed']) : 0;
      $fips = wx_town_county('NH', $t['id']);
      if ($fips !== null && isset($counties[$fips])) $counties[$fips]['served'] += $served;
      $out = isset($t['numberOut']) ? intval($t['numberOut']) : 0;
      if ($out <= 0) continue;
      wx_add_town('NH', $t['id'], 'NH Electric Co-op', $out, false, $served);
    }
  }
}
$sources['nhec'] = array('ok' => $nhecOk, 'name' => 'NH Electric Co-op', 'updated' => $nhecUpdated);

if ($vtOk || $evOk || $nhecOk) {
  usort($towns, function ($a, $b) {
    if ($a['state'] !== $b['state']) return $a['state'] === 'NH' ? -1 : 1;
    return strcasecmp($a['town'], $b['town']);
  });
  $result = array(
    'generated' => gmdate('c'),
    'sources' => $sources,
    'counties' => array_values($counties),
    'towns' => $towns,
    'unplaced' => $unplaced,
    'notIncluded' => array('Liberty Utilities NH', 'Unitil'),
  );
  wx_save($path, json_encode($result));
  if ($lf) flock($lf, LOCK_UN);
  wx_serve($path, 'application/json', 'refreshed');
}
if ($lf) flock($lf, LOCK_UN);
if (is_file($path) && filesize($path) > 0) wx_serve($path, 'application/json', 'stale');
wx_fail('Power outage data not available');
