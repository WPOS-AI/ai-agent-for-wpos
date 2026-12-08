import * as React from 'react';
import { arrowKeyStep, getDirection, inlineX, portalRoot } from '../../utils/direction';
import ReactDOM from 'react-dom';
import { Asterisk, ChevronLeft, ChevronRight, Play, X } from 'lucide-react';
import { useChat } from '../../context/ChatContext';
import { announcementKey, mediaUrl, type Announcement } from '../../constants/announcements';
import { useAnnouncementFeed } from '../../services/announcementsFeed';
import { announcementsStore, useAnnouncementState } from '../../services/announcementsStore';
import { cn } from '../../utils/cn';
import { useT } from '../../i18n/react';

/*
 * "What's new": a banner above the composer and a modal with the full story.
 *
 *   Existing user (had conversations when the page loaded): the modal opens
 *     by itself for the newest announcement they have not seen, at most once
 *     per page load. Its X or "Got it" puts it away (seen) and the banner
 *     takes its place.
 *   New user (no conversations): the banner, no modal.
 *   The banner opens the modal. Only the banner's own X closes an
 *   announcement, and only until its content changes (a new video or text
 *   makes a new key; see announcementKey).
 *
 * What each user has seen or closed lives in their WordPress user meta
 * (services/announcementsStore), so it holds across browsers and devices.
 *
 * Tokens only (light and dark from the design system). Clickable parts are
 * role="button" divs: WP admin's `button { background: none !important }`
 * reset would strip a real button's fill.
 */

// Which announcement's modal is open. Module-level so the welcome screen and a
// conversation (each renders its own <WhatsNew/>) share it.
let openId: string | null = null;
// Where the banner that opened it sits on screen, so the modal can grow out of
// it (and shrink back into it); null when it opened by itself.
let openOrigin: DOMRect | null = null;
const openListeners = new Set<() => void>();
const setOpenId = (id: string | null, origin: DOMRect | null = null) => {
  openId = id; openOrigin = id ? origin : null; openListeners.forEach(fn => fn());
};
const useOpenId = () => React.useSyncExternalStore(
  (fn) => { openListeners.add(fn); return () => { openListeners.delete(fn); }; },
  () => openId, () => openId,
);
// Decided once per page load, so a new user's first message does not turn
// them into an "existing user" and pop the modal mid-session.
let existingAtLoad: boolean | null = null;
// The modal opens by itself at most once per page load: closing it never
// chains straight into the next unseen announcement.
let autoOpened = false;
/** The banner's slide, kept while the modal hides it, so it comes back on the same one. */
let bannerAt = 0;
/** Set when the modal folds back into the banner: the banner fades its words in as it lands. */
let bannerReturns = false;

/** Tests only. */
export function resetWhatsNew() { openId = null; openOrigin = null; existingAtLoad = null; autoOpened = false; bannerAt = 0; bannerReturns = false; openListeners.clear(); }

function pressable(onPress: () => void) {
  return {
    role: 'button' as const,
    tabIndex: 0,
    onClick: (e: React.MouseEvent) => { e.stopPropagation(); onPress(); },
    onKeyDown: (e: React.KeyboardEvent) => {
      if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); e.stopPropagation(); onPress(); }
    },
  };
}

/** floating: the new-task screen pins the banner to the bottom of the empty
 *  screen (the parent sets its width); in a conversation it sits right above
 *  the composer, with a gap to it. */
export function WhatsNew({ floating = false }: { floating?: boolean }) {
  const { conversations, isLoadingConversations } = useChat();
  const state = useAnnouncementState();
  const open = useOpenId();

  // "Loaded" = the conversation list has come back once (or already has rows).
  const sawLoading = React.useRef(isLoadingConversations);
  if (isLoadingConversations) sawLoading.current = true;
  const loaded = conversations.length > 0 || (sawLoading.current && !isLoadingConversations);
  if (loaded && existingAtLoad === null) existingAtLoad = conversations.length > 0;

  // Managed in the admin portal and served by the backend (announcementsFeed).
  const announcements = useAnnouncementFeed();
  // Seen/closed are kept per KEY (id + content fingerprint): new content shows again.
  const active = announcements.filter(a => !state.closed.includes(announcementKey(a)));

  React.useEffect(() => {
    if (!existingAtLoad || openId || autoOpened) return;
    const next = active.find(a => !state.seen.includes(announcementKey(a)));
    if (next) { autoOpened = true; setOpenId(next.id); }
  }, [loaded, active, state.seen]);

  // An existing user meets an unseen announcement as the modal first.
  const banner = loaded && existingAtLoad !== null
    ? active.filter(a => !existingAtLoad || state.seen.includes(announcementKey(a)))
    : [];
  // The modal always pages through every announcement, from the one opened:
  // seen and closed only decide whether it pops up and whether the banner shows.
  const modalItems = announcements;
  const markViewedSeen = (viewed: Announcement[]) => {
    announcementsStore.markSeen(viewed.map(announcementKey));
    bannerReturns = !!openOrigin;
    setOpenId(null);
  };

  return (
    <>
      {banner.length > 0 && !open && (
        <div className={floating ? undefined : 'mb-3'}>
          <WhatsNewBanner items={banner} onOpen={setOpenId} />
        </div>
      )}
      {open && modalItems.length > 0 && ReactDOM.createPortal(
        <WhatsNewModal
          items={modalItems}
          startId={open}
          origin={openOrigin}
          // X and Got it both put the modal away: every slide paged to counts
          // as seen; the banner stays until its own X.
          onClose={markViewedSeen}
          onGotIt={markViewedSeen}
        />,
        portalRoot(),
      )}
    </>
  );
}

// ---- banner ---------------------------------------------------------------

/** How long each update shows in the banner before the next slides in. */
export const BANNER_ROTATE_MS = 5000;
const prefersReducedMotion = () =>
  typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

function WhatsNewBanner({ items, onOpen }: { items: Announcement[]; onOpen: (id: string, origin: DOMRect | null) => void }) {
  const { t } = useT();
  const [index, setIndex] = React.useState(() => bannerAt % Math.max(1, items.length));
  const [paused, setPaused] = React.useState(false);
  const [cycle, setCycle] = React.useState(0); // bumped by a dot click: restarts the timer
  const cardRef = React.useRef<HTMLDivElement>(null);
  const contentRef = React.useRef<HTMLDivElement>(null);
  const direction = React.useRef(1);
  const i = Math.min(index, items.length - 1);
  const a = items[i];
  bannerAt = i;

  // Auto-advance, a slide at a time, round and round. Holds still while the
  // pointer is on it or it has focus, and never moves for someone who asked
  // for reduced motion.
  React.useEffect(() => {
    if (items.length < 2 || paused || prefersReducedMotion()) return;
    const t = window.setInterval(() => { direction.current = 1; setIndex(n => (n + 1) % items.length); }, BANNER_ROTATE_MS);
    return () => window.clearInterval(t);
  }, [items.length, paused, cycle]);

  // Back from the modal: the card the modal folded into is this one, so only
  // its words are new. Fade them in rather than have them pop. Not cancelled
  // on cleanup: StrictMode's second run must not cut it short.
  React.useLayoutEffect(() => {
    if (!bannerReturns) return;
    bannerReturns = false;
    const el = contentRef.current;
    if (canAnimate(el)) el.animate([{ opacity: 0 }, { opacity: 1 }], { duration: 280, easing: 'ease-out' });
  }, []);

  // Each change slides the new content in from the side it came from (not on
  // mount: the slide shown is compared, so StrictMode's re-run stays still).
  const shown = React.useRef(i);
  React.useLayoutEffect(() => {
    if (shown.current === i) return;
    shown.current = i;
    const el = contentRef.current;
    if (!canAnimate(el)) return;
    const run = el.animate(
      [{ transform: `translateX(${inlineX(direction.current * 24)}px)`, opacity: 0 }, { transform: 'none', opacity: 1 }],
      { duration: 420, easing: EASE_OUT });
    return () => run.cancel();
  }, [i]);

  const pick = (n: number) => { direction.current = n >= i ? 1 : -1; setIndex(n); setCycle(c => c + 1); };

  return (
    <div className="flex flex-col items-center" style={{ fontFamily: 'var(--font-geist)' }}
      onMouseEnter={() => setPaused(true)} onMouseLeave={() => setPaused(false)}
      onFocus={() => setPaused(true)} onBlur={() => setPaused(false)}>
      <div className="relative w-full">
        <div ref={cardRef} {...pressable(() => onOpen(a.id, cardRef.current?.getBoundingClientRect() ?? null))} aria-label={t('whatsNew.openToReadMore', { title: a.title })}
          className="w-full cursor-pointer overflow-hidden rounded-[16px] border border-[var(--border-composer)] bg-[var(--surface-composer)] px-5 py-4 text-start transition-colors hover:bg-[var(--row-hover)] focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-[var(--ring-neutral)]">
          <div ref={contentRef} className="flex items-center gap-4">
            <div className="min-w-0 flex-1">
              <div className="truncate text-[15px] font-semibold leading-[1.35] text-[var(--text-body)]">{a.title}</div>
              <div className="mt-0.5 truncate text-[13.5px] leading-[1.4] text-[var(--text-muted)]">{a.tagline}</div>
            </div>
            <BannerArt announcement={a} />
          </div>
        </div>
        {/* Closes the whole banner, every update in it, not just the one on
            show: it rotates, so closing one at a time would read as broken. */}
        <div {...pressable(() => announcementsStore.markClosed(items.map(announcementKey)))} aria-label={t('whatsNew.dismissAria')} title={t('common.dismiss')}
          className="absolute -end-2 -top-2 flex h-6 w-6 cursor-pointer items-center justify-center rounded-full border border-[var(--border-composer)] bg-[var(--surface-hover)] text-[var(--text-muted)] transition-colors hover:text-[var(--text-body)] focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-[var(--ring-neutral)]">
          <X size={12} strokeWidth={2.25} />
        </div>
      </div>
      {items.length > 1 && (
        <div role="tablist" aria-label={t('whatsNew.updates')} className="mt-2 flex items-center gap-1.5">
          {items.map((item, n) => (
            <div key={item.id} role="tab" aria-selected={n === i} aria-label={item.title} tabIndex={0}
              onClick={() => pick(n)} onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pick(n); } }}
              className={cn('h-1.5 cursor-pointer rounded-full transition-all duration-300', n === i ? 'w-4 bg-[var(--text-muted)]' : 'w-1.5 bg-[var(--border-input)]')} />
          ))}
        </div>
      )}
    </div>
  );
}

/** The banner's right-hand picture: the poster if there is one, else the mark. */
function BannerArt({ announcement }: { announcement: Announcement }) {
  if (announcement.media?.poster) {
    return <img src={mediaUrl(announcement.media.poster)} alt="" className="h-12 w-20 shrink-0 rounded-[8px] object-cover" />;
  }
  return (
    <span aria-hidden className="flex h-11 w-11 shrink-0 items-center justify-center rounded-[12px] bg-[var(--surface-hover)] text-[var(--text-body)]">
      <Asterisk size={20} strokeWidth={2} />
    </span>
  );
}

// ---- modal ----------------------------------------------------------------

// ---- motion ---------------------------------------------------------------
//
// Opened from the banner, the modal grows OUT of it: it starts drawn over the
// banner's own rectangle and springs to its place while the backdrop fades
// in, then the text rises in a beat later. Closing plays it back into the
// banner. Opened by itself (an existing user), it rises and scales in gently.
// Web Animations API, so no stylesheet; skipped where the user asked for
// reduced motion, and where the API is missing (jsdom), where it just shows.

const EASE_OUT = 'cubic-bezier(0.16, 1, 0.3, 1)';   // a soft spring, no overshoot
const EASE_IN = 'cubic-bezier(0.4, 0, 1, 1)';
const SLIDE_EASE = 'cubic-bezier(0.32, 0.72, 0, 1)'; // a carousel glide: quick start, long settle
const MORPH_EASE = 'cubic-bezier(0.2, 0.9, 0.1, 1)';  // banner ⇄ modal: brisk, then a long soft landing
const canAnimate = (el: Element | null): el is HTMLElement =>
  !!el && typeof (el as HTMLElement).animate === 'function'
  && !(typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches);

/**
 * The modal as the banner: moved onto the banner and clipped to the banner's
 * exact box, or null. Animating from this to `OPEN_SHAPE` makes the banner
 * itself grow into the modal (and back): the card's edges travel, while
 * nothing inside is ever scaled or squashed.
 */
function bannerShape(el: HTMLElement, origin: DOMRect | null): Keyframe | null {
  if (!origin || !origin.width) return null;
  const r = el.getBoundingClientRect();
  if (!r.width || !r.height) return null;
  const dx = origin.left + origin.width / 2 - (r.left + r.width / 2);
  const dy = origin.top + origin.height / 2 - (r.top + r.height / 2);
  // Narrower than the modal: clip in. Wider (the banner is as wide as the
  // composer): stretch the bare card out to it; its contents are faded out by
  // then, so nothing readable is stretched.
  const x = Math.max(0, (r.width - origin.width) / 2);
  const y = Math.max(0, (r.height - origin.height) / 2);
  const sx = Math.max(1, origin.width / r.width);
  const sy = Math.max(1, origin.height / r.height);
  const scale = sx > 1 || sy > 1 ? ` scale(${sx}, ${sy})` : '';
  return { transform: `translate(${dx}px, ${dy}px)${scale}`, clipPath: `inset(${y}px ${x}px round 16px)` };
}
// -1px: leaves room for the dark theme's 1px ring outside the card.
const OPEN_SHAPE: Keyframe = { transform: 'none', clipPath: 'inset(-1px -1px round 19px)' };

/** Padding that centres the modal over #wpos-chat-area, or none when the
 *  chat is missing or too narrow to hold it (then the window's middle). */
function chatInset(): React.CSSProperties | undefined {
  const el = document.getElementById('wpos-chat-area');
  const r = el?.getBoundingClientRect();
  if (!r || r.width < 580 + 32 || r.height < 320) return undefined;
  const gap = 16;
  return {
    paddingLeft: Math.max(gap, r.left + gap), // rtl-physical: viewport geometry
    paddingRight: Math.max(gap, window.innerWidth - r.right + gap), // rtl-physical: viewport geometry
    paddingTop: Math.max(gap, r.top + gap),
    paddingBottom: Math.max(gap, window.innerHeight - r.bottom + gap),
  };
}

export function WhatsNewModal({ items, startId, origin = null, onClose, onGotIt }: {
  /** Every announcement the modal can page through, newest first. */
  items: Announcement[];
  /** The one to open on. */
  startId: string;
  origin?: DOMRect | null;
  /** Both receive every announcement the user paged to while it was open. */
  onClose: (viewed: Announcement[]) => void;
  onGotIt: (viewed: Announcement[]) => void;
}) {
  const { t } = useT();
  const [index, setIndex] = React.useState(() => Math.max(0, items.findIndex(x => x.id === startId)));
  const a = items[Math.min(index, items.length - 1)];
  const viewed = React.useRef(new Set<string>());
  viewed.current.add(a.id);
  const backdropRef = React.useRef<HTMLDivElement>(null);
  const dialogRef = React.useRef<HTMLDivElement>(null);
  const textRef = React.useRef<HTMLDivElement>(null);
  const contentRef = React.useRef<HTMLDivElement>(null);
  const direction = React.useRef(0);
  const leaving = React.useRef(false);

  // One frame shape for every slide, from the deepest letterbox crop among
  // them, so the modal does not change height while paging.
  const deepest = Math.max(0, ...items.map(x => (x.media?.trim?.top ?? 0) + (x.media?.trim?.bottom ?? 0)));
  const visible = Math.max(0.2, 1 - deepest);
  const frameAspect = (16 / 9) / visible;

  // Centred on the chat, not the window: the WordPress menu and the chat's
  // own sidebar sit to the left, so the window's middle reads as off to one
  // side of the composer and banner. The dim still covers the whole window.
  const [inset, setInset] = React.useState(chatInset);
  React.useEffect(() => {
    const onResize = () => setInset(chatInset());
    window.addEventListener('resize', onResize);
    return () => window.removeEventListener('resize', onResize);
  }, []);

  // Enter, before the first paint so it never flashes in its final place.
  React.useLayoutEffect(() => {
    const dialog = dialogRef.current;
    if (!canAnimate(dialog)) return;
    const start = bannerShape(dialog, origin);
    const running = [
      backdropRef.current?.animate([{ opacity: 0 }, { opacity: 1 }], { duration: start ? 420 : 320, easing: 'ease-out' }),
      // From the banner: the card lifts off it and opens out to full size,
      // its contents fading up once there is room for them.
      ...(start ? [
        dialog.animate([start, OPEN_SHAPE], { duration: 620, easing: MORPH_EASE }),
        contentRef.current?.animate([{ opacity: 0 }, { opacity: 1 }], { duration: 360, delay: 180, easing: 'ease-out', fill: 'backwards' }),
      ] : [
        dialog.animate([{ transform: 'translateY(16px) scale(0.96)', opacity: 0 }, { transform: 'none', opacity: 1 }], { duration: 420, easing: EASE_OUT }),
      ]),
      textRef.current?.animate(
        [{ transform: 'translateY(10px)', opacity: 0 }, { transform: 'none', opacity: 1 }],
        { duration: 420, delay: start ? 200 : 120, easing: EASE_OUT, fill: 'backwards' }),
    ];
    // Cancel on cleanup. A re-run (React StrictMode runs this twice in dev)
    // would otherwise measure the modal mid-flight, already drawn over the
    // banner, and start a second, near-zero animation on top of the first.
    return () => { running.forEach(x => x?.cancel?.()); };
  }, []); // eslint-disable-line react-hooks/exhaustive-deps

  // Paging is a real carousel: the video you leave slides out one way while
  // the next slides in from the other, side by side, and the text follows
  // with a short slide and fade. The leaving slide is kept on screen only for
  // the length of the move (`outgoing`), then dropped.
  const [outgoing, setOutgoing] = React.useState<number | null>(null);
  const outRef = React.useRef<HTMLDivElement>(null);
  const inRef = React.useRef<HTMLDivElement>(null);
  const paging = React.useRef<Animation[]>([]);
  React.useLayoutEffect(() => {
    if (outgoing === null) return;
    paging.current.forEach(x => x.cancel()); // a click mid-slide takes over
    const out = outRef.current, incoming = inRef.current;
    if (!canAnimate(incoming) || !out) { setOutgoing(null); return; }
    const d = inlineX(direction.current);
    const timing = { duration: 460, easing: SLIDE_EASE };
    const move = incoming.animate([{ transform: `translateX(${d * 100}%)` }, { transform: 'none' }], timing);
    paging.current = [
      move,
      out.animate([{ transform: 'none', opacity: 1 }, { transform: `translateX(${-d * 100}%)`, opacity: 0.6 }], { ...timing, fill: 'forwards' }),
      ...(textRef.current ? [textRef.current.animate(
        [{ transform: `translateX(${d * 18}px)`, opacity: 0 }, { transform: 'none', opacity: 1 }],
        { duration: 380, delay: 60, easing: EASE_OUT, fill: 'backwards' })] : []),
    ];
    move.onfinish = () => setOutgoing(null);
  }, [index]); // eslint-disable-line react-hooks/exhaustive-deps

  const go = React.useCallback((n: number) => {
    if (n < 0 || n >= items.length || n === index) return;
    direction.current = n > index ? 1 : -1;
    setOutgoing(index);
    setIndex(n);
  }, [index, items.length]);

  /** Play the way out, then really close. Instant where it cannot animate. */
  const leave = React.useCallback((done: (viewed: Announcement[]) => void) => {
    if (leaving.current) return;
    leaving.current = true;
    const seen = items.filter(x => viewed.current.has(x.id));
    const dialog = dialogRef.current;
    if (!canAnimate(dialog)) { done(seen); return; }
    // Back into the banner it came from (the banner is where the modal lands,
    // so it simply takes over), or a short drop and fade when it opened by itself.
    const end = bannerShape(dialog, origin);
    backdropRef.current?.animate([{ opacity: 1 }, { opacity: 0 }], { duration: end ? 360 : 240, easing: 'ease-in', fill: 'forwards' });
    if (end) contentRef.current?.animate([{ opacity: 1 }, { opacity: 0 }], { duration: 160, easing: 'ease-in', fill: 'forwards' });
    const out = dialog.animate(end
      ? [OPEN_SHAPE, end]
      : [{ transform: 'none', opacity: 1 }, { transform: 'translateY(10px) scale(0.97)', opacity: 0 }],
    { duration: end ? 440 : 220, easing: end ? MORPH_EASE : EASE_IN, fill: 'forwards' });
    out.onfinish = () => done(seen);
  }, [origin, items]);
  const close = React.useCallback(() => leave(onClose), [leave, onClose]);
  const gotIt = React.useCallback(() => leave(onGotIt), [leave, onGotIt]);

  React.useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      const step = arrowKeyStep(e.key, getDirection());
      if (e.key === 'Escape') close();
      else if (step !== 0) go(index + step);
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [close, go, index]);

  const next = items[index + 1];
  const many = items.length > 1;
  // On the last video, forward gives way to Got it (back stays).
  const isLast = index >= items.length - 1;
  const arrow = (dir: -1 | 1) => {
    const target = index + dir;
    const off = target < 0 || target >= items.length;
    return (
      <div {...pressable(() => go(target))} aria-label={dir < 0 ? t('whatsNew.previousUpdate') : t('whatsNew.nextUpdate')} aria-disabled={off}
        className={cn('flex h-8 w-8 items-center justify-center rounded-[8px] border border-[var(--border-composer)] transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-[var(--ring-neutral)]',
          off ? 'cursor-default text-[var(--text-placeholder)]' : 'cursor-pointer text-[var(--text-body)] hover:bg-[var(--surface-hover)]')}>
        {dir < 0 ? <ChevronLeft size={16} /> : <ChevronRight size={16} />}
      </div>
    );
  };

  return (
    <div className="fixed inset-0 z-[100000] flex items-center justify-center p-4" style={{ fontFamily: 'var(--font-geist)', ...inset }}>
      <div ref={backdropRef} className="absolute inset-0 bg-black/60" onClick={close} />
      <div ref={dialogRef} role="dialog" aria-modal="true" aria-labelledby="whats-new-title"
        className="relative w-full max-w-[580px] overflow-hidden rounded-[18px] bg-[var(--surface-composer)]"
        // --modal-ring: a 1px edge in dark (where the dark video melts into the
        // dimmed page), nothing in light (where it drew a pale line round it).
        // A ring outside the card, so it never overlaps the video.
        style={{ transformOrigin: 'center', willChange: 'transform, opacity', boxShadow: 'var(--modal-ring)' }}>
        {/* everything inside, faded as one while the card opens out or folds away */}
        <div ref={contentRef}>
          <div>
            {/* media: --surface-hover is a step lighter than the card in dark and
                a soft grey in light, so the picture reads as its own panel */}
            <div className="relative w-full overflow-hidden bg-[var(--surface-hover)]" style={{ aspectRatio: String(frameAspect) }}>
              {outgoing !== null && items[outgoing] && (
                <div ref={outRef} aria-hidden className="pointer-events-none absolute inset-0">
                  <SlideMedia key={`out-${items[outgoing].id}`} announcement={items[outgoing]} scale={1 / visible} />
                </div>
              )}
              <div ref={inRef} className="absolute inset-0">
                <SlideMedia key={a.id} announcement={a} scale={1 / visible} />
              </div>
            </div>
            {/* text */}
            <div ref={textRef} className="px-8 pb-6 pt-6">
              <h2 id="whats-new-title" className="m-0 text-[22px] font-semibold leading-[1.3] text-[var(--text-body)]">{a.title}</h2>
              <p className="m-0 mt-2 text-[14.5px] leading-[1.6] text-[var(--text-muted)]">{a.body}</p>
            </div>
          </div>
          <div {...pressable(close)} aria-label={t('whatsNew.closeAria')} title={t('common.close')}
            className="absolute end-3 top-3 flex h-8 w-8 cursor-pointer items-center justify-center rounded-full transition-opacity hover:opacity-80 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ring-neutral)]"
            style={{ background: 'var(--overlay-close-bg)', color: 'var(--overlay-chip-fg)' }}>
            <X size={16} strokeWidth={2.25} />
          </div>
  
          {/* footer: back on the left, where you are in the middle (the dots,
              centred by the grid), next on the right; on the last video Got it
              takes next's place. */}
          <div className="grid grid-cols-[1fr_auto_1fr] items-center gap-4 border-t border-[var(--border-composer)] px-8 py-2.5">
            <div className="flex items-center">{many && arrow(-1)}</div>
            {many ? (
              <div role="tablist" aria-label={t('whatsNew.updates')} className="flex items-center justify-center gap-[6px]">
                {items.map((item, n) => (
                  <div key={item.id} role="tab" aria-selected={n === index} aria-label={item.title} tabIndex={0}
                    onClick={() => go(n)} onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); go(n); } }}
                    className={cn('h-[6px] cursor-pointer rounded-full transition-all duration-300 focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-[var(--ring-neutral)]',
                      n === index ? 'w-[18px] bg-[var(--text-body)]' : 'w-[6px] bg-[var(--border-input)] hover:bg-[var(--text-dim)]')} />
                ))}
              </div>
            ) : <div />}
            <div className="flex items-center justify-end gap-3">
              {!isLast && arrow(1)}
              {isLast && (
                <>
                  <div {...pressable(gotIt)}
                    className="flex h-8 cursor-pointer select-none items-center rounded-[8px] px-4 text-[13px] font-semibold transition-opacity hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ring-neutral)]"
                    style={{ background: 'var(--btn-primary-bg)', color: 'var(--btn-primary-text)' }}>
                    {t('whatsNew.gotIt')}
                  </div>
                </>
              )}
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}

/**
 * One slide's picture: its video (cropped to the shared frame) with our own
 * play control and progress line, or the title card. Keyed per slide, so
 * paging away stops the video and the next one starts from its poster.
 */
function SlideMedia({ announcement: a, scale }: { announcement: Announcement; scale: number }) {
  const { t } = useT();
  const [playing, setPlaying] = React.useState(false);
  const [progress, setProgress] = React.useState(0);
  const videoRef = React.useRef<HTMLVideoElement>(null);
  const video = mediaUrl(a.media?.video);
  const poster = mediaUrl(a.media?.poster);
  // A still image and no video (the portal allows it): show the image.
  if (!video && poster) {
    return <img src={poster} alt="" className="absolute inset-0 h-full w-full object-cover" />;
  }
  if (!video) {
    return (
      <div aria-hidden className="flex h-full w-full items-center justify-center gap-3 px-8 text-[var(--text-body)]">
        <Asterisk size={40} strokeWidth={2.25} className="shrink-0" />
        <span className="text-[30px] font-semibold leading-none tracking-[-0.02em]">{a.title}</span>
      </div>
    );
  }
  const togglePlay = () => {
    const v = videoRef.current;
    if (!v) return;
    if (v.paused) void v.play(); else v.pause();
  };
  // Baked-in letterbox bars: the video is drawn taller than the frame and
  // shifted up by its own top bar, so the bars fall outside and are clipped.
  const top = Math.max(0, a.media?.trim?.top ?? 0);
  return (
    <>
      <video ref={videoRef} src={video} poster={mediaUrl(a.media?.poster)} playsInline preload="metadata"
        {...pressable(togglePlay)} aria-label={playing ? t('whatsNew.pauseVideo') : t('whatsNew.playVideo')}
        onPlay={() => setPlaying(true)} onPause={() => setPlaying(false)} onEnded={() => { setPlaying(false); setProgress(0); }}
        onTimeUpdate={(e) => { const v = e.currentTarget; setProgress(v.duration ? v.currentTime / v.duration : 0); }}
        className="absolute start-0 w-full cursor-pointer object-cover focus-visible:outline-none"
        style={{ top: `${-top * scale * 100}%`, height: `${scale * 100}%` }} />
      {!playing && (
        <div aria-hidden className="pointer-events-none absolute left-1/2 top-1/2 flex h-14 w-14 -translate-x-1/2 -translate-y-1/2 items-center justify-center rounded-full"
          style={{ background: 'var(--overlay-chip-bg-strong)', color: 'var(--overlay-chip-fg)' }}>
          <Play size={22} fill="currentColor" className="ms-0.5" />
        </div>
      )}
      {/* Our own progress line: native controls would sit on the clipped
          bottom edge. Shown once the video has started, and the same in both
          themes: it sits on the video, a dark island, so a theme token (white
          in light) would draw a bright strip along its edge. */}
      <div aria-hidden className="pointer-events-none absolute inset-x-0 bottom-0 h-[3px] transition-opacity duration-200"
        style={{ background: 'rgba(0, 0, 0, 0.45)', opacity: playing || progress > 0 ? 1 : 0 }}>
        <div className="h-full" style={{ width: `${progress * 100}%`, background: 'rgba(255, 255, 255, 0.9)', transition: 'width 0.25s linear' }} />
      </div>
    </>
  );
}
