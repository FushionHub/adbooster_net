/* ============================================================================
   Adsbooster — Shared UI Layer (behaviour)
   Vanilla JS, no dependencies. Every feature is defensive:
   - missing elements → no-op
   - prefers-reduced-motion → nothing animates
   - canvases pause when offscreen / on hidden tabs
   ========================================================================== */
(function () {
  'use strict';

  var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  /* ── 1. Scroll reveal ─────────────────────────────────────────────── */
  function initReveal() {
    var els = document.querySelectorAll('.ui-reveal');
    if (!els.length) return;
    if (reduced || !('IntersectionObserver' in window)) {
      els.forEach(function (el) { el.classList.add('ui-in'); });
      return;
    }
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (!entry.isIntersecting) return;
        entry.target.classList.add('ui-in');
        io.unobserve(entry.target);
      });
    }, { threshold: 0.12, rootMargin: '0px 0px -8% 0px' });
    els.forEach(function (el, i) {
      if (!el.style.getPropertyValue('--ui-delay')) {
        el.style.setProperty('--ui-delay', Math.min(i * 60, 360) + 'ms');
      }
      io.observe(el);
    });
  }

  /* ── 2. Count-up numbers ([data-count] with optional data-decimals) ── */
  function initCounters() {
    var els = document.querySelectorAll('[data-count]');
    if (!els.length) return;
    var fmt = function (el, v) {
      var dec = parseInt(el.getAttribute('data-decimals') || '0', 10);
      var sep = el.getAttribute('data-sep') !== 'off';
      return v.toLocaleString('en-US', {
        minimumFractionDigits: dec, maximumFractionDigits: dec
      }).replace(sep ? /,/g : /$^/, sep ? ',' : '');
    };
    if (reduced || !('IntersectionObserver' in window)) {
      els.forEach(function (el) { el.textContent = fmt(el, parseFloat(el.getAttribute('data-count')) || 0); });
      return;
    }
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (!entry.isIntersecting) return;
        var el = entry.target;
        io.unobserve(el);
        var target = parseFloat(el.getAttribute('data-count')) || 0;
        var dur = 900, t0 = null;
        var prefix = el.getAttribute('data-prefix') || '';
        var suffix = el.getAttribute('data-suffix') || '';
        function step(ts) {
          if (t0 === null) t0 = ts;
          var p = Math.min(1, (ts - t0) / dur);
          var eased = 1 - Math.pow(1 - p, 3); /* ease-out cubic */
          el.textContent = prefix + fmt(el, target * eased) + suffix;
          if (p < 1) requestAnimationFrame(step);
        }
        requestAnimationFrame(step);
      });
    }, { threshold: 0.4 });
    els.forEach(function (el) { io.observe(el); });
  }

  /* ── 3. 3D tilt ([data-tilt]) — pointer-driven, subtle ────────────── */
  function initTilt() {
    if (reduced || window.matchMedia('(hover: none)').matches) return;
    document.querySelectorAll('[data-tilt]').forEach(function (el) {
      var max = parseFloat(el.getAttribute('data-tilt-max') || '6');
      el.classList.add('ui-tilt');
      el.addEventListener('pointermove', function (e) {
        var r = el.getBoundingClientRect();
        var px = (e.clientX - r.left) / r.width - 0.5;
        var py = (e.clientY - r.top) / r.height - 0.5;
        el.style.transform =
          'perspective(1200px) rotateY(' + (px * max).toFixed(2) + 'deg) rotateX(' + (-py * max).toFixed(2) + 'deg)';
      });
      el.addEventListener('pointerleave', function () {
        el.style.transform = 'perspective(1200px) rotateY(0deg) rotateX(0deg)';
      });
    });
  }

  /* ── 3b. Generic observe targets ([data-ui-observe] → adds .ui-in) ── */
  function initObserve() {
    var els = document.querySelectorAll('[data-ui-observe]');
    if (!els.length) return;
    if (!('IntersectionObserver' in window)) {
      els.forEach(function (el) { el.classList.add('ui-in'); });
      return;
    }
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (!entry.isIntersecting) return;
        entry.target.classList.add('ui-in');
        io.unobserve(entry.target);
      });
    }, { threshold: 0.3 });
    els.forEach(function (el) { io.observe(el); });
  }

  /* ── 4. SVG chart draw-in (svg.ui-chart) ──────────────────────────── */
  function initCharts() {
    var charts = document.querySelectorAll('svg.ui-chart');
    if (!charts.length) return;
    charts.forEach(function (svg) {
      /* Bars: tag each with an index for the stagger delay */
      svg.querySelectorAll('.ui-grow').forEach(function (bar, i) {
        bar.style.setProperty('--ui-i', String(i));
      });
      /* Paths: measure length once for the dash animation */
      svg.querySelectorAll('.ui-draw').forEach(function (p) {
        try {
          var len = p.getTotalLength ? p.getTotalLength() : 1200;
          p.style.setProperty('--ui-len', String(Math.ceil(len) + 4));
        } catch (e) { /* non-geometry element — leave default */ }
      });
    });
    if (reduced || !('IntersectionObserver' in window)) {
      charts.forEach(function (svg) { svg.classList.add('ui-chart-in'); });
      return;
    }
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (!entry.isIntersecting) return;
        entry.target.classList.add('ui-chart-in');
        io.unobserve(entry.target);
      });
    }, { threshold: 0.35 });
    charts.forEach(function (svg) { io.observe(svg); });
  }

  /* ── 5. Network constellation canvas ([data-canvas="network"]) ──────
     A 3D-projected field of points that drifts very slowly; the product
     is multi-network distribution, so the visual is literally a network. */
  function initNetworkCanvas() {
    var canvas = document.querySelector('canvas[data-canvas="network"]');
    if (!canvas) return;
    var ctx = canvas.getContext('2d');
    if (!ctx) return;

    var running = false, raf = 0, W = 0, H = 0, dpr = 1;
    var N = 46, pts = [];

    function resize() {
      dpr = Math.min(window.devicePixelRatio || 1, 2);
      W = canvas.clientWidth; H = canvas.clientHeight;
      canvas.width = Math.max(1, Math.floor(W * dpr));
      canvas.height = Math.max(1, Math.floor(H * dpr));
      ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    }

    function seed() {
      pts = [];
      for (var i = 0; i < N; i++) {
        pts.push({
          x: (Math.random() * 2 - 1),
          y: (Math.random() * 2 - 1),
          z: (Math.random() * 2 - 1),
          vx: (Math.random() - 0.5) * 0.0016,
          vy: (Math.random() - 0.5) * 0.0016,
          vz: (Math.random() - 0.5) * 0.0011,
          r: Math.random() * 1.4 + 0.6
        });
      }
    }

    function project(p) {
      var s = 0.62 / (p.z + 1.6);          /* simple perspective       */
      return {
        sx: W / 2 + p.x * s * W * 0.62,
        sy: H / 2 + p.y * s * H * 0.62,
        scale: s
      };
    }

    function frame() {
      if (!running) return;
      ctx.clearRect(0, 0, W, H);
      var i, j, a, b, pr = project;

      for (i = 0; i < N; i++) {
        pts[i].x += pts[i].vx; pts[i].y += pts[i].vy; pts[i].z += pts[i].vz;
        if (pts[i].x > 1.25 || pts[i].x < -1.25) pts[i].vx *= -1;
        if (pts[i].y > 1.25 || pts[i].y < -1.25) pts[i].vy *= -1;
        if (pts[i].z > 1.25 || pts[i].z < -1.25) pts[i].vz *= -1;
      }

      /* links between near points */
      ctx.lineWidth = 1;
      for (i = 0; i < N; i++) {
        a = pr(pts[i]);
        for (j = i + 1; j < N; j++) {
          var dx = pts[i].x - pts[j].x, dy = pts[i].y - pts[j].y, dz = pts[i].z - pts[j].z;
          var d2 = dx * dx + dy * dy + dz * dz;
          if (d2 < 0.32) {
            b = pr(pts[j]);
            ctx.strokeStyle = 'rgba(148,163,184,' + (0.05 + 0.10 * (1 - d2 / 0.32)).toFixed(3) + ')';
            ctx.beginPath(); ctx.moveTo(a.sx, a.sy); ctx.lineTo(b.sx, b.sy); ctx.stroke();
          }
        }
      }
      /* points */
      for (i = 0; i < N; i++) {
        a = pr(pts[i]);
        ctx.fillStyle = 'rgba(200,255,0,' + (0.28 + a.scale * 0.5).toFixed(3) + ')';
        ctx.beginPath();
        ctx.arc(a.sx, a.sy, pts[i].r * a.scale * 2.1, 0, 6.2832);
        ctx.fill();
      }
      raf = requestAnimationFrame(frame);
    }

    function start() {
      if (running || reduced) return;
      running = true; raf = requestAnimationFrame(frame);
    }
    function stop() { running = false; if (raf) cancelAnimationFrame(raf); }

    resize(); seed();
    window.addEventListener('resize', function () { resize(); }, { passive: true });
    document.addEventListener('visibilitychange', function () {
      document.hidden ? stop() : start();
    });
    if ('IntersectionObserver' in window) {
      new IntersectionObserver(function (entries) {
        entries[0].isIntersecting ? start() : stop();
      }, { threshold: 0.05 }).observe(canvas);
    } else {
      start();
    }
  }

  /* ── 6. Form micro-system ─────────────────────────────────────────── */
  function initForms() {
    /* Mark filled inputs so styling can react without JS-per-keystroke */
    document.querySelectorAll('.form-control, .pc-in, .form-control-admin').forEach(function (el) {
      var sync = function () { el.classList.toggle('ui-filled', el.value !== ''); };
      el.addEventListener('input', sync); sync();
    });
    /* [data-reveal-password] toggles its sibling input's type */
    document.querySelectorAll('[data-reveal-password]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var input = btn.parentElement.querySelector('input');
        if (!input) return;
        input.type = input.type === 'password' ? 'text' : 'password';
        btn.setAttribute('aria-pressed', input.type === 'text' ? 'true' : 'false');
      });
    });
  }

  function init() {
    initReveal();
    initCounters();
    initTilt();
    initObserve();
    initCharts();
    initNetworkCanvas();
    initForms();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
