import * as React from 'react';
import { ImageOff } from 'lucide-react';
import { cn } from '../../../utils/cn';
import { useT } from '../../../i18n/react';
import { agoKey, type ChangeEntry } from '../../../utils/designSystem/changeLog';
import { colorByRole, type DesignSystem } from '../../../utils/designSystem/designSystem';
import { contrastRatio, luminance, mix, parseColor, readableOn, shade, tint } from '../../../utils/designSystem/color';
import { fontStack } from '../../../utils/designSystem/designSystem';

/* Small pieces every Design System page is made of. */

export type PageId = 'overview' | 'logo' | 'colors' | 'typography' | 'ui' | 'spacing' | 'moodboard';

/** What a page can ask of the shell. */
export interface PageProps {
  kit: DesignSystem;
  /** Open a page. */
  go: (page: PageId) => void;
  /** Put text in the Ask agent bar and focus it. */
  ask: (text: string) => void;
  /** The panel is narrow (its own width, not the window's): lay pages out in fewer columns. */
  compact?: boolean;
  /** What changed in the live design since the panel last saw it, newest first (never guide content). */
  history?: ChangeEntry[];
  /** The current time, for "2h ago" labels. */
  now?: number;
}

const family = (value: string) => (value.split(',')[0] ?? '').replace(/^['"\s]+|['"\s]+$/g, '');

/** A change as one sentence in the design's voice: "Primary color switched to #D4AF37", "Heading font switched to Lato". */
export function changeText(t: (key: string, params?: Record<string, string | number>) => string, e: ChangeEntry): string {
  const shown = (v?: string) => (e.group === 'font' ? family(v ?? '') : v ?? '');
  const group = e.group === 'color' || e.group === 'font' ? e.group : 'other';
  return t(`designSystem.change.${group}.${e.kind}`, { label: e.label, from: shown(e.from), to: shown(e.to) });
}

/** What it was and what it became, for the row's tooltip. */
export function changeDetail(e: ChangeEntry): string {
  if (e.kind === 'changed') return `${e.from ?? ''} → ${e.to ?? ''}`;
  return e.kind === 'added' ? e.to ?? '' : e.from ?? '';
}

/** "2h ago" in the compact form of the design. */
export function agoText(t: (key: string, params?: Record<string, string | number>) => string, at: number, now: number): string {
  const { key, n } = agoKey(at, now);
  return t(`designSystem.ago.${key}`, { n });
}

export function PageHeader({ title, subtitle }: { title: string; subtitle?: string }) {
  return (
    <header className="mb-[14px] pt-[2px]">
      {/* role=heading, not <h2>: the host page resets h1-h6 size and colour with id specificity */}
      <div role="heading" aria-level={2} className="text-[15.5px] font-semibold leading-5 text-[var(--G3-DM)]">{title}</div>
      {subtitle && <div className="mt-[3px] text-[11px] leading-[14px] text-[var(--G1-DM)]">{subtitle}</div>}
    </header>
  );
}

export function SectionLabel({ children, aside }: { children: React.ReactNode; aside?: React.ReactNode }) {
  return (
    <div className="flex items-baseline justify-between gap-3 mb-2 mt-5 first:mt-0">
      <div role="heading" aria-level={3} className="bk-mono text-[8px] uppercase tracking-[0.1em] text-[var(--G0-DM)]">{children}</div>
      {aside != null && <span className="bk-mono text-[8px] text-[var(--G0-DM)] truncate">{aside}</span>}
    </div>
  );
}

/** A section title in the design's small caps; `strong` is the page-level one (Variations, Tokens). */
/* `bright` is the sub-title one step lighter and larger than the default (9.5px, the panel's light grey) that
   the Spacing & icons page uses for Corner radius and Layout grid. */
export function Label({ children, strong, bright, aside, gap }: { children: React.ReactNode; strong?: boolean; bright?: boolean; aside?: React.ReactNode; gap?: number }) {
  return (
    <div className={cn('flex items-baseline justify-between gap-3', gap === undefined && 'mb-[7px]')} style={gap === undefined ? undefined : { marginBottom: gap }}>
      <div
        role="heading"
        aria-level={3}
        className={cn('uppercase font-semibold', strong ? 'text-[10.5px] tracking-[0.08em] text-[var(--G2-DM)]' : bright ? 'text-[9.5px] tracking-[0.1em] text-[var(--G2-DM)]' : 'text-[9px] tracking-[0.1em] text-[var(--G1-DM)]')}
      >
        {children}
      </div>
      {aside != null && <span className="bk-mono text-[8px] text-[var(--G0-DM)] truncate">{aside}</span>}
    </div>
  );
}

/** A caption under a tile. */
export function Note({ children, center, small }: { children: React.ReactNode; center?: boolean; small?: boolean }) {
  return <span className={cn('bk-mono block mt-[6px] text-[var(--G0-DM)] truncate', small ? 'text-[7px] leading-[9px]' : 'text-[7.5px] leading-[10px]', center && 'text-center')}>{children}</span>;
}

/** The hairline between a page's sections. */
export function Divider() {
  return <div className="h-px bg-[var(--sidebar-border)] my-[14px]" />;
}

/** The small mark on content that comes from the workspace guide (brand-kit.md), never from the live site. */
export function GuideTag({ children }: { children?: React.ReactNode }) {
  const { t } = useT();
  return <span className="bk-mono text-[8px] text-[var(--G0-DM)] whitespace-nowrap">{children ?? t('designSystem.fromGuide')}</span>;
}

export function Caption({ children, className }: { children: React.ReactNode; className?: string }) {
  return <span className={cn('bk-mono block text-[8px] text-[var(--G0-DM)]', className)}>{children}</span>;
}

/**
 * An image from the brand (a logo file, an icon, the site icon) that may not
 * load: the file can be missing from the workspace or the link dead. On a load
 * error it shows `fallback` (a small broken-image mark by default) instead of
 * the browser's broken-image glyph, and tries again when `src` changes.
 */
export function BrandImage({ src, alt = '', className, style, fallback, fallbackSrc }: {
  src: string;
  /** Tried once when `src` fails (e.g. the same file by name in the media library). */
  fallbackSrc?: string | null;
  alt?: string;
  className?: string;
  style?: React.CSSProperties;
  fallback?: React.ReactNode;
}) {
  const [failed, setFailed] = React.useState(false);
  const [retried, setRetried] = React.useState(false);
  React.useEffect(() => { setFailed(false); setRetried(false); }, [src]);
  if (failed) return <>{fallback === undefined ? <ImageOff size={14} className="text-[var(--G0-DM)]" aria-hidden="true" /> : fallback}</>;
  const useFallback = retried && Boolean(fallbackSrc);
  return <img src={useFallback ? (fallbackSrc as string) : src} alt={alt} className={className} style={style} loading="lazy" onError={() => (!retried && fallbackSrc ? setRetried(true) : setFailed(true))} />;
}

export interface EmptyStateProps {
  icon?: React.ReactNode;
  title: string;
  hint?: string;
  action?: { label: string; onClick: () => void };
  /** Centre in the whole content area, not just above the page. */
  fill?: boolean;
  /** Take the space left in a flex column and centre in it (see EmptyPage). */
  grow?: boolean;
}

export function EmptyState({ icon, title, hint, action, fill, grow }: EmptyStateProps) {
  return (
    <div className={cn('flex flex-col items-center justify-center px-4 text-center', fill ? 'h-full min-h-[280px]' : grow ? 'flex-1 min-h-[240px]' : 'py-10')} role="status">
      {icon && <div className="text-[var(--text-dim)] mb-3">{icon}</div>}
      <p className="text-[13px] text-[var(--text-muted)]">{title}</p>
      {hint && <p className="text-[12px] text-[var(--text-dim)] mt-1 max-w-[360px]">{hint}</p>}
      {action && (
        <button
          type="button"
          data-styled
          onClick={action.onClick}
          className="bk-surface mt-3 px-3 py-1.5 rounded-[6px] text-[12px] text-[var(--text-primary)] transition-colors"
        >
          {action.label}
        </button>
      )}
    </div>
  );
}

/**
 * A page with nothing to show: its header, then the empty state centred in the
 * space left below it (above the Ask agent bar), instead of hugging the top.
 * Only a page's empty branch uses this, so a populated page keeps its markup and
 * its spacing exactly as it was. `min-h-full` is the page area's height; the
 * empty state grows into what the header leaves.
 */
export function EmptyPage({ header, ...empty }: { header: React.ReactNode } & Omit<EmptyStateProps, 'fill' | 'grow'>) {
  return (
    <div className="flex flex-col min-h-full">
      {header}
      <EmptyState {...empty} grow />
    </div>
  );
}

/**
 * The brand's own colours and fonts as CSS variables, so a preview is drawn in
 * the site's look. A role the kit does not have is left unset and the preview
 * falls back to the panel's theme variables (`var(--bk-bg, var(--bg-surface))`),
 * never to a made-up brand value.
 */
export function brandVars(kit: DesignSystem): React.CSSProperties {
  const vars: Record<string, string> = {};
  const bg = colorByRole(kit, 'background');
  const surface = colorByRole(kit, 'surface');
  const text = colorByRole(kit, 'text');
  const accent = colorByRole(kit, 'accent');
  /* No named primary: the site's buttons are drawn in the ink colour, never in a guessed accent. */
  const primary = colorByRole(kit, 'primary') ?? text;
  const light = bg?.color ?? '#ffffff';
  const dark = text?.color ?? '#000000';
  if (primary) {
    vars['--bk-primary'] = primary.color;
    vars['--bk-primary-hover'] = shade(primary.color, 0.22) ?? primary.color;
    vars['--bk-on-primary'] = readableOn(primary.color, light, dark);
  }
  if (accent) {
    vars['--bk-accent'] = accent.color;
    vars['--bk-on-accent'] = readableOn(accent.color, light, dark);
  }
  if (bg) vars['--bk-bg'] = bg.color;

  // What the UI element specimens are drawn with, worked out from the palette:
  // a card colour (the live palette's, else the background lightened), muted text,
  // and the soft fills behind a success / error notice or a hovered outline.
  const cardNamed = kit.colors.find((c) => /card|linen/i.test(`${c.slug} ${c.name} ${c.roleLabel ?? ''}`));
  const card = cardNamed?.color ?? (bg ? tint(bg.color, 0.6) : null);
  if (card) vars['--bk-card'] = card;
  if (text && bg) {
    // Three steps of quiet text: labels (muted), disabled / off states (faint, the lightest) and body copy (body, the darkest).
    vars['--bk-muted'] = mix(text.color, bg.color, 0.45) ?? text.color;
    vars['--bk-faint'] = mix(text.color, bg.color, 0.55) ?? text.color;
    vars['--bk-body'] = mix(text.color, bg.color, 0.32) ?? text.color;
  }
  // The soft fills are the brand colour over WHITE on a light brand, as the design draws them (a light, clean tint; over
  // the warm off-white background they came out a muddy grey). On a DARK brand they stay over the dark background, so a
  // bright primary on a dark page is still bright text on a dark fill.
  const lightBrand = !bg || (parseColor(bg.color) ? luminance(parseColor(bg.color)!) > 0.4 : true);
  const base = lightBrand ? '#ffffff' : (bg?.color ?? '#ffffff');
  if (primary) {
    const soft = mix(base, primary.color, lightBrand ? 0.13 : 0.14) ?? base;
    vars['--bk-primary-soft'] = soft;
    // The primary as TEXT on its own soft fill (the success notice, outline buttons): itself when it reads, else
    // darkened (light fill) or lightened (dark fill) until it does. A yellow primary on its own tint is ~1.2:1 otherwise.
    vars['--bk-primary-text'] = legibleText(primary.color, soft, 4.5, 0);
  }
  if (accent) {
    const soft = mix(base, accent.color, lightBrand ? 0.2 : 0.14) ?? base;
    vars['--bk-accent-soft'] = soft;
    // 4.5 is body-text contrast, for the notice text. The text-on-a-card variable below only needs 4: that keeps the design's
    // own Clay (#b5643f, 4.3:1 on white) as it is, and a bright accent is still darkened until it reads.
    // 4.5 is body-text contrast, for the notice text. The text-on-a-card variable below needs only 4: that keeps the design's own
    // Clay (#b5643f, 4.3:1 on white) exactly as it is, while a bright accent is still darkened until it reads.
    vars['--bk-accent-ink'] = legibleText(accent.color, soft, 4.5, lightBrand ? 0.25 : 0);
    // As text on a card (a link, an error value): the accent itself when it already reads, else darkened until it does.
    vars['--bk-accent-text'] = legibleText(accent.color, base, 4, 0);
  }
  // The quiet fill behind chips, disabled buttons, field edges and the off toggle: the brand's surface colour when it
  // sits close to the background (the design's sand on cream), otherwise a faint tint of the text colour. A black or
  // dark "surface" on a light page made the chips black with unreadable text.
  if (bg && text) vars['--bk-soft'] = softFill(surface?.color ?? null, bg.color, text.color);
  // A hovered outline button warms toward the surface tone (sand); a brand with no surface falls back to a faint primary tint.
  if (bg && surface) vars['--bk-primary-hover-soft'] = mix(bg.color, surface.color, 0.5) ?? bg.color;
  else if (bg && primary) vars['--bk-primary-hover-soft'] = mix(bg.color, primary.color, 0.08) ?? bg.color;
  if (surface) vars['--bk-surface'] = surface.color;
  if (text) vars['--bk-text'] = text.color;

  const styleFor = (role: string) => kit.typography.find((s) => s.role === role);
  const heading = styleFor('h1')?.fontFamily || styleFor('h2')?.fontFamily || kit.fonts[0]?.family;
  const body = styleFor('body')?.fontFamily || kit.fonts[1]?.family || kit.fonts[0]?.family;
  if (heading) vars['--bk-font-heading'] = fontStack(heading);
  if (body) vars['--bk-font-body'] = fontStack(body);

  const radius = controlRadius(kit);
  if (radius) vars['--bk-radius'] = radius;
  return vars as React.CSSProperties;
}

/**
 * A brand colour as TEXT on `on` (a fill): the colour itself when it already reads (`min`:1), else darkened step by step on a
 * light fill or lightened on a dark one until it does. A yellow is a fine fill and an unreadable link. `from` starts the
 * darkening (or lightening) at that amount, so a caller can ask for at least a given shade, as the design's error ink does.
 */
export function legibleText(color: string, on: string, min = 4.5, from = 0): string {
  const onRgb = parseColor(on);
  const darken = !onRgb || luminance(onRgb) > 0.4;
  for (let amount = from; amount <= 0.85; amount += 0.05) {
    const text = amount === 0 ? color : darken ? shade(color, amount) : tint(color, amount);
    if (text && (contrastRatio(text, on) ?? 0) >= min) return text;
  }
  return darken ? (shade(color, 0.85) ?? color) : (tint(color, 0.85) ?? color);
}

/** The brand surface colour if it is a near neighbour of the background in lightness, else a faint text tint over the background. */
export function softFill(surface: string | null, bg: string, text: string): string {
  const s = surface ? parseColor(surface) : null;
  const b = parseColor(bg);
  if (s && b && Math.abs(luminance(s) - luminance(b)) <= 0.25) return surface as string;
  return mix(bg, text, 0.12) ?? bg;
}

/**
 * The radius the brand gives its controls: its `button` radius, else the middle
 * of its steps (pill-sized steps left out), so one outlier never decides it.
 */
export function controlRadius(kit: DesignSystem): string | null {
  const button = kit.radius.find((r) => r.slug === 'button');
  if (button) return button.size;
  const steps = kit.radius.filter((r) => r.px === null || r.px < 100);
  if (!steps.length) return null;
  const measurable = steps.filter((r) => r.px !== null).sort((a, b) => (a.px as number) - (b.px as number));
  return (measurable.length ? measurable[Math.floor(measurable.length / 2)] : steps[0]).size;
}

/** Tracks an element's width, for the layouts that depend on the panel's width rather than the window's. */
export function useElementWidth<T extends HTMLElement>(): [React.RefObject<T>, number] {
  const ref = React.useRef<T>(null);
  const [width, setWidth] = React.useState(0);
  React.useEffect(() => {
    const el = ref.current;
    if (!el) return;
    setWidth(el.getBoundingClientRect().width);
    if (typeof ResizeObserver === 'undefined') return;
    const ro = new ResizeObserver((entries) => {
      const w = entries[0]?.contentRect.width;
      if (typeof w === 'number') setWidth(w);
    });
    ro.observe(el);
    return () => ro.disconnect();
  }, []);
  return [ref, width];
}
