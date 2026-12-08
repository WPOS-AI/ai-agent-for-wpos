import * as React from 'react';
import {
  ArrowRight, Calendar, Camera, Check, Clock, Heart, House, Image as ImageIcon, LayoutGrid, Leaf, type LucideIcon, Mail, MapPin,
  Menu, Phone, Plus, Ruler, Search, Settings, Shapes, ShieldCheck, ShoppingBag, Sparkles, Star, User, X,
} from 'lucide-react';
import { useT } from '../../../i18n/react';
import { lengthToPx, type KitLength } from '../../../utils/designSystem/designSystem';
import { cn } from '../../../utils/cn';
import { BrandImage, Divider, EmptyPage, GuideTag, Label, PageHeader, type PageProps } from './shared';

/* Glyphs for the icon names a brand-kit.md lists. An entry with its own image
   (`- Home: icons/home.svg`) uses that; a name this map does not know gets a
   neutral glyph, never a wrong one. */
const ICONS: Record<string, LucideIcon> = {
  home: House, house: House, call: Phone, phone: Phone, mail: Mail, email: Mail, search: Search, check: Check, done: Check,
  visit: MapPin, location: MapPin, map: MapPin, pin: MapPin, book: Calendar, calendar: Calendar, booking: Calendar,
  garden: Leaf, leaf: Leaf, more: ArrowRight, arrow: ArrowRight, next: ArrowRight, care: Heart, heart: Heart,
  plans: LayoutGrid, grid: LayoutGrid, layout: LayoutGrid, reviews: Sparkles, sparkles: Sparkles, star: Star, rating: Star,
  user: User, account: User, settings: Settings, menu: Menu, close: X, plus: Plus, add: Plus, clock: Clock, time: Clock,
  camera: Camera, photo: ImageIcon, image: ImageIcon, cart: ShoppingBag, bag: ShoppingBag, shop: ShoppingBag, shield: ShieldCheck, secure: ShieldCheck,
};

export function iconFor(name: string): LucideIcon {
  return ICONS[name.trim().toLowerCase().replace(/[\s_]+/g, '-')] ?? ICONS[name.trim().toLowerCase().split(/[\s_-]+/)[0]] ?? Shapes;
}

/** `r8`, or `pill` for a pill-sized step: how a radius swatch is captioned. */
export function radiusTag(radius: KitLength, pill: string): string {
  if (radius.px !== null && radius.px >= 100) return pill;
  return radius.px !== null ? `r${Math.round(radius.px)}` : radius.size;
}

/** A spacing value as the scale prints it: whole pixels when measurable; for `clamp()` and the like, the step's own name or slug (the full value stays in the tooltip). */
export function stepLabel(step: KitLength): string {
  if (step.px !== null) return String(Math.round(step.px));
  return step.slug || step.name || step.size;
}

/** The size a bar is drawn at: the step's pixels, or for `clamp(min, fluid, max)` its largest value. */
export function barPx(step: KitLength): number | null {
  if (step.px !== null) return step.px;
  const m = /^clamp\(\s*[^,]+,\s*[^,]+,\s*([^)]+)\)$/i.exec(step.size.trim());
  return m ? lengthToPx(m[1].trim()) : null;
}

/** The pixel size of a layout length ("1200px", "75rem"), or null. */
export const layoutPx = (value: string): number | null => (value ? lengthToPx(value) : null);

/** The step the scale is built on ("base 8"): the largest of 8, 4, 6, 5, 10 and 2 that at least three quarters of the steps are
 *  multiples of (a half step such as 4 or 12 does not break an 8 base). Null with fewer than three measurable steps, or when none
 *  fits: a base is only shown when it can be measured. */
export function spacingBase(steps: KitLength[]): number | null {
  const px = steps.map(barPx).filter((n): n is number => n !== null && n > 0).map(Math.round);
  if (px.length < 3) return null;
  return [8, 4, 6, 5, 10, 2].find((b) => px.filter((n) => n % b === 0).length / px.length >= 0.75) ?? null;
}

/** The stroke the icon set is drawn with, in px. */
export const ICON_STROKE = 1.5;

const SCALE = 3.4; // px of bar per px of spacing, as the design draws it

export function SpacingIconsPage({ kit, ask }: PageProps) {
  const { t } = useT();
  const { spacing, radius, layout, icons } = kit;
  const contentPx = layout ? layoutPx(layout.contentSize) : null;
  const widePx = layout ? layoutPx(layout.wideSize) : null;
  const gutter = layout?.gap ? layoutPx(layout.gap) : null;
  const base = spacingBase(spacing);
  const header = <PageHeader title={t('designSystem.spacing.title')} subtitle={t('designSystem.spacing.subtitle')} />;

  if (!spacing.length && !radius.length && !layout && !icons.length) {
    return (
      <EmptyPage header={header}
          icon={<Ruler size={28} />}
          title={t('designSystem.spacing.empty')}
          hint={t('designSystem.spacing.emptyHint')}
          action={{ label: t('designSystem.spacing.emptyAction'), onClick: () => ask(t('designSystem.spacing.emptyPrompt')) }}
        />
    );
  }

  const layoutNote = layout
    ? [
        layout.columns ? t('designSystem.spacing.columns', { count: layout.columns }) : '',
        contentPx !== null ? `${Math.round(contentPx)} px` : layout.contentSize,
        layout.gap ? t('designSystem.spacing.gutters', { size: gutter !== null ? `${Math.round(gutter)} px` : layout.gap }) : '',
      ].filter(Boolean).join(' · ')
    : '';

  const sections: React.ReactNode[] = [];

  if (spacing.length > 0) {
    sections.push(
      <section key="scale">
        <Label strong gap={13} aside={[t('designSystem.spacing.stepCount', { count: spacing.length }), base !== null ? t('designSystem.spacing.base', { base }) : ''].filter(Boolean).join(' · ')}>{t('designSystem.spacing.scale')}</Label>
        <ul className="flex flex-col gap-[13px] m-0 p-0">
          {spacing.map((step) => (
            <li key={step.slug + step.size} className="m-0 flex items-center h-3 min-w-0" title={step.size}>
              <span className="bk-mono w-[34px] shrink-0 text-[9px] leading-[12px] text-[var(--G2-DM)] whitespace-nowrap truncate">{stepLabel(step)}</span>
              {barPx(step) !== null && (
                <span
                  className="h-[9px] rounded-[3px] shrink-0 border border-[var(--border-input)] bg-[var(--B7-DM)]"
                  style={{ width: Math.max(2, (barPx(step) as number) * SCALE), maxWidth: '60%' }}
                  aria-hidden="true"
                />
              )}
              {step.name && <span className="ms-[10px] text-[9px] leading-[12px] text-[var(--G0-DM)] whitespace-nowrap truncate">{step.name}</span>}
            </li>
          ))}
        </ul>
      </section>,
    );
  }

  if (radius.length > 0 || layout) {
    sections.push(
      <div key="shape" className="grid grid-cols-1 sm:grid-cols-[auto_minmax(0,315px)] gap-x-[16px] gap-y-[14px]">
        {radius.length > 0 && (
          <section>
            <Label bright>{t('designSystem.spacing.radius')}</Label>
            <div className="flex flex-wrap gap-[12px]">
              {radius.slice(0, 4).map((r) => (
                <div key={r.slug + r.size} className="flex flex-col items-center gap-[5px]">
                  <span className="block w-[38px] h-[38px]" style={{ borderRadius: r.size, background: 'var(--bk-bg, var(--row-active))' }} aria-hidden="true" />
                  <span className="bk-mono text-[7px] leading-[9px] text-[var(--G0-DM)] whitespace-nowrap">{`${radiusTag(r, t('designSystem.spacing.pill'))} · ${r.name.toLowerCase()}`}</span>
                </div>
              ))}
            </div>
          </section>
        )}
        {layout && (
          <section className="min-w-0">
            <Label bright>{t('designSystem.spacing.layout')}</Label>
            <div className="h-[54px] rounded-[10px] border border-[var(--sidebar-border)] bg-[var(--bg-elevated)] px-[10px] py-2 flex items-stretch gap-[5px]" aria-hidden="true">
              {layout.columns
                ? Array.from({ length: layout.columns }).map((_, i) => (
                    <span key={i} className="flex-1 rounded-[2px]" style={{ background: 'var(--bk-primary, var(--G1-DM))' }} />
                  ))
                : (
                    <span className="flex-1 flex items-stretch">
                      <span
                        className="rounded-[2px]"
                        style={{
                          background: 'var(--bk-primary, var(--G1-DM))',
                          width: contentPx !== null && widePx !== null && widePx > 0 ? `${Math.min(100, (contentPx / widePx) * 100)}%` : '70%',
                        }}
                      />
                    </span>
                  )}
            </div>
            {layoutNote && <span className="bk-mono block mt-[7px] text-[7px] leading-[9px] text-[var(--G0-DM)] truncate">{layoutNote}</span>}
          </section>
        )}
      </div>,
    );
  }

  sections.push(
    <section key="icons">
      <Label strong gap={13} aside={icons.length ? <><GuideTag /> · <span>{[t('designSystem.spacing.iconCount', { count: icons.length }), t('designSystem.spacing.iconStroke', { width: ICON_STROKE })].join(' · ')}</span></> : undefined}>{t('designSystem.spacing.icons')}</Label>
      {icons.length === 0 ? (
        <p className="text-[10px] text-[var(--G1-DM)]">{t('designSystem.spacing.noIcons')}</p>
      ) : (
        <ul className="grid grid-cols-[repeat(auto-fill,56px)] gap-x-3 gap-y-[13px] m-0 p-0 max-w-[396px]">
          {icons.map((icon) => {
            const Glyph = iconFor(icon.name);
            return (
              <li key={icon.name} className="m-0 flex flex-col items-center gap-[5px] min-w-0">
                <span
                  className={cn('w-[38px] h-[38px] rounded-[10px] flex items-center justify-center overflow-hidden')}
                  style={{ background: 'var(--bk-bg, var(--row-active))', color: 'var(--bk-primary, var(--G2-DM))' }}
                >
                  {icon.src
                    ? <BrandImage src={icon.src} alt={icon.name} className="w-[15px] h-[15px] object-contain" fallback={<Glyph size={15} strokeWidth={ICON_STROKE} aria-hidden="true" />} />
                    : <Glyph size={15} strokeWidth={ICON_STROKE} aria-hidden="true" />}
                </span>
                <span className="text-[7.5px] leading-[11px] text-[var(--G1-DM)] max-w-full truncate" style={{ fontFamily: 'var(--bk-font-body, inherit)' }}>{icon.name}</span>
              </li>
            );
          })}
        </ul>
      )}
    </section>,
  );

  return (
    <>
      {header}
      <div className="h-px bg-[var(--sidebar-border)] mb-[14px]" />
      {sections.map((node, i) => (
        <React.Fragment key={i}>
          {i > 0 && <Divider />}
          {node}
        </React.Fragment>
      ))}
    </>
  );
}
