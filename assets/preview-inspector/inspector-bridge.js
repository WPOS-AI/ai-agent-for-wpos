/**
 * EWB Inspector Bridge
 *
 * Injected into widget/page preview iframes to enable element inspection.
 * Communicates with the parent chat UI via postMessage.
 *
 * Selection is multi-element: each click toggles that element in/out of the
 * selection (already-selected → click removes it), and every change re-sends
 * the FULL current selection so the parent never has to reconcile a diff.
 *
 * Parent → iframe messages:
 *   { type: 'ewb-inspector-enable' }
 *   { type: 'ewb-inspector-disable' }
 *   { type: 'ewb-inspector-deselect', data: { cssSelector } }  // drop one
 *   { type: 'ewb-inspector-clear' }                            // drop all
 *   { type: 'ewb-inspector-working', data: { key, state, selector?, pageId?, label?, scroll? } }
 *       state: working | done | error | clear | clear-all — the "agent is
 *       working here" outline + badge (see setWorking)
 *   { type: 'ewb-inspector-refresh', data: { key, selector, pageId?, global? } }
 *       re-fetch the page and swap only that section (see refreshSection)
 *   { type: 'ewb-inspector-snapshot' }
 *       keep the server's current render as the soft-refresh baseline
 *   { type: 'ewb-inspector-soft-refresh', data: { key, mark? } }
 *       instead of a reload: swap only what changed since the baseline
 *       (see softRefresh)
 *
 * iframe → Parent messages:
 *   { type: 'ewb-inspector-ready' }
 *       this fresh page's bridge has finished initializing and is listening —
 *       sent once per injection, so the parent can enable (and restore
 *       selections) without guessing at a timeout
 *   { type: 'ewb-inspector-hover', data: ElementInfo }
 *   { type: 'ewb-inspector-select', data: ElementInfo[] }  // full selection
 *   { type: 'ewb-inspector-limit', data: { limit } }       // 6th pick refused
 *   { type: 'ewb-inspector-working-ack', data: { key, found, reason? } }
 *   { type: 'ewb-inspector-refreshed', data: { key, ok, reason? } }  // ok:false → reload
 *   { type: 'ewb-inspector-soft-refreshed', data: { key, ok, reason?, swapped?, styles?, marked? } }
 */
(function () {
  'use strict';

  if (window.__ewbInspectorBridge) return; // Prevent double-init
  window.__ewbInspectorBridge = true;

  // Keeps the element-reference block in the prompt from growing unbounded —
  // each entry carries computed styles + outerHTML, so a handful already
  // gives the agent plenty to work with.
  var MAX_SELECTED = 5;

  var enabled = false;
  var highlightOverlay = null;
  var hoveredElement = null;
  // Parallel arrays — selectedElements[i]'s highlight lives at selectedOverlays[i],
  // its comment pin at selectedPins[i], its comment text (may be '') at selectedComments[i].
  var selectedElements = [];
  // The last picks, kept a while after the selection is cleared on send, so the
  // edit's marks can be narrowed to what the person actually pointed at.
  var recentPicks = [];
  var recentPicksAt = 0;
  var RECENT_PICKS_MS = 10 * 60 * 1000;
  var selectedOverlays = [];
  var selectedPins = [];
  var selectedComments = [];
  // Devtools-style name tags ported from Ali Sher's inspector: one per
  // selected element, plus a roving tag for whatever is hovered. They say
  // WHAT is outlined, which the outline alone never did.
  var selectedLabels = [];
  var hoverLabel = null;
  // Which pick's composer is open, as an index into the arrays above, or
  // null. It held { idx, node } while the composer was a separate card; the
  // node is now the pin itself, which selectedPins already has, so the index
  // is the whole of the state and there is no second reference to keep in
  // step with it.
  var activeComposer = null;

  // ── Overlay creation ──


  // -- Element name tags (ported from Ali Sher's inspector) --

  var LABEL_SCREEN_PX = 12;

  // The chat UI shrinks this document to fit its panel (transform: scale on
  // the iframe), so anything sized in document pixels lands smaller on screen.
  // Same-origin lets us read the frame's real width and derive the scale; the
  // tag is sized inversely so it reads at a constant size however far the
  // preview is zoomed out. 1 when not framed or unknown.
  function screenScale() {
    try {
      var fe = window.frameElement;
      if (fe && window.innerWidth > 0) {
        var fw = fe.getBoundingClientRect().width;
        if (fw > 0) return fw / window.innerWidth;
      }
    } catch (err) { /* cross-origin: fall through to 1 */ }
    return 1;
  }

  function createLabel(background) {
    var el = document.createElement('div');
    el.className = 'ewb-name-tag';
    el.style.cssText = [
      'position: fixed', 'pointer-events: none', 'z-index: 2147483647',
      'display: none', 'box-sizing: border-box', 'max-width: 60vw',
      'padding: 2px 7px', 'border-radius: 4px',
      'background: ' + background, 'color: #ffffff',
      'font: 500 12px/16px Geist, -apple-system, BlinkMacSystemFont, system-ui, sans-serif',
      'letter-spacing: 0.01em', 'white-space: nowrap', 'overflow: hidden',
      'text-overflow: ellipsis', 'box-shadow: 0 1px 2px rgba(0, 0, 0, 0.2)',
      'text-transform: none'
    ].join(';');
    document.body.appendChild(el);
    return el;
  }

  // Work badges (Editing / Updated): the same zoom compensation as the name
  // tag, a size up (13px on screen) with the composer's roomier padding and
  // radius-md corners.
  var WORK_LABEL_SCREEN_PX = 13;
  function sizeWorkBadge(badge) {
    var sc = screenScale();
    if (!(sc > 0)) sc = 1;
    var px = Math.min(52, Math.max(12, WORK_LABEL_SCREEN_PX / sc));
    badge.style.fontSize = px + 'px';
    badge.style.lineHeight = Math.round(px * 1.38) + 'px';
    badge.style.padding = Math.round(px * 0.54) + 'px ' + Math.round(px * 1.08) + 'px ' + Math.round(px * 0.54) + 'px ' + Math.round(px * 0.85) + 'px';
    badge.style.borderRadius = Math.round(px * 0.77) + 'px';
  }

  function sizeLabel(label) {
    var sc = screenScale();
    if (!(sc > 0)) sc = 1;
    var px = Math.min(48, Math.max(11, LABEL_SCREEN_PX / sc));
    label.style.fontSize = px + 'px';
    label.style.lineHeight = Math.round(px * 1.35) + 'px';
    label.style.padding = Math.round(px * 0.18) + 'px ' + Math.round(px * 0.55) + 'px';
    label.style.borderRadius = Math.max(3, Math.round(px * 0.32)) + 'px';
  }

  // Sits just above the outline's top-left corner; drops inside when there is
  // no room above; never leaves the viewport horizontally.
  function positionLabel(label, rect, text) {
    if (!label) return;
    if (!rect) { label.style.display = 'none'; return; }
    label.textContent = text;
    sizeLabel(label);
    label.style.display = 'block';
    var lh = label.offsetHeight || 20;
    var lw = label.offsetWidth || 0;
    var top = rect.top - lh - 2;
    if (top < 2) top = rect.top + 2;
    var left = rect.left;
    var maxLeft = window.innerWidth - lw - 2;
    if (left > maxLeft) left = maxLeft;
    if (left < 2) left = 2;
    label.style.top = top + 'px';
    label.style.left = left + 'px';
  }

  // tag#id.class - the id is included because that is the part you actually
  // need when writing an instruction about the element.
  function labelFor(el) {
    var text = el.tagName.toLowerCase();
    if (el.id) text += '#' + el.id;
    if (el.className && typeof el.className === 'string') {
      var classes = el.className.trim().split(/\s+/).filter(function (c) {
        return c && c.indexOf('ewb-inspector') !== 0;
      }).slice(0, 3);
      for (var ci = 0; ci < classes.length; ci++) text += '.' + classes[ci];
    }
    return text;
  }

  function ensureHoverLabel() {
    if (!hoverLabel) hoverLabel = createLabel('rgba(59, 130, 246, 0.92)');
    return hoverLabel;
  }

  // The pick being worked on (the newest one, or the one whose chip was
  // clicked in the chat) keeps the same outline + name tag the hover showed,
  // so it is plain which element is selected. Only one at a time: five boxes
  // on a page would bury it.
  var focusedEl = null;
  var focusOverlay = null;
  var focusLabel = null;
  function setFocus(el) {
    focusedEl = el || null;
    if (!focusOverlay) focusOverlay = createOverlay('rgba(59, 130, 246, 0.1)', 'rgba(59, 130, 246, 0.6)');
    if (!focusLabel) focusLabel = createLabel('rgba(59, 130, 246, 0.92)');
    var r = focusedEl ? focusedEl.getBoundingClientRect() : null;
    positionOverlay(focusOverlay, r);
    positionLabel(focusLabel, r, focusedEl ? labelFor(focusedEl) : '');
  }

  function createOverlay(color, borderColor) {
    var el = document.createElement('div');
    el.style.cssText = cssImportant([
      'position: fixed',
      'pointer-events: none',
      'z-index: 2147483647',
      'border: 2px solid ' + borderColor,
      'background: ' + color,
      'transition: all 0.1s ease',
      'display: none',
      'border-radius: 2px',
      'margin: 0',
      'box-shadow: none',
    ]);
    ensureUiRoot().appendChild(el);
    return el;
  }

  function positionOverlay(overlay, rect) {
    if (!overlay) return;
    if (!rect) {
      overlay.style.setProperty('display', 'none', 'important');
      return;
    }
    overlay.style.setProperty('display', 'block', 'important');
    overlay.style.setProperty('top', rect.top + 'px', 'important');
    overlay.style.setProperty('left', rect.left + 'px', 'important');
    overlay.style.setProperty('width', rect.width + 'px', 'important');
    overlay.style.setProperty('height', rect.height + 'px', 'important');
  }

  // Quick shake — the "no more room" feedback lands right on whatever
  // element the user was just looking at/clicking instead of only as a
  // toast elsewhere.
  function shakeElement(el) {
    ensureStyleTag();
    el.classList.remove('ewb-shake');
    // Force reflow so re-adding the class restarts the animation even if
    // the previous shake hasn't finished (rapid repeated blocked clicks).
    void el.offsetWidth;
    el.classList.add('ewb-shake');
  }

  // Picks the parent holds for OTHER preview pages. The cap is on the whole
  // selection, not per page, so a page only gets what the others left over.
  var externalCount = 0;
  // selector -> number shown on its pin, from the parent's full list.
  var pinNumbers = null;

  function atSelectionCap() {
    return selectedElements.length + externalCount >= MAX_SELECTED;
  }

  // ── Cap-reached cursor badge ──
  // Once the 5-pick cap is hit, the inspector is fully disabled for anything
  // not already selected: no hover highlight, no "you could pick this"
  // affordance — the only feedback is this small pulsing badge tracking the
  // cursor plus a `not-allowed` cursor, so the limit reads at the pointer
  // itself rather than only as a toast somewhere else in the UI.
  var blockedBadge = null;
  function createBlockedBadge() {
    ensureStyleTag();
    var badge = document.createElement('div');
    badge.className = 'ewb-blocked-badge';
    badge.style.cssText = cssImportant([
      'position: fixed',
      'z-index: 2147483647',
      'width: 26px',
      'height: 26px',
      'border-radius: 50%',
      'background: #ef4444',
      'display: none',
      'align-items: center',
      'justify-content: center',
      'pointer-events: none',
      'margin: 0',
      'box-shadow: 0 2px 8px rgba(0,0,0,0.4), 0 0 0 3px rgba(0,0,0,0.25)',
    ]);
    badge.innerHTML =
      '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2.4" stroke-linecap="round"><circle cx="12" cy="12" r="9"/><path d="m5 19 14-14"/></svg>';
    ensureUiRoot().appendChild(badge);
    return badge;
  }

  function showBlockedBadge(clientX, clientY) {
    if (!blockedBadge) blockedBadge = createBlockedBadge();
    blockedBadge.style.setProperty('display', 'flex', 'important');
    blockedBadge.style.setProperty('top', (clientY + 14) + 'px', 'important');
    blockedBadge.style.setProperty('left', (clientX + 14) + 'px', 'important');
  }

  function hideBlockedBadge() {
    if (blockedBadge) blockedBadge.style.setProperty('display', 'none', 'important');
  }

  // ── One-time injected stylesheet ──
  // Things inline styles can't express: ::placeholder color, keyframe
  // animations, and hover/focus states. Every rule is !important AND scoped
  // under #ewb-inspector-root so it wins regardless of what the previewed
  // page's own CSS does — see cssImportant() below for why this matters.
  function ensureStyleTag() {
    if (document.getElementById('ewb-inspector-style')) return;
    var style = document.createElement('style');
    style.id = 'ewb-inspector-style';
    style.textContent = [
      '@keyframes ewbPinPop{0%{transform:scale(0) !important;opacity:0 !important}60%{transform:scale(1.15) !important;opacity:1 !important}100%{transform:scale(1) !important}}',
      '@keyframes ewbFadeIn{0%{opacity:0 !important}100%{opacity:1 !important}}',
      '@keyframes ewbShake{10%,90%{transform:translateX(-1px) !important}20%,80%{transform:translateX(2px) !important}30%,50%,70%{transform:translateX(-4px) !important}40%,60%{transform:translateX(4px) !important}}',
      '#ewb-inspector-root .ewb-shake{animation:ewbShake .4s cubic-bezier(.36,.07,.19,.97) both !important}',
      '@keyframes ewbPulse{0%,100%{transform:scale(1) !important;opacity:1 !important}50%{transform:scale(1.2) !important;opacity:.8 !important}}',
      '#ewb-inspector-root .ewb-blocked-badge{animation:ewbPulse 1.1s ease-in-out infinite !important}',
      '#ewb-inspector-root .ewb-pin:not(.is-open){animation:ewbPinPop .16s cubic-bezier(.34,1.56,.64,1) !important}',
      '#ewb-inspector-root .ewb-pin-composer{animation:ewbFadeIn .12s ease !important}',
      '#ewb-inspector-root .ewb-textarea, #ewb-inspector-root .ewb-textarea::placeholder{font-family:inherit !important}',
      '#ewb-inspector-root .ewb-textarea::placeholder{color:#797979 !important;opacity:1 !important}',
      // Colors that need a hover/focus/state-dependent override live here
      // rather than as inline !important on the element — an inline
      // !important declaration always outranks a stylesheet !important one
      // regardless of pseudo-class/attribute-selector specificity, which
      // would permanently pin these and make the rules below inert. Keeping
      // them here instead lets the more-specific rule win within the same
      // (author, important) tier, exactly as a normal state change should.
      '#ewb-inspector-root .ewb-textarea{border:none !important;box-shadow:none !important;background:transparent !important}',
      '#ewb-inspector-root .ewb-pin{transition:border-color .15s ease, box-shadow .15s ease, width .13s cubic-bezier(.2,.8,.2,1) !important}',
      // The open pin's whole surface, set here and not inline so the rule
      // below can win — see paintPin.
      '#ewb-inspector-root .ewb-pin.is-open{background:#1c1c1c !important;border:1px solid #2a2a2a !important;box-shadow:0 14px 36px rgba(0,0,0,0.5), 0 2px 8px rgba(0,0,0,0.3) !important}',
      '#ewb-inspector-root .ewb-pin.is-open:focus-within{border-color:#3b82f6 !important;box-shadow:0 0 0 3px rgba(59,130,246,0.18), 0 14px 36px rgba(0,0,0,0.5), 0 2px 8px rgba(0,0,0,0.3) !important}',
      // LEGIBLE ON THE DARK SURFACE THEY SIT ON. These were #6e6e6e on #1c1c1c
      // — around 2.4:1, which is under the 3:1 that non-text controls need and
      // reads as a smudge rather than an icon. The idle greys are lifted to
      // #b4b4b4 (about 7:1) and the disabled + to #8f8f8f on a lighter well, so
      // "not yet" still looks different from "ready" without disappearing.
      '#ewb-inspector-root .ewb-send-btn{background:#333333 !important;color:#8f8f8f !important;cursor:default !important}',
      '#ewb-inspector-root .ewb-send-btn.is-ready{background:#3b82f6 !important;color:#fff !important;cursor:pointer !important}',
      '#ewb-inspector-root .ewb-send-btn.is-ready:hover{background:#2f6fe0 !important}',
      '#ewb-inspector-root .ewb-trash-btn{color:#b4b4b4 !important;background:transparent !important}',
      '#ewb-inspector-root .ewb-trash-btn:hover{color:#ff6b6b !important;background:rgba(229,72,77,0.14) !important}',
      '#ewb-inspector-root .ewb-close-btn{color:#b4b4b4 !important;background:transparent !important}',
      '#ewb-inspector-root .ewb-close-btn:hover{color:#ffffff !important;background:rgba(255,255,255,0.12) !important}',
      // The header strip, so the title reads as a heading rather than as a
      // first line of the note.
      '#ewb-inspector-root .ewb-pin-head{border-bottom:1px solid rgba(255,255,255,0.07) !important;background:rgba(255,255,255,0.03) !important}',
      // The corner × on a collapsed pin. Only on a pin that HAS a comment —
      // there is nothing to delete otherwise — and only while the pointer is
      // on it, so five picks do not each carry a standing delete button. It
      // stays visible while the pointer is on the × itself, which a naive
      // :hover on the pin alone would lose the moment the cursor crossed the
      // gap onto the badge.
      // RED, because it destroys, and every other control here is blue or grey.
      // On ANY collapsed pin, not only one that already carries a note: the pin
      // you hover before writing anything is exactly the one you most want to
      // get rid of, and gating it on `has-comment` is why it could not be found.
      '#ewb-inspector-root .ewb-pin-x{display:none !important;background:#e5484d !important}',
      '#ewb-inspector-root .ewb-pin:not(.is-open):hover .ewb-pin-x{display:flex !important}',
      '#ewb-inspector-root .ewb-pin-x:hover{background:#f2555a !important;transform:scale(1.12) !important}',
      // Open, the composer carries its own × and the pin is a text field —
      // a second delete hanging off its corner would be two of the same
      // control on one surface.
      '#ewb-inspector-root .ewb-pin.is-open .ewb-pin-x{display:none !important}',
      '#ewb-inspector-root *{box-sizing:border-box !important}',
    ].join('');
    document.head.appendChild(style);
  }

  // Every piece of UI this bridge injects lives inside a single wrapper so
  // the scoped selectors above (and #ewb-inspector-root as a specificity
  // anchor) always match it.
  var uiRoot = null;
  function ensureUiRoot() {
    if (uiRoot && uiRoot.parentNode) return uiRoot;
    uiRoot = document.createElement('div');
    uiRoot.id = 'ewb-inspector-root';
    document.body.appendChild(uiRoot);
    return uiRoot;
  }

  // The previewed page is arbitrary, untrusted CSS — many themes/frameworks
  // reset `button, input, textarea { background/color/border: X !important }`
  // globally. A plain inline style loses to any of those. Force every
  // declaration we inject to `!important` too so it always wins: inline
  // !important outranks a selector-based !important regardless of that
  // selector's specificity. Takes an array of 'prop: value' strings (no
  // trailing !important — added here) so call sites stay readable.
  function cssImportant(rules) {
    return rules.map(function (r) { return r + ' !important'; }).join(';');
  }

  // ── Comment pin, which IS the comment box ──
  // A small round trigger anchored just outside the selected element's
  // top-right corner — outside the box, not overlapping it, so it never
  // covers the page's own content. Empty = outline bubble; filled = solid
  // bubble once a comment is saved, so a glance at the preview shows which
  // picks already have notes.
  //
  // CLICKING IT OPENS THE COMPOSER IN PLACE, which is the whole shape of this
  // control. It used to open a separate card anchored under the element: two
  // pieces of chrome for one thought, the card repeating back which element
  // you had picked in a quoted row because, sitting somewhere below, it had to.
  // Anchored to the pin there is nothing to repeat — the box is on the thing it
  // is about — so the quote row, its close button and the second surface all
  // went, and what is left is a bubble that turns into an input.
  //
  // The pin is therefore a container, not a glyph: an icon child that shows
  // while collapsed, and a composer child that shows while open. setPinState
  // writes into the ICON rather than the pin, or saving a comment would blow
  // away the composer the user is typing in.

  // THE PIN SHOWS ITS NUMBER, not a bubble. Five identical speech bubbles
  // scattered over a page say only "there are comments here"; the composer
  // below the chat lists the same five picks in the same order, and with
  // nothing to match them by, a person reading "make this green" had no way
  // to tell which chip meant which pin. The number is the join between them —
  // pin 3 is chip 3 — and it costs nothing, because the order the bridge
  // broadcasts in IS the order the chips render in.
  //
  // A comment is still legible at a glance: the pin fills solid blue once it
  // carries one, which is the state the bubble-vs-outline pair used to carry.

  // Pin diameter — kept as one constant so the icon, the offset that tucks
  // it outside the selection box, and the clamp that keeps it on-screen
  // never drift out of sync with each other.
  var PIN_SIZE = 36;
  // What the pin grows to when it opens. Wide enough for a sentence without
  // wrapping every few words, and clamped against the viewport in
  // positionPin so a pick near the right edge still opens fully on screen.
  var PIN_OPEN_WIDTH = 300;

  function createPin() {
    ensureStyleTag();
    var pin = document.createElement('div');
    pin.className = 'ewb-pin';
    pin.style.cssText = cssImportant([
      'position: fixed',
      'z-index: 2147483647',
      'display: flex',
      'align-items: flex-end',
      'justify-content: center',
      'margin: 0',
      'padding: 0',
      'box-shadow: 0 3px 10px rgba(0,0,0,0.45), 0 0 0 3px rgba(0,0,0,0.3)',
      'transition: transform 0.1s cubic-bezier(.34,1.56,.64,1), background 0.15s ease',
    ]);
    pin.setAttribute('data-ewb-pin', '1');

    // The number, while collapsed. Its own element so paintPin can rewrite
    // it without touching the composer beside it.
    var icon = document.createElement('div');
    icon.className = 'ewb-pin-icon';
    icon.style.cssText = cssImportant([
      'display: flex', 'align-items: center', 'justify-content: center',
      'width: 100%', 'height: 100%', 'margin: 0', 'padding: 0',
      'font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Inter, Roboto, sans-serif',
      'font-size: 14px', 'font-weight: 700', 'line-height: 1',
      'user-select: none',
    ]);
    pin.appendChild(icon);

    // GET RID OF THIS PICK, without opening it first. Hidden until the pointer
    // is on the pin (see the stylesheet), because five standing delete buttons
    // scattered over a page is clutter on a surface that is meant to be the
    // page itself.
    //
    // IT REMOVES THE WHOLE PICK, note and all — the same thing the × on this
    // pick's chip in the composer does, which is the point: one glyph, one
    // meaning, on both of the surfaces where a pick appears. Deleting only the
    // NOTE and leaving the pin behind is a different, narrower act and it has
    // its own control, in the header of the open composer where the note is
    // actually visible.
    //
    // It was shown only on pins that already had a comment, which is why it
    // could not be found: the pin you hover before writing anything is exactly
    // the one you most want to get rid of.
    var cornerX = document.createElement('div');
    cornerX.className = 'ewb-pin-x';
    cornerX.setAttribute('title', 'Remove this pick');
    cornerX.innerHTML =
      '<svg width="9" height="9" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.4" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg>';
    // display and background deliberately NOT set here — they live in the
    // stylesheet, because both change on :hover and an inline !important
    // would outrank the rule that does it.
    cornerX.style.cssText = cssImportant([
      'position: absolute', 'top: -6px', 'right: -6px',
      'width: 18px', 'height: 18px', 'border-radius: 50%',
      'align-items: center', 'justify-content: center',
      'color: #ffffff', 'cursor: pointer',
      'border: 2px solid #101010',
      'box-shadow: 0 1px 5px rgba(0,0,0,0.55)', 'margin: 0', 'padding: 0',
      'z-index: 1',
      'transition: transform .1s ease, background .1s ease',
    ]);
    cornerX.addEventListener('click', function (e) {
      e.stopPropagation();
      e.preventDefault();
      var i = selectedPins.indexOf(pin);
      if (i === -1) return;
      removeSelectionAt(i);
      broadcastSelection();
    });
    pin.appendChild(cornerX);

    // The composer, while open. Built once and hidden rather than created on
    // demand: a node that already exists can be focused in the same tick as
    // the click, with no frame where the pin has grown and has nothing in it.
    pin.appendChild(buildComposer(pin));

    // setPinOpen finishes by calling paintPin, so this one call puts both the
    // geometry and the number into their collapsed state.
    setPinOpen(pin, false);

    pin.addEventListener('mouseenter', function () {
      if (pin.classList.contains('is-open')) return;
      pin.style.setProperty('transform', 'scale(1.15)', 'important');
    });
    pin.addEventListener('mouseleave', function () {
      pin.style.setProperty('transform', 'scale(1)', 'important');
    });
    ensureUiRoot().appendChild(pin);
    return pin;
  }

  // Everything about a pin that depends on WHICH pick it is and whether that
  // pick carries a comment. Derived from the pin rather than passed in, so a
  // caller cannot repaint it with a number or a state that has gone stale —
  // which is exactly what happens when a pick in the middle is removed and
  // every pin after it shifts down one.
  function paintPin(pin) {
    var idx = selectedPins.indexOf(pin);
    var hasComment = idx !== -1 && !!selectedComments[idx];
    var open = pin.classList.contains('is-open');

    pin.classList.toggle('has-comment', hasComment);

    // COLLAPSED ONLY. While open the pin is a dark input bar whose border and
    // shadow are the focus ring, and those live in the stylesheet so
    // :focus-within can override them — an inline !important here would
    // outrank that rule and the ring would never appear. Cleared rather than
    // overwritten on the way open, so the sheet has nothing to beat.
    if (open) {
      pin.style.removeProperty('background');
      pin.style.removeProperty('border');
    } else {
      pin.style.setProperty('background', hasComment ? '#3b82f6' : '#1c1c1c', 'important');
      pin.style.setProperty(
        'border',
        hasComment ? '3px solid #0f0f0f' : '3px solid #3b82f6',
        'important'
      );
    }

    var icon = pin.querySelector('.ewb-pin-icon');
    if (icon) {
      // 1-based, because it is read by a person against a list of chips that
      // starts at 1. A pin not in the array yet (createPin runs before the
      // push) shows nothing rather than "0".
      // The number is the pick's place in the WHOLE selection, which spans
      // preview pages: the parent sends it (pinNumbers). Until it does, a new
      // pick follows the picks held for other pages.
      var num = idx === -1 ? 0 : ((pinNumbers && pinNumbers[buildCssSelector(selectedElements[idx])]) || (externalCount + idx + 1));
      icon.textContent = num ? String(num) : '';
      icon.style.setProperty('color', hasComment ? '#ffffff' : '#3b82f6', 'important');
    }
    pin.setAttribute('title', open ? '' : (hasComment ? 'Edit comment' : 'Add a comment for the AI'));
  }

  // Numbers are positions, so removing a pick renumbers everything after it.
  // Called wherever the arrays change rather than left to the next repaint,
  // because a stale number is worse than no number: it points confidently at
  // the wrong chip.
  function renumberPins() {
    for (var i = 0; i < selectedPins.length; i++) paintPin(selectedPins[i]);
  }

  // Collapsed: a 36px circle showing the bubble. Open: a rounded bar showing
  // the input. One function owns every property that differs between the two,
  // so there is no state where the pin is round with a textarea in it.
  function setPinOpen(pin, open) {
    pin.classList.toggle('is-open', open);

    var icon = pin.querySelector('.ewb-pin-icon');
    var composer = pin.querySelector('.ewb-pin-composer');
    if (icon) icon.style.setProperty('display', open ? 'none' : 'flex', 'important');
    if (composer) composer.style.setProperty('display', open ? 'flex' : 'none', 'important');

    pin.style.setProperty('width', open ? PIN_OPEN_WIDTH + 'px' : PIN_SIZE + 'px', 'important');
    // min-width goes to 0 when open, deliberately. It beats max-width in CSS,
    // so pinning it at PIN_OPEN_WIDTH would win over the viewport clamp below
    // and push the composer off the edge of a narrow preview. `width` already
    // asks for 300; max-width is what is allowed to say no.
    pin.style.setProperty('min-width', open ? '0' : PIN_SIZE + 'px', 'important');
    pin.style.setProperty('max-width', open ? 'calc(100vw - 16px)' : PIN_SIZE + 'px', 'important');
    pin.style.setProperty('height', open ? 'auto' : PIN_SIZE + 'px', 'important');
    pin.style.setProperty('min-height', open ? '0' : PIN_SIZE + 'px', 'important');
    // The teardrop corner is what makes a collapsed pin read as pointing AT
    // something. Open, it is a text field and wants an even radius.
    pin.style.setProperty('border-radius', open ? '18px' : '50% 50% 50% 6px', 'important');
    pin.style.setProperty('cursor', open ? 'default' : 'pointer', 'important');
    pin.style.setProperty('transform', 'scale(1)', 'important');
    // Open, the shadow is half of the focus ring and belongs to the sheet with
    // the border — see paintPin.
    if (open) {
      pin.style.removeProperty('box-shadow');
    } else {
      pin.style.setProperty(
        'box-shadow',
        '0 3px 10px rgba(0,0,0,0.45), 0 0 0 3px rgba(0,0,0,0.3)',
        'important'
      );
    }
    paintPin(pin);
  }

  function positionPin(pin, rect) {
    if (!rect) {
      pin.style.setProperty('display', 'none', 'important');
      return;
    }
    pin.style.setProperty('display', 'flex', 'important');
    // Measured rather than assumed: open, the pin is as tall as the text in
    // it, so a two-line comment would otherwise overlap the element it is
    // about. offsetHeight is 0 before layout, hence the fallback.
    var h = pin.offsetHeight || PIN_SIZE;
    var w = pin.offsetWidth || PIN_SIZE;
    // Fully outside the top-right corner — tucked against the edge rather
    // than overlapping into the box, so it never sits on top of the page's
    // own text/icons. Clamped so it never renders off-screen.
    var top = Math.max(2, rect.top - h - 4);
    var left = Math.min(window.innerWidth - w - 2, Math.max(2, rect.right - PIN_SIZE / 2));
    pin.style.setProperty('top', top + 'px', 'important');
    pin.style.setProperty('left', left + 'px', 'important');
  }

  // ── The composer that lives inside the pin ──
  // One row: a growing textarea and a send button, in the same dark
  // rounded surface the pin already was. There is no quote row and no close
  // button — the box is anchored to the element it is about, so it has
  // nothing to quote back, and clicking anywhere else already saves it.
  //
  // `pin` rather than an index, because indices shift when a pick is removed
  // and a handler holding a stale one would comment on the wrong element.
  // Every handler below resolves the index at the moment it fires.
  function buildComposer(pin) {
    ensureStyleTag();

    var row = document.createElement('div');
    row.className = 'ewb-pin-composer';
    row.style.cssText = cssImportant([
      'display: none', 'flex-direction: column', 'width: 100%',
      'padding: 0', 'margin: 0',
      'font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Inter, Roboto, sans-serif',
    ]);
    // The pin's own click handler toggles it open and shut. Without this, a
    // click on the textarea would bubble up and close the thing being typed in.
    row.addEventListener('click', function (e) { e.stopPropagation(); });

    // ── Header: what this box is, and the two ways out of it ──
    // The box used to open as a bare input floating over the page, which said
    // nothing about what typing into it would do. A titled strip costs one
    // line and answers that — and it gives the delete and the close somewhere
    // to live that is not the text field itself.
    var header = document.createElement('div');
    header.className = 'ewb-pin-head';
    header.style.cssText = cssImportant([
      'display: flex', 'align-items: center', 'gap: 6px', 'width: 100%',
      'padding: 7px 8px 7px 14px', 'margin: 0',
    ]);

    var title = document.createElement('span');
    title.textContent = 'Comment';
    title.style.cssText = cssImportant([
      'flex: 1', 'min-width: 0', 'margin: 0',
      'font-size: 12px', 'font-weight: 600', 'letter-spacing: 0.3px',
      'font-family: inherit', 'color: #cfcfcf',
      'white-space: nowrap', 'overflow: hidden', 'text-overflow: ellipsis',
    ]);
    header.appendChild(title);

    // THE × THROWS THE WHOLE PICK AWAY: the note, the pin on the page, and the
    // chip the pick put in the chat composer. It does not close, and it does
    // not merely blank the note.
    //
    // Both of the narrower readings were tried and both were wrong in the same
    // direction — they left something behind that the person had just asked to
    // be rid of. Closing left the note on the pin and the chip in the chat.
    // Clearing the note left the pin standing on the page and the element
    // still attached to the message, so the element had to be hunted down and
    // deselected separately.
    //
    // It is now the same act as the × on this pick's corner and the × on its
    // chip in the composer: three surfaces, one glyph, one meaning. Dismissing
    // WITHOUT destroying is every other exit this box has — Escape, clicking
    // anywhere else, and the + that files the note.
    var deleteBtn = document.createElement('button');
    deleteBtn.type = 'button';
    deleteBtn.className = 'ewb-close-btn';
    deleteBtn.title = 'Remove this element';
    deleteBtn.innerHTML =
      '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg>';
    deleteBtn.style.cssText = cssImportant([
      'width: 24px', 'height: 24px', 'min-width: 24px', 'border-radius: 6px',
      'border: none', 'flex-shrink: 0', 'margin: 0', 'cursor: pointer',
      'display: flex', 'align-items: center', 'justify-content: center',
      'appearance: none', 'transition: background .12s ease, color .12s ease',
    ]);
    deleteBtn.addEventListener('click', function (e) {
      e.stopPropagation();
      var idx = selectedPins.indexOf(pin);
      if (idx === -1) return;
      // Cleared before the removal, because removeSelectionAt closes an open
      // composer on its way out and a close that SAVES would write the draft
      // back onto a pick that is about to be spliced away.
      textarea.value = '';
      removeSelectionAt(idx);
      // The composer is told separately: removeSelectionAt only tidies the
      // page, so without this the chip stays in the chat with nothing behind
      // it — which is the half of the bug that was hardest to see.
      broadcastSelection();
    });
    header.appendChild(deleteBtn);

    // ── Input row ──
    var inputRow = document.createElement('div');
    inputRow.style.cssText = cssImportant([
      'display: flex', 'align-items: flex-end', 'gap: 8px', 'width: 100%',
      'padding: 0 8px 8px 14px', 'margin: 0',
    ]);

    var textarea = document.createElement('textarea');
    textarea.className = 'ewb-textarea';
    textarea.placeholder = 'Tell the AI what to do here…';
    textarea.rows = 1;
    // background/border/box-shadow deliberately NOT set here — they live in
    // the stylesheet (ensureStyleTag), because the *pin's* border is what
    // shows focus (a chat-input look), not the textarea's own.
    textarea.style.cssText = cssImportant([
      'display: block', 'flex: 1', 'min-width: 0', 'resize: none',
      'padding: 6px 2px', 'margin: 0 0 1px', 'color: #f0f0f0',
      'font-size: 15px', 'line-height: 1.4', 'font-family: inherit',
      'font-weight: 400', 'outline: none', 'box-sizing: border-box',
      'appearance: none', 'max-height: 120px', 'overflow-y: auto',
    ]);

    // Grows with content like a chat input instead of a fixed multi-row box.
    // Repositions as it grows: the pin is anchored above the element, so a
    // composer that gets taller would otherwise grow down over the very thing
    // being commented on.
    function autoGrow() {
      textarea.style.setProperty('height', 'auto', 'important');
      var next = Math.min(textarea.scrollHeight, 120);
      textarea.style.setProperty('height', next + 'px', 'important');
      var idx = selectedPins.indexOf(pin);
      if (idx !== -1 && selectedElements[idx]) {
        positionPin(pin, selectedElements[idx].getBoundingClientRect());
      }
    }

    // A PLUS, BECAUSE IT ADDS RATHER THAN SENDS. It was a paper plane wired to
    // ewb-inspector-send, which made ChatInput submit the whole turn — so
    // annotating a second element meant either sending a half-formed message
    // first or knowing to click away instead of pressing the obvious button.
    // Commenting is composing: the note joins the chip already sitting in the
    // composer, and the person sends when they have finished saying what they
    // want. Nothing here submits anything any more.
    var addBtn = document.createElement('button');
    addBtn.type = 'button';
    addBtn.className = 'ewb-send-btn';
    addBtn.title = 'Add to chat (Enter)';
    addBtn.innerHTML =
      '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg>';
    // background/color deliberately NOT set here — they live in the
    // stylesheet, driven by the .is-ready class toggled below.
    addBtn.style.cssText = cssImportant([
      'width: 30px', 'height: 30px', 'min-width: 30px', 'border-radius: 50%',
      'border: none', 'flex-shrink: 0', 'margin: 0',
      'display: flex', 'align-items: center', 'justify-content: center',
      'appearance: none', 'transition: background .12s ease, color .12s ease',
    ]);
    addBtn.disabled = true;
    // Saves the comment onto the pick and closes. The chip for this pick is
    // already in the composer — broadcastSelection put it there when the
    // element was picked — so saving the note IS adding it to the chat.
    addBtn.addEventListener('click', function (e) {
      e.stopPropagation();
      closeComposer(true);
    });

    function syncSendState() {
      var ready = textarea.value.trim().length > 0;
      addBtn.disabled = !ready;
      addBtn.classList.toggle('is-ready', ready);
    }

    textarea.addEventListener('input', function () { autoGrow(); syncSendState(); });
    textarea.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' && !e.shiftKey) {
        e.preventDefault();
        // The same act as the + beside it: add the note and close. It used to
        // submit the whole turn, which made Enter the one key you could not
        // press while still gathering picks.
        closeComposer(true);
      } else if (e.key === 'Escape') {
        e.preventDefault();
        closeComposer(false);
      }
    });

    inputRow.appendChild(textarea);
    inputRow.appendChild(addBtn);
    row.appendChild(header);
    row.appendChild(inputRow);

    // Exposed so openComposer can refresh both without reaching through the
    // DOM for state that lives in this closure.
    row.ewbSync = function () { syncSendState(); autoGrow(); };

    return row;
  }

  // The comment box is Ali Sher's ElementAskPopover, which lives in the
  // parent app and covers the whole selection. The pin keeps doing
  // everything else it did (numbered marker, X to remove, outline), it
  // just no longer opens a second comment box of its own. Flip this to
  // true to get the in-pin composer back.
  var IN_PIN_COMPOSER = false;

  function openComposer(idx) {
    if (!IN_PIN_COMPOSER) return;
    if (activeComposer === idx) {
      closeComposer(true);
      return;
    }
    closeComposer(true);
    var el = selectedElements[idx];
    var pin = selectedPins[idx];
    if (!el || !pin) return;

    var textarea = pin.querySelector('textarea');
    textarea.value = selectedComments[idx] || '';
    setPinOpen(pin, true);
    activeComposer = idx;

    var composer = pin.querySelector('.ewb-pin-composer');
    if (composer && composer.ewbSync) composer.ewbSync();
    positionPin(pin, el.getBoundingClientRect());

    textarea.focus();
    var len = textarea.value.length;
    textarea.setSelectionRange(len, len);
  }

  // NO `sendAfter` ANY MORE. This took a second argument that fired
  // ewb-inspector-send, so the composer's own button finished the whole chat
  // turn; the + that replaced it only adds the note, and nothing in the
  // preview submits on the person's behalf. The parameter went with the
  // behaviour rather than being left accepting a value no caller passes.
  function closeComposer(save) {
    if (activeComposer === null) return;
    var idx = activeComposer;
    var pin = selectedPins[idx];
    activeComposer = null;
    if (!pin) return;

    if (save && idx < selectedElements.length) {
      var textarea = pin.querySelector('textarea');
      var val = ((textarea && textarea.value) || '').trim();
      if (val !== (selectedComments[idx] || '')) {
        selectedComments[idx] = val;
        broadcastSelection();
      }
    }
    // After the value is stored, so the collapsed bubble shows filled or
    // empty according to what was just saved.
    setPinOpen(pin, false);
    if (selectedElements[idx]) positionPin(pin, selectedElements[idx].getBoundingClientRect());
  }

  // Clears just the comment on one pick, leaving the element itself
  // selected — the explicit way to drop a note without also losing the pick.
  function removeComment(idx) {
    if (idx < 0 || idx >= selectedElements.length) return;
    selectedComments[idx] = '';
    var pin = selectedPins[idx];
    if (pin) {
      var textarea = pin.querySelector('textarea');
      if (textarea) textarea.value = '';
      // Collapse rather than remove: the composer IS the pin now, so tearing
      // out a node would take the pick's only handle with it.
      if (activeComposer === idx) activeComposer = null;
      setPinOpen(pin, false);
      if (selectedElements[idx]) positionPin(pin, selectedElements[idx].getBoundingClientRect());
    }
    broadcastSelection();
  }

  // Short, human-readable label for the "what you're commenting on" quote
  // row — prefers the element's own visible text (what a person would
  // actually recognize on the page) and only falls back to a tag/selector
  // description when there's no text to show (an icon button, an image, …).
  function describeElement(el) {
    var text = (el.textContent || '').trim().replace(/\s+/g, ' ');
    if (text) {
      return text.length > 70 ? text.slice(0, 70).trimEnd() + '…' : text;
    }
    var tag = '<' + el.tagName.toLowerCase();
    if (el.id) tag += '#' + el.id;
    else if (el.className && typeof el.className === 'string') {
      var cls = el.className.trim().split(/\s+/).filter(Boolean).slice(0, 2);
      if (cls.length) tag += '.' + cls.join('.');
    }
    return tag + '>';
  }

  // ── Element info extraction ──

  function buildCssSelector(el) {
    var parts = [];
    var current = el;
    while (current && current !== document.body && current !== document.documentElement) {
      var selector = current.tagName.toLowerCase();
      if (current.id) {
        selector += '#' + current.id;
        parts.unshift(selector);
        break; // ID is unique enough
      }
      if (current.className && typeof current.className === 'string') {
        var classes = current.className.trim().split(/\s+/).filter(function (c) {
          // Skip utility/generated classes
          return c && !c.match(/^(ewb-inspector|wp-block-|elementor-element-)/);
        });
        if (classes.length > 0) {
          selector += '.' + classes.slice(0, 3).join('.');
        }
      }
      // Position among same-tag siblings, so :nth-of-type — :nth-child counts
      // every sibling and pointed at a different element whenever tags mix
      // (the 2nd <p> after an <h2> is child 3, not 2).
      var parent = current.parentElement;
      if (parent) {
        var siblings = Array.from(parent.children).filter(function (s) {
          return s.tagName === current.tagName;
        });
        if (siblings.length > 1) {
          var idx = siblings.indexOf(current) + 1;
          selector += ':nth-of-type(' + idx + ')';
        }
      }
      parts.unshift(selector);
      current = current.parentElement;
    }
    return parts.join(' > ');
  }

  function getComputedStyleSubset(el) {
    var computed = window.getComputedStyle(el);
    var props = [
      'font-size', 'font-weight', 'font-family',
      'color', 'background-color',
      'padding', 'margin',
      'display', 'position',
      'width', 'height',
      'border', 'border-radius',
    ];
    var result = {};
    for (var i = 0; i < props.length; i++) {
      var val = computed.getPropertyValue(props[i]);
      if (val && val !== 'none' && val !== 'normal' && val !== '0px' && val !== 'rgba(0, 0, 0, 0)') {
        result[props[i]] = val;
      }
    }
    return result;
  }

  function extractElementInfo(el) {
    var rect = el.getBoundingClientRect();
    var textContent = (el.textContent || '').trim();
    if (textContent.length > 100) {
      textContent = textContent.substring(0, 100) + '…';
    }

    // Detect widget context (Elementor widget parent)
    var widgetContext = null;
    var widgetEl = el.closest('[data-wpc-widget]') || el.closest('[data-widget_type]');
    if (widgetEl) {
      widgetContext = {
        widgetId: parseInt(widgetEl.getAttribute('data-wpc-widget-id') || '0', 10),
        widgetName: widgetEl.getAttribute('data-wpc-widget') || widgetEl.getAttribute('data-widget_type') || '',
      };
    }

    // Inline style attribute (separate from computed)
    var inlineStyle = el.getAttribute('style') || null;

    // Filtered attribute set — only the ones builders/agents actually use.
    // Skip class/id/style (covered elsewhere) to keep payload small.
    var attributes = {};
    var attrAllow = /^(data-|aria-|role$|href$|src$|srcset$|alt$|title$|name$|value$|placeholder$|for$|target$|rel$|type$)/;
    var attrList = el.attributes;
    for (var ai = 0; ai < attrList.length; ai++) {
      var an = attrList[ai].name;
      if (an === 'class' || an === 'id' || an === 'style') continue;
      if (attrAllow.test(an)) {
        var av = attrList[ai].value;
        if (av && av.length > 200) av = av.substring(0, 200) + '…';
        attributes[an] = av;
      }
    }

    // Position among siblings — useful for "the 3rd card" references.
    var nthInParent = null;
    var parent = el.parentElement;
    if (parent) {
      var sameTag = Array.from(parent.children).filter(function (s) {
        return s.tagName === el.tagName;
      });
      if (sameTag.length > 1) {
        nthInParent = {
          index: sameTag.indexOf(el) + 1,
          total: sameTag.length,
        };
      }
    }

    // Ancestor context — first meaningful builder container above this element.
    var ancestorContext = null;
    var ancestorEl = el.closest(
      '.elementor-section, .elementor-column, [class*="wp-block-"], section, article, header, footer, nav, aside, main'
    );
    if (ancestorEl && ancestorEl !== el) {
      var ancClasses = ancestorEl.className && typeof ancestorEl.className === 'string'
        ? ancestorEl.className.trim().split(/\s+/).filter(Boolean).slice(0, 4)
        : [];
      ancestorContext = {
        tagName: ancestorEl.tagName.toLowerCase(),
        classes: ancClasses,
        id: ancestorEl.id || undefined,
      };
    }

    return {
      tagName: el.tagName.toLowerCase(),
      id: el.id || undefined,
      classes: el.className && typeof el.className === 'string'
        ? el.className.trim().split(/\s+/).filter(Boolean)
        : [],
      textContent: textContent,
      computedStyles: getComputedStyleSubset(el),
      inlineStyle: inlineStyle,
      attributes: attributes,
      cssSelector: buildCssSelector(el),
      // The page it was picked on — the preview returns here after the task
      // even if the person browsed elsewhere meanwhile.
      pageUrl: String(location.href).split('#')[0],
      boundingRect: {
        x: Math.round(rect.x),
        y: Math.round(rect.y),
        width: Math.round(rect.width),
        height: Math.round(rect.height),
      },
      widgetContext: widgetContext,
      ancestorContext: ancestorContext,
      nthInParent: nthInParent,
      innerHTML: el.innerHTML.length < 500 ? el.innerHTML : undefined,
      outerHTML: el.outerHTML.length < 800 ? el.outerHTML : undefined,
    };
  }

  // ── Selection helpers (multi-select) ──

  function isInspectorElement(el) {
    if (el === highlightOverlay) return true;
    if (selectedOverlays.indexOf(el) !== -1) return true;
    // The composer lives INSIDE the pin, so this one contains() check now
    // covers the textarea and its buttons too — there is no separate card
    // node left to test for.
    for (var i = 0; i < selectedPins.length; i++) {
      if (selectedPins[i] === el || selectedPins[i].contains(el)) return true;
    }
    return false;
  }

  function indexOfSelected(el) {
    return selectedElements.indexOf(el);
  }

  function indexOfSelectedBySelector(selector) {
    for (var i = 0; i < selectedElements.length; i++) {
      if (buildCssSelector(selectedElements[i]) === selector) return i;
    }
    return -1;
  }

  function addSelection(el) {
    selectedElements.push(el);
    var rect = el.getBoundingClientRect();
    // A pick is marked by its annotation pin alone: no blue box and name tag
    // drawn over the element. The slots stay (null) so the parallel arrays
    // keep their indexes; everything that walks them skips a null.
    selectedOverlays.push(null);
    selectedLabels.push(null);
    var pin = createPin();
    positionPin(pin, rect);
    var idx = selectedElements.length - 1;
    pin.addEventListener('click', function (e) {
      e.stopPropagation();
      e.preventDefault();
      // Open, this element is the composer's frame rather than a button —
      // the only clicks that reach it are on its padding, and closing the box
      // somebody is typing in because they clicked just beside the text would
      // be the control working against them.
      if (pin.classList.contains('is-open')) return;
      if (indexOfSelected(el) === -1) return;
      // The marker is the way back to a pick: box the element here and have
      // the chat open that annotation's row for editing. The chat row is the
      // note's only editor — opening the in-page composer as well gave one
      // note two independent drafts, and saving one let the other overwrite
      // it (#468 review).
      setFocus(el);
      window.parent.postMessage({ type: 'ewb-inspector-pin-click', data: { cssSelector: buildCssSelector(el) } }, '*');
    });
    selectedPins.push(pin);
    selectedComments.push('');
    // The pin was built before it was in the array, so it has no number yet.
    paintPin(pin);
  }

  function removeSelectionAt(idx) {
    if (idx < 0 || idx >= selectedElements.length) return;
    if (activeComposer === idx) closeComposer(false);
    var overlay = selectedOverlays[idx];
    if (overlay && overlay.parentNode) overlay.parentNode.removeChild(overlay);
    var pin = selectedPins[idx];
    if (pin && pin.parentNode) pin.parentNode.removeChild(pin);
    var lbl = selectedLabels[idx];
    if (lbl && lbl.parentNode) lbl.parentNode.removeChild(lbl);
    if (focusedEl === selectedElements[idx]) setFocus(null);
    selectedElements.splice(idx, 1);
    selectedLabels.splice(idx, 1);
    selectedOverlays.splice(idx, 1);
    selectedPins.splice(idx, 1);
    selectedComments.splice(idx, 1);
    // Indices shifted — an open composer for a later element now points at
    // the wrong index, so re-anchor it rather than leave it silently stale.
    if (activeComposer !== null && activeComposer > idx) activeComposer -= 1;
    // Every pin after the removed one is now a different number.
    renumberPins();
  }

  function clearSelections() {
    closeComposer(false);
    // Sending a message clears the picks; the edit it asks for lands after.
    if (selectedElements.length) { recentPicks = selectedElements.slice(); recentPicksAt = Date.now(); }
    for (var i = 0; i < selectedOverlays.length; i++) {
      var overlay = selectedOverlays[i];
      if (overlay && overlay.parentNode) overlay.parentNode.removeChild(overlay);
      var pin = selectedPins[i];
      if (pin && pin.parentNode) pin.parentNode.removeChild(pin);
      var lbl = selectedLabels[i];
      if (lbl && lbl.parentNode) lbl.parentNode.removeChild(lbl);
    }
    setFocus(null);
    selectedElements = [];
    selectedOverlays = [];
    selectedPins = [];
    selectedLabels = [];
    selectedComments = [];
  }

  function broadcastSelection() {
    window.parent.postMessage({
      type: 'ewb-inspector-select',
      // The page these picks are on, for a parent that can't read a
      // cross-origin frame's address.
      page: location.href,
      data: selectedElements.map(function (el, i) {
        var info = extractElementInfo(el);
        if (selectedComments[i]) info.comment = selectedComments[i];
        return info;
      }),
    }, '*');
  }

  // ── Event handlers ──

  function handleMouseMove(e) {
    if (!enabled) return;
    var target = e.target;
    if (isInspectorElement(target)) return;
    if (target === document.body || target === document.documentElement) return;

    // At the 5-pick cap, the inspector is fully disabled for anything not
    // already selected — no highlight box, no "you could pick this"
    // affordance, just the badge tracking the actual cursor position (so it
    // has to run on every move, not just on target change, unlike the
    // highlight box below).
    if (atSelectionCap() && indexOfSelected(target) === -1) {
      if (hoveredElement) {
        hoveredElement = null;
        positionOverlay(highlightOverlay, null);
        positionLabel(hoverLabel, null);
        window.parent.postMessage({ type: 'ewb-inspector-hover', data: null }, '*');
      }
      document.body.style.setProperty('cursor', 'not-allowed', 'important');
      showBlockedBadge(e.clientX, e.clientY);
      return;
    }

    hideBlockedBadge();
    document.body.style.setProperty('cursor', 'crosshair', 'important');

    if (target === hoveredElement) return;
    hoveredElement = target;
    var rect = target.getBoundingClientRect();
    positionOverlay(highlightOverlay, rect);
    positionLabel(ensureHoverLabel(), rect, labelFor(target));

    window.parent.postMessage({
      type: 'ewb-inspector-hover',
      data: extractElementInfo(target),
    }, '*');
  }

  function handleClick(e) {
    if (!enabled) return;
    var target = e.target;

    if (isInspectorElement(target)) return;
    if (target === document.body || target === document.documentElement) return;

    e.preventDefault();
    e.stopPropagation();

    // A click outside the open comment popover saves/closes it first —
    // Figma does the same on a plain dismiss. But unlike a plain dismiss,
    // the click that landed here is a real selection click too (picking a
    // 2nd, 3rd… element while the 1st one's card is still open is the
    // common multi-select flow), so it keeps going into the toggle/select
    // logic below instead of being swallowed — one click both saves the
    // open card AND acts on whatever was actually clicked.
    if (activeComposer !== null) {
      closeComposer(true);
    }

    // Toggle: clicking an already-selected element removes it, otherwise
    // it's added to the selection — this is what makes it multi-select
    // instead of each click replacing the previous pick. Removing always
    // works, even at the cap, so the user can swap one pick for another
    // without hunting for "clear" first.
    //
    // Exception: if that element already carries a comment, a second click
    // on it re-opens the comment editor instead of deselecting — clicking
    // back on your own pick to check/edit the note you just wrote must never
    // silently delete both the pick and the note. Deleting a commented pick
    // still works, just explicitly via its X in the composer pill.
    var existingIdx = indexOfSelected(target);
    if (existingIdx !== -1) {
      if (selectedComments[existingIdx]) {
        openComposer(existingIdx);
      } else {
        removeSelectionAt(existingIdx);
      }
      broadcastSelection();
      return;
    }

    if (atSelectionCap()) {
      // Shake the blocked-cursor badge right where the user clicked instead
      // of only surfacing the limit as a toast somewhere else in the UI.
      showBlockedBadge(e.clientX, e.clientY);
      shakeElement(blockedBadge);
      window.parent.postMessage({ type: 'ewb-inspector-limit', data: { limit: MAX_SELECTED } }, '*');
      return;
    }

    addSelection(target);
    setFocus(target);
    broadcastSelection();
    // Opens the comment composer immediately on every new pick — annotating
    // a selection is the common case, so it shouldn't need a second click on
    // the pin. Editing/removing an existing comment still goes through the
    // pin (see the existingIdx branch above and the pin's own click handler).
    openComposer(selectedElements.length - 1);
  }

  function handleMouseLeave() {
    if (!enabled) return;
    hoveredElement = null;
    positionOverlay(highlightOverlay, null);
    positionLabel(hoverLabel, null);
    hideBlockedBadge();
    document.body.style.setProperty('cursor', 'crosshair', 'important');
    window.parent.postMessage({
      type: 'ewb-inspector-hover',
      data: null,
    }, '*');
  }

  // ── Enable / Disable ──

  function enable() {
    if (enabled) return;
    enabled = true;

    if (!highlightOverlay) {
      highlightOverlay = createOverlay('rgba(59, 130, 246, 0.1)', 'rgba(59, 130, 246, 0.6)');
    }

    document.addEventListener('mousemove', handleMouseMove, true);
    document.addEventListener('click', handleClick, true);
    document.addEventListener('mouseleave', handleMouseLeave);
    document.addEventListener('keydown', handleKeyDown, true);
    document.body.style.cursor = 'crosshair';
  }

  function handleKeyDown(e) {
    if (e.key === 'Escape' && activeComposer !== null) {
      e.preventDefault();
      e.stopPropagation();
      closeComposer(false);
    }
  }

  function disable() {
    if (!enabled) return;
    enabled = false;

    document.removeEventListener('mousemove', handleMouseMove, true);
    document.removeEventListener('click', handleClick, true);
    document.removeEventListener('mouseleave', handleMouseLeave);
    document.removeEventListener('keydown', handleKeyDown, true);
    document.body.style.cursor = '';

    hoveredElement = null;
    if (highlightOverlay) positionOverlay(highlightOverlay, null);
    positionLabel(hoverLabel, null);
    hideBlockedBadge();
    // The focus box and its name tag belong to the picker: left up, they stay
    // painted over the live page, and repositionAllOverlays redraws them on
    // every scroll with the inspector off (#468 review).
    setFocus(null);
    // Deliberately NOT clearSelections() — turning the picker off (e.g. the
    // composer's toggle button, which stays clickable at the 5-pick cap
    // specifically so a run of picks can be inspected without losing them)
    // must not wipe the picks/comments the user just made. Only an explicit
    // remove (a pill's X, "Clear all") or the parent's own
    // 'ewb-inspector-clear' message should do that.
    closeComposer(true);
  }

  // ── "The agent is working here" markers ──
  // Driven by the chat while a task edits this page (useVisualEditFollower).
  // One mark per tool call, keyed by the parent: a pulsing outline plus a
  // small badge on each target element, or — when the edit names no element —
  // a corner chip for the page as a whole. States:
  //   working → pulsing blue outline, "Working…" badge
  //   done    → solid green outline, "Updated" badge, fades out
  //   error / clear → removed at once (a failed edit leaves nothing behind)
  // Marks never scroll the page unless asked to, never take focus, and clear
  // themselves after WORKING_TIMEOUT_MS so a lost "done" can't leave a stale
  // outline standing.

  var WORKING_TIMEOUT_MS = 120000;
  var DONE_FADE_MS = 2400;
  var workingMarks = {};

  function reducedMotion() {
    try {
      return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    } catch (err) { return false; }
  }

  function ensureWorkingStyles() {
    ensureStyleTag();
    if (document.getElementById('ewb-working-style')) return;
    var style = document.createElement('style');
    style.id = 'ewb-working-style';
    style.textContent = [
      // Working: a thin halo that breathes gently. Done: one soft green ring
      // that settles, then everything fades.
      '@keyframes ewbWorkPulse{0%,100%{box-shadow:0 0 0 1px rgba(255,255,255,0.75), 0 0 0 4px rgba(37,99,235,0.2) !important}50%{box-shadow:0 0 0 1px rgba(255,255,255,0.75), 0 0 0 8px rgba(37,99,235,0.08) !important}}',
      '@keyframes ewbWorkDone{0%{box-shadow:0 0 0 1px rgba(255,255,255,0.75), 0 0 0 9px rgba(22,124,62,0.22) !important}100%{box-shadow:0 0 0 1px rgba(255,255,255,0.75), 0 0 0 4px rgba(22,124,62,0.14) !important}}',
      '@keyframes ewbWorkSpin{to{transform:rotate(360deg)}}',
      '@keyframes ewbWorkIn{from{opacity:0;transform:translateY(3px)}to{opacity:1;transform:none}}',
      '#ewb-inspector-root .ewb-work-outline{border-width:2px !important;border-radius:6px !important;box-shadow:0 0 0 1px rgba(255,255,255,0.75), 0 0 0 4px rgba(22,124,62,0.14) !important;animation:ewbWorkDone .6s ease-out both !important}',
      '#ewb-inspector-root .ewb-work-outline.is-working{box-shadow:0 0 0 1px rgba(255,255,255,0.75), 0 0 0 4px rgba(37,99,235,0.2) !important;animation:ewbWorkPulse 1.8s ease-in-out infinite !important}',
      '#ewb-inspector-root .ewb-work-badge{display:inline-flex;align-items:center !important;gap:.6em !important;color:#F2F2F2 !important;background:#1C1C1C !important;font-family:Geist, -apple-system, BlinkMacSystemFont, system-ui, sans-serif !important;font-weight:500 !important;letter-spacing:0 !important;border:1px solid #2E2E2E !important;box-shadow:0 0 0 1px rgba(255,255,255,0.06), 0 8px 24px rgba(0,0,0,0.24), 0 2px 6px rgba(0,0,0,0.16) !important;animation:ewbWorkIn .2s ease-out both !important}',
      '#ewb-inspector-root .ewb-work-badge.is-done{border-color:#2A4636 !important}',
      '#ewb-inspector-root .ewb-work-icon{flex:none !important;box-sizing:border-box !important;width:1.08em !important;height:1.08em !important;display:inline-block !important}',
      '#ewb-inspector-root .ewb-work-icon.is-spin{border:2px solid rgba(137,202,255,0.25) !important;border-top-color:#89CAFF !important;border-radius:50% !important;animation:ewbWorkSpin .8s linear infinite !important}',
      '#ewb-inspector-root .ewb-work-icon.is-check{background:#6EC095 !important;border-radius:50% !important;position:relative !important}',
      '#ewb-inspector-root .ewb-work-icon.is-check::after{content:"" !important;position:absolute !important;left:36% !important;top:20% !important;width:24% !important;height:46% !important;border:solid #1C1C1C !important;border-width:0 2px 2px 0 !important;transform:rotate(45deg) !important}',
      '#ewb-inspector-root .ewb-work-text{overflow:hidden !important;text-overflow:ellipsis !important;white-space:nowrap !important}',
      '#ewb-inspector-root .ewb-work-outline, #ewb-inspector-root .ewb-work-badge{transition:opacity .4s ease, border-color .25s ease, background-color .25s ease !important}',
      '#ewb-inspector-root .ewb-work-outline.is-fading, #ewb-inspector-root .ewb-work-badge.is-fading{opacity:0 !important}',
      '@media (prefers-reduced-motion: reduce){#ewb-inspector-root .ewb-work-outline, #ewb-inspector-root .ewb-work-badge, #ewb-inspector-root .ewb-work-icon.is-spin{animation:none !important}}',
    ].join('');
    document.head.appendChild(style);
  }

  // Which post this document renders. WordPress stamps it on <body>.
  function pageMatches(pageId) {
    if (!pageId) return true;
    var cl = document.body && document.body.classList;
    if (!cl) return false;
    return cl.contains('page-id-' + pageId) || cl.contains('postid-' + pageId) || cl.contains('elementor-page-' + pageId);
  }

  // A broad selector ("p", ".elementor-widget-text-editor") matches every
  // paragraph on the page, and each got an Editing / Updated mark although only
  // the picked one was being changed. With a pick in play, keep the matches
  // that are it, hold it, or sit inside it; otherwise leave the list alone.
  function narrowToPicks(els) {
    if (els.length < 2) return els;
    var picks = selectedElements.length ? selectedElements
      : (Date.now() - recentPicksAt < RECENT_PICKS_MS ? recentPicks : []);
    picks = picks.filter(function (p) { return p && p.isConnected; });
    if (!picks.length) return els;
    var kept = els.filter(function (el) {
      for (var i = 0; i < picks.length; i++) {
        if (el === picks[i] || el.contains(picks[i]) || picks[i].contains(el)) return true;
      }
      return false;
    });
    return kept.length ? kept : els;
  }

  function findTargets(selector) {
    if (!selector) return [];
    var list;
    try { list = document.querySelectorAll(selector); } catch (err) { return []; }
    var out = [];
    for (var i = 0; i < list.length; i++) {
      if (!isInspectorElement(list[i])) out.push(list[i]);
    }
    // Nested matches (a widget wrapper inside another match) would draw two
    // outlines for one section — keep only the outermost.
    return out.filter(function (el) {
      for (var j = 0; j < out.length; j++) {
        if (out[j] !== el && out[j].contains(el)) return false;
      }
      return true;
    });
  }

  // "pricing_table" / "heading.default" / "icon-list" → "Pricing table" /
  // "Heading" / "Icon list".
  function humanize(s) {
    s = String(s || '').split('.')[0].replace(/^(ewb|wpos|elementor)[-_]/i, '').replace(/[-_]+/g, ' ').trim();
    if (!s) return '';
    return s.charAt(0).toUpperCase() + s.slice(1).toLowerCase();
  }

  var TAG_NAMES = {
    h1: 'Heading', h2: 'Heading', h3: 'Heading', h4: 'Heading', h5: 'Heading', h6: 'Heading',
    p: 'Paragraph', a: 'Link', button: 'Button', img: 'Image', ul: 'List', ol: 'List', li: 'List item',
    nav: 'Menu', header: 'Header', footer: 'Footer', form: 'Form', section: 'Section',
    figure: 'Image', video: 'Video', table: 'Table', span: 'Text', main: 'Page content'
  };

  // A name a person would use for the element ("Heading", "Section"), never
  // the tag#id.class string the inspector shows developers.
  function elementName(el) {
    if (!el || !el.getAttribute) return '';
    var widget = el.getAttribute('data-widget_type') || el.getAttribute('data-ewb-widget') || el.getAttribute('data-widget');
    if (widget) return humanize(widget);
    var type = el.getAttribute('data-element_type');
    if (type === 'column') return 'Column';
    if (type === 'section' || type === 'container') return '';
    return TAG_NAMES[el.tagName.toLowerCase()] || '';
  }

  // The element's own kind when it has a specific one (a heading, an image),
  // else the task's label ("Hero"), else plain "Section".
  function friendlyName(el, label) {
    var own = elementName(el);
    if (own && own !== 'Section') return own;
    var first = label ? humanize(String(label).split(',')[0]) : '';
    if (first) return first;
    return el ? 'Section' : '';
  }

  function badgeText(state, label, el, onThisPage) {
    var name = friendlyName(el, label);
    // No element and no page named: the change has no place on this page (a
    // widget or snippet sync, often for another page being built), so it says
    // site, not page. An edit naming THIS page keeps "page".
    if (state === 'done') return name ? name + ' updated' : (onThisPage ? 'Page updated' : 'Site updated');
    return name ? 'Editing ' + name.charAt(0).toLowerCase() + name.slice(1) + '…' : (onThisPage ? 'Editing page…' : 'Updating site…');
  }

  // Icon (spinner / check) + text, rebuilt only when the text changes so the
  // spinner doesn't restart on every scroll.
  function setBadgeContent(badge, state, text) {
    var key = state + '|' + text;
    if (badge.getAttribute('data-ewb-content') === key) return;
    badge.setAttribute('data-ewb-content', key);
    badge.textContent = '';
    var icon = document.createElement('span');
    icon.className = 'ewb-work-icon ' + (state === 'done' ? 'is-check' : 'is-spin');
    var t = document.createElement('span');
    t.className = 'ewb-work-text';
    t.textContent = text;
    badge.appendChild(icon);
    badge.appendChild(t);
  }

  var WORK_COLORS = {
    // Command Center tokens: the composer surface (#1C1C1C, border #2E2E2E,
    // radius-md 10px) for every badge; link blue (#2563EB / #89CAFF) while
    // working, success green (#167C3E / #6EC095, border #2A4636) once done.
    working: { border: '#2563EB', bg: 'rgba(37,99,235,0.04)', badge: '#1C1C1C' },
    done: { border: '#167C3E', bg: 'rgba(22,124,62,0.04)', badge: '#1C1C1C' }
  };

  function paintMark(mark) {
    var working = mark.state === 'working';
    var c = working ? WORK_COLORS.working : WORK_COLORS.done;
    for (var i = 0; i < mark.outlines.length; i++) {
      var o = mark.outlines[i];
      o.style.setProperty('border-color', c.border, 'important');
      o.style.setProperty('border-style', 'solid', 'important');
      o.style.setProperty('background', c.bg, 'important');
      o.classList.toggle('is-working', working && !reducedMotion());
    }
    for (var k = 0; k < mark.badges.length; k++) {
      mark.badges[k].style.setProperty('background', c.badge, 'important');
      mark.badges[k].classList.toggle('is-done', !working);
      setBadgeContent(mark.badges[k], mark.state, badgeText(mark.state, mark.label, mark.els[k], !!mark.pageId));
    }
  }

  // Same look as the inspector's selection outline: 2px, following the
  // element's own corner radius. createOverlay pins border/radius/shadow as
  // INLINE !important (which beats any stylesheet rule), so they are set
  // inline here — and the shadow dropped so the breathing halo can animate.
  function createWorkOutline(el) {
    var o = createOverlay('transparent', '#3b82f6');
    o.className = 'ewb-work-outline';
    var radius = '4px';
    try {
      var r = window.getComputedStyle(el).borderRadius;
      // Square sections get a soft 6px corner so the ring doesn't look harsh.
      radius = (r && parseFloat(r) > 0) ? 'calc(' + r + ' + ' + WORK_PAD + 'px)' : '8px';
    } catch (err) { /* keep default */ }
    o.style.setProperty('border-width', '2px', 'important');
    o.style.setProperty('border-radius', radius, 'important');
    o.style.setProperty('transition', 'opacity .4s ease, border-color .2s ease, top .1s ease, left .1s ease, width .1s ease, height .1s ease', 'important');
    o.style.removeProperty('box-shadow');
    return o;
  }

  function createWorkBadge() {
    var b = createLabel(WORK_COLORS.working.badge);
    b.className = 'ewb-name-tag ewb-work-badge';
    // createLabel appends to <body>; move it under the UI root so the scoped
    // rules above (fade, transitions) reach it.
    ensureUiRoot().appendChild(b);
    return b;
  }

  function createPageChip() {
    var chip = document.createElement('div');
    chip.className = 'ewb-work-badge';
    chip.style.cssText = cssImportant([
      'position: fixed', 'top: 14px', 'right: 14px', 'z-index: 2147483647',
      'pointer-events: none', 'margin: 0',
    ]);
    sizeWorkBadge(chip);
    ensureUiRoot().appendChild(chip);
    return chip;
  }

  // The part of a section that is on screen, inset a few px so all four
  // edges of the outline stay visible even when the section fills (or
  // overflows) the preview. null when the section is scrolled out of view.
  function visibleRect(rect) {
    var inset = 4;
    var top = Math.max(rect.top, inset);
    var left = Math.max(rect.left, inset);
    var bottom = Math.min(rect.bottom, window.innerHeight - inset);
    var right = Math.min(rect.right, window.innerWidth - inset);
    if (bottom - top < 8 || right - left < 8) return null;
    return { top: top, left: left, right: right, bottom: bottom, width: right - left, height: bottom - top };
  }

  function positionMark(mark) {
    for (var i = 0; i < mark.els.length; i++) {
      var el = mark.els[i];
      if (!el.isConnected) continue;
      var vr = visibleRect(padRect(el.getBoundingClientRect(), WORK_PAD));
      positionOverlay(mark.outlines[i], vr);
      positionWorkBadge(mark.badges[i], vr);
    }
  }

  // Breathing room between the element and its ring, so the outline never
  // sits on the text itself.
  var WORK_PAD = 6;
  function padRect(r, p) {
    return { top: r.top - p, left: r.left - p, right: r.right + p, bottom: r.bottom + p, width: r.width + 2 * p, height: r.height + 2 * p };
  }

  // The pill sits just above the outline's top-left corner, clear of the
  // content. Drops inside the top edge only when there is no room above;
  // never leaves the viewport horizontally.
  function positionWorkBadge(badge, rect) {
    if (!badge) return;
    if (!rect) { badge.style.setProperty('display', 'none', 'important'); return; }
    sizeWorkBadge(badge);
    badge.style.setProperty('display', 'inline-flex', 'important');
    var bh = badge.offsetHeight || 24;
    var bw = badge.offsetWidth || 0;
    var top = rect.top - bh - 6;
    if (top < 4) top = rect.top + 6;
    var left = rect.left;
    var maxLeft = window.innerWidth - bw - 6;
    if (left > maxLeft) left = maxLeft;
    if (left < 6) left = 6;
    badge.style.top = top + 'px';
    badge.style.left = left + 'px';
  }

  // Point an existing mark at different elements (the ones that changed),
  // keeping its key/state/timer.
  function retargetMark(mark, els) {
    var nodes = mark.outlines.concat(mark.badges);
    for (var n = 0; n < nodes.length; n++) {
      if (nodes[n].parentNode) nodes[n].parentNode.removeChild(nodes[n]);
    }
    mark.els = els;
    mark.outlines = [];
    mark.badges = [];
    for (var i = 0; i < els.length; i++) {
      mark.outlines.push(createWorkOutline(els[i]));
      mark.badges.push(createWorkBadge());
    }
    if (!els.length) mark.badges.push(createPageChip());
    paintMark(mark);
    positionMark(mark);
  }

  function removeMark(key) {
    var mark = workingMarks[key];
    if (!mark) return;
    if (mark.timer) clearTimeout(mark.timer);
    var nodes = mark.outlines.concat(mark.badges);
    for (var i = 0; i < nodes.length; i++) {
      if (nodes[i].parentNode) nodes[i].parentNode.removeChild(nodes[i]);
    }
    delete workingMarks[key];
  }

  function isOnScreen(el) {
    var r = el.getBoundingClientRect();
    return r.bottom > 0 && r.top < window.innerHeight;
  }

  function setWorking(d) {
    var key = String(d.key || '');
    if (!key) return;
    var state = d.state;
    if (state === 'clear' || state === 'error') { removeMark(key); return; }
    if (state === 'clear-all') {
      Object.keys(workingMarks).forEach(function (k) {
        if (workingMarks[k].state === 'working') removeMark(k);
      });
      return;
    }
    if (!pageMatches(d.pageId)) { removeMark(key); reply('ewb-inspector-working-ack', { key: key, found: false, reason: 'other-page' }); return; }

    ensureWorkingStyles();
    var mark = workingMarks[key];
    if (state === 'working' && mark) mark.noVisibleChange = false;
    if (state === 'done' && mark && mark.noVisibleChange) { removeMark(key); return; }
    if (!mark || (state === 'working' && d.selector !== mark.selector)) {
      removeMark(key);
      var els = narrowToPicks(findTargets(d.selector));
      mark = { key: key, pageId: d.pageId || null, selector: d.selector, els: els, outlines: [], badges: [], state: state, label: d.label || '', timer: null };
      if (els.length) {
        for (var i = 0; i < els.length; i++) {
          var o = createWorkOutline(els[i]);
          mark.outlines.push(o);
          mark.badges.push(createWorkBadge());
        }
      } else {
        // No element to point at: the page itself is being worked on.
        mark.badges.push(createPageChip());
      }
      workingMarks[key] = mark;
    }
    mark.state = state;
    if (d.label) mark.label = d.label;
    paintMark(mark);
    positionMark(mark);

    // Bring the section into view only when asked AND it is off screen — a
    // section already visible stays exactly where the person is looking.
    if (state === 'working' && d.scroll && mark.els.length && !isOnScreen(mark.els[0])) {
      try {
        mark.els[0].scrollIntoView({ block: 'center', behavior: reducedMotion() ? 'auto' : 'smooth' });
      } catch (err) { /* old engines: no options bag */ }
    }

    if (mark.timer) clearTimeout(mark.timer);
    if (state === 'done') {
      fadeDoneMark(mark);
    } else {
      mark.timer = setTimeout(function () { removeMark(key); }, WORKING_TIMEOUT_MS);
    }
    reply('ewb-inspector-working-ack', { key: key, found: mark.els.length > 0 });
  }

  function fadeDoneMark(mark) {
    if (mark.timer) clearTimeout(mark.timer);
    mark.timer = setTimeout(function () {
      var nodes = mark.outlines.concat(mark.badges);
      for (var n = 0; n < nodes.length; n++) nodes[n].classList.add('is-fading');
      mark.timer = setTimeout(function () { removeMark(mark.key); }, 450);
    }, DONE_FADE_MS);
  }

  function repositionWorkingMarks() {
    Object.keys(workingMarks).forEach(function (k) { positionMark(workingMarks[k]); });
  }

  function reply(type, data) {
    try { window.parent.postMessage({ type: type, data: data }, '*'); } catch (err) { /* detached */ }
  }

  // ── Section refresh ──
  // Re-fetch this page and swap ONLY the targeted section(s) in place, so an
  // edit shows up without reloading the frame (which would lose the person's
  // scroll position and flash the page). Replies ewb-inspector-refreshed with
  // ok:false whenever it can't do that cleanly — the parent then reloads.
  //
  // Styles: Elementor keeps per-post CSS in <link id="elementor-post-N-css">
  // (or an inline <style> of the same id); EWB widgets carry an inline
  // <style data-ewb-widget>. Any head stylesheet whose href/text changed is
  // updated, and new ones are added, so the swapped markup is styled by the
  // CSS that came with it.

  // The preview strips WordPress's admin-bar styles (html { margin-top: 32px
  // !important }) on load. The logged-in re-fetch still carries them, and
  // re-adding them here — after the preview's own override — pushed the page
  // down and left a white strip above it after every edit.
  var SKIP_HEAD_STYLE = /^admin-bar(-inline)?-css$/;

  // Returns how many styles changed. With `base` (the page's previous server
  // render) id-less <style> blocks are synced too — snippets and themes print
  // their CSS without an id, so a CSS-only edit would otherwise never show.
  function syncHeadStyles(fresh, base) {
    var changed = 0;
    var nodes = fresh.head ? fresh.head.querySelectorAll('link[rel="stylesheet"][id], style[id]') : [];
    for (var i = 0; i < nodes.length; i++) {
      var n = nodes[i];
      if (SKIP_HEAD_STYLE.test(n.id)) continue;
      var live = document.getElementById(n.id);
      if (!live) {
        document.head.appendChild(document.importNode(n, true));
        changed++;
      } else if (n.tagName === 'LINK' && live.tagName === 'LINK' && live.getAttribute('href') !== n.getAttribute('href')) {
        live.setAttribute('href', n.getAttribute('href'));
        changed++;
      } else if (n.tagName === 'STYLE' && live.tagName === 'STYLE' && live.textContent !== n.textContent) {
        live.textContent = n.textContent;
        changed++;
      }
    }
    if (base && base.head && fresh.head) changed += syncLooseStyles(base.head, fresh.head, document.head);
    return changed;
  }

  // Id-less <style> children of one parent, paired by position between the
  // two server renders. The live block is found by the text it had before,
  // so styles a script added (or reordered) are never touched.
  function syncLooseStyles(baseParent, freshParent, liveParent) {
    var pick = function (p) {
      return Array.prototype.filter.call(p.children, function (c) { return c.tagName === 'STYLE' && !c.id; });
    };
    var b = pick(baseParent);
    var f = pick(freshParent);
    if (b.length !== f.length) return 0;
    var live = pick(liveParent);
    var changed = 0;
    for (var i = 0; i < b.length; i++) {
      if (b[i].textContent === f[i].textContent) continue;
      for (var j = 0; j < live.length; j++) {
        if (live[j].textContent === b[i].textContent) {
          live[j].textContent = f[i].textContent;
          live.splice(j, 1);
          changed++;
          break;
        }
      }
    }
    return changed;
  }

  // Scripts parsed by DOMParser are inert; re-create them so the section's own
  // JS (EWB widget scripts) runs again against the new markup.
  function activateScripts(root) {
    var scripts = root.querySelectorAll('script');
    for (var i = 0; i < scripts.length; i++) {
      var old = scripts[i];
      var s = document.createElement('script');
      for (var a = 0; a < old.attributes.length; a++) s.setAttribute(old.attributes[a].name, old.attributes[a].value);
      s.textContent = old.textContent;
      old.parentNode.replaceChild(s, old);
    }
  }

  function rerunElementorHandlers(el) {
    try {
      var ef = window.elementorFrontend;
      var $ = window.jQuery;
      if (!ef || !ef.elementsHandler || !$) return;
      var all = [el].concat(Array.prototype.slice.call(el.querySelectorAll('.elementor-element')));
      for (var i = 0; i < all.length; i++) ef.elementsHandler.runReadyTrigger($(all[i]));
    } catch (err) { /* handlers are a nicety — the markup is already right */ }
  }

  // ── What exactly changed ──
  // The agent's edit names a widget or a page, never the heading inside it
  // that it rewrote. So after a swap the old and new markup are compared and
  // the "Updated" outline moves onto the elements that really differ — the
  // one menu row whose title changed, not the whole widget around it.
  var NON_RENDERED = { SCRIPT: 1, STYLE: 1, LINK: 1, META: 1, NOSCRIPT: 1, TEMPLATE: 1 };
  var MAX_CHANGED = 6;

  // WordPress's emoji script swaps emoji characters in the LIVE page for
  // <img class="emoji" alt="🔥">, while freshly fetched HTML still holds the
  // character. Unnormalised, every element with an emoji (a "🔥 Fresh-cut"
  // pill, a "📞 Order now" button) read as changed on every edit.
  function isEmojiImg(node) {
    return node.nodeType === 1 && node.tagName === 'IMG' && /(^|\s)(emoji|wp-smiley)(\s|$)/.test(node.className || '');
  }

  function renderedChildren(el) {
    return Array.prototype.filter.call(el.children, function (c) { return !NON_RENDERED[c.tagName] && !isEmojiImg(c); });
  }

  function ownText(el) {
    var t = '';
    for (var i = 0; i < el.childNodes.length; i++) {
      var n = el.childNodes[i];
      if (n.nodeType === 3) t += n.nodeValue;
      else if (isEmojiImg(n)) t += n.getAttribute('alt') || '';
    }
    return t.replace(/\s+/g, ' ').trim();
  }

  // What a visitor would notice. Attributes are deliberately NOT compared:
  // renders churn incidental ones (ids, data-*, animation classes), which
  // tagged a pill and a button as "Updated" while the heading that really
  // changed — a CSS-only edit — was missed.
  var LOOK_PROPS = [
    'color', 'background-color', 'background-image', 'border-top-color', 'border-top-width',
    'border-radius', 'box-shadow', 'text-shadow', '-webkit-text-stroke-width', '-webkit-text-stroke-color',
    'font-family', 'font-size', 'font-weight', 'font-style', 'letter-spacing', 'text-transform',
    'text-decoration-line', 'opacity', 'visibility', 'display',
  ];

  // Properties an element is animating or transitioning right now. Their
  // computed values depend on WHEN they are read, so a pulsing pill or a
  // glowing button read differently before and after the swap and were
  // tagged "Updated" without changing at all. They are left out.
  function animatedProps(el) {
    var out = {};
    try {
      var anims = typeof el.getAnimations === 'function' ? el.getAnimations() : [];
      for (var i = 0; i < anims.length; i++) {
        var a = anims[i];
        if (a.transitionProperty) out[a.transitionProperty] = 1;
        var frames = a.effect && typeof a.effect.getKeyframes === 'function' ? a.effect.getKeyframes() : [];
        for (var f = 0; f < frames.length; f++) {
          for (var k in frames[f]) {
            if (k === 'offset' || k === 'easing' || k === 'composite' || k === 'computedOffset') continue;
            out[k.replace(/[A-Z]/g, function (m) { return '-' + m.toLowerCase(); })] = 1;
          }
        }
      }
    } catch (err) { /* no Web Animations API — compare everything */ }
    return out;
  }

  function lookOf(el) {
    var cs;
    try { cs = window.getComputedStyle(el); } catch (err) { cs = null; }
    var parts = [el.tagName, ownText(el), el.getAttribute('src') || '', el.getAttribute('href') || ''];
    if (cs) {
      var moving = animatedProps(el);
      for (var i = 0; i < LOOK_PROPS.length; i++) {
        var prop = LOOK_PROPS[i];
        // Shorthand-aware: box-shadow animating covers "box-shadow", a
        // "border-color" transition covers border-top-color, and so on.
        var skip = moving[prop] || Object.keys(moving).some(function (m) { return prop.indexOf(m) === 0 || m.indexOf(prop) === 0; }) || moving.all;
        parts.push(skip ? '~' : cs.getPropertyValue(prop));
      }
    }
    return parts.join('|');
  }

  // Every rendered element under root, keyed by its child-index path, with
  // its look. Taken BEFORE the swap (and before head styles are synced) for
  // the old tree, after it for the new one.
  function snapshotLooks(root) {
    var map = {};
    (function walk(el, path) {
      map[path] = { el: el, look: lookOf(el) };
      var kids = renderedChildren(el);
      for (var i = 0; i < kids.length; i++) walk(kids[i], path + '/' + i);
    })(root, '0');
    return map;
  }

  // Topmost elements whose look changed, or that are new. A flagged node's
  // descendants are skipped — they inherit the change (a heading's colour
  // reaches its spans), so one outline says it.
  // strict: an empty list when nothing visible changed (no section fallback).
  function changedBetween(before, after, root, strict) {
    var out = [];
    var flagged = [];
    Object.keys(after).sort(function (a, b) { return a.split('/').length - b.split('/').length; }).forEach(function (path) {
      if (out.length > MAX_CHANGED) return;
      for (var f = 0; f < flagged.length; f++) {
        if (path.indexOf(flagged[f] + '/') === 0) return;
      }
      var was = before[path];
      if (!was || was.look !== after[path].look) {
        flagged.push(path);
        out.push(after[path].el);
      }
    });
    out = out.filter(function (el) { var rc = el.getBoundingClientRect(); return rc.width > 0 && rc.height > 0; });
    if (strict) return out;
    // Nothing visible changed, or too much did: the section is the honest answer.
    if (!out.length || out.length > MAX_CHANGED) return [root];
    return out;
  }

  function swapSections(fresh, selector, allowRemove) {
    var liveEls = findTargets(selector);
    if (!liveEls.length) return { ok: false, reason: 'not-in-live-page' };
    var freshList;
    try { freshList = fresh.querySelectorAll(selector); } catch (err) { return { ok: false, reason: 'bad-selector' }; }
    var freshEls = Array.prototype.filter.call(freshList, function (el) {
      for (var j = 0; j < freshList.length; j++) {
        if (freshList[j] !== el && freshList[j].contains(el)) return false;
      }
      return true;
    });
    // A section that vanished was removed by the edit; a count mismatch means
    // the page's structure moved and index-matching would swap the wrong one.
    if (freshEls.length === 0) {
      // Only for a targeted element — a whole page document going missing
      // means the page changed shape (builder switch), which needs a reload.
      if (allowRemove === false) return { ok: false, reason: 'gone-from-fresh-page' };
      for (var r = 0; r < liveEls.length; r++) liveEls[r].parentNode.removeChild(liveEls[r]);
      return { ok: true, removed: liveEls.length };
    }
    if (freshEls.length !== liveEls.length) return { ok: false, reason: 'count-changed' };
    // Looks of the old sections, captured while their old CSS still applies.
    var befores = liveEls.map(snapshotLooks);
    syncHeadStyles(fresh);
    var changed = [];
    for (var i = 0; i < liveEls.length; i++) {
      var next = document.importNode(freshEls[i], true);
      var prev = liveEls[i];
      prev.parentNode.replaceChild(next, prev);
      activateScripts(next);
      rerunElementorHandlers(next);
      // The new section's looks are read once it is in the page and styled.
      changed = changed.concat(changedBetween(befores[i], snapshotLooks(next), next, true));
    }
    return { ok: true, swapped: liveEls.length, changedEls: changed };
  }

  function refreshSection(d) {
    var key = String(d.key || '');
    if (!pageMatches(d.pageId)) { reply('ewb-inspector-refreshed', { key: key, ok: false, reason: 'other-page' }); return; }
    // The precise section first, then the page's whole Elementor document
    // (a page-level edit, or an element that did not exist before): either way
    // the frame is not reloaded.
    var candidates = [];
    if (d.selector) candidates.push({ sel: d.selector, allowRemove: true });
    if (d.swapSelector) candidates.push({ sel: d.swapSelector, allowRemove: false });
    if (!candidates.length || d.global) { reply('ewb-inspector-refreshed', { key: key, ok: false, reason: 'page-level' }); return; }
    if (typeof fetch !== 'function' || typeof DOMParser !== 'function') {
      reply('ewb-inspector-refreshed', { key: key, ok: false, reason: 'unsupported' });
      return;
    }
    fetchPage()
      .then(function (html) {
        var fresh = new DOMParser().parseFromString(html, 'text/html');
        var result = { ok: false, reason: 'no-candidate' };
        for (var c = 0; c < candidates.length && !result.ok; c++) {
          result = swapSections(fresh, candidates[c].sel, candidates[c].allowRemove);
        }
        // The marks were drawn around the old nodes — re-anchor them.
        var mark = workingMarks[key];
        if (mark && result.ok) {
          if (result.changedEls && result.changedEls.length) {
            mark.noVisibleChange = false;
            retargetMark(mark, result.changedEls);
          }
          else {
            removeMark(key);
            mark.els = []; mark.outlines = []; mark.badges = []; mark.timer = null;
            // Keep the result until "done" arrives, so it cannot recreate a
            // success outline around an unchanged section.
            mark.noVisibleChange = true;
            workingMarks[key] = mark;
          }
        }
        // DOM nodes can't cross postMessage.
        delete result.changedEls;
        repositionWorkingMarks();
        result.key = key;
        reply('ewb-inspector-refreshed', result);
      })
      .catch(function (err) {
        reply('ewb-inspector-refreshed', { key: key, ok: false, reason: String(err && err.message || err) });
      });
  }

  function fetchPage() {
    return fetch(window.location.href, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (res) {
        if (!res.ok) throw new Error('HTTP ' + res.status);
        return res.text();
      });
  }

  // ── Soft page refresh ──
  // Stands in for reloading the frame. Reloading repaints the whole page,
  // loses the scroll position and re-runs every script — for an edit that
  // changed one heading. Instead the page is fetched again and compared with
  // the server's PREVIOUS render of it (the baseline), and only the elements
  // that differ between those two renders are swapped into the live page.
  //
  // Two server renders are compared, never a server render against the live
  // DOM: the live page has been rewritten by its own scripts (sliders, lazy
  // images, emoji, the admin bar pruned) and would differ everywhere.
  //
  // Replies ok:false — and the parent reloads for real — when there is no
  // baseline yet or the page changed shape in a way that can't be mapped.

  var baselineHtml = null;
  var baselineReq = null;
  var MAX_SOFT_SWAPS = 40;
  var MAX_SOFT_DEPTH = 60;

  // The server's render of this page as it is now, kept as the baseline for
  // the next soft refresh. Asked for when a run starts, before its edits land.
  function takeSnapshot() {
    if (baselineHtml !== null || baselineReq || typeof fetch !== 'function') return;
    baselineReq = fetchPage()
      .then(function (html) { if (baselineHtml === null) baselineHtml = html; })
      .catch(function () { /* no baseline — a soft refresh will reload instead */ })
      .then(function () { baselineReq = null; });
  }

  // Rendered children that exist in both the server HTML and the live page.
  // The admin bar is removed from the live page on load and the bridge's own
  // UI lives under ewb-* ids, so neither may shift the positional matching.
  function docKids(el) {
    return renderedChildren(el).filter(function (c) {
      var id = c.id || '';
      return id !== 'wpadminbar' && id.indexOf('ewb-') !== 0;
    });
  }

  function attrsKey(el) {
    var out = [];
    for (var i = 0; i < el.attributes.length; i++) out.push(el.attributes[i].name + '=' + el.attributes[i].value);
    return out.sort().join('\u0001');
  }

  // Scripts, styles, links… directly under an element — invisible, so not
  // walked, but a change there still means the element has to be replaced.
  function looseKey(el) {
    var out = '';
    for (var i = 0; i < el.children.length; i++) {
      if (NON_RENDERED[el.children[i].tagName]) out += el.children[i].outerHTML;
    }
    return out;
  }

  function hasClasses(live, base) {
    var want = (base.getAttribute('class') || '').split(/\s+/);
    for (var i = 0; i < want.length; i++) {
      if (want[i] && !live.classList.contains(want[i])) return false;
    }
    return true;
  }

  // The live element standing where the baseline's bk[i] stood: by id, then
  // by Elementor's data-id, then as the nth sibling of its tag. Scripts may
  // add classes, never drop the server's — a match missing one is refused.
  function liveCounterpart(liveParent, bk, i) {
    var el = bk[i];
    var cands = docKids(liveParent);
    var byAttr = function (name) {
      var v = el.getAttribute(name);
      if (!v) return undefined;
      for (var c = 0; c < cands.length; c++) {
        if (cands[c].getAttribute(name) === v) return cands[c];
      }
      return null;
    };
    var hit = el.id ? byAttr('id') : byAttr('data-id');
    if (hit === undefined) {
      var n = 0;
      for (var j = 0; j < i; j++) if (bk[j].tagName === el.tagName) n++;
      var same = cands.filter(function (c) { return c.tagName === el.tagName; });
      hit = same[n] || null;
    }
    return hit && hit.tagName === el.tagName && hasClasses(hit, el) ? hit : null;
  }

  // Walk two server renders side by side and collect the smallest elements
  // that changed, each paired with its live counterpart. false = this level
  // can't be mapped; the caller replaces the parent instead.
  function diffChildren(b, f, live, swaps, depth) {
    var bk = docKids(b);
    var fk = docKids(f);
    if (bk.length !== fk.length) return false;
    for (var i = 0; i < bk.length; i++) {
      if (bk[i].outerHTML === fk[i].outerHTML) continue;
      var li = liveCounterpart(live, bk, i);
      if (!li) return false;
      if (!diffElement(bk[i], fk[i], li, swaps, depth + 1)) swaps.push({ live: li, fresh: fk[i] });
    }
    return true;
  }

  function diffElement(b, f, live, swaps, depth) {
    if (depth > MAX_SOFT_DEPTH || b.tagName !== f.tagName) return false;
    if (attrsKey(b) !== attrsKey(f) || ownText(b) !== ownText(f) || looseKey(b) !== looseKey(f)) return false;
    var sub = [];
    if (!diffChildren(b, f, live, sub, depth)) return false;
    for (var i = 0; i < sub.length; i++) swaps.push(sub[i]);
    return true;
  }

  function planSoftRefresh(base, fresh) {
    if (!base.body || !fresh.body) return { ok: false, reason: 'no-body' };
    var swaps = [];
    if (!diffChildren(base.body, fresh.body, document.body, swaps, 0)) return { ok: false, reason: 'structure-changed' };
    if (swaps.length > MAX_SOFT_SWAPS) return { ok: false, reason: 'too-many-changes' };
    return { ok: true, swaps: swaps };
  }

  // "Updated" on what visibly changed; a page chip when too much did.
  function flashUpdated(key, els) {
    ensureWorkingStyles();
    removeMark(key);
    var shown = els.filter(function (el) {
      var r = el.getBoundingClientRect();
      return r.width > 0 && r.height > 0;
    });
    var mark = { key: key, selector: '', els: [], outlines: [], badges: [], state: 'done', label: '', timer: null };
    workingMarks[key] = mark;
    retargetMark(mark, shown.length && shown.length <= MAX_CHANGED ? shown : []);
    fadeDoneMark(mark);
  }

  function softRefresh(d) {
    var key = String(d.key || '');
    var fail = function (reason) { reply('ewb-inspector-soft-refreshed', { key: key, ok: false, reason: reason }); };
    if (typeof fetch !== 'function' || typeof DOMParser !== 'function') { fail('unsupported'); return; }
    (baselineReq || Promise.resolve())
      .then(function () {
        if (baselineHtml === null) throw new Error('no-baseline');
        return fetchPage();
      })
      .then(function (html) {
        var parser = new DOMParser();
        var fresh = parser.parseFromString(html, 'text/html');
        var base = parser.parseFromString(baselineHtml, 'text/html');
        var plan = planSoftRefresh(base, fresh);
        if (!plan.ok) { fail(plan.reason); return; }
        // Looks before anything changes: two renders of an untouched element
        // still differ in invisible ways (nonces, generated ids), so what
        // was swapped is not what changed. Only a changed LOOK is marked.
        var befores = plan.swaps.map(function (sw) { return snapshotLooks(sw.live); });
        var styles = syncHeadStyles(fresh, base) + syncLooseStyles(base.body, fresh.body, document.body);
        var swapped = 0;
        var changed = [];
        for (var i = 0; i < plan.swaps.length; i++) {
          var prev = plan.swaps[i].live;
          if (!prev.parentNode) continue;
          var next = document.importNode(plan.swaps[i].fresh, true);
          prev.parentNode.replaceChild(next, prev);
          activateScripts(next);
          rerunElementorHandlers(next);
          swapped++;
          changed = changed.concat(changedBetween(befores[i], snapshotLooks(next), next, true));
        }
        baselineHtml = html;
        // Nothing visibly changed (a CSS-only edit, or only invisible churn):
        // no mark here — the parent marks the edit's own target instead.
        var marked = d.mark !== false && changed.length > 0;
        if (marked) flashUpdated(key, changed);
        repositionWorkingMarks();
        reply('ewb-inspector-soft-refreshed', { key: key, ok: true, swapped: swapped, styles: styles, marked: marked });
      })
      .catch(function (err) { fail(String(err && err.message || err)); });
  }

  window.addEventListener('resize', repositionWorkingMarks);
  window.addEventListener('scroll', repositionWorkingMarks, true);

  // Test seam: the vitest suite drives these directly.
  window.__ewbWorking = {
    set: setWorking, refresh: refreshSection, swap: swapSections, marks: workingMarks, selectorFor: buildCssSelector,
    snapshot: takeSnapshot, softRefresh: softRefresh,
    setBaseline: function (html) { baselineHtml = html; },
    // Stands in for a pick that was cleared when the message was sent.
    setRecentPicks: function (els) { recentPicks = els || []; recentPicksAt = els && els.length ? Date.now() : 0; },
  };

  // ── Message listener ──

  window.addEventListener('message', function (e) {
    // Only the chat that embeds this preview may drive the bridge. The page is
    // the customer's, and anything it embeds (a widget, an ad, an iframe) can
    // post here too; ewb-inspector-restore carries note text that goes to the
    // agent as if the user wrote it.
    if (e.source !== window.parent) return;
    if (!e.data || typeof e.data.type !== 'string') return;

    switch (e.data.type) {
      case 'ewb-inspector-enable':
        enable();
        break;
      case 'ewb-inspector-disable':
        disable();
        break;
      case 'ewb-inspector-deselect': {
        var selector = e.data.data && e.data.data.cssSelector;
        var idx = typeof selector === 'string' ? indexOfSelectedBySelector(selector) : -1;
        if (idx !== -1) {
          removeSelectionAt(idx);
          broadcastSelection();
        }
        break;
      }
      // Writes a note onto an existing pick from OUTSIDE the iframe. The
      // in-pin composer used to be the only way a comment could be set, so
      // with the ask card owning commenting there was no path back in:
      // the card could send a message but could not leave the note on the
      // element. Re-broadcasts so the parent's chips pick the text up.
      case 'ewb-inspector-set-comment': {
        var csel = e.data.data && e.data.data.cssSelector;
        var ctext = e.data.data && e.data.data.comment;
        var cidx = typeof csel === 'string' ? indexOfSelectedBySelector(csel) : -1;
        if (cidx !== -1) {
          selectedComments[cidx] = typeof ctext === 'string' ? ctext : '';
          if (selectedPins[cidx]) paintPin(selectedPins[cidx]);
          broadcastSelection();
        }
        break;
      }
      // A new page load starts this bridge empty. The parent hands back the
      // picks it holds for this page so their pins and notes are drawn again.
      // No broadcast: the parent already has exactly these.
      // A chip clicked in the chat: bring its element into view and box it.
      case 'ewb-inspector-focus': {
        var fsel = e.data.data && e.data.data.cssSelector;
        var fidx = typeof fsel === 'string' ? indexOfSelectedBySelector(fsel) : -1;
        if (fidx !== -1) {
          var fel = selectedElements[fidx];
          try { fel.scrollIntoView({ block: 'center', behavior: 'smooth' }); } catch (err) { fel.scrollIntoView(); }
          setFocus(fel);
        }
        break;
      }
      case 'ewb-inspector-numbers':
        pinNumbers = (e.data.data && e.data.data.numbers) || null;
        renumberPins();
        break;
      case 'ewb-inspector-external-count':
        externalCount = Math.max(0, (e.data.data && +e.data.data.count) || 0);
        break;
      case 'ewb-inspector-restore': {
        var picks = Array.isArray(e.data.data) ? e.data.data : [];
        picks.forEach(function (p) {
          if (!p || typeof p.cssSelector !== 'string') return;
          if (indexOfSelectedBySelector(p.cssSelector) !== -1) return;
          var node = null;
          try { node = document.querySelector(p.cssSelector); } catch (err) { /* bad selector */ }
          if (!node) return;
          addSelection(node);
          var ri = selectedElements.length - 1;
          selectedComments[ri] = typeof p.comment === 'string' ? p.comment : '';
          if (selectedPins[ri]) paintPin(selectedPins[ri]);
        });
        break;
      }
      case 'ewb-inspector-clear':
        clearSelections();
        broadcastSelection();
        break;
      case 'ewb-inspector-working':
        if (e.data.data) setWorking(e.data.data);
        break;
      case 'ewb-inspector-refresh':
        if (e.data.data) refreshSection(e.data.data);
        break;
      case 'ewb-inspector-snapshot':
        takeSnapshot();
        break;
      case 'ewb-inspector-soft-refresh':
        softRefresh(e.data.data || {});
        break;
    }
  });

  function repositionAllOverlays() {
    if (hoveredElement && highlightOverlay) {
      var hr = hoveredElement.getBoundingClientRect();
      positionOverlay(highlightOverlay, hr);
      positionLabel(hoverLabel, hr, labelFor(hoveredElement));
    }
    if (focusedEl) setFocus(focusedEl);
    if (selectedElements.length) {
      var lr = selectedElements[selectedElements.length - 1].getBoundingClientRect();
      window.parent.postMessage({ type: 'ewb-inspector-selected-rect', rect: { x: lr.x, y: lr.y, width: lr.width, height: lr.height } }, '*');
    }
    for (var i = 0; i < selectedElements.length; i++) {
      var rect = selectedElements[i].getBoundingClientRect();
      positionOverlay(selectedOverlays[i], rect);
      positionLabel(selectedLabels[i], rect, labelFor(selectedElements[i]));
      // Open or collapsed — positionPin measures the pin, so the composer
      // rides along with it and there is no second node to re-anchor.
      positionPin(selectedPins[i], rect);
    }
  }

  // Handle window resize — reposition overlays
  window.addEventListener('resize', repositionAllOverlays);

  // Handle scroll — reposition overlays
  window.addEventListener('scroll', repositionAllOverlays, true);

  /* Tell the parent this fresh page's bridge is listening, so it can enable
     inspect mode (and restore any markers) without guessing how long the
     script takes to load. Each page navigation is a brand-new document with
     a brand-new bridge instance — the parent's enable message used to be sent
     on a fixed timer that could fire before this script had even finished
     downloading (it is never browser-cached, see the `?v=` cache-buster in
     PagePreviewPanel.tsx), so the enable was silently lost and the inspector
     looked on but ignored every click until the user toggled it off and on. */
  reply('ewb-inspector-ready', null);

})();
