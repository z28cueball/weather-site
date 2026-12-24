/* Power outages in New Hampshire and Vermont: static county map and town table, drawn in the browser
   from php/outages.php (refresh-on-load, 15 minute cache). If PHP is not available, the saved copy in
   data/outages.js is used and marked as a saved copy. */
(function () {
  'use strict';
  var WX = window.WX;

  /* NH and VT with a little margin. */
  WX.VIEWS.nhvt = { bbox: [-73.75, 42.55, -70.45, 45.45], counties: true };

  var LEVELS = [
    { color: '#ffffff', label: 'No outages reported' },
    { color: '#fff2a8', label: '1 to 10 customers out' },
    { color: '#ffc04d', label: '11 to 100' },
    { color: '#f07c2e', label: '101 to 1,000' },
    { color: '#c8281e', label: 'Over 1,000' }
  ];
  var MASKED_ONLY = '#fff2a8';
  var HOME = { '33019': true, '50027': true }; /* Sullivan NH, Windsor VT */

  function levelColor(c) {
    if (c.out > 1000) return '#c8281e';
    if (c.out > 100) return '#f07c2e';
    if (c.out > 10) return '#ffc04d';
    if (c.out > 0) return '#fff2a8';
    if (c.maskedTowns > 0) return MASKED_ONLY;
    return '#ffffff';
  }

  function fmtTime(iso) {
    if (!iso) return '';
    var d = new Date(iso);
    return isNaN(d) ? iso : d.toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
  }

  var dataPromise = null;
  function getOutages() {
    if (!dataPromise) {
      dataPromise = fetch('php/outages.php', { cache: 'no-store' }).then(function (r) {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.json();
      }).then(function (d) {
        if (!d || !d.counties) throw new Error('bad data');
        return { d: d, live: true };
      }).catch(function () {
        if (!window.WX_OUTAGES_SNAPSHOT) throw new Error('Power outage data not available.');
        return { d: window.WX_OUTAGES_SNAPSHOT, live: false };
      });
    }
    return dataPromise;
  }

  function drawOutageMap(canvas, res) {
    var d = res.d;
    var m = WX.setupCanvas(canvas, 'nhvt', 800, 44);
    var ctx = m.ctx;
    ctx.fillStyle = '#ffffff'; ctx.fillRect(0, 0, m.w, m.h + m.top);
    var byFips = {};
    d.counties.forEach(function (c) { byFips[c.fips] = c; });
    var feats = window.WX_COUNTIES ? WX_COUNTIES.features : [];
    ctx.save(); ctx.beginPath(); ctx.rect(0, m.top, m.w, m.h); ctx.clip();
    feats.forEach(function (f) {
      var c = byFips[f.properties.id];
      if (!c) return;
      WX.pathGeometry(m, f.geometry);
      ctx.fillStyle = levelColor(c);
      ctx.fill('evenodd');
    });
    ctx.restore();
    WX.drawBoundaries(m, { counties: true, countyColor: '#888888', stateColor: '#000000', countyWidth: 0.7, stateWidth: 1.6 });
    /* county names, and customers out where there are any; Sullivan and Windsor outlined in blue */
    ctx.save(); ctx.beginPath(); ctx.rect(0, m.top, m.w, m.h); ctx.clip();
    ctx.textAlign = 'center';
    feats.forEach(function (f) {
      var c = byFips[f.properties.id];
      if (!c) return;
      var best = null;
      WX.forEachRing(f.geometry, function (ring) { if (!best || ring.length > best.length) best = ring; });
      if (!best) return;
      var sx = 0, sy = 0;
      best.forEach(function (p) { var q = m.px(p[0], p[1]); sx += q[0]; sy += q[1]; });
      var x = sx / best.length, y = sy / best.length;
      var home = HOME[c.fips];
      if (home) {
        WX.pathGeometry(m, f.geometry);
        ctx.strokeStyle = '#003399'; ctx.lineWidth = 2.5; ctx.stroke();
      }
      var extra = c.out > 0 ? String(c.out) + ' out' : (c.maskedTowns > 0 ? 'under 5 out' : '');
      ctx.fillStyle = (c.out > 100) ? '#ffffff' : '#000000';
      ctx.font = (home ? 'bold ' : '') + '13px sans-serif';
      ctx.fillText(c.name, x, y + (extra ? -2 : 4));
      if (extra) { ctx.font = 'bold 13px sans-serif'; ctx.fillText(extra, x, y + 13); }
    });
    ctx.restore();
    var sub = (res.live ? 'Data checked ' : 'Saved copy from ') + fmtTime(d.generated) +
      '. NH: Eversource and NH Electric Co-op. VT: Vermont Outages (all utilities).';
    WX.title(m, 'Power outages by county, New Hampshire and Vermont', sub, '#000000', '#ffffff');
  }

  var LEGEND_HTML = '<div class="outage-legend">' +
    LEVELS.map(function (l) { return '<span><i style="background:' + l.color + '"></i>' + l.label + '</span>'; }).join('') +
    '<span><i style="background:' + MASKED_ONLY + '"></i>Only towns where Eversource hides the count (under 5)</span>' +
    '<span><i class="home-key"></i>Sullivan NH and Windsor VT</span></div>';

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (ch) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[ch]; }); }

  /* Towns with outages in one county (Sullivan NH 33019 or Windsor VT 50027). A town served by two
     utilities is listed once, with the counts added. Eversource towns with a hidden count show "under 5". */
  function countyTowns(d, fips) {
    var byTown = {}, order = [];
    (d.towns || []).forEach(function (t) {
      if (t.county !== fips) return;
      if (!(t.out > 0) && !t.masked) return;
      var k = t.town.toLowerCase();
      if (!byTown[k]) { byTown[k] = { town: t.town, out: 0, masked: false }; order.push(k); }
      if (t.masked) byTown[k].masked = true; else byTown[k].out += t.out || 0;
    });
    return order.map(function (k) { return byTown[k]; }).sort(function (a, b) { return a.town.localeCompare(b.town); });
  }

  function countyUpdated(d, fips) {
    var src = d.sources || {}, t = [];
    if (fips === '33019') {
      if (src.eversource && src.eversource.updated) t.push(src.eversource.updated);
      if (src.nhec && src.nhec.updated) t.push(src.nhec.updated);
    }
    if (!t.length && d.generated) t.push(d.generated);
    var latest = t.map(function (x) { return new Date(x); }).filter(function (x) { return !isNaN(x); })
      .sort(function (a, b) { return b - a; })[0];
    return latest ? fmtTime(latest.toISOString()) : '';
  }

  function countyHTML(res, fips) {
    var d = res.d, h = '';
    var src = d.sources || {};
    var keys = fips === '33019' ? ['eversource', 'nhec'] : ['vtoutages'];
    var failed = keys.filter(function (k) { return src[k] && !src[k].ok; }).map(function (k) { return src[k].name; });
    if (!res.live) h += '<p class="small"><b>Saved copy:</b> the outage data could not be loaded, so a saved copy is shown.</p>';
    if (failed.length) h += '<p class="small"><b>Not updated:</b> ' + esc(failed.join(', ')) + ' could not be read.</p>';
    var towns = countyTowns(d, fips);
    if (!towns.length) h += '<p>No outages reported</p>';
    else {
      h += '<table class="plain outage-towns"><tr><th>Town</th><th>Customers out</th></tr>';
      towns.forEach(function (t) {
        var v = t.out > 0 ? String(t.out) + (t.masked ? ' + under 5' : '') : 'under 5';
        h += '<tr><td>' + esc(t.town) + '</td><td>' + esc(v) + '</td></tr>';
      });
      h += '</table>';
    }
    var when = countyUpdated(d, fips);
    var credit = fips === '33019' ? 'Eversource, NH Electric Co-op' : 'Vermont Outages';
    h += '<p class="small">' + (when ? 'Updated ' + esc(when) + '. ' : '') + 'Source: ' + credit + '.' +
      (fips === '33019' ? ' Eversource hides counts under 5.' : '') + '</p>';
    return h;
  }

  WX.showOutages = function (mapEl, countyEls) {
    getOutages().then(function (res) {
      WX.fillGrid(mapEl, [{ title: 'Power outages by county, NH and VT', draw: function (canvas) { drawOutageMap(canvas, res); } }]);
      mapEl.insertAdjacentHTML('beforeend', LEGEND_HTML);
      Object.keys(countyEls).forEach(function (fips) { countyEls[fips].innerHTML = countyHTML(res, fips); });
    }).catch(function (e) {
      Object.keys(countyEls).forEach(function (fips) { countyEls[fips].textContent = 'Power outage data not available: ' + e.message; });
    });
  };
})();
