/* Map drawings done in the browser: wwa-style alert map, outline-style SPC and WPC risk maps. */
(function () {
  'use strict';
  var WX = window.WX;

  /* Lookup tables built once from the bundled boundary files. */
  var zoneById = null, countyByFips = null;
  function zones() {
    if (!zoneById) { zoneById = {}; (window.WX_ZONES ? WX_ZONES.features : []).forEach(function (f) { zoneById[f.properties.id] = f; }); }
    return zoneById;
  }
  function counties() {
    if (!countyByFips) { countyByFips = {}; (window.WX_COUNTIES ? WX_COUNTIES.features : []).forEach(function (f) { countyByFips[f.properties.id] = f; }); }
    return countyByFips;
  }
  WX.zoneFeature = function (id) { return zones()[id]; };
  WX.countyFeature = function (fips) { return counties()[fips]; };

  /* UGC codes look like NHZ007 (zone) or NHC019 (county). County SAME codes are state+county FIPS. */
  function geomsForAlert(p) {
    var out = [];
    var ugc = (p.geocode && p.geocode.UGC) || [];
    var same = (p.geocode && p.geocode.SAME) || [];
    ugc.forEach(function (u, i) {
      var f = null;
      if (u.charAt(2) === 'Z') f = zones()[u];
      else if (u.charAt(2) === 'C') f = same[i] ? counties()[same[i].slice(-5)] : null;
      if (f) out.push({ geom: f.geometry, county: u.charAt(2) === 'C' });
    });
    return out;
  }

  /* Old wwa.gif style colors, as Rob described them. Other alert types use extra colors (a choice for Rob). */
  var STYLE = {
    'Winter Weather Advisory':        { fill: '#ffff00' },
    'Winter Storm Watch':             { fill: '#ffffff' },
    'Blizzard Watch':                 { fill: '#ffffff' },
    'Lake Effect Snow Watch':         { fill: '#ffffff' },
    'Winter Storm Warning':           { fill: '#ff99cc' },
    'Blizzard Warning':               { fill: '#ff99cc' },
    'Ice Storm Warning':              { fill: '#ff99cc' },
    'Lake Effect Snow Warning':       { fill: '#ff99cc' },
    'Severe Thunderstorm Watch':      { outline: '#3333ff', lw: 2.5 },
    'Tornado Watch':                  { outline: '#ff0000', lw: 2.5 },
    'Severe Thunderstorm Warning':    { symbol: 'S', color: '#ffff00' },
    'Tornado Warning':                { symbol: 'T', color: '#ff3333' },
    'Flood Watch':                    { fill: '#2e8b57' },
    'Flood Warning':                  { fill: '#00ff00' },
    'Flash Flood Warning':            { fill: '#8b0000' },
    'Flood Advisory':                 { fill: '#00ff7f' },
    'Wind Advisory':                  { fill: '#d2b48c' },
    'High Wind Watch':                { outline: '#b8860b', lw: 2 },
    'High Wind Warning':              { fill: '#daa520' }
  };
  var ORDER = ['fill', 'outline', 'symbol'];
  WX.WWA_STYLE = STYLE;

  var alertsPromise = null;
  WX.getAlerts = function () {
    if (!alertsPromise) alertsPromise = WX.fetchJSON('https://api.weather.gov/alerts/active');
    return alertsPromise;
  };

  WX.drawWWA = function (canvas, spec) {
    var view = spec.region || 'ne';
    var m = WX.setupCanvas(canvas, view, view === 'ne' ? 1000 : 1200, 44);
    var ctx = m.ctx;
    ctx.fillStyle = '#000000'; ctx.fillRect(0, 0, m.w, m.h + m.top);
    return WX.getAlerts().then(function (d) {
      var feats = d.features || [];
      var drawn = { fill: [], outline: [], symbol: [] };
      var counts = {};
      feats.forEach(function (f) {
        var p = f.properties, st = STYLE[p.event];
        if (!st) return;
        counts[p.event] = (counts[p.event] || 0) + 1;
        var gs = geomsForAlert(p);
        if (f.geometry && !gs.length) gs = [{ geom: f.geometry, county: true }];
        gs.forEach(function (g) { drawn[st.fill ? 'fill' : st.outline ? 'outline' : 'symbol'].push({ g: g, st: st, geom: f.geometry }); });
      });
      ctx.save(); ctx.beginPath(); ctx.rect(0, m.top, m.w, m.h); ctx.clip();
      // fills: warnings first? draw advisories, then watches, then warnings so stronger alerts sit on top
      var rank = function (x) { return x.st.fill === '#ffff00' ? 0 : x.st.fill === '#ffffff' ? 1 : x.st.fill === '#ff99cc' ? 2 : 0; };
      drawn.fill.sort(function (a, b) { return rank(a) - rank(b); });
      drawn.fill.forEach(function (x) { WX.pathGeometry(m, x.g.geom); ctx.fillStyle = x.st.fill; ctx.fill('evenodd'); });
      ctx.restore();
      WX.drawBoundaries(m, { counties: m.counties, countyColor: '#5a3a1a', stateColor: '#a0622d', countyWidth: 0.6, stateWidth: 1.3 });
      ctx.save(); ctx.beginPath(); ctx.rect(0, m.top, m.w, m.h); ctx.clip();
      drawn.outline.forEach(function (x) { WX.pathGeometry(m, x.g.geom); ctx.strokeStyle = x.st.outline; ctx.lineWidth = x.st.lw; ctx.stroke(); });
      drawn.symbol.forEach(function (x) {
        var geom = x.geom || x.g.geom;
        var sx = 0, sy = 0, n = 0;
        WX.forEachRing(geom, function (ring) { ring.forEach(function (c) { var p = m.px(c[0], c[1]); sx += p[0]; sy += p[1]; n++; }); });
        if (!n) return;
        WX.pathGeometry(m, x.g.geom); ctx.strokeStyle = x.st.color; ctx.lineWidth = 1.5; ctx.stroke();
        ctx.fillStyle = x.st.color; ctx.font = 'bold ' + (view === 'ne' ? 16 : 12) + 'px sans-serif';
        ctx.fillText(x.st.symbol, sx / n - 4, sy / n + 4);
      });
      ctx.restore();
      var upd = d.updated ? new Date(d.updated) : new Date();
      WX.title(m, 'Watches, Warnings & Advisories (' + (view === 'ne' ? 'Northeast' : 'Nationwide') + ')',
        'From api.weather.gov/alerts/active, updated ' + upd.toLocaleString() + '. Old wwa.gif colors.', '#ffffff', '#000000');
      var items = [
        { color: '#ffff00', label: 'Winter Wx Advisory (' + (counts['Winter Weather Advisory'] || 0) + ')' },
        { color: '#ffffff', label: 'Winter Storm Watch (' + ((counts['Winter Storm Watch'] || 0) + (counts['Blizzard Watch'] || 0)) + ')' },
        { color: '#ff99cc', label: 'Winter Storm/Blizzard/Ice Warning (' + ((counts['Winter Storm Warning'] || 0) + (counts['Blizzard Warning'] || 0) + (counts['Ice Storm Warning'] || 0)) + ')' },
        { color: '#3333ff', label: 'Severe Tstm Watch (' + (counts['Severe Thunderstorm Watch'] || 0) + ')', line: true },
        { color: '#ff0000', label: 'Tornado Watch (' + (counts['Tornado Watch'] || 0) + ')', line: true },
        { color: '#ffff00', label: 'Severe Tstm Warning (' + (counts['Severe Thunderstorm Warning'] || 0) + ')', symbol: 'S' },
        { color: '#ff3333', label: 'Tornado Warning (' + (counts['Tornado Warning'] || 0) + ')', symbol: 'T' },
        { color: '#2e8b57', label: 'Flood Watch (' + (counts['Flood Watch'] || 0) + ')' },
        { color: '#00ff00', label: 'Flood Warning (' + (counts['Flood Warning'] || 0) + ')' },
        { color: '#d2b48c', label: 'Wind Advisory (' + (counts['Wind Advisory'] || 0) + ')' }
      ];
      WX.legend(m, items, 10, 10);
    });
  };

  /* ---------- outline-style risk areas ---------- */
  var SPC_COLORS = { TSTM: '#55BB55', MRGL: '#66A366', SLGT: '#FFE066', ENH: '#FFA366', MDT: '#FF6666', HIGH: '#FF66FF' };
  var ERO_COLORS = { MRGL: '#66A366', SLGT: '#FFE066', MDT: '#FF6666', HIGH: '#FF66FF' };
  function eroKey(outlook) {
    var o = (outlook || '').toUpperCase();
    if (o.indexOf('HIGH') === 0) return 'HIGH';
    if (o.indexOf('MODERATE') === 0) return 'MDT';
    if (o.indexOf('SLIGHT') === 0) return 'SLGT';
    if (o.indexOf('MARGINAL') === 0) return 'MRGL';
    return null;
  }

  function drawOutlines(canvas, spec, fc, colorOf, label, sub, missingText) {
    var view = spec.region || 'ne';
    var m = WX.setupCanvas(canvas, view, view === 'ne' ? 1000 : 1200, 44);
    var ctx = m.ctx;
    ctx.fillStyle = '#000000'; ctx.fillRect(0, 0, m.w, m.h + m.top);
    WX.drawBoundaries(m, { counties: m.counties, countyColor: '#4a3018', stateColor: '#a0622d', countyWidth: 0.6, stateWidth: 1.3 });
    ctx.save(); ctx.beginPath(); ctx.rect(0, m.top, m.w, m.h); ctx.clip();
    var seen = {};
    (fc.features || []).forEach(function (f) {
      var c = colorOf(f.properties);
      if (!c) return;
      seen[c.label] = c.color;
      WX.pathGeometry(m, f.geometry);
      ctx.strokeStyle = c.color; ctx.lineWidth = view === 'ne' ? 3 : 2.2; ctx.stroke();
    });
    ctx.restore();
    WX.title(m, label + ' (' + (view === 'ne' ? 'Northeast' : 'Nationwide') + ')', sub, '#ffffff', '#000000');
    var items = Object.keys(seen).map(function (k) { return { color: seen[k], label: k, line: true }; });
    if (!items.length) { ctx.fillStyle = '#ffffff'; ctx.font = '16px sans-serif'; ctx.fillText(missingText || 'No risk areas in this outlook.', 10, m.top + 26); }
    else WX.legend(m, items, 10, 10);
  }

  WX.drawSPC = function (canvas, spec) {
    var day = spec.day;
    var url = 'https://www.spc.noaa.gov/products/outlook/day' + day + 'otlk_cat.lyr.geojson';
    return WX.fetchJSON(url).then(function (fc) {
      var f0 = fc.features && fc.features[0];
      var sub = f0 ? 'Issued ' + f0.properties.ISSUE_ISO + ', valid ' + f0.properties.VALID_ISO + ' to ' + f0.properties.EXPIRE_ISO : '';
      drawOutlines(canvas, spec, fc, function (p) {
        var c = SPC_COLORS[p.LABEL]; return c ? { color: c, label: p.LABEL2 || p.LABEL } : null;
      }, 'SPC Day ' + day + ' Convective Outlook, outlines', sub, 'No thunder or severe risk areas in this outlook.');
    });
  };

  WX.drawERO = function (canvas, spec) {
    var fc = window.WX_ERO && window.WX_ERO['day' + spec.day];
    if (!fc) throw new Error('No saved flood outlook data.');
    var f0 = fc.features && fc.features[0];
    var sub = 'Snapshot saved ' + (window.WX_ERO.saved || '') + (f0 ? '. Issued ' + f0.properties.ISSUE_TIME + ', valid ' + f0.properties.VALID_TIME : '');
    drawOutlines(canvas, spec, fc, function (p) {
      var k = eroKey(p.OUTLOOK); return k ? { color: ERO_COLORS[k], label: p.OUTLOOK } : null;
    }, 'WPC Day ' + spec.day + ' Excessive Rainfall Outlook, outlines', sub, 'No excessive rainfall areas in this outlook.');
  };
})();
