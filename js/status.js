/* Current alerts strip (every page), the alert text on the Alerts page, the "At my place" line on Now,
   and the Upcoming hazards section on Overview. Plain client-side JS, no libraries. */
(function () {
  'use strict';
  var WX = window.WX;
  /* Reference areas: Sullivan County NH and Windsor County VT, treated equally.
     Sullivan: forecast zone NHZ007, county NHC019 (FIPS 33019), office GYX.
     Windsor: forecast zones VTZ020 (Western Windsor) and VTZ021 (Eastern Windsor), county VTC027 (FIPS 50027), office BTV.
     Verified against api.weather.gov on Dec 23 2026. */
  var AREAS = [
    { name: 'Sullivan County NH', short: 'Sullivan', zones: ['NHZ007'], county: 'NHC019', fips: '33019' },
    { name: 'Windsor County VT', short: 'Windsor', zones: ['VTZ020', 'VTZ021'], county: 'VTC027', fips: '50027' }
  ];
  /* Cumulus realtime.txt, read by php/stationnow.php (works at the web root, in a subfolder, or on a subdomain). */
  var REALTIME_PATH = 'php/stationnow.php';

  function esc(s) { return String(s).replace(/[&<>"]/g, function (ch) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[ch]; }); }
  function fmt(t) { if (!t) return ''; var d = new Date(t); return d.toLocaleString([], { weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }); }

  /* Alert type tag. Types drawn on the Now WWA map get that map's color as text on black; other types keep the plain tag. */
  function tagHTML(event) {
    var st = WX.WWA_STYLE && WX.WWA_STYLE[event];
    return st ? '<span class="tag tag-wwa" style="color:' + st.color + '">' + esc(event) + '</span>'
              : '<span class="tag">' + esc(event) + '</span>';
  }

  /* Indexes into AREAS of the reference counties an alert covers. */
  function alertAreas(p) {
    var ugc = (p.geocode && p.geocode.UGC) || [];
    var same = (p.geocode && p.geocode.SAME) || [];
    var out = [];
    AREAS.forEach(function (a, ai) {
      var hit = ugc.some(function (u, i) {
        if (a.zones.indexOf(u) >= 0 || u === a.county) return true;
        return u.charAt(2) === 'C' && same[i] && same[i].slice(-5) === a.fips;
      });
      if (hit) out.push(ai);
    });
    return out;
  }
  function areaLabel(idx) {
    if (idx.length === 2) return AREAS[0].short + ' and ' + AREAS[1].short;
    return AREAS[idx[0]].short;
  }
  function alertAnchor(p) {
    var m = /([0-9a-f]{40})\.(\d+)\.(\d+)$/.exec(p.id || '');
    return 'alert-' + (m ? m[1].slice(0, 12) + '-' + m[2] + '-' + m[3] : String(p.id || '').replace(/[^A-Za-z0-9]+/g, '-'));
  }
  function endTime(p) { return p.ends || p.expires || ''; }

  /* Local alerts, one entry per alert, in the order: both counties, Sullivan only, Windsor only; within that, sooner end first. */
  function localAlerts(fc) {
    var seen = {}, list = [];
    ((fc && fc.features) || []).forEach(function (f) {
      var p = f.properties || {};
      var areas = alertAreas(p);
      if (!areas.length) return;
      var key = p.id || (p.event + '|' + endTime(p));
      if (seen[key]) return;
      seen[key] = true;
      list.push({ p: p, areas: areas, anchor: alertAnchor(p) });
    });
    list.forEach(function (a, i) { a.order = i; });
    list.sort(function (a, b) {
      var ga = a.areas.length === 2 ? 1 : a.areas[0], gb = b.areas.length === 2 ? 1 : b.areas[0];
      if (a.areas.length === 2) ga = 0.5;
      if (b.areas.length === 2) gb = 0.5;
      /* Sullivan only (0), both (0.5), Windsor only (1) */
      if (ga !== gb) return ga - gb;
      var ta = Date.parse(endTime(a.p)) || 0, tb = Date.parse(endTime(b.p)) || 0;
      return ta - tb || a.order - b.order;
    });
    return list;
  }

  /* ---------- current alerts strip: one static line in the sticky header, under the section jump menu ---------- */
  function buildStrip() {
    var header = document.querySelector('header.top');
    if (!header || document.getElementById('alert-strip')) return null;
    var strip = document.createElement('div');
    strip.className = 'alert-strip';
    strip.id = 'alert-strip';
    strip.setAttribute('role', 'region');
    strip.setAttribute('aria-label', 'Current alerts for Sullivan and Windsor');
    var nav = header.querySelector('nav.sections');
    if (nav) header.insertBefore(strip, nav.nextSibling); else header.appendChild(strip);
    return strip;
  }
  function renderStrip(strip, fc) {
    var onAlerts = /(^|\/)alerts\.html$/.test(location.pathname);
    if (!fc) {
      strip.innerHTML = '<span class="as-none">Alerts not available</span>';
      return;
    }
    var list = localAlerts(fc);
    if (!list.length) {
      strip.innerHTML = '<span class="as-none">No alerts for Sullivan or Windsor</span>';
      return;
    }
    var html = '', group = null;
    list.forEach(function (a) {
      var g = a.areas.join(',');
      if (g !== group) {
        if (group !== null) html += '</span>';
        html += '<span class="as-group"><span class="as-county">' + esc(areaLabel(a.areas)) + ':</span>';
        group = g;
      }
      html += '<a class="as-alert" href="' + (onAlerts ? '' : 'alerts.html') + '#' + a.anchor + '">' + tagHTML(a.p.event) + '</a>';
    });
    if (group !== null) html += '</span>';
    strip.innerHTML = html;
  }

  /* ---------- full NWS text of an alert, with its header ----------
     The alerts API description starts at the body (for example "* WHAT..."), without the
     product header ("URGENT - WINTER WEATHER MESSAGE", office, issuance time), the UGC/VTEC lines,
     the zone list and the "...WATCH IN EFFECT..." line. The full text is in the NWS text product
     named by the alert's AWIPSidentifier (for example WSWBTV: product WSW, office BTV) and
     WMOidentifier (for example "WWUS41 KBTV 260655", which appears near the top of that product). */
  var productLists = {}, productTexts = {};
  function productList(type, office) {
    var k = type + '/' + office;
    if (!productLists[k]) productLists[k] = WX.fetchJSON('https://api.weather.gov/products/types/' + type + '/locations/' + office).catch(function (e) { delete productLists[k]; throw e; });
    return productLists[k];
  }
  function productText(id) {
    if (!productTexts[id]) productTexts[id] = WX.fetchJSON('https://api.weather.gov/products/' + id).then(function (p) { return String(p.productText || '').replace(/\r/g, ''); }).catch(function (e) { delete productTexts[id]; throw e; });
    return productTexts[id];
  }
  var UGC_LINE = /^[A-Z]{2}[CZ]\d{3}[-\d>]*-\d{6}-\s*$/m;
  /* Zone/county codes on a segment's UGC line, with ranges such as VTZ016>020 expanded. */
  function ugcCodes(seg) {
    var m = UGC_LINE.exec(seg);
    if (!m) return [];
    var out = [], pre = '';
    m[0].trim().split('-').slice(0, -1).forEach(function (tok) {
      var mm = /^([A-Z]{2}[CZ])?(\d{3})(?:,?>(\d{3}))?$/.exec(tok);
      if (!mm) return;
      if (mm[1]) pre = mm[1];
      var a = +mm[2], b = mm[3] ? +mm[3] : a;
      for (var n = a; n <= b; n++) out.push(pre + ('00' + n).slice(-3));
    });
    return out;
  }
  /* The product header plus the segment for this alert (a product can hold several segments). */
  function alertSegment(text, p) {
    var parts = text.split(/\n\$\$\s*(?=\n|$)/);
    var vtec = ((p.parameters || {}).VTEC || [])[0] || '';
    var zones = (p.geocode && p.geocode.UGC) || [];
    var idx = -1, i;
    if (vtec) for (i = 0; i < parts.length; i++) if (parts[i].indexOf(vtec) >= 0) { idx = i; break; }
    if (idx < 0) for (i = 0; i < parts.length && idx < 0; i++) {
      var codes = ugcCodes(parts[i]);
      if (zones.some(function (z) { return codes.indexOf(z) >= 0; })) idx = i;
    }
    if (idx < 0) idx = 0;
    var seg = parts[idx].replace(/^\n+/, '').replace(/\s+$/, '');
    if (idx > 0) {
      var m = UGC_LINE.exec(text);
      var hdr = m ? text.slice(0, m.index).replace(/\s+$/, '') : '';
      if (hdr) seg = hdr + '\n\n' + seg;
    }
    return seg;
  }
  /* Resolves to the full text, or null when it cannot be found (the API description is kept then). */
  function fullAlertText(p) {
    var pr = p.parameters || {};
    var aw = (pr.AWIPSidentifier || [])[0] || '';
    var wmo = (pr.WMOidentifier || [])[0] || '';
    if (!/^[A-Z]{3}[A-Z0-9]{3}$/.test(aw) || !wmo) return Promise.resolve(null);
    return productList(aw.slice(0, 3), aw.slice(3)).then(function (list) {
      var g = (list['@graph'] || []).slice(0, 40);
      function next(i) {
        if (i >= g.length) return null;
        return productText(g[i].id).then(function (t) {
          if (t.split('\n').slice(0, 6).join('\n').indexOf(wmo) >= 0) return alertSegment(t, p);
          return next(i + 1);
        }, function () { return next(i + 1); });
      }
      return next(0);
    }).catch(function () { return null; });
  }

  /* ---------- Alerts page: full text of the alerts for the two counties ---------- */
  function renderAlertText(fc) {
    var box = document.getElementById('county-alert-text');
    if (!box) return;
    if (!fc) { box.innerHTML = '<div class="alert-line">Alerts not available.</div>'; return; }
    var list = localAlerts(fc);
    if (!list.length) { box.innerHTML = '<div class="alert-line">No alerts for Sullivan or Windsor.</div>'; return; }
    box.innerHTML = list.map(function (a) {
      var p = a.p;
      var when = (p.onset || p.effective ? 'from ' + fmt(p.onset || p.effective) + ' ' : '') + (endTime(p) ? 'until ' + fmt(endTime(p)) : '');
      return '<div class="county-alert jump-target" id="' + a.anchor + '">' +
        '<div class="alert-line">' + tagHTML(p.event) + '<b>' + esc(areaLabel(a.areas)) + '</b>' + (when ? ' &nbsp;' + esc(when) : '') + '</div>' +
        (p.headline ? '<div class="alert-line">' + esc(p.headline) + '</div>' : '') +
        '<pre class="text-product alert-text">' + esc(p.description || '') + (p.instruction ? '\n\n' + esc(p.instruction) : '') + '</pre>' +
        '</div>';
    }).join('');
    /* Replace each alert body with the full NWS text, which includes the header. */
    var pending = list.map(function (a) {
      return fullAlertText(a.p).then(function (txt) {
        if (!txt) return;
        var el = document.getElementById(a.anchor);
        var pre = el && el.querySelector('pre.alert-text');
        if (pre) pre.textContent = txt;
      });
    });
    /* A link to one alert (from the strip) lands below the sticky header. */
    var h = (location.hash || '').slice(1);
    var tgt = h && document.getElementById(h);
    if (tgt && tgt.classList.contains('county-alert')) {
      var land = function () { tgt.scrollIntoView({ block: 'start' }); };
      setTimeout(land, 0);
      /* Full texts arriving above the linked alert can move it; land again unless the reader scrolled. */
      var moved = false;
      var mark = function () { moved = true; };
      window.addEventListener('wheel', mark, { passive: true, once: true });
      window.addEventListener('touchmove', mark, { passive: true, once: true });
      Promise.all(pending).then(function () { if (!moved) setTimeout(land, 0); });
    }
  }

  /* ---------- Now: "At my place" line from Cumulus realtime.txt. Hidden quietly if the file can't be read. ---------- */
  function placeLine() {
    var el = document.getElementById('at-my-place');
    if (!el) return;
    fetch(REALTIME_PATH, { cache: 'no-store' }).then(function (r) {
      if (!r.ok) throw new Error('HTTP ' + r.status);
      return r.text();
    }).then(function (t) {
      var f = (t || '').trim().split(/\s+/);
      if (f.length < 19 || !/^\d+\/\d+\/\d+$/.test(f[0])) return;
      var tu = '\u00b0' + f[14], pu = f[15];
      var trend = parseFloat(f[18]);
      var trendTxt = isNaN(trend) ? '' : ', ' + (trend > 0 ? 'rising' : trend < 0 ? 'falling' : 'steady') + ' (' + (f[18].charAt(0) === '+' || f[18].charAt(0) === '-' ? '' : (trend > 0 ? '+' : '')) + f[18] + ' ' + pu + ')';
      var d = f[0].split('/');
      el.innerHTML = '<b>At my place (Charlestown):</b> ' + esc(f[2] + tu) + ', humidity ' + esc(f[3]) + '%, dew point ' + esc(f[4] + tu) +
        ', pressure ' + esc(f[10] + ' ' + pu) + esc(trendTxt) + '. As of ' + esc(d[1] + '/' + d[0] + '/' + d[2] + ' ' + f[1].slice(0, 5)) + '.';
      el.hidden = false;
    }).catch(function () {});
  }

  /* ---------- Overview: Upcoming hazards ---------- */
  function areaGeoms() {
    return AREAS.map(function (a) { var f = WX.countyFeature(a.fips); return f ? f.geometry : null; });
  }
  /* For each county: the feature property set with the highest rank whose area overlaps the county, or null. */
  function bestOver(features, rankOf) {
    var geoms = areaGeoms();
    return geoms.map(function (g) {
      var best = null, bestRank = 0;
      if (!g) return undefined;
      (features || []).forEach(function (f) {
        if (!f.geometry) return;
        var r = rankOf(f.properties || {});
        if (!(r > bestRank)) return;
        if (WX.geometriesOverlap(g, f.geometry)) { bestRank = r; best = f.properties; }
      });
      return best;
    });
  }
  /* County wording for one result: combined when both counties have the same value. valueOf returns a string or null. */
  function countyParts(best, valueOf) {
    var v = best.map(function (b) { return b ? valueOf(b) : null; });
    if (best[0] === undefined || best[1] === undefined) return null;
    if (v[0] && v[1] && v[0] === v[1]) return [{ text: v[0], who: AREAS[0].short + ' and ' + AREAS[1].short }];
    var out = [];
    if (v[0]) out.push({ text: v[0], who: AREAS[0].short });
    if (v[1]) out.push({ text: v[1], who: AREAS[1].short });
    return out;
  }

  /* Day N is the Nth day counting today (America/New_York) as Day 1. */
  function nyToday() {
    var p = {};
    new Intl.DateTimeFormat('en-US', { timeZone: 'America/New_York', year: 'numeric', month: 'numeric', day: 'numeric' })
      .formatToParts(new Date()).forEach(function (x) { p[x.type] = x.value; });
    return Date.UTC(+p.year, +p.month - 1, +p.day, 12);
  }
  var WD = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
  var MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  function dayDate(n) { return new Date(nyToday() + (n - 1) * 86400000); }
  function dateText(d) { return WD[d.getUTCDay()] + ', ' + MON[d.getUTCMonth()] + ' ' + d.getUTCDate(); }
  function dayLabel(n) { return 'Day ' + n + ' (' + dateText(dayDate(n)) + ')'; }
  function dayOfDate(s) {
    var m = /^(\d{4})-(\d\d)-(\d\d)$/.exec(s || '');
    if (!m) return null;
    return Math.round((Date.UTC(+m[1], +m[2] - 1, +m[3], 12) - nyToday()) / 86400000) + 1;
  }

  var SPC_RANK = { TSTM: 1, MRGL: 2, SLGT: 3, ENH: 4, MDT: 5, HIGH: 6 };
  var SPC_NAME = { TSTM: 'general thunderstorms', MRGL: 'marginal risk', SLGT: 'slight risk', ENH: 'enhanced risk', MDT: 'moderate risk', HIGH: 'high risk' };
  function eroRank(l) { l = (l || '').toUpperCase(); return l.indexOf('HIGH') === 0 ? 4 : l.indexOf('MODERATE') === 0 ? 3 : l.indexOf('SLIGHT') === 0 ? 2 : l.indexOf('MARGINAL') === 0 ? 1 : 0; }
  var ERO_NAME = { 1: 'marginal risk', 2: 'slight risk', 3: 'moderate risk', 4: 'high risk' };
  var WSSI_RANK = { 'WINTER WEATHER AREA': 1, 'MINOR': 2, 'MODERATE': 3, 'MAJOR': 4, 'EXTREME': 5 };
  var WSSI_NAME = { 1: 'winter weather area', 2: 'minor impacts', 3: 'moderate impacts', 4: 'major impacts', 5: 'extreme impacts' };
  function wsoRank(outlook) { var m = /^\s*(10|30|50|80)%/.exec(outlook || ''); return m ? +m[1] : 0; }
  var WSO_BAND = { 10: '10-30%', 30: '30-50%', 50: '50-80%', 80: 'more than 80%' };
  var D47_BAND = { 10: '10-30%', 30: '30-50%', 50: '50-70%', 70: '70-90%', 90: '90% or more' };
  /* Day 1-3 chance maps, old WPC colors: slight at least 10%, moderate at least 40%, high at least 70%. */
  function pppBand(v) { return v >= 0.70 ? 'at least 70%' : v >= 0.40 ? 'at least 40%' : v >= 0.10 ? 'at least 10%' : null; }
  var PPP_PRODS = [['pw24ige4p00', '4" or more of snow'], ['pw24ige8p00', '8" or more of snow'], ['pw24ige12p0', '12" or more of snow'], ['pz24ige0p25', '0.25" or more of ice']];

  /* Short warnings from site PHP files that served an older saved copy because the source could not be reached. */
  var staleWarnings = [];
  function getJSON(url) {
    return fetch(url, { cache: 'no-store' }).then(function (r) {
      if (!r.ok) throw new Error('HTTP ' + r.status);
      return r.json();
    }).then(function (j) {
      if (!j || typeof j !== 'object') throw new Error('bad data');
      if (j.wx_warning && staleWarnings.indexOf(j.wx_warning) < 0) staleWarnings.push(j.wx_warning);
      return j;
    });
  }
  function snapshot(fc) { return fc ? Promise.resolve(fc) : Promise.reject(new Error('no snapshot')); }

  /* WSO: polygons when their issue time is current; otherwise WPC's current PNG, sampled over the counties by php/wsocounty.php.
     Same choice as the Winter Storm Outlook maps (WX.drawWSO). */
  function wsoTime(s) {
    var M = { jan: 0, feb: 1, mar: 2, apr: 3, may: 4, jun: 5, jul: 6, aug: 7, sep: 8, oct: 9, nov: 10, dec: 11 };
    var m = /(\d{2})(\d{2})Z\s+\w{3}\s+(\w{3})\s+(\d{1,2})\s+(\d{4})/.exec(s || '');
    if (!m || M[m[3].toLowerCase()] === undefined) return null;
    return Date.UTC(+m[5], M[m[3].toLowerCase()], +m[4], +m[1], +m[2]);
  }
  var wsoImgSample = null;
  function wsoDay(type, day) {
    var poly = getJSON('php/winteroutlook.php?type=' + type + '&day=' + day).catch(function () { return null; });
    var info = getJSON('php/wsoimg.php?type=' + type + '&day=' + day + '&status=1').catch(function () { return null; });
    return Promise.all([poly, info]).then(function (a) {
      var fc = a[0], info = a[1];
      var f0 = fc && fc.features && fc.features[0];
      var pt = f0 ? wsoTime(f0.properties.issue_time) : null;
      var it = info ? wsoTime(info.issue_time) : null;
      var useImage = info && (!fc || pt === null || (it !== null && pt < it));
      if (!useImage && fc) {
        var best = bestOver(fc.features, function (p) { return wsoRank(p.outlook); });
        return best.map(function (b) { return b ? wsoRank(b.outlook) : (b === undefined ? undefined : 0); });
      }
      if (!wsoImgSample) wsoImgSample = getJSON('php/wsocounty.php');
      return wsoImgSample.then(function (s) {
        var row = s[type] && s[type][day];
        if (!row) throw new Error('no image sample');
        return AREAS.map(function (ar) { return row[ar.fips] === null || row[ar.fips] === undefined ? undefined : row[ar.fips]; });
      }, function (e) {
        if (fc) {
          var best = bestOver(fc.features, function (p) { return wsoRank(p.outlook); });
          return best.map(function (b) { return b ? wsoRank(b.outlook) : (b === undefined ? undefined : 0); });
        }
        throw e;
      });
    });
  }

  function upcomingHazards() {
    var box = document.getElementById('upcoming-hazards');
    if (!box) return;
    var lines = [];   /* {day, sub, order, html} */
    var missing = [];
    var jobs = [];
    staleWarnings = [];
    function add(day, sub, order, text, who, href) {
      lines.push({ day: day, sub: sub, order: order, html: '<a href="' + href + '">' + esc(dayLabel(day) + ': ' + text) + '</a>, ' + esc(who) });
    }
    /* parts: [{text, who}], one line per distinct text */
    function addParts(day, sub, order, parts, href) {
      (parts || []).forEach(function (pt) { add(day, sub, order, pt.text, pt.who, href); });
    }

    /* SPC convective outlook, Days 1-3 */
    [1, 2, 3].forEach(function (d) {
      jobs.push(WX.fetchJSON('https://www.spc.noaa.gov/products/outlook/day' + d + 'otlk_cat.lyr.geojson').then(function (fc) {
        var best = bestOver(fc.features, function (p) { return SPC_RANK[p.LABEL] || 0; });
        addParts(d, 0, d, countyParts(best, function (p) { return SPC_NAME[p.LABEL] + ' of severe thunderstorms (SPC Day ' + d + ')'; }), 'severe.html#g-spc');
      }).catch(function () { missing.push('SPC Day ' + d + ' convective outlook'); }));
    });
    /* WPC excessive rainfall outlook, Days 1-3 */
    [1, 2, 3].forEach(function (d) {
      jobs.push(WX.getERO(d).then(function (res) {
        var best = bestOver(res.fc.features, function (p) { return eroRank(p.OUTLOOK); });
        addParts(d, 1, d, countyParts(best, function (p) { return ERO_NAME[eroRank(p.OUTLOOK)] + ' of excessive rainfall (WPC Day ' + d + ' ERO)'; }), 'flood.html#sec-excessive-rainfall');
      }).catch(function () { missing.push('WPC Day ' + d + ' excessive rainfall outlook'); }));
    });
    /* WPC Day 1-3 winter chances */
    jobs.push(getJSON('php/pppcounty.php').then(function (s) {
      var bad = false;
      [1, 2, 3].forEach(function (d) {
        PPP_PRODS.forEach(function (pr, pi) {
          var row = s.days && s.days[d] && s.days[d][pr[0]];
          if (!row) { bad = true; return; }
          var best = AREAS.map(function (a) { var v = row[a.fips]; return v === null || v === undefined ? undefined : { band: pppBand(v) }; });
          var span = row && row.span ? ', ' + row.span : '';
          addParts(d, 2, pi, countyParts(best, function (b) { return b.band ? b.band + ' chance of ' + pr[1] + ' (WPC Day 1-3 snow/ice chances' + span + ')' : null; }), 'winter.html#sec-day-1-3-snow-ice-chances');
        });
      });
      if (bad) missing.push('WPC Day 1-3 snow/ice chances');
    }).catch(function () { missing.push('WPC Day 1-3 snow/ice chances'); }));
    /* WPC Winter Storm Severity Index, Days 1-3 */
    [1, 2, 3].forEach(function (d) {
      jobs.push(getJSON('php/wssi.php?day=' + d).catch(function () { return snapshot(null); }).then(function (fc) {
        var best = bestOver(fc.features, function (p) { return WSSI_RANK[String(p.impact || '').toUpperCase()] || 0; });
        addParts(d, 3, d, countyParts(best, function (p) { return WSSI_NAME[WSSI_RANK[String(p.impact).toUpperCase()]] + ' (WSSI Day ' + d + ')'; }), 'winter.html#sec-wssi');
      }).catch(function () {
        return fetch('data/wssi_day' + d + '.json').then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); }).then(function (fc) {
          var best = bestOver(fc.features, function (p) { return WSSI_RANK[String(p.impact || '').toUpperCase()] || 0; });
          addParts(d, 3, d, countyParts(best, function (p) { return WSSI_NAME[WSSI_RANK[String(p.impact).toUpperCase()]] + ' (WSSI Day ' + d + ')'; }), 'winter.html#sec-wssi');
        });
      }).catch(function () { missing.push('WSSI Day ' + d); }));
    });
    /* WPC experimental Winter Storm Outlook, snow and ice, Days 1-4 */
    [['snow', 'snow'], ['ice', 'freezing rain']].forEach(function (t, ti) {
      [1, 2, 3, 4].forEach(function (d) {
        jobs.push(wsoDay(t[0], d).then(function (cats) {
          var best = cats.map(function (c) { return c === undefined ? undefined : { cat: c }; });
          addParts(d, 4, ti, countyParts(best, function (b) {
            return b.cat >= 10 ? (b.cat === 80 ? WSO_BAND[80] : WSO_BAND[b.cat]) + ' chance of ' + t[1] + ' exceeding local Winter Storm Warning criteria (WPC Winter Storm Outlook Day ' + d + ')' : null;
          }), 'winter.html#sec-winter-storm-outlook');
        }).catch(function () { missing.push('WPC Winter Storm Outlook ' + t[1] + ' Day ' + d); }));
      });
    });
    /* WPC Day 4-7 Winter Weather Outlook */
    [4, 5, 6, 7].forEach(function (d) {
      jobs.push(getJSON('php/winterd47.php?day=' + d).then(function (fc) {
        var best = bestOver(fc.features, function (p) { return D47_BAND[p.prob] ? +p.prob : 0; });
        addParts(d, 5, d, countyParts(best, function (p) { return D47_BAND[p.prob] + ' chance of 0.25" or more liquid equivalent of snow and sleet (WPC Day 4-7)'; }), 'winter.html#sec-wpc-day-4-7');
      }).catch(function () { missing.push('WPC Day ' + d + ' Winter Weather Outlook'); }));
    });
    /* WPC Day 3-7 Hazards Outlook */
    jobs.push(getJSON('php/hazards37.php').then(function (fc) {
      if (fc.missing && fc.missing.length) missing.push('WPC Day 3-7 Hazards Outlook (' + fc.missing.join(', ') + ')');
      var geoms = areaGeoms();
      var groups = {};
      (fc.features || []).forEach(function (f) {
        var hit = [];
        geoms.forEach(function (g, i) { if (g && f.geometry && WX.geometriesOverlap(g, f.geometry)) hit.push(i); });
        if (!hit.length) return;
        var p = f.properties;
        var sd = dayOfDate(p.start), ed = dayOfDate(p.end);
        if (sd === null) return;
        if (ed === null || ed < sd) ed = sd;
        var key = p.hazard + '|' + sd + '|' + ed;
        var grp = groups[key] || (groups[key] = { hazard: p.hazard, sd: sd, ed: ed, hit: [] });
        hit.forEach(function (i) { if (grp.hit.indexOf(i) < 0) grp.hit.push(i); });
      });
      Object.keys(groups).forEach(function (k) {
        var g = groups[k];
        g.hit.sort();
        var who = g.hit.length === 2 ? AREAS[0].short + ' and ' + AREAS[1].short : AREAS[g.hit[0]].short;
        var label = dayLabel(g.sd) + (g.ed !== g.sd ? ' to ' + dayLabel(g.ed) : '');
        lines.push({ day: g.sd, sub: 6, order: 0, html: '<a href="outlooks.html#sec-wpc-day-3-7">' + esc(label + ': ' + g.hazard + ' (WPC Day 3-7 Hazards Outlook)') + '</a>, ' + esc(who) });
      });
    }).catch(function () { missing.push('WPC Day 3-7 Hazards Outlook'); }));

    Promise.all(jobs.map(function (j) { return j.catch(function () {}); })).then(function () {
      lines.sort(function (a, b) { return a.day - b.day || a.sub - b.sub || a.order - b.order; });
      var html = '';
      if (lines.length) html += '<ul class="hazard-lines">' + lines.map(function (l) { return '<li>' + l.html + '</li>'; }).join('') + '</ul>';
      else if (!missing.length) html += '<div class="hazard-none">No hazards in the outlooks for Sullivan or Windsor through Day 7.</div>';
      if (missing.length) html += '<div class="hazard-missing">(' + esc(missing.join(', ')) + ' not available)</div>';
      staleWarnings.forEach(function (w) { html += '<div class="hazard-missing">' + esc(w) + '</div>'; });
      box.innerHTML = html;
    });
  }

  /* ---------- Overview page thumbnails. They follow the sitewide map view toggle in the header.
     Local shows the Local extent, except the WWA map, which stays at the Northeast extent; radar: Local shows Albany KENX, Burlington KCXX and Gray KGYX,
     Northeast shows Northeast radar, Nationwide shows CONUS radar.
     The tropical (NHC) thumbnail is national only and does not change. ---------- */
  function overviewThumbs(view) {
    var neView = view === 'conus' ? 'conus' : 'ne'; /* WWA stays at the Northeast extent on Local */
    var lView = view; /* Local shows the Local extent */
    if (document.getElementById('g-wwa')) WX.fillGrid(document.getElementById('g-wwa'), [
      { title: 'Watches, warnings & advisories, ' + WX.VIEW_NAMES[neView], draw: WX.drawWWA, region: neView, refresh: 300 }
    ]);
    if (document.getElementById('g-radar') && WX.radarCards) WX.fillGrid(document.getElementById('g-radar'), WX.radarCards(view));
    if (document.getElementById('g-winter')) WX.fillGrid(document.getElementById('g-winter'), [
      { title: 'Day 1 chance of 4" snow or more, ' + WX.VIEW_NAMES[lView] + ' (old WPC colors)', src: 'php/ppp.php?day=1&prod=pw24ige4p00&view=' + lView, fallback: 'img/ppp_' + lView + '_d1_pw24ige4p00.png', nobust: true }
    ]);
    if (document.getElementById('g-severe')) WX.fillGrid(document.getElementById('g-severe'), [
      { title: 'SPC Day 1 outlook, ' + WX.VIEW_NAMES[lView], draw: WX.drawSPC, day: 1, region: lView }
    ]);
    if (document.getElementById('g-flood')) WX.fillGrid(document.getElementById('g-flood'), [
      { title: 'WPC Day 1 Excessive Rainfall Outlook, ' + WX.VIEW_NAMES[lView], draw: WX.drawERO, day: 1, region: lView }
    ]);
  }

  /* Pages kept in the browser cache from before the Status box was removed still carry that box
     ("Loading active alerts..."), and lack the newer sections. Drop the old box, and put back the
     "At my place" line on Now and the Upcoming hazards section on Overview when they are missing. */
  function dropOldStatus() {
    var old = document.getElementById('status-details');
    if (!old) return;
    Array.prototype.forEach.call(document.querySelectorAll('nav.sections a'), function (a) {
      var t = document.getElementById((a.getAttribute('href') || '').slice(1));
      if (t && (t === old || old.contains(t))) a.remove();
    });
    old.remove();
  }
  function ensurePlaceHolder() {
    if (!/(^|\/)now\.html$/.test(location.pathname) || document.getElementById('at-my-place')) return;
    var main = document.querySelector('main');
    if (!main) return;
    var d = document.createElement('div');
    d.id = 'at-my-place';
    d.className = 'place-line';
    d.hidden = true;
    main.insertBefore(d, main.firstChild);
  }
  function ensureUpcoming() {
    var home = document.querySelector('main .home-cols');
    if (!home || document.getElementById('upcoming-hazards')) return;
    var sec = document.createElement('section');
    sec.className = 'upcoming';
    sec.innerHTML = '<h2>Upcoming hazards</h2><div id="upcoming-hazards" class="hazard-list">Loading...</div>';
    home.parentNode.insertBefore(sec, home);
    var nav = document.querySelector('nav.sections');
    if (nav && !nav.querySelector('a[href="#sec-upcoming-hazards"]')) {
      sec.id = 'sec-upcoming-hazards';
      sec.classList.add('jump-target');
      var a = document.createElement('a');
      a.href = '#sec-upcoming-hazards';
      a.textContent = 'Upcoming hazards';
      nav.insertBefore(a, nav.firstChild);
    }
  }
  /* An older cached page has no Alerts tab: add it after Overview. */
  function ensureAlertsTab() {
    var nav = document.querySelector('nav.main');
    if (!nav || nav.querySelector('a[href="alerts.html"]')) return;
    var ov = nav.querySelector('a[href="index.html"]');
    if (!ov) return;
    var a = document.createElement('a');
    a.href = 'alerts.html';
    a.textContent = 'Alerts';
    ov.parentNode.insertBefore(a, ov.nextSibling);
    ov.parentNode.insertBefore(document.createTextNode(' '), ov.nextSibling);
  }
  /* A cached copy of Now from the previous version still has the alerts section, which now lives on the Alerts page. */
  function dropMovedAlerts() {
    if (!/(^|\/)now\.html$/.test(location.pathname)) return;
    var sec = document.getElementById('county-alerts');
    if (!sec) return;
    Array.prototype.forEach.call(document.querySelectorAll('nav.sections a'), function (a) {
      var t = document.getElementById((a.getAttribute('href') || '').slice(1));
      if (t && (t === sec || sec.contains(t))) a.remove();
    });
    sec.remove();
  }
  dropOldStatus();
  dropMovedAlerts();
  ensureAlertsTab();
  ensurePlaceHolder();
  ensureUpcoming();

  var strip = buildStrip();
  if (strip) WX.getAlerts().then(function (fc) {
    renderStrip(strip, fc);
    renderAlertText(fc);
  }).catch(function () {
    renderStrip(strip, null);
    renderAlertText(null);
  });
  placeLine();
  upcomingHazards();
  if (document.querySelector('.home-cols')) WX.onView(overviewThumbs);
  if (document.getElementById('g-brief')) WX.fillGrid(document.getElementById('g-brief'), [
    { title: 'NWS Gray daily decision support briefing', src: 'https://www.weather.gov/images/gyx/WxStory/WeatherStory1.png', href: 'https://www.weather.gov/gyx/EMhome', refresh: 1800 }
  ]);
  if (document.getElementById('g-tropical')) WX.fillGrid(document.getElementById('g-tropical'), [
    { title: 'NHC 7-Day Tropical Weather Outlook, Atlantic', src: 'https://www.nhc.noaa.gov/xgtwo/two_atl_7d0.png' }
  ]);
})();
