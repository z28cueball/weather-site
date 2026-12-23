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

  /* Old SPC wwa.gif style, as Rob remembers it: outlines only, no filled color, on black.
     Severe thunderstorm blue, tornado red, flood green, winter yellow (advisory), white (watch), pink (warning).
     Severe thunderstorm and tornado warnings also get a diamond in each warned county/zone. */
  var STYLE = {
    'Severe Thunderstorm Watch':   { color: '#3333ff', group: 'svrw' },
    'Severe Thunderstorm Warning': { color: '#3333ff', group: 'svrw', diamond: true },
    'Tornado Watch':               { color: '#ff0000', group: 'tor' },
    'Tornado Warning':             { color: '#ff0000', group: 'tor', diamond: true },
    'Flood Watch':                 { color: '#00ff00', group: 'flood' },
    'Flood Warning':               { color: '#00ff00', group: 'flood' },
    'Flash Flood Watch':           { color: '#00ff00', group: 'flood' },
    'Flash Flood Warning':         { color: '#00ff00', group: 'flood' },
    'Flood Advisory':              { color: '#00ff00', group: 'flood' },
    'Flash Flood Advisory':        { color: '#00ff00', group: 'flood' },
    'Winter Weather Advisory':     { color: '#ffff00', group: 'winadv' },
    'Winter Storm Watch':          { color: '#ffffff', group: 'winwatch' },
    'Blizzard Watch':              { color: '#ffffff', group: 'winwatch' },
    'Lake Effect Snow Watch':      { color: '#ffffff', group: 'winwatch' },
    'Winter Storm Warning':        { color: '#ff99cc', group: 'winwarn' },
    'Blizzard Warning':            { color: '#ff99cc', group: 'winwarn' },
    'Ice Storm Warning':           { color: '#ff99cc', group: 'winwarn' },
    'Lake Effect Snow Warning':    { color: '#ff99cc', group: 'winwarn' },
    'Snow Squall Warning':         { color: '#ff99cc', group: 'winwarn' }
  };
  WX.WWA_STYLE = STYLE;

  var alertsPromise = null;
  WX.getAlerts = function () {
    if (!alertsPromise) alertsPromise = WX.fetchJSON('https://api.weather.gov/alerts/active');
    return alertsPromise;
  };

  function diamond(ctx, x, y, r, color) {
    ctx.beginPath();
    ctx.moveTo(x, y - r); ctx.lineTo(x + r, y); ctx.lineTo(x, y + r); ctx.lineTo(x - r, y);
    ctx.closePath();
    ctx.fillStyle = color; ctx.fill();
    ctx.strokeStyle = '#000000'; ctx.lineWidth = 1; ctx.stroke();
  }

  var VIEW_NAMES = { local: 'Local', ne: 'Northeast', conus: 'Nationwide' };

  WX.drawWWA = function (canvas, spec) {
    var view = spec.region || 'ne';
    var m = WX.setupCanvas(canvas, view, view === 'conus' ? 1200 : 1000, 44);
    var ctx = m.ctx;
    ctx.fillStyle = '#000000'; ctx.fillRect(0, 0, m.w, m.h + m.top);
    return WX.getAlerts().then(function (d) {
      var feats = d.features || [];
      var outlines = [], diamonds = [];
      var counts = {};
      feats.forEach(function (f) {
        var p = f.properties, st = STYLE[p.event];
        if (!st) return;
        counts[p.event] = (counts[p.event] || 0) + 1;
        var gs = geomsForAlert(p);
        if (f.geometry && !gs.length) gs = [{ geom: f.geometry, county: true }];
        /* warnings drawn as storm polygons: outline the polygon, diamonds in the listed counties/zones */
        if (f.geometry && st.diamond) {
          outlines.push({ geom: f.geometry, st: st });
          gs.forEach(function (g) { diamonds.push({ geom: g.geom, st: st }); });
          if (!gs.length) diamonds.push({ geom: f.geometry, st: st });
        } else {
          gs.forEach(function (g) {
            outlines.push({ geom: g.geom, st: st });
            if (st.diamond) diamonds.push({ geom: g.geom, st: st });
          });
        }
      });
      WX.drawBoundaries(m, { counties: m.counties, countyColor: '#5a3a1a', stateColor: '#a0622d', countyWidth: 0.6, stateWidth: 1.3 });
      ctx.save(); ctx.beginPath(); ctx.rect(0, m.top, m.w, m.h); ctx.clip();
      outlines.forEach(function (x) { WX.pathGeometry(m, x.geom); ctx.strokeStyle = x.st.color; ctx.lineWidth = view === 'conus' ? 1.8 : 2.5; ctx.stroke(); });
      diamonds.forEach(function (x) {
        var sx = 0, sy = 0, n = 0;
        WX.forEachRing(x.geom, function (ring) { ring.forEach(function (c) { var p = m.px(c[0], c[1]); sx += p[0]; sy += p[1]; n++; }); });
        if (!n) return;
        diamond(ctx, sx / n, sy / n, view === 'conus' ? 5 : 7, x.st.color);
      });
      ctx.restore();
      var upd = d.updated ? new Date(d.updated) : new Date();
      WX.title(m, 'Watches, Warnings & Advisories (' + VIEW_NAMES[view] + ')',
        'From api.weather.gov/alerts/active, updated ' + upd.toLocaleString() + '. Old wwa.gif style, outlines only.', '#ffffff', '#000000');
      function cnt(names) { var t = 0; names.forEach(function (k) { t += counts[k] || 0; }); return t; }
      var items = [
        { color: '#3333ff', label: 'Severe Tstm Watch/Warning (' + cnt(['Severe Thunderstorm Watch', 'Severe Thunderstorm Warning']) + ')', line: true },
        { color: '#ff0000', label: 'Tornado Watch/Warning (' + cnt(['Tornado Watch', 'Tornado Warning']) + ')', line: true },
        { color: '#3333ff', label: 'Severe Tstm Warning, diamond in warned county (' + cnt(['Severe Thunderstorm Warning']) + ')', symbol: '\u25c6', textColor: '#ffffff' },
        { color: '#ff0000', label: 'Tornado Warning, diamond in warned county (' + cnt(['Tornado Warning']) + ')', symbol: '\u25c6', textColor: '#ffffff' },
        { color: '#00ff00', label: 'Flood/Flash Flood Watch/Warning/Advisory (' + cnt(['Flood Watch', 'Flood Warning', 'Flash Flood Watch', 'Flash Flood Warning', 'Flood Advisory', 'Flash Flood Advisory']) + ')', line: true },
        { color: '#ffff00', label: 'Winter Weather Advisory (' + cnt(['Winter Weather Advisory']) + ')', line: true },
        { color: '#ffffff', label: 'Winter Storm/Blizzard Watch (' + cnt(['Winter Storm Watch', 'Blizzard Watch', 'Lake Effect Snow Watch']) + ')', line: true },
        { color: '#ff99cc', label: 'Winter Storm/Blizzard/Ice Storm Warning (' + cnt(['Winter Storm Warning', 'Blizzard Warning', 'Ice Storm Warning', 'Lake Effect Snow Warning', 'Snow Squall Warning']) + ')', line: true }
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
    ctx.fillStyle = '#ffffff'; ctx.fillRect(0, 0, m.w, m.h + m.top);
    WX.drawBoundaries(m, { counties: m.counties, countyColor: '#b0b0b0', stateColor: '#404040', countyWidth: 0.6, stateWidth: 1.3 });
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
    WX.title(m, label + ' (' + (view === 'ne' ? 'Northeast' : 'Nationwide') + ')', sub, '#000000', '#ffffff');
    var items = Object.keys(seen).map(function (k) { return { color: seen[k], label: k, line: true, textColor: '#000000' }; });
    if (!items.length) { ctx.fillStyle = '#000000'; ctx.font = '16px sans-serif'; ctx.fillText(missingText || 'No risk areas in this outlook.', 10, m.top + 26); }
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

  /* WPC ERO outline data: live through php/ero.php (cached server-side copy of WPC's GeoJSON);
     if PHP is not available (for example opened from a local folder), use the saved snapshot in data/ero.js. */
  var eroLive = {};
  function getERO(day) {
    if (!eroLive[day]) {
      eroLive[day] = fetch('php/ero.php?day=' + day, { cache: 'no-store' }).then(function (r) {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.json();
      }).then(function (fc) {
        if (!fc || !fc.features) throw new Error('bad data');
        return { fc: fc, live: true };
      }).catch(function () {
        var fc = window.WX_ERO && window.WX_ERO['day' + day];
        if (!fc) throw new Error('No flood outlook data.');
        return { fc: fc, live: false };
      });
    }
    return eroLive[day];
  }
  WX.getERO = getERO;

  WX.drawERO = function (canvas, spec) {
    return getERO(spec.day).then(function (res) {
      var fc = res.fc;
      var f0 = fc.features && fc.features[0];
      var sub = (res.live ? 'Live' : 'Snapshot saved ' + ((window.WX_ERO && window.WX_ERO.saved) || '')) +
        (f0 && f0.properties.ISSUE_TIME ? '. Issued ' + f0.properties.ISSUE_TIME + ', valid ' + f0.properties.VALID_TIME : '');
      drawOutlines(canvas, spec, fc, function (p) {
        var k = eroKey(p.OUTLOOK); return k ? { color: ERO_COLORS[k], label: p.OUTLOOK } : null;
      }, 'WPC Day ' + spec.day + ' Excessive Rainfall Outlook, outlines', sub, 'No excessive rainfall areas in this outlook.');
    });
  };

  /* ---------- polygon overlap (any overlap counts) ---------- */
  function pointInRing(x, y, ring) {
    var inside = false;
    for (var i = 0, j = ring.length - 1; i < ring.length; j = i++) {
      var xi = ring[i][0], yi = ring[i][1], xj = ring[j][0], yj = ring[j][1];
      if (((yi > y) !== (yj > y)) && (x < (xj - xi) * (y - yi) / (yj - yi) + xi)) inside = !inside;
    }
    return inside;
  }
  function polysOf(geom) {
    if (!geom) return [];
    if (geom.type === 'Polygon') return [geom.coordinates];
    if (geom.type === 'MultiPolygon') return geom.coordinates;
    if (geom.type === 'GeometryCollection') return geom.geometries.reduce(function (a, g) { return a.concat(polysOf(g)); }, []);
    return [];
  }
  function segHit(a, b, c, d) {
    function cr(p, q, r) { return (q[0] - p[0]) * (r[1] - p[1]) - (q[1] - p[1]) * (r[0] - p[0]); }
    var d1 = cr(c, d, a), d2 = cr(c, d, b), d3 = cr(a, b, c), d4 = cr(a, b, d);
    return ((d1 > 0 && d2 < 0) || (d1 < 0 && d2 > 0)) && ((d3 > 0 && d4 < 0) || (d3 < 0 && d4 > 0));
  }
  function inPoly(pt, poly) {
    if (!pointInRing(pt[0], pt[1], poly[0])) return false;
    for (var h = 1; h < poly.length; h++) if (pointInRing(pt[0], pt[1], poly[h])) return false;
    return true;
  }
  WX.geometriesOverlap = function (g1, g2) {
    var p1 = polysOf(g1), p2 = polysOf(g2);
    for (var i = 0; i < p1.length; i++) {
      for (var j = 0; j < p2.length; j++) {
        var a = p1[i], b = p2[j];
        if (a[0].some(function (pt) { return inPoly(pt, b); })) return true;
        if (b[0].some(function (pt) { return inPoly(pt, a); })) return true;
        for (var ra = 0; ra < a.length; ra++) for (var rb = 0; rb < b.length; rb++) {
          var r1 = a[ra], r2 = b[rb];
          for (var x = 0; x < r1.length - 1; x++) for (var y = 0; y < r2.length - 1; y++)
            if (segHit(r1[x], r1[x + 1], r2[y], r2[y + 1])) return true;
        }
      }
    }
    return false;
  };
})();
