
(function () {
  var WX = window.WX;
  /* Reference areas: Sullivan County NH and Windsor County VT, treated equally.
     Sullivan: forecast zone NHZ007, county NHC019 (FIPS 33019), office GYX.
     Windsor: forecast zones VTZ020 (Western Windsor) and VTZ021 (Eastern Windsor), county VTC027 (FIPS 50027), office BTV.
     Verified against api.weather.gov on Dec 23 2026. */
  var AREAS = [
    { name: 'Sullivan County NH', zones: ['NHZ007'], county: 'NHC019', fips: '33019' },
    { name: 'Windsor County VT', zones: ['VTZ020', 'VTZ021'], county: 'VTC027', fips: '50027' }
  ];
  /* Path to the Cumulus realtime.txt file, relative to the web root (same server). */
  var REALTIME_PATH = '/realtime.txt';

  function fmt(t) { if (!t) return ''; var d = new Date(t); return d.toLocaleString([], {weekday:'short', month:'short', day:'numeric', hour:'numeric', minute:'2-digit'}); }
  var status = document.getElementById('status');

  /* Alert type tag. Types drawn on the Now map get that map's color as text on black; other types keep the plain tag. */
  function esc(s) { return String(s).replace(/[&<>"]/g, function (ch) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[ch]; }); }
  function tagHTML(event) {
    var st = WX.WWA_STYLE && WX.WWA_STYLE[event];
    return st ? '<span class="tag tag-wwa" style="color:' + st.color + '">' + esc(event) + '</span>'
              : '<span class="tag">' + esc(event) + '</span>';
  }

  function alertAreas(p) {
    var ugc = (p.geocode && p.geocode.UGC) || [];
    var same = (p.geocode && p.geocode.SAME) || [];
    return AREAS.filter(function (a) {
      return ugc.some(function (u, i) {
        if (a.zones.indexOf(u) >= 0 || u === a.county) return true;
        return u.charAt(2) === 'C' && same[i] && same[i].slice(-5) === a.fips;
      });
    }).map(function (a) { return a.name; });
  }
  function areaGeoms() {
    return AREAS.map(function (a) { var f = WX.countyFeature(a.fips); return { name: a.name, geom: f ? f.geometry : null }; });
  }
  /* Highest outlook category whose area overlaps each county. rank: higher = more serious. */
  function outlookOver(fc, labelOf, rankOf, keyOf) {
    return areaGeoms().map(function (a) {
      if (!fc) return a.name.replace(' County', '') + ': unavailable';
      var best = null, bestRank = -1;
      (fc.features || []).forEach(function (f) {
        var lab = labelOf(f.properties); var key = keyOf ? keyOf(f.properties) : lab;
        if (!lab || !a.geom) return;
        if (WX.geometriesOverlap(a.geom, f.geometry)) { var r = rankOf(key); if (r > bestRank) { bestRank = r; best = lab; } }
      });
      return a.name.replace(' County', '') + ': ' + (best || 'none');
    }).join(' &nbsp;|&nbsp; ');
  }
  var SPC_RANK = { TSTM: 1, MRGL: 2, SLGT: 3, ENH: 4, MDT: 5, HIGH: 6 };
  function eroRank(l) { l = (l || '').toUpperCase(); return l.indexOf('HIGH') === 0 ? 4 : l.indexOf('MODERATE') === 0 ? 3 : l.indexOf('SLIGHT') === 0 ? 2 : l.indexOf('MARGINAL') === 0 ? 1 : 0; }

  /* "At my place" line from Cumulus realtime.txt. Hidden quietly if the file can't be read. */
  function placeLine() {
    return fetch(REALTIME_PATH, { cache: 'no-store' }).then(function (r) {
      if (!r.ok) return '';
      return r.text();
    }).then(function (t) {
      var f = (t || '').trim().split(/\s+/);
      if (f.length < 19 || !/^\d+\/\d+\/\d+$/.test(f[0])) return '';
      var tu = '\u00b0' + f[14], pu = f[15];
      var trend = parseFloat(f[18]);
      var trendTxt = isNaN(trend) ? '' : ', ' + (trend > 0 ? 'rising' : trend < 0 ? 'falling' : 'steady') + ' (' + (f[18].charAt(0) === '+' || f[18].charAt(0) === '-' ? '' : (trend > 0 ? '+' : '')) + f[18] + ' ' + pu + ')';
      var d = f[0].split('/');
      return '<div class="alert-line" id="at-my-place"><b>At my place (Charlestown):</b> ' + f[2] + tu + ', humidity ' + f[3] + '%, dew point ' + f[4] + tu +
        ', pressure ' + f[10] + ' ' + pu + trendTxt + '. As of ' + d[1] + '/' + d[0] + '/' + d[2] + ' ' + f[1].slice(0, 5) + '.</div>';
    }).catch(function () { return ''; });
  }

  Promise.all([
    WX.getAlerts(),
    WX.fetchJSON('https://www.spc.noaa.gov/products/outlook/day1otlk_cat.lyr.geojson').catch(function(){return null;}),
    WX.fetchJSON('https://www.spc.noaa.gov/products/outlook/day2otlk_cat.lyr.geojson').catch(function(){return null;}),
    WX.fetchJSON('https://www.spc.noaa.gov/products/outlook/day3otlk_cat.lyr.geojson').catch(function(){return null;}),
    WX.getERO(1), WX.getERO(2), WX.getERO(3),
    placeLine()
  ]).then(function (r) {
    var all = r[0].features || [];
    var html = '';
    html += r[7];
    AREAS.forEach(function (a) {
      var list = all.filter(function (f) { return alertAreas(f.properties).indexOf(a.name) >= 0; });
      html += '<h3' + (html === '' ? ' style="margin-top:0"' : '') + '>Active alerts for ' + a.name + ' (' + a.zones.join(', ') + ')</h3>';
      if (!list.length) html += '<div class="alert-line">None.</div>';
      list.forEach(function (f) {
        var p = f.properties;
        html += '<div class="alert-line">' + tagHTML(p.event) + (p.onset ? 'from ' + fmt(p.onset) + ' ' : '') + (p.ends || p.expires ? 'until ' + fmt(p.ends || p.expires) : '') + '</div>';
      });
    });
    var localIds = {};
    all.forEach(function (f) { if (alertAreas(f.properties).length) localIds[f.properties.id] = true; });
    // nearby: alerts whose zones/counties are in the NWS offices around Sullivan and Windsor counties
    var near = {};
    all.forEach(function (f) {
      var p = f.properties;
      if (localIds[p.id]) return;
      var ugc = (p.geocode && p.geocode.UGC) || [];
      var cwaHit = ugc.some(function (u, i) {
        if (u.charAt(2) !== 'C') return false;
        var s = ((p.geocode && p.geocode.SAME) || [])[i];
        var c = s ? WX.countyFeature(s.slice(-5)) : null;
        return c && ['GYX','BTV','BOX','ALY'].indexOf(c.properties.cwa) >= 0;
      });
      var officeHit = /Gray ME|Burlington VT|Boston|Taunton|Albany NY/.test(p.senderName || '');
      if (cwaHit || officeHit) near[p.event] = (near[p.event] || 0) + 1;
    });
    var nk = Object.keys(near);
    html += '<h3>Other alerts from nearby offices (GYX, BTV, BOX, ALY)</h3>';
    html += nk.length ? '<div class="alert-line">' + nk.map(function (k) { return tagHTML(k) + '(' + near[k] + ')'; }).join(', ') + '</div>' : '<div class="alert-line">None.</div>';
    html += '<h3>SPC convective outlook over Sullivan County NH and Windsor County VT</h3><div class="alert-line">';
    var spc = [];
    [1,2,3].forEach(function (i, idx) {
      spc.push('Day ' + (idx+1) + ': ' + outlookOver(r[i], function (p) { return SPC_RANK[p.LABEL] ? (p.LABEL2 || p.LABEL) : null; }, function (k) { return SPC_RANK[k] || 0; }, function (p) { return p.LABEL; }));
    });
    html += spc.join('<br>') + '</div>';
    var ero = [], eroLive = true;
    for (var d = 1; d <= 3; d++) {
      var res = r[3 + d];
      if (!res.live) eroLive = false;
      ero.push('Day ' + d + ': ' + outlookOver(res.fc, function (p) { return eroRank(p.OUTLOOK) ? p.OUTLOOK : null; }, eroRank));
    }
    html += '<h3>WPC excessive rainfall outlook over Sullivan County NH and Windsor County VT' + (eroLive ? '' : ' (saved snapshot)') + '</h3><div class="alert-line">' + ero.join('<br>') + '</div>';
    status.innerHTML = html;
  }).catch(function (e) { status.textContent = 'Could not load alert data: ' + e.message; });

  /* Overview page thumbnails. They follow the sitewide map view toggle in the header.
     Local shows the Local extent, except the WWA map, which stays at the Northeast extent; radar: Local shows Albany KENX, Burlington KCXX and Gray KGYX,
     Northeast shows Northeast radar, Nationwide shows CONUS radar.
     The tropical (NHC) thumbnail is national only and does not change. */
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
  if (document.querySelector('.home-cols')) WX.onView(overviewThumbs);
  if (document.getElementById('g-brief')) WX.fillGrid(document.getElementById('g-brief'), [
    { title: 'NWS Gray daily decision support briefing', src: 'https://www.weather.gov/images/gyx/WxStory/WeatherStory1.png', href: 'https://www.weather.gov/gyx/EMhome', refresh: 1800 }
  ]);
  if (document.getElementById('g-tropical')) WX.fillGrid(document.getElementById('g-tropical'), [
    { title: 'NHC 7-Day Tropical Weather Outlook, Atlantic', src: 'https://www.nhc.noaa.gov/xgtwo/two_atl_7d0.png' }
  ]);

})();


/* Collapsible status box. Starts expanded. If collapsed, it stays collapsed while moving between
   pages in the same visit (sessionStorage wxstatuscollapsed). A reload or a new visit starts expanded:
   sessionStorage survives a reload, so it is cleared when the page load is a reload. */
(function () {
  var d = document.getElementById('status-details');
  try { localStorage.removeItem('wxstatusopen'); } catch (e) {}
  if (!d) return;
  var KEY = 'wxstatuscollapsed';
  var reload = false;
  try {
    var nav = performance.getEntriesByType && performance.getEntriesByType('navigation')[0];
    reload = !!nav && nav.type === 'reload';
  } catch (e) {}
  try {
    if (reload) sessionStorage.removeItem(KEY);
    else if (sessionStorage.getItem(KEY) === '1') d.open = false;
  } catch (e) {}
  d.addEventListener('toggle', function () {
    try { sessionStorage.setItem(KEY, d.open ? '0' : '1'); } catch (e) {}
  });
})();
