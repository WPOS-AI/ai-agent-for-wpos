/*
 * WPOS Site Agent widget — the visitor-facing chat and voice.
 *
 * No dependencies, no build step. Renders inside a Shadow DOM so the theme's
 * CSS cannot break it (and it cannot break the theme). Nothing is fetched until
 * the visitor opens the launcher, so it costs the page one small deferred script.
 *
 * Design (docs: Desktop research "wpos-voice-chat-ui-research"): one thread,
 * two ways in. Typing and talking share the same conversation; starting a call
 * turns the composer into a voice dock (orb, live caption, mute, keyboard, end)
 * while the transcript and cards keep flowing in the thread above. Every colour
 * is derived from the owner's ONE accent in OKLCH (contrast-checked), in light
 * or dark to match the host page. Sizes are px (never rem: the host decides rem).
 *
 * Flow: open → GET agent config → POST site /session for a visitor token →
 * POST backend /chat (Server-Sent Events) → render deltas, tool status,
 * source links, confirmation cards and, if the agent cannot answer, the
 * "leave a message" form.
 */
(function () {
  'use strict';
  var CFG = window.WPOS_SITE_AGENT;
  if (!CFG || !CFG.agentId || !CFG.apiBase || window.__wposSiteAgent) return;
  window.__wposSiteAgent = true;

  var STORE_KEY = 'wpos_sa_' + CFG.agentId;
  var state = { open: false, agent: null, token: null, tokenExp: 0, conversationId: null, busy: false, clientEvents: [] };
  try {
    var saved = JSON.parse(sessionStorage.getItem(STORE_KEY) || '{}');
    if (saved.token && saved.exp > Date.now() / 1000 + 60) { state.token = saved.token; state.tokenExp = saved.exp; }
    // An expired token still renews the same visitor (and so this conversation).
    else if (saved.token) state.prevToken = saved.token;
    if (saved.conversationId) state.conversationId = saved.conversationId;
  } catch (e) { /* storage blocked */ }

  function persist() {
    try { sessionStorage.setItem(STORE_KEY, JSON.stringify({ token: state.token, exp: state.tokenExp, conversationId: state.conversationId })); } catch (e) { /* ignore */ }
  }

  // One icon set: 24 px grid, 1.75 px stroke, round caps.
  function svg(paths, size) {
    return '<svg viewBox="0 0 24 24" width="' + (size || 20) + '" height="' + (size || 20) + '" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + paths + '</svg>';
  }
  var ICONS = {
    chat: '<path d="M20 12.5c0 3.9-3.6 7-8 7-1.2 0-2.3-.2-3.3-.6L4 20l1.2-3.6C4.4 15.3 4 14 4 12.5c0-3.9 3.6-7 8-7s8 3.1 8 7z"/><path d="M9 11.2v2.6M12 9.8v5.4M15 11.2v2.6"/>',
    help: '<circle cx="12" cy="12" r="9"/><path d="M9.3 9.4a2.8 2.8 0 0 1 5.4 1c0 1.9-2.7 2.5-2.7 2.5"/><path d="M12 16.6h.01"/>',
    phone: '<path d="M21 16.4v2.7a1.8 1.8 0 0 1-2 1.8 17.8 17.8 0 0 1-7.7-2.8 17.5 17.5 0 0 1-5.4-5.4A17.8 17.8 0 0 1 3.1 5 1.8 1.8 0 0 1 4.9 3h2.7a1.8 1.8 0 0 1 1.8 1.6c.1.8.3 1.6.6 2.4a1.8 1.8 0 0 1-.4 1.9L8.4 10a14.4 14.4 0 0 0 5.4 5.4l1.1-1.1a1.8 1.8 0 0 1 1.9-.4c.8.3 1.6.5 2.4.6a1.8 1.8 0 0 1 1.6 1.9z"/>',
    spark: '<path d="M12 3.5l1.7 5.1 5.3 1.9-5.3 1.9L12 17.5l-1.7-5.1L5 10.5l5.3-1.9z"/><path d="M18.5 16.5l.6 1.7 1.6.6-1.6.6-.6 1.6-.6-1.6-1.6-.6 1.6-.6z"/>',
    calendar: '<rect x="3.5" y="5" width="17" height="15.5" rx="3"/><path d="M8 3v4M16 3v4M3.5 10h17"/>',
    none: ''
  };
  var I = {
    close: '<path d="M6 6l12 12M18 6L6 18"/>',
    down: '<path d="M6 9.5l6 6 6-6"/>',
    up: '<path d="M12 19V5M5.5 11.5L12 5l6.5 6.5"/>',
    wave: '<path d="M4 10v4M8 7v10M12 4v16M16 7v10M20 10v4"/>',
    mic: '<rect x="9" y="3" width="6" height="11" rx="3"/><path d="M5.5 11a6.5 6.5 0 0 0 13 0M12 17.5V21"/>',
    micOff: '<path d="M3 3l18 18"/><path d="M9 9v2a3 3 0 0 0 5.1 2.1M15 9.3V6a3 3 0 0 0-5.7-1.3"/><path d="M5.5 11a6.5 6.5 0 0 0 10.6 5M18.5 11a6.4 6.4 0 0 1-.4 2.2M12 17.5V21"/>',
    kbd: '<rect x="2.5" y="6" width="19" height="12" rx="3"/><path d="M6.5 10h.01M10 10h.01M14 10h.01M17.5 10h.01M7.5 14h9"/>',
    end: '<path d="M3.2 14.6c4.9-4.4 12.7-4.4 17.6 0l-1.9 2.5-3.3-1.5v-2.5c-2.3-.7-4.9-.7-7.2 0v2.5l-3.3 1.5z"/>',
    check: '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
    arrowDown: '<path d="M12 5v14M5.5 12.5L12 19l6.5-6.5"/>',
    compose: '<path d="M12 4H6.5A2.5 2.5 0 0 0 4 6.5v11A2.5 2.5 0 0 0 6.5 20h11a2.5 2.5 0 0 0 2.5-2.5V12"/><path d="M18.4 3.6a2 2 0 0 1 2.8 2.8L13 14.6l-3.6.8.8-3.6z"/>',
    link: '<path d="M10 14a4.5 4.5 0 0 0 6.4 0l2.7-2.7a4.5 4.5 0 0 0-6.4-6.4l-1 1"/><path d="M14 10a4.5 4.5 0 0 0-6.4 0l-2.7 2.7a4.5 4.5 0 0 0 6.4 6.4l1-1"/>'
  };

  // ---- Colour: everything from one accent (OKLCH), contrast-checked ------------------
  function hexToRgb(h) { var n = parseInt(h.slice(1), 16); return [(n >> 16 & 255) / 255, (n >> 8 & 255) / 255, (n & 255) / 255]; }
  function lin(c) { return c <= 0.04045 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4); }
  function delin(c) { return c <= 0.0031308 ? 12.92 * c : 1.055 * Math.pow(c, 1 / 2.4) - 0.055; }
  function toOklch(rgb) {
    var r = lin(rgb[0]), g = lin(rgb[1]), b = lin(rgb[2]);
    var l = Math.cbrt(0.4122214708 * r + 0.5363325363 * g + 0.0514459929 * b);
    var m = Math.cbrt(0.2119034982 * r + 0.6806995451 * g + 0.1073969566 * b);
    var s = Math.cbrt(0.0883024619 * r + 0.2817188376 * g + 0.6299787005 * b);
    var L = 0.2104542553 * l + 0.7936177850 * m - 0.0040720468 * s;
    var A = 1.9779984951 * l - 2.4285922050 * m + 0.4505937099 * s;
    var B = 0.0259040371 * l + 0.7827717662 * m - 0.8086757660 * s;
    var H = Math.atan2(B, A) * 180 / Math.PI;
    return [L, Math.sqrt(A * A + B * B), H < 0 ? H + 360 : H];
  }
  function fromOklch(L, C, H) {
    var a = C * Math.cos(H * Math.PI / 180), b = C * Math.sin(H * Math.PI / 180);
    var l = Math.pow(L + 0.3963377774 * a + 0.2158037573 * b, 3);
    var m = Math.pow(L - 0.1055613458 * a - 0.0638541728 * b, 3);
    var s = Math.pow(L - 0.0894841775 * a - 1.2914855480 * b, 3);
    return [4.0767416621 * l - 3.3077115913 * m + 0.2309699292 * s, -1.2684380046 * l + 2.6097574011 * m - 0.3413193965 * s, -0.0041960863 * l - 0.7034186147 * m + 1.7076147010 * s];
  }
  /** OKLCH → hex, lowering chroma until the colour fits sRGB. */
  function ok(L, C, H) {
    L = Math.max(0, Math.min(1, L));
    for (var i = 0; i < 24; i++) {
      var c = fromOklch(L, C, H);
      if (c.every(function (v) { return v >= -0.0005 && v <= 1.0005; })) {
        return '#' + c.map(function (v) { var x = Math.round(Math.max(0, Math.min(1, delin(Math.max(0, v)))) * 255); return (x < 16 ? '0' : '') + x.toString(16); }).join('');
      }
      C *= 0.88;
    }
    return L > 0.5 ? '#ffffff' : '#000000';
  }
  function lum(hex) { var c = hexToRgb(hex).map(lin); return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2]; }
  function contrast(x, y) { var a = lum(x), b = lum(y); return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05); }
  /** Move lightness (towards darker on light, lighter on dark) until the contrast is met. */
  function readable(L, C, H, against, need, dark) {
    for (var i = 0; i < 40; i++) {
      var hx = ok(L, C, H);
      if (contrast(hx, against) >= need) return hx;
      L += dark ? 0.02 : -0.02;
    }
    return dark ? '#ffffff' : '#000000';
  }
  /** Light or dark, from the page under the widget (not the OS setting). */
  function hostIsDark() {
    var nodes = [document.body, document.documentElement];
    for (var i = 0; i < nodes.length; i++) {
      if (!nodes[i]) continue;
      var m = /rgba?\(([\d.]+),\s*([\d.]+),\s*([\d.]+)(?:,\s*([\d.]+))?/.exec(getComputedStyle(nodes[i]).backgroundColor || '');
      if (m && (m[4] === undefined || Number(m[4]) > 0.5)) return (0.2126 * lin(m[1] / 255) + 0.7152 * lin(m[2] / 255) + 0.0722 * lin(m[3] / 255)) < 0.18;
    }
    return false;
  }
  /**
   * Monochrome surfaces (white / near-black, grey steps, black or white primary
   * buttons) and the brand colour kept for the orb, where it reads as identity.
   */
  function palette(accentHex, dark) {
    var a = toOklch(hexToRgb(accentHex)), H = a[2], C = a[1];
    var t = dark
      ? { surface: '#0c0c0e', surface2: '#151518', surface3: '#1e1e22', line: '#2a2a2f', lineStrong: '#3a3a40', ink: '#fafafa', ink2: '#a1a1aa', ink3: '#71717a',
          accent: '#ffffff', accentStrong: '#e4e4e7', onAccent: '#0c0c0e' }
      : { surface: '#ffffff', surface2: '#f9fafb', surface3: '#f3f4f6', line: '#e5e7eb', lineStrong: '#d1d5db', ink: '#0a0a0a', ink2: '#6b7280', ink3: '#9ca3af',
          accent: '#000000', accentStrong: '#1f2937', onAccent: '#ffffff' };
    t.accentText = t.ink; t.accentRing = t.ink;
    t.accentSoft = t.surface3; t.accentSoft2 = t.surface3;
    // The orb: the brand colour flowing into a lighter, slightly shifted tint.
    var bL = Math.max(0.5, Math.min(0.72, a[0])), bC = C < 0.02 ? 0.02 : Math.min(C, 0.2);
    t.brand = C < 0.02 ? accentHex : ok(bL, bC, H);
    t.brand2 = ok(Math.min(0.94, bL + 0.3), bC * 0.55, H - 16);
    t.brand3 = ok(Math.max(0.4, bL - 0.08), bC * 0.9, H + 22);
    t.accent2 = t.brand2;
    t.success = ok(dark ? 0.70 : 0.56, 0.14, 150);
    t.danger = ok(dark ? 0.68 : 0.56, 0.19, 27);
    t.warning = ok(dark ? 0.80 : 0.68, 0.15, 70);
    return t;
  }

  // ---- The orb: a soft, grainy gradient sphere in the brand's colours -----------------
  // Canvas 2D. Static for small avatars (drawn once, also as an image for CSS);
  // animated for the big welcome orb and the voice dock, where it follows the voice.
  var GRAIN = null;
  function grain() {
    if (GRAIN) return GRAIN;
    GRAIN = document.createElement('canvas'); GRAIN.width = GRAIN.height = 128;
    var g = GRAIN.getContext('2d'), img = g.createImageData(128, 128);
    for (var i = 0; i < img.data.length; i += 4) { var v = Math.random() * 255; img.data[i] = img.data[i + 1] = img.data[i + 2] = v; img.data[i + 3] = 255; }
    g.putImageData(img, 0, 0);
    return GRAIN;
  }
  function rgba(hex, al) { var c = hexToRgb(hex); return 'rgba(' + Math.round(c[0] * 255) + ',' + Math.round(c[1] * 255) + ',' + Math.round(c[2] * 255) + ',' + al + ')'; }
  function makeOrb(canvas, colors, opts) {
    opts = opts || {};
    var c = canvas.getContext('2d'), raf = 0, level = 0, shown = 0, stateName = 'idle', t0 = performance.now(), phase = Math.random() * 10;
    var still = !opts.animate || (window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches);
    function size() {
      var dpr = Math.min(2, window.devicePixelRatio || 1), r = canvas.getBoundingClientRect();
      var w = Math.max(1, Math.round((r.width || opts.size || 40) * dpr)), h = Math.max(1, Math.round((r.height || opts.size || 40) * dpr));
      if (canvas.width !== w || canvas.height !== h) { canvas.width = w; canvas.height = h; }
      return [w, h];
    }
    function draw(now) {
      var wh = size(), w = wh[0], h = wh[1], R = Math.min(w, h) / 2, cx = w / 2, cy = h / 2;
      var t = still ? phase : phase + (now - t0) / 1000;
      shown += (level - shown) * 0.2;
      var speed = stateName === 'speaking' ? 1.6 + shown * 2 : stateName === 'thinking' || stateName === 'connecting' ? 1.3 : stateName === 'listening' ? 0.8 + shown * 1.5 : 0.35;
      var tt = t * speed, scale = 1 + (stateName === 'speaking' || stateName === 'listening' ? shown * 0.06 : 0);
      c.clearRect(0, 0, w, h);
      c.save();
      c.translate(cx, cy); c.scale(scale, scale); c.translate(-cx, -cy);
      c.beginPath(); c.arc(cx, cy, R * 0.98, 0, Math.PI * 2); c.clip();
      c.fillStyle = colors.brand; c.fillRect(0, 0, w, h);
      // Flowing colour fields.
      [[colors.brand2, 0.95, 0.9, 0], [colors.brand3, 0.6, 1.1, 2.1], ['#ffffff', 0.75, 0.7, 4.2], [colors.brand2, 0.8, 1.3, 5.6]].forEach(function (f) {
        var ang = tt * 0.5 * f[2] + f[3], px = cx + Math.cos(ang) * R * 0.45, py = cy + Math.sin(ang * 1.3) * R * 0.45;
        var g = c.createRadialGradient(px, py, 0, px, py, R * (0.9 + 0.15 * Math.sin(tt + f[3])));
        g.addColorStop(0, rgba(f[0], f[1])); g.addColorStop(1, rgba(f[0], 0));
        c.fillStyle = g; c.fillRect(0, 0, w, h);
      });
      // Grain, then a soft edge so it reads as a sphere.
      c.globalCompositeOperation = 'overlay'; c.globalAlpha = 0.16;
      c.drawImage(grain(), 0, 0, w, h);
      c.globalCompositeOperation = 'source-over'; c.globalAlpha = 1;
      var edge = c.createRadialGradient(cx, cy, R * 0.55, cx, cy, R);
      edge.addColorStop(0, 'rgba(255,255,255,0)'); edge.addColorStop(1, 'rgba(0,0,0,0.12)');
      c.fillStyle = edge; c.fillRect(0, 0, w, h);
      c.restore();
    }
    function loop(now) { raf = requestAnimationFrame(loop); draw(now); }
    var io = null, gone = false;
    if (still) draw(performance.now());
    else if (window.IntersectionObserver) {
      // Animate only while it is on screen (panel open, not scrolled away).
      draw(performance.now());
      io = new IntersectionObserver(function (es) {
        var on = es[es.length - 1].isIntersecting;
        if (on && !raf && !gone) raf = requestAnimationFrame(loop);
        if (!on && raf) { cancelAnimationFrame(raf); raf = 0; }
      });
      io.observe(canvas);
    } else raf = requestAnimationFrame(loop);
    return {
      setLevel: function (v) { level = Math.max(0, Math.min(1, v || 0)); },
      setState: function (st) { stateName = st; },
      redraw: function () { draw(performance.now()); },
      destroy: function () { gone = true; cancelAnimationFrame(raf); raf = 0; if (io) io.disconnect(); }
    };
  }
  /** A still orb as an image URL (for avatars drawn by CSS). */
  function orbImage(colors, px) {
    var cv = document.createElement('canvas'); cv.width = cv.height = px;
    cv.style.width = cv.style.height = px + 'px';
    var o = makeOrb(cv, colors, { size: px }); o.destroy();
    try { return cv.toDataURL('image/png'); } catch (e) { return ''; }
  }

  // ---- DOM -------------------------------------------------------------------
  var inlineHost = document.querySelector('[data-wpos-agent-inline]');
  var host = inlineHost || document.createElement('div');
  if (!inlineHost) { host.id = 'wpos-site-agent'; document.body.appendChild(host); }
  var root = host.attachShadow({ mode: 'open' });

  var BASE_CSS =
    // display:block so an inline embed respects the theme's content width.
    ':host{all:initial;display:block;contain:style}' +
    '.wrap{--ease-out:cubic-bezier(.23,1,.32,1);--ease-drawer:cubic-bezier(.32,.72,0,1);' +
      '--sh-lg:0 2px 40px 1px rgb(0 0 0/.12);--sh-md:0 2px 24px 1px rgb(0 0 0/.16);--r-sheet:20px;--r-bubble:14px;--r-btn:18px;--r-input:10px;' +
      'font-family:var(--ff);font-size:14px;line-height:20px;color:var(--ink);-webkit-font-smoothing:antialiased;-moz-osx-font-smoothing:grayscale;text-rendering:optimizeLegibility}' +
    '.wrap.dark{--sh-lg:0 2px 40px 1px rgb(0 0 0/.5);--sh-md:0 2px 24px 1px rgb(0 0 0/.6)}' +
    '*,*::before,*::after{box-sizing:border-box}' +
    'button{font:inherit;color:inherit;-webkit-tap-highlight-color:transparent}' +
    ':focus-visible{outline:2px solid var(--ink);outline-offset:2px}' +
    '.sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}' +
    '.oimg{display:inline-block;flex-shrink:0;border-radius:50%;background:var(--orb-img) center/cover,var(--brand);box-shadow:inset 0 0 0 1px rgb(0 0 0/.04)}' +

    // Launcher: a white pill with the orb and a label
    '.launch{position:fixed;bottom:var(--oy);z-index:2147483000;height:var(--lh,48px);min-width:var(--lh,48px);border-radius:999px;border:0;cursor:pointer;padding:7px;' +
      'background:var(--lbg,var(--surface));color:var(--ltx,var(--ink));display:flex;align-items:center;gap:10px;font-size:13.5px;font-weight:500;letter-spacing:-.005em;' +
      'box-shadow:var(--sh-lg),0 0 0 1px var(--line);transition:transform .2s var(--ease-out),box-shadow .2s}' +
    '.launch:hover{transform:translateY(-1px)}.launch:active{transform:scale(.97)}' +
    '.launch .oimg{width:calc(var(--lh,48px) - 14px);height:calc(var(--lh,48px) - 14px)}.launch.label{padding-right:16px}.launch .ll:empty{display:none}' +
    '.launch .lic{display:none;width:calc(var(--lh,48px) - 14px);height:calc(var(--lh,48px) - 14px);border-radius:50%;place-items:center;flex-shrink:0;background:var(--lic-bg,var(--brand));color:var(--lic-fg,var(--on-accent))}' +
    '.launch.ic .lic{display:grid}.launch.ic .oimg,.launch.noic .oimg{display:none}.launch.noic.label{padding-left:16px}' +
    '.launch .shut{display:none;width:calc(var(--lh,48px) - 14px);height:calc(var(--lh,48px) - 14px);border-radius:50%;place-items:center;background:var(--surface-3)}' +
    '.open .launch .shut{display:grid}.open .launch .oimg,.open .launch .lic,.open .launch .ll{display:none}.open .launch{padding:7px}' +
    '.right .launch{right:var(--ox)}.left .launch{left:var(--ox)}' +

    // Panel: one white sheet, generous radius, one soft shadow
    '.panel{position:fixed;bottom:calc(var(--oy) + var(--lh,48px) + 12px);z-index:2147483001;width:min(var(--w),calc(100vw - 32px));max-width:calc(100vw - 32px);height:min(var(--h),calc(100vh - var(--oy) - 96px));height:min(var(--h),calc(100dvh - var(--oy) - 96px));' +
      'background:var(--surface);border-radius:var(--r-sheet);box-shadow:var(--sh-md);display:flex;flex-direction:column;overflow:hidden;isolation:isolate;' +
      'opacity:0;visibility:hidden;transform:translateY(10px) scale(.97);transition:opacity .2s var(--ease-out),transform .2s var(--ease-out),visibility 0s .2s}' +
    '.right .panel{right:var(--ox);transform-origin:calc(100% - 24px) calc(100% + 36px)}.left .panel{left:var(--ox);transform-origin:24px calc(100% + 36px)}' +
    '.open .panel{opacity:1;visibility:visible;transform:none;transition:opacity .2s var(--ease-out),transform .26s var(--ease-out),visibility 0s}' +
    '.inline .panel{position:relative;inset:auto;width:100%;max-width:none;height:var(--h);opacity:1;visibility:visible;transform:none;box-shadow:0 0 0 1px var(--line)}' +

    // Header: small orb, name, a quiet line; a round grey minimise button
    '.head{flex-shrink:0;display:flex;align-items:center;gap:10px;padding:12px 16px 10px 16px;position:relative;z-index:2;background:var(--surface)}' +
    '.head::after{content:"";position:absolute;left:0;right:0;bottom:0;height:1px;background:var(--line);opacity:0;transition:opacity .2s}.scrolled .head::after{opacity:1}' +
    '.head .oimg{width:26px;height:28px}' +
    '.ttl{flex:1;min-width:0;display:flex;flex-direction:column;line-height:18px}' +
    '.ttl b{font-size:13.5px;font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}' +
    '.ttl span{font-size:11.5px;color:var(--ink-2);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}' +
    '.ib{width:32px;height:32px;border:0;border-radius:50%;background:var(--surface-3);color:var(--ink);display:grid;place-items:center;cursor:pointer;position:relative;flex-shrink:0;transition:background .2s,transform .12s}' +
    '.ib[hidden]{display:none}.ib::before{content:"";position:absolute;inset:-4px}.ib:hover{background:var(--line)}.ib:active{transform:scale(.94)}' +

    // Thread: grey agent bubbles with the orb, black visitor bubbles
    '.log{flex:1;overflow-y:auto;overflow-x:hidden;padding:6px 16px 14px;display:flex;flex-direction:column;position:relative;overscroll-behavior:contain;scrollbar-width:thin;scrollbar-color:var(--line) transparent}' +
    '.log>*{flex-shrink:0}' +
    '.disc{font-size:11px;line-height:16px;color:var(--ink-3);text-align:center;margin:2px auto 10px;max-width:290px}' +
    '.m{white-space:pre-wrap;word-wrap:break-word;overflow-wrap:anywhere;font-size:calc(12.5px*var(--fz,1));line-height:calc(18px*var(--fz,1));border-radius:var(--r-bubble);padding:7px 11px;max-width:calc(100% - 56px)}' +
    '.bot{align-self:flex-start;background:var(--surface-3);color:var(--ink);margin-left:26px;position:relative;transform-origin:top left;animation:pop .2s var(--ease-out) both}' +
    '.bot::before{content:"";position:absolute;left:-26px;top:7px;width:18px;height:18px;border-radius:50%;background:var(--orb-img) center/cover,var(--brand)}' +
    '.bot+.bot::before{display:none}' +
    '.bot a{color:inherit;text-decoration:underline;text-decoration-thickness:1px;text-underline-offset:2px}.bot strong{font-weight:600}' +
    '.bot.streaming::after{content:"";display:inline-block;width:6px;height:6px;margin-left:4px;border-radius:50%;background:var(--ink-3);vertical-align:1px;animation:caret 1s ease-in-out infinite}' +
    '.bot.cut::after{content:" — interrupted";color:var(--ink-3);font-size:12px}' +
    '.me{align-self:flex-end;background:var(--accent);color:var(--on-accent);transform-origin:top right;animation:pop .2s var(--ease-out) both}' +
    '.me.ghost{opacity:.55}.me.ghost:empty::before{content:"Listening…"}' +
    '.log>*+*{margin-top:8px}.log>.bot+.me,.log>.me+.bot,.log>.card+.me,.log>.prods+.me,.log>.receipt+.m,.log>.src+.me{margin-top:16px}' +
    '.sys{align-self:center;font-size:12px;color:var(--ink-3);margin:14px 0 2px}' +
    '.status{align-self:flex-start;font-size:12px;color:var(--ink-2);margin-left:26px}' +
    '.think{align-self:flex-start;margin-left:26px;padding:12px 14px;border-radius:var(--r-bubble);background:var(--surface-3);display:flex;gap:4px;align-items:center;font-size:0;animation:pop .2s var(--ease-out) both}' +
    '.think::before,.think::after,.think i{content:"";width:6px;height:6px;border-radius:50%;background:var(--ink-3);animation:dot 1.2s ease-in-out infinite}' +
    '.think i{animation-delay:.15s}.think::after{animation-delay:.3s}' +
    '.think.labelled{font-size:12.5px;color:var(--ink-2);gap:8px}.think.labelled::after{display:none}' +
    '@keyframes dot{0%,60%,100%{opacity:.3;transform:none}30%{opacity:1;transform:translateY(-2px)}}' +
    '@keyframes pop{from{opacity:0;transform:scale(.85)}to{opacity:1;transform:none}}@keyframes fade{from{opacity:0}to{opacity:1}}@keyframes caret{50%{opacity:.3}}' +

    // Welcome: the big orb, a call button inside it, a quiet line, suggestions
    '.hero{display:flex;flex-direction:column;align-items:center;text-align:center;gap:10px;padding:8px 8px 6px;animation:fade .3s var(--ease-out) both}' +
    '.horb{position:relative;width:108px;height:108px;border-radius:50%;border:0;padding:0;background:none;cursor:default}' +
    '.horb canvas{width:108px;height:108px;display:block;border-radius:50%}' +
    '.horb .call{position:absolute;left:50%;top:50%;width:40px;height:40px;margin:-20px 0 0 -20px;border-radius:50%;background:#fff;color:#000;display:grid;place-items:center;box-shadow:0 2px 12px rgb(0 0 0/.18);transition:transform .2s var(--ease-out)}' +
    'button.horb{cursor:pointer}button.horb:hover .call{transform:scale(1.06)}button.horb:active .call{transform:scale(.96)}' +
    '.hero h2{margin:0;font-size:calc(15px*var(--fz,1));line-height:1.35;font-weight:600;letter-spacing:-.01em;color:var(--ink);text-wrap:balance;max-width:300px}' +
    '.hero p{margin:-4px 0 0;font-size:calc(13px*var(--fz,1));line-height:1.4;color:var(--ink-2);max-width:300px;text-wrap:pretty}' +

    // Suggestions: small bordered pills, centred
    '.sugs{display:flex;flex-wrap:wrap;justify-content:center;gap:6px;margin-top:4px}' +
    '.sug{height:32px;padding:0 13px;border-radius:999px;border:1px solid var(--line);background:var(--surface);color:var(--ink);font-size:calc(13px*var(--fz,1));cursor:pointer;white-space:nowrap;display:inline-flex;align-items:center;gap:6px;transition:background .2s,border-color .2s}' +
    '.sug:hover{background:var(--surface-2);border-color:var(--line-strong)}.sug:active{background:var(--surface-3)}' +
    '.sug.talk{display:none}' +

    // Sources
    '.src{display:flex;flex-wrap:wrap;gap:6px;margin-left:26px}' +
    '.src a{display:inline-flex;align-items:center;gap:5px;height:26px;padding:0 10px;border-radius:999px;border:1px solid var(--line);color:var(--ink-2);font-size:12px;text-decoration:none;max-width:220px}' +
    '.src a span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.src a:hover{color:var(--ink);background:var(--surface-2)}' +

    // Cards
    '.card{align-self:stretch;margin-left:26px;border:1px solid var(--line);border-radius:var(--r-bubble);padding:12px;background:var(--surface);animation:pop .2s var(--ease-out) both;transform-origin:top left}' +
    '.card h4{margin:0 0 8px;font-size:14px;font-weight:600}' +
    '.card dl{margin:0 0 12px;display:grid;grid-template-columns:auto 1fr;gap:4px 12px;font-size:13.5px}' +
    '.card dt{color:var(--ink-2);font-size:12.5px}.card dd{margin:0;font-weight:500;word-break:break-word}' +
    '.card .sub{font-size:12.5px;color:var(--ink-2);margin-top:4px}' +
    '.row{display:flex;gap:8px}.row .btn{flex:1}' +
    '.btn{height:36px;border:0;border-radius:var(--r-btn);padding:0 16px;font-size:13.5px;font-weight:500;cursor:pointer;background:var(--accent);color:var(--on-accent);display:inline-flex;align-items:center;justify-content:center;gap:6px;text-decoration:none;transition:background .2s,transform .12s,opacity .2s}' +
    '.btn:hover{background:var(--accent-strong)}.btn:active{transform:scale(.97)}.btn:disabled{opacity:.5;cursor:default}' +
    '.btn.ghost{background:var(--surface);color:var(--ink);box-shadow:inset 0 0 0 1px var(--line)}.btn.ghost:hover{background:var(--surface-2)}' +
    '.card .btn:only-child,.card>.btn{width:100%;margin-top:10px}' +
    '.receipt{align-self:stretch;margin-left:26px;display:flex;align-items:center;gap:10px;padding:10px 12px;border-radius:var(--r-bubble);border:1px solid var(--line);font-size:13.5px;animation:fade .3s var(--ease-out) both}' +
    '.receipt i{width:20px;height:20px;border-radius:50%;background:var(--ink);color:var(--surface);display:grid;place-items:center;flex-shrink:0}' +
    '.receipt svg path{stroke-dasharray:24;stroke-dashoffset:24;animation:draw .4s .1s var(--ease-out) forwards}@keyframes draw{to{stroke-dashoffset:0}}' +
    '.form{display:flex;flex-direction:column;gap:8px}' +
    '.form input,.form textarea{font:inherit;font-size:14px;border:1px solid var(--line);border-radius:var(--r-input);padding:9px 12px;background:var(--surface);color:var(--ink)}' +
    '.form input:focus,.form textarea:focus{outline:0;border-color:var(--ink)}' +

    // Products: a carousel of simple cards with a peek
    '.prods{display:flex;gap:10px;overflow-x:auto;margin:0 -16px 0 0;padding:2px 16px 6px 26px;scroll-snap-type:x mandatory;scroll-padding-left:26px;scrollbar-width:none}.prods::-webkit-scrollbar{display:none}' +
    '.prod{flex:0 0 200px;scroll-snap-align:start;border:1px solid var(--line);border-radius:var(--r-bubble);background:var(--surface);color:var(--ink);overflow:hidden;display:flex;flex-direction:column;animation:pop .25s var(--ease-out) both;transform-origin:top left}' +
    '.prod img,.prod .ph{width:100%;aspect-ratio:1/1;object-fit:cover;background:var(--surface-3)}.prod img{display:block;opacity:0;transition:opacity .3s}.prod img.in{opacity:1}' +
    '.ph{display:flex;align-items:center;justify-content:center;font-size:32px;font-weight:600;color:var(--ink-3)}' +
    '.prod .pb{padding:10px 12px 12px;display:flex;flex-direction:column;gap:4px;flex:1}' +
    '.prod .pn{font-weight:500;font-size:14px;line-height:19px;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;color:inherit;text-decoration:none}' +
    '.prod .pp{font-size:14px;font-weight:600;font-variant-numeric:tabular-nums}.prod .pp s{color:var(--ink-3);margin-left:6px;font-size:12.5px;font-weight:400}' +
    '.prod .ps{font-size:12px;color:var(--ink-2)}.prod .ps.out{color:var(--danger)}.prod .ps.low{color:var(--warning)}' +
    '.prod .po{display:flex;align-items:center;justify-content:space-between;gap:8px;font-size:12.5px}' +
    '.prod .acts{margin-top:auto;display:flex;flex-direction:column;gap:6px;padding-top:6px}.prod .acts .btn{width:100%}' +
    '.prod .po .btn{height:28px;padding:0 12px;font-size:12px}.prod .pv{font-size:12.5px;color:var(--ink-2);text-align:center;text-decoration:none}' +

    // New-message pill
    '.pill{position:absolute;left:50%;bottom:calc(100% + 8px);transform:translateX(-50%);height:30px;padding:0 12px;border-radius:999px;border:0;background:var(--surface);color:var(--ink);font-size:12px;font-weight:500;box-shadow:var(--sh-md);cursor:pointer;display:flex;align-items:center;gap:6px;animation:pop .2s var(--ease-out) both}' +

    // Bottom row: a round call button and one message pill with send inside
    '.dock{position:relative;flex-shrink:0;padding:4px 16px 12px}' +
    '.composer{display:flex;align-items:flex-end;gap:8px}' +
    '.field{flex:1;min-width:0;display:flex;align-items:flex-end;gap:4px;min-height:44px;padding:5px 5px 5px 14px;border-radius:22px;border:1px solid var(--line);background:var(--surface);transition:border-color .2s}' +
    '.field:focus-within{border-color:var(--ink-3)}' +
    '.field textarea{flex:1;min-width:0;border:0;outline:0;background:transparent;color:var(--ink);font:inherit;font-size:calc(13px*var(--fz,1));line-height:19px;resize:none;height:19px;max-height:120px;padding:0;margin:7px 0}' +
    '.field textarea::placeholder{color:var(--ink-2)}' +
    '.cb{width:32px;height:32px;border-radius:50%;border:0;display:grid;place-items:center;cursor:pointer;flex-shrink:0;position:relative;transition:background .2s,color .2s,transform .12s,opacity .2s}' +
    '.cb::before{content:"";position:absolute;inset:-5px}.cb:active{transform:scale(.92)}' +
    '.go{background:var(--accent);color:var(--on-accent)}.go:disabled{background:var(--surface-3);color:var(--ink-3);cursor:default}' +
    '.talkbtn{width:48px;height:48px;background:var(--surface);color:var(--ink);box-shadow:inset 0 0 0 1px var(--line)}.talkbtn:hover{background:var(--surface-2)}.talkbtn[hidden]{display:none}' +

    // Voice dock: the orb, what is happening, mute, keyboard, end
    '.vdock{display:none;align-items:center;gap:8px;min-height:52px;padding:6px 6px 6px 8px;border-radius:26px;border:1px solid var(--line);background:var(--surface)}' +
    '.voicing .composer{display:none}.voicing .vdock{display:flex;animation:fade .2s var(--ease-out) both}' +
    '.voicing.typing .composer{display:flex;margin-bottom:8px}.voicing .talkbtn{display:none}.voicing.typing .vkbd{background:var(--ink);color:var(--surface)}' +
    '.orb{width:38px;height:38px;border:0;padding:0;background:none;border-radius:50%;cursor:pointer;flex-shrink:0}.orb canvas{width:38px;height:38px;display:block;border-radius:50%}' +
    '.vcap{flex:1;min-width:0;display:flex;flex-direction:column;justify-content:center;gap:0;min-height:32px}.vtext:empty{display:none}' +
    '.vlabel{font-size:11px;color:var(--ink-2);display:flex;align-items:center;gap:6px}.vlabel b{font-weight:500}' +
    '.vlabel i{width:5px;height:5px;border-radius:50%;background:var(--ink-3)}' +
    '.s-listening .vlabel i{background:var(--success)}.s-speaking .vlabel i{background:var(--brand)}.s-thinking .vlabel i,.s-connecting .vlabel i{background:var(--warning)}' +
    '.vtext{font-size:12.5px;line-height:17px;font-weight:500;color:var(--ink);overflow:hidden;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical}' +
    '.vtext .old{color:var(--ink-3)}' +
    '.vlabel{white-space:nowrap}.s-paused .vcap,.s-paused .orb{cursor:pointer}.s-paused .vtext{color:var(--accent-text,var(--ink));font-weight:600}.s-paused .vlabel i{background:var(--warning)}' +
    '.vend{height:30px;padding:0 12px;border:0;border-radius:var(--r-btn);background:var(--accent);color:var(--on-accent);font-size:12.5px;font-weight:500;display:inline-flex;align-items:center;gap:5px;cursor:pointer;flex-shrink:0;transition:background .2s,transform .12s}.vend:focus-visible{outline:2px solid var(--accent-ring,var(--ink));outline-offset:2px}' +
    '.vend:hover{background:var(--danger);color:#fff}.vend:active{transform:scale(.96)}' +
    '.vdock .ib{width:30px;height:30px}.vdock .ib svg{width:16px;height:16px}' +
    '.vmute[aria-pressed=true]{background:var(--ink);color:var(--surface)}' +
    '.foot{font-size:11px;color:var(--ink-3);text-align:center;padding:0 0 10px;flex-shrink:0}' +

    // While a call is live, a soft glow in the brand colours around the sheet
    '@property --ang{syntax:"<angle>";inherits:false;initial-value:0deg}' +
    '.glow{position:absolute;inset:0;border-radius:inherit;pointer-events:none;z-index:3;padding:1.5px;opacity:0;transition:opacity .3s;' +
      'background:conic-gradient(from var(--ang),var(--brand),var(--brand-2),transparent 40%,transparent 60%,var(--brand));' +
      '-webkit-mask:linear-gradient(#000 0 0) content-box,linear-gradient(#000 0 0);-webkit-mask-composite:xor;mask:linear-gradient(#000 0 0) content-box exclude,linear-gradient(#000 0 0);animation:spin 4s linear infinite}' +
    '.voicing .glow{opacity:calc(.3 + var(--lvl,0) * .6)}.voicing.s-paused .glow,.voicing.s-error .glow{opacity:0}' +
    '@keyframes spin{to{--ang:360deg}}' +

    // Phone: a full-screen sheet from the bottom
    '@media (min-width:600px){.head .x{display:none}}' + // the round button below the chat closes it; phones keep one in the header, where that button is hidden behind the sheet
    '@media (max-width:599px){' +
      '.wrap:not(.inline) .panel{left:0;right:0;bottom:0;top:0;width:100vw;max-width:100vw;height:100dvh;border-radius:0;transform:translateY(100%);opacity:1;transition:transform .32s var(--ease-drawer),visibility 0s .32s}' +
      '.wrap.open:not(.inline) .panel{transform:none;transition:transform .42s var(--ease-drawer),visibility 0s}' +
      '.open .launch{opacity:0;pointer-events:none}.field textarea{font-size:16px}' +
      '.wrap:not(.inline) .head{padding-top:calc(14px + env(safe-area-inset-top))}.dock{padding-bottom:max(12px,env(safe-area-inset-bottom))}' +
      '.launch{bottom:max(var(--oy),env(safe-area-inset-bottom))}}' +
    // Small phones: the labelled pill alone takes ~two thirds of a 360px screen, so it shrinks to the round icon (its aria-label still names it)
    '@media (max-width:480px){.launch.label{padding:8px}.launch .ll{display:none}}' +

    // Reduced motion: feedback stays, movement goes
    '@media (prefers-reduced-motion:reduce){.panel,.wrap.open .panel,.launch{transition:opacity .12s linear!important;transform:none!important}' +
      '.hero,.bot,.me,.card,.prod,.receipt,.pill,.vdock,.think{animation:fade .12s linear both!important}' +
      '.think::before,.think::after,.think i,.bot.streaming::after{animation:none}.glow{animation:none}}' +
    '@media (forced-colors:active){.card,.prod,.field,.vdock,.m{border:1px solid CanvasText}.glow{display:none}}';

  root.innerHTML =
    '<style>' + BASE_CSS + '</style><style class="custom"></style>' +
    '<div class="wrap right' + (inlineHost ? ' inline open' : '') + '">' +
    (inlineHost ? '' : '<button class="launch" aria-expanded="false" aria-controls="wpos-sa-panel" aria-label="Open chat"><span class="oimg" aria-hidden="true"></span><span class="lic" aria-hidden="true"></span><span class="ll"></span><span class="shut">' + svg(I.down, 22) + '</span></button>') +
    '<div class="panel" id="wpos-sa-panel" role="dialog" aria-modal="false" aria-labelledby="wpos-sa-title">' +
    '<div class="glow" aria-hidden="true"></div>' +
    '<div class="head"><span class="oimg" aria-hidden="true"></span><div class="ttl"><b class="title" id="wpos-sa-title">Assistant</b><span class="sub">AI assistant · replies instantly</span></div>' +
      (inlineHost ? '' : '<button class="ib x" type="button" aria-label="Minimise chat">' + svg(I.down, 18) + '</button>') + '</div>' +
    '<div class="log" role="log" aria-live="off" aria-label="Conversation"></div>' +
    '<div class="dock">' +
      '<div class="composer"><button class="cb talkbtn" type="button" aria-label="Talk" hidden>' + svg(ICONS.phone, 19) + '</button>' +
        '<div class="field"><textarea rows="1" placeholder="Type a message…" aria-label="Message" maxlength="2000"></textarea>' +
        '<button class="cb go" type="button" aria-label="Send" disabled>' + svg(I.up, 17) + '</button></div></div>' +
      '<div class="vdock" role="group" aria-label="Voice call">' +
        '<button class="orb" type="button" aria-label="Voice"><canvas aria-hidden="true"></canvas></button>' +
        '<div class="vcap"><span class="vlabel"><i></i><b>Connecting</b></span><div class="vtext" aria-hidden="true"></div></div>' +
        '<button class="ib vkbd" type="button" aria-pressed="false" aria-label="Type a message">' + svg(I.kbd, 20) + '</button>' +
        '<button class="ib vmute" type="button" aria-pressed="false" aria-label="Mute microphone">' + svg(I.mic, 20) + '</button>' +
        '<button class="vend" type="button" aria-label="End call">' + svg(I.end, 18) + '<span>End</span></button>' +
      '</div>' +
    '</div>' +
    '<div class="foot" hidden>Powered by WPOS</div>' +
    '<div class="sr" aria-live="polite" aria-atomic="true"></div>' +
    '</div></div>';

  var wrap = root.querySelector('.wrap');
  var panel = root.querySelector('.panel');
  // Inline embeds (block, Elementor widget, shortcode) choose their own height.
  if (inlineHost && inlineHost.getAttribute('data-height')) {
    wrap.style.setProperty('--h', Math.max(360, Math.min(900, parseInt(inlineHost.getAttribute('data-height'), 10) || 520)) + 'px');
  }
  var log = root.querySelector('.log');
  var input = root.querySelector('textarea');
  var sendBtn = root.querySelector('.go');
  var micBtn = root.querySelector('.talkbtn');
  var announcer = root.querySelector('.sr[aria-live]');
  function announce(text) { announcer.textContent = ''; setTimeout(function () { announcer.textContent = String(text || '').slice(0, 600); }, 30); }

  // ---- Theme -----------------------------------------------------------------
  var HEX = /^#[0-9a-fA-F]{6}$/;
  function hex(v, d) { return typeof v === 'string' && HEX.test(v) ? v : d; }
  function num(v, d) { return typeof v === 'number' && isFinite(v) ? v : d; }
  var KEBAB = { brand2: 'brand-2', brand3: 'brand-3', surface2: 'surface-2', surface3: 'surface-3', lineStrong: 'line-strong', ink2: 'ink-2', ink3: 'ink-3', accent2: 'accent-2', onAccent: 'on-accent', accentText: 'accent-text', accentRing: 'accent-ring', accentStrong: 'accent-strong', accentSoft: 'accent-soft', accentSoft2: 'accent-soft-2' };

  // The icon the owner picked also marks the voice buttons inside the chat (none / unset = the phone).
  function chatGlyph(t) {
    var n = t && t.launcher_icon;
    return n && n !== 'none' && Object.prototype.hasOwnProperty.call(ICONS, n) ? ICONS[n] : ICONS.phone;
  }

  // Fonts the Appearance tab offers. Nothing is fetched from Google Fonts (no visitor data
  // leaves the page for a font): the picked family applies when the page or the visitor's
  // system already has it, otherwise the stack falls back to the inherited/system font.
  function loadFont() {}

  function applyTheme(a) {
    var t = (a && a.theme) || {};
    var accent = hex(t.accent, hex(a && a.accent_color, '#3b5bdb'));
    // Light or dark: the owner's choice, else a dark panel colour they picked, else the page.
    var dark = t.mode === 'dark' || (t.mode !== 'light' && (HEX.test(t.panel_bg || '') && t.panel_bg.toLowerCase() !== '#ffffff' ? lum(t.panel_bg) < 0.18 : hostIsDark()));
    var p = palette(accent, dark);
    // The owner picked an accent: buttons and their own bubbles wear it (as the settings preview shows),
    // instead of the neutral black/white used when nothing was chosen.
    if (HEX.test(t.accent || '') || HEX.test((a && a.accent_color) || '')) {
      p.accent = accent; p.accentStrong = 'color-mix(in srgb, ' + accent + ' 85%, #000)'; p.onAccent = lum(accent) < 0.4 ? '#ffffff' : '#0a0a0a';
      p.accentText = accent; p.accentRing = accent;
    }
    for (var k in p) wrap.style.setProperty('--' + (KEBAB[k] || k), p[k]);
    wrap.classList.toggle('dark', dark);
    // The orb is the agent's face: the owner's avatar picture, else the brand orb.
    state.colors = { brand: p.brand, brand2: p.brand2, brand3: p.brand3 };
    var key = t.avatar_url && /^https?:\/\//.test(t.avatar_url) ? 'img:' + t.avatar_url : 'orb:' + p.brand;
    if (state.orbKey !== key) {
      state.orbKey = key;
      var src = key.indexOf('img:') === 0 ? t.avatar_url : orbImage(state.colors, 96);
      if (src) wrap.style.setProperty('--orb-img', 'url("' + src.replace(/"/g, '%22') + '")');
    }
    var scale = num(t.font_size, 15) / 15;
    var vars = {
      '--fs': (15 * Math.max(0.9, Math.min(1.15, scale))) + 'px',
      '--ff': t.font_family === 'inherit' ? 'inherit' : (t.font_family || 'ui-sans-serif,system-ui,-apple-system,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif'),
      '--fz': Math.max(0.8, Math.min(1.2, num(t.font_size, 15) / 15)), '--w': Math.max(300, num(t.width, 400)) + 'px', '--h': num(t.height, 580) + 'px',
      '--ox': num(t.offset_x, 20) + 'px', '--oy': num(t.offset_y, 20) + 'px', '--ls': num(t.launcher_size, 56) + 'px', '--lh': Math.max(36, num(t.launcher_size, 56) - 8) + 'px'
    };
    for (var v in vars) if (!(v === '--h' && inlineHost && wrap.style.getPropertyValue('--h'))) wrap.style.setProperty(v, vars[v]);
    // Roundness: the window, bubbles, buttons and inputs follow the one slider (unset = the built-in 20/14/18/10).
    var rad = typeof t.radius === 'number' && isFinite(t.radius) ? Math.max(0, Math.min(28, t.radius)) : null;
    var rv = { '--r-sheet': rad, '--r-bubble': rad === null ? null : Math.round(rad * 0.7), '--r-btn': rad === null ? null : Math.round(rad * 0.9), '--r-input': rad === null ? null : Math.round(rad * 0.5) };
    for (var rk in rv) { if (rv[rk] === null) wrap.style.removeProperty(rk); else wrap.style.setProperty(rk, rv[rk] + 'px'); }
    // Colours the accent does not cover: the window background, and the chat button's background / icon+label.
    var pbg = hex(t.panel_bg, '');
    if (pbg) {
      // A window colour of the owner's: every grey is rebuilt from the text colour over THAT colour, so
      // subtitles, notices, borders and the footer stay readable on pink as much as on white or black.
      var pv = { '--surface': pbg, '--ink-2': 'color-mix(in srgb, var(--ink) 78%, var(--surface))', '--ink-3': 'color-mix(in srgb, var(--ink) 62%, var(--surface))',
        '--surface-2': 'color-mix(in srgb, var(--ink) 5%, var(--surface))', '--surface-3': 'color-mix(in srgb, var(--ink) 9%, var(--surface))',
        '--line': 'color-mix(in srgb, var(--ink) 16%, var(--surface))', '--line-strong': 'color-mix(in srgb, var(--ink) 28%, var(--surface))' };
      for (var pk in pv) wrap.style.setProperty(pk, pv[pk]);
    }
    var lb = hex(t.launcher_bg, ''), lt = hex(t.launcher_text, '');
    var ltx = lt || (lb ? (lum(lb) < 0.18 ? '#ffffff' : '#0a0a0a') : '');
    var lv = { '--lbg': lb, '--ltx': ltx, '--lic-bg': lb ? 'transparent' : '', '--lic-fg': ltx };
    for (var lk in lv) { if (lv[lk]) wrap.style.setProperty(lk, lv[lk]); else wrap.style.removeProperty(lk); }
    loadFont(t.font_family);
    if (t.font_family === 'inherit') host.style.fontFamily = 'inherit';
    wrap.classList.toggle('left', t.position === 'left');
    wrap.classList.toggle('right', t.position !== 'left');

    var name = (a && a.name) || 'Assistant';
    var tb = root.querySelector('.talkbtn');
    if (tb) tb.innerHTML = svg(chatGlyph(t), 19);
    var launch = root.querySelector('.launch');
    if (launch) {
      var label = t.launcher_label || (a && a.name ? 'Talk to ' + a.name : '');
      launch.querySelector('.ll').textContent = label;
      launch.classList.toggle('label', !!label);
      // Chat button icon: unset keeps the agent's avatar; a named icon replaces it; "none" is label only (never an empty button).
      // Colours asked for but no icon picked: show the chat bubble, so the button colours have an icon to colour.
      var iconName = t.launcher_icon || (hex(t.launcher_bg, '') || hex(t.launcher_text, '') ? 'chat' : '');
      var glyph = Object.prototype.hasOwnProperty.call(ICONS, iconName) ? ICONS[iconName] : '';
      launch.querySelector('.lic').innerHTML = glyph ? svg(glyph, 20) : '';
      launch.classList.toggle('ic', !!glyph);
      launch.classList.toggle('noic', iconName === 'none' && !!label);
      launch.setAttribute('aria-label', label || 'Open chat'); // keep in sync with close() below
    }
    root.querySelector('.title').textContent = name;
    root.querySelector('.sub').textContent = t.subtitle || 'AI assistant · replies instantly';
    input.placeholder = t.placeholder || 'Type a message…';
    // Credit links are opt-in (WordPress.org guideline 10): shown only when the owner switched it on.
    root.querySelector('.foot').hidden = t.show_branding !== true;
    root.querySelector('.custom').textContent = (a && typeof a.custom_css === 'string') ? a.custom_css : '';
    state.theme = t;
    reservePageSpace(num(t.launcher_size, 56) + num(t.offset_y, 20) + 16);
  }
  // The launcher floats over the page, so on its own it would sit on whatever is at the bottom
  // (footer links). End the page with an empty spacer as tall as the launcher so the visitor can
  // always scroll that content clear of it. A spacer, not body padding: the host page's own
  // (responsive) body styles stay untouched. One element, resized on a theme change.
  var pageSpacer = null;
  function reservePageSpace(px) {
    if (inlineHost || !document.body) return;
    if (!pageSpacer) {
      pageSpacer = document.createElement('div');
      pageSpacer.setAttribute('aria-hidden', 'true');
      pageSpacer.setAttribute('data-wpos-agent-spacer', '');
      pageSpacer.style.cssText = 'display:block;width:100%;margin:0;padding:0;border:0;pointer-events:none;';
      document.body.appendChild(pageSpacer);
    }
    pageSpacer.style.height = px + 'px';
  }
  applyTheme(CFG.appearance || {});

  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text !== undefined) n.textContent = text;
    return n;
  }

  // ---- Scrolling --------------------------------------------------------------
  // Follow new content while the visitor's last message stays in view; after that
  // the answer grows below and a pill offers to jump (never chase the stream past
  // what they are reading).
  var pill = null;
  function scroll(force) {
    var max = log.scrollHeight - log.clientHeight;
    if (force || !state.anchor) { log.scrollTop = max; hidePill(); return; }
    var stop = Math.max(0, state.anchor.offsetTop - 12);
    if (max <= stop) { log.scrollTop = max; hidePill(); return; }
    if (log.scrollTop < stop) log.scrollTop = stop;
    if (max - log.scrollTop > 40) showPill();
  }
  function showPill() {
    if (pill) return;
    pill = el('button', 'pill'); pill.type = 'button';
    pill.innerHTML = svg(I.arrowDown, 14); pill.appendChild(document.createTextNode('New message'));
    pill.onclick = function () { state.anchor = null; log.scrollTo({ top: log.scrollHeight, behavior: 'smooth' }); hidePill(); };
    root.querySelector('.dock').appendChild(pill);
  }
  function hidePill() { if (pill) { pill.remove(); pill = null; } }
  log.addEventListener('scroll', function () {
    wrap.classList.toggle('scrolled', log.scrollTop > 4);
    if (pill && log.scrollHeight - log.clientHeight - log.scrollTop < 40) { hidePill(); state.anchor = null; }
  }, { passive: true });

  // Safe rendering: text only, plus **bold** and http(s) links.
  function render(node, text) {
    node.textContent = '';
    var re = /(\*\*[^*]+\*\*|\[[^\]]+\]\((https?:\/\/[^\s)]+)\)|https?:\/\/[^\s)]+)/g;
    var last = 0, m;
    while ((m = re.exec(text))) {
      if (m.index > last) node.appendChild(document.createTextNode(text.slice(last, m.index)));
      var tok = m[0];
      if (tok.indexOf('**') === 0) { node.appendChild(el('strong', '', tok.slice(2, -2))); }
      else {
        var md = /^\[([^\]]+)\]\((.+)\)$/.exec(tok);
        // A bare URL ending a sentence ("see https://x.com/a.") keeps its
        // trailing punctuation as text, not as part of the address.
        var tail = md ? '' : (/[.,;:!?'"\]>]+$/.exec(tok) || [''])[0];
        if (tail) tok = tok.slice(0, -tail.length);
        var href = md ? md[2] : tok;
        // This site's pages and https links elsewhere are clickable (PG-088).
        // Off-site links name their host so a planted [label](url) cannot pass
        // as a page of this site; plain http off-site stays text, and only
        // http(s) can match the pattern, so javascript:/data: never link. With
        // an owner allowlist (CFG.linkDomains) other hosts stay text too.
        var own = sameSite(href), host = own ? '' : httpsHost(href);
        if (own || host) {
          var a = el('a');
          a.href = href; a.target = '_blank';
          a.textContent = md ? md[1] + (host ? ' (' + host + ')' : '') : tok;
          // ugc: off-site addresses come from model output visitors and site
          // content can steer.
          a.rel = own ? 'noopener nofollow' : 'noopener noreferrer nofollow ugc';
          node.appendChild(a);
        } else {
          node.appendChild(document.createTextNode(md ? md[1] + ' (' + href + ')' : tok));
        }
        if (tail) node.appendChild(document.createTextNode(tail));
      }
      last = m.index + m[0].length;
    }
    if (last < text.length) node.appendChild(document.createTextNode(text.slice(last)));
  }

  function addMsg(who, text) {
    if (who === 'me' && newBtn) newBtn.hidden = false;
    var n = el('div', 'm ' + who);
    render(n, text);
    log.appendChild(n); scroll();
    if (who === 'bot' && !state.restoring) announce(text);
    return n;
  }

  // ---- Backend --------------------------------------------------------------
  function loadAgent() {
    if (state.agent) return Promise.resolve(state.agent);
    return fetch(CFG.apiBase + '/public/agents/' + encodeURIComponent(CFG.agentId))
      .then(function (r) { if (!r.ok) throw new Error('agent'); return r.json(); })
      .then(function (a) {
        state.agent = a;
        applyTheme(a);
        setupVoice(a);
        if (a.disclosure) log.insertBefore(el('p', 'disc', a.disclosure), log.firstChild);
        return restoreHistory().then(function () {
          // A visitor who already sent something skips the welcome.
          if (!state.conversationId && !log.querySelector('.m')) { showHero(a); showSuggestions((a.theme && a.theme.suggestions) || []); }
          return a;
        });
      });
  }

  // The config is loaded once per page, so an owner's saved change would wait for a reload. Re-read it
  // each time the chat is opened (and when the tab comes back), bypassing the 60 s browser cache, and
  // repaint only if something changed.
  var lastRefresh = 0;
  function refreshAgent() {
    var now = Date.now();
    if (now - lastRefresh < (state.agent ? 3000 : 30000)) return;
    lastRefresh = now;
    fetch(CFG.apiBase + '/public/agents/' + encodeURIComponent(CFG.agentId) + '?_=' + now, { cache: 'no-store' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (a) {
        if (!a) return;
        if (!state.agent) { applyTheme(a); return; } // not opened yet: just repaint the button
        var sig = function (x) { return JSON.stringify([x.name, x.accent_color, x.theme, x.custom_css]); };
        var changed = sig(a) !== sig(state.agent);
        state.agent = a;
        if (changed) {
          applyTheme(a);
          // Still on the welcome screen: redraw it so a new greeting, avatar or starter questions show too.
          var hero = log.querySelector('.hero');
          if (hero && !state.conversationId && !log.querySelector('.m') && !state.busy) {
            if (heroOrb) { heroOrb.destroy(); heroOrb = null; }
            hero.remove();
            showHero(a); showSuggestions((a.theme && a.theme.suggestions) || []);
          }
        }
      })
      .catch(function () { /* keep what is shown */ });
  }
  // Only once the visitor has opened the chat: nothing is requested from the WPOS API
  // for a visitor who never opens it.
  document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'visible' && state.agent) refreshAgent(); });

  // ---- A fresh start ------------------------------------------------------------
  // The conversation is kept for the tab (so a reload continues it); this begins a
  // new one: any call ends, the thread clears and the welcome comes back.
  var newBtn = null; // the New conversation button was removed
  function newChat() {
    stopVoice();
    state.turnSeq = (state.turnSeq || 0) + 1; // a reply still streaming no longer owns the panel
    state.busy = false; state.openCard = null; state.anchor = null; state.conversationId = null;
    persist(); hidePill();
    if (heroOrb) { heroOrb.destroy(); heroOrb = null; }
    log.textContent = '';
    var a = state.agent;
    if (a) {
      if (a.disclosure) log.appendChild(el('p', 'disc', a.disclosure));
      showHero(a); showSuggestions((a.theme && a.theme.suggestions) || []);
    }
    setSendable();
    if (!isPhone()) input.focus();
    announce('New conversation');
  }

  var heroOrb = null;
  /** The first screen: who this is and what it can do, not a wall of text. */
  function showHero(a) {
    var g = String(a.greeting || ('Hi, I\'m ' + (a.name || 'the assistant') + '. How can I help?')).trim();
    var first = (/^.+?[.!?](\s|$)/.exec(g) || [g])[0].trim(), rest = g.slice(first.length).trim();
    var hero = el('div', 'hero');
    // The big orb; with voice on, a call button sits in it (one tap to talk).
    var v = a.voice, voiceOn = !!(v && v.enabled && CFG.voiceScript);
    var big = el(voiceOn ? 'button' : 'div', 'horb'), cv = document.createElement('canvas');
    cv.setAttribute('aria-hidden', 'true'); big.appendChild(cv);
    if (voiceOn) {
      big.type = 'button'; big.setAttribute('aria-label', v.button_label || ('Talk to ' + (a.name || 'us')));
      var call = el('span', 'call'); call.innerHTML = svg(chatGlyph(state.theme), 22); big.appendChild(call);
      big.onclick = function () { startVoice(); };
    }
    hero.appendChild(big);
    // The owner's avatar picture stands in for the grain orb here too (it is what the header and bubbles already show).
    var av = state.theme && /^https?:///.test(state.theme.avatar_url || '') ? state.theme.avatar_url : '';
    if (av) { cv.style.display = 'none'; big.style.background = 'center/cover url("' + av.replace(/"/g, '%22') + '")'; big.style.borderRadius = '50%'; }
    hero.appendChild(el('h2', '', first));
    if (rest) hero.appendChild(el('p', '', rest));
    log.appendChild(hero);
    if (heroOrb) heroOrb.destroy();
    heroOrb = av ? null : makeOrb(cv, state.colors, { animate: true, size: 108 });
  }

  /** Once the visitor writes, the welcome has done its job: drop it so the thread uses the room. */
  function dismissHero() {
    var h = log.querySelector('.hero');
    if (!h) return;
    if (heroOrb) { heroOrb.destroy(); heroOrb = null; }
    h.remove();
  }

  // Starter questions the owner chose (one row), and talking one tap away.
  function showSuggestions(list) {
    var v = state.agent && state.agent.voice;
    var voiceOn = !!(v && v.enabled && CFG.voiceScript);
    if ((!list.length && !voiceOn) || root.querySelector('.sugs')) return;
    var box = el('div', 'sugs');
    box.setAttribute('role', 'group'); box.setAttribute('aria-label', 'Suggestions');
    (root.querySelector('.hero') || log).appendChild(box);
    if (voiceOn) {
      var chip = el('button', 'sug talk');
      chip.type = 'button';
      chip.innerHTML = svg(I.wave, 16);
      chip.appendChild(document.createTextNode(v.button_label || 'Talk'));
      chip.onclick = function () { startVoice(); };
      box.appendChild(chip);
    }
    list.slice(0, 4).forEach(function (q) {
      var b = el('button', 'sug', q);
      b.type = 'button';
      b.onclick = function () { box.remove(); send(q); };
      box.appendChild(b);
    });
    scroll(true);
  }

  // After a page load, show the conversation the server is continuing.
  function restoreHistory() {
    if (!state.conversationId) return Promise.resolve();
    return post('/history', { conversation_id: state.conversationId })
      .then(function (r) { return r.ok ? r.json() : { messages: [] }; })
      .then(function (d) {
        if (!d.messages || !d.messages.length) { state.conversationId = null; persist(); return; }
        if (log.querySelector('.m')) return; // already talking in this tab
        state.restoring = true;
        d.messages.forEach(function (m) { addMsg(m.role === 'user' ? 'me' : 'bot', m.content); });
        state.restoring = false;
        // A request still waiting for Confirm (the page was reloaded) is shown again.
        if (d.action && d.action.id) showAction(d.action);
        scroll(true);
      })
      .catch(function () { /* start fresh */ });
  }

  // ---- Bot check before a session (proof of work, or Cloudflare Turnstile) ----------------
  // The site answers with a signed challenge instead of a token; the browser finds a number whose
  // SHA-256 with it starts with `bits` zero bits (~0.3 s), then asks again.
  // Plain-JS SHA-256 for pages without crypto.subtle (it only exists on https and
  // localhost); same digest, used only for the bot check.
  function sha256(str) {
    var K = [0x428a2f98,0x71374491,0xb5c0fbcf,0xe9b5dba5,0x3956c25b,0x59f111f1,0x923f82a4,0xab1c5ed5,0xd807aa98,0x12835b01,0x243185be,0x550c7dc3,0x72be5d74,0x80deb1fe,0x9bdc06a7,0xc19bf174,0xe49b69c1,0xefbe4786,0x0fc19dc6,0x240ca1cc,0x2de92c6f,0x4a7484aa,0x5cb0a9dc,0x76f988da,0x983e5152,0xa831c66d,0xb00327c8,0xbf597fc7,0xc6e00bf3,0xd5a79147,0x06ca6351,0x14292967,0x27b70a85,0x2e1b2138,0x4d2c6dfc,0x53380d13,0x650a7354,0x766a0abb,0x81c2c92e,0x92722c85,0xa2bfe8a1,0xa81a664b,0xc24b8b70,0xc76c51a3,0xd192e819,0xd6990624,0xf40e3585,0x106aa070,0x19a4c116,0x1e376c08,0x2748774c,0x34b0bcb5,0x391c0cb3,0x4ed8aa4a,0x5b9cca4f,0x682e6ff3,0x748f82ee,0x78a5636f,0x84c87814,0x8cc70208,0x90befffa,0xa4506ceb,0xbef9a3f7,0xc67178f2];
    var bytes = new TextEncoder().encode(str), l = bytes.length, n = ((l + 9 + 63) >> 6) << 6, m = new Uint8Array(n);
    m.set(bytes); m[l] = 0x80; var bits = l * 8; m[n - 4] = bits >>> 24; m[n - 3] = (bits >>> 16) & 255; m[n - 2] = (bits >>> 8) & 255; m[n - 1] = bits & 255;
    var h = [0x6a09e667,0xbb67ae85,0x3c6ef372,0xa54ff53a,0x510e527f,0x9b05688c,0x1f83d9ab,0x5be0cd19], w = new Array(64);
    for (var o = 0; o < n; o += 64) {
      for (var i = 0; i < 16; i++) w[i] = (m[o + i * 4] << 24) | (m[o + i * 4 + 1] << 16) | (m[o + i * 4 + 2] << 8) | m[o + i * 4 + 3];
      for (i = 16; i < 64; i++) {
        var a0 = w[i - 15], a1 = w[i - 2];
        var s0 = ((a0 >>> 7) | (a0 << 25)) ^ ((a0 >>> 18) | (a0 << 14)) ^ (a0 >>> 3), s1 = ((a1 >>> 17) | (a1 << 15)) ^ ((a1 >>> 19) | (a1 << 13)) ^ (a1 >>> 10);
        w[i] = (w[i - 16] + s0 + w[i - 7] + s1) | 0;
      }
      var A = h[0], B = h[1], C = h[2], D = h[3], E = h[4], F = h[5], G = h[6], H = h[7];
      for (i = 0; i < 64; i++) {
        var S1 = ((E >>> 6) | (E << 26)) ^ ((E >>> 11) | (E << 21)) ^ ((E >>> 25) | (E << 7)), ch = (E & F) ^ (~E & G);
        var t1 = (H + S1 + ch + K[i] + w[i]) | 0, S0 = ((A >>> 2) | (A << 30)) ^ ((A >>> 13) | (A << 19)) ^ ((A >>> 22) | (A << 10)), mj = (A & B) ^ (A & C) ^ (B & C);
        var t2 = (S0 + mj) | 0; H = G; G = F; F = E; E = (D + t1) | 0; D = C; C = B; B = A; A = (t1 + t2) | 0;
      }
      h[0] = (h[0] + A) | 0; h[1] = (h[1] + B) | 0; h[2] = (h[2] + C) | 0; h[3] = (h[3] + D) | 0; h[4] = (h[4] + E) | 0; h[5] = (h[5] + F) | 0; h[6] = (h[6] + G) | 0; h[7] = (h[7] + H) | 0;
    }
    var out = new Uint8Array(32);
    for (i = 0; i < 8; i++) { out[i * 4] = h[i] >>> 24; out[i * 4 + 1] = (h[i] >>> 16) & 255; out[i * 4 + 2] = (h[i] >>> 8) & 255; out[i * 4 + 3] = h[i] & 255; }
    return out;
  }
  function solvePow(challenge, bits) {
    var enc = new TextEncoder(), n = 0;
    function ok(buf) { var b = new Uint8Array(buf), full = bits >> 3, rest = bits & 7; for (var i = 0; i < full; i++) { if (b[i]) return false; } return !rest || (b[full] >> (8 - rest)) === 0; }
    if (!(window.crypto && crypto.subtle)) {
      // Synchronous fallback, in slices so the page stays responsive.
      return new Promise(function (res) {
        (function slice() {
          for (var end = n + 4000; n < end; n++) { if (ok(sha256(challenge + ':' + n).buffer)) { res(String(n)); return; } }
          if (n > 4e6) res(null); else setTimeout(slice, 0);
        })();
      });
    }
    function round() {
      var jobs = [];
      for (var i = 0; i < 256; i++) { (function (k) { jobs.push(crypto.subtle.digest('SHA-256', enc.encode(challenge + ':' + k)).then(function (h) { return ok(h) ? k : -1; })); })(n++); }
      return Promise.all(jobs).then(function (r) { for (var i = 0; i < r.length; i++) { if (r[i] >= 0) return String(r[i]); } return n > 4e6 ? null : round(); });
    }
    return round();
  }
  var turnstileLoad = null;
  function turnstileToken(siteKey) {
    turnstileLoad = turnstileLoad || new Promise(function (res, rej) {
      if (window.turnstile) { res(); return; }
      var s = document.createElement('script'); s.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit'; s.async = true;
      s.onload = function () { res(); }; s.onerror = function () { turnstileLoad = null; rej(new Error('bot_check')); }; document.head.appendChild(s);
    });
    return turnstileLoad.then(function () {
      return new Promise(function (res, rej) {
        var box = document.createElement('div'); box.style.cssText = 'position:fixed;bottom:12px;left:50%;transform:translateX(-50%);z-index:2147483002';
        document.body.appendChild(box);
        window.turnstile.render(box, { sitekey: siteKey, appearance: 'interaction-only',
          callback: function (t) { res(t); setTimeout(function () { box.remove(); }, 300); },
          'error-callback': function () { box.remove(); rej(new Error('bot_check')); },
          'timeout-callback': function () { box.remove(); rej(new Error('bot_check')); },
          'expired-callback': function () { box.remove(); rej(new Error('bot_check')); } });
      });
    });
  }
  /** POST the session request; pass the site's bot check first when it asks for one. */
  function sessionRequest(url, headers, body) {
    function post() { return fetch(url, { method: 'POST', headers: headers, credentials: 'same-origin', body: JSON.stringify(body) }); }
    var bc = CFG.botCheck || {};
    var pre = bc.mode === 'turnstile' && !body.previous ? turnstileToken(bc.site_key).then(function (t) { body.turnstile = t; }) : Promise.resolve();
    return pre.then(post).then(function (r) {
      if (r.status !== 200 && r.status !== 403) return r;
      return r.clone().json().catch(function () { return {}; }).then(function (d) {
        if (d && d.token) return r;
        var c = (d && (d.bot_check || (d.data && d.data.bot_check))) || null;
        if (c && c.mode === 'proof_of_work') {
          return solvePow(c.challenge, c.bits).then(function (sol) { if (sol === null) return r; body.pow = { challenge: c.challenge, solution: sol }; return post(); });
        }
        if (c && c.mode === 'turnstile' && !body.turnstile) return turnstileToken(c.site_key).then(function (t) { body.turnstile = t; return post(); });
        return r;
      });
    });
  }

  var sessionPending = null;
  function session(force) {
    if (!force && state.token && state.tokenExp > Date.now() / 1000 + 60) return Promise.resolve(state.token);
    // Opening the panel and sending can both ask: one request (and one bot check).
    if (!force && sessionPending) return sessionPending;
    sessionPending = newSession();
    sessionPending.then(function () { sessionPending = null; }, function () { sessionPending = null; });
    return sessionPending;
  }
  function newSession() {
    var headers = { 'Content-Type': 'application/json' };
    if (CFG.restNonce) headers['X-WP-Nonce'] = CFG.restNonce;
    return sessionRequest(CFG.sessionUrl, headers, { agent_id: CFG.agentId, post_id: CFG.postId || 0, previous: state.token || state.prevToken || '' })
      .then(function (r) { if (!r.ok) throw new Error('session'); return r.json(); })
      .then(function (d) { if (!d || !d.token) throw new Error('session'); return d; })
      .then(function (d) {
        state.token = d.token; state.tokenExp = Math.floor(Date.now() / 1000) + (d.expires_in || 1800); persist();
        return d.token;
      });
  }

  function post(path, body, retried, signal) {
    return session(false).then(function (token) {
      body.agent_id = CFG.agentId;
      return fetch(CFG.apiBase + path, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Authorization: 'Bearer ' + token },
        body: JSON.stringify(body),
        signal: signal
      }).then(function (r) {
        if (r.status === 401 && !retried) { state.prevToken = state.token; state.token = null; return session(true).then(function () { return post(path, body, true, signal); }); }
        return r;
      });
    });
  }


  // ---- A turn -----------------------------------------------------------------
  /** "Thinking…" that shimmers, shown only if the answer takes longer than 250 ms. */
  /** Typing dots in a grey bubble; a short label when a lookup runs or it takes a while. */
  function thinking(label) {
    var t = el('div', 'think');
    t.setAttribute('aria-hidden', 'true');
    t.set = function (txt) { t.dataset.custom = '1'; t.className = 'think labelled'; t.textContent = ''; t.appendChild(el('i')); t.appendChild(document.createTextNode(txt)); };
    if (label) t.set(label); else t.appendChild(el('i'));
    var slow = setTimeout(function () { if (t.isConnected && !t.dataset.custom) t.set('Still working on it…'); }, 6000);
    t.done = function () { clearTimeout(slow); t.remove(); };
    return t;
  }

  // voiceH (voice mode): the reply is also spoken; its audio and text go to the
  // voice runtime as they arrive. Returns { abort } so talking over it stops it.
  // userNode: the visitor's spoken words already in the thread (voice).
  function send(text, voiceH, userNode) {
    if ((state.busy && !voiceH) || !text) return;
    var aborter = window.AbortController ? new AbortController() : null;
    var sugs = root.querySelector('.sugs'); if (sugs) sugs.remove();
    dismissHero();
    state.busy = true; setSendable();
    if (newBtn) newBtn.hidden = false;
    // A spoken yes/no only answers a card from the turn that showed it.
    state.openCard = null;
    var seq = state.turnSeq = (state.turnSeq || 0) + 1, failed = false;
    var me = userNode || addMsg('me', text);
    if (userNode) { userNode.classList.remove('ghost'); render(userNode, text); }
    state.anchor = me;
    var status = thinking(); log.appendChild(status); scroll();
    var bot = null, buffer = '', answer = '', pendingAction = null, pendingProducts = null, pendingClient = [], pendingCards = null, pendingSources = null;
    // What this browser did since the last message, so the assistant knows (e.g. "out of stock").
    var events = state.clientEvents.splice(0, 5);

    post('/chat', { message: text, conversation_id: state.conversationId, page: { url: location.href, title: document.title }, client_events: events, voice: !!voiceH }, false, aborter && aborter.signal)
      .then(function (r) {
        if (r.status === 429) throw new Error('slow');
        if (!r.ok || !r.body) throw new Error('chat');
        var reader = r.body.getReader(), dec = new TextDecoder();
        function pump() {
          return reader.read().then(function (res) {
            if (res.done) return;
            buffer += dec.decode(res.value, { stream: true });
            var parts = buffer.split('\n\n'); buffer = parts.pop();
            parts.forEach(function (chunk) {
              var ev = /^event: (.+)$/m.exec(chunk), dt = /^data: (.*)$/m.exec(chunk);
              if (!ev || !dt) return;
              var data; try { data = JSON.parse(dt[1]); } catch (e) { return; }
              handle(ev[1], data);
            });
            return pump();
          });
        }
        function handle(type, data) {
          if (type === 'meta') { state.conversationId = data.conversation_id; persist(); rememberConversation(); }
          else if (type === 'status') { status.set(data.tool === 'search_site' ? 'Searching the site…' : 'Working on it…'); }
          else if (type === 'delta') {
            if (!bot) { status.done(); bot = el('div', 'm bot streaming'); log.appendChild(bot); }
            answer += data.text; render(bot, answer); scroll();
            if (voiceH) voiceH.text(data.text);
          }
          else if (type === 'audio') { if (voiceH) voiceH.audio(data); }
          else if (type === 'voice_unavailable' || type === 'voice_error') { if (voiceH) voiceNote(); }
          else if (type === 'citations') { pendingSources = data.items || []; }
          // Shown once the reply is complete, so the card sits below the text that explains it.
          else if (type === 'action') { pendingAction = data; }
          // Things the assistant does in this browser (cart, coupons, a page to open): after the reply.
          else if (type === 'client') { pendingClient.push(data); }
          else if (type === 'cards') { pendingCards = (pendingCards || []).concat(data.items || []); }
          else if (type === 'products') {
            // Several lookups in one answer: show them all, once each.
            (data.items || []).forEach(function (it) {
              pendingProducts = pendingProducts || [];
              if (!pendingProducts.some(function (x) { return x.url === it.url; })) pendingProducts.push(it);
            });
          }
          else if (type === 'fallback') { if (data.reason === 'busy') addMsg('bot', 'Lots of questions right now. Please try again in a minute.'); else { fallbackNote(data.reason); showForm(data.reason); } }
        }
        return pump();
      })
      .catch(function (e) {
        if (e && e.name === 'AbortError') { aborted = true; return; } // talked over: nothing to show
        addMsg('bot', e.message === 'slow' ? 'You are sending messages quickly. Please wait a moment.' : 'Sorry, something went wrong.');
        if (e.message !== 'slow' && !voiceH) showForm('error');
        if (voiceH) { failed = true; voiceH.fail(); }
      })
      .then(function () {
        status.done();
        if (bot) bot.classList.remove('streaming');
        if (seq === state.turnSeq) { state.busy = false; setSendable(); }
        // Talked over: the newer turn owns the panel; this one shows nothing more.
        if (aborted) { if (bot) bot.classList.add('cut'); return; }
        if (bot && !voiceH) announce(answer);
        // Spoken answers skip the source links (they read as noise in a call).
        if (pendingSources && pendingSources.length && !voiceH) showSources(pendingSources);
        if (pendingProducts && pendingProducts.length) { showProducts(pendingProducts); pendingProducts = null; }
        if (pendingCards && pendingCards.length) { showCards(pendingCards); pendingCards = null; }
        pendingClient.reduce(function (p, call) { return p.then(function () { return runClient(call); }); }, Promise.resolve());
        if (pendingAction) { showAction(pendingAction); pendingAction = null; }
        scroll();
        if (voiceH) { if (!failed) voiceH.done(); } else if (!isPhone()) input.focus();
      });
    var aborted = false;
    return { abort: function () { aborted = true; if (aborter) aborter.abort(); } };
  }
  function isPhone() { return window.matchMedia && matchMedia('(max-width:599px)').matches; }

  // ---- In-browser actions --------------------------------------------------------
  // The assistant asks; this browser does it on this site, with the visitor's own
  // session (their cart, their login). Only same-site REST routes; the backend and
  // the site refuse checkout, payment and order routes.

  function rememberConversation() {
    // For "sales from chat": an order placed later is linked to this conversation.
    try {
      document.cookie = 'wpos_sa_conv=' + encodeURIComponent(CFG.agentId + '|' + state.conversationId) +
        '; path=/; max-age=' + (30 * 86400) + '; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
    } catch (e) { /* cookies blocked */ }
  }

  function pick(obj, path) {
    return String(path || '').split('.').reduce(function (o, k) { return o && typeof o === 'object' ? o[k] : undefined; }, obj);
  }

  // Like pick, but "*" walks every item of a list: "items.*.key" → ["a1", "b2"].
  function pickAll(obj, path) {
    var parts = String(path || '').split('.');
    function walk(o, i) {
      if (i === parts.length) return o;
      if (o === null || typeof o !== 'object') return undefined;
      if (parts[i] === '*') return Array.isArray(o) ? o.slice(0, 20).map(function (x) { return walk(x, i + 1); }) : undefined;
      return walk(o[parts[i]], i + 1);
    }
    return walk(obj, 0);
  }

  function runClient(call, toolName) {
    var tool = toolName || call.tool || 'action';
    if (call.kind === 'navigate') {
      if (!sameSite(call.url)) return Promise.resolve({ ok: false });
      var go = el('a', 'btn', call.button || 'Open'); go.href = new URL(call.url, location.href).href;
      var box = el('div', 'card'); box.appendChild(go); log.appendChild(box); scroll();
      return Promise.resolve({ ok: true });
    }
    if (!CFG.restBase || !/^\//.test(call.route)) return Promise.resolve({ ok: false });
    var headers = { 'Content-Type': 'application/json', Accept: 'application/json' };
    if (CFG.restNonce) headers['X-WP-Nonce'] = CFG.restNonce;
    var pre = call.nonce
      ? fetch(CFG.restBase + call.nonce.from, { credentials: 'same-origin', headers: CFG.restNonce ? { 'X-WP-Nonce': CFG.restNonce } : {} })
          .then(function (r) { var v = r.headers.get(call.nonce.header); if (v) headers[call.nonce.header] = v; })
      : Promise.resolve();
    var working = typing('Working on it…'); log.appendChild(working); scroll();
    return pre.then(function () {
      return fetch(CFG.restBase + call.route, { method: call.method, credentials: 'same-origin', headers: headers, body: call.method === 'GET' ? undefined : JSON.stringify(call.body || {}) });
    }).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (data) { return { ok: r.ok, data: data }; });
    }).then(function (res) {
      working.remove();
      var ui = call.ui || {};
      var note = res.ok ? (ui.note || 'Done.') : (res.data && res.data.message ? String(res.data.message).replace(/<[^>]+>/g, '') : 'That did not work.');
      var card = el('div', 'card');
      card.appendChild(el('div', '', note));
      if (res.ok && ui.count) {
        var count = pick(res.data, ui.count), total = pick(res.data, ui.total);
        var mu = Number(pick(res.data, ui.minor_unit) || 0), prefix = pick(res.data, ui.prefix) || '';
        if (total !== undefined && mu) total = (Number(total) / Math.pow(10, mu)).toFixed(mu);
        card.appendChild(el('div', 'sub', count + (Number(count) === 1 ? ' item' : ' items') + (total !== undefined ? ' · ' + prefix + total : '')));
      }
      if (res.ok && ui.link && sameSite(ui.link)) { var a = el('a', 'btn', ui.link_label || 'Open'); a.href = new URL(ui.link, location.href).href; card.appendChild(a); }
      log.appendChild(card); scroll(); announce(note);
      // The few fields the skill asked to report (e.g. cart item keys), so the assistant can act on them next.
      var reported = '';
      if (res.ok && ui.report && ui.report.length) {
        var out = {};
        ui.report.forEach(function (path) { out[path] = pickAll(res.data, path); });
        reported = JSON.stringify(out).slice(0, 600);
      }
      state.clientEvents.push({ tool: tool, ok: !!res.ok, note: (note.slice(0, 150) + (reported ? ' data: ' + reported : '')).slice(0, 760) });
      // Let the theme refresh its own cart count / mini-cart.
      try {
        document.dispatchEvent(new CustomEvent('wpos-agent:client-done', { detail: { tool: tool, ok: res.ok } }));
        if (res.ok && window.jQuery) window.jQuery(document.body).trigger('wc_fragment_refresh');
      } catch (e) { /* ignore */ }
      return { ok: !!res.ok, note: note };
    }).catch(function () {
      working.remove();
      state.clientEvents.push({ tool: tool, ok: false, note: 'network error' });
      addMsg('bot', 'Sorry, that did not work. Please try on the page.');
      return { ok: false, note: 'network error' };
    });
  }

  function typing(label) { return thinking(label); }

  // Generic cards: anything a skill returns with a title and link (recipes, events, courses, products).
  function showCards(items) {
    var row = el('div', 'prods'), seen = {};
    items.forEach(function (c) {
      if (!c || !c.url || seen[c.url] || !sameSite(c.url)) return; seen[c.url] = 1;
      var card = el('div', 'prod');
      card.appendChild(media(/^https?:/.test(c.image || '') ? c.image : '', c.title));
      var body = el('div', 'pb');
      var name = el('a', 'pn', c.title); name.href = c.url; body.appendChild(name);
      if (c.price) body.appendChild(el('div', 'pp', c.price));
      if (c.subtitle) body.appendChild(el('div', 'meta', c.subtitle));
      var acts = el('div', 'acts'), go = el('a', 'btn ghost', 'Open'); go.href = c.url; acts.appendChild(go); body.appendChild(acts);
      card.appendChild(body); row.appendChild(card);
    });
    if (row.childNodes.length) { log.appendChild(row); scroll(); cardArrived(); }
  }

  // Live product cards (price, sale, stock per option) with add-to-cart links on this site.
  function sameSite(url) { try { return new URL(url, location.href).origin === location.origin; } catch (e) { return false; } }
  // Host of an absolute https URL without credentials, else '' (chat links only).
  // When the owner set an allowlist (CFG.linkDomains), only those domains and
  // their subdomains qualify; an empty list allows any https host.
  function httpsHost(url) {
    try {
      var u = new URL(url);
      if (u.protocol !== 'https:' || u.username || u.password) return '';
      var list = Array.isArray(CFG.linkDomains) ? CFG.linkDomains : [];
      if (list.length) {
        var h = u.hostname.toLowerCase(), ok = false;
        for (var i = 0; i < list.length && !ok; i++) {
          var d = String(list[i]).toLowerCase();
          ok = !!d && (h === d || h.slice(-d.length - 1) === '.' + d);
        }
        if (!ok) return '';
      }
      return u.host;
    } catch (e) { return ''; }
  }
  function showProducts(items) {
    var row = el('div', 'prods');
    row.setAttribute('role', 'list'); row.setAttribute('aria-label', 'Products');
    items.forEach(function (p) {
      var card = el('div', 'prod'); card.setAttribute('role', 'listitem');
      card.appendChild(media(p.image && sameSite(p.image) ? p.image : '', p.name));
      var b = el('div', 'pb');
      if (p.url && sameSite(p.url)) { var nm = el('a', 'pn', p.name); nm.href = p.url; b.appendChild(nm); } else b.appendChild(el('div', 'pn', p.name));
      var price = el('div', 'pp', p.price || '');
      if (p.on_sale && p.regular) { var s = el('s', '', String(p.regular)); price.appendChild(s); }
      b.appendChild(price);
      b.appendChild(el('span', 'ps' + (p.in_stock ? (p.stock_left ? ' low' : '') : ' out'),
        p.in_stock ? (p.stock_left ? 'Only ' + p.stock_left + ' left' : 'In stock') : 'Out of stock'));
      (p.options || []).forEach(function (o) {
        var line = el('div', 'po');
        line.appendChild(el('span', '', o.label + (o.price ? ' · ' + o.price : '')));
        if (o.in_stock && o.add_to_cart && sameSite(o.add_to_cart)) { var a = el('a', 'btn', 'Add'); a.href = o.add_to_cart; line.appendChild(a); }
        else line.appendChild(el('span', 'ps out', o.in_stock ? '' : 'Sold out'));
        b.appendChild(line);
      });
      var acts = el('div', 'acts');
      if (p.add_to_cart && sameSite(p.add_to_cart)) { var add = el('a', 'btn', 'Add to cart'); add.href = p.add_to_cart; acts.appendChild(add); }
      if (p.url && sameSite(p.url)) { var v = el('a', 'pv', 'View details'); v.href = p.url; acts.appendChild(v); }
      if (acts.childNodes.length) b.appendChild(acts);
      card.appendChild(b);
      row.appendChild(card);
    });
    log.appendChild(row); scroll(); cardArrived();
  }

  /** A card's image, or a soft tile with the first letter when there is none. */
  function media(src, title) {
    if (src) {
      var img = el('img'); img.src = src; img.alt = ''; img.loading = 'lazy';
      img.onload = function () { img.classList.add('in'); };
      img.onerror = function () { img.replaceWith(media('', title)); };
      return img;
    }
    var ph = el('div', 'ph', String(title || '').trim().charAt(0).toUpperCase()); ph.setAttribute('aria-hidden', 'true');
    return ph;
  }

  function showSources(items) {
    if (!items.length) return;
    var box = el('div', 'src');
    box.setAttribute('aria-label', 'Sources');
    items.forEach(function (s) {
      var a = el('a'); a.href = s.url; a.target = '_blank'; a.rel = 'noopener'; a.title = s.url;
      a.innerHTML = svg(I.link, 12); a.appendChild(el('span', '', s.title || s.url));
      box.appendChild(a);
    });
    log.appendChild(box); scroll();
  }

  /** A finished action collapses into one line with a drawn check. */
  function receipt(text) {
    var r = el('div', 'receipt'), i = el('i');
    i.innerHTML = '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>';
    r.appendChild(i); r.appendChild(el('span', '', text));
    announce(text);
    return r;
  }

  function showAction(action) {
    var f = action.fields || {};
    var generic = !!action.title; // a site action (enrol, book…) rather than a message to the team
    var card = el('div', 'card');
    card.setAttribute('role', 'group');
    var h = el('h4', '', generic ? action.title + '?' : (f.kind === 'handoff' ? 'Send this question to the team?' : 'Send your details to the team?'));
    card.appendChild(h);
    var dl = el('dl');
    var rows = generic ? (action.display || []) : [['Name', f.name], ['Email', f.email], ['Phone', f.phone], ['Message', f.message]];
    rows.forEach(function (p) {
      if (!p[1]) return; dl.appendChild(el('dt', '', p[0])); dl.appendChild(el('dd', '', p[1]));
    });
    if (dl.childNodes.length) card.appendChild(dl);
    var row = el('div', 'row'), ok = el('button', 'btn', generic ? 'Confirm' : 'Send'), no = el('button', 'btn ghost', 'Cancel');
    ok.type = no.type = 'button';
    row.appendChild(ok); row.appendChild(no); card.appendChild(row);
    card.setAttribute('aria-label', h.textContent);
    // On a call, a spoken "yes" or "no" answers the open card.
    state.openCard = { yes: function () { if (!ok.disabled) ok.click(); }, no: function () { if (!no.disabled) no.click(); } };
    ok.onclick = function () {
      state.openCard = null;
      ok.disabled = no.disabled = true;
      ok.textContent = generic ? 'Confirming…' : 'Sending…';
      post('/actions/' + action.id + '/confirm', {}).then(function (r) { return r.json(); }).then(function (d) {
        if (d.ok && d.client) {
          // A browser action: confirmed, now this browser does it and reports back.
          card.remove();
          return runClient(d.client, action.tool).then(function (res) {
            post('/actions/' + action.id + '/result', { ok: !!(res && res.ok), note: (res && res.note) || '' });
          });
        }
        // The receipt goes last: after a spoken "yes" it follows the visitor's words.
        if (d.ok) { card.remove(); log.appendChild(receipt(d.message || (generic ? 'Done.' : 'Sent to the team.'))); scroll(); }
        else card.replaceWith(el('div', 'm bot', d.message || (generic ? 'Sorry, that did not work.' : 'Sorry, that could not be sent. Please try the contact page.')));
      }).catch(function () { card.replaceWith(el('div', 'm bot', 'Sorry, that could not be sent.')); });
    };
    no.onclick = function () {
      state.openCard = null;
      post('/actions/' + action.id + '/cancel', {});
      card.replaceWith(el('div', 'sys', generic ? 'Cancelled' : 'Not sent'));
    };
    log.appendChild(card); scroll(); cardArrived();
  }

  // Say WHY the contact form appeared, so an AI outage never looks like a form that was always there.
  // An interrupted reply already shows its own partial text and a "follow up" prompt, so it gets no extra line.
  function fallbackNote(reason) {
    if (reason === 'interrupted') return;
    addMsg('bot', reason === 'no_answer'
      ? 'I could not find an answer to that.'
      : 'Sorry, I could not answer that right now.');
  }

  // Never a dead end: when the AI cannot answer, the visitor can still reach the team.
  function showForm(reason) {
    if (root.querySelector('.form')) return;
    var card = el('div', 'card');
    card.appendChild(el('h4', '', reason === 'interrupted' ? 'Want the team to follow up?' : 'Leave a message for the team'));
    var form = el('form', 'form');
    function field(tag, ph, type, max) {
      var f = el(tag); f.placeholder = ph; f.setAttribute('aria-label', ph); f.required = true; f.maxLength = max; if (type) f.type = type; return f;
    }
    var name = field('input', 'Your name', '', 120), email = field('input', 'Email', 'email', 200), msg = field('textarea', 'How can we help?', '', 1500);
    msg.rows = 3;
    var btn = el('button', 'btn', 'Send to the team'); btn.type = 'submit';
    [name, email, msg, btn].forEach(function (n) { form.appendChild(n); });
    form.onsubmit = function (e) {
      e.preventDefault(); btn.disabled = true; btn.textContent = 'Sending…';
      post('/message', { name: name.value, email: email.value, message: msg.value })
        .then(function (r) { return r.json(); })
        .then(function (d) { card.replaceWith(d.ok ? receipt('Sent. The team will get back to you.') : el('div', 'm bot', 'Sorry, that could not be sent.')); })
        .catch(function () { btn.disabled = false; btn.textContent = 'Send to the team'; });
    };
    card.appendChild(form); log.appendChild(card); scroll();
  }

  // ---- Composer ---------------------------------------------------------------------
  // One obvious action at a time: empty → Talk is the main button; text → Send is.
  function setSendable() {
    var hasText = !!input.value.trim();
    sendBtn.disabled = !hasText || (state.busy && !state.call);
    micBtn.hidden = micBtn.dataset.on !== '1';
  }
  function grow() { input.style.height = '20px'; input.style.height = Math.min(120, input.scrollHeight) + 'px'; }
  input.addEventListener('input', function () { grow(); setSendable(); });

  // ---- Wiring ---------------------------------------------------------------
  var lockedScroll = null;
  function open() {
    if (state.open && !inlineHost) return;
    state.open = true; wrap.classList.add('open');
    var l = root.querySelector('.launch'); if (l) { l.setAttribute('aria-expanded', 'true'); l.setAttribute('aria-label', 'Close chat'); }
    // A phone gets a full-screen sheet: the page behind stays put.
    if (!inlineHost && isPhone()) { lockedScroll = document.documentElement.style.overflow; document.documentElement.style.overflow = 'hidden'; panel.setAttribute('aria-modal', 'true'); }
    // First open: loadAgent() below is the first request. Later opens re-read the config.
    if (state.agent) refreshAgent();
    // The first request can fail while the site's REST layer is still warming up: retry quietly before
    // telling the visitor anything, and take the notice away again if a later try gets through.
    var tries = 0, note = null;
    (function tryLoad() {
      loadAgent().then(function () { if (note) { note.remove(); note = null; } }, function () {
        if (++tries < 3) { setTimeout(tryLoad, 600 * tries); return; }
        if (!note) { note = addMsg('bot', 'The assistant is unavailable right now.'); }
      });
    })();
    // Start the session (and its bot check) now, not when the first message is sent.
    session(false).catch(function () { /* retried on send */ });
    setTimeout(function () { if (inlineHost) return; if (!isPhone()) input.focus(); else { var c = root.querySelector('.x'); if (c) c.focus(); } }, 60);
  }
  function close() {
    stopVoice(); state.open = false; wrap.classList.remove('open');
    var l = root.querySelector('.launch');
    if (l) { l.setAttribute('aria-expanded', 'false'); var ll = l.querySelector('.ll'); l.setAttribute('aria-label', (ll && ll.textContent) || 'Open chat'); l.focus(); }
    if (lockedScroll !== null) { document.documentElement.style.overflow = lockedScroll; lockedScroll = null; panel.setAttribute('aria-modal', 'false'); }
  }

  // ---- Voice --------------------------------------------------------------------
  // A call in the same thread (assets/site-agents/voice.js does the audio): the
  // composer becomes the voice dock; the visitor's words stream in as a faint
  // bubble that settles when the sentence ends; the answer is written in the
  // thread as it is spoken; cards and confirm cards land as usual.
  var vdock = root.querySelector('.vdock'), orb = root.querySelector('.orb'), orbCanvas = root.querySelector('.orb canvas');
  var vtext = root.querySelector('.vtext'), vlabel = root.querySelector('.vlabel b'), muteBtn = root.querySelector('.vmute');
  var orbR = null, ghost = null, settled = null, callStart = 0, lvlAt = 0, muted = false;
  var LABEL = { connecting: 'Connecting', listening: 'Listening', thinking: 'Thinking', speaking: 'Speaking', paused: 'Paused', ended: 'Call ended', error: 'Voice off' };
  var SAY = { connecting: 'Connecting…', listening: 'Listening', thinking: 'Thinking', paused: 'Paused. Tap the circle to keep talking.' };
  var VOICE_ERRORS = {
    mic_denied: 'Microphone access is blocked. Allow it in your browser to talk, or type instead.',
    no_mic: 'No microphone found. You can type instead.',
    unsupported: 'This browser cannot do voice. Please type instead.',
    monthly_cap: 'Voice is not available right now. You can type instead.',
    slow_down: 'Too many voice calls in a short time. Please try again in a few minutes, or type.',
    voice_unavailable: 'Voice is not available right now. You can type instead.'
  };
  // "Uh," and "um," that speech recognition writes down: not what the visitor meant to say.
  function unfill(t) {
    t = String(t || '').replace(/,?(^|\s)(uh+|uhm+|um+|erm+|hmm+|ah)[,.…]+(?=\s|$)/gi, ' ').replace(/\s{2,}/g, ' ').replace(/^[\s,.]+/, '').trim();
    return t ? t.charAt(0).toUpperCase() + t.slice(1) : t;
  }
  function plainCaption(t) {
    return String(t || '').replace(/\[([^\]]+)\]\([^)]+\)/g, '$1').replace(/https?:\/\/\S+/g, '').replace(/[*_`#>]/g, '').replace(/\s+/g, ' ').trim();
  }
  function setVoiceState(st) {
    state.voiceState = st;
    wrap.className = wrap.className.replace(/\bs-\w+/g, '').trim() + ' s-' + st;
    vlabel.textContent = muted && (st === 'listening' || st === 'speaking') ? 'Muted' : (LABEL[st] || '');
    if (orbR) orbR.setState(st);
    if (SAY[st]) announce(SAY[st]);
    orb.setAttribute('aria-label', st === 'paused' ? 'Keep talking' : st === 'speaking' ? 'Stop speaking' : 'Voice');
    if (st === 'listening' && ghost === null) { vtext.textContent = ''; }
    // A paused call says plainly how to go on; the whole bar (orb, text, mic) resumes it.
    if (st === 'paused') vtext.textContent = 'Tap to resume';
  }
  // Only the sentence being spoken, the earlier part of it dimmed.
  function caption(text) {
    var t = plainCaption(text);
    var parts = t.replace(/([.!?])\s+/g, '$1\u0001').split('\u0001'), cur = parts.pop() || '', prev = parts.length ? parts[parts.length - 1] : '';
    if (!cur && prev) { cur = prev; prev = ''; }
    vtext.textContent = '';
    if (prev && cur.length < 40) vtext.appendChild(el('span', 'old', prev + ' '));
    vtext.appendChild(el('span', '', cur));
  }
  function voiceNote() {
    if (state.voiceNoted) return;
    state.voiceNoted = true;
    log.appendChild(el('div', 'status', 'Voice is unavailable for this reply, so the answer is in text.')); scroll();
  }
  function cardArrived() {
    if (!state.call || !state.voiceCtx) return;
    if (state.voiceState === 'listening') { try { earcon([1320], 0.025, 0.02); } catch (e) { /* fine */ } }
  }
  // Tiny earcons, synthesised: start (rising), end (falling).
  function earcon(freqs, dur, gain) {
    var AC = window.AudioContext || window.webkitAudioContext; if (!AC) return;
    var ctx = state.voiceCtx || (state.voiceCtx = new AC());
    var t = ctx.currentTime, g = ctx.createGain();
    g.connect(ctx.destination);
    g.gain.setValueAtTime(0.0001, t);
    g.gain.exponentialRampToValueAtTime(gain || 0.05, t + 0.01);
    g.gain.exponentialRampToValueAtTime(0.0001, t + freqs.length * (dur || 0.07) + 0.12);
    freqs.forEach(function (f, i) { var o = ctx.createOscillator(); o.type = 'sine'; o.frequency.value = f; o.connect(g); o.start(t + i * ((dur || 0.07) + 0.008)); o.stop(t + (i + 1) * ((dur || 0.07) + 0.008) + 0.1); });
  }
  // Server-sent audio for the greeting (same events as a chat turn).
  function streamTo(path, body, h) {
    var aborter = window.AbortController ? new AbortController() : null, aborted = false;
    post(path, body, false, aborter && aborter.signal).then(function (r) {
      if (!r.ok || !r.body) throw new Error('voice');
      var reader = r.body.getReader(), dec = new TextDecoder(), buf = '';
      function pump() {
        return reader.read().then(function (res) {
          if (res.done) return;
          buf += dec.decode(res.value, { stream: true });
          var parts = buf.split('\n\n'); buf = parts.pop();
          parts.forEach(function (chunk) {
            var ev = /^event: (.+)$/m.exec(chunk), dt = /^data: (.*)$/m.exec(chunk);
            if (!ev || !dt) return;
            var data; try { data = JSON.parse(dt[1]); } catch (e) { return; }
            if (ev[1] === 'audio') h.audio(data); else if (ev[1] === 'delta') h.text(data.text);
          });
          return pump();
        });
      }
      return pump();
    }).then(function () { if (!aborted) h.done(); }, function () { if (!aborted) h.fail(); });
    return { abort: function () { aborted = true; if (aborter) aborter.abort(); } };
  }
  function ghostBubble() {
    if (!ghost) { ghost = el('div', 'm me ghost'); log.appendChild(ghost); state.anchor = ghost; scroll(); }
    return ghost;
  }
  function startVoice() {
    if (state.call) return;
    if (!window.WPOSVoice) { addMsg('bot', VOICE_ERRORS.unsupported); return; }
    var sugs = root.querySelector('.sugs'); if (sugs) sugs.remove();
    var draft = input.value.trim(); input.value = ''; grow();
    wrap.classList.add('voicing');
    state.voiceNoted = false; ghost = null; settled = null; muted = false; callStart = Date.now();
    if (!orbR) orbR = makeOrb(orbCanvas, state.colors, { animate: true, size: 48 });
    muteBtn.setAttribute('aria-pressed', 'false'); muteBtn.innerHTML = svg(I.mic, 20);
    vtext.textContent = '';
    setVoiceState('connecting');
    root.querySelector('.vend').focus(); // the button that had focus is now hidden
    var greeted = !!state.conversationId || state.greeted || !!draft;
    var lastVoice = null;
    state.call = window.WPOSVoice.start({
      session: function () {
        return post('/voice/session', {}).then(function (r) {
          return r.json().catch(function () { return {}; }).then(function (d) {
            if (!r.ok) throw new Error(r.status === 429 ? 'slow_down' : (d.error === 'monthly_cap' ? 'monthly_cap' : 'voice_unavailable'));
            return d;
          });
        });
      },
      // A first-time caller is greeted out loud; a returning one is not.
      greet: greeted ? null : function (h) {
        state.greeted = true;
        // The hero already says hello on screen: then the greeting is only heard (and captioned).
        var onScreen = !log.querySelector('.hero');
        var g = el('div', 'm bot streaming'), said = '';
        if (onScreen) { log.appendChild(g); scroll(); }
        var wrapH = { audio: h.audio, text: function (d) { said += d; if (onScreen) { render(g, said); scroll(); } h.text(d); },
          done: function () { g.classList.remove('streaming'); if (!said) g.remove(); h.done(); },
          fail: function () { g.classList.remove('streaming'); if (!said) g.remove(); h.fail(); } };
        return streamTo('/voice/greeting', {}, wrapH);
      },
      turn: function (text, h) {
        text = unfill(text) || text;
        // A pause mid-sentence: the runtime re-sends the whole sentence; the half
        // turn it replaces leaves the thread.
        if (lastVoice && !lastVoice.replied && text.indexOf(lastVoice.text) === 0 && lastVoice.node && lastVoice.node !== ghost) {
          lastVoice.node.remove();
        }
        // The bubble the sentence settled into, or (merged sentences) a fresh one.
        var node = settled && text.slice(-settled.textContent.length) === settled.textContent ? settled : addMsg('me', text);
        settled = null;
        node.classList.add('spoken');
        var mine = { text: text, node: node, replied: false };
        lastVoice = mine;
        var h2 = { audio: h.audio, text: function (d) { mine.replied = true; h.text(d); }, done: h.done, fail: h.fail };
        return send(text, h2, node);
      },
      confirm: function () { return state.openCard || null; },
      onState: setVoiceState,
      onPartial: function (t) { t = unfill(t); if (t) { var g = ghostBubble(); g.textContent = t; scroll(); } },
      // The sentence is final: it settles to full strength and is no longer the live bubble.
      onFinal: function (t) {
        var g = ghost || el('div', 'm me');
        if (!g.isConnected) log.appendChild(g);
        g.textContent = unfill(t) || t; g.classList.remove('ghost');
        settled = g; ghost = null; scroll();
      },
      // The agent's own voice heard back: drop the faint bubble it started.
      onEcho: function () { if (ghost) { ghost.remove(); ghost = null; } },
      // The reply is already written in the thread above; a second live caption would repeat it.
      onReplyText: function () { vtext.textContent = ''; },
      onLevels: function (i, o) {
        var lv = state.voiceState === 'speaking' ? o : state.voiceState === 'listening' ? i : 0;
        if (orbR) orbR.setLevel(lv);
        var now = Date.now();
        if (now - lvlAt > 66) { lvlAt = now; wrap.style.setProperty('--lvl', lv.toFixed(2)); }
      },
      onError: function (code) {
        var box = el('div', 'card'), msg = VOICE_ERRORS[code] || 'Voice stopped working. You can type instead.';
        box.appendChild(el('div', '', msg)); announce(msg);
        var b = el('button', 'btn ghost', 'Type instead'); b.type = 'button'; b.onclick = function () { box.remove(); stopVoice(); };
        box.appendChild(b); log.appendChild(box); scroll(true);
      }
    });
    if (draft) setTimeout(function () { if (state.call) send(draft); }, 0);
  }
  function stopVoice() {
    if (!state.call) return;
    var c = state.call; state.call = null;
    try { c.stop(); } catch (e) { /* stopped */ }
    if (orbR) { orbR.destroy(); orbR = null; }
    // Words that never became a sentence were not sent: they leave the thread.
    root.querySelectorAll('.m.ghost').forEach(function (g) { g.remove(); });
    ghost = null; settled = null;
    var secs = Math.round((Date.now() - callStart) / 1000);
    if (secs > 2) { log.appendChild(el('div', 'sys', 'Voice call · ' + Math.floor(secs / 60) + ':' + ('0' + (secs % 60)).slice(-2))); scroll(); }
    wrap.classList.remove('voicing', 'typing');
    wrap.className = wrap.className.replace(/\bs-\w+/g, '').trim();
    wrap.style.removeProperty('--lvl');
    if (state.open && !isPhone()) input.focus();
    setSendable();
  }
  micBtn.onclick = startVoice;
  orb.onclick = function () { if (state.call && state.voiceState === 'paused') state.call.resume(); else if (state.call && state.voiceState === 'speaking') state.call.interrupt(); };
  root.querySelector('.vend').onclick = stopVoice;
  var vcap = root.querySelector('.vcap');
  if (vcap) vcap.onclick = function () { if (state.call && state.voiceState === 'paused') state.call.resume(); };
  // The keyboard opens a text box under the call (the call goes on; typed messages are answered aloud).
  root.querySelector('.vkbd').onclick = function () {
    var on = !wrap.classList.contains('typing');
    wrap.classList.toggle('typing', on);
    this.setAttribute('aria-pressed', on ? 'true' : 'false');
    if (on) { setSendable(); input.focus(); }
  };
  muteBtn.onclick = function () {
    // A paused call: the visible controls resume it instead of only toggling mute.
    if (state.call && state.voiceState === 'paused') { state.call.resume(); return; }
    var on = muteBtn.getAttribute('aria-pressed') !== 'true';
    muteBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
    muteBtn.setAttribute('aria-label', on ? 'Unmute microphone' : 'Mute microphone');
    muteBtn.innerHTML = svg(on ? I.micOff : I.mic, 20);
    muted = on;
    vlabel.textContent = on ? 'Muted' : (LABEL[state.voiceState] || '');
    if (state.call) state.call.mute(on);
  };

  /** Voice offered by this agent: preload the runtime (a tap must start audio at once on iOS). */
  function setupVoice(a) {
    var v = a && a.voice;
    if (!v || !v.enabled || !CFG.voiceScript) { setSendable(); return; }
    micBtn.dataset.on = '1';
    micBtn.setAttribute('aria-label', v.button_label || 'Talk');
    micBtn.title = v.button_label || 'Talk';
    setSendable();
    if (!window.WPOSVoice && !document.querySelector('script[data-wpos-voice]')) {
      var sc = document.createElement('script');
      sc.src = CFG.voiceScript; sc.async = true; sc.setAttribute('data-wpos-voice', '1');
      document.head.appendChild(sc);
    }
  }

  var launch = root.querySelector('.launch');
  if (launch) launch.onclick = function () { state.open ? close() : open(); };
  // "Try it on your site" from the panel: open the chat so Talk is one tap away.
  if (!inlineHost && /[?&]wpos_talk=1\b/.test(location.search)) setTimeout(open, 300);
  var x = root.querySelector('.x');
  if (x) x.onclick = close;
  if (inlineHost) open();
  // Any [data-wpos-agent-open] button on the page (block / Elementor "button" mode) opens the chat.
  document.addEventListener('click', function (e) {
    var t = e.target && e.target.closest ? e.target.closest('[data-wpos-agent-open]') : null;
    if (!t) return;
    e.preventDefault();
    if (inlineHost) { host.scrollIntoView({ behavior: 'smooth', block: 'center' }); input.focus(); return; }
    open();
  });
  // Esc ends a call first; with no call it closes the panel.
  root.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    if (state.call) { stopVoice(); return; }
    if (!inlineHost) close();
  });
  sendBtn.onclick = function () {
    var t = input.value.trim(); if (!t || (state.busy && !state.call)) return;
    input.value = ''; grow(); setSendable();
    if (state.call && state.call.ask) state.call.ask(t); else send(t);
  };
  input.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); sendBtn.onclick(); }
  });
  setSendable();
})();
