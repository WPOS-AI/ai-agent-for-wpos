import * as React from 'react';
import { ArrowUpRight, X } from 'lucide-react';
import { useT } from '../../i18n/react';
import { currentSiteTarget, isMemberSeat, openCommunityShare } from '../../utils/communityShare';
import { releaseAfterPointerClick } from './TaskOutputCard';
import { communityApi } from '../../services/api';

/**
 * "Share this to the Community": shown under a finished build, the same moment as the Like / Dislike row, like Figma's "Publish to
 * Community" after an export. Drawn exactly like the page card above it (TaskOutputCard: "Contact · WordPress Page · Edit in Elementor ·
 * Open"): a thumbnail of the page in the same tile, the title and the site under it, and one button on the right that opens the WPOS share
 * flow (showcase or template) with the page and title already filled in. Dismissable, and gone for the rest of the session once dismissed.
 */
const DISMISS_KEY = 'ewb-community-share-dismissed';

function dismissed(): boolean {
  try { return window.sessionStorage.getItem(DISMISS_KEY) === '1'; } catch { return false; }
}

/**
 * Whether this site is already in the Community (a website post waiting or published, or a template made from it): then the card is not
 * offered again. Asked once and remembered for half a minute, so every turn's card shares one answer. While it is unknown the card waits
 * (no flash of a card that then vanishes); if the question cannot be answered the card is offered, since a missing offer is worse.
 */
const STATUS_TTL_MS = 30_000;
let statusCache: { at: number; shared: boolean } | null = null;
let statusInFlight: Promise<boolean> | null = null;

export function resetShareStatusCache(): void { statusCache = null; statusInFlight = null; }

function siteAlreadyShared(): Promise<boolean> {
  if (statusCache && Date.now() - statusCache.at < STATUS_TTL_MS) return Promise.resolve(statusCache.shared);
  if (!statusInFlight) {
    statusInFlight = communityApi.getShareStatus()
      .then((r) => !!r?.shared, () => false)
      .then((shared) => { statusCache = { at: Date.now(), shared }; return shared; })
      .finally(() => { statusInFlight = null; });
  }
  return statusInFlight;
}

export function ShareToCommunityCard({ pageUrl, title }: { pageUrl?: string | null; title?: string | null }) {
  const { t } = useT();
  const site = currentSiteTarget();
  const url = pageUrl || site.siteUrl;
  const name = (title || site.siteName || '').trim();
  // Community is the workspace owner's: a member seat gets no card (and no status request) for something the dashboard would refuse them.
  const member = isMemberSeat();
  const [gone, setGone] = React.useState(dismissed);
  const [shared, setShared] = React.useState<boolean | null>(statusCache && Date.now() - statusCache.at < STATUS_TTL_MS ? statusCache.shared : null);
  React.useEffect(() => {
    if (member) return undefined;
    let live = true;
    void siteAlreadyShared().then((s) => { if (live) setShared(s); });
    return () => { live = false; };
  }, [member]);
  if (member || gone || !url || shared !== false) return null;
  let host = url;
  try { host = new URL(url).host; } catch { /* keep the raw address */ }

  return (
    <section aria-label={t('chat.shareCommunity.aria')} className="mt-3 flex flex-col gap-2" style={{ fontFamily: 'var(--font-geist)' }}>
      <div className="ewb-share-card flex items-center gap-3 rounded-[12px] border border-[var(--border-composer)] px-3.5 py-3">
        {/* The page itself, small, in the same 32px tile the page card uses for its icon. */}
        <span aria-hidden="true" className="relative flex h-8 w-10 shrink-0 items-center justify-center overflow-hidden rounded-[8px] bg-[var(--surface-hover)]" style={{ background: '#fff' }}>
          <iframe src={url} title="" tabIndex={-1} loading="lazy" referrerPolicy="no-referrer"
            style={{ position: 'absolute', top: 0, left: 0, width: 960, height: 640, border: 0, transform: 'scale(0.0417)', transformOrigin: '0 0', pointerEvents: 'none' }} />
        </span>
        <div className="min-w-0 flex-1">
          <div className="truncate text-[13.5px] font-medium leading-[1.4] text-[var(--text-body)]">{t('chat.shareCommunity.title')}</div>
          <div className="truncate text-[12px] leading-[1.5] text-[var(--text-dim)]">{name ? `${name} · ${host}` : host}</div>
        </div>
        <div className="flex shrink-0 items-center gap-1.5">
          <button type="button" data-styled onClick={(e) => { releaseAfterPointerClick(e); openCommunityShare({ pageUrl: url, siteUrl: site.siteUrl, title: name }); }}
            className="ewb-task-link pb-chat-review transition-colors inline-flex items-center gap-1 rounded-[8px] px-3 py-1.5 text-[12px] font-medium"
            style={{ color: 'var(--text-body)', textDecoration: 'none' }}>
            {t('chat.shareCommunity.button')} <ArrowUpRight size={13} aria-hidden="true" />
          </button>
          <button type="button" data-styled aria-label={t('chat.shareCommunity.dismiss')} title={t('chat.shareCommunity.dismiss')}
            onClick={() => { try { window.sessionStorage.setItem(DISMISS_KEY, '1'); } catch { /* ignore */ } setGone(true); }}
            className="ewb-task-link transition-colors inline-flex items-center justify-center rounded-[8px] px-1.5 py-1.5 text-[var(--text-muted)]">
            <X size={14} aria-hidden="true" />
          </button>
        </div>
      </div>
    </section>
  );
}
