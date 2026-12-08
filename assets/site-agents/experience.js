/* WPOS experiences runtime.
 *
 * Renders the ExperienceKit blocks (src/SiteAgents/ExperienceKit.php) that an
 * owner or WPOS composed into a visitor-facing AI experience: quizzes, search
 * bars, concierge pages, guided forms, chats, any shape. Each experience lives
 * in its own Shadow DOM. Text is always text (no HTML from specs), links only
 * go to this site, and every tool call goes through the backend's rules:
 * changes are confirmed by the visitor unless reversible, and checkout and
 * payment are never reachable.
 *
 * Config: window.WPOS_EXPERIENCES = { apiBase, sessionUrl, restNonce, restBase,
 * postId, preview, items: { id: { agent, spec, appearance } } }.
 */
(function () {
  'use strict';
  var CFG = window.WPOS_EXPERIENCES;
  if (!CFG || !CFG.items || window.__wposExperiences) return;
  window.__wposExperiences = true;

  // ---- Helpers ---------------------------------------------------------------------
  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text !== undefined && text !== null) n.textContent = String(text);
    return n;
  }
  function sameSite(url) { try { return new URL(url, location.href).origin === location.origin; } catch (e) { return false; } }
  function httpsOrSite(url) { return /^https:\/\//.test(url || '') || sameSite(url); }
  var HEX = /^#[0-9a-fA-F]{6}$/;
  function hex(v, d) { return HEX.test(v || '') ? v : d; }
  function num(v, d) { return typeof v === 'number' && isFinite(v) ? v : d; }
  function pick(obj, path) {
    return String(path || '').split('.').reduce(function (o, k) { return o !== null && o !== undefined && typeof o === 'object' ? o[k] : undefined; }, obj);
  }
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
  var TPL = /\{([a-z_][a-z0-9_]*(?:\.[A-Za-z0-9_]+)*)\}/gi;
  function lookup(path, ctx) {
    if (path.indexOf('item.') === 0) return pick(ctx.item, path.slice(5));
    return pick(ctx.vars, path);
  }
  // Store APIs send names like "Supply &#038; Install"; decode to plain text (never parsed as HTML into the page).
  var decoder = null;
  function decode(s) {
    s = String(s);
    if (s.indexOf('&') === -1) return s;
    decoder = decoder || document.implementation.createHTMLDocument('');
    var t = decoder.createElement('textarea'); t.innerHTML = s; return t.value;
  }
  function show(v) { return v === null || v === undefined ? '' : Array.isArray(v) ? v.map(decode).join(', ') : decode(v); }
  function tpl(str, ctx) { return String(str || '').replace(TPL, function (m, p) { return show(lookup(p, ctx)); }); }
  // Arguments keep their type when a value is exactly one placeholder ("{item.id}" → 23).
  function tplArgs(v, ctx) {
    if (typeof v === 'string') {
      var whole = /^\{([a-z_][a-z0-9_]*(?:\.[A-Za-z0-9_]+)*)\}$/i.exec(v);
      if (whole) { var x = lookup(whole[1], ctx); return x === undefined ? null : x; }
      return tpl(v, ctx);
    }
    if (Array.isArray(v)) return v.map(function (x) { return tplArgs(x, ctx); });
    if (v && typeof v === 'object') { var o = {}; for (var k in v) o[k] = tplArgs(v[k], ctx); return o; }
    return v;
  }
  function varsIn(v, out) {
    out = out || [];
    if (typeof v === 'string') { v.replace(TPL, function (m, p) { if (p.indexOf('item.') !== 0) out.push(p.split('.')[0]); return m; }); }
    else if (v && typeof v === 'object') { for (var k in v) varsIn(v[k], out); }
    return out;
  }
  // **bold**, [label](/path) (this site only), line breaks. Never HTML.
  function richText(node, text) {
    node.textContent = '';
    var re = /(\*\*[^*]+\*\*|\[[^\]]+\]\(([^)\s]+)\)|https?:\/\/[^\s)]+)/g;
    var last = 0, m;
    while ((m = re.exec(text))) {
      if (m.index > last) node.appendChild(document.createTextNode(text.slice(last, m.index)));
      var tok = m[0];
      if (tok.indexOf('**') === 0) node.appendChild(el('strong', '', tok.slice(2, -2)));
      else {
        var md = /^\[([^\]]+)\]\((.+)\)$/.exec(tok), href = md ? md[2] : tok;
        if (sameSite(href)) { var a = el('a', '', md ? md[1] : tok); a.href = new URL(href, location.href).href; node.appendChild(a); }
        else node.appendChild(document.createTextNode(md ? md[1] : tok));
      }
      last = m.index + tok.length;
    }
    if (last < text.length) node.appendChild(document.createTextNode(text.slice(last)));
  }
  /**
   * A price with its currency: the mapped currency field, else WooCommerce Store
   * API fields when the item has them, else the site's currency. Prefix or suffix
   * as the shop shows it.
   */
  function priceText(raw, n) {
    var v = pick(raw, n.item.price);
    if (v === undefined || v === null || v === '') return '';
    var pr = raw && raw.prices && typeof raw.prices === 'object' ? raw.prices : {};
    var minor = n.price_minor_unit || (pr.currency_minor_unit !== undefined && /^\d+$/.test(String(v)) ? pr.currency_minor_unit : 0);
    var amount = money(v, minor);
    if (/[^\d.,\s-]/.test(amount)) return decode(amount); // already formatted ("£24.99")
    var pre = n.item.currency ? show(pick(raw, n.item.currency)) : '';
    var suf = '';
    if (!pre) { pre = pr.currency_prefix || ''; suf = pr.currency_suffix || ''; }
    if (!pre && !suf) pre = pr.currency_symbol || CFG.currency || '';
    return decode(pre) + amount + decode(suf);
  }
  /** Animated dots while the assistant works; the words stay for screen readers. */
  /** "Thinking…" that shimmers (after 250 ms, so fast answers never flash it). */
  function typing(label) {
    var t = el('div', 'typing'); t.setAttribute('role', 'status');
    t.appendChild(el('span', 'tl', label || 'Thinking…'));
    return t;
  }
  /** The image of a card, or a soft tile with the first letter when there is none. */
  function cardMedia(image, title) {
    if (image && httpsOrSite(image)) {
      var img = el('img'); img.src = image; img.alt = ''; img.loading = 'lazy';
      img.onload = function () { img.classList.add('in'); };
      img.onerror = function () { img.replaceWith(cardMedia('', title)); };
      return img;
    }
    var ph = el('div', 'ph', String(title || '').trim().charAt(0).toUpperCase());
    ph.setAttribute('aria-hidden', 'true');
    return ph;
  }
  function skeletonCards(n) {
    var w = el('div', 'cards');
    for (var i = 0; i < n; i++) {
      var c = el('div', 'it sk'); c.setAttribute('aria-hidden', 'true');
      c.appendChild(el('div', 'ph shimmer'));
      var b = el('div', 'b'); b.appendChild(el('div', 'line shimmer w70')); b.appendChild(el('div', 'line shimmer w40')); b.appendChild(el('div', 'line shimmer w90'));
      c.appendChild(b); w.appendChild(c);
    }
    var live = el('span', 'sr', 'Loading…'); live.setAttribute('role', 'status'); w.appendChild(live);
    return w;
  }
  function money(v, minor) {
    if (v === undefined || v === null || v === '') return '';
    if (minor && /^\d+$/.test(String(v))) return (Number(v) / Math.pow(10, minor)).toFixed(minor);
    return String(v);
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

  // ---- Sessions (per assistant, shared with the chat bubble) ------------------------------
  var tokens = {}, pending = {};
  function session(agent, force) {
    // Owner previews keep their own (test) session, apart from any visitor one.
    var key = (CFG.preview ? 'wpos_sa_preview_' : 'wpos_sa_') + agent, saved = tokens[agent];
    if (!saved) { try { saved = JSON.parse(sessionStorage.getItem(key) || '{}'); } catch (e) { saved = {}; } }
    if (!force && saved.token && saved.exp > Date.now() / 1000 + 60) { tokens[agent] = saved; return Promise.resolve(saved.token); }
    // Blocks that start together share one session request.
    if (!force && pending[agent]) return pending[agent];
    pending[agent] = newSession(agent, key, saved);
    pending[agent].then(function () { delete pending[agent]; }, function () { delete pending[agent]; });
    return pending[agent];
  }
  function newSession(agent, key, saved) {
    var headers = { 'Content-Type': 'application/json' };
    if (CFG.restNonce) headers['X-WP-Nonce'] = CFG.restNonce;
    // Owner preview: a signed test token from the admin route, so nothing in the
    // preview is sent, confirmed or counted (works while the agent is hidden too).
    var request = CFG.preview && CFG.restNonce && CFG.previewSessionUrl
      ? fetch(CFG.previewSessionUrl + (CFG.previewSessionUrl.indexOf('?') === -1 ? '?' : '&') + 'agent=' + encodeURIComponent(agent), { method: 'POST', headers: headers, credentials: 'same-origin', body: '{}' })
      : sessionRequest(CFG.sessionUrl, headers, { agent_id: agent, post_id: CFG.postId || 0, previous: (saved && saved.token) || '' });
    return request
      .then(function (r) { if (!r.ok) throw new Error('session'); return r.json(); })
      .then(function (d) { if (!d || !d.token) throw new Error('session'); return d; })
      .then(function (d) {
        saved = { token: d.token, exp: Math.floor(Date.now() / 1000) + (d.expires_in || 1800), conversationId: saved.conversationId };
        tokens[agent] = saved;
        try { sessionStorage.setItem(key, JSON.stringify(saved)); } catch (e) { /* ignore */ }
        return d.token;
      });
  }
  function api(agent, path, body, retried, signal) {
    return session(agent, false).then(function (token) {
      body.agent_id = agent;
      return fetch(CFG.apiBase + path, { method: 'POST', headers: { 'Content-Type': 'application/json', Authorization: 'Bearer ' + token }, body: JSON.stringify(body), signal: signal })
        .then(function (r) {
          if (r.status === 401 && !retried) return session(agent, true).then(function () { return api(agent, path, body, true, signal); });
          return r;
        });
    });
  }

  // ---- Styles ---------------------------------------------------------------------------
  var VOICE_CSS =
    // A dark, brand-lit stage inside the page: live chip, liquid orb (canvas,
    // from voice.js), words fading in, glass controls. Cards land below it.
    '.vblock{--vfg:#f4f6fb;position:relative;isolation:isolate;display:flex;flex-direction:column;align-items:center;gap:8px;padding:22px 20px 22px;text-align:center;color:var(--vfg);border-radius:calc(var(--r) + 6px);overflow:hidden;' +
      'background:radial-gradient(110% 80% at 50% 20%,color-mix(in srgb,var(--a) 42%,#0b0d14) 0%,#0b0d14 64%),#0b0d14;box-shadow:0 30px 60px -30px rgba(11,13,20,.55)}' +
    '.vblock::before{content:"";position:absolute;inset:0;z-index:-1;opacity:.09;mix-blend-mode:overlay;pointer-events:none;background:url("data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 width=%27140%27 height=%27140%27%3E%3Cfilter id=%27n%27%3E%3CfeTurbulence type=%27fractalNoise%27 baseFrequency=%27.9%27 numOctaves=%272%27 stitchTiles=%27stitch%27/%3E%3C/filter%3E%3Crect width=%27100%25%27 height=%27100%25%27 filter=%27url(%23n)%27 opacity=%27.55%27/%3E%3C/svg%3E")}' +
    '.vblock .vchipst{display:inline-flex;align-items:center;gap:8px;font-size:11.5px;font-weight:600;letter-spacing:.08em;text-transform:uppercase;color:rgba(244,246,251,.78);padding:6px 12px;border-radius:999px;background:rgba(255,255,255,.07);border:1px solid rgba(255,255,255,.1);backdrop-filter:blur(10px);-webkit-backdrop-filter:blur(10px)}' +
    '.vblock .vchipst i{width:7px;height:7px;border-radius:50%;background:#7c8494}' +
    '.vblock.s-listening .vchipst i{background:#3ddc97;color:rgba(61,220,151,.6);animation:vlive 1.6s ease-out infinite}' +
    '.vblock.s-speaking .vchipst i{background:color-mix(in srgb,var(--a) 70%,#fff);color:color-mix(in srgb,var(--a) 60%,transparent);animation:vlive 1.1s ease-out infinite}' +
    '.vblock.s-thinking .vchipst i,.vblock.s-connecting .vchipst i{background:#ffd166}' +
    '@keyframes vlive{0%{box-shadow:0 0 0 0 currentColor}100%{box-shadow:0 0 0 9px transparent}}' +
    '.vorb{position:relative;width:230px;height:230px;max-width:70vw;max-height:70vw;border:0;padding:0;margin:-8px 0 -12px;border-radius:50%;background:none;cursor:pointer;color:#fff}' +
    '.vorb canvas{width:100%;height:100%;display:block}' +
    '.vorb .vfall{position:absolute;inset:28%;border-radius:50%;background:radial-gradient(circle at 34% 28%,color-mix(in srgb,var(--a) 30%,#fff),var(--a) 55%,color-mix(in srgb,var(--a) 60%,#000));box-shadow:0 0 60px color-mix(in srgb,var(--a) 60%,transparent)}' +
    '.vorb canvas+.vfall{display:none}' +
    '.vorb .vmic{position:absolute;z-index:2;left:50%;top:50%;color:#fff;box-shadow:0 6px 20px rgba(0,0,0,.25);transform:translate(-50%,-50%);display:flex;align-items:center;justify-content:center;width:58px;height:58px;border-radius:50%;background:rgba(255,255,255,.14);border:1px solid rgba(255,255,255,.28);backdrop-filter:blur(10px);-webkit-backdrop-filter:blur(10px);transition:opacity .3s,transform .3s}' +
    '.vorb:hover .vmic{transform:translate(-50%,-50%) scale(1.07)}' +
    '.vblock.s-listening .vmic,.vblock.s-speaking .vmic,.vblock.s-thinking .vmic,.vblock.s-connecting .vmic{opacity:0;transform:translate(-50%,-50%) scale(.6)}' +
    '.vorb:disabled{cursor:default;opacity:.6}.vorb:focus-visible,.vblock .vend:focus-visible{outline:2px solid color-mix(in srgb,var(--a) 70%,#fff);outline-offset:4px}' +
    '.vblock .vtitle{font-size:clamp(20px,2.4vw,26px);font-weight:650;letter-spacing:-.02em;margin:0}' +
    '.vblock .vsub{margin:0;color:rgba(244,246,251,.62);max-width:440px}' +
    '.vblock .vstate{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)}' +
    '.vblock .vcap{width:100%;max-width:560px;display:flex;flex-direction:column;gap:6px}.vblock .vcap p{margin:0;overflow:hidden;display:-webkit-box;-webkit-box-orient:vertical}' +
    '.vblock .cu{font-size:13px;color:rgba(244,246,251,.55);-webkit-line-clamp:2}.vblock .cu:not(:empty)::before{content:"You  ";font-weight:700;letter-spacing:.08em;font-size:10px;color:rgba(244,246,251,.4)}' +
    '.vblock .ca{font-size:clamp(18px,2.2vw,22px);line-height:1.35;font-weight:500;letter-spacing:-.01em;-webkit-line-clamp:3;text-wrap:balance}' +
    '.vblock .ca span{display:inline-block;white-space:pre;animation:vwin .38s cubic-bezier(.2,.8,.2,1) both}' +
    '@keyframes vwin{from{opacity:0;filter:blur(5px);transform:translateY(5px)}to{opacity:1;filter:none;transform:none}}' +
    '.vblock .verr{margin:0;font-size:13.5px;color:#ffb3ba}' +
    '.vblock .vend{display:inline-flex;align-items:center;gap:7px;border:0;border-radius:999px;padding:11px 18px 11px 15px;background:#ff4d5e;color:#fff;font:600 13px var(--ff);cursor:pointer;box-shadow:0 8px 24px rgba(255,77,94,.35);transition:transform .18s cubic-bezier(.2,.8,.2,1.3)}.vblock .vend:hover{transform:translateY(-2px)}.vblock .vend[hidden]{display:none}' +
    '.vblock>.stack{width:100%;text-align:left;color:var(--tx);margin-top:6px}' +
    '@media (prefers-reduced-motion:reduce){.vblock .ca span,.vblock .vchipst i{animation:none}}';
  var CSS =
    ':host{all:initial;display:block}' +
    '.x-root{font-family:var(--ff);font-size:var(--fs);line-height:1.5;color:var(--tx);box-sizing:border-box}' +
    '.x-root *{box-sizing:border-box}' +
    '.stack{display:flex;flex-direction:column;gap:var(--g,12px)}.stack.row{flex-direction:row;align-items:center}.stack.wrap{flex-wrap:wrap}' +
    '.grid{display:grid;gap:var(--g,12px)}' +
    '.split{display:grid;gap:20px;align-items:start}@media(max-width:760px){.split{grid-template-columns:1fr!important}}' +
    '.card{border:1px solid rgba(0,0,0,.09);border-radius:var(--r);background:var(--pb);padding:18px;display:flex;flex-direction:column;gap:12px}' +
    '.card>.ct{margin:0;font-size:calc(var(--fs) + 4px);font-weight:650}.card>.cs{margin:-6px 0 0;opacity:.7}' +
    'h1,h2,h3,h4{margin:0;line-height:1.25;font-weight:650}h1{font-size:calc(var(--fs) + 14px)}h2{font-size:calc(var(--fs) + 8px)}h3{font-size:calc(var(--fs) + 4px)}h4{font-size:calc(var(--fs) + 1px)}' +
    'p{margin:0;white-space:pre-wrap}.muted{opacity:.7}a{color:var(--a)}' +
    '.img{width:100%;border-radius:calc(var(--r)*.7);display:block}' +
    '.badge{display:inline-block;align-self:flex-start;font-size:12px;padding:2px 9px;border-radius:10px;background:rgba(0,0,0,.06)}.badge.accent{background:var(--a);color:var(--at)}.badge.ok{background:#e6f4ea;color:#1e7b34}.badge.warn{background:#fff4e5;color:#a35a00}' +
    'hr{border:0;border-top:1px solid rgba(0,0,0,.1);margin:4px 0;width:100%}' +
    '.lbl{font-weight:600;font-size:calc(var(--fs) - 1px)}' +
    '.choices{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px}.choices.chips{display:flex;flex-wrap:wrap;gap:8px}.choices.list{grid-template-columns:1fr}' +
    '.opt{font:inherit;text-align:start;cursor:pointer;border:1.5px solid rgba(0,0,0,.12);background:var(--pb);color:var(--tx);border-radius:calc(var(--r)*.8);padding:12px 14px;display:flex;flex-direction:column;gap:4px;transition:border-color .12s,box-shadow .12s}' +
    '.opt:hover{border-color:var(--a)}.opt[aria-checked=true]{border-color:var(--a);background:var(--a);color:var(--at)}.opt[aria-checked=true] small{opacity:.85}' +
    '.chips .opt{border-radius:999px;padding:6px 14px;flex-direction:row}.opt img{width:100%;height:90px;object-fit:cover;border-radius:6px}.opt small{opacity:.7}' +
    '.field{display:flex;flex-direction:column;gap:6px}' +
    '.field input,.field textarea,.field select,.search input{font:inherit;color:#16181d;background:#fff;border:1px solid rgba(0,0,0,.18);border-radius:10px;padding:9px 11px;width:100%}' +
    '.field textarea{min-height:90px;resize:vertical}.field input:focus,.field textarea:focus,.search input:focus{outline:2px solid var(--a);outline-offset:1px}' +
    '.rangev{font-weight:600}input[type=range]{accent-color:var(--a);width:100%}' +
    '.search{display:flex;gap:8px}' +
    '.btn{font:inherit;font-weight:600;border:0;border-radius:10px;padding:10px 16px;cursor:pointer;background:var(--a);color:var(--at);text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:6px;transition:filter .15s,transform .1s}.btn:hover:not(:disabled){filter:brightness(1.08)}.btn:active:not(:disabled){transform:scale(.98)}' +
    '.btn.secondary{background:rgba(0,0,0,.07);color:var(--tx)}.btn.ghost{background:transparent;color:var(--tx);opacity:.75}.btn.link{background:none;color:var(--a);padding:0}.btn.full{width:100%}.btn:disabled{opacity:.5;cursor:default}' +
    '.btn:focus-visible,.opt:focus-visible{outline:2px solid var(--a);outline-offset:2px}' +
    '.progress{font-size:12px;opacity:.7}.bar{height:4px;border-radius:2px;background:rgba(0,0,0,.08);overflow:hidden}.bar i{display:block;height:100%;background:var(--a);transition:width .2s}' +
    '.tabs{display:flex;gap:4px;border-bottom:1px solid rgba(0,0,0,.1)}.tab{font:inherit;background:none;border:0;border-bottom:2px solid transparent;padding:8px 12px;cursor:pointer;color:var(--tx);opacity:.7}.tab[aria-selected=true]{border-color:var(--a);opacity:1;font-weight:600}' +
    '.cards{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:14px}' +
    '.it{border:1px solid rgba(0,0,0,.08);border-radius:calc(var(--r)*.8);overflow:hidden;background:#fff;color:#16181d;display:flex;flex-direction:column;transition:transform .18s ease,box-shadow .18s ease,border-color .18s}' +
    '.it:not(.sk):hover{transform:translateY(-2px);box-shadow:0 10px 24px rgba(16,24,40,.10);border-color:rgba(0,0,0,.12)}' +
    '.it img,.it .ph{width:100%;aspect-ratio:4/3;height:auto;object-fit:cover;background:#f3f4f6}.it img{display:block}.it .ph{display:flex}.it img{opacity:0;transition:opacity .25s}.it img.in{opacity:1}' +
    '.ph{display:flex;align-items:center;justify-content:center;font-size:34px;font-weight:650;color:var(--a);background:linear-gradient(135deg,color-mix(in srgb,var(--a) 14%,#fff),color-mix(in srgb,var(--a) 4%,#fff))!important}' +
    '.it .b{padding:12px 14px 14px;display:flex;flex-direction:column;gap:5px;flex:1}' +
    '.it .t{font-weight:650;color:inherit;text-decoration:none;line-height:1.3;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}a.t:hover{text-decoration:underline}' +
    '.it .p{font-weight:700;font-size:calc(var(--fs) + 1px);font-variant-numeric:tabular-nums}.it .s{font-size:12.5px;opacity:.72;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}' +
    '.stock{font-size:12px;font-weight:600;color:#1e7b34}.stock.low{color:#a35a00}.stock.out{color:#b42318}' +
    '.it .acts{display:flex;gap:6px;margin-top:auto;padding-top:8px;flex-wrap:wrap}.it .acts .btn{flex:1}' +
    '.lst{display:flex;flex-direction:column;gap:8px}.lst .it{flex-direction:row;align-items:center}.lst .it .ph{display:flex}.lst .it img,.lst .it .ph{width:76px;height:76px;aspect-ratio:auto;flex-shrink:0;font-size:24px}' +
    'table{width:100%;border-collapse:collapse;font-size:calc(var(--fs) - 1px)}th,td{text-align:start;padding:8px;border-bottom:1px solid rgba(0,0,0,.08)}th{font-weight:600}' +
    '.note{font-size:13px;opacity:.75}.err{color:#b42318;font-size:13px}' +
    '.skel{height:120px;border-radius:10px}' +
    '.shimmer{background:linear-gradient(90deg,rgba(0,0,0,.05) 25%,rgba(0,0,0,.10) 37%,rgba(0,0,0,.05) 63%)!important;background-size:400% 100%!important;animation:sk 1.3s ease infinite}@keyframes sk{0%{background-position:100% 50%}100%{background-position:0 50%}}' +
    '.line{height:10px;border-radius:5px}.w90{width:90%}.w70{width:70%}.w40{width:40%}' +
    '.sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}' +
    '.typing{display:inline-flex;align-items:center;gap:8px;align-self:flex-start;padding:10px 13px;border-radius:calc(var(--r)*.85);background:var(--bb);color:var(--bt);font-size:12.5px}' +
    '.typing .dots{display:inline-flex;gap:4px}.typing i{width:6px;height:6px;border-radius:50%;background:currentColor;opacity:.35;animation:dot 1.2s infinite ease-in-out}.typing i:nth-child(2){animation-delay:.15s}.typing i:nth-child(3){animation-delay:.3s}' +
    '@keyframes dot{0%,60%,100%{opacity:.25;transform:translateY(0)}30%{opacity:.9;transform:translateY(-3px)}}.typing .tl:empty{display:none}' +
    '@keyframes in{from{opacity:0;transform:translateY(6px)}to{opacity:1;transform:none}}.m,.it,.toast,.confirm,.answer,.typing,.sugs,.src{animation:in .2s ease-out both}' +
    '.toasts{position:sticky;bottom:8px;display:flex;flex-direction:column;gap:6px;z-index:5}' +
    '.toast{border-radius:10px;background:var(--pb);border:1px solid rgba(0,0,0,.1);box-shadow:0 6px 20px rgba(0,0,0,.12);padding:10px 12px;display:flex;align-items:center;gap:10px;flex-wrap:wrap}' +
    '.toast .grow{flex:1}.toast .sub{font-size:12px;opacity:.7}' +
    '.confirm{border:1px solid var(--a);border-radius:12px;padding:12px;background:var(--pb);display:flex;flex-direction:column;gap:8px}.confirm dl{margin:0;display:grid;grid-template-columns:auto 1fr;gap:2px 10px;font-size:13px}.confirm dt{opacity:.7}.confirm dd{margin:0}' +
    // chat
    '.chat{display:flex;flex-direction:column;border:1px solid rgba(0,0,0,.09);border-radius:var(--r);background:var(--pb);overflow:hidden}' +
    '.log{flex:1;overflow-y:auto;padding:12px;display:flex;flex-direction:column;gap:8px}.log>*{flex-shrink:0}' +
    '.m{max-width:85%;padding:8px 11px;border-radius:calc(var(--r)*.85);white-space:pre-wrap;word-wrap:break-word}' +
    '.m.bot{background:var(--bb);color:var(--bt);align-self:flex-start}.m.me{background:var(--a);color:var(--ut);align-self:flex-end}.m a{color:inherit}' +
    '.status{font-size:12px;opacity:.65;align-self:flex-start}' +
    '.sugs{display:flex;flex-wrap:wrap;gap:6px}.sug{font:inherit;font-size:calc(var(--fs) - 1px);border:1px solid var(--a);color:var(--a);background:transparent;border-radius:14px;padding:4px 10px;cursor:pointer}' +
    '.src{display:flex;flex-wrap:wrap;gap:6px}.src a{font-size:12px;color:var(--a);background:rgba(0,0,0,.04);border-radius:10px;padding:2px 8px;text-decoration:none;max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}' +
    '.inp{display:flex;gap:8px;padding:10px;border-top:1px solid rgba(0,0,0,.06)}' +
    '.inp textarea{flex:1;min-width:0;font:inherit;line-height:22px;border:1px solid rgba(0,0,0,.18);border-radius:10px;padding:8px 11px;resize:none;height:40px;background:#fff;color:#16181d;transition:border-color .15s}.inp textarea:focus{outline:2px solid var(--a);outline-offset:1px}' +
    '.inp textarea::placeholder{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}' +
    '.answer{border-radius:var(--r);background:var(--bb);color:var(--bt);padding:14px 16px;white-space:pre-wrap}.answer.loading{display:flex;flex-direction:column;gap:9px;white-space:normal}.answer.loading .line{background-color:rgba(0,0,0,.06)}.answer.loading .typing{padding:0;background:none}' +
    '.disc{font-size:11px;opacity:.6}' +
    // placements
    '.launch{position:fixed;bottom:20px;z-index:2147483000;border:0;border-radius:28px;min-height:56px;padding:0 20px;background:var(--a);color:var(--at);font:600 15px var(--ff);cursor:pointer;box-shadow:0 6px 20px rgba(0,0,0,.2)}' +
    '.float{position:fixed;bottom:88px;z-index:2147483000;width:var(--fw,400px);max-width:calc(100vw - 24px);max-height:calc(100vh - 120px);overflow:auto;background:var(--pb);border-radius:var(--r);box-shadow:0 12px 40px rgba(0,0,0,.22);padding:16px;display:none}' +
    '.side{position:fixed;top:0;bottom:0;z-index:2147483000;width:var(--fw,420px);max-width:100vw;overflow:auto;background:var(--pb);box-shadow:0 0 40px rgba(0,0,0,.25);padding:20px;display:none}' +
    '.tabbtn{position:fixed;top:40%;z-index:2147483000;writing-mode:vertical-rl;border:0;background:var(--a);color:var(--at);font:600 14px var(--ff);padding:14px 8px;cursor:pointer;border-radius:10px 0 0 10px}' +
    '.modal{position:fixed;inset:0;z-index:2147483000;background:rgba(0,0,0,.45);display:none;align-items:center;justify-content:center;padding:16px}.modal>.box{background:var(--pb);border-radius:var(--r);max-width:min(720px,100%);max-height:90vh;overflow:auto;padding:20px;width:100%}' +
    '.open>.float,.open>.side{display:block}.open.modal{display:flex}' +
    '.closex{float:right;border:0;background:none;font-size:22px;cursor:pointer;color:var(--tx);line-height:1}' +
    '.w-narrow{max-width:560px;margin-inline:auto;width:100%}.w-wide{max-width:960px;margin-inline:auto;width:100%}.w-full{width:100%}' +
    '.s-card{border:1px solid rgba(0,0,0,.09);border-radius:var(--r);background:var(--pb)}.s-tint{background:rgba(0,0,0,.035);border-radius:var(--r)}.s-accent{background:var(--a);color:var(--at);border-radius:var(--r)}' +
    '.t-sm{font-size:calc(var(--fs) - 1px)}.t-lg{font-size:calc(var(--fs) + 2px)}' +
    '@media (prefers-reduced-motion:reduce){*{transition-property:opacity,background-color,border-color,color!important;transition-duration:.12s!important;animation-duration:.01ms!important;animation-iteration-count:1!important}}';

  // v2: the chat widget's design language on every block (tokens from applyTheme).
  var V2_CSS =
    '.x-root{--ease-out:cubic-bezier(.23,1,.32,1);--ease-drawer:cubic-bezier(.32,.72,0,1);--e1:0 1px 2px rgb(0 0 0/.06);--e2:0 1px 2px rgb(0 0 0/.06),0 4px 12px -2px rgb(0 0 0/.10);--e4:0 0 0 1px rgb(0 0 0/.06),0 4px 8px rgb(0 0 0/.04),0 28px 72px -16px rgb(0 0 0/.34);-webkit-font-smoothing:antialiased;-moz-osx-font-smoothing:grayscale}' +
    '.x-root.dark{--e4:0 0 0 1px rgb(255 255 255/.08),0 28px 72px -16px rgb(0 0 0/.6)}' +
    ':focus-visible{outline:2px solid var(--accent-ring)!important;outline-offset:2px}' +
    '.card,.s-card{border:1px solid var(--line);box-shadow:var(--e1)}.card>.cs,.muted{opacity:1;color:var(--ink-2)}a{color:var(--accent-text)}' +
    'h1,h2,h3{letter-spacing:-.02em;font-weight:620;text-wrap:balance}' +
    '.badge{background:var(--surface-3);color:var(--ink-2);font-weight:600}.badge.accent{background:var(--accent-soft-2);color:var(--accent-text)}' +
    'hr{border-top-color:var(--line)}' +
    '.btn{height:42px;padding:0 18px;border-radius:12px;font-weight:600;letter-spacing:-.005em;background:var(--accent);color:var(--on-accent);transition:background .15s,transform .12s var(--ease-out)}' +
    '.btn:hover:not(:disabled){filter:none;background:var(--accent-strong)}.btn:active:not(:disabled){transform:scale(.97)}' +
    '.btn.secondary{background:var(--surface-2);color:var(--ink);box-shadow:inset 0 0 0 1px var(--line)}.btn.secondary:hover:not(:disabled){background:var(--surface-3)}' +
    '.btn.ghost{opacity:1;color:var(--ink-2)}.btn.ghost:hover:not(:disabled){background:var(--surface-3);color:var(--ink)}.btn.link{color:var(--accent-text);height:auto}' +
    '.opt{border:1px solid var(--line-strong);background:var(--surface);color:var(--ink);border-radius:14px;transition:border-color .15s,background .15s,transform .12s var(--ease-out),box-shadow .15s}' +
    '.opt:hover{border-color:var(--accent-ring);background:var(--accent-soft)}.opt:active{transform:scale(.98)}' +
    '.opt[aria-checked=true]{border-color:var(--accent);background:var(--accent);color:var(--on-accent);box-shadow:var(--e2)}' +
    '.field input,.field textarea,.field select,.search input{color:var(--ink);background:var(--surface);border:1px solid var(--line-strong);border-radius:12px;padding:11px 13px;transition:border-color .15s,box-shadow .15s}' +
    '.field input:focus,.field textarea:focus,.field select:focus,.search input:focus{outline:0;border-color:var(--accent-ring);box-shadow:0 0 0 3px var(--accent-soft)}' +
    '.bar{background:var(--surface-3)}.tabs{border-bottom-color:var(--line)}.tab{color:var(--ink-2);opacity:1}.tab[aria-selected=true]{color:var(--ink);border-color:var(--accent)}' +
    '.it{border:1px solid var(--line);border-radius:14px;background:var(--surface);color:var(--ink);box-shadow:var(--e1);transition:transform .2s var(--ease-out),box-shadow .2s}' +
    '.it:not(.sk):hover{transform:translateY(-2px);box-shadow:var(--e2);border-color:var(--line)}.it img,.it .ph{background:var(--surface-3);aspect-ratio:1/1}' +
    '.ph{color:var(--accent-text);background:linear-gradient(140deg,var(--accent-soft-2),var(--accent-soft))!important}' +
    '.stock{align-self:flex-start;font-size:11px;padding:2px 8px;border-radius:999px;color:var(--success);background:color-mix(in srgb,var(--success) 13%,transparent)}' +
    '.stock.low{color:var(--warning);background:color-mix(in srgb,var(--warning) 16%,transparent)}.stock.out{color:var(--danger);background:color-mix(in srgb,var(--danger) 12%,transparent)}' +
    'th,td{border-bottom-color:var(--line)}.err{color:var(--danger)}' +
    '.shimmer{background:linear-gradient(90deg,var(--surface-3) 25%,var(--line) 37%,var(--surface-3) 63%)!important;background-size:400% 100%!important}' +
    '.typing,.answer.loading .typing{background:none;padding:0;margin-top:6px;font-size:14px;font-weight:500;color:var(--ink-3);background:linear-gradient(90deg,var(--ink-3) 0%,var(--ink-3) 40%,var(--ink) 50%,var(--ink-3) 60%,var(--ink-3) 100%);background-size:250% 100%;-webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent;animation:xsh 1.6s linear infinite,xfade .2s .25s both}' +
    '@keyframes xsh{from{background-position:100% 0}to{background-position:-150% 0}}@keyframes xfade{from{opacity:0}to{opacity:1}}' +
    '.toast{background:var(--surface);border:1px solid var(--line);box-shadow:var(--e2);border-radius:14px}' +
    '.confirm{border:1px solid var(--line);border-radius:14px;padding:14px;background:var(--surface);box-shadow:var(--e1)}.confirm dt{opacity:1;color:var(--ink-2)}' +
    // chat block: the widget's thread and composer
    '.chat{border:1px solid var(--line);border-radius:20px;background:var(--surface);box-shadow:var(--e2)}' +
    '.chat .log{padding:16px 18px 18px;gap:0;scrollbar-width:thin;scrollbar-color:var(--line-strong) transparent}' +
    '.chat .m{max-width:100%;padding:0;border-radius:0;font-size:15px;line-height:23px}' +
    '.chat .m.bot{background:none;color:var(--ink);align-self:stretch}.chat .m.bot a{color:var(--accent-text)}' +
    '.chat .m.me{max-width:82%;background:var(--accent-soft);color:var(--ink);padding:10px 14px;border-radius:18px 18px 6px 18px;line-height:22px}' +
    '.chat .log>*+*{margin-top:12px}.chat .log>.m.me+.m.me,.chat .log>.bot+.bot{margin-top:4px}' +
    '.chat .sugs{flex-wrap:nowrap;overflow-x:auto;scrollbar-width:none;gap:8px}.chat .sugs::-webkit-scrollbar{display:none}' +
    '.sug{flex-shrink:0;height:34px;padding:0 14px;border-radius:999px;border:1px solid var(--line-strong);background:transparent;color:var(--ink);font-size:13.5px;font-weight:500;white-space:nowrap;transition:background .15s,border-color .15s,transform .12s}' +
    '.sug:hover{background:var(--accent-soft);border-color:var(--accent-ring)}.sug:active{transform:scale(.97)}' +
    '.src a{height:26px;display:inline-flex;align-items:center;padding:0 10px;border-radius:999px;background:var(--surface-2);border:1px solid var(--line);color:var(--ink-2)}' +
    '.inp{border-top:0;margin:0 12px 12px;padding:9px 9px 9px 16px;border-radius:16px;background:var(--surface-2);border:1px solid var(--line);align-items:center;gap:6px;transition:border-color .15s,box-shadow .15s,background .15s}' +
    '.inp:focus-within{border-color:var(--accent-ring);box-shadow:0 0 0 3px var(--accent-soft);background:var(--surface)}' +
    '.inp textarea{border:0!important;outline:0!important;background:transparent!important;color:var(--ink)!important;padding:0!important;height:22px;max-height:132px;font-size:15px;box-shadow:none!important}' +
    '.inp textarea::placeholder{color:var(--ink-3)}' +
    '.cb{width:36px;height:36px;border-radius:50%;border:0;display:grid;place-items:center;cursor:pointer;flex-shrink:0;background:var(--accent);color:var(--on-accent);box-shadow:var(--e1);transition:background .15s,transform .12s}' +
    '.cb:hover:not(:disabled){background:var(--accent-strong)}.cb:active:not(:disabled){transform:scale(.92)}.cb:disabled{opacity:.5;cursor:default}' +
    '.answer{background:var(--surface-2);color:var(--ink);border:1px solid var(--line);border-radius:16px;line-height:1.55}.answer.loading .line{background-color:var(--surface-3)}' +
    '.disc{opacity:1;color:var(--ink-3)}' +
    // placements: launcher, floating panel, sidebar, modal — with motion
    '.launch{border-radius:999px;min-height:56px;background:var(--accent);color:var(--on-accent);box-shadow:0 2px 4px rgb(0 0 0/.06),0 10px 28px -6px rgb(0 0 0/.22),inset 0 0 0 1px rgb(255 255 255/.16),inset 0 1px 0 rgb(255 255 255/.22);transition:transform .18s var(--ease-out)}' +
    '.launch:hover{transform:translateY(-1px)}.launch:active{transform:scale(.96)}' +
    '.float{border-radius:20px;background:var(--surface);box-shadow:var(--e4);padding:20px}' +
    '.side{background:var(--surface);box-shadow:var(--e4)}.modal{background:rgb(10 12 18/.5);-webkit-backdrop-filter:blur(4px);backdrop-filter:blur(4px)}.modal>.box{background:var(--surface);border-radius:20px;box-shadow:var(--e4)}' +
    '.open>.float{animation:xpop .26s var(--ease-out) both}.open>.side{animation:xside .34s var(--ease-drawer) both}.open.modal>.box{animation:xpop .26s var(--ease-out) both}' +
    '@keyframes xpop{from{opacity:0;transform:translateY(12px) scale(.96)}to{opacity:1;transform:none}}@keyframes xside{from{transform:translateX(var(--sx,100%))}to{transform:none}}' +
    '.tabbtn{background:var(--accent);color:var(--on-accent);box-shadow:var(--e2)}' +
    '.closex{width:36px;height:36px;border-radius:10px;display:grid;place-items:center;color:var(--ink-2);font-size:22px;transition:background .15s}.closex:hover{background:var(--surface-3);color:var(--ink)}' +
    '.s-tint{background:var(--surface-2)}.s-accent{background:var(--accent);color:var(--on-accent)}' +
    '.m,.it,.toast,.confirm,.answer,.sugs,.src{animation-timing-function:cubic-bezier(.23,1,.32,1)}';

  // ---- One experience ------------------------------------------------------------------
  function Experience(id, item, mount) {
    var spec = item.spec, agent = item.agent, self = this;
    this.id = id; this.agent = agent;
    var initial = JSON.parse(JSON.stringify(spec.values || {}));
    var vars = JSON.parse(JSON.stringify(initial));
    var watchers = [];
    // Blocks that act once they become visible (answer auto, chat start, results).
    // Re-checked after every show/hide; events would only reach ancestors.
    var revealers = [];
    function reveal() { revealers.forEach(function (f) { f(); }); }
    var blocks = {}; // id → instance (chat, answer, results, cart)
    var stepsInfo = null;
    var convKey = 'wpos_sa_exp_' + id;
    var conversationId = null;
    try { conversationId = sessionStorage.getItem(convKey) || null; } catch (e) { /* ignore */ }
    var clientEvents = [];

    var host = mount, shadow = host.attachShadow({ mode: 'open' });
    var style = el('style'); style.textContent = CSS + VOICE_CSS + V2_CSS; shadow.appendChild(style);
    var shell = el('div', 'x-root');
    shadow.appendChild(shell);
    applyTheme(shell, item.appearance || {});

    // Placement chrome.
    var placement = spec.placement || 'inline', body = el('div', 'stack');
    var launcherLabel = (spec.launcher && spec.launcher.label) || ((item.appearance && item.appearance.theme && item.appearance.theme.launcher_label) || 'Ask us');
    var side = (spec.launcher && spec.launcher.position) || ((item.appearance && item.appearance.theme && item.appearance.theme.position) === 'left' ? 'left' : 'right');
    if (spec.launcher && spec.launcher.width) shell.style.setProperty('--fw', spec.launcher.width + 'px');
    function setOpen(on) { shell.classList.toggle('open', on); }
    if (placement === 'floating') {
      var lb = el('button', 'launch', launcherLabel); lb.style[side] = '20px';
      var fl = el('div', 'float'); fl.style[side] = '20px';
      var fx = el('button', 'closex', '×'); fx.setAttribute('aria-label', 'Close'); fx.onclick = function () { setOpen(false); };
      fl.appendChild(fx); fl.appendChild(body);
      lb.onclick = function () { setOpen(!shell.classList.contains('open')); };
      shell.appendChild(lb); shell.appendChild(fl);
    } else if (placement === 'sidebar') {
      var tb = el('button', 'tabbtn', launcherLabel); tb.style[side] = '0';
      var sd = el('div', 'side'); sd.style[side] = '0';
      var sx = el('button', 'closex', '×'); sx.setAttribute('aria-label', 'Close'); sx.onclick = function () { setOpen(false); };
      sd.appendChild(sx); sd.appendChild(body);
      tb.onclick = function () { setOpen(true); };
      shell.appendChild(tb); shell.appendChild(sd);
    } else if (placement === 'modal') {
      shell.classList.add('modal');
      var box = el('div', 'box'), mx = el('button', 'closex', '×');
      mx.setAttribute('aria-label', 'Close'); mx.onclick = function () { setOpen(false); };
      box.appendChild(mx); box.appendChild(body); shell.appendChild(box);
      shell.addEventListener('click', function (e) { if (e.target === shell) setOpen(false); });
      document.addEventListener('click', function (e) {
        var t = e.target && e.target.closest ? e.target.closest('[data-wpos-experience-open]') : null;
        if (t && t.getAttribute('data-wpos-experience-open') === id) { e.preventDefault(); setOpen(true); }
      });
    } else {
      shell.appendChild(body);
    }
    var toasts = el('div', 'toasts');

    // ---- State
    function ctx(extra) { return { vars: vars, item: extra && extra.item }; }
    function set(name, value) {
      vars[name] = value;
      watchers.forEach(function (w) { if (w.all || w.vars.indexOf(name) !== -1) w.fn(); });
    }
    function watch(names, fn) { watchers.push({ vars: names, fn: fn, all: false }); }
    function filled(v) { return !(v === undefined || v === null || v === '' || (Array.isArray(v) && !v.length)); }
    function matches(cond) {
      var v = vars[cond.var];
      // A multi-select is a list: it matches when any of its values does.
      var vals = Array.isArray(v) ? v.map(String) : [String(v)];
      if ('equals' in cond) return vals.indexOf(String(cond.equals)) !== -1;
      if (cond.not_empty) return filled(v);
      if (cond.in) { var allowed = cond.in.map(String); return vals.some(function (x) { return allowed.indexOf(x) !== -1; }); }
      return true;
    }
    function visible(n) { while (n && n !== shell) { if (n.style && n.style.display === 'none') return false; n = n.parentNode; } return true; }

    // ---- Common props
    function common(node, n, scope) {
      var s = node.style || {};
      if (s.pad !== undefined) n.style.padding = (s.pad * 6) + 'px';
      if (s.gap !== undefined) n.style.setProperty('--g', (s.gap * 6) + 'px');
      if (s.align) n.style.alignItems = s.align === 'start' ? 'flex-start' : s.align === 'end' ? 'flex-end' : s.align;
      if (s.align === 'center' && !/stack|grid/.test(n.className)) n.style.textAlign = 'center';
      if (s.width) n.classList.add('w-' + s.width);
      if (s.surface && s.surface !== 'none') n.classList.add('s-' + s.surface);
      if (s.radius === false) n.style.borderRadius = '0';
      if (s.text) n.classList.add('t-' + s.text);
      if (node.show_when) {
        var apply = function () {
          var was = n.style.display !== 'none';
          n.style.display = matches(node.show_when) ? '' : 'none';
          if (!was && n.style.display !== 'none') setTimeout(reveal, 0);
        };
        apply(); watch([node.show_when.var], apply);
      }
      return n;
    }
    function boundText(n, text, scope, rich) {
      var paint = function () { if (rich) richText(n, tpl(text, ctx(scope))); else n.textContent = tpl(text, ctx(scope)); };
      paint();
      var used = varsIn(text);
      if (used.length) watch(used, paint);
    }

    // ---- Actions
    // In preview, show what broke instead of failing silently (owners debug here).
    function run(a, scope) {
      var out;
      try { out = runAction(a, scope); } catch (e) { out = Promise.reject(e); }
      return Promise.resolve(out).catch(function (e) {
        if (CFG.preview) toast({ text: 'Preview error in "' + (a && a.do) + '": ' + (e && e.message ? e.message : e), error: true });
      });
    }
    function runAction(a, scope) {
      if (!a) return Promise.resolve();
      var p;
      switch (a.do) {
        case 'next':
          if (a.require && a.require.some(function (v) { return !filled(vars[v]); })) {
            toast({ text: 'Please fill in the required fields first.' });
            p = Promise.resolve(false); break;
          }
          if (stepsInfo) set(stepsInfo.var, Math.min(stepsInfo.count, (Number(vars[stepsInfo.var]) || 1) + 1));
          break;
        case 'back': if (stepsInfo) set(stepsInfo.var, Math.max(1, (Number(vars[stepsInfo.var]) || 1) - 1)); break;
        case 'goto': if (stepsInfo) set(stepsInfo.var, Math.max(1, Math.min(stepsInfo.count, a.step))); break;
        case 'set': set(a.var, a.value); break;
        case 'chat': {
          var c = target(a.target, 'chat');
          if (c) c.send(tpl(a.prompt, ctx(scope))); break;
        }
        case 'answer': { var an = target(a.target, 'answer'); if (an) p = an.ask(); break; }
        case 'refresh': { var r = target(a.target, null); if (r && r.refresh) p = r.refresh(); break; }
        case 'tool': p = callTool(a.tool, tplArgs(a.args || {}, ctx(scope)), a.save_as); break;
        case 'navigate': if (sameSite(a.url)) location.assign(new URL(a.url, location.href).href); break;
        case 'open': setOpen(true); break;
        case 'close': setOpen(false); break;
        case 'reset':
          Object.keys(vars).forEach(function (k) { delete vars[k]; });
          Object.keys(initial).forEach(function (k) { vars[k] = initial[k]; });
          if (stepsInfo) vars[stepsInfo.var] = 1;
          Object.keys(blocks).forEach(function (k) { if (blocks[k].reset) blocks[k].reset(); });
          watchers.forEach(function (w) { w.fn(); });
          break;
      }
      return Promise.resolve(p).then(function (ok) { if (ok !== false && a.then) return runAction(a.then, scope); });
    }
    function target(name, kind) {
      if (name && blocks[name]) return blocks[name];
      for (var k in blocks) if (!kind || blocks[k].kind === kind) return blocks[k];
      return null;
    }
    this.open = function () { setOpen(true); };

    // ---- Tools (through the backend's rules)
    function page() { return CFG.preview ? { url: 'wpos://owner-test', title: 'Owner test' } : { url: location.href, title: document.title }; }
    function remember(id) {
      conversationId = id;
      try { sessionStorage.setItem(convKey, id); } catch (e) { /* ignore */ }
      try {
        document.cookie = 'wpos_sa_conv=' + encodeURIComponent(agent + '|' + id) + '; path=/; max-age=' + (30 * 86400) + '; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
      } catch (e) { /* ignore */ }
    }
    function callTool(name, args, saveAs, quiet) {
      return api(agent, '/tool', { tool: name, args: args, conversation_id: conversationId, page: page() })
        .then(function (r) { return r.json().then(function (d) { return { status: r.status, d: d }; }); })
        .then(function (res) {
          var d = res.d || {};
          if (d.conversation_id) remember(d.conversation_id);
          if (!d.ok) { if (!quiet) toast({ text: d.message || 'That did not work.', error: true }); return false; }
          if (d.needs_confirmation) return confirmCard(d.action);
          if (d.client) return runClient(d.client, name, quiet);
          if (saveAs) set(saveAs, d.data);
          if (!quiet && d.message) toast({ text: d.message });
          return d;
        })
        .catch(function () { if (!quiet) toast({ text: 'Sorry, something went wrong.', error: true }); return false; });
    }
    var openCard = null;
    function confirmCard(action) {
      return new Promise(function (resolve) {
        var box = el('div', 'confirm');
        box.appendChild(el('strong', '', (action.title || 'Confirm') + '?'));
        var dl = el('dl');
        (action.display || []).forEach(function (p) { if (!p[1]) return; dl.appendChild(el('dt', '', p[0])); dl.appendChild(el('dd', '', p[1])); });
        if (dl.childNodes.length) box.appendChild(dl);
        var row = el('div', 'stack row'), ok = el('button', 'btn', 'Confirm'), no = el('button', 'btn secondary', 'Cancel');
        row.appendChild(ok); row.appendChild(no); box.appendChild(row);
        toasts.appendChild(box); scrollTo(box);
        // On a voice call, a spoken yes or no answers the open card.
        openCard = { yes: function () { if (!ok.disabled) ok.click(); }, no: function () { if (!no.disabled) no.click(); } };
        no.addEventListener('click', function () { openCard = null; });
        ok.onclick = function () {
          openCard = null;
          ok.disabled = no.disabled = true;
          api(agent, '/actions/' + action.id + '/confirm', {}).then(function (r) { return r.json(); }).then(function (d) {
            box.remove();
            if (d.ok && d.client) {
              return runClient(d.client, action.tool).then(function (res) {
                api(agent, '/actions/' + action.id + '/result', { ok: !!(res && res.ok), note: (res && res.note) || '' });
                resolve(res);
              });
            }
            toast({ text: d.ok ? (d.message || 'Done.') : (d.message || 'That did not work.'), error: !d.ok });
            resolve(d.ok ? d : false);
          }).catch(function () { box.remove(); toast({ text: 'That did not work.', error: true }); resolve(false); });
        };
        no.onclick = function () { api(agent, '/actions/' + action.id + '/cancel', {}); box.remove(); resolve(false); };
      });
    }
    // In-browser calls (cart, coupons): this browser, this site, the visitor's own session.
    function runClient(call, tool, quiet) {
      if (call.kind === 'navigate') {
        if (sameSite(call.url)) toast({ text: '', link: call.url, linkLabel: call.button || 'Open' });
        return Promise.resolve({ ok: true });
      }
      if (!CFG.restBase || !/^\//.test(call.route || '')) return Promise.resolve({ ok: false });
      var headers = { 'Content-Type': 'application/json', Accept: 'application/json' };
      if (CFG.restNonce) headers['X-WP-Nonce'] = CFG.restNonce;
      var pre = call.nonce
        ? fetch(CFG.restBase + call.nonce.from, { credentials: 'same-origin', headers: CFG.restNonce ? { 'X-WP-Nonce': CFG.restNonce } : {} })
            .then(function (r) { var v = r.headers.get(call.nonce.header); if (v) headers[call.nonce.header] = v; })
        : Promise.resolve();
      return pre.then(function () {
        return fetch(CFG.restBase + call.route, { method: call.method, credentials: 'same-origin', headers: headers, body: call.method === 'GET' ? undefined : JSON.stringify(call.body || {}) });
      }).then(function (r) {
        return r.json().catch(function () { return {}; }).then(function (data) { return { ok: r.ok, data: data }; });
      }).then(function (res) {
        var ui = call.ui || {};
        var note = res.ok ? (ui.note || '') : (res.data && res.data.message ? String(res.data.message).replace(/<[^>]+>/g, '') : 'That did not work.');
        var summary = '';
        if (res.ok && ui.count) {
          var count = pick(res.data, ui.count), total = pick(res.data, ui.total), mu = Number(pick(res.data, ui.minor_unit) || 0);
          summary = count + (Number(count) === 1 ? ' item' : ' items') + (total !== undefined ? ' · ' + (pick(res.data, ui.prefix) || '') + money(total, mu) : '');
        }
        if (!quiet && (note || summary || !res.ok)) toast({ text: note, sub: summary, link: res.ok ? ui.link : null, linkLabel: ui.link_label, error: !res.ok });
        var reported = '';
        if (res.ok && ui.report && ui.report.length) {
          var out = {}; ui.report.forEach(function (p) { out[p] = pickAll(res.data, p); });
          reported = JSON.stringify(out).slice(0, 600);
        }
        clientEvents.push({ tool: tool || 'action', ok: !!res.ok, note: ((note || 'done') + (reported ? ' data: ' + reported : '')).slice(0, 760) });
        try {
          document.dispatchEvent(new CustomEvent('wpos-agent:client-done', { detail: { tool: tool, ok: res.ok } }));
          if (res.ok && window.jQuery) window.jQuery(document.body).trigger('wc_fragment_refresh');
        } catch (e) { /* ignore */ }
        return { ok: !!res.ok, note: note, data: res.data, ui: ui };
      }).catch(function () { if (!quiet) toast({ text: 'That did not work.', error: true }); return { ok: false }; });
    }
    function toast(t) {
      var n = el('div', 'toast');
      var g = el('div', 'grow');
      if (t.text) g.appendChild(el('div', t.error ? 'err' : '', t.text));
      if (t.sub) g.appendChild(el('div', 'sub', t.sub));
      n.appendChild(g);
      if (t.link && sameSite(t.link)) { var a = el('a', 'btn', t.linkLabel || 'Open'); a.href = new URL(t.link, location.href).href; n.appendChild(a); }
      toasts.appendChild(n); scrollTo(n);
      setTimeout(function () { n.remove(); }, t.link ? 12000 : 6000);
    }
    function scrollTo(n) { try { n.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); } catch (e) { /* ignore */ } }

    // ---- Streaming chat turn (used by chat and answer blocks)
    // opts.voice: the reply is also spoken (audio events); opts.signal aborts it (talked over).
    function ask(message, handlers, opts) {
      opts = opts || {};
      openCard = null; // a spoken yes/no only answers a card from the turn that showed it
      var events = clientEvents.splice(0, 5);
      return api(agent, '/chat', { message: message, conversation_id: conversationId, page: page(), client_events: events, voice: !!opts.voice }, false, opts.signal)
        .then(function (r) {
          if (r.status === 429) throw new Error('slow');
          if (!r.ok || !r.body) throw new Error('chat');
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
                if (ev[1] === 'meta') remember(data.conversation_id);
                if (handlers[ev[1]]) handlers[ev[1]](data);
              });
              return pump();
            });
          }
          return pump();
        });
    }
    function productCards(items) {
      var row = el('div', 'cards');
      items.forEach(function (p) {
        var it = el('div', 'it');
        it.appendChild(cardMedia(p.image, p.name || p.title));
        var b = el('div', 'b');
        var t = el(p.url && sameSite(p.url) ? 'a' : 'div', 't', p.name || p.title); if (t.tagName === 'A') t.href = p.url; b.appendChild(t);
        if (p.price) b.appendChild(el('div', 'p', p.price));
        if (p.subtitle) b.appendChild(el('div', 's', p.subtitle));
        if (p.in_stock !== undefined) b.appendChild(el('div', 'stock' + (p.in_stock ? (p.stock_left ? ' low' : '') : ' out'), p.in_stock ? (p.stock_left ? 'Only ' + p.stock_left + ' left' : 'In stock') : 'Out of stock'));
        var acts = el('div', 'acts');
        if (p.add_to_cart && sameSite(p.add_to_cart)) { var add = el('a', 'btn', 'Add to cart'); add.href = p.add_to_cart; acts.appendChild(add); }
        if (acts.childNodes.length) b.appendChild(acts);
        it.appendChild(b); row.appendChild(it);
      });
      return row;
    }
    function sources(items) {
      var box = el('div', 'src');
      items.forEach(function (s) { if (!sameSite(s.url)) return; var a = el('a', '', s.title || s.url); a.href = s.url; box.appendChild(a); });
      return box;
    }

    // ---- Blocks
    var R = {
      stack: function (n) {
        var d = el('div', 'stack' + (n.direction === 'row' ? ' row' : '') + (n.wrap ? ' wrap' : ''));
        kids(n, d); return d;
      },
      grid: function (n) {
        var d = el('div', 'grid');
        d.style.gridTemplateColumns = n.columns ? 'repeat(' + n.columns + ', minmax(0, 1fr))' : 'repeat(auto-fit, minmax(' + (n.min_width || 220) + 'px, 1fr))';
        if (n.columns && n.min_width) d.style.gridTemplateColumns = 'repeat(auto-fit, minmax(max(' + n.min_width + 'px, calc(100% / ' + n.columns + ' - 12px)), 1fr))';
        kids(n, d); return d;
      },
      card: function (n, scope) {
        var d = el('div', 'card');
        if (n.title) { var h = el('h3', 'ct'); boundText(h, n.title, scope); d.appendChild(h); }
        if (n.subtitle) { var s = el('p', 'cs'); boundText(s, n.subtitle, scope); d.appendChild(s); }
        kids(n, d, scope); return d;
      },
      split: function (n, scope) {
        var d = el('div', 'split'), r = (n.ratio || '1:1').split(':');
        d.style.gridTemplateColumns = r[0] + 'fr ' + r[1] + 'fr';
        kids(n, d, scope); return d;
      },
      tabs: function (n, scope) {
        var d = el('div', 'stack'), bar = el('div', 'tabs'), panes = [];
        bar.setAttribute('role', 'tablist');
        (n.children || []).forEach(function (c, i) {
          var b = el('button', 'tab', (n.labels || [])[i] || ('Tab ' + (i + 1)));
          b.setAttribute('role', 'tab');
          var p = render(c, scope); panes.push(p);
          b.onclick = function () { panes.forEach(function (x, j) { x.style.display = j === i ? '' : 'none'; bar.children[j].setAttribute('aria-selected', j === i ? 'true' : 'false'); }); };
          bar.appendChild(b);
        });
        d.appendChild(bar);
        panes.forEach(function (p, i) { p.style.display = i ? 'none' : ''; d.appendChild(p); });
        if (bar.children[0]) bar.children[0].setAttribute('aria-selected', 'true');
        return d;
      },
      steps: function (n, scope) {
        var v = n.var || 'step', count = (n.children || []).length;
        stepsInfo = { var: v, count: count };
        if (!vars[v]) vars[v] = 1;
        var d = el('div', 'stack'), prog = null, bar = null;
        if (n.progress) {
          prog = el('div', 'progress'); bar = el('div', 'bar'); var fill = el('i'); bar.appendChild(fill);
          d.appendChild(prog); d.appendChild(bar);
        }
        var panes = (n.children || []).map(function (c) { var p = render(c, scope); d.appendChild(p); return p; });
        var paint = function () {
          var cur = Math.max(1, Math.min(count, Number(vars[v]) || 1));
          panes.forEach(function (p, i) {
            var on = i + 1 === cur, was = p.style.display !== 'none';
            p.style.display = on ? '' : 'none';
            if (on && !was) setTimeout(reveal, 0);
          });
          if (prog) { prog.textContent = 'Step ' + cur + ' of ' + count; bar.firstChild.style.width = (cur / count * 100) + '%'; }
        };
        paint(); watch([v], paint);
        return d;
      },
      heading: function (n, scope) { var h = el('h' + (n.level || 2)); boundText(h, n.text, scope); return h; },
      text: function (n, scope) { var p = el('p', n.muted ? 'muted' : ''); boundText(p, n.text, scope, true); return p; },
      image: function (n) {
        var i = el('img', 'img'); if (httpsOrSite(n.src)) i.src = n.src; i.alt = n.alt || ''; i.loading = 'lazy';
        if (n.height) { i.style.height = n.height + 'px'; i.style.objectFit = n.fit || 'cover'; }
        return i;
      },
      badge: function (n, scope) { var b = el('span', 'badge ' + (n.tone || '')); boundText(b, n.text, scope); return b; },
      divider: function () { return el('hr'); },
      spacer: function (n) { var s = el('div'); s.style.height = ((n.size || 2) * 8) + 'px'; return s; },
      choice: function (n, scope) {
        var d = el('div', 'field');
        if (n.label) { var l = el('div', 'lbl'); boundText(l, n.label, scope); d.appendChild(l); }
        var box = el('div', 'choices ' + (n.layout === 'chips' ? 'chips' : n.layout === 'list' ? 'list' : ''));
        box.setAttribute('role', n.multiple ? 'group' : 'radiogroup');
        var btns = (n.options || []).map(function (o) {
          var b = el('button', 'opt'); b.type = 'button'; b.setAttribute('role', n.multiple ? 'checkbox' : 'radio');
          if (o.image && n.layout !== 'chips') { var im = el('img'); im.src = o.image; im.alt = ''; b.appendChild(im); }
          b.appendChild(el('span', '', o.label));
          if (o.description && n.layout !== 'chips') b.appendChild(el('small', '', o.description));
          b.onclick = function () {
            if (n.multiple) {
              var cur = Array.isArray(vars[n.var]) ? vars[n.var].slice() : [];
              var at = cur.indexOf(o.value); if (at === -1) cur.push(o.value); else cur.splice(at, 1);
              set(n.var, cur);
            } else { set(n.var, o.value); if (n.then) run(n.then, scope); }
          };
          box.appendChild(b); return { b: b, v: o.value };
        });
        var paint = function () {
          btns.forEach(function (x) {
            var v = vars[n.var], on = Array.isArray(v) ? v.indexOf(x.v) !== -1 : String(v) === String(x.v);
            x.b.setAttribute('aria-checked', on ? 'true' : 'false');
          });
        };
        paint(); watch([n.var], paint);
        d.appendChild(box); return d;
      },
      input: function (n, scope) {
        var d = el('label', 'field');
        if (n.label) { var l = el('span', 'lbl'); boundText(l, n.label + (n.required ? ' *' : ''), scope); d.appendChild(l); }
        var i = el(n.kind === 'textarea' ? 'textarea' : 'input');
        if (n.kind !== 'textarea') i.type = n.kind || 'text';
        if (n.placeholder) i.placeholder = n.placeholder;
        if (n.required) i.required = true;
        i.value = show(vars[n.var]);
        i.oninput = function () { set(n.var, i.value); };
        // Reflect outside changes (reset, set actions) without fighting the typist.
        watch([n.var], function () { if (shadow.activeElement !== i) i.value = show(vars[n.var]); });
        d.appendChild(i); return d;
      },
      select: function (n, scope) {
        var d = el('label', 'field');
        if (n.label) { var l = el('span', 'lbl'); boundText(l, n.label, scope); d.appendChild(l); }
        var s = el('select');
        s.appendChild(el('option', '', '—'));
        (n.options || []).forEach(function (o) { var op = el('option', '', o.label); op.value = o.value; s.appendChild(op); });
        s.value = show(vars[n.var]);
        s.onchange = function () { set(n.var, s.value); };
        watch([n.var], function () { s.value = show(vars[n.var]); });
        d.appendChild(s); return d;
      },
      range: function (n, scope) {
        var d = el('label', 'field'), top = el('div', 'stack row');
        top.style.justifyContent = 'space-between';
        var l = el('span', 'lbl'); if (n.label) boundText(l, n.label, scope);
        var v = el('span', 'rangev'); top.appendChild(l); top.appendChild(v);
        var i = el('input'); i.type = 'range'; i.min = n.min; i.max = n.max; i.step = n.step || 1;
        if (n.label) i.setAttribute('aria-label', tpl(n.label, ctx(scope)));
        if (vars[n.var] === undefined) vars[n.var] = n.min;
        i.value = vars[n.var];
        var suffix = n.suffix ? (/^[A-Za-z]/.test(n.suffix) ? ' ' : '') + n.suffix : '';
        var paint = function () { v.textContent = (n.prefix || '') + vars[n.var] + suffix; i.value = vars[n.var]; };
        i.oninput = function () { set(n.var, Number(i.value)); };
        paint(); watch([n.var], paint);
        d.appendChild(top); d.appendChild(i); return d;
      },
      search: function (n, scope) {
        var f = el('form', 'search'), i = el('input'), b = el('button', 'btn', n.button || 'Search');
        i.type = 'search'; i.placeholder = n.placeholder || 'Search…'; i.value = show(vars[n.var]); i.setAttribute('aria-label', n.placeholder || 'Search');
        b.type = 'submit';
        f.onsubmit = function (e) { e.preventDefault(); if (!i.value.trim()) return; set(n.var, i.value.trim()); run(n.action, scope); };
        f.appendChild(i); f.appendChild(b); return f;
      },
      // A voice call, inline: an orb to tap, live captions, cards from the answer.
      voice: function (n) {
        var d = el('div', 'vblock'), orbBtn = el('button', 'vorb');
        var chip = el('div', 'vchipst'), dot = el('i'), vlabel = el('span', '', 'Voice');
        chip.appendChild(dot); chip.appendChild(vlabel);
        var title = el('p', 'vtitle', n.label || 'Talk to us'), stateEl = el('div', 'vstate');
        stateEl.setAttribute('role', 'status');
        orbBtn.type = 'button';
        orbBtn.setAttribute('aria-label', n.label || 'Talk to us');
        var canvas = document.createElement('canvas'); canvas.setAttribute('aria-hidden', 'true');
        orbBtn.appendChild(el('span', 'vfall'));
        var mic = el('span', 'vmic'); mic.innerHTML = '<svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><rect x="9" y="2" width="6" height="12" rx="3"/><path d="M5 10a7 7 0 0 0 14 0"/><path d="M12 17v4"/></svg>';
        orbBtn.appendChild(mic);
        var sub = el('p', 'vsub', n.subtitle || 'Tap the circle and just talk.');
        var capU = el('p', 'cu'), capA = el('p', 'ca'), caps = el('div', 'vcap'); caps.appendChild(capU); caps.appendChild(capA);
        capA.setAttribute('aria-live', 'polite');
        var errEl = el('p', 'verr'); errEl.hidden = true;
        var endBtn = el('button', 'vend'); endBtn.type = 'button'; endBtn.hidden = true;
        endBtn.innerHTML = '<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor" aria-hidden="true"><path d="M12 9c-1.6 0-3.15.25-4.6.72v3.1c0 .39-.23.74-.56.9-.98.49-1.87 1.12-2.66 1.85-.18.18-.43.28-.7.28-.28 0-.53-.11-.71-.29L.29 13.08a.996.996 0 0 1 0-1.41C3.34 8.78 7.46 7 12 7s8.66 1.78 11.71 4.67c.18.18.29.43.29.71 0 .28-.11.53-.29.71l-2.48 2.48c-.18.18-.43.29-.71.29-.27 0-.52-.11-.7-.28a11.27 11.27 0 0 0-2.67-1.85.996.996 0 0 1-.56-.9v-3.1C15.15 9.25 13.6 9 12 9z"/></svg><span>End call</span>';
        var extra = el('div', 'stack');
        [chip, orbBtn, title, sub, stateEl, caps, errEl, endBtn, extra].forEach(function (x) { d.appendChild(x); });
        if (!CFG.voiceScript) { sub.textContent = 'Voice is not available here.'; orbBtn.disabled = true; return d; }
        // The orb animates only while the block is on screen. A call ends when its
        // block is hidden (experience closed, another step shown): no mic left on.
        var orbR = null, inView = false;
        function mountOrb() {
          if (orbR || !inView || !window.WPOSVoice || !window.WPOSVoice.orb) return;
          if (!canvas.parentNode) orbBtn.insertBefore(canvas, orbBtn.firstChild);
          orbR = window.WPOSVoice.orb(canvas, { accent: getComputedStyle(d).getPropertyValue('--a').trim() });
          if (vstate !== 'idle') orbR.setState(vstate);
        }
        function unmountOrb() {
          if (orbR) { orbR.destroy(); orbR = null; }
          if (canvas.parentNode) canvas.parentNode.removeChild(canvas);
        }
        if (!window.WPOSVoice) {
          var sc = document.querySelector('script[data-wpos-voice]');
          if (!sc) { sc = document.createElement('script'); sc.src = CFG.voiceScript; sc.async = true; sc.setAttribute('data-wpos-voice', '1'); document.head.appendChild(sc); }
          sc.addEventListener('load', mountOrb);
        }
        if (window.IntersectionObserver) {
          new IntersectionObserver(function (entries) {
            inView = entries[entries.length - 1].isIntersecting;
            if (inView) mountOrb(); else unmountOrb();
            if (call && !d.getClientRects().length) endBtn.onclick();
          }).observe(d);
        } else { inView = true; setTimeout(mountOrb, 0); }
        var call = null, vstate = 'idle', greeted = false;
        var CHIP = { connecting: 'Connecting', listening: 'Listening', thinking: 'Thinking', speaking: 'Speaking', paused: 'Paused', ended: 'Voice', error: 'Voice off' };
        var TEXT = { connecting: 'Connecting…', listening: 'Listening…', thinking: 'Thinking…', speaking: 'Speaking…', paused: 'Paused. Tap the circle to keep talking.', ended: 'Call ended.' };
        var ERR = { mic_denied: 'Microphone access is blocked. Allow it to talk.', no_mic: 'No microphone found.', unsupported: 'This browser cannot do voice.', slow_down: 'Too many calls. Try again shortly.' };
        function caption(text) {
          text = String(text || '').replace(/\[([^\]]+)\]\([^)]+\)/g, '$1').replace(/https?:\/\/\S+/g, '').replace(/[*_`#>]/g, '').replace(/\s+/g, ' ').replace(/^ /, '');
          var prev = capA.getAttribute('data-t') || '';
          if (!text || text.indexOf(prev) !== 0) { capA.textContent = ''; prev = ''; }
          var tokens = text.slice(prev.length).split(/(\s+)/), last = capA.lastChild;
          if (prev && last && !/\s$/.test(prev) && tokens.length && tokens[0] && !/^\s/.test(tokens[0])) last.textContent += tokens.shift();
          tokens.forEach(function (w) { if (!w) return; var sp = document.createElement('span'); sp.textContent = w; capA.appendChild(sp); });
          while (capA.childNodes.length > 90) capA.removeChild(capA.firstChild);
          capA.setAttribute('data-t', text);
        }
        function setState(st) {
          vstate = st;
          d.className = 'vblock s-' + st;
          vlabel.textContent = CHIP[st] || 'Voice';
          if (orbR) orbR.setState(st);
          if (TEXT[st]) stateEl.textContent = TEXT[st];
          var live = st !== 'ended' && st !== 'error';
          title.hidden = sub.hidden = live && st !== 'connecting';
          orbBtn.setAttribute('aria-label', st === 'paused' ? 'Keep talking' : st === 'speaking' ? 'Interrupt' : (n.label || 'Talk to us'));
          if (!live) { call = null; endBtn.hidden = true; }
        }
        function stream(path, h, signal) {
          return api(agent, path, {}, false, signal).then(function (r) {
            if (!r.ok || !r.body) throw new Error('voice');
            var reader = r.body.getReader(), dec = new TextDecoder(), buf = '';
            function pump() {
              return reader.read().then(function (res) {
                if (res.done) return;
                buf += dec.decode(res.value, { stream: true });
                var parts = buf.split('\n\n'); buf = parts.pop();
                parts.forEach(function (c) {
                  var ev = /^event: (.+)$/m.exec(c), dt = /^data: (.*)$/m.exec(c);
                  if (!ev || !dt) return;
                  var data; try { data = JSON.parse(dt[1]); } catch (e) { return; }
                  if (ev[1] === 'audio') h.audio(data); else if (ev[1] === 'delta') h.text(data.text);
                });
                return pump();
              });
            }
            return pump();
          });
        }
        function abortable() {
          var ac = window.AbortController ? new AbortController() : null, aborted = false;
          return { ac: ac, abort: function () { aborted = true; if (ac) ac.abort(); }, settle: function (h) { return [function () { if (!aborted) h.done(); }, function () { if (!aborted) h.fail(); }]; } };
        }
        function start() {
          if (call || !window.WPOSVoice) return;
          mountOrb();
          endBtn.hidden = false; errEl.hidden = true; capU.textContent = ''; caption(''); extra.textContent = '';
          call = window.WPOSVoice.start({
            session: function () {
              return api(agent, '/voice/session', {}).then(function (r) {
                return r.json().catch(function () { return {}; }).then(function (x) { if (!r.ok) throw new Error(r.status === 429 ? 'slow_down' : 'voice_unavailable'); return x; });
              });
            },
            greet: greeted || conversationId ? null : function (h) {
              greeted = true;
              var a = abortable(); var s = a.settle(h);
              stream('/voice/greeting', h, a.ac && a.ac.signal).then(s[0], s[1]);
              return a;
            },
            turn: function (text, h) {
              var a = abortable(); var s = a.settle(h), shown = {};
              var addCards = function (items) {
                var fresh = (items || []).filter(function (c) { var k = c.url || c.name || c.title; if (!k || shown[k]) return false; shown[k] = 1; return true; });
                if (fresh.length) extra.appendChild(productCards(fresh));
              };
              extra.textContent = '';
              ask(text, {
                delta: function (x) { h.text(x.text); },
                audio: function (x) { h.audio(x); },
                products: function (x) { addCards(x.items); },
                cards: function (x) { addCards(x.items); },
                client: function (x) { runClient(x, x.tool); },
                action: function (x) {
                  if (!x.title) {
                    var f = x.fields || {};
                    x = { id: x.id, tool: x.tool, title: f.kind === 'handoff' ? 'Send this question to the team' : 'Send your details to the team',
                      display: [['Name', f.name], ['Email', f.email], ['Phone', f.phone], ['Message', f.message]] };
                  }
                  confirmCard(x);
                }
              }, { voice: true, signal: a.ac && a.ac.signal }).then(s[0], s[1]);
              return a;
            },
            confirm: function () { return openCard; },
            onState: setState,
            onPartial: function (t) { capU.textContent = t; },
            onFinal: function (t) { capU.textContent = t; caption(''); },
            onReplyText: caption,
            onLevels: function (i, o) { if (orbR) orbR.setLevel(vstate === 'speaking' ? o : vstate === 'listening' ? i : 0); },
            onError: function (code) { errEl.hidden = false; errEl.textContent = ERR[code] || 'Voice is not available right now.'; }
          });
        }
        orbBtn.onclick = function () {
          if (!call) start();
          else if (vstate === 'paused') call.resume();
          else if (vstate === 'speaking') call.interrupt();
        };
        endBtn.onclick = function () { if (call) { call.stop(); call = null; } setState('ended'); };
        return d;
      },
      chat: function (n, scope) {
        var d = el('div', 'chat'); d.style.height = (n.height || 520) + 'px';
        var log = el('div', 'log'); log.setAttribute('role', 'log'); log.setAttribute('aria-live', 'polite');
        var form = el('form', 'inp'), ta = el('textarea'), send = el('button', 'cb');
        send.innerHTML = '<svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 19V5M5.5 11.5L12 5l6.5 6.5"/></svg>';
        send.setAttribute('aria-label', 'Send'); ta.rows = 1;
        ta.placeholder = n.placeholder || 'Type your question…'; ta.setAttribute('aria-label', ta.placeholder); send.type = 'submit';
        ta.oninput = function () { ta.style.height = '22px'; ta.style.height = Math.min(132, ta.scrollHeight) + 'px'; };
        form.appendChild(ta); form.appendChild(send);
        d.appendChild(log); d.appendChild(form);
        var busy = false, started = false;
        function scroll() { log.scrollTop = log.scrollHeight; }
        function greet() {
          log.textContent = '';
          if (n.greeting) { var g = el('div', 'm bot'); boundText(g, n.greeting, scope); log.appendChild(g); }
          if (n.suggestions && n.suggestions.length) {
            var sg = el('div', 'sugs');
            n.suggestions.forEach(function (s) { var b = el('button', 'sug', s); b.type = 'button'; b.onclick = function () { sg.remove(); go(s); }; sg.appendChild(b); });
            log.appendChild(sg);
          }
        }
        function go(text) {
          if (busy || !text) return;
          busy = true; send.disabled = true;
          var me = el('div', 'm me', text); log.appendChild(me);
          var st = typing(); log.appendChild(st); scroll();
          var context = n.context ? tpl(n.context, ctx(scope)) : '';
          var bot = null, answer = '', later = [], turnCards = [];
          ask(context ? text + '\n\n(What I chose: ' + context + ')' : text, {
            status: function () { st.querySelector('.tl').textContent = 'Looking that up…'; },
            delta: function (x) { if (!bot) { bot = el('div', 'm bot'); log.insertBefore(bot, st); } answer += x.text; richText(bot, answer); scroll(); },
            citations: function (x) { later.push(sources(x.items || [])); },
            products: function (x) { turnCards = turnCards.concat(x.items || []); },
            cards: function (x) { turnCards = turnCards.concat(x.items || []); },
            client: function (x) { later.push(function () { return runClient(x, x.tool); }); },
            action: function (x) {
              // Site actions carry a title; a message to the team (lead, callback, handoff) is shown with its fields.
              if (!x.title) {
                var f = x.fields || {};
                x = { id: x.id, tool: x.tool, title: f.kind === 'handoff' ? 'Send this question to the team' : 'Send your details to the team',
                  display: [['Name', f.name], ['Email', f.email], ['Phone', f.phone], ['Message', f.message]] };
              }
              later.push(function () { return confirmCard(x); });
            },
            fallback: function (x) { if (x.reason === 'busy') later.push(el('div', 'note', 'Lots of questions right now. Please try again in a minute.')); else if (!answer) later.push(el('div', 'note', 'Sorry, I could not answer that right now.')); }
          }).catch(function (e) {
            log.insertBefore(el('div', 'm bot', e.message === 'slow' ? 'You are sending messages quickly. Please wait a moment.' : 'Sorry, something went wrong.'), st);
          }).then(function () {
            st.remove();
            // One row of cards per reply, each product once (a reply can search several times).
            var seen = {}, uniq = turnCards.filter(function (c) { var k = c.url || c.name || c.title; if (!k || seen[k]) return false; seen[k] = 1; return true; });
            if (uniq.length) log.appendChild(productCards(uniq));
            later.forEach(function (x) { if (typeof x === 'function') x(); else log.appendChild(x); });
            busy = false; send.disabled = false; scroll();
          });
        }
        form.onsubmit = function (e) { e.preventDefault(); var t = ta.value.trim(); ta.value = ''; go(t); };
        ta.onkeydown = function (e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); form.onsubmit(e); } };
        greet();
        var inst = { kind: 'chat', send: go, reset: function () { greet(); started = false; } };
        function maybeStart() { if (n.start && !started && visible(d)) { started = true; go(tpl(n.start, ctx(scope))); } }
        revealers.push(maybeStart);
        setTimeout(maybeStart, 0);
        if (n.id) blocks[n.id] = inst; else blocks['chat_' + Object.keys(blocks).length] = inst;
        return d;
      },
      answer: function (n, scope) {
        var d = el('div', 'stack'), box = el('div', 'answer'), extra = el('div', 'stack');
        box.textContent = n.placeholder || '';
        if (!n.placeholder) box.style.display = 'none';
        d.appendChild(box); d.appendChild(extra);
        var asked = false;
        function doAsk() {
          asked = true; box.style.display = ''; box.textContent = ''; extra.textContent = '';
          var shown = {}, row = null;
          function addCards(items) {
            var fresh = items.filter(function (c) { var k = c.url || c.name || c.title; if (!k || shown[k]) return false; shown[k] = 1; return true; });
            if (!fresh.length) return;
            var add = productCards(fresh);
            if (!row) { row = add; extra.appendChild(row); } else { while (add.firstChild) row.appendChild(add.firstChild); }
          }
          box.classList.add('loading');
          ['w90', 'w70', 'w40'].forEach(function (w) { box.appendChild(el('div', 'line shimmer ' + w)); });
          box.appendChild(typing());
          var text = '';
          return ask(tpl(n.prompt, ctx(scope)), {
            delta: function (x) { box.classList.remove('loading'); text += x.text; richText(box, text); },
            citations: function (x) { extra.appendChild(sources(x.items || [])); },
            // Several searches in one answer: one row of cards, each product once.
            products: function (x) { addCards(x.items || []); },
            cards: function (x) { addCards(x.items || []); },
            fallback: function (x) { box.classList.remove('loading'); if (!text) box.textContent = x.reason === 'busy' ? 'Lots of questions right now. Please try again in a minute.' : 'Sorry, I could not answer that right now.'; }
          }).catch(function () { box.classList.remove('loading'); box.textContent = 'Sorry, something went wrong.'; });
        }
        var inst = { kind: 'answer', ask: doAsk, reset: function () { asked = false; box.textContent = n.placeholder || ''; extra.textContent = ''; } };
        function maybe() { if (n.auto && !asked && visible(d)) doAsk(); }
        revealers.push(maybe);
        setTimeout(maybe, 0);
        if (n.id) blocks[n.id] = inst; else blocks['answer_' + Object.keys(blocks).length] = inst;
        return d;
      },
      results: function (n, scope) {
        var d = el('div', 'stack'), out = el('div');
        d.appendChild(out);
        var seq = 0, ran = false;
        function draw(data, cards) {
          out.textContent = '';
          var items;
          if (n.item) {
            var list = n.list_path ? pick(data, n.list_path) : data;
            items = (Array.isArray(list) ? list : []).map(function (raw) {
              return { raw: raw, title: show(pick(raw, n.item.title)), subtitle: String(show(pick(raw, n.item.subtitle))).replace(/<[^>]+>/g, '').slice(0, 140),
                image: pick(raw, n.item.image), price: priceText(raw, n), url: pick(raw, n.item.url), badge: show(pick(raw, n.item.badge)) };
            });
          } else {
            items = (cards || []).map(function (c) { return { raw: c, title: c.title, subtitle: c.subtitle, image: c.image, price: c.price, url: c.url }; });
          }
          items = items.slice(0, n.limit || 12);
          if (!items.length) { out.appendChild(el('div', 'note', n.empty || 'Nothing found.')); return; }
          if (n.layout === 'table' && n.columns) {
            var t = el('table'), hr = el('tr');
            n.columns.forEach(function (c) { hr.appendChild(el('th', '', c.label)); });
            if (n.item_actions && n.item_actions.length) hr.appendChild(el('th', '', ''));
            t.appendChild(hr);
            items.forEach(function (it) {
              var tr = el('tr');
              n.columns.forEach(function (c) { tr.appendChild(el('td', '', show(pick(it.raw, c.field)))); });
              if (n.item_actions && n.item_actions.length) { var td = el('td'); itemActions(it, td); tr.appendChild(td); }
              t.appendChild(tr);
            });
            out.appendChild(t); return;
          }
          var wrap = el('div', n.layout === 'list' ? 'lst' : 'cards');
          items.forEach(function (it) {
            var c = el('div', 'it');
            c.appendChild(cardMedia(it.image, it.title));
            var b = el('div', 'b');
            var t = el(it.url && sameSite(it.url) ? 'a' : 'div', 't', it.title); if (t.tagName === 'A') t.href = it.url; b.appendChild(t);
            if (it.badge) b.appendChild(el('span', 'badge', it.badge));
            if (it.price) b.appendChild(el('div', 'p', it.price));
            if (it.subtitle) b.appendChild(el('div', 's', it.subtitle));
            var acts = el('div', 'acts'); itemActions(it, acts); if (acts.childNodes.length) b.appendChild(acts);
            c.appendChild(b); wrap.appendChild(c);
          });
          out.appendChild(wrap);
        }
        function itemActions(it, parent) {
          (n.item_actions || []).forEach(function (ia, i) {
            var b = el('button', 'btn' + (i ? ' secondary' : ''), ia.label);
            b.onclick = function () { b.disabled = true; run(ia.action, { item: it.raw }).then(function () { b.disabled = false; }); };
            parent.appendChild(b);
          });
        }
        var lastKey = null;
        function refresh(force) {
          ran = true;
          var key = JSON.stringify(tplArgs(n.args || {}, ctx(scope)));
          if (force !== true && key === lastKey) return Promise.resolve();
          lastKey = key;
          var my = ++seq;
          out.textContent = ''; out.appendChild(n.layout === 'table' || n.layout === 'list' ? el('div', 'skel shimmer') : skeletonCards(Math.min(3, n.limit || 3)));
          return api(agent, '/tool', { tool: n.tool, args: tplArgs(n.args || {}, ctx(scope)), conversation_id: conversationId, page: page() })
            .then(function (r) { return r.json(); })
            .then(function (res) {
              if (my !== seq) return;
              if (!res.ok) { out.textContent = ''; out.appendChild(el('div', 'err', res.message || 'Could not load this right now.')); return; }
              if (res.client) { // a browser GET: the visitor's own session
                return runClient(res.client, n.tool, true).then(function (cr) { if (my === seq) draw(cr && cr.data, null); });
              }
              draw(res.data, res.cards);
            })
            .catch(function () { if (my === seq) { out.textContent = ''; out.appendChild(el('div', 'err', 'Could not load this right now.')); } });
        }
        var timer = null, used = varsIn(n.args || {});
        if (used.length && n.auto !== false) watch(used, function () { clearTimeout(timer); timer = setTimeout(function () { if (visible(d)) refresh(); }, 350); });
        function maybe() { if (n.auto !== false && !ran && visible(d)) refresh(); }
        revealers.push(maybe);
        setTimeout(maybe, 0);
        var inst = { kind: 'results', refresh: function () { return refresh(true); }, reset: function () { ran = false; lastKey = null; out.textContent = ''; } };
        if (n.id) blocks[n.id] = inst; else blocks['results_' + Object.keys(blocks).length] = inst;
        return d;
      },
      cart: function (n, scope) {
        var d = el('div', 'card');
        if (n.title) { var h = el('h4', 'ct'); boundText(h, n.title, scope); d.appendChild(h); }
        var line = el('div', 'note', '…'), act = el('div', 'stack row');
        d.appendChild(line); d.appendChild(act);
        function refresh() {
          return api(agent, '/tool', { tool: n.tool, args: {}, conversation_id: conversationId, page: page() })
            .then(function (r) { return r.json(); })
            .then(function (res) {
              if (!res.ok || !res.client) { line.textContent = ''; return; }
              return runClient(res.client, n.tool, true).then(function (cr) {
                var ui = (cr && cr.ui) || {}, data = cr && cr.data;
                if (!cr || !cr.ok) { line.textContent = ''; return; }
                var count = pick(data, ui.count), total = pick(data, ui.total), mu = Number(pick(data, ui.minor_unit) || 0);
                line.textContent = Number(count) ? count + (Number(count) === 1 ? ' item' : ' items') + (total !== undefined ? ' · ' + (pick(data, ui.prefix) || '') + money(total, mu) : '') : 'Your cart is empty.';
                act.textContent = '';
                if (Number(count) && ui.link && sameSite(ui.link)) { var a = el('a', 'btn', ui.link_label || 'Checkout'); a.href = new URL(ui.link, location.href).href; act.appendChild(a); }
              });
            }).catch(function () { line.textContent = ''; });
        }
        document.addEventListener('wpos-agent:client-done', function (e) { if (!e.detail || e.detail.tool !== n.tool) setTimeout(refresh, 150); });
        setTimeout(refresh, 0);
        var inst = { kind: 'cart', refresh: refresh };
        if (n.id) blocks[n.id] = inst; else blocks['cart_' + Object.keys(blocks).length] = inst;
        return d;
      },
      button: function (n, scope) {
        var b = el('button', 'btn ' + (n.variant && n.variant !== 'primary' ? n.variant : '') + (n.full ? ' full' : ''));
        b.type = 'button'; boundText(b, n.label, scope);
        b.onclick = function () { b.disabled = true; run(n.action, scope).then(function () { b.disabled = false; }, function () { b.disabled = false; }); };
        return b;
      }
    };
    function kids(n, parent, scope) { (n.children || []).forEach(function (c) { parent.appendChild(render(c, scope)); }); }
    function render(n, scope) {
      var fn = R[n.type];
      var node = fn ? fn(n, scope) : el('div');
      return common(n, node, scope);
    }

    body.appendChild(render(spec.root, null));
    body.appendChild(toasts);
    // The preview page says what a preview does at the top; visitors get the AI note.
    if (!CFG.preview) body.appendChild(el('div', 'disc', 'Powered by AI. It can make mistakes.'));
  }

  /** "inherit" = the page's own font. The shadow root starts from all:initial, so read it from where we are mounted. */
  // ---- Colour: the same one-accent OKLCH system as the chat widget ---------------------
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
  function hostIsDark(from) {
    var nodes = [];
    for (var n = from; n && n.nodeType === 1; n = n.parentElement) nodes.push(n);
    nodes.push(document.body, document.documentElement);
    for (var i = 0; i < nodes.length; i++) {
      if (!nodes[i]) continue;
      var m = /rgba?\(([\d.]+),\s*([\d.]+),\s*([\d.]+)(?:,\s*([\d.]+))?/.exec(getComputedStyle(nodes[i]).backgroundColor || '');
      if (m && (m[4] === undefined || Number(m[4]) > 0.5)) return (0.2126 * lin(m[1] / 255) + 0.7152 * lin(m[2] / 255) + 0.0722 * lin(m[3] / 255)) < 0.18;
    }
    return false;
  }
  function palette(accentHex, dark) {
    var a = toOklch(hexToRgb(accentHex)), H = a[2], C = a[1];
    var nc = Math.min(C * 0.08, 0.012); // neutrals faintly tinted toward the brand
    var t = dark
      ? { surface: ok(0.205, nc, H), surface2: ok(0.245, nc, H), surface3: ok(0.285, nc, H), line: ok(0.32, nc, H), lineStrong: ok(0.40, nc, H), ink: ok(0.95, nc, H), ink2: ok(0.76, nc, H), ink3: ok(0.62, nc, H) }
      : { surface: ok(0.995, nc, H), surface2: ok(0.972, nc, H), surface3: ok(0.952, nc, H), line: ok(0.915, nc, H), lineStrong: ok(0.86, nc, H), ink: ok(0.22, nc, H), ink2: ok(0.45, nc, H), ink3: ok(0.58, nc, H) };
    var aL = dark ? Math.max(0.62, Math.min(0.82, a[0])) : Math.max(0.45, Math.min(0.70, a[0]));
    var aC = Math.min(C, 0.2);
    if (C < 0.02) { aL = a[0]; } // greyscale brands stay as given
    t.accent = C < 0.02 && !dark ? accentHex : ok(aL, aC, H);
    t.accent2 = ok(aL + 0.06, aC * 0.9, H + 28);
    t.onAccent = contrast('#ffffff', t.accent) >= 4.5 ? '#ffffff' : ok(0.18, 0.02, H);
    t.accentText = readable(aL, aC, H, t.surface, 4.5, dark);
    t.accentRing = readable(aL, aC, H, t.surface, 3, dark);
    t.accentStrong = ok(aL + (dark ? 0.06 : -0.08), aC, H);
    t.accentSoft = ok(dark ? 0.205 + (aL - 0.205) * 0.22 : 0.995 - (0.995 - aL) * 0.12, aC * (dark ? 0.35 : 0.3), H);
    t.accentSoft2 = ok(dark ? 0.205 + (aL - 0.205) * 0.32 : 0.995 - (0.995 - aL) * 0.2, aC * (dark ? 0.45 : 0.4), H);
    t.success = ok(dark ? 0.70 : 0.56, 0.14, 150);
    t.danger = ok(dark ? 0.68 : 0.56, 0.19, 27);
    t.warning = ok(dark ? 0.80 : 0.68, 0.15, 70);
    return t;
  }

  var KEBAB = { surface2: 'surface-2', surface3: 'surface-3', lineStrong: 'line-strong', ink2: 'ink-2', ink3: 'ink-3', accent2: 'accent-2', onAccent: 'on-accent', accentText: 'accent-text', accentRing: 'accent-ring', accentStrong: 'accent-strong', accentSoft: 'accent-soft', accentSoft2: 'accent-soft-2' };

  function pageFont(n) {
    var host = n.getRootNode && n.getRootNode().host;
    var from = (host && host.parentElement) || document.body;
    try { return getComputedStyle(from).fontFamily || 'inherit'; } catch (e) { return 'inherit'; }
  }
  function applyTheme(n, a) {
    var t = (a && a.theme) || {};
    var accent = hex(t.accent, hex(a && a.accent_color, '#3b5bdb'));
    var host = n.getRootNode && n.getRootNode().host;
    var dark = t.mode === 'dark' || (t.mode !== 'light' && (HEX.test(t.panel_bg || '') && t.panel_bg.toLowerCase() !== '#ffffff' ? lum(t.panel_bg) < 0.18 : hostIsDark(host && host.parentElement)));
    var p = palette(accent, dark);
    for (var pk in p) n.style.setProperty('--' + (KEBAB[pk] || pk), p[pk]);
    n.classList.toggle('dark', dark);
    // The older names every block uses, now read from the generated palette.
    var v = {
      '--a': p.accent, '--at': p.onAccent, '--pb': p.surface, '--tx': p.ink,
      '--bb': p.surface2, '--bt': p.ink, '--ut': p.ink,
      '--r': Math.max(12, Math.min(20, num(t.radius, 16))) + 'px', '--fs': num(t.font_size, 15) + 'px',
      '--ff': t.font_family === 'inherit' || !t.font_family ? pageFont(n) : t.font_family
    };
    for (var k in v) n.style.setProperty(k, v[k]);
  }

  // ---- Mount every experience on the page -------------------------------------------------
  var mounted = {};
  function mountAll() {
    Object.keys(CFG.items).forEach(function (id) {
      if (mounted[id]) return;
      var item = CFG.items[id], placement = item.spec && item.spec.placement;
      var host = document.querySelector('[data-wpos-experience="' + (window.CSS && window.CSS.escape ? window.CSS.escape(id) : id) + '"]');
      if (!host && (placement === 'floating' || placement === 'sidebar' || placement === 'modal')) {
        host = el('div'); host.setAttribute('data-wpos-experience-host', id); document.body.appendChild(host);
      }
      if (!host || host.shadowRoot) return;
      try { mounted[id] = new Experience(id, item, host); } catch (e) { if (window.console) console.warn('WPOS experience', id, e); }
    });
  }
  window.wposExperiences = { open: function (id) { if (mounted[id]) mounted[id].open(); } };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mountAll); else mountAll();
})();
