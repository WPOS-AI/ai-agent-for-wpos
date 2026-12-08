/*
 * WPOS Site Agents: the voice runtime shared by the chat widget and experiences
 * (docs/site-agents-voice.md in the backend).
 *
 *   var call = WPOSVoice.start({
 *     session: function () { return Promise<{stt, output, idle_close_secs}> },  // POST /voice/session
 *     turn: function (text, h) { return { abort: fn } },  // run a chat turn with voice:true;
 *                                                        // h.audio(chunk) h.text(delta) h.done() h.fail()
 *     greet: function (h) { ... },                       // optional: speak the greeting (same handlers)
 *     confirm: function () { return { yes: fn, no: fn } | null },  // an open confirm card, if any
 *     onState(state)  // connecting | listening | thinking | speaking | paused | ended | error
 *     onPartial(text) onFinal(text) onLevels(input, output) onError(code)
 *   });
 *   call.mute(bool)  call.resume()  call.stop()
 *
 * Listening: the microphone (echo cancellation on) is resampled to 16 kHz PCM
 * and streamed to ElevenLabs Scribe v2 Realtime with a single-use token from
 * the site agent backend; Scribe's voice activity detection ends a sentence.
 * Speaking: the reply's PCM chunks are scheduled back to back on Web Audio.
 * Talking over the agent stops it at once.
 */
(function () {
  'use strict';
  if (window.WPOSVoice) return;

  var CHUNK = 1600; // 100 ms at 16 kHz
  var YES = /^(yes|yeah|yep|yup|sure|ok(ay)?|confirm(ed)?|go ahead|do it|please do|that'?s (right|correct)|correct|sí|si|claro|oui|d'accord|ja|genau|sì|certo|sim|ja graag)(?!\p{L})/iu;
  var NO = /^(no|nope|cancel|stop|don'?t|never ?mind|non|nein|não|nee)(?!\p{L})/iu;
  // A spoken answer to a confirm card must be only that: "Yes, please send it"
  // counts, "Sure, but what about Sunday?" does not.
  var YES_WORDS = /^(yes|yeah|yep|yup|sure|ok|okay|confirm|confirmed|go|ahead|do|it|please|that'?s|thats|right|correct|fine|send|book|submit|thanks|thank|you|great|perfect|sí|si|claro|oui|d'accord|ja|genau|sì|certo|sim|graag|por|favor|bitte|merci|grazie)$/i;
  var NO_WORDS = /^(no|nope|cancel|stop|don'?t|dont|never|mind|not|now|it|that|send|please|thanks|thank|you|non|nein|não|nee|merci|danke|gracias|grazie)$/i;
  function only(text, re, wordsRe) {
    var t = String(text || '').trim();
    if (!re.test(t) || /\?/.test(t)) return false;
    var w = t.toLowerCase().replace(/[.,!;:¡¿"]/g, ' ').split(/\s+/).filter(Boolean);
    return w.length <= 6 && w.every(function (x) { return wordsRe.test(x); });
  }

  // Resampling to 16 kHz Int16 runs in an AudioWorklet (off the main thread);
  // a ScriptProcessor fallback covers browsers or sites that block it.
  var WORKLET = [
    'class WposPcm16 extends AudioWorkletProcessor {',
    '  constructor() { super(); this.ratio = sampleRate / 16000; this.pos = 0; this.out = new Int16Array(' + CHUNK + '); this.n = 0; this.level = 0; this.frames = 0; }',
    '  process(inputs) {',
    '    var ch = inputs[0] && inputs[0][0]; if (!ch) return true;',
    '    var sum = 0;',
    '    for (var i = 0; i < ch.length; i++) sum += ch[i] * ch[i];',
    '    this.level = Math.max(this.level * 0.85, Math.sqrt(sum / ch.length));',
    '    while (this.pos < ch.length) {',
    '      var i0 = Math.floor(this.pos), f = this.pos - i0, a = ch[i0], b = i0 + 1 < ch.length ? ch[i0 + 1] : a;',
    '      var v = a + (b - a) * f; v = v < -1 ? -1 : v > 1 ? 1 : v;',
    '      this.out[this.n++] = v < 0 ? v * 0x8000 : v * 0x7fff;',
    '      if (this.n === this.out.length) { this.port.postMessage({ pcm: this.out.buffer, level: this.level }, [this.out.buffer]); this.out = new Int16Array(' + CHUNK + '); this.n = 0; }',
    '      this.pos += this.ratio;',
    '    }',
    '    this.pos -= ch.length;',
    '    return true;',
    '  }',
    '}',
    "registerProcessor('wpos-pcm16', WposPcm16);"
  ].join('\n');

  function b64(buf) {
    var bytes = new Uint8Array(buf), s = '', step = 0x8000;
    for (var i = 0; i < bytes.length; i += step) s += String.fromCharCode.apply(null, bytes.subarray(i, i + step));
    return btoa(s);
  }
  function unb64(s) {
    var bin = atob(s), out = new Uint8Array(bin.length);
    for (var i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i);
    return out.buffer;
  }
  function words(t) { return String(t || '').trim().split(/\s+/).filter(Boolean).length; }

  // ?wpos_voice_debug=1 (remembered for the tab): log what the audio does to the console.
  var DEBUG = false;
  try {
    if (/[?&]wpos_voice_debug=1\b/.test(location.search)) sessionStorage.setItem('wpos_voice_debug', '1');
    DEBUG = sessionStorage.getItem('wpos_voice_debug') === '1';
  } catch (e) { /* storage blocked */ }
  function dbg() { if (DEBUG && window.console) console.info.apply(console, ['[wpos-voice]'].concat([].slice.call(arguments))); }

  function start(opts) {
    var state = 'connecting', muted = false, ended = false;
    var ctx = null, stream = null, source = null, node = null, sink = null;
    var ws = null, session = null, idleTimer = null, lastHeard = Date.now();
    var current = null, replyDone = true, replyText = '';
    var playing = [], nextAt = 0, outGain = null, analyser = null, levelBuf = null, raf = 0, inLevel = 0;
    var partialAtSpeakStart = '', lastTurn = { text: '', at: 0 }, listenLost = false;

    function setState(s) {
      // Listening ended while the agent was talking: once it is done, wait for a tap.
      if (s === 'listening' && listenLost && !ended) s = 'paused';
      if (state === s) return;
      state = s;
      if (opts.onState) opts.onState(s);
    }
    function fail(code) {
      if (opts.onError) opts.onError(code);
      setState('error');
      teardown(true); // releases the mic and the AudioContext (browsers cap how many exist)
    }

    // ---- Audio out --------------------------------------------------------------------
    function ensureOutput() {
      if (outGain) return;
      outGain = ctx.createGain();
      analyser = ctx.createAnalyser();
      analyser.fftSize = 512;
      levelBuf = new Float32Array(analyser.fftSize);
      outGain.connect(analyser);
      analyser.connect(ctx.destination);
    }
    function play(chunk) {
      if (ended || !chunk || !chunk.data) return;
      ensureOutput();
      // A context the browser suspended (device change, autoplay rules) plays nothing: wake it.
      if (ctx.state !== 'running') { dbg('audio context', ctx.state, '- resuming'); ctx.resume().catch(function (e) { dbg('resume failed', e && e.message); }); }
      if (!playing.length) dbg('reply audio starts', { ctx: ctx.state, t: ctx.currentTime.toFixed(2), rate: ctx.sampleRate, chunk_rate: chunk.sample_rate });
      var pcm = new Int16Array(unb64(chunk.data));
      if (!pcm.length) return;
      var rate = chunk.sample_rate || (session && session.output && session.output.sample_rate) || 24000;
      var buf = ctx.createBuffer(1, pcm.length, rate), data = buf.getChannelData(0);
      for (var i = 0; i < pcm.length; i++) data[i] = pcm[i] / 0x8000;
      var src = ctx.createBufferSource();
      src.buffer = buf;
      src.connect(outGain);
      var now = ctx.currentTime;
      // A small lead on the first chunk absorbs network jitter; then back to back.
      if (nextAt < now + 0.02) nextAt = now + (playing.length ? 0.02 : 0.08);
      src.start(nextAt);
      nextAt += buf.duration;
      playing.push(src);
      src.onended = function () {
        playing.splice(playing.indexOf(src), 1);
        if (!playing.length && replyDone && state === 'speaking') { setState('listening'); lastHeard = Date.now(); }
      };
      if (state !== 'speaking') { partialAtSpeakStart = ''; setState('speaking'); }
    }
    function stopAudio() {
      playing.slice().forEach(function (s) { try { s.onended = null; s.stop(); } catch (e) { /* done */ } });
      playing = [];
      nextAt = 0;
    }

    /** A soft two-note "heard you" chime the moment a sentence is final. */
    function chime() {
      if (!ctx || opts.chime === false) return;
      try {
        var t = ctx.currentTime, g = ctx.createGain();
        g.connect(ctx.destination);
        g.gain.setValueAtTime(0.0001, t);
        g.gain.exponentialRampToValueAtTime(0.045, t + 0.02);
        g.gain.exponentialRampToValueAtTime(0.0001, t + 0.24);
        [660, 990].forEach(function (f, i) {
          var o = ctx.createOscillator();
          o.type = 'sine'; o.frequency.value = f;
          o.connect(g); o.start(t + i * 0.07); o.stop(t + 0.25);
        });
      } catch (e) { /* audio not ready */ }
    }

    // ---- Turns ------------------------------------------------------------------------
    function interrupt(why) {
      if (playing.length || current) dbg('interrupt', why || '');
      if (current && current.abort) { try { current.abort(); } catch (e) { /* gone */ } }
      current = null;
      replyDone = true;
      stopAudio();
    }
    function speakTurn(runner) {
      replyDone = false;
      replyText = '';
      current = runner({
        audio: play,
        text: function (d) { replyText += d; if (opts.onReplyText) opts.onReplyText(replyText); },
        done: function () {
          replyDone = true;
          current = null;
          if (!playing.length && (state === 'thinking' || state === 'speaking')) setState('listening');
          lastHeard = Date.now();
        },
        fail: function () { replyDone = true; current = null; if (state !== 'ended') setState('listening'); }
      });
    }
    function onFinal(text, typed) {
      text = String(text || '').trim();
      if (!text || words(text) === 0) return;
      lastHeard = Date.now();
      // The agent's own voice leaking past echo cancellation comes back as a
      // sentence it just said: not the visitor talking (and never shown as theirs).
      if (!typed && state === 'speaking' && echoOf(text)) { if (opts.onEcho) opts.onEcho(); return; }
      if (opts.onFinal) opts.onFinal(text);
      // An open confirm card: a clear yes or no answers it.
      var card = opts.confirm && opts.confirm();
      if (card && only(text, YES, YES_WORDS)) { interrupt(); chime(); setState('thinking'); card.yes(); setTimeout(function () { if (state === 'thinking') setState('listening'); }, 1500); return; }
      if (card && only(text, NO, NO_WORDS)) { interrupt(); card.no(); setState('listening'); return; }
      // A pause mid-thought splits a sentence in two: if the agent has not
      // really answered yet, this is the same turn, said in full.
      if (current && !replyText.trim() && Date.now() - lastTurn.at < 6000) text = (lastTurn.text + ' ' + text).trim();
      interrupt("new sentence: " + text.slice(0, 60));
      chime();
      setState('thinking');
      lastTurn = { text: text, at: Date.now() };
      speakTurn(function (h) { return opts.turn(text, h); });
    }
    function echoOf(text) {
      var said = ' ' + replyText.toLowerCase().replace(/[^\p{L}\p{N}\s]/gu, ' ').replace(/\s+/g, ' ') + ' ';
      var w = text.toLowerCase().replace(/[^\p{L}\p{N}\s]/gu, ' ').split(/\s+/).filter(Boolean);
      if (w.length < 2) return false;
      var hits = w.filter(function (x) { return said.indexOf(' ' + x + ' ') !== -1; }).length;
      return hits / w.length >= 0.8;
    }
    function onPartial(text) {
      lastHeard = Date.now();
      // Talking over the agent: stop it as soon as it is clearly speech (not
      // a cough or its own voice leaking past echo cancellation).
      var fresh = String(text || '').split(/\s+/).slice(words(partialAtSpeakStart)).join(' ');
      if (opts.onPartial && !(state === 'speaking' && words(fresh) >= 2 && echoOf(fresh))) opts.onPartial(text);
      // The agent's own voice heard back through the speakers is not the visitor talking.
      if (state === 'speaking' && words(fresh) >= 3 && !echoOf(fresh)) {
        interrupt('barge-in: ' + fresh.slice(0, 60));
        setState('listening');
      } else if (state === 'speaking' && !partialAtSpeakStart) {
        partialAtSpeakStart = text;
      }
    }

    // ---- Listening --------------------------------------------------------------------
    function sendPcm(buf, level) {
      inLevel = muted ? 0 : (level || 0);
      if (muted || !ws || ws.readyState !== 1) return;
      ws.send(JSON.stringify({ message_type: 'input_audio_chunk', audio_base_64: b64(buf), commit: false, sample_rate: 16000 }));
    }
    function openMic() {
      return navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true, channelCount: 1 } })
        .then(function (s) {
          stream = s;
          var tr = s.getAudioTracks()[0];
          dbg('mic', tr && tr.label, tr && tr.getSettings ? tr.getSettings() : {}, 'ctx', ctx.state);
          // Opening the mic can switch the output device (Bluetooth headsets): keep the context running.
          if (ctx.state !== 'running') ctx.resume().catch(function () {});
          source = ctx.createMediaStreamSource(s);
          sink = ctx.createGain(); sink.gain.value = 0; sink.connect(ctx.destination); // keeps the graph pulling, silently
          var url = null;
          var worklet = ctx.audioWorklet && typeof AudioWorkletNode !== 'undefined'
            ? ctx.audioWorklet.addModule(url = URL.createObjectURL(new Blob([WORKLET], { type: 'application/javascript' })))
            : Promise.reject(new Error('no worklet'));
          return worklet.then(function () {
            URL.revokeObjectURL(url);
            node = new AudioWorkletNode(ctx, 'wpos-pcm16');
            node.port.onmessage = function (e) { sendPcm(e.data.pcm, e.data.level); };
            source.connect(node); node.connect(sink);
          }, function () {
            if (url) URL.revokeObjectURL(url);
            // Fallback: resample on the main thread.
            var proc = ctx.createScriptProcessor(4096, 1, 1), ratio = ctx.sampleRate / 16000, pos = 0, out = new Int16Array(CHUNK), n = 0;
            proc.onaudioprocess = function (e) {
              var ch = e.inputBuffer.getChannelData(0), sum = 0;
              for (var i = 0; i < ch.length; i++) sum += ch[i] * ch[i];
              var level = Math.sqrt(sum / ch.length);
              while (pos < ch.length) {
                var i0 = Math.floor(pos), f = pos - i0, a = ch[i0], b = i0 + 1 < ch.length ? ch[i0 + 1] : a, v = a + (b - a) * f;
                v = v < -1 ? -1 : v > 1 ? 1 : v;
                out[n++] = v < 0 ? v * 0x8000 : v * 0x7fff;
                if (n === CHUNK) { sendPcm(out.buffer, level); out = new Int16Array(CHUNK); n = 0; }
                pos += ratio;
              }
              pos -= ch.length;
            };
            node = proc;
            source.connect(proc); proc.connect(sink);
          });
        });
    }
    function openStt() {
      var stt = session.stt;
      var q = 'model_id=' + encodeURIComponent(stt.model_id) + '&token=' + encodeURIComponent(stt.token) +
        '&audio_format=' + encodeURIComponent(stt.audio_format || 'pcm_16000') +
        '&commit_strategy=' + encodeURIComponent(stt.commit_strategy || 'vad') +
        '&vad_silence_threshold_secs=' + encodeURIComponent(stt.vad_silence_threshold_secs || 0.55) +
        (stt.language_code ? '&language_code=' + encodeURIComponent(stt.language_code) : '');
      return new Promise(function (resolve, reject) {
        var opened = false, sock = new WebSocket(stt.url + '?' + q);
        ws = sock;
        sock.onopen = function () { opened = true; resolve(); };
        sock.onmessage = function (e) {
          var m; try { m = JSON.parse(e.data); } catch (x) { return; }
          if (m.message_type === 'partial_transcript') onPartial(m.text || '');
          else if (m.message_type === 'committed_transcript') onFinal(m.text || '');
          else if (/error|exceeded|limited|overflow|exhausted|unaccepted/.test(m.message_type || '')) {
            if (m.message_type === 'session_time_limit_exceeded') lostListening(sock);
            else if (opts.onError) opts.onError(m.message_type);
          }
        };
        sock.onerror = function () { if (!opened) reject(new Error('stt')); };
        // Only this socket's own close counts: an old one closing late must not
        // take down the connection a resume just opened.
        sock.onclose = function () { if (ws === sock) lostListening(sock); };
      });
    }
    /** Listening stopped (time limit, network): let a reply finish, then pause. */
    function lostListening(sock) {
      if (ws === sock) { try { sock.close(); } catch (e) { /* closed */ } ws = null; }
      if (ended || state === 'paused' || state === 'error') return;
      if (state === 'speaking' || state === 'thinking') { listenLost = true; clearInterval(idleTimer); releaseMic(); }
      else pause();
    }
    function connect() {
      if (state !== 'speaking' && state !== 'thinking') setState('connecting');
      return Promise.resolve(opts.session()).then(function (s) {
        if (ended) return;
        if (!s || !s.stt || !s.stt.token) throw new Error((s && (s.error || s.reason)) || 'voice_unavailable');
        session = s;
        return openStt().then(function () {
          listenLost = false;
          lastHeard = Date.now();
          clearInterval(idleTimer);
          // Nobody talking for a while: stop listening (and paying for it).
          idleTimer = setInterval(function () {
            if (state === 'listening' && Date.now() - lastHeard > ((session.idle_close_secs || 45) * 1000)) pause();
          }, 2000);
          // The greeting may already be playing: it returns to listening when it ends.
          if (state === 'connecting' || state === 'paused') setState('listening');
        });
      });
    }
    function pause() {
      if (ended || state === 'paused') return;
      interrupt("pause");
      clearInterval(idleTimer);
      if (ws) { var old = ws; ws = null; try { old.close(); } catch (e) { /* closed */ } }
      releaseMic(); // the browser's recording light goes off while paused
      setState('paused');
    }
    function releaseMic() {
      if (node) { try { node.disconnect(); } catch (e) { /* gone */ } if (node.port) node.port.onmessage = null; else node.onaudioprocess = null; node = null; }
      if (source) { try { source.disconnect(); } catch (e) { /* gone */ } source = null; }
      if (sink) { try { sink.disconnect(); } catch (e) { /* gone */ } sink = null; }
      if (stream) { stream.getTracks().forEach(function (t) { t.stop(); }); stream = null; }
      inLevel = 0;
    }

    function levels() {
      raf = requestAnimationFrame(levels);
      var out = 0;
      if (analyser && playing.length) {
        analyser.getFloatTimeDomainData(levelBuf);
        var sum = 0;
        for (var i = 0; i < levelBuf.length; i++) sum += levelBuf[i] * levelBuf[i];
        out = Math.sqrt(sum / levelBuf.length);
      }
      if (opts.onLevels) opts.onLevels(Math.min(1, inLevel * 4), Math.min(1, out * 4));
    }

    function teardown(final) {
      ended = !!final || ended;
      clearInterval(idleTimer);
      cancelAnimationFrame(raf);
      interrupt("end");
      if (ws) { var old = ws; ws = null; try { old.close(); } catch (e) { /* closed */ } }
      releaseMic();
      if (final && ctx) { try { ctx.close(); } catch (e) { /* closed */ } ctx = null; outGain = null; analyser = null; }
    }

    // ---- Start (inside the click that opened the call: browsers require it) ----------
    var AC = window.AudioContext || window.webkitAudioContext;
    if (!AC || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia || !window.WebSocket) {
      setTimeout(function () { fail('unsupported'); }, 0);
      return { stop: function () {}, mute: function () {}, resume: function () {}, state: function () { return 'error'; } };
    }
    ctx = new AC();
    if (ctx.state === 'suspended') ctx.resume();
    // Unlock output inside the click (Safari/iOS need a sound started in the gesture).
    try { var unlock = ctx.createBufferSource(); unlock.buffer = ctx.createBuffer(1, 1, ctx.sampleRate); unlock.connect(ctx.destination); unlock.start(0); } catch (e) { /* fine */ }
    ctx.onstatechange = function () { dbg('audio context is now', ctx && ctx.state); };
    dbg('start', { ctx: ctx.state, rate: ctx.sampleRate });
    raf = requestAnimationFrame(levels);
    openMic()
      .then(function () {
        // The greeting starts while listening connects (both need only the mic yes).
        if (opts.greet && !ended) { setState('thinking'); speakTurn(opts.greet); }
        return connect();
      })
      .catch(function (e) {
        var name = e && e.name;
        fail(name === 'NotAllowedError' || name === 'SecurityError' ? 'mic_denied' : name === 'NotFoundError' ? 'no_mic' : (e && e.message) || 'voice_failed');
      });

    return {
      state: function () { return state; },
      mute: function (on) { muted = !!on; },
      /** After a pause (idle or the session's limit): listen again with a new token. */
      resume: function () {
        if (ended || state !== 'paused') return;
        if (ctx && ctx.state === 'suspended') ctx.resume();
        (stream ? connect() : openMic().then(connect)).catch(function () { fail('voice_failed'); });
      },
      /** Something typed during the call: answered out loud like a spoken sentence. */
      ask: function (text) { if (!ended) onFinal(text, true); },
      /** Stop the agent mid-sentence (e.g. a stop button). */
      interrupt: function () { interrupt("tap"); if (!ended) setState('listening'); },
      stop: function () { if (ended) return; teardown(true); setState('ended'); }
    };
  }


  // ---- The orb: a living, audio-reactive shape in the brand's colours ----------------
  // Canvas 2D, devicePixelRatio aware; ~1 ms a frame. States: idle, connecting,
  // listening (moves with the visitor's voice), thinking (swirls), speaking (moves
  // with the agent's voice), paused. prefers-reduced-motion: a calm, still orb.
  function hexToHsl(hex) {
    var m = /^#?([0-9a-f]{6})$/i.exec(hex || '') || [0, '3b5bdb'];
    var n = parseInt(m[1], 16), r = (n >> 16 & 255) / 255, g = (n >> 8 & 255) / 255, b = (n & 255) / 255;
    var max = Math.max(r, g, b), min = Math.min(r, g, b), l = (max + min) / 2, h = 0, s = 0, d = max - min;
    if (d) {
      s = l > 0.5 ? d / (2 - max - min) : d / (max + min);
      h = max === r ? (g - b) / d + (g < b ? 6 : 0) : max === g ? (b - r) / d + 2 : (r - g) / d + 4;
      h *= 60;
    }
    return [h, s * 100, l * 100];
  }
  function hsl(h, s, l, a) { return 'hsla(' + ((h % 360) + 360) % 360 + ',' + Math.max(0, Math.min(100, s)) + '%,' + Math.max(0, Math.min(100, l)) + '%,' + (a === undefined ? 1 : a) + ')'; }

  function orb(canvas, opts) {
    opts = opts || {};
    var c = canvas.getContext('2d'), base = hexToHsl(opts.accent);
    var h = base[0], sat = Math.max(55, base[1]), still = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
    var state = 'idle', level = 0, shown = 0, energy = 0.15, spin = 0, t0 = performance.now(), raf = 0, w = 0, hgt = 0, dpr = 1;
    function size() {
      dpr = Math.min(2, window.devicePixelRatio || 1);
      var r = canvas.getBoundingClientRect();
      w = Math.max(1, Math.round(r.width * dpr)); hgt = Math.max(1, Math.round(r.height * dpr));
      if (canvas.width !== w || canvas.height !== hgt) { canvas.width = w; canvas.height = hgt; }
    }
    function blob(cx, cy, radius, amp, t, phase, fill, k) {
      var N = 96;
      c.beginPath();
      for (var i = 0; i <= N; i++) {
        var a = (i / N) * Math.PI * 2;
        var n = Math.sin(a * 2 + t * 0.9 + phase) * 0.5 + Math.sin(a * 3 - t * 1.3 + phase * 2) * 0.3 + Math.sin(a * 5 + t * 2.1 + phase) * 0.2 * k;
        var r = radius * (1 + amp * n);
        var x = cx + Math.cos(a) * r, y = cy + Math.sin(a) * r;
        if (i) c.lineTo(x, y); else c.moveTo(x, y);
      }
      c.closePath();
      c.fillStyle = fill;
      c.fill();
    }
    function frame(now) {
      raf = requestAnimationFrame(frame);
      size();
      var t = still ? 0 : (now - t0) / 1000, cx = w / 2, cy = hgt / 2, R = Math.min(w, hgt) * (opts.size || 0.3);
      // Ease the audio level and the "energy" of the shape towards the state's target.
      shown += (level - shown) * 0.25;
      var target = state === 'listening' ? 0.08 + shown * 0.55 : state === 'speaking' ? 0.1 + shown * 0.7 : state === 'thinking' || state === 'connecting' ? 0.16 : state === 'paused' || state === 'ended' ? 0.03 : 0.07;
      energy += (target - energy) * 0.08;
      spin += state === 'thinking' || state === 'connecting' ? 0.045 : 0.006;
      if (still) energy = 0.04;
      c.clearRect(0, 0, w, hgt);
      // Halo
      // The halo fades out inside the canvas, so a small orb never shows a square edge.
      var halo = c.createRadialGradient(cx, cy, R * 0.4, cx, cy, Math.min(R * 2.1, Math.min(w, hgt) / 2));
      halo.addColorStop(0, hsl(h, sat, 60, 0.45 + energy * 0.6));
      halo.addColorStop(0.5, hsl(h + 25, sat, 50, 0.12 + energy * 0.25));
      halo.addColorStop(1, hsl(h, sat, 40, 0));
      c.fillStyle = halo; c.fillRect(0, 0, w, hgt);
      var scale = 1 + energy * 0.35;
      // Three liquid layers, slightly offset and blended: depth without WebGL.
      c.save();
      c.globalCompositeOperation = 'lighter';
      var ox = Math.cos(spin) * R * 0.08, oy = Math.sin(spin * 1.3) * R * 0.08;
      var g1 = c.createRadialGradient(cx - R * 0.3, cy - R * 0.35, R * 0.1, cx, cy, R * 1.3);
      g1.addColorStop(0, hsl(h + 18, sat, 78, 0.95)); g1.addColorStop(0.55, hsl(h, sat, 52, 0.85)); g1.addColorStop(1, hsl(h - 20, sat, 30, 0.6));
      blob(cx, cy, R * scale, energy, t, 0, g1, 1);
      var g2 = c.createRadialGradient(cx + ox * 3, cy + oy * 3, 0, cx, cy, R * 1.2);
      g2.addColorStop(0, hsl(h + 50, sat, 70, 0.55)); g2.addColorStop(1, hsl(h + 50, sat, 40, 0));
      blob(cx + ox, cy + oy, R * 0.92 * scale, energy * 1.3, t * 1.2, 2.1, g2, 1.4);
      var g3 = c.createRadialGradient(cx - ox * 3, cy - oy * 3, 0, cx, cy, R * 1.1);
      g3.addColorStop(0, hsl(h - 35, sat, 66, 0.5)); g3.addColorStop(1, hsl(h - 35, sat, 35, 0));
      blob(cx - ox, cy - oy, R * 0.86 * scale, energy * 1.5, t * 0.8, 4.2, g3, 1.8);
      c.restore();
      // Specular highlight: the glassy top-left sheen.
      var spec = c.createRadialGradient(cx - R * 0.35, cy - R * 0.45, 0, cx - R * 0.35, cy - R * 0.45, R * 0.75);
      spec.addColorStop(0, 'rgba(255,255,255,0.55)'); spec.addColorStop(1, 'rgba(255,255,255,0)');
      c.fillStyle = spec;
      c.beginPath(); c.arc(cx, cy, R * scale * 0.98, 0, Math.PI * 2); c.fill();
      // Thinking: an orbiting light.
      if (state === 'thinking' || state === 'connecting') {
        var a = spin * 2.2, px = cx + Math.cos(a) * R * 1.32, py = cy + Math.sin(a) * R * 1.32;
        var dot = c.createRadialGradient(px, py, 0, px, py, R * 0.22);
        dot.addColorStop(0, 'rgba(255,255,255,0.9)'); dot.addColorStop(1, 'rgba(255,255,255,0)');
        c.fillStyle = dot; c.fillRect(px - R * 0.25, py - R * 0.25, R * 0.5, R * 0.5);
      }
    }
    raf = requestAnimationFrame(frame);
    return {
      setLevel: function (v) { level = Math.max(0, Math.min(1, v || 0)); },
      setState: function (s) { state = s; },
      setAccent: function (hex) { base = hexToHsl(hex); h = base[0]; sat = Math.max(55, base[1]); },
      destroy: function () { cancelAnimationFrame(raf); },
      /** Stop drawing while nothing is visible (and start again). */
      pause: function (on) { cancelAnimationFrame(raf); if (!on) raf = requestAnimationFrame(frame); }
    };
  }

  window.WPOSVoice = { start: start, orb: orb, YES: YES, NO: NO };
})();
