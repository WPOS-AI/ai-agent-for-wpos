/**
 * WPOS Preview Bridge
 *
 * Injected on frontend pages with ?wpos_preview_bridge=1
 * Listens for postMessage commands from the chat preview panel
 * and executes them on the page.
 */
(function() {
  'use strict';

  // Only run if loaded in an iframe
  if (window === window.top) {
    return;
  }

  /* Security (issue #58). The server injects { token, origins } only for an
     editor or a signed preview link (PreviewBridgeGuard). Without it the bridge
     stays inert. A command is honoured only when ALL hold: it comes from
     window.parent, its origin is on the allow-list, and it echoes the
     per-page token (constant-time compare). The token is only ever posted to
     allow-listed origins, so a foreign page that frames this site never sees it. */
  var cfg = window.__WPOS_PREVIEW_BRIDGE;
  if (!cfg || typeof cfg.token !== 'string' || !cfg.token || !Array.isArray(cfg.origins)) {
    return;
  }
  var TOKEN = cfg.token;
  var ORIGINS = cfg.origins.filter(function (o) { return typeof o === 'string' && o && o !== '*' && o !== 'null'; });

  function safeEqual(a, b) {
    if (typeof a !== 'string' || typeof b !== 'string' || a.length !== b.length) return false;
    var diff = 0;
    for (var i = 0; i < a.length; i++) diff |= a.charCodeAt(i) ^ b.charCodeAt(i);
    return diff === 0;
  }

  // Best-effort redaction only (name matching is deliberately broad, e.g. it also
  // matches 'discard'; contenteditable and custom inputs are not covered). The
  // real protection is the origin allow-list, parent-only check and token below.
  var SENSITIVE_NAME = /pass(word|wd)?|card|cc-?(num|csc|exp)|cvc|cvv|iban|routing|ssn|secret|pin\b/i;
  function isSensitive(el) {
    if (!el || el.nodeType !== 1) return true;
    var node = el.closest ? (el.closest('input,textarea,select,button,a') || el) : el;
    var tag = node.tagName;
    if (tag === 'INPUT') {
      var t = (node.getAttribute('type') || 'text').toLowerCase();
      if (t === 'password' || t === 'file' || t === 'hidden') return true;
    }
    var ac = (node.getAttribute('autocomplete') || '').toLowerCase();
    if (ac.indexOf('cc-') === 0 || ac.indexOf('password') !== -1 || ac === 'one-time-code') return true;
    if (SENSITIVE_NAME.test((node.getAttribute('name') || '') + ' ' + (node.id || ''))) return true;
    if (node.closest && node.closest('.StripeElement,[data-stripe],.woocommerce-checkout-payment,.wc-stripe-elements-field,iframe')) return true;
    return false;
  }

  // Elements the preview session has targeted (highlight / scroll / click);
  // `type` is refused anywhere else.
  var targeted = typeof WeakSet === 'function' ? new WeakSet() : { add: function () {}, has: function () { return false; } };

  function findTarget(payload) {
    if (!payload || typeof payload.selector !== 'string' || !payload.selector || payload.selector.length > 500) return null;
    try { return document.querySelector(payload.selector); } catch (e) { return null; }
  }

  /**
   * Handle commands from parent window
   */
  function handleCommand(event) {
    var data = event.data;

    // Only handle our preview commands
    if (!data || data.type !== 'wpos_preview_command') {
      return;
    }

    // Origin, source and handshake: anything failing is dropped silently.
    if (event.source !== window.parent) return;
    if (ORIGINS.indexOf(event.origin) === -1) return;
    if (!safeEqual(data.token, TOKEN)) return;

    const { action, requestId } = data;
    const payload = data.payload && typeof data.payload === 'object' ? data.payload : {};
    let result = { success: true };

    try {
      switch (action) {
        case 'scroll':
          handleScroll(payload, result);
          break;

        case 'click':
          handleClick(payload, result);
          break;

        case 'type':
          handleType(payload, result);
          break;

        case 'highlight':
          handleHighlight(payload, result);
          break;

        case 'get_info':
          result = getPageInfo();
          break;

        case 'reload':
          window.location.reload();
          result = { success: true, message: 'Reloading page...' };
          break;

        default:
          result = { success: false, error: 'Unknown action: ' + action };
      }
    } catch (err) {
      result = { success: false, error: err.message };
    }

    // Send result back to parent
    window.parent.postMessage({
      type: 'wpos_preview_result',
      action: action,
      requestId: requestId,
      result: result
    }, event.origin);
  }

  /**
   * Handle scroll commands
   */
  function handleScroll(payload, result) {
    if (payload.selector) {
      const element = findTarget(payload);
      if (element) {
        targeted.add(element);
        element.scrollIntoView({ behavior: 'smooth', block: 'center' });
        result.scrolledTo = payload.selector;
      } else {
        result.success = false;
        result.error = 'Element not found: ' + payload.selector;
      }
    } else if (payload.to === 'top') {
      window.scrollTo({ top: 0, behavior: 'smooth' });
      result.scrolledTo = 'top';
    } else if (payload.to === 'bottom') {
      window.scrollTo({ top: document.body.scrollHeight, behavior: 'smooth' });
      result.scrolledTo = 'bottom';
    } else if (typeof payload.to === 'number') {
      window.scrollTo({ top: payload.to, behavior: 'smooth' });
      result.scrolledTo = payload.to;
    } else {
      result.success = false;
      result.error = 'Invalid scroll target';
    }
  }

  /**
   * Handle click commands
   */
  function handleClick(payload, result) {
    const element = findTarget(payload);
    if (element && isSensitive(element)) {
      result.success = false;
      result.error = 'Refused: sensitive field';
    } else if (element) {
      targeted.add(element);
      // Focus first for better interaction
      if (element.focus) {
        element.focus();
      }
      element.click();
      result.clicked = payload.selector;
    } else {
      result.success = false;
      result.error = 'Element not found: ' + payload.selector;
    }
  }

  /**
   * Handle type commands
   */
  function handleType(payload, result) {
    const element = findTarget(payload);
    if (element && (isSensitive(element) || !targeted.has(element) || typeof payload.text !== 'string' || payload.text.length > 5000)) {
      result.success = false;
      result.error = 'Refused: field is sensitive, was not targeted, or text invalid';
    } else if (element) {
      // Check if element is an input/textarea
      if (element.tagName === 'INPUT' || element.tagName === 'TEXTAREA' || element.isContentEditable) {
        element.focus();

        if (element.isContentEditable) {
          // For contenteditable elements
          element.textContent = payload.text;
        } else {
          // For input/textarea elements
          element.value = payload.text;
        }

        // Dispatch events to trigger any listeners
        element.dispatchEvent(new Event('input', { bubbles: true }));
        element.dispatchEvent(new Event('change', { bubbles: true }));

        result.typed = { selector: payload.selector, text: payload.text };
      } else {
        result.success = false;
        result.error = 'Element is not an input: ' + payload.selector;
      }
    } else {
      result.success = false;
      result.error = 'Element not found: ' + payload.selector;
    }
  }

  /**
   * Handle highlight commands
   */
  function handleHighlight(payload, result) {
    const element = findTarget(payload);
    if (element) {
      targeted.add(element);
      const duration = payload.duration || 3000;

      // Store original styles
      const originalOutline = element.style.outline;
      const originalOutlineOffset = element.style.outlineOffset;
      const originalTransition = element.style.transition;

      // Apply highlight styles
      element.style.transition = 'outline 0.2s ease-out, outline-offset 0.2s ease-out';
      element.style.outline = '3px solid #3b82f6';
      element.style.outlineOffset = '2px';

      // Scroll into view
      element.scrollIntoView({ behavior: 'smooth', block: 'center' });

      // Remove highlight after duration
      setTimeout(function() {
        element.style.outline = originalOutline;
        element.style.outlineOffset = originalOutlineOffset;
        element.style.transition = originalTransition;
      }, duration);

      result.highlighted = { selector: payload.selector, duration: duration };
    } else {
      result.success = false;
      result.error = 'Element not found: ' + payload.selector;
    }
  }

  /**
   * Get page info
   */
  function getPageInfo() {
    return {
      success: true,
      scrollY: window.scrollY,
      scrollX: window.scrollX,
      scrollHeight: document.body.scrollHeight,
      scrollWidth: document.body.scrollWidth,
      viewportWidth: window.innerWidth,
      viewportHeight: window.innerHeight,
      title: document.title,
      url: window.location.href,
      readyState: document.readyState
    };
  }

  // Listen for commands from parent
  window.addEventListener('message', handleCommand);

  // Notify the parent that the bridge is ready. The token travels ONLY to
  // allow-listed origins (postMessage delivers solely to a window of the given
  // origin), so a foreign embedder never receives it.
  ORIGINS.forEach(function (origin) {
    try {
      window.parent.postMessage({
        type: 'wpos_preview_ready',
        token: TOKEN,
        url: window.location.href,
        title: document.title
      }, origin);
    } catch (e) { /* detached */ }
  });
})();
