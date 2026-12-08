import * as React from 'react';
import { MessageSquare } from 'lucide-react';
import { useT } from '../../i18n/react';
import { dragDemoSeenKey } from '../../utils/dragDemoSeen';

// Slow, deliberate timing (ms): blur in -> path draws -> chip travels -> hold -> blur out.
const FADE_IN = 600;
const DRAW = 1800;
const TRAVEL = 2800;
const HOLD = 1100;
const FADE_OUT = 600;

// Plays once per site (a new sandbox shows it again): remembered here so New chat clicks and reloads don't replay it.
const alreadySeen = () => { try { return window.localStorage.getItem(dragDemoSeenKey()) === '1'; } catch { return false; } };
const markSeen = () => { try { window.localStorage.setItem(dragDemoSeenKey(), '1'); } catch { /* private mode: replays next time, harmless */ } };

interface Demo {
  title: string;
  row: DOMRect;
  composer: DOMRect;
}

/**
 * One-off intro on a fresh chat. The screen softly blurs, a rounded dotted path
 * draws itself from a previous chat in the list to the composer, and a copy of
 * that chat glides along it into the message box, showing that chats can be
 * dragged in as context. Click anywhere to skip. Visual only; removes itself
 * when done and plays only the first time (per site).
 */
export function DragContextDemo() {
  const { t } = useT();
  const [demo, setDemo] = React.useState<Demo | null>(null);
  const [closing, setClosing] = React.useState(false);
  const overlayRef = React.useRef<HTMLDivElement>(null);
  const chipRef = React.useRef<HTMLDivElement>(null);
  const maskPathRef = React.useRef<SVGPathElement>(null);
  const captionRef = React.useRef<HTMLDivElement>(null);
  const ringRef = React.useRef<HTMLDivElement>(null);

  // Plays on arriving at the new-chat screen and again on every New chat click.
  const [runId, setRunId] = React.useState(0);
  React.useEffect(() => {
    const replay = () => { setDemo(null); setClosing(false); setRunId((n) => n + 1); };
    window.addEventListener('wpos:new-chat', replay);
    return () => window.removeEventListener('wpos:new-chat', replay);
  }, []);

  React.useEffect(() => {
    if (window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) return;
    if (alreadySeen()) return;
    let tries = 0;
    // The chat list may still be loading; retry briefly until a row and the composer exist.
    const timer = window.setInterval(() => {
      tries += 1;
      const composer = document.querySelector<HTMLElement>('[data-chat-composer]');
      const c = composer?.getBoundingClientRect();
      const rows = Array.from(document.querySelectorAll<HTMLElement>('[data-chat-row]'));
      /* The card the path starts from: a chat row the person can see. With the chat list closed its rows are still in the
         page (the closed layer is inert and clipped by the 58px strip), so measuring one started the path in empty space.
         Then it starts from the closed strip instead, beside its first icon, carrying the title of the latest chat. */
      let r: DOMRect | undefined;
      let title: string | undefined;
      const visible = rows.find((el) => !el.closest('[inert]'));
      if (visible) {
        r = visible.getBoundingClientRect();
        title = visible.textContent?.trim();
      } else {
        const strip = document.querySelector<HTMLElement>('[data-chat-strip]');
        const s = strip?.getBoundingClientRect();
        if (s && s.width) {
          const icon = strip!.querySelector<HTMLElement>('button, [role="button"]')?.getBoundingClientRect();
          const mid = icon && icon.height ? icon.top + icon.height / 2 : s.top + 120;
          r = new DOMRect(s.left, mid - 18, s.width, 36);
          title = rows[0]?.textContent?.trim();
        }
      }
      if (r && c && r.width && c.width && title) {
        window.clearInterval(timer);
        markSeen();
        setDemo({ title, row: r, composer: c });
      } else if (tries >= 8) {
        window.clearInterval(timer);
      }
    }, 500);
    return () => window.clearInterval(timer);
  }, [runId]);

  React.useEffect(() => {
    const overlay = overlayRef.current;
    const chip = chipRef.current;
    const mask = maskPathRef.current;
    const caption = captionRef.current;
    const ring = ringRef.current;
    if (!demo || !overlay || !chip || !mask || !caption || !ring) return;
    const anims: Animation[] = [];
    const run = (el: Element, kf: Keyframe[], opts: KeyframeAnimationOptions) => {
      const a = el.animate(kf, { fill: 'forwards', ...opts });
      anims.push(a);
      return a.finished.catch(() => undefined);
    };
    let cancelled = false;
    (async () => {
      const ease = 'cubic-bezier(0.45, 0, 0.25, 1)';
      await run(overlay, [{ opacity: 0 }, { opacity: 1 }], { duration: FADE_IN, easing: 'ease-out' });
      if (cancelled) return;
      run(caption, [{ opacity: 0, transform: 'translate(-50%, 8px)' }, { opacity: 1, transform: 'translate(-50%, 0)' }], { duration: 700, easing: 'ease-out' });
      run(ring, [{ opacity: 0 }, { opacity: 1 }], { duration: 500 });
      await run(mask, [{ strokeDashoffset: 1 }, { strokeDashoffset: 0 }], { duration: DRAW, easing: ease });
      if (cancelled) return;
      run(chip, [{ opacity: 0 }, { opacity: 1 }], { duration: 300 });
      await run(chip, [{ offsetDistance: '0%' }, { offsetDistance: '100%' }], { duration: TRAVEL, easing: ease });
      if (cancelled) return;
      run(chip, [{ opacity: 1, scale: 1 }, { opacity: 0, scale: 0.85 }], { duration: 450, delay: 150 });
      run(ring, [{ boxShadow: '0 0 0 0 rgba(255,255,255,0.35)' }, { boxShadow: '0 0 0 12px rgba(255,255,255,0)' }], { duration: 1100 });
      await new Promise((res) => window.setTimeout(res, HOLD));
      if (cancelled) return;
      setClosing(true);
      await run(overlay, [{ opacity: 1 }, { opacity: 0 }], { duration: FADE_OUT, easing: 'ease-in' });
      if (!cancelled) setDemo(null);
    })();
    return () => {
      cancelled = true;
      anims.forEach((a) => a.cancel());
    };
  }, [demo]);

  if (!demo) return null;
  const { row, composer } = demo;
  const sx = row.right - 8;
  const sy = row.top + row.height / 2;
  const ex = composer.left + composer.width / 2;
  const ey = composer.top + composer.height / 2;
  const dx = Math.max(ex - sx, 120);
  // Smooth rounded S-curve: leaves the row horizontally, lands in the composer centre.
  const d = `M ${sx} ${sy} C ${sx + dx * 0.55} ${sy}, ${ex - dx * 0.45} ${ey - 90}, ${ex} ${ey}`;
  const skip = () => { if (!closing) setDemo(null); };

  // Caption placement. Default is centred just above the composer, but on a wide
  // (sidebar-closed) panel that spot can sit on top of the source row, hiding it
  // and the start of the dotted path. Try a few spots and take the first that
  // clears the row and stays on screen.
  const vw = window.innerWidth;
  const vh = window.innerHeight;
  const capW = Math.min(400, vw * 0.9);
  const capH = 120; // approx. rendered height (title + sub + skip line + padding)
  const gap = 16;
  const capX = composer.left + composer.width / 2 - capW / 2;
  const clear = (l: number, t: number) =>
    !(l < row.right + gap && l + capW > row.left - gap && t < row.bottom + gap && t + capH > row.top - gap) &&
    t >= 24 && t + capH <= vh - 24 && l >= 12 && l + capW <= vw - 12;
  const spots: Array<[number, number]> = [
    [capX, Math.max(composer.top - 170, 24)],
    [capX, row.top - capH - gap],
    [capX, composer.bottom + gap],
    [Math.min(Math.max(capX, row.right + gap), vw - capW - 12), Math.max(composer.top - 170, 24)],
  ];
  const [capLeft, capTop] = spots.find(([l, t]) => clear(l, t)) ?? spots[0];

  return (
    <div
      ref={overlayRef}
      className="fixed inset-0 z-[60] cursor-pointer"
      style={{ opacity: 0, background: 'rgba(8, 8, 10, 0.45)', backdropFilter: 'blur(6px)', WebkitBackdropFilter: 'blur(6px)' }}
      onClick={skip}
      role="presentation"
    >
      <svg className="pointer-events-none absolute inset-0 h-full w-full overflow-visible" aria-hidden="true">
        <defs>
          <mask id="ewb-drag-demo-reveal" maskUnits="userSpaceOnUse" x="0" y="0" width="100%" height="100%">
            <path ref={maskPathRef} d={d} pathLength={1} fill="none" stroke="#fff" strokeWidth="8" strokeLinecap="round" style={{ strokeDasharray: 1, strokeDashoffset: 1 }} />
          </mask>
        </defs>
        <circle cx={sx} cy={sy} r="9" fill="rgba(255,255,255,0.12)" />
        <circle cx={sx} cy={sy} r="4" fill="var(--text-primary)" />
        <path
          d={d}
          fill="none"
          stroke="var(--text-primary)"
          strokeWidth="2.5"
          strokeLinecap="round"
          strokeDasharray="0.1 10"
          mask="url(#ewb-drag-demo-reveal)"
          style={{ opacity: 0.75 }}
        />
      </svg>
      <div
        ref={ringRef}
        className="pointer-events-none absolute rounded-[22px]"
        style={{
          left: composer.left - 4,
          top: composer.top - 4,
          width: composer.width + 8,
          height: composer.height + 8,
          opacity: 0,
          border: '1px solid rgba(255,255,255,0.4)',
        }}
      />
      <div
        ref={chipRef}
        className="pointer-events-none absolute flex items-center gap-2 rounded-[12px] px-[12px] text-[13px] font-medium"
        style={{
          left: 0,
          top: 0,
          height: 38,
          boxShadow: '0 8px 24px rgba(0,0,0,0.35)',
          maxWidth: 230,
          background: 'var(--row-active)',
          color: 'var(--text-body)',
          border: '1px solid var(--border-composer)',
          opacity: 0,
          offsetPath: `path("${d}")`,
          offsetRotate: '0deg',
          offsetAnchor: '14px 50%',
        }}
      >
        <MessageSquare size={14} className="shrink-0" style={{ color: 'var(--icon-muted)' }} />
        <span className="overflow-hidden whitespace-nowrap text-clip">{demo.title}</span>
      </div>
      <div
        ref={captionRef}
        className="pointer-events-none absolute rounded-[16px] px-5 py-4 text-center"
        style={{
          left: capLeft + capW / 2,
          top: capTop,
          opacity: 0,
          transform: 'translate(-50%, 8px)',
          width: capW,
          background: 'rgba(255,255,255,0.06)',
          border: '1px solid rgba(255,255,255,0.12)',
          boxShadow: '0 12px 32px rgba(0,0,0,0.3)',
        }}
      >
        <div className="text-[15px] font-semibold" style={{ color: 'var(--text-primary)' }}>{t('shell.chat.dragChatHint')}</div>
        <div className="mt-1 text-[12.5px] leading-[1.45]" style={{ color: 'var(--text-body)' }}>{t('shell.chat.dragChatHintSub')}</div>
        <div className="mt-3 text-[11px]" style={{ color: 'var(--icon-muted)' }}>{t('shell.chat.dragChatHintSkip')}</div>
      </div>
    </div>
  );
}
