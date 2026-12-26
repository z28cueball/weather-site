<?php
/* WPC probabilistic snow/ice (Probabilistic Precipitation Portal, hourly runs), Days 1-3 period choice.
   Shared by php/ppp.php and php/pppcounty.php.
   WPC's own page code (https://www.wpc.ncep.noaa.gov/Prob_Precip/script.js) gives, for the CONUS hourly runs:
     offset = cycle hour mod 6; 24 h files exist at steps 24-offset, 30-offset, ... up to "end";
     end = 72-offset for cycles 00-05, 12-17 and 22-23, plus 6 for 11, 22 and 23; 66-offset for 06-10 and 18-21.
   Day 3: the newest 24 h period in the run (step end).
   Day 2: the 24 h period ending 24 h earlier (end - 24).
   Day 1: the 24 h period ending 48 h earlier (end - 48) if the run has it; otherwise (06-10Z and 18-21Z runs)
          the run's earliest 24 h period (24-offset), which overlaps Day 2 by 6 h.
   The newest run that has its Day 3 file is used for all three days. */

define('PPP_BASE', 'https://www.wpc.ncep.noaa.gov/Prob_Precip/');

function ppp_cycle_time($cycle) {
  return gmmktime(intval(substr($cycle, 8, 2)), 0, 0, intval(substr($cycle, 4, 2)), intval(substr($cycle, 6, 2)), intval(substr($cycle, 0, 4)));
}

/* Forecast steps of Days 1-3 for a run: array(1 => step, 2 => step, 3 => step). */
function ppp_day_steps($cycle) {
  $h = intval(substr($cycle, 8, 2));
  $off = $h % 6;
  $short = in_array($h, array(6, 7, 8, 9, 10, 18, 19, 20, 21), true);
  $end = ($short ? 66 : 72) - $off;
  if (in_array($h, array(11, 22, 23), true)) $end += 6;
  $first = 24 - $off;
  $d1 = $end - 48;
  if ($d1 < $first) $d1 = $first;
  return array(1 => $d1, 2 => $end - 24, 3 => $end);
}

function ppp_file_url($cycle, $prod, $fh) {
  return PPP_BASE . 'hourly-data/co/' . $cycle . '/geotiff/ppp_ndfd_co_' . $prod . '_' . $cycle . 'f' . sprintf('%03d', $fh) . '.geotiff';
}

/* Newest run named by WPC, or null. Cached 60 s. */
function ppp_latest_cycle() {
  return wx_signal('ppp_cycle', function () {
    $js = wx_fetch(PPP_BASE . 'current_cycle_co.js', 15);
    return ($js !== null && preg_match("/cycle\s*=\s*'(\d{10})'/", $js, $m)) ? $m[1] : null;
  });
}

/* Does the run have this file? true, false, or null if WPC could not be reached. Cached 60 s. */
function ppp_has_file($cycle, $prod, $fh) {
  $r = wx_signal('ppp_has_' . $prod . '_' . $cycle . 'f' . sprintf('%03d', $fh), function () use ($cycle, $prod, $fh) {
    $h = wx_head(ppp_file_url($cycle, $prod, $fh));
    if ($h === null) return null;
    if ($h['code'] >= 200 && $h['code'] < 300) return 'yes';
    if ($h['code'] == 404) return 'no';
    return null;
  });
  return $r === null ? null : $r === 'yes';
}

/* The run and steps to use for $prod: array('cycle' => ..., 'steps' => array(1=>, 2=>, 3=>)),
   or null if WPC could not be reached, or false if no recent run has the Day 3 file.
   Starts from the newest named run and goes back up to 4 hourly runs while its Day 3 file is not posted yet
   (or the run's folder is already gone). */
function ppp_plan($prod) {
  $latest = ppp_latest_cycle();
  if ($latest === null) return null;
  $t0 = ppp_cycle_time($latest);
  $unreachable = false;
  for ($back = 0; $back <= 4; $back++) {
    $cycle = gmdate('YmdH', $t0 - $back * 3600);
    $steps = ppp_day_steps($cycle);
    $has = ppp_has_file($cycle, $prod, $steps[3]);
    if ($has === true) return array('cycle' => $cycle, 'steps' => $steps);
    if ($has === null) $unreachable = true;
  }
  return $unreachable ? null : false;
}

/* Valid span of a 24 h period in ET, e.g. "7 PM Sat to 7 PM Sun". */
function ppp_span_text($cycle, $fh) {
  $end = ppp_cycle_time($cycle) + $fh * 3600;
  $tz = new DateTimeZone('America/New_York');
  $a = new DateTime('@' . ($end - 86400)); $a->setTimezone($tz);
  $b = new DateTime('@' . $end); $b->setTimezone($tz);
  $f = function ($d) { return $d->format('i') === '00' ? $d->format('g A D') : $d->format('g:i A D'); };
  return $f($a) . ' to ' . $f($b);
}

/* Label for the warning, e.g. "00Z Dec 26", from a saved copy's meta cycle or its file time. */
function ppp_saved_label($path, $cycle = null) {
  if ($cycle && preg_match('/^\d{10}$/', $cycle)) {
    $d = new DateTime('@' . ppp_cycle_time($cycle));
    $d->setTimezone(new DateTimeZone('America/New_York'));
    return $cycle[8] . $cycle[9] . 'Z ' . $d->format('M j');
  }
  return null;
}
