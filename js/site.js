/* Shared helpers for the weather site mockup. Plain client-side JS, no libraries. */
(function () {
  'use strict';
  var WX = window.WX = window.WX || {};

  /* ---------- overlay viewer (click thumbnail to expand; X or Esc closes) ---------- */
  var overlay, overlayBody, overlayTitle, lastFocus;
  function ensureOverlay() {
    if (overlay) return;
    overlay = document.createElement('div');
    overlay.className = 'overlay';
    overlay.hidden = true;
    overlay.innerHTML = '<div class="overlay-bar"><span class="overlay-title"></span>' +
      '<button type="button" class="overlay-close" aria-label="Close">X</button></div>' +
      '<div class="overlay-body"></div>';
    document.body.appendChild(overlay);
    overlayBody = overlay.querySelector('.overlay-body');
    overlayTitle = overlay.querySelector('.overlay-title');
    overlay.querySelector('.overlay-close').addEventListener('click', closeOverlay);
    overlay.addEventListener('click', function (e) { if (e.target === overlay || e.target === overlayBody) closeOverlay(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !overlay.hidden) closeOverlay(); });
  }
  function openOverlay(node, title) {
    ensureOverlay();
    lastFocus = document.activeElement;
    overlayTitle.textContent = title || '';
    overlayBody.innerHTML = '';
    overlayBody.appendChild(node);
    overlay.hidden = false;
    document.body.classList.add('overlay-open');
    overlay.querySelector('.overlay-close').focus();
  }
  function closeOverlay() {
    if (!overlay || overlay.hidden) return;
    overlay.hidden = true;
    overlayBody.innerHTML = '';
    document.body.classList.remove('overlay-open');
    if (lastFocus && lastFocus.focus) lastFocus.focus();
  }
  WX.openOverlay = openOverlay;
  WX.closeOverlay = closeOverlay;

  function bust(url) { return url + (url.indexOf('?') >= 0 ? '&' : '?') + 't=' + Date.now(); }
  WX.bust = bust;

  /* Site PHP files (php/...) send an older saved copy right away when it is more than 30 minutes old
     (X-WX-Cache: stale-refreshing) and refresh it after sending. When a response was such a copy,
     ask again every few seconds until the refreshed copy is served, then call onFresh with that response.
     Gives up after about three minutes; the older copy then stays until the page is loaded again. */
  var STALE_DELAYS = [3000, 4000, 6000, 8000, 10000, 15000, 20000, 30000, 30000, 30000];
  function sitePhp(u) { return typeof u === 'string' && u.indexOf('php/') === 0 && window.location.protocol !== 'file:' && !!window.fetch; }
  function staleLater(attempt, fn) {
    if (attempt >= STALE_DELAYS.length) return null;
    return setTimeout(fn, STALE_DELAYS[attempt]);
  }
  WX.sitePhp = sitePhp;
  WX.staleLater = staleLater;
  WX.isStale = function (r) { return r.headers.get('X-WX-Cache') === 'stale-refreshing'; };
  var watching = {};
  function whenFresh(url, onFresh, asJSON) {
    /* One watch per address: a redraw that gets an older copy again does not start a second watch. */
    if (watching[url]) { watching[url].push(onFresh); return; }
    watching[url] = [onFresh];
    function finish(arg) {
      var fns = watching[url] || [];
      delete watching[url];
      fns.forEach(function (fn) { fn(arg); });
    }
    function again(attempt) {
      if (attempt >= STALE_DELAYS.length) { delete watching[url]; return; }
      staleLater(attempt, function () {
        fetch(url, { cache: 'no-store' }).then(function (r) {
          if (!r.ok) throw new Error('HTTP ' + r.status);
          if (WX.isStale(r)) { again(attempt + 1); return null; }
          if (!asJSON) { finish(r); return null; }
          return r.json().then(function (j) { finish(j); });
        }).catch(function () { again(attempt + 1); });
      });
    }
    again(0);
  }
  /* JSON from a site PHP file: if an older saved copy was served, fetch again until the refreshed copy
     is served, then call onFresh(json). */
  WX.whenFresh = function (url, onFresh) { whenFresh(url, onFresh, true); };
  /* Image from a site PHP file: same, then call onFresh() once the refreshed copy is served. */
  WX.whenImageFresh = function (url, onFresh) { whenFresh(url, onFresh, false); };
  /* Cards drawn on a canvas from site PHP data, redrawn when a refreshed copy has replaced an older one. */
  var drawnCards = [];
  WX.redrawDrawn = function () {
    drawnCards = drawnCards.filter(function (c) { return c.canvas.isConnected; });
    /* The outline WWA map is not drawn from site PHP data and is left as it is. */
    drawnCards.forEach(function (c) { if (c.sp.draw !== WX.drawWWA) Promise.resolve(c.sp.draw(c.canvas, c.sp)).catch(function () {}); });
  };
  WX.trackDrawn = function (canvas, sp) { drawnCards.push({ canvas: canvas, sp: sp }); };

  /* Resolve a thumbnail spec to a URL (async for sources that list their latest frame). */
  function resolveSrc(spec, cb) {
    if (spec.cod) {
      fetch('https://weather.cod.edu/satrad/nexrad/assets/php/get-files.php?parms=' + spec.cod)
        .then(function (r) { return r.json(); })
        .then(function (d) { cb(d.files && d.files.length ? d.files[d.files.length - 1] : null); })
        .catch(function () { cb(null); });
    } else {
      /* PHP maps fall back to the snapshot through img.onerror if the server does not return an image. */
      cb(spec.fallback && spec.src && spec.src.indexOf('php/') === 0 && window.location.protocol === 'file:' ? spec.fallback : spec.src);
    }
  }

  /* ---------- thumbnails ---------- */
  function makeThumb(spec) {
    var fig = document.createElement('figure');
    fig.className = 'thumb' + (spec.placeholder ? ' placeholder' : '');
    var cap = document.createElement('figcaption');
    cap.textContent = spec.title || '';
    var holder = document.createElement('div');
    holder.className = 'thumb-img';
    fig.appendChild(holder);
    fig.appendChild(cap);
    if (spec.note) {
      var n = document.createElement('div');
      n.className = 'thumb-note';
      n.textContent = spec.note;
      fig.appendChild(n);
    }
    if (spec.placeholder) {
      holder.innerHTML = '<div class="ph-label">PLACEHOLDER</div><div class="ph-text"></div>';
      holder.querySelector('.ph-text').textContent = spec.placeholder;
      return fig;
    }
    var img = null, canvas = null, current = spec;
    function fail(msg) {
      holder.innerHTML = '<div class="ph-label">Not available</div><div class="ph-text"></div>';
      holder.querySelector('.ph-text').textContent = msg || 'The image did not load.';
    }
    function clearTimers() {
      (holder._wxTimers || []).forEach(function (t) { clearInterval(t); clearTimeout(t); });
      holder._wxTimers = [];
      if (canvas && canvas._wxLoop) { clearInterval(canvas._wxLoop); canvas._wxLoop = null; }
    }
    function addTimer(t) { (holder._wxTimers = holder._wxTimers || []).push(t); }
    fig._wxStop = clearTimers;
    /* Show one source spec (the card itself, or one of its choices) in the image area. */
    function show(sp) {
      clearTimers();
      current = sp;
      holder.innerHTML = '';
      img = null; canvas = null;
      if (sp.draw) {
        canvas = document.createElement('canvas');
        holder.appendChild(canvas);
        WX.trackDrawn(canvas, sp);
        Promise.resolve(sp.draw(canvas, sp)).catch(function (e) { fail(String(e && e.message || e)); });
        if (sp.refresh) addTimer(setInterval(function () { Promise.resolve(sp.draw(canvas, sp)).catch(function () {}); }, sp.refresh * 1000));
        return;
      }
      img = document.createElement('img');
      img.alt = sp.title || spec.title || '';
      img.loading = 'lazy';
      var myImg = img;
      holder.appendChild(img);
      var loadGen = 0;
      /* Site PHP image: read it with fetch so the X-WX-Cache header can be checked. If an older saved
         copy was served, show it, then fetch again until the refreshed copy is served and show that. */
      function loadPhp(src, gen, attempt) {
        fetch(src, { cache: 'no-store' }).then(function (r) {
          if (myImg !== img || gen !== loadGen) return null;
          if (!r.ok) throw new Error('HTTP ' + r.status);
          var stale = WX.isStale(r);
          var type = r.headers.get('Content-Type') || '';
          return r.blob().then(function (b) {
            if (myImg !== img || gen !== loadGen) return;
            if (type.indexOf('image/') !== 0) throw new Error('not an image');
            myImg.src = URL.createObjectURL(b);
            if (stale) {
              var t = staleLater(attempt, function () { loadPhp(src, gen, attempt + 1); });
              if (t) addTimer(t);
            }
          });
        }).catch(function () {
          if (myImg !== img || gen !== loadGen) return;
          /* First try failed: load it as a normal image, which falls back to the snapshot on error.
             A later try failed: keep the copy already shown. */
          if (attempt === 0) myImg.src = src;
        });
      }
      function load(first) {
        var gen = ++loadGen;
        resolveSrc(sp, function (u) {
          if (myImg !== img || gen !== loadGen) return;
          if (!u) { fail('Could not find the current image address.'); return; }
          if (sp.fallback && window.location.protocol === 'file:') u = sp.fallback;
          myImg.onerror = function () {
            if (sp.fallback && myImg.dataset.fellBack !== '1') { myImg.dataset.fellBack = '1'; myImg.src = sp.fallback; return; }
            fail('The source did not return an image.');
          };
          var src = (sp.nobust && first) ? u : (sp.nobust ? u + (u.indexOf('?') >= 0 ? '&' : '?') + 'r=' + Date.now() : bust(u));
          if (sitePhp(u)) loadPhp(src, gen, 0);
          else myImg.src = src;
        });
      }
      load(true);
      if (sp.refresh) addTimer(setInterval(function () { load(false); }, sp.refresh * 1000));
    }
    /* Choices at the bottom of a card, e.g. radar Current / Loop. The choice is remembered per card key. */
    if (spec.choices && spec.choices.length) {
      var bar = document.createElement('div');
      bar.className = 'thumb-choices region-switch';
      bar.setAttribute('role', 'group');
      var key = 'wxchoice-' + (spec.choiceKey || spec.title || '');
      var pick = 0;
      try { var saved = localStorage.getItem(key); spec.choices.forEach(function (c, i) { if (c.label === saved) pick = i; }); } catch (e) {}
      spec.choices.forEach(function (c, i) {
        var b = document.createElement('button');
        b.type = 'button';
        b.textContent = c.label;
        if (i === pick) b.className = 'on';
        b.setAttribute('aria-pressed', i === pick ? 'true' : 'false');
        function choose(e) {
          if (e) e.stopPropagation();
          Array.prototype.forEach.call(bar.children, function (x) { x.className = ''; x.setAttribute('aria-pressed', 'false'); });
          b.className = 'on'; b.setAttribute('aria-pressed', 'true');
          try { localStorage.setItem(key, c.label); } catch (er) {}
          var sp = {};
          Object.keys(spec).forEach(function (k) { if (k !== 'choices') sp[k] = spec[k]; });
          Object.keys(c).forEach(function (k) { if (k !== 'label') sp[k] = c[k]; });
          if (c.src && !c.draw) { delete sp.draw; }
          show(sp);
        }
        b.addEventListener('click', choose);
        b.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') e.stopPropagation(); });
        bar.appendChild(b);
      });
      fig.appendChild(bar);
      if (pick !== 0) bar.children[pick].click();
      else show(spec);
    } else {
      show(spec);
    }
    fig.tabIndex = 0;
    fig.setAttribute('role', 'button');
    function expand() {
      if (spec.href && !(current && current.href)) { window.open(spec.href, '_blank', 'noopener'); return; }
      if (current && current.href) { window.open(current.href, '_blank', 'noopener'); return; }
      if (canvas) {
        var bigc = document.createElement('img');
        bigc.alt = spec.title || '';
        bigc.src = canvas.toDataURL('image/png');
        openOverlay(bigc, spec.title);
        return;
      }
      if (!img || !img.src) return;
      var big = document.createElement('img');
      big.alt = spec.title || '';
      big.src = img.src;
      openOverlay(big, spec.title);
    }
    fig.addEventListener('click', expand);
    fig.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); expand(); } });
    return fig;
  }
  WX.makeThumb = makeThumb;

  /* Fill a container. rows = [{label, items:[spec,...]}, ...] or items = [spec,...] */
  WX.fillGrid = function (el, rows) {
    Array.prototype.forEach.call(el.querySelectorAll('figure.thumb'), function (f) { if (f._wxStop) f._wxStop(); });
    el.innerHTML = '';
    if (Array.isArray(rows) && rows.length && rows[0].items) {
      rows.forEach(function (r) {
        var row = document.createElement('div');
        row.className = 'day-row';
        if (r.label) {
          var lab = document.createElement('div');
          lab.className = 'day-label';
          lab.textContent = r.label;
          row.appendChild(lab);
        }
        var g = document.createElement('div');
        g.className = 'grid';
        r.items.forEach(function (s) { g.appendChild(makeThumb(s)); });
        row.appendChild(g);
        el.appendChild(row);
      });
    } else {
      var g2 = document.createElement('div');
      g2.className = 'grid';
      rows.forEach(function (s) { g2.appendChild(makeThumb(s)); });
      el.appendChild(g2);
    }
  };

  /* ---------- sitewide map view: Local / Northeast / Nationwide ----------
     One toggle in the header on every page. Saved in localStorage wxview.
     Old saved values are migrated: wxwwazoom (Now map zoom) first, then wxregion (Northeast/Nationwide switch). */
  var VIEW_KEY = 'wxview';
  var VIEW_OPTS = [['local', 'Local'], ['ne', 'Northeast'], ['conus', 'Nationwide']];
  WX.VIEW_NAMES = { local: 'Local', ne: 'Northeast', conus: 'Nationwide' };
  function validView(v) { return v === 'local' || v === 'ne' || v === 'conus'; }
  function loadView() {
    try {
      var v = localStorage.getItem(VIEW_KEY);
      if (!validView(v)) {
        var z = localStorage.getItem('wxwwazoom'), r = localStorage.getItem('wxregion');
        v = validView(z) ? z : ((r === 'ne' || r === 'conus') ? r : 'ne');
        localStorage.setItem(VIEW_KEY, v);
      }
      localStorage.removeItem('wxwwazoom');
      localStorage.removeItem('wxregion');
      return v;
    } catch (e) { return 'ne'; }
  }
  var curView = loadView();
  var viewListeners = [];
  WX.getView = function () { return curView; };
  /* Call fn(view) now and whenever the toggle changes. */
  WX.onView = function (fn) { viewListeners.push(fn); fn(curView); };
  /* For maps that only have some versions, e.g. ['ne', 'conus']: the chosen view if available,
     otherwise the nearest wider one (Local -> Northeast -> Nationwide). */
  WX.viewFor = function (view, available) {
    var order = ['local', 'ne', 'conus'];
    for (var i = order.indexOf(view); i < order.length; i++) if (available.indexOf(order[i]) >= 0) return order[i];
    return available[available.length - 1];
  };
  /* Caption note when a map is shown at a different view than the one chosen. */
  WX.viewNote = function (chosen, shown) {
    return chosen === shown ? '' : ' (' + WX.VIEW_NAMES[shown] + ' view; no ' + WX.VIEW_NAMES[chosen] + ' version)';
  };
  function setView(v) {
    if (v === curView) return;
    curView = v;
    try { localStorage.setItem(VIEW_KEY, v); } catch (e) {}
    paintToggle();
    viewListeners.forEach(function (fn) { fn(curView); });
  }
  var toggleEl = null;
  function paintToggle() {
    if (!toggleEl) return;
    Array.prototype.forEach.call(toggleEl.querySelectorAll('button'), function (x) {
      x.className = x.dataset.view === curView ? 'on' : '';
      x.setAttribute('aria-pressed', x.dataset.view === curView ? 'true' : 'false');
    });
  }
  function buildToggle() {
    var header = document.querySelector('header.top');
    if (!header || toggleEl) return;
    toggleEl = document.createElement('div');
    toggleEl.className = 'region-switch view-toggle';
    toggleEl.setAttribute('role', 'group');
    toggleEl.setAttribute('aria-label', 'Map view');
    var lab = document.createElement('span');
    lab.className = 'view-toggle-label';
    lab.textContent = 'Map view:';
    toggleEl.appendChild(lab);
    VIEW_OPTS.forEach(function (p) {
      var b = document.createElement('button');
      b.type = 'button';
      b.textContent = p[1];
      b.dataset.view = p[0];
      b.addEventListener('click', function () { setView(p[0]); });
      toggleEl.appendChild(b);
    });
    header.appendChild(toggleEl);
    paintToggle();
  }
  buildToggle();
  /* Keep other tabs of the site in step. */
  window.addEventListener('storage', function (e) {
    if (e.key === VIEW_KEY && validView(e.newValue) && e.newValue !== curView) {
      curView = e.newValue;
      paintToggle();
      viewListeners.forEach(function (fn) { fn(curView); });
    }
  });

  /* ---------- text products from the NWS API ---------- */
  WX.loadProduct = function (el, type, office) {
    var gen = (el._wxProdGen = (el._wxProdGen || 0) + 1);
    el.textContent = 'Loading ' + type + ' ' + office + '...';
    WX.fetchJSON('https://api.weather.gov/products/types/' + type + '/locations/' + office)
      .then(function (list) {
        if (el._wxProdGen !== gen) return null;
        var g = list['@graph'] || [];
        if (!g.length) { el.textContent = 'None issued by this office recently.'; return null; }
        return WX.fetchJSON('https://api.weather.gov/products/' + g[0].id);
      })
      .then(function (p) {
        if (!p || el._wxProdGen !== gen) return;
        el.textContent = p.productText || '(empty product)';
      })
      .catch(function () { if (el._wxProdGen === gen) el.textContent = 'Could not load ' + type + ' ' + office + ' from api.weather.gov.'; });
  };

  /* ---------- geometry helpers ---------- */
  function forEachRing(geom, fn) {
    if (!geom) return;
    if (geom.type === 'Polygon') geom.coordinates.forEach(fn);
    else if (geom.type === 'MultiPolygon') geom.coordinates.forEach(function (poly) { poly.forEach(fn); });
    else if (geom.type === 'GeometryCollection') geom.geometries.forEach(function (g) { forEachRing(g, fn); });
  }
  WX.forEachRing = forEachRing;

  function pointInRing(x, y, ring) {
    var inside = false;
    for (var i = 0, j = ring.length - 1; i < ring.length; j = i++) {
      var xi = ring[i][0], yi = ring[i][1], xj = ring[j][0], yj = ring[j][1];
      if (((yi > y) !== (yj > y)) && (x < (xj - xi) * (y - yi) / (yj - yi) + xi)) inside = !inside;
    }
    return inside;
  }
  WX.pointInGeometry = function (lon, lat, geom) {
    if (!geom) return false;
    var polys = geom.type === 'Polygon' ? [geom.coordinates] : geom.type === 'MultiPolygon' ? geom.coordinates : [];
    for (var k = 0; k < polys.length; k++) {
      var p = polys[k];
      if (pointInRing(lon, lat, p[0])) {
        var hole = false;
        for (var h = 1; h < p.length; h++) if (pointInRing(lon, lat, p[h])) hole = true;
        if (!hole) return true;
      }
    }
    return false;
  };

  /* Lambert conformal conic, same parameters as the standard NWS CONUS maps (33N/45N, center 39N 96W). */
  var R = 6378137, D = Math.PI / 180;
  var P1 = 33 * D, P2 = 45 * D, P0 = 39 * D, L0 = -96;
  var N = Math.log(Math.cos(P1) / Math.cos(P2)) / Math.log(Math.tan(Math.PI / 4 + P2 / 2) / Math.tan(Math.PI / 4 + P1 / 2));
  var F = Math.cos(P1) * Math.pow(Math.tan(Math.PI / 4 + P1 / 2), N) / N;
  var RHO0 = R * F / Math.pow(Math.tan(Math.PI / 4 + P0 / 2), N);
  function lcc(lon, lat) {
    var rho = R * F / Math.pow(Math.tan(Math.PI / 4 + lat * D / 2), N);
    var th = N * (lon - L0) * D;
    return [rho * Math.sin(th), RHO0 - rho * Math.cos(th)];
  }
  function lccInv(x, y) {
    var rho = Math.sqrt(x * x + (RHO0 - y) * (RHO0 - y));
    var th = Math.atan2(x, RHO0 - y);
    return [th / N / D + L0, (2 * Math.atan(Math.pow(R * F / rho, 1 / N)) - Math.PI / 2) / D];
  }
  WX.lcc = lcc;
  WX.lccInv = lccInv;

  WX.VIEWS = {
    conus: { bbox: [-125, 24, -66, 50], counties: false },
    ne: { bbox: [-80.8, 40.3, -66.7, 47.6], counties: true }
  };
  /* Local: Vermont and New Hampshire filling the frame. */
  WX.VIEWS.local = { bbox: [-73.85, 42.45, -70.30, 45.60], counties: true };

  /* Set up a canvas for a view; returns {ctx, px(lon,lat), w, h, top} */
  WX.setupCanvas = function (canvas, view, width, titleH) {
    var v = WX.VIEWS[view];
    var b = v.bbox, xs = [], ys = [];
    for (var i = 0; i <= 50; i++) {
      var t = i / 50;
      [[b[0] + (b[2] - b[0]) * t, b[1]], [b[0] + (b[2] - b[0]) * t, b[3]], [b[0], b[1] + (b[3] - b[1]) * t], [b[2], b[1] + (b[3] - b[1]) * t]].forEach(function (p) {
        var q = lcc(p[0], p[1]); xs.push(q[0]); ys.push(q[1]);
      });
    }
    var xmin = Math.min.apply(null, xs), xmax = Math.max.apply(null, xs);
    var ymin = Math.min.apply(null, ys), ymax = Math.max.apply(null, ys);
    var w = width, h = Math.round(w * (ymax - ymin) / (xmax - xmin));
    var top = titleH || 0;
    var dpr = 1;
    canvas.width = w * dpr; canvas.height = (h + top) * dpr;
    canvas.style.width = '100%';
    var ctx = canvas.getContext('2d');
    var s = w / (xmax - xmin);
    return {
      ctx: ctx, w: w, h: h, top: top, view: view, counties: v.counties,
      px: function (lon, lat) { var q = lcc(lon, lat); return [(q[0] - xmin) * s, top + (ymax - q[1]) * s]; },
      scale: s
    };
  };

  WX.drawBoundaries = function (m, opt) {
    var ctx = m.ctx;
    ctx.save();
    ctx.beginPath(); ctx.rect(0, m.top, m.w, m.h); ctx.clip();
    function draw(fc, color, lw) {
      if (!fc) return;
      ctx.strokeStyle = color; ctx.lineWidth = lw; ctx.beginPath();
      fc.features.forEach(function (f) {
        forEachRing(f.geometry, function (ring) {
          for (var i = 0; i < ring.length; i++) {
            var p = m.px(ring[i][0], ring[i][1]);
            if (i === 0) ctx.moveTo(p[0], p[1]); else ctx.lineTo(p[0], p[1]);
          }
        });
      });
      ctx.stroke();
    }
    if (opt.counties && window.WX_COUNTIES) draw(window.WX_COUNTIES, opt.countyColor, opt.countyWidth || 0.6);
    draw(window.WX_STATES, opt.stateColor, opt.stateWidth || 1);
    ctx.restore();
  };

  WX.pathGeometry = function (m, geom) {
    var ctx = m.ctx;
    ctx.beginPath();
    forEachRing(geom, function (ring) {
      for (var i = 0; i < ring.length; i++) {
        var p = m.px(ring[i][0], ring[i][1]);
        if (i === 0) ctx.moveTo(p[0], p[1]); else ctx.lineTo(p[0], p[1]);
      }
      ctx.closePath();
    });
  };

  WX.title = function (m, text, sub, color, bg) {
    if (!m.top) return;
    var ctx = m.ctx;
    ctx.fillStyle = bg; ctx.fillRect(0, 0, m.w, m.top);
    ctx.fillStyle = color;
    ctx.font = 'bold ' + Math.round(m.top * 0.42) + 'px sans-serif';
    ctx.fillText(text, 8, m.top * 0.45);
    if (sub) { ctx.font = Math.round(m.top * 0.3) + 'px sans-serif'; ctx.fillText(sub, 8, m.top * 0.85); }
  };

  WX.legend = function (m, items, x, y) {
    var ctx = m.ctx, fs = Math.max(11, Math.round(m.w / 70));
    ctx.font = fs + 'px sans-serif';
    items.forEach(function (it, i) {
      var yy = m.top + y + i * (fs + 6);
      if (it.line) { ctx.strokeStyle = it.color; ctx.lineWidth = 3; ctx.beginPath(); ctx.moveTo(x, yy + fs / 2); ctx.lineTo(x + fs * 1.4, yy + fs / 2); ctx.stroke(); }
      else if (it.symbol) { ctx.fillStyle = it.color; ctx.font = 'bold ' + fs + 'px sans-serif'; ctx.fillText(it.symbol, x, yy + fs); ctx.font = fs + 'px sans-serif'; }
      else { ctx.fillStyle = it.color; ctx.fillRect(x, yy, fs * 1.4, fs); ctx.strokeStyle = '#666'; ctx.lineWidth = 0.5; ctx.strokeRect(x, yy, fs * 1.4, fs); }
      ctx.fillStyle = it.textColor || '#ffffff';
      ctx.fillText(it.label, x + fs * 1.4 + 6, yy + fs);
    });
  };

  WX.fetchJSON = function (url) {
    return fetch(url, { cache: 'no-store' }).then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); });
  };
  /* ---------- section jump menu ----------
     A second row in the sticky header, under the page tabs, on every page.
     Built from the page's own section headings, so new sections appear automatically.
     Short labels come from JUMP_LABELS; a heading not listed there uses its own text
     without a trailing parenthesis. data-jump="Label" on a heading overrides the label;
     data-jump="skip" leaves a heading out. */
  var JUMP_LABELS = {
    'Watches, warnings and advisories (old wwa.gif style)': 'WWA map',
    'Current hazards (NWS hazard colors, filled)': 'Current hazards',
    'Power outages, New Hampshire and Vermont': 'Power outages',
    'Power Outage - additional info': 'Outage links',
    'NWS Graphical Hazardous Weather Outlook': 'Local offices',
    'WPC Day 3-7 Hazards Outlook': 'WPC Day 3-7',
    'SPC mesoscale discussions and current watches': 'SPC discussions and watches',
    'SPC storm reports today': 'Storm reports',
    'Day 1-3 chance of 4", 8", 12" snow and 0.25" ice, in the old WPC colors': 'Day 1-3 snow/ice chances',
    'WPC Day 4-7 chance of 0.25" or more liquid equivalent of snow and sleet': 'WPC Day 4-7',
    'Office storm total snow and ice maps (updated during winter events)': 'Office storm maps',
    'WPC Winter Storm Severity Index': 'WSSI',
    'WPC experimental Winter Storm Outlook': 'Winter Storm Outlook',
    'WPC Excessive Rainfall Outlook': 'Excessive rainfall',
    'NWS Gray daily briefing': 'Gray briefing'
  };
  function jumpLabel(h) {
    if (h.dataset && h.dataset.jump && h.dataset.jump !== 'skip') return h.dataset.jump;
    var t = (h.textContent || '').replace(/\s+/g, ' ').trim();
    if (JUMP_LABELS[t]) return JUMP_LABELS[t];
    return t.replace(/\s*\([^)]*\)\s*$/, '') || t;
  }
  function jumpId(el, label, used) {
    if (el.id) return el.id;
    var base = 'sec-' + (label.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'section');
    var id = base, n = 2;
    while (used[id] || document.getElementById(id)) { id = base + '-' + n; n++; }
    el.id = id;
    return id;
  }
  function buildJumpMenu() {
    var header = document.querySelector('header.top');
    var main = document.querySelector('main');
    if (!header || !main || header.querySelector('nav.sections')) return;
    var items = [];
    var home = main.querySelector('.home-cols');
    if (home) {
      /* Overview: sections above the cards (Upcoming hazards), then each card is a section. */
      Array.prototype.forEach.call(main.children, function (el) {
        if (el === home) return;
        var h = /^H[23]$/.test(el.tagName) ? el : el.querySelector('h2, h3');
        if (!h || (h.dataset && h.dataset.jump === 'skip')) return;
        items.push({ el: el, label: jumpLabel(h) });
      });
      Array.prototype.forEach.call(home.querySelectorAll(':scope > section'), function (s) {
        var h = s.querySelector('h2, h3');
        if (!h || (h.dataset && h.dataset.jump === 'skip')) return;
        items.push({ el: s, label: jumpLabel(h) });
      });
    } else {
      /* Other pages: the h2/h3 headings in the page flow, below the page title (the first h2 in main). */
      var heads = Array.prototype.filter.call(main.querySelectorAll('h2, h3'), function (h) {
        return !h.closest('details, figure, .overlay');
      });
      var title = null;
      for (var k = 0; k < heads.length; k++) if (heads[k].tagName === 'H2') { title = heads[k]; break; }
      var before = items.length;
      heads.forEach(function (h) {
        if (h === title) return;
        if (h.id === 'product-title') return; /* Forecast Text: the chosen product, not a section */
        if (h.dataset && h.dataset.jump === 'skip') return;
        items.push({ el: h, label: jumpLabel(h) });
      });
      /* A page with no sections under its title (Tropical, Forecast Text, Models): the title is its one section. */
      if (items.length === before && title && !(title.dataset && title.dataset.jump === 'skip')) items.push({ el: title, label: jumpLabel(title) });
    }
    if (!items.length) return;
    var used = {};
    var nav = document.createElement('nav');
    nav.className = 'sections';
    nav.setAttribute('aria-label', 'Sections on this page');
    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    /* Jump highlight and landing correction. Maps above a section can finish loading after the
       jump and push it down, so for a few seconds the target is brought back under the header
       unless the reader scrolls. The clicked link stays highlighted while the page rests there. */
    var pinToken = 0;
    function pinJump(it) {
      var token = ++pinToken;
      pinned = it;
      pinY = -1;
      var start = Date.now(), fixes = 0, userMoved = false;
      function user() { userMoved = true; }
      window.addEventListener('wheel', user, { passive: true, once: true });
      window.addEventListener('touchmove', user, { passive: true, once: true });
      window.addEventListener('keydown', user, { once: true });
      function wantTop() {
        var m = parseFloat(getComputedStyle(it.el).scrollMarginTop) || 0;
        var maxY = document.documentElement.scrollHeight - window.innerHeight;
        var y = window.scrollY + it.el.getBoundingClientRect().top - m;
        return Math.max(0, Math.min(maxY, y));
      }
      (function tick() {
        if (token !== pinToken) return;
        var age = Date.now() - start;
        if (userMoved) { pinned = null; mark(); return; }
        if (age > (reduce ? 300 : 900) && fixes < 4) {
          var want = wantTop();
          if (Math.abs(window.scrollY - want) > 3) {
            fixes++;
            window.scrollTo({ top: want, behavior: reduce ? 'auto' : 'smooth' });
          }
        }
        if (age < 4000) { setTimeout(tick, 250); mark(); return; }
        pinY = window.scrollY;
        mark();
        window.removeEventListener('wheel', user);
        window.removeEventListener('touchmove', user);
        window.removeEventListener('keydown', user);
      })();
      mark();
    }
    items.forEach(function (it) {
      var id = jumpId(it.el, it.label, used);
      used[id] = true;
      it.id = id;
      it.el.classList.add('jump-target');
      var a = document.createElement('a');
      a.href = '#' + id;
      a.textContent = it.label;
      a.addEventListener('click', function (e) {
        e.preventDefault();
        it.el.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'start' });
        pinJump(it);
        try { history.replaceState(null, '', '#' + id); } catch (err) {}
      });
      it.a = a;
      nav.appendChild(a);
    });
    header.appendChild(nav);

    function setOffset() {
      document.documentElement.style.setProperty('--jump-offset', (header.offsetHeight + 10) + 'px');
    }
    setOffset();
    window.addEventListener('resize', setOffset);
    if (window.ResizeObserver) new ResizeObserver(setOffset).observe(header);

    /* Highlight the section at the top of the view. */
    var current = null, ticking = false, pinned = null, pinY = -1;
    function mark() {
      ticking = false;
      var line = header.getBoundingClientRect().bottom + 14;
      var idx = 0;
      for (var i = 0; i < items.length; i++) {
        if (items[i].el.getBoundingClientRect().top <= line) idx = i;
      }
      /* Sections side by side (Overview cards, Now cards): the first one in the row. */
      var top = items[idx].el.getBoundingClientRect().top;
      while (idx > 0 && Math.abs(items[idx - 1].el.getBoundingClientRect().top - top) < 4) idx--;
      var doc = document.documentElement;
      if (window.scrollY > 0 && window.innerHeight + window.scrollY >= doc.scrollHeight - 2 && !pinned) idx = items.length - 1;
      var pick = items[idx];
      /* A clicked link stays highlighted while the page rests where the jump left it. */
      if (pinned) {
        if (pinY < 0 || Math.abs(window.scrollY - pinY) <= 3) pick = pinned;
        else pinned = null;
      }
      if (pick === current) return;
      current = pick;
      /* Narrow screens: keep the highlighted link in view in the sideways-scrolling row. */
      if (nav.scrollWidth > nav.clientWidth + 1) {
        var al = pick.a.offsetLeft, ar = al + pick.a.offsetWidth;
        if (al < nav.scrollLeft) nav.scrollLeft = Math.max(0, al - 8);
        else if (ar > nav.scrollLeft + nav.clientWidth) nav.scrollLeft = ar - nav.clientWidth + 8;
      }
      items.forEach(function (it) {
        if (it === current) { it.a.classList.add('here'); it.a.setAttribute('aria-current', 'true'); }
        else { it.a.classList.remove('here'); it.a.removeAttribute('aria-current'); }
      });
    }
    function onScroll() { if (!ticking) { ticking = true; requestAnimationFrame(mark); } }
    window.addEventListener('scroll', onScroll, { passive: true });
    window.addEventListener('resize', onScroll);
    window.addEventListener('load', onScroll);
    /* Content that loads later changes section positions. */
    if (window.ResizeObserver) new ResizeObserver(onScroll).observe(main);
    mark();

    /* A link to a section (for example from another page) lands below the sticky header. */
    var h = (location.hash || '').slice(1);
    if (h && used[h]) {
      var tgt = document.getElementById(h);
      if (tgt) setTimeout(function () {
        tgt.scrollIntoView({ block: 'start' });
        pinJump(items.filter(function (it) { return it.id === h; })[0]);
      }, 0);
    }
  }
  buildJumpMenu();
})();
