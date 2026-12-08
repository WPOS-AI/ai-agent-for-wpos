/**
 * Writing direction for the chat app.
 *
 * Layout is direction-agnostic by construction: the mount point carries
 * dir="ltr|rtl" (ReactChatPage::mountPointHtml, following the admin locale)
 * and components use CSS logical properties (marginInlineStart, insetInlineEnd,
 * `ms-2`, `text-start`…), which the browser resolves per direction. These
 * helpers cover what CSS cannot: pointer maths that reads clientX, keyboard
 * arrows, and anything positioned from a getBoundingClientRect() that must
 * hug the inline-end edge.
 */

export type TextDirection = 'ltr' | 'rtl';

const ROOT_IDS = ['wpos-chat-root', 'wpchat-next-root'];

function normalise(v: string | null | undefined): TextDirection | null {
  const d = (v || '').trim().toLowerCase();
  return d === 'rtl' || d === 'ltr' ? d : null;
}

/**
 * Direction in effect for `el` (the nearest ancestor with an explicit dir),
 * falling back to the app root, then <html>, then the localized config.
 * Portaled nodes live under <body>, so they resolve via <html> — which WP
 * admin sets to the same locale direction as the root.
 */
export function getDirection(el?: Element | null): TextDirection {
  const own = el?.closest?.('[dir]');
  const fromEl = normalise(own?.getAttribute('dir'));
  if (fromEl) return fromEl;

  if (typeof document !== 'undefined') {
    for (const id of ROOT_IDS) {
      const d = normalise(document.getElementById(id)?.getAttribute('dir'));
      if (d) return d;
    }
    const html = normalise(document.documentElement?.getAttribute('dir'));
    if (html) return html;
  }

  if (typeof window !== 'undefined') {
    const cfg = window.wposConfig || window.wpchatNext;
    const d = normalise(cfg?.textDirection);
    if (d) return d;
  }
  return 'ltr';
}

export function isRtl(el?: Element | null): boolean {
  return getDirection(el) === 'rtl';
}

/**
 * Distance of `clientX` from the rect's inline-START edge, as a 0–100
 * percentage. In LTR that is the left edge; in RTL the right edge — so a
 * splitter that sizes the first (inline-start) column works in both.
 */
export function inlineStartPercent(clientX: number, rect: { left: number; right: number; width: number }, dir: TextDirection): number {
  if (rect.width <= 0) return 0;
  const offset = dir === 'rtl' ? rect.right - clientX : clientX - rect.left;
  return (offset / rect.width) * 100;
}

/**
 * Maps a horizontal arrow key to a reading-order step: +1 = "next" (towards
 * inline-end), -1 = "previous". ArrowRight means next in LTR and previous in
 * RTL. Any other key returns 0.
 */
export function arrowKeyStep(key: string, dir: TextDirection): -1 | 0 | 1 {
  if (key === 'ArrowRight') return dir === 'rtl' ? -1 : 1;
  if (key === 'ArrowLeft') return dir === 'rtl' ? 1 : -1;
  return 0;
}

/**
 * Viewport `left` for a fixed popover of `width` that should align with the
 * anchor's inline-END edge (right edge in LTR, left edge in RTL), clamped to
 * stay on screen.
 */
export function alignToInlineEnd(anchor: { left: number; right: number }, width: number, dir: TextDirection, viewportWidth = typeof window !== 'undefined' ? window.innerWidth : 0): number {
  const raw = dir === 'rtl' ? anchor.left : anchor.right - width;
  const max = viewportWidth > 0 ? viewportWidth - width : raw;
  return Math.max(0, Math.min(raw, max));
}

/**
 * A horizontal translate distance along the inline axis: `px` in LTR, `-px`
 * in RTL. For transforms (switch knobs, slide-ins) that CSS logical
 * properties cannot express.
 */
export function inlineX(px: number, el?: Element | null): number {
  return isRtl(el) ? -px : px;
}

/* ── Settings → Language ────────────────────────────────────────────────────
   The user can force the plugin's direction regardless of the WordPress admin
   language. PHP renders the mount point with the resolved dir; these let the
   Settings panel switch it live, and keep portaled UI (modals, toasts, menus
   rendered under <body>) in the same direction as the app instead of
   inheriting WordPress's <html dir>. */

export type DirectionPreference = 'auto' | 'ltr' | 'rtl';

export const PORTAL_ROOT_ID = 'wpos-portal-root';

/** 'ltr' / 'rtl' force a direction; 'auto' follows WordPress's. */
export function resolveDirection(preference: DirectionPreference | string | null | undefined, wordpress: TextDirection): TextDirection {
  return preference === 'ltr' || preference === 'rtl' ? preference : wordpress;
}

/** Direction of the WordPress admin language (what 'auto' resolves to). */
export function wordpressDirection(): TextDirection {
  if (typeof window !== 'undefined') {
    const cfg = window.wposConfig || window.wpchatNext;
    const d = normalise(cfg?.wpTextDirection);
    if (d) return d;
  }
  if (typeof document !== 'undefined') {
    return normalise(document.documentElement?.getAttribute('dir')) ?? 'ltr';
  }
  return 'ltr';
}

/** Direction the app renders in (the mount point's dir). */
export function appDirection(): TextDirection {
  return getDirection();
}

const listeners = new Set<() => void>();

/**
 * Container for portals that would otherwise mount straight onto <body>.
 * Carries the app's dir so a modal or toast reads the same way as the app
 * even when the plugin's direction differs from WordPress's. Recreated if a
 * test (or anything else) wipes <body>.
 */
export function portalRoot(): HTMLElement {
  let el = document.getElementById(PORTAL_ROOT_ID);
  if (!el || !el.isConnected) {
    el = document.createElement('div');
    el.id = PORTAL_ROOT_ID;
    document.body.appendChild(el);
  }
  const dir = appDirection();
  if (el.getAttribute('dir') !== dir) el.setAttribute('dir', dir);
  return el;
}

/**
 * Switch the whole app to `dir` without a reload: the mount point, the
 * portal container, and every subscriber of useAppDirection().
 */
export function applyAppDirection(dir: TextDirection): void {
  if (typeof document === 'undefined') return;
  for (const id of [...ROOT_IDS, PORTAL_ROOT_ID]) {
    document.getElementById(id)?.setAttribute('dir', dir);
  }
  const cfg = typeof window !== 'undefined' ? (window.wposConfig || window.wpchatNext) : undefined;
  if (cfg) cfg.textDirection = dir;
  listeners.forEach((fn) => fn());
}

export function subscribeAppDirection(fn: () => void): () => void {
  listeners.add(fn);
  return () => { listeners.delete(fn); };
}
