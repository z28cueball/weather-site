/* Map drawings done in the browser: wwa-style alert map, filled current-hazards map, filled SPC and WPC risk maps. */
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

  var alertsPromise = null, alertsAt = 0;
  WX.getAlerts = function () {
    var now = Date.now();
    if (!alertsPromise || now - alertsAt > 60000) {
      alertsAt = now;
      alertsPromise = WX.fetchJSON('https://api.weather.gov/alerts/active').catch(function (e) {
        alertsPromise = null;
        throw e;
      });
    }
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


  /* ---------- colored current-hazards map (like the weather.gov front page) ----------
     All active warnings, watches, advisories and statements, filled with the standard NWS hazard colors
     and drawn in NWS priority order (https://www.weather.gov/help-map/). Zones/counties come from the
     bundled boundary files; alerts with their own polygon (storm-based warnings) use that polygon. */
  var HAZARD = {
    'Tsunami Warning': { c: '#FD6347', p: 1 },
    'Tornado Warning': { c: '#FF0000', p: 2 },
    'Extreme Wind Warning': { c: '#FF8C00', p: 3 },
    'Severe Thunderstorm Warning': { c: '#FFA500', p: 4 },
    'Flash Flood Warning': { c: '#8B0000', p: 5 },
    'Flash Flood Statement': { c: '#8B0000', p: 6 },
    'Severe Weather Statement': { c: '#00FFFF', p: 7 },
    'Shelter In Place Warning': { c: '#FA8072', p: 8 },
    'Evacuation Immediate': { c: '#7FFF00', p: 9 },
    'Civil Danger Warning': { c: '#FFB6C1', p: 10 },
    'Nuclear Power Plant Warning': { c: '#4B0082', p: 11 },
    'Radiological Hazard Warning': { c: '#4B0082', p: 12 },
    'Hazardous Materials Warning': { c: '#4B0082', p: 13 },
    'Fire Warning': { c: '#A0522D', p: 14 },
    'Civil Emergency Message': { c: '#FFB6C1', p: 15 },
    'Law Enforcement Warning': { c: '#C0C0C0', p: 16 },
    'Storm Surge Warning': { c: '#B524F7', p: 17 },
    'Hurricane Force Wind Warning': { c: '#CD5C5C', p: 18 },
    'Hurricane Warning': { c: '#DC143C', p: 19 },
    'Typhoon Warning': { c: '#DC143C', p: 20 },
    'Special Marine Warning': { c: '#FFA500', p: 21 },
    'Blizzard Warning': { c: '#FF4500', p: 22 },
    'Snow Squall Warning': { c: '#C71585', p: 23 },
    'Ice Storm Warning': { c: '#8B008B', p: 24 },
    'Heavy Freezing Spray Warning': { c: '#00BFFF', p: 25 },
    'Winter Storm Warning': { c: '#FF69B4', p: 26 },
    'Lake Effect Snow Warning': { c: '#008B8B', p: 27 },
    'Dust Storm Warning': { c: '#FFE4C4', p: 28 },
    'Blowing Dust Warning': { c: '#FFE4C4', p: 29 },
    'High Wind Warning': { c: '#DAA520', p: 30 },
    'Tropical Storm Warning': { c: '#B22222', p: 31 },
    'Storm Warning': { c: '#9400D3', p: 32 },
    'Tsunami Advisory': { c: '#D2691E', p: 33 },
    'Tsunami Watch': { c: '#FF00FF', p: 34 },
    'Avalanche Warning': { c: '#1E90FF', p: 35 },
    'Earthquake Warning': { c: '#8B4513', p: 36 },
    'Volcano Warning': { c: '#2F4F4F', p: 37 },
    'Ashfall Warning': { c: '#A9A9A9', p: 38 },
    'Flood Warning': { c: '#00FF00', p: 39 },
    'Coastal Flood Warning': { c: '#228B22', p: 40 },
    'Lakeshore Flood Warning': { c: '#228B22', p: 41 },
    'Ashfall Advisory': { c: '#696969', p: 42 },
    'High Surf Warning': { c: '#228B22', p: 43 },
    'Extreme Heat Warning': { c: '#C71585', p: 44 },
    'Tornado Watch': { c: '#FFFF00', p: 45 },
    'Severe Thunderstorm Watch': { c: '#DB7093', p: 46 },
    'Flash Flood Watch': { c: '#2E8B57', p: 47 },
    'Gale Warning': { c: '#DDA0DD', p: 48 },
    'Flood Statement': { c: '#00FF00', p: 49 },
    'Extreme Cold Warning': { c: '#0000FF', p: 50 },
    'Freeze Warning': { c: '#483D8B', p: 51 },
    'Red Flag Warning': { c: '#FF1493', p: 52 },
    'Storm Surge Watch': { c: '#DB7FF7', p: 53 },
    'Hurricane Watch': { c: '#FF00FF', p: 54 },
    'Hurricane Force Wind Watch': { c: '#9932CC', p: 55 },
    'Typhoon Watch': { c: '#FF00FF', p: 56 },
    'Tropical Storm Watch': { c: '#F08080', p: 57 },
    'Storm Watch': { c: '#FFE4B5', p: 58 },
    'Tropical Cyclone Local Statement': { c: '#FFE4B5', p: 59 },
    'Winter Weather Advisory': { c: '#7B68EE', p: 60 },
    'Avalanche Advisory': { c: '#CD853F', p: 61 },
    'Cold Weather Advisory': { c: '#AFEEEE', p: 62 },
    'Heat Advisory': { c: '#FF7F50', p: 63 },
    'Flood Advisory': { c: '#00FF7F', p: 64 },
    'Coastal Flood Advisory': { c: '#7CFC00', p: 65 },
    'Lakeshore Flood Advisory': { c: '#7CFC00', p: 66 },
    'High Surf Advisory': { c: '#BA55D3', p: 67 },
    'Dense Fog Advisory': { c: '#708090', p: 68 },
    'Dense Smoke Advisory': { c: '#F0E68C', p: 69 },
    'Small Craft Advisory': { c: '#D8BFD8', p: 70 },
    'Brisk Wind Advisory': { c: '#D8BFD8', p: 71 },
    'Hazardous Seas Warning': { c: '#D8BFD8', p: 72 },
    'Dust Advisory': { c: '#BDB76B', p: 73 },
    'Blowing Dust Advisory': { c: '#BDB76B', p: 74 },
    'Lake Wind Advisory': { c: '#D2B48C', p: 75 },
    'Wind Advisory': { c: '#D2B48C', p: 76 },
    'Frost Advisory': { c: '#6495ED', p: 77 },
    'Freezing Fog Advisory': { c: '#008080', p: 78 },
    'Freezing Spray Advisory': { c: '#00BFFF', p: 79 },
    'Low Water Advisory': { c: '#A52A2A', p: 80 },
    'Local Area Emergency': { c: '#C0C0C0', p: 81 },
    'Winter Storm Watch': { c: '#4682B4', p: 82 },
    'Rip Current Statement': { c: '#40E0D0', p: 83 },
    'Beach Hazards Statement': { c: '#40E0D0', p: 84 },
    'Gale Watch': { c: '#FFC0CB', p: 85 },
    'Avalanche Watch': { c: '#F4A460', p: 86 },
    'Hazardous Seas Watch': { c: '#483D8B', p: 87 },
    'Heavy Freezing Spray Watch': { c: '#BC8F8F', p: 88 },
    'Flood Watch': { c: '#2E8B57', p: 89 },
    'Coastal Flood Watch': { c: '#66CDAA', p: 90 },
    'Lakeshore Flood Watch': { c: '#66CDAA', p: 91 },
    'High Wind Watch': { c: '#B8860B', p: 92 },
    'Extreme Heat Watch': { c: '#800000', p: 93 },
    'Extreme Cold Watch': { c: '#5F9EA0', p: 94 },
    'Freeze Watch': { c: '#00FFFF', p: 95 },
    'Fire Weather Watch': { c: '#FFDEAD', p: 96 },
    'Extreme Fire Danger': { c: '#E9967A', p: 97 },
    '911 Telephone Outage': { c: '#C0C0C0', p: 98 },
    'Coastal Flood Statement': { c: '#6B8E23', p: 99 },
    'Lakeshore Flood Statement': { c: '#6B8E23', p: 100 },
    'Special Weather Statement': { c: '#FFE4B5', p: 101 },
    'Marine Weather Statement': { c: '#FFDAB9', p: 102 },
    'Air Quality Alert': { c: '#808080', p: 103 },
    'Air Stagnation Advisory': { c: '#808080', p: 104 },
    'Hazardous Weather Outlook': { c: '#EEE8AA', p: 105 },
    'Hydrologic Outlook': { c: '#90EE90', p: 106 },
    'Short Term Forecast': { c: '#98FB98', p: 107 },
    'Administrative Message': { c: '#C0C0C0', p: 108 },
    'Test': { c: '#F0FFFF', p: 109 },
    'Child Abduction Emergency': { c: '#FFFFFF', p: 110 },
    'Blue Alert': { c: '#FFFFFF', p: 111 }
  };
  WX.HAZARD_COLORS = HAZARD;

  WX.drawHazards = function (canvas, spec) {
    var view = spec.region === 'conus' ? 'conus' : (spec.region === 'local' ? 'local' : 'ne');
    var m = WX.setupCanvas(canvas, view, view === 'conus' ? 1200 : 1000, 44);
    var ctx = m.ctx;
    filledBase(m);
    return WX.getAlerts().then(function (d) {
      var items = [];
      (d.features || []).forEach(function (f) {
        var p = f.properties, hz = HAZARD[p.event];
        if (!hz) return;
        var gs = geomsForAlert(p).map(function (g) { return g.geom; });
        if (f.geometry) gs = [f.geometry];
        if (gs.length) items.push({ gs: gs, hz: hz, event: p.event });
      });
      /* lowest priority first, so the most important hazard is painted on top */
      items.sort(function (a, b) { return b.hz.p - a.hz.p; });
      ctx.save(); ctx.beginPath(); ctx.rect(0, m.top, m.w, m.h); ctx.clip();
      var seen = {};
      items.forEach(function (it) {
        seen[it.event] = it.hz;
        it.gs.forEach(function (g) { WX.pathGeometry(m, g); ctx.fillStyle = it.hz.c; ctx.fill('evenodd'); });
      });
      ctx.restore();
      filledLines(m);
      var upd = d.updated ? new Date(d.updated) : new Date();
      WX.title(m, 'Current Hazards (' + VIEW_NAMES[view] + ')',
        'api.weather.gov, updated ' + upd.toLocaleString(), '#000000', '#ffffff');
      var legend = Object.keys(seen).sort(function (a, b) { return seen[a].p - seen[b].p; }).slice(0, 14).map(function (k) {
        return { color: seen[k].c, label: k, textColor: '#000000' };
      });
      filledLegend(m, legend, 'No active hazards.');
    });
  };

  /* ---------- shared look for the filled maps the site draws itself ----------
     Used by the current-hazards map and the filled SPC and WPC ERO maps (php/ppp.php draws the winter
     chance maps the same way): light blue water, white land, county lines #a0a0a0 and state lines #404040
     drawn on top of the fills, and a legend of filled swatches on a white panel at the upper left.
     The outline WWA map does not use any of this. */
  function filledBase(m) {
    var ctx = m.ctx;
    ctx.fillStyle = '#d6e6f2'; ctx.fillRect(0, 0, m.w, m.h + m.top);
    ctx.save(); ctx.beginPath(); ctx.rect(0, m.top, m.w, m.h); ctx.clip();
    (window.WX_STATES ? WX_STATES.features : []).forEach(function (f) { WX.pathGeometry(m, f.geometry); ctx.fillStyle = '#ffffff'; ctx.fill('evenodd'); });
    ctx.restore();
  }
  function filledLines(m) {
    var conus = m.view === 'conus';
    WX.drawBoundaries(m, { counties: m.counties, countyColor: '#a0a0a0', stateColor: '#404040', countyWidth: 0.6, stateWidth: conus ? 0.8 : 1.2 });
  }
  function filledLegend(m, items, missingText) {
    var ctx = m.ctx;
    if (!items.length) {
      if (!missingText) return;
      ctx.fillStyle = '#000000'; ctx.font = '16px sans-serif';
      var tw = ctx.measureText(missingText).width;
      ctx.fillStyle = 'rgba(255,255,255,0.85)'; ctx.fillRect(6, m.top + 6, tw + 12, 26);
      ctx.fillStyle = '#000000'; ctx.fillText(missingText, 12, m.top + 25);
      return;
    }
    /* legend on a white panel so it stays readable over filled areas */
    var fs = Math.max(11, Math.round(m.w / 70)), lw = 0;
    ctx.font = fs + 'px sans-serif';
    items.forEach(function (it) { lw = Math.max(lw, ctx.measureText(it.label).width); });
    ctx.fillStyle = 'rgba(255,255,255,0.85)';
    ctx.fillRect(6, m.top + 6, lw + fs * 1.4 + 20, items.length * (fs + 6) + 8);
    WX.legend(m, items, 10, 10);
  }

  /* ---------- filled risk areas (SPC convective outlooks, WPC excessive rainfall outlooks) ----------
     SPC categorical fill colors, from the fill property in SPC's outlook GeoJSON/shapefile attributes:
       spc.noaa.gov/products/outlook/dayNotlk_cat.lyr.geojson, and the archived
       spc.noaa.gov/products/outlook/archive/YYYY/day1otlk_YYYYMMDD_1200-shp.zip (day1otlk_cat.lyr.dbf).
     WPC ERO fill colors, read from the pixels of WPC's own ERO images (wpc.ncep.noaa.gov/qpf/94ewbg.gif
       and archived wpc.ncep.noaa.gov/archives/ero/, e.g. 94e_2024092701.gif for High).
     Areas are drawn lowest category first, so higher categories end on top. */
  var SPC_FILL = {
    TSTM: { fill: '#C1E9C1', rank: 1, label: 'TSTM: General Thunderstorms' },
    MRGL: { fill: '#66A366', rank: 2, label: 'MRGL: Marginal' },
    SLGT: { fill: '#FFE066', rank: 3, label: 'SLGT: Slight' },
    ENH:  { fill: '#FFA366', rank: 4, label: 'ENH: Enhanced' },
    MDT:  { fill: '#E06666', rank: 5, label: 'MDT: Moderate' },
    HIGH: { fill: '#EE99EE', rank: 6, label: 'HIGH: High' }
  };
  var ERO_FILL = {
    MRGL: { fill: '#80E680', rank: 1, label: 'MRGL: At Least 5%' },
    SLGT: { fill: '#F7F780', rank: 2, label: 'SLGT: At Least 15%' },
    MDT:  { fill: '#FF8080', rank: 3, label: 'MDT: At Least 40%' },
    HIGH: { fill: '#FF80FF', rank: 4, label: 'HIGH: At Least 70%' }
  };
  function eroKey(outlook) {
    var o = (outlook || '').toUpperCase();
    if (o.indexOf('HIGH') === 0) return 'HIGH';
    if (o.indexOf('MODERATE') === 0) return 'MDT';
    if (o.indexOf('SLIGHT') === 0) return 'SLGT';
    if (o.indexOf('MARGINAL') === 0) return 'MRGL';
    return null;
  }

  function drawFilled(canvas, spec, fc, styleOf, label, sub, missingText) {
    var view = spec.region === 'conus' ? 'conus' : (spec.region === 'local' ? 'local' : 'ne');
    var m = WX.setupCanvas(canvas, view, view === 'conus' ? 1200 : 1000, 44);
    var ctx = m.ctx;
    filledBase(m);
    var areas = [], seen = {};
    (fc.features || []).forEach(function (f) {
      var st = styleOf(f.properties);
      if (!st) return;
      seen[st.rank] = st;
      areas.push({ geom: f.geometry, st: st });
    });
    areas.sort(function (a, b) { return a.st.rank - b.st.rank; });
    ctx.save(); ctx.beginPath(); ctx.rect(0, m.top, m.w, m.h); ctx.clip();
    areas.forEach(function (a) { WX.pathGeometry(m, a.geom); ctx.fillStyle = a.st.fill; ctx.fill('evenodd'); });
    ctx.restore();
    filledLines(m);
    WX.title(m, label + ' (' + VIEW_NAMES[view] + ')', sub, '#000000', '#ffffff');
    var items = Object.keys(seen).map(Number).sort(function (a, b) { return a - b; }).map(function (k) {
      return { color: seen[k].fill, label: seen[k].label, textColor: '#000000' };
    });
    filledLegend(m, items, missingText);
  }

  WX.drawSPC = function (canvas, spec) {
    var day = spec.day;
    var url = 'https://www.spc.noaa.gov/products/outlook/day' + day + 'otlk_cat.lyr.geojson';
    return WX.fetchJSON(url).then(function (fc) {
      var f0 = fc.features && fc.features[0];
      var sub = f0 ? 'Issued ' + f0.properties.ISSUE_ISO + ', valid ' + f0.properties.VALID_ISO + ' to ' + f0.properties.EXPIRE_ISO : '';
    drawFilled(canvas, spec, fc, function (p) { return SPC_FILL[p.LABEL] || null; },
        'SPC Day ' + day + ' Convective Outlook', sub, 'No thunder or severe risk areas in this outlook.');
    });
  };

  /* WPC ERO data: live through php/ero.php (cached server-side copy of WPC's GeoJSON);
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
      var sub = (res.live ? '' : 'Snapshot saved ' + ((window.WX_ERO && window.WX_ERO.saved) || '') + (f0 && f0.properties.ISSUE_TIME ? '. ' : '')) +
        (f0 && f0.properties.ISSUE_TIME ? 'Issued ' + f0.properties.ISSUE_TIME + ', valid ' + f0.properties.VALID_TIME : '');
    drawFilled(canvas, spec, fc, function (p) { var k = eroKey(p.OUTLOOK); return k ? ERO_FILL[k] : null; },
        'WPC Day ' + spec.day + ' Excessive Rainfall Outlook', sub, 'No excessive rainfall areas in this outlook.');
    });
  };

  /* ---------- WPC Winter Storm Severity Index and experimental Winter Storm Outlook (filled) ----------
     Data through php/wssi.php and php/winteroutlook.php (cached server-side copies of the NOAA map services);
     if PHP is not available, the saved snapshots in data/wssi_dayN.json and data/wso_<snow|ice>_dayN.json.
     WSO: if the polygon issue_time is older than WPC's last update (php/wsoimg.php?status=1), WPC's current
     PNG overlay is drawn instead (php/wsoimg.php), until the polygon service catches up.
     Colors from the map service renderers (drawingInfo.renderer.uniqueValueInfos):
       WSSI overall impacts: mapservices.weather.noaa.gov/vector/rest/services/outlooks/wpc_wssi/MapServer/1
       WSO: mapservices.weather.noaa.gov/experimental/rest/services/wpc_winter_storm_outlook/MapServer/1 */
  var WSSI_FILL = {
    'WINTER WEATHER AREA': { fill: '#D2DFE7', rank: 1, label: 'Winter Weather Area' },
    'MINOR':    { fill: '#FAF5A3', rank: 2, label: 'Minor Impacts' },
    'MODERATE': { fill: '#F7962F', rank: 3, label: 'Moderate Impacts' },
    'MAJOR':    { fill: '#E61F26', rank: 4, label: 'Major Impacts' },
    'EXTREME':  { fill: '#7853A1', rank: 5, label: 'Extreme Impacts' }
  };
  var WSO_FILL = {
    10: { fill: '#04BCCA', rank: 1, label: '10-30%' },
    30: { fill: '#F7FF03', rank: 2, label: '30-50%' },
    50: { fill: '#FF0000', rank: 3, label: '50-80%' },
    80: { fill: '#990099', rank: 4, label: '>80%' }
  };
  function wsoStyle(outlook) {
    var m = /^\s*(10|30|50|80)%/.exec(outlook || '');
    return m ? WSO_FILL[m[1]] : null; /* "<10%" and low single percentages are not colored */
  }
  var winterData = {};
  function getWinterData(live, snap) {
    if (!winterData[live]) {
      winterData[live] = fetch(live, { cache: 'no-store' }).then(function (r) {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        if (WX.isStale(r)) WX.whenFresh(live, function (fc) {
          if (!fc || !fc.features) return;
          winterData[live] = Promise.resolve({ fc: fc, live: true });
          WX.redrawDrawn();
        });
        return r.json();
      }).then(function (fc) {
        if (!fc || !fc.features) throw new Error('bad data');
        return { fc: fc, live: true };
      }).catch(function () {
        return fetch(snap).then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
          .then(function (fc) { return { fc: fc, live: false }; });
      });
    }
    return winterData[live];
  }

  WX.drawWSSI = function (canvas, spec) {
    var day = spec.day;
    return getWinterData('php/wssi.php?day=' + day, 'data/wssi_day' + day + '.json').then(function (res) {
      var f0 = res.fc.features && res.fc.features[0], p = f0 ? f0.properties : {};
      var sub = (res.live ? '' : 'Saved snapshot. ') + (p.issue_time ? 'Issued ' + p.issue_time : '') +
        (p.start_time ? ', valid ' + p.start_time + ' to ' + p.end_time : '');
      drawFilled(canvas, spec, res.fc, function (q) { return WSSI_FILL[String(q.impact || '').toUpperCase()] || null; },
        'WPC Day ' + day + ' Winter Storm Severity Index, overall impacts', sub, 'No winter storm impacts in this outlook.');
    });
  };

  function wsoPolygons(canvas, spec, res) {
    var day = spec.day, type = spec.ptype === 'ice' ? 'ice' : 'snow';
    var f0 = res.fc.features && res.fc.features[0], p = f0 ? f0.properties : {};
    var sub = (res.live ? '' : 'Saved snapshot. ') + (p.issue_time ? 'Issued ' + p.issue_time : '') +
      (p.valid_time ? ', 24 hours ending ' + p.valid_time : '');
    drawFilled(canvas, spec, res.fc, function (q) { return wsoStyle(q.outlook); },
      'WPC Day ' + day + ' Winter Storm Outlook, ' + (type === 'ice' ? 'freezing rain' : 'snow'), sub, 'No areas of 10% or more in this outlook.');
  }

  /* Image fallback: WPC's current PNG overlay, recolored and redrawn on the site's projection by
     php/wsoimg.php for this view, drawn under the site's outlines in the same style as the polygons. */
  function wsoImage(canvas, spec, info) {
    var day = spec.day, type = spec.ptype === 'ice' ? 'ice' : 'snow';
    var view = spec.region === 'conus' ? 'conus' : (spec.region === 'local' ? 'local' : 'ne');
    return new Promise(function (resolve, reject) {
      var img = new Image();
      img.onload = function () { resolve(img); };
      img.onerror = function () { reject(new Error('WSO image not available')); };
      var wsoUrl = 'php/wsoimg.php?type=' + type + '&day=' + day + '&view=' + view;
      if (!WX.sitePhp(wsoUrl)) { img.src = wsoUrl; return; }
      /* Read through fetch so the X-WX-Cache header can be checked; if an older saved copy was served,
         the card is drawn again once the refreshed copy is served. */
      fetch(wsoUrl, { cache: 'no-store' }).then(function (r) {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        var stale = WX.isStale(r);
        return r.blob().then(function (b) {
          img.src = URL.createObjectURL(b);
          if (stale) WX.whenImageFresh(wsoUrl, function () { if (canvas.isConnected) WX.redrawDrawn(); });
        });
      }).catch(function () { img.src = wsoUrl; });
    }).then(function (img) {
      var m = WX.setupCanvas(canvas, view, view === 'conus' ? 1200 : 1000, 44);
      var ctx = m.ctx;
      filledBase(m);
      ctx.save(); ctx.beginPath(); ctx.rect(0, m.top, m.w, m.h); ctx.clip();
      ctx.imageSmoothingEnabled = false;
      ctx.drawImage(img, 0, m.top, m.w, m.h);
      ctx.restore();
      filledLines(m);
      var sub = (info.issue_time ? 'Issued ' + info.issue_time : '') +
        (info.valid_time ? ', 24 hours ending ' + info.valid_time : '');
      WX.title(m, 'WPC Day ' + day + ' Winter Storm Outlook, ' + (type === 'ice' ? 'freezing rain' : 'snow') + ' (' + VIEW_NAMES[view] + ')',
        sub, '#000000', '#ffffff');
      var items = (info.cats || []).filter(function (c) { return WSO_FILL[c]; }).map(function (c) {
        return { color: WSO_FILL[c].fill, label: WSO_FILL[c].label, textColor: '#000000' };
      });
      filledLegend(m, items, 'No areas of 10% or more in this outlook.');
    });
  }

  /* "0845Z Tue Dec 22 2026" -> milliseconds UTC, or null */
  function wsoTime(s) {
    var M = { jan: 0, feb: 1, mar: 2, apr: 3, may: 4, jun: 5, jul: 6, aug: 7, sep: 8, oct: 9, nov: 10, dec: 11 };
    var m = /(\d{2})(\d{2})Z\s+\w{3}\s+(\w{3})\s+(\d{1,2})\s+(\d{4})/.exec(s || '');
    if (!m || M[m[3].toLowerCase()] === undefined) return null;
    return Date.UTC(+m[5], M[m[3].toLowerCase()], +m[4], +m[1], +m[2]);
  }
  var wsoInfo = {};
  function getWSOInfo(type, day) {
    var k = type + day;
    if (!wsoInfo[k]) {
      wsoInfo[k] = fetch('php/wsoimg.php?type=' + type + '&day=' + day + '&status=1', { cache: 'no-store' }).then(function (r) {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.json();
      }).then(function (j) {
        if (!j || !j.issue_time) throw new Error('bad status');
        return j;
      }).catch(function () { return null; });
    }
    return wsoInfo[k];
  }

  /* Polygons when their issue time is current; WPC's PNG when the polygon issue time is older than
     WPC's last update or the polygons are not available. Saved snapshot only if neither works. */
  WX.drawWSO = function (canvas, spec) {
    var day = spec.day, type = spec.ptype === 'ice' ? 'ice' : 'snow';
    var poly = getWinterData('php/winteroutlook.php?type=' + type + '&day=' + day, 'data/wso_' + type + '_day' + day + '.json')
      .then(function (res) { return res; }, function () { return null; });
    return Promise.all([poly, getWSOInfo(type, day)]).then(function (a) {
      var res = a[0], info = a[1];
      var live = res && res.live;
      var f0 = live && res.fc.features && res.fc.features[0];
      var pt = f0 ? wsoTime(f0.properties.issue_time) : null;
      var it = info ? wsoTime(info.issue_time) : null;
      var useImage = info && (!live || pt === null || (it !== null && pt < it));
      if (useImage) {
        return wsoImage(canvas, spec, info).catch(function (e) {
          if (res) return wsoPolygons(canvas, spec, res);
          throw e;
        });
      }
      if (res) return wsoPolygons(canvas, spec, res);
      throw new Error('WPC Winter Storm Outlook data not available');
    });
  };

  /* ---------- WPC Day 4-7 Winter Weather Outlook (filled) ----------
     Data through php/winterd47.php (WPC's filled-area KMZ files, converted to GeoJSON with holes).
     Probability bins 10-30, 30-50, 50-70, 70-90 and 90% or more, filled in a blue to green to red scale
     anchored on the old WPC colors (blue at 10%, green at 50-70%, red at 90% or more). */
  var D47_FILL = {
    10: { fill: '#0000FF', rank: 1, label: '10-30%' },
    30: { fill: '#00A0DC', rank: 2, label: '30-50%' },
    50: { fill: '#008B00', rank: 3, label: '50-70%' },
    70: { fill: '#FFA000', rank: 4, label: '70-90%' },
    90: { fill: '#FF0000', rank: 5, label: '90% or more' }
  };
  var d47Data = {};
  WX.drawD47 = function (canvas, spec) {
    var day = spec.day;
    if (!d47Data[day]) {
      var d47url = 'php/winterd47.php?day=' + day;
      d47Data[day] = fetch(d47url, { cache: 'no-store' }).then(function (r) {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        if (WX.isStale(r)) WX.whenFresh(d47url, function (fc) {
          if (!fc || !fc.features) return;
          d47Data[day] = Promise.resolve(fc);
          var srcEl = document.getElementById('d47-src');
          if (srcEl) { delete srcEl.dataset.updated; if (srcEl._wxUpdated) srcEl._wxUpdated.nodeValue = ''; }
          WX.redrawDrawn();
        });
        return r.json();
      }).then(function (fc) {
        if (!fc || !fc.features) throw new Error('bad data');
        return fc;
      });
      d47Data[day].catch(function () { delete d47Data[day]; });
    }
    return d47Data[day].then(function (fc) {
      var view = spec.region === 'conus' ? 'conus' : (spec.region === 'local' ? 'local' : 'ne');
      var m = WX.setupCanvas(canvas, view, view === 'conus' ? 1200 : 1000, 44);
      var ctx = m.ctx;
      filledBase(m);
      var areas = [];
      fc.features.forEach(function (f) {
        var st = D47_FILL[f.properties.prob];
        if (st) areas.push({ geom: f.geometry, st: st });
      });
      areas.sort(function (a, b) { return a.st.rank - b.st.rank; });
      ctx.save(); ctx.beginPath(); ctx.rect(0, m.top, m.w, m.h); ctx.clip();
      areas.forEach(function (a) { WX.pathGeometry(m, a.geom); ctx.fillStyle = a.st.fill; ctx.fill('evenodd'); });
      ctx.restore();
      filledLines(m);
      var srcEl = document.getElementById('d47-src');
      if (srcEl && fc.updated && !srcEl.dataset.updated) {
        srcEl.dataset.updated = '1';
        if (!srcEl._wxUpdated) { srcEl._wxUpdated = document.createTextNode(''); srcEl.appendChild(srcEl._wxUpdated); }
        srcEl._wxUpdated.nodeValue = ' Updated ' + fc.updated + '.';
      }
      var sub = (fc.updated ? 'Updated ' + fc.updated : '') +
        (fc.valid_start ? (fc.updated ? ', ' : '') + 'valid 12Z ' + d47Date(fc.valid_start) + ' to 12Z ' + d47Date(fc.valid_end) : '');
      WX.title(m, 'WPC Day ' + day + ' Winter Weather Outlook' + ' (' + VIEW_NAMES[view] + ')',
        sub, '#000000', '#ffffff');
      var items = [10, 30, 50, 70, 90].map(function (k) {
        return { color: D47_FILL[k].fill, label: D47_FILL[k].label, textColor: '#000000' };
      });
      filledLegend(m, items, '');
    });
  };
  /* "2026-12-28" -> "Dec 28" */
  function d47Date(s) {
    var m = /^(\d{4})-(\d\d)-(\d\d)$/.exec(s || '');
    if (!m) return s || '';
    return ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][+m[2] - 1] + ' ' + (+m[3]);
  }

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
