import * as React from 'react';
import type { CSSProperties } from 'react';
import { Type } from 'lucide-react';
import { cn } from '../../../utils/cn';
import { useT } from '../../../i18n/react';
import { colorByRole, familyNames, fontStack, primaryFamily, type DesignSystem } from '../../../utils/designSystem/designSystem';
import { luminance, parseColor } from '../../../utils/designSystem/color';
import { familyWeights, scaleMeta, scaleRatio } from '../../../utils/designSystem/typeScale';
import { Divider, EmptyPage, Label, PageHeader, type PageProps } from './shared';

/** The role as the scale labels it: h1 to H1, body to Body. */
export function roleLabel(role: string): string {
  return /^h[1-6]$/i.test(role) ? role.toUpperCase() : role.charAt(0).toUpperCase() + role.slice(1);
}

/**
 * The brand's lighter colour (its background on a light brand, its text colour
 * on a dark one), so the samples read on the dark panel whichever the brand is.
 * Null when the brand has neither, and the samples use the panel's own greys.
 */
export function lightBrandColor(kit: DesignSystem): string | null {
  const candidates = [colorByRole(kit, 'background'), colorByRole(kit, 'text')]
    .map((c) => (c ? { color: c.color, rgb: parseColor(c.color) } : null))
    .filter((c): c is { color: string; rgb: NonNullable<ReturnType<typeof parseColor>> } => !!c && !!c.rgb);
  if (!candidates.length) return null;
  return candidates.sort((a, b) => luminance(b.rgb) - luminance(a.rgb))[0].color;
}

/** The sample's colour on the dark panel, fading down the scale as the design draws it:
 *  H1 to H3 and the button in the brand's light colour, H4 and H5 in its surface tone
 *  (a softer shade of the same light), H6 and the body sizes at about 80%, and the
 *  small print and caption in the panel's own grey. */
function sampleColor(role: string, light: string | null, surface: string | null): string {
  const base = light ?? 'var(--G3-DM)';
  if (/^h[1-3]$/.test(role) || role === 'button') return base;
  if (/^h[45]$/.test(role)) return surface ?? `color-mix(in srgb, ${base} 90%, transparent)`;
  if (role === 'h6' || /^body([\s_-]*(l|large))?$/.test(role)) return `color-mix(in srgb, ${base} 80%, transparent)`;
  return 'var(--G2-DM)';
}

/** The samples are drawn at about two thirds of their real size, as in the design, so
 *  a 42px heading does not swamp the panel: size and line height scale together, and
 *  the line never gets tighter than 1.3 times the drawn size. */
export const SAMPLE_SCALE = 0.65;
export function sampleSize(fontSize: string): string | undefined {
  return fontSize ? `min(calc(${fontSize} * ${SAMPLE_SCALE}), 44px)` : undefined;
}
export function sampleLineHeight(fontSize: string, lineHeight: string): string | number {
  const lh = lineHeight.trim();
  if (!fontSize) return lh || 1.3;
  if (!lh || /^\d*\.?\d+$/.test(lh)) return lh ? parseFloat(lh) : 1.3;
  return `max(calc(${lh} * ${SAMPLE_SCALE}), calc(${fontSize} * ${SAMPLE_SCALE} * 1.3))`;
}

/** The roles the design shows without the "size / line" figure beside them. */
const NO_META_ROLES = new Set(['h6', 'caption', 'button']);

/** True while the app is in light mode (html[data-theme=light]); follows live changes. */
function useIsLightTheme(): boolean {
  const read = () => typeof document !== 'undefined' && document.documentElement.getAttribute('data-theme') === 'light';
  const [light, setLight] = React.useState(read);
  React.useEffect(() => {
    if (typeof MutationObserver === 'undefined') return undefined;
    const mo = new MutationObserver(() => setLight(read()));
    mo.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
    setLight(read());
    return () => mo.disconnect();
  }, []);
  return light;
}

export function TypographyPage({ kit, ask }: PageProps) {
  const { t } = useT();
  /* The brand's light colour exists to read on the DARK panel. On the light
     panel it is near-white on white (the samples vanished), so light mode uses
     the theme's own text tokens instead. */
  const isLightTheme = useIsLightTheme();
  const light = isLightTheme ? null : lightBrandColor(kit);
  const surface = isLightTheme ? null : colorByRole(kit, 'surface')?.color ?? null;
  const headline = kit.site.tagline || kit.site.name;
  const ratio = React.useMemo(() => scaleRatio(kit.typography), [kit.typography]);

  const header = <PageHeader title={t('designSystem.type.title')} subtitle={familyNames(kit.fonts).length ? t('designSystem.type.subtitle', { count: familyNames(kit.fonts).length }) : t('designSystem.type.subtitleNone')} />;

  if (!kit.fonts.length && !kit.typography.length) {
    return (
      <EmptyPage header={header}
          icon={<Type size={28} />}
          title={t('designSystem.type.empty')}
          hint={t('designSystem.type.emptyHint')}
          action={{ label: t('designSystem.type.emptyAction'), onClick: () => ask(t('designSystem.type.emptyPrompt')) }}
        />
    );
  }

  const sampleFor = (role: string) => {
    if (/^h[1-6]$/.test(role)) return headline || t('designSystem.type.sample');
    if (role === 'button') return t('designSystem.ui.primaryAction');
    return t('designSystem.type.sample');
  };

  return (
    <>
      {header}
      <div className="h-px bg-[var(--sidebar-border)] mb-[14px]" />

      {kit.fonts.length > 0 && (
        <>
          <Label strong gap={13} aside={t('designSystem.type.familyCount', { count: familyNames(kit.fonts).length })}>{t('designSystem.type.families')}</Label>
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-[14px]">
            {kit.fonts.map((f, fi) => {
              const weights = familyWeights(kit, f.family);
              return (
                <div key={f.slug + f.family} className="h-[76px] flex items-center gap-3 px-3 rounded-[10px] border border-[var(--sidebar-border)] bg-[var(--bg-elevated)] min-w-0">
                  <span
                    className={cn('w-[52px] h-[52px] shrink-0 rounded-lg flex items-center justify-center text-[22px]', fi === 0 ? 'font-bold' : 'font-semibold')}
                    style={{ fontFamily: fontStack(f.family), background: 'var(--bk-bg, var(--row-active))', color: 'var(--bk-text, var(--G3-DM))' }}
                    aria-hidden="true"
                  >
                    {'Aa'}
                  </span>
                  <span className="min-w-0">
                    <span className="block text-[11.5px] font-medium leading-[15px] text-[var(--G3-DM)] truncate">{primaryFamily(f.family) || f.name}</span>
                    <span className="block text-[9px] leading-3 text-[var(--G1-DM)] truncate">{f.note || f.name}</span>
                    {weights && <span className="bk-mono block mt-[2px] text-[7.5px] leading-[10px] text-[var(--G0-DM)] truncate">{weights}</span>}
                  </span>
                </div>
              );
            })}
          </div>
          <Divider />
        </>
      )}

      <Label
        strong
        gap={13}
        aside={kit.typography.length
          ? [t('designSystem.type.styleCount', { count: kit.typography.length }), ratio ? t('designSystem.type.ratio', { ratio }) : ''].filter(Boolean).join(' · ')
          : undefined}
      >
        {t('designSystem.type.scale')}
      </Label>
      {kit.typography.length === 0 ? (
        <p className="text-[10px] text-[var(--G1-DM)]">{t('designSystem.type.noScale')}</p>
      ) : (
        <ul className="flex flex-col m-0 p-0">
          {kit.typography.map((s, i) => (
            <li key={s.role} className={cn(i > 0 && 'border-t border-[var(--sidebar-border)]')} style={{ margin: 0, padding: '13px 0' }}>
              <div className="flex items-center gap-0 min-w-0">
                <span className="bk-mono w-[58px] shrink-0 text-[8px] text-[var(--G1-DM)]">{roleLabel(s.role)}</span>
                <span
                  className="flex-1 min-w-0 truncate"
                  style={{
                    fontFamily: fontStack(s.fontFamily),
                    fontSize: sampleSize(s.fontSize),
                    fontWeight: s.fontWeight || undefined,
                    lineHeight: sampleLineHeight(s.fontSize, s.lineHeight),
                    letterSpacing: s.letterSpacing || undefined,
                    textTransform: (s.textTransform || undefined) as CSSProperties['textTransform'],
                    color: sampleColor(s.role, light, surface),
                  }}
                >
                  {sampleFor(s.role)}
                </span>
                {!NO_META_ROLES.has(s.role) && <span className="bk-mono shrink-0 ps-3 text-[7.5px] text-[var(--G0-DM)]">{scaleMeta(s)}</span>}
              </div>
            </li>
          ))}
        </ul>
      )}
    </>
  );
}
