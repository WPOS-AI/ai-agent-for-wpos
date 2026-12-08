import * as React from 'react';
import { Sparkles } from 'lucide-react';
import { useT } from '../../../i18n/react';
import { ensureSiteMediaLoaded, useSiteMedia } from '../../../hooks/useSiteMedia';
import { cn } from '../../../utils/cn';
import { BrandImage, Divider, EmptyPage, GuideTag, Label, Note, PageHeader, type PageProps } from './shared';

/** How a misuse in brand-kit.md is shown on the real logo; a rule that names none stays text. */
export function misuseTransform(rule: string): { filter?: string; transform?: string } | null {
  const r = rule.toLowerCase();
  if (/stretch|squash|distort|skew/.test(r)) return { transform: 'scaleX(1.5)' };
  if (/rotat|tilt/.test(r)) return { transform: 'rotate(-12deg)' };
  if (/recolo|colou?r|hue/.test(r)) return { filter: 'sepia(1) saturate(6) hue-rotate(-18deg) brightness(1.15)' };
  if (/shadow|effect|glow|outline/.test(r)) return { filter: 'drop-shadow(3px 3px 2px rgba(0,0,0,.6))' };
  return null;
}

/** The file types the variations come in, from their extensions: `SVG + PNG`. */
export function logoFormats(srcs: string[]): string {
  const seen = new Set<string>();
  for (const src of srcs) {
    const ext = /\.([a-z0-9]{2,5})(?:[?#]|$)/i.exec(src)?.[1];
    if (ext) seen.add(ext.toUpperCase());
  }
  return [...seen].join(' + ');
}

/** "120px | below this, use the mark" into the size and the note after it. */
export function splitMinSize(rule: string): { size: string; note: string } {
  const m = /\s+(?:\||—|–|-)\s+/.exec(rule);
  return m ? { size: rule.slice(0, m.index).trim(), note: rule.slice(m.index + m[0].length).trim() } : { size: rule.trim(), note: '' };
}

const TILE = 'rounded-[10px] flex items-center justify-center overflow-hidden';

export function LogoPage({ kit, ask }: PageProps) {
  const { t } = useT();
  const { media } = useSiteMedia();
  React.useEffect(() => { void ensureSiteMediaLoaded(); }, []);
  /* A guide path ("brand/logo.svg") may not be where the file lives: the same
     file is usually in the media library, found by its name. */
  const mediaUrl = (src: string) => {
    const raw = src.split(/[?#]/)[0].split('/').pop() ?? '';
    let name = raw;
    try { name = decodeURIComponent(raw); } catch { /* a malformed escape: match on the raw name */ }
    name = name.toLowerCase();
    return name ? media.find((m) => m.filename.toLowerCase() === name)?.url ?? null : null;
  };
  const { variations, clearSpace, minSize, incorrect } = kit.logo;
  const primary = variations[0];
  const min = minSize ? splitMinSize(minSize) : null;
  const minPx = min ? parseFloat(min.size.replace(/[^\d.]/g, '')) : NaN;
  const formats = logoFormats(variations.map((v) => v.src));
  const shown = incorrect.map((rule) => ({ rule, style: primary ? misuseTransform(rule) : null }));
  const drawn = shown.filter((s) => s.style);
  const written = shown.filter((s) => !s.style);

  const header = <PageHeader title={t('designSystem.logo.title')} subtitle={kit.site.name ? t('designSystem.logo.subtitle', { name: kit.site.name }) : t('designSystem.logo.subtitleNoName')} />;

  if (!variations.length && !kit.site.icon) {
    return (
      <EmptyPage header={header}
          icon={<Sparkles size={28} />}
          title={t('designSystem.logo.empty')}
          hint={t('designSystem.logo.emptyHint')}
          action={{ label: t('designSystem.logo.emptyAction'), onClick: () => ask(t('designSystem.logo.emptyPrompt')) }}
        />
    );
  }

  const surfaceOf = (surface: string | null | undefined) => ({ background: surface ?? 'var(--bg-elevated)', border: surface ? undefined : '1px solid var(--sidebar-border)' });

  return (
    <>
      {header}
      <div className="h-px bg-[var(--sidebar-border)] mb-[14px]" />

      {variations.length > 0 && (
        <section>
          <Label strong gap={13} aside={<>{kit.logo.source === 'guide' && <><GuideTag /> · </>}{[t('designSystem.logo.versionCount', { count: variations.length }), formats].filter(Boolean).join(' · ')}</>}>
            {t('designSystem.logo.variations')}
          </Label>
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-x-[14px] gap-y-[13px]">
            {variations.map((v) => (
              <figure key={v.id} className="m-0 min-w-0">
                <div className={cn(TILE, 'h-[106px] p-4')} style={surfaceOf(v.surface)}>
                  <BrandImage
                    src={v.src}
                    fallbackSrc={mediaUrl(v.src)}
                    alt={v.label ?? kit.site.name}
                    className="max-h-8 max-w-[70%] object-contain"
                    fallback={<span className="bk-mono text-[8px] leading-[10px] text-center text-[var(--G1-DM)]">{t('designSystem.logo.missing')}</span>}
                  />
                </div>
                <figcaption><Note>{[v.label ?? t('designSystem.logo.siteLogo'), v.note].filter(Boolean).join(' · ')}</Note></figcaption>
              </figure>
            ))}
          </div>
        </section>
      )}

      {primary && (clearSpace || min) && (
        <>
          <Divider />
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-x-[14px] gap-y-[14px]">
            {clearSpace && (
              <section>
                <Label gap={6} aside={<GuideTag />}>{t('designSystem.logo.clearSpace')}</Label>
                <div className={cn(TILE, 'h-[84px]')} style={surfaceOf(primary.surface)}>
                  <span className="inline-flex px-[18px] py-[10px] rounded-[6px]" style={{ border: '1px dashed var(--bk-accent, var(--G1-DM))' }}>
                    <BrandImage src={primary.src} fallbackSrc={mediaUrl(primary.src)} className="h-[19px] max-w-[110px] object-contain" />
                  </span>
                </div>
                <Note>{clearSpace}</Note>
              </section>
            )}
            {min && (
              <section>
                <Label gap={6} aside={<GuideTag />}>{t('designSystem.logo.minSize')}</Label>
                <div className={cn(TILE, 'h-[84px] flex-col gap-[4px]')} style={surfaceOf(primary.surface)}>
                  <BrandImage
                    src={primary.src}
                    alt=""
                    className="object-contain"
                    style={{ width: !isNaN(minPx) && minPx > 0 ? Math.min(minPx / 2, 120) : undefined, maxHeight: 14 }}
                  />
                  <span className="bk-mono text-[7.5px] leading-[10px]" style={{ color: 'var(--bk-muted, var(--G1-DM))' }}>{t('designSystem.logo.minWidth', { size: min.size.replace(/(\d)\s*(px)$/i, '$1 $2') })}</span>
                </div>
                {min.note && <Note>{min.note}</Note>}
              </section>
            )}
          </div>
        </>
      )}

      {(kit.site.icon || drawn.length > 0 || written.length > 0) && (
        <>
          <Divider />
          <div className={cn('grid grid-cols-1 gap-x-[14px] gap-y-[14px]', kit.site.icon && 'sm:grid-cols-[154px_minmax(0,1fr)]')}>
            {kit.site.icon && (
              <section>
                <Label gap={6}>{t('designSystem.logo.favicon')}</Label>
                <div className={cn(TILE, 'h-16 gap-3 bg-[var(--bg-elevated)] border border-[var(--sidebar-border)]')}>
                  <BrandImage src={kit.site.icon} alt={t('designSystem.logo.faviconAlt')} className="w-[30px] h-[30px] rounded-[7px] object-contain" />
                  <BrandImage src={kit.site.icon} className="w-4 h-4 rounded-[4px] object-contain" fallback={null} />
                </div>
                <Note>{kit.logo.favicon ?? t('designSystem.logo.faviconSizes')}</Note>
              </section>
            )}
            {(drawn.length > 0 || written.length > 0) && (
              <section className="min-w-0">
                <Label gap={6} aside={<GuideTag />}>{t('designSystem.logo.incorrect')}</Label>
                {drawn.length > 0 && (
                  <ul className="grid grid-cols-2 sm:grid-cols-4 gap-[10px]">
                    {drawn.map(({ rule, style }) => (
                      <li key={rule} className="m-0 min-w-0">
                        <div className={cn(TILE, 'h-16 rounded-lg')} style={surfaceOf(primary?.surface)}>
                          <BrandImage src={primary!.src} className="h-[14px] max-w-[80%] object-contain" style={style ?? undefined} />
                        </div>
                        <Note center small>{rule}</Note>
                      </li>
                    ))}
                  </ul>
                )}
                {written.length > 0 && (
                  <ul className={cn('flex flex-col gap-1', drawn.length > 0 && 'mt-2')}>
                    {written.map(({ rule }) => (
                      <li key={rule} className="m-0 bk-mono text-[7.5px] leading-[10px] text-[var(--G0-DM)]">{rule}</li>
                    ))}
                  </ul>
                )}
              </section>
            )}
          </div>
        </>
      )}
    </>
  );
}
