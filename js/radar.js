/* Local radar cards: NEXRAD super-resolution base reflectivity (Level III product N0B, 0.25 km x 0.5 deg)
   from the Iowa Environmental Mesonet, drawn over the site's own plain basemap (light land, county and state lines).
   Latest scan:  https://mesonet.agron.iastate.edu/data/gis/images/4326/ridge/<SITE>/N0B_0.png  (transparent PNG, lat/lon grid)
   Past scans:   https://iem.weather.im/archive/data/YYYY/MM/DD/GIS/ridge/<SITE>/N0B/<SITE>_N0B_YYYYMMDDHHMM.png
                 (mesonet.agron.iastate.edu/archive/... redirects there with a 302 that has no CORS header,
                 so cross-origin image loads from the redirecting address fail)
   Scan list:    https://mesonet.agron.iastate.edu/json/radar.py?operation=list&radar=<SITE>&product=N0B&start=...&end=...
   The PNGs are on a latitude/longitude grid, so the map is drawn in latitude/longitude with longitude scaled by
   cos(middle latitude); the overlay then lines up exactly with a plain drawImage. */
(function () {
  'use strict';
  var WX = window.WX;
  var IEM = 'https://mesonet.agron.iastate.edu';
  var IEM_ARCHIVE = 'https://iem.weather.im'; /* serves the archived scans directly, with CORS */
  /* Image corners from the IEM world files (EPSG:4326): pixel size, upper-left pixel center. 1000 x 1000 px. */
  var SITES = {
    ENX: { name: 'Albany KENX', px: 0.011264, lon0: -79.696094, lat0: 48.218094 },
    CXX: { name: 'Burlington KCXX', px: 0.011626, lon0: -78.979018, lat0: 50.324018 },
    GYX: { name: 'Gray KGYX', px: 0.011506, lon0: -76.008783, lat0: 49.643783 }
  };
  WX.RADAR_SITES = SITES;

  function extent(s) {
    var half = s.px / 2;
    return { west: s.lon0 - half, north: s.lat0 + half, east: s.lon0 - half + 1000 * s.px, south: s.lat0 + half - 1000 * s.px };
  }

  function loadImage(url) {
    return new Promise(function (resolve, reject) {
      var im = new Image();
      im.crossOrigin = 'anonymous';
      im.onload = function () { resolve(im); };
      im.onerror = function () { reject(new Error('radar image did not load')); };
      im.src = url + (url.indexOf('?') >= 0 ? '&' : '?') + 't=' + Math.floor(Date.now() / 60000);
    });
  }

  function setup(canvas, s, titleH) {
    var e = extent(s);
    var midLat = (e.north + e.south) / 2, kx = Math.cos(midLat * Math.PI / 180);
    var w = 900, h = Math.round(w * (e.north - e.south) / ((e.east - e.west) * kx));
    canvas.width = w; canvas.height = h + titleH;
    canvas.style.width = '100%';
    var ctx = canvas.getContext('2d');
    var sc = w / ((e.east - e.west) * kx);
    return {
      ctx: ctx, w: w, h: h, top: titleH, counties: true, ext: e,
      px: function (lon, lat) { return [(lon - e.west) * kx * sc, titleH + (e.north - lat) * sc]; }
    };
  }

  function base(m) {
    var ctx = m.ctx;
    ctx.fillStyle = '#d6e6f2'; ctx.fillRect(0, m.top, m.w, m.h);          /* water */
    ctx.save(); ctx.beginPath(); ctx.rect(0, m.top, m.w, m.h); ctx.clip();
    (window.WX_STATES ? WX_STATES.features : []).forEach(function (f) { WX.pathGeometry(m, f.geometry); ctx.fillStyle = '#f4f4f0'; ctx.fill('evenodd'); });
    ctx.restore();
  }

  function boundaries(m) {
    WX.drawBoundaries(m, { counties: true, countyColor: '#b4b4b4', stateColor: '#505050', countyWidth: 0.7, stateWidth: 1.6 });
  }

  function title(m, s, when, loopText) {
    var ctx = m.ctx;
    ctx.fillStyle = '#ffffff'; ctx.fillRect(0, 0, m.w, m.top);
    ctx.fillStyle = '#000000';
    ctx.font = 'bold ' + Math.round(m.top * 0.42) + 'px sans-serif';
    ctx.fillText(s.name + ' super-resolution base reflectivity (N0B)' + (loopText || ''), 8, m.top * 0.45);
    ctx.font = Math.round(m.top * 0.3) + 'px sans-serif';
    ctx.fillText((when ? 'Scan ' + when + '. ' : '') + 'Radar data: NWS NEXRAD via Iowa Environmental Mesonet.', 8, m.top * 0.85);
  }

  function fmtScan(iso) {
    if (!iso) return '';
    var d = new Date(iso);
    return isNaN(d) ? iso : d.toLocaleString([], { weekday: 'short', hour: 'numeric', minute: '2-digit' });
  }

  function drawFrame(m, s, im, when, loopText) {
    base(m);
    if (im) { m.ctx.save(); m.ctx.beginPath(); m.ctx.rect(0, m.top, m.w, m.h); m.ctx.clip(); m.ctx.drawImage(im, 0, m.top, m.w, m.h); m.ctx.restore(); }
    boundaries(m);
    title(m, s, when, loopText);
  }

  /* Current (static) image. */
  WX.drawRadarNow = function (canvas, spec) {
    var s = SITES[spec.site];
    var m = setup(canvas, s, 44);
    return Promise.all([
      loadImage(IEM + '/data/gis/images/4326/ridge/' + spec.site + '/N0B_0.png'),
      fetch(IEM + '/data/gis/images/4326/ridge/' + spec.site + '/N0B_0.json').then(function (r) { return r.json(); }).catch(function () { return null; })
    ]).then(function (r) {
      drawFrame(m, s, r[0], r[1] && r[1].meta ? fmtScan(r[1].meta.valid) : '');
    });
  };

  function stamp(ts) { return ts.replace(/[-:TZ]/g, '').slice(0, 12); }  /* 2026-12-24T04:37Z -> 202612240437 */
  function frameUrl(site, ts) {
    var d = stamp(ts);
    return IEM_ARCHIVE + '/archive/data/' + d.slice(0, 4) + '/' + d.slice(4, 6) + '/' + d.slice(6, 8) + '/GIS/ridge/' + site + '/N0B/' + site + '_N0B_' + d + '.png';
  }

  /* Loop: the last hour of scans (about 12 frames), played in the browser. */
  WX.drawRadarLoop = function (canvas, spec) {
    var s = SITES[spec.site];
    var m = setup(canvas, s, 44);
    if (canvas._wxLoop) { clearInterval(canvas._wxLoop); canvas._wxLoop = null; }
    var end = new Date(), start = new Date(end.getTime() - 65 * 60000);
    function iso(d) { return d.toISOString().slice(0, 16) + 'Z'; }
    var url = IEM + '/json/radar.py?operation=list&radar=' + spec.site + '&product=N0B&start=' + iso(start) + '&end=' + iso(end);
    return fetch(url).then(function (r) { return r.json(); }).then(function (d) {
      var scans = (d.scans || []).map(function (x) { return x.ts; }).sort();
      if (!scans.length) throw new Error('no recent radar scans listed');
      return Promise.all(scans.map(function (ts) { return loadImage(frameUrl(spec.site, ts)).then(function (im) { return { im: im, ts: ts }; }, function () { return null; }); }));
    }).then(function (frames) {
      frames = frames.filter(function (f) { return f; });
      if (!frames.length) throw new Error('radar loop frames did not load');
      var i = 0;
      function paint() {
        var f = frames[i];
        drawFrame(m, s, f.im, fmtScan(f.ts), '  loop ' + (i + 1) + '/' + frames.length);
      }
      paint();
      canvas._wxLoop = setInterval(function () {
        if (!canvas.isConnected) { clearInterval(canvas._wxLoop); canvas._wxLoop = null; return; }
        i = (i + 1) % frames.length;
        /* pause a little on the newest frame */
        paint();
      }, 500);
    });
  };

  /* Card specs for the Now page and Overview. */
  WX.radarCards = function (view) {
    function nws(title, name) {
      return { title: title, src: 'https://radar.weather.gov/ridge/standard/' + name + '_0.gif', refresh: 300, choiceKey: name,
        choices: [{ label: 'Current', src: 'https://radar.weather.gov/ridge/standard/' + name + '_0.gif' },
                  { label: 'Loop', src: 'https://radar.weather.gov/ridge/standard/' + name + '_loop.gif' }] };
    }
    if (view === 'conus') return [nws('CONUS radar (NWS)', 'CONUS')];
    if (view === 'ne') return [nws('Northeast radar (NWS)', 'NORTHEAST')];
    return ['ENX', 'CXX', 'GYX'].map(function (site) {
      return { title: SITES[site].name + ' super-resolution base reflectivity (Iowa Environmental Mesonet)', draw: WX.drawRadarNow, site: site, refresh: 300, choiceKey: site,
        choices: [{ label: 'Current', draw: WX.drawRadarNow }, { label: 'Loop', draw: WX.drawRadarLoop }] };
    });
  };
})();
