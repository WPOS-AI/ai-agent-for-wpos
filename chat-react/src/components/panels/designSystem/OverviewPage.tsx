import * as React from 'react';
import { ChevronRight, Palette, Pencil } from 'lucide-react';
import { useT } from '../../../i18n/react';
import { colorByRole, contrastHealth, contrastPairs, familyNames, fontStack } from '../../../utils/designSystem/designSystem';
import { cn } from '../../../utils/cn';
import { UI_PIECE_COUNT, hasUiPieces } from './UiElementsPage';
import { BrandImage, EmptyPage, GuideTag, PageHeader, agoText, changeDetail, changeText, type PageId, type PageProps } from './shared';

/* The Overview page. The interface is the app's neutral design; the brand shows
   only in what is about the brand: the logo chip, colour dots, type samples,
   the button and the banner (the --bk-* variables set on the panel root). */

const CARD = 'rounded-lg border border-[var(--sidebar-border)] bg-[var(--bg-elevated)]';

function Stat({ value, label }: { value: number; label: string }) {
  return (
    <div className={cn(CARD, 'h-[53px] px-3 pt-[10px] min-w-0')}>
      <div className="text-[16px] font-semibold leading-[21px] text-[var(--G3-DM)]">{value}</div>
      <div className="bk-mono text-[7px] leading-[9px] uppercase tracking-[0.1em] text-[var(--G0-DM)] truncate mt-[3px]">{label}</div>
    </div>
  );
}

function Row({ title, subtitle, page, go, children }: {
  title: string;
  subtitle: string;
  page: PageId;
  go: (page: PageId) => void;
  children?: React.ReactNode;
}) {
  return (
    <button
      type="button"
      data-styled
      onClick={() => go(page)}
      className="bk-surface w-full h-12 flex items-center gap-3 px-3 rounded-lg text-start"
    >
      <span className="min-w-0 flex-1">
        <span className="block text-[12px] font-medium leading-4 text-[var(--G3-DM)]">{title}</span>
        <span className="block text-[9.5px] leading-3 text-[var(--G1-DM)] truncate">{subtitle}</span>
      </span>
      <span className="flex items-center gap-2 shrink-0 bk-mono text-[8px] text-[var(--G0-DM)]">{children}</span>
      <ChevronRight size={9} className="shrink-0 text-[var(--G0-DM)] rtl:rotate-180" aria-hidden="true" />
    </button>
  );
}

export function OverviewPage({ kit, go, ask, history = [], now = Date.now() }: PageProps) {
  const { t } = useT();
  const pairs = React.useMemo(() => contrastPairs(kit), [kit]);
  const health = contrastHealth(pairs);
  const primaryLogo = kit.logo.variations[0];
  const primary = colorByRole(kit, 'primary');
  const background = colorByRole(kit, 'background');
  const liveChanges = history.slice(0, 3);
  /* The "Last change" line is the newest change the panel saw in the live design,
     else the guide's own change log (whose wording and time are the guide's). */
  const lastChange = liveChanges[0]
    ? { text: changeText(t, liveChanges[0]), when: agoText(t, liveChanges[0].at, now) }
    : kit.changes[0];
  const families = familyNames(kit.fonts);
  const subtitle = kit.site.name ? t('designSystem.overview.subtitle', { name: kit.site.name }) : t('designSystem.overview.subtitleNoName');
  const showBanner = kit.colors.length > 0 || kit.fonts.length > 0;

  // The relative widths of the first spacing steps, as the design's three bars.
  const bars = React.useMemo(() => {
    const px = kit.spacing.map((s) => s.px).filter((n): n is number => n !== null && n > 0).slice(0, 3);
    const max = Math.max(...px, 1);
    return px.map((n) => Math.max(6, Math.round((n / max) * 22)));
  }, [kit.spacing]);

  if (!kit.hasData) {
    return (
      <EmptyPage header={<PageHeader title={t('designSystem.overview.title')} subtitle={subtitle} />}
          icon={<Palette size={28} />}
          title={t('designSystem.overview.empty')}
          hint={t('designSystem.overview.emptyHint')}
          action={{ label: t('designSystem.overview.emptyAction'), onClick: () => ask(t('designSystem.overview.emptyPrompt')) }}
        />
    );
  }

  return (
    <>
      <PageHeader title={t('designSystem.overview.title')} subtitle={subtitle} />

      <div className="grid grid-cols-2 sm:grid-cols-4 gap-[10px] mb-[14px]">
        <Stat value={kit.colors.length} label={t('designSystem.overview.statColors')} />
        <Stat value={families.length} label={t('designSystem.overview.statFonts')} />
        <Stat value={kit.icons.length} label={t('designSystem.overview.statIcons')} />
        <Stat value={kit.typography.length} label={t('designSystem.overview.statStyles')} />
      </div>

      <div className="flex flex-col gap-[14px]">
        <Row title={t('designSystem.nav.logo')} subtitle={t('designSystem.overview.logoDesc')} page="logo" go={go}>
          {primaryLogo ? (
            <>
              <span className="w-6 h-6 rounded-[6px] flex items-center justify-center overflow-hidden" style={{ backgroundColor: primaryLogo.surface ?? 'var(--row-active)' }}>
                <BrandImage src={primaryLogo.src} className="max-h-4 max-w-[20px] object-contain" fallback={null} />
              </span>
              <span>{t('designSystem.logo.versionCount', { count: kit.logo.variations.length })}</span>
            </>
          ) : (
            <span>{t('designSystem.overview.none')}</span>
          )}
        </Row>
        <Row title={t('designSystem.nav.colors')} subtitle={t('designSystem.overview.colorsDesc')} page="colors" go={go}>
          {kit.colors.length > 0 ? (
            <>
              <span className="flex gap-1" aria-hidden="true">
                {kit.colors.slice(0, 4).map((c) => (
                  <span key={c.slug + c.color} className="w-3 h-3 rounded-full border border-[var(--sidebar-border)]" style={{ backgroundColor: c.color }} />
                ))}
              </span>
              <span>{t('designSystem.overview.tokenCount', { count: kit.colors.length })}</span>
            </>
          ) : (
            <span>{t('designSystem.overview.none')}</span>
          )}
        </Row>
        <Row
          title={t('designSystem.nav.typography')}
          subtitle={kit.fonts.length > 0
            ? t('designSystem.overview.typeDesc', { fonts: families.slice(0, 2).join(' + ') })
            : t('designSystem.overview.typeDescEmpty')}
          page="typography"
          go={go}
        >
          {kit.fonts.length > 0 ? (
            <>
              <span className="flex items-baseline gap-[5px]" aria-hidden="true">
                <span className="text-[15px] font-bold leading-5" style={{ fontFamily: fontStack(kit.fonts[0].family), color: 'var(--bk-bg, var(--G3-DM))' }}>{'Aa'}</span>
                {kit.fonts[1] && <span className="text-[11px] font-medium text-[var(--G2-DM)]" style={{ fontFamily: fontStack(kit.fonts[1].family) }}>{'Aa'}</span>}
              </span>
              <span>{t('designSystem.overview.styleCount', { count: kit.typography.length })}</span>
            </>
          ) : (
            <span>{t('designSystem.overview.none')}</span>
          )}
        </Row>
        <Row title={t('designSystem.nav.ui')} subtitle={t('designSystem.overview.uiDesc')} page="ui" go={go}>
          {primary && (
            <span
              className="h-[18px] px-[9px] inline-flex items-center text-[8px] font-medium"
              style={{ background: 'var(--bk-primary)', color: 'var(--bk-on-primary)', borderRadius: 'min(var(--bk-radius, 6px), 9px)', fontFamily: 'var(--bk-font-body, inherit)' }}
              aria-hidden="true"
            >
              {t('designSystem.overview.bannerCta')}
            </span>
          )}
          {hasUiPieces(kit) && <span>{t('designSystem.overview.pieceCount', { count: UI_PIECE_COUNT })}</span>}
        </Row>
        <Row title={t('designSystem.nav.spacing')} subtitle={t('designSystem.overview.spacingDesc')} page="spacing" go={go}>
          {bars.length > 0 && (
            <span className="flex items-center gap-1" aria-hidden="true">
              {bars.map((w, i) => <span key={i} className="h-[7px] rounded-[2px] bg-[var(--border-input)]" style={{ width: w }} />)}
            </span>
          )}
          <span>{t('designSystem.overview.tokenCount', { count: kit.spacing.length + kit.radius.length })}</span>
        </Row>
      </div>

      {(health.total > 0 || lastChange) && (
        <div className={cn(CARD, 'mt-[14px] px-3 py-[9px] flex flex-col gap-[7px]')}>
          {health.total > 0 && (
            <div role="status" className="flex items-center gap-[6px] text-[10px] leading-[13px] text-[var(--G2-DM)]">
              <span className={cn('w-[6px] h-[6px] rounded-full shrink-0', health.pass === health.total ? 'bg-[#427d51]' : 'bg-[var(--accent-orange)]')} aria-hidden="true" />
              {health.pass === health.total
                ? t('designSystem.overview.healthy', { pass: health.pass, total: health.total })
                : t('designSystem.overview.needsWork', { pass: health.pass, total: health.total })}
            </div>
          )}
          {lastChange && (
            <div className="flex items-center gap-[6px] bk-mono text-[8px] leading-[13px] text-[var(--G0-DM)]">
              <Pencil size={9} className="shrink-0" aria-hidden="true" />
              <span className="truncate">
                {lastChange.when
                  ? t('designSystem.overview.lastChangeWhen', { text: lastChange.text, when: lastChange.when })
                  : t('designSystem.overview.lastChange', { text: lastChange.text })}
              </span>
            </div>
          )}
        </div>
      )}

      {showBanner && (
        <div
          className="mt-[14px] h-[55px] px-4 rounded-lg flex items-center justify-between gap-3 overflow-hidden"
          style={{ background: background ? 'var(--bk-bg)' : 'var(--bg-elevated)', color: background ? 'var(--bk-text, var(--G3-DM))' : 'var(--G3-DM)' }}
        >
          <span className="text-[13px] font-bold truncate" style={{ fontFamily: 'var(--bk-font-heading, inherit)' }}>{kit.site.name}</span>
          {kit.site.tagline && (
            <span className="hidden sm:block text-[18px] font-bold text-center truncate" style={{ fontFamily: 'var(--bk-font-heading, inherit)' }}>{kit.site.tagline}</span>
          )}
          <span
            className="h-[27px] px-[13px] inline-flex items-center shrink-0 text-[10px] font-semibold"
            style={{
              background: primary ? 'var(--bk-primary)' : 'var(--row-active)',
              color: primary ? 'var(--bk-on-primary)' : 'var(--G3-DM)',
              borderRadius: 'min(var(--bk-radius, 8px), 12px)',
              fontFamily: 'var(--bk-font-body, inherit)',
            }}
          >
            {t('designSystem.overview.bannerCta')}
          </span>
        </div>
      )}

      {liveChanges.length > 0 && (
        <div className={cn(CARD, 'mt-[14px] px-3 pt-[10px] pb-[11px]')}>
          <div className="bk-mono text-[7.5px] leading-[10px] uppercase tracking-[0.1em] text-[var(--G0-DM)] mb-2">{t('designSystem.overview.recentChanges')}</div>
          <ul className="flex flex-col gap-2">
            {liveChanges.map((c, i) => (
              <li key={`${i}-${c.at}-${c.label}`} title={changeDetail(c)} className="m-0 flex items-center gap-[7px] text-[10px] leading-[13px] text-[var(--G2-DM)]">
                <span className="w-[5px] h-[5px] rounded-full bg-[var(--G0-DM)] shrink-0" aria-hidden="true" />
                <span className="flex-1 truncate">{changeText(t, c)}</span>
                <span className="bk-mono text-[8px] text-[var(--G0-DM)] shrink-0">{agoText(t, c.at, now)}</span>
              </li>
            ))}
          </ul>
        </div>
      )}

      {kit.changes.length > 0 && (
        <div className={cn(CARD, 'mt-[14px] px-3 pt-[10px] pb-[11px]')}>
          <div className="bk-mono text-[7.5px] leading-[10px] uppercase tracking-[0.1em] text-[var(--G0-DM)] mb-2 flex items-center justify-between"><span>{t('designSystem.overview.recentChanges')}</span><span className="normal-case tracking-normal"><GuideTag /></span></div>
          <ul className="flex flex-col gap-2">
            {kit.changes.slice(0, 3).map((c, i) => (
              <li key={`${i}-${c.text}`} className="m-0 flex items-center gap-[7px] text-[10px] leading-[13px] text-[var(--G2-DM)]">
                <span className="w-[5px] h-[5px] rounded-full bg-[var(--G0-DM)] shrink-0" aria-hidden="true" />
                <span className="flex-1 truncate">{c.text}</span>
                {c.when && <span className="bk-mono text-[8px] text-[var(--G0-DM)] shrink-0">{c.when}</span>}
              </li>
            ))}
          </ul>
        </div>
      )}
    </>
  );
}
