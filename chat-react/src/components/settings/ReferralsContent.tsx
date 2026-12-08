/* ── Referrals Tab Content ───────────────────────────────────────
   The whole "Get 5,000 credits" programme inside the plugin — the same
   things the dashboard's Settings → Referrals page has:
     1. the offer, both sides of the deal
     2. the invite link: Copy, Post on X / LinkedIn / Email, QR + download
     3. how it works, in three steps
     4. the six numbers (with the "Pending: on trial" nudge), the ladder
        and how many of the year's rewards are used
     5. every invitee with when they joined, where they are, what it paid
     6. the terms

   Built only from the Settings primitives and tokens every other tab
   uses, so it reads as a native tab in both themes. All numbers are the
   backend's (summary.offer), never restated here. */

import * as React from 'react';
import { ArrowUpRight, Check, ChevronLeft, ChevronRight, Copy, Download, Gift, Link2, Linkedin, Mail } from 'lucide-react';
import { referralsApi, type ReferralShareChannel, type ReferralStatus, type SiteReferralSummary } from '../../services/api';
import { copyToClipboard } from '../../utils/clipboard';
import { FIRST_MESSAGE_REWARD_CREDITS, REFERRAL_REWARD_CREDITS, referralPageUrl, shareUrls } from '../../constants/referral';
import { SettingsCard, SettingsRowTitle, SettingsInputBox } from './primitives';
import { t as translate } from '../../i18n';
import { useT } from '../../i18n/react';

const text13: React.CSSProperties = {
  fontFamily: 'var(--font-content)',
  fontSize: 13,
  lineHeight: '16px',
  color: 'var(--G1-DM)',
};

const btn: React.CSSProperties = {
  height: 30,
  padding: '0 12px',
  borderRadius: 8,
  fontFamily: 'var(--font-content)',
  fontSize: 13,
  fontWeight: 500,
  lineHeight: 1.3,
  gap: 6,
  cursor: 'pointer',
  textDecoration: 'none',
};

const eyebrow: React.CSSProperties = {
  fontFamily: 'var(--font-content)',
  fontSize: 11,
  fontWeight: 600,
  letterSpacing: '0.08em',
  textTransform: 'uppercase',
  color: 'var(--link)',
};

/* Layout keyed to the tab's own width (container queries), not the
   window's — the settings column sits beside the chat and resizes, so a
   wide screen can still hand this tab a narrow column. */
const LAYOUT_CSS = `
.ref-root { container-type: inline-size; }
.ref-hero { background:
  radial-gradient(120% 140% at 0% 0%, color-mix(in srgb, var(--link) 14%, transparent) 0%, transparent 55%); }
.ref-tile-you { border-color: color-mix(in srgb, var(--link) 45%, transparent) !important;
  background-color: color-mix(in srgb, var(--link) 9%, transparent) !important; }
.ref-step-dot { background: color-mix(in srgb, var(--link) 14%, transparent); color: var(--link);
  border: 1px solid color-mix(in srgb, var(--link) 35%, transparent); }
.ref-offer { display: grid; gap: 16px; grid-template-columns: minmax(0, 1fr); align-items: center; }
.ref-offer-tiles { display: grid; gap: 8px; grid-template-columns: repeat(2, minmax(0, 1fr)); }
.ref-share { display: grid; gap: 16px; grid-template-columns: minmax(0, 1fr); }
.ref-channels { display: grid; gap: 8px; grid-template-columns: repeat(auto-fit, minmax(104px, 1fr)); }
/* WP admin strips button fills (button { background: none !important }). */
#wpos-chat-root .ref-copy-btn, #wpchat-next-root .ref-copy-btn, .ref-root .ref-copy-btn {
  background: var(--btn-primary-bg) !important; background-color: var(--btn-primary-bg) !important; color: var(--btn-primary-text) !important;
  transition: background-color 140ms ease, box-shadow 140ms ease !important; }
/* A 10% dim was not noticeable on this button. The hover moves the fill a clear step toward the label colour (lighter on black, darker on white), as the
   neighbouring chips do, and adds a ring. */
#wpos-chat-root .ref-copy-btn:not(:disabled):hover, #wpchat-next-root .ref-copy-btn:not(:disabled):hover, .ref-root .ref-copy-btn:not(:disabled):hover,
#wpos-chat-root .ref-copy-btn:not(:disabled):focus-visible, #wpchat-next-root .ref-copy-btn:not(:disabled):focus-visible, .ref-root .ref-copy-btn:not(:disabled):focus-visible {
  background: color-mix(in srgb, var(--btn-primary-bg) 78%, var(--btn-primary-text)) !important;
  background-color: color-mix(in srgb, var(--btn-primary-bg) 78%, var(--btn-primary-text)) !important;
  box-shadow: 0 0 0 3px color-mix(in srgb, var(--btn-primary-bg) 22%, transparent) !important; }
.ref-link-row { display: flex; align-items: center; gap: 8px; min-width: 0; }
.ref-code-row { display: flex; align-items: center; flex-wrap: wrap; gap: 6px 10px; padding: 6px 6px 6px 12px; border-radius: 8px; border: 1px dashed var(--B6-DM); }
.ref-code-label { flex: 1 1 160px; min-width: 0; }
.ref-code-end { display: flex; align-items: center; gap: 10px; margin-inline-start: auto; }
.ref-channels a { white-space: nowrap; overflow: hidden; }
.ref-qr { display: flex; align-items: center; gap: 14px; padding-top: 16px; border-top: 1px solid var(--B6-DM); }
.ref-qr-tile { flex: none; width: 88px; height: 88px; box-sizing: border-box; padding: 8px; background: #ffffff; border-radius: 10px; box-shadow: 0 0 0 1px var(--B6-DM); }
.ref-qr-tile svg { display: block; width: 100%; height: 100%; }
.ref-qr-tile { padding: 6px !important; }
.ref-qr-meta { display: flex; flex-direction: column; gap: 10px; min-width: 0; flex: 1; max-width: 220px; }
.ref-steps { display: grid; gap: 14px; grid-template-columns: minmax(0, 1fr); }
.ref-stats { display: grid; gap: 8px; grid-template-columns: repeat(2, minmax(0, 1fr)); }
@container (min-width: 560px) {
  .ref-offer { grid-template-columns: minmax(0, 1fr) 248px; gap: 20px; }
  .ref-steps { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 20px; }
  .ref-stats { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}
@container (min-width: 640px) {
  .ref-share { grid-template-columns: minmax(0, 1fr) 140px; gap: 20px; align-items: start; }
  .ref-qr { flex-direction: column; align-items: center; gap: 8px; padding: 0; padding-inline-start: 20px; border-top: 0; border-inline-start: 1px solid var(--B6-DM); }
  .ref-qr-tile { width: 104px; height: 104px; }
  .ref-qr-meta { width: 100%; }
  .ref-qr-meta { max-width: none; text-align: center; }
}
@container (max-width: 380px) {
  .ref-link-row { flex-wrap: wrap; }
  .ref-link-row > .ref-copy-btn { width: 100%; }
}
`;

const STATUS_LABEL: Record<ReferralStatus, string> = {
  signed_up: 'settingsSections.referrals.status.signedUp',
  activated: 'settingsSections.referrals.status.activated',
  trialing: 'settingsSections.referrals.status.trialing',
  converted: 'settingsSections.referrals.status.converted',
  rewarded: 'settingsSections.referrals.status.rewarded',
  reversed: 'settingsSections.referrals.status.reversed',
};

const STATUS_COLOR: Partial<Record<ReferralStatus, string>> = {
  trialing: 'var(--link)',
  rewarded: 'var(--accent-green)',
  reversed: 'var(--text-dim)',
};

const fmt = (n: number) => Math.max(0, Math.floor(Number(n) || 0)).toLocaleString('en-US');

/** UTC so the day never shifts with the viewer's timezone. */
function formatDate(iso: string): string {
  const d = new Date(iso);
  return Number.isNaN(d.getTime())
    ? '—'
    : d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC' });
}

/** Invitees shown per page in the list. */
const INVITEES_PER_PAGE = 6;

/* A div[role=button]: WP-admin forces <button> backgrounds transparent. */
function PagerButton({ label, disabled, onClick, children }: { label: string; disabled: boolean; onClick: () => void; children: React.ReactNode }) {
  return (
    <div
      role="button"
      tabIndex={disabled ? -1 : 0}
      aria-label={label}
      aria-disabled={disabled}
      onClick={disabled ? undefined : onClick}
      onKeyDown={(e) => { if (!disabled && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); onClick(); } }}
      className="flex items-center justify-center rounded-[6px]"
      style={{
        width: 26,
        height: 26,
        border: '1px solid var(--B6-DM)',
        color: 'var(--G2-DM)',
        cursor: disabled ? 'default' : 'pointer',
        opacity: disabled ? 0.4 : 1,
      }}
    >
      {children}
    </div>
  );
}

/** X's mark; lucide has no brand icon for it. */
function XMark() {
  return (
    <svg width="12" height="12" viewBox="0 0 24 24" aria-hidden>
      <path fill="currentColor" d="M17.75 3h3.07l-6.7 7.66L22 21h-6.17l-4.83-6.32L5.47 21H2.4l7.17-8.2L2 3h6.33l4.37 5.77L17.75 3Zm-1.08 16.2h1.7L7.4 4.73H5.58L16.67 19.2Z" />
    </svg>
  );
}

/** SettingsRowTitle is flex:1 (built for row cards); in a column card that
    would stretch it tall, so it is held at its own height. */
function CardTitle(props: { title: string; subtitle?: string }) {
  return (
    <div style={{ flex: 'none' }}>
      <SettingsRowTitle {...props} />
    </div>
  );
}

export function ReferralsContent() {
  const { t } = useT();
  const [data, setData] = React.useState<SiteReferralSummary | null>(null);
  const [error, setError] = React.useState<string | null>(null);
  const [copied, setCopied] = React.useState(false);
  const [codeCopied, setCodeCopied] = React.useState(false);
  const [page, setPage] = React.useState(0);

  const load = React.useCallback(async () => {
    setError(null);
    try {
      setData(await referralsApi.getSummary());
    } catch (e) {
      setError(e instanceof Error && e.message !== 'API request failed' ? e.message : translate('settingsSections.referrals.loadError'));
    }
  }, []);

  React.useEffect(() => { void load(); }, [load]);

  /* Fire-and-forget: a lost count must never get between the owner and the
     share they asked for. "Invites sent" moves optimistically. */
  const track = (channel: ReferralShareChannel) => {
    setData((d) => (d ? { ...d, stats: { ...d.stats, invitesSent: d.stats.invitesSent + 1 } } : d));
    void referralsApi.recordShare(channel);
  };

  /* A member granted referrals.view but not referrals.share gets the numbers
     without the link — the backend leaves it out of the response. */
  const shareWithheld = !!data && (data.canShare === false || !data.link);

  const copy = async () => {
    if (!data?.link) return;
    if (await copyToClipboard(data.link)) {
      setCopied(true);
      window.setTimeout(() => setCopied(false), 2000);
    }
  };

  const copyCode = async () => {
    if (!data?.code) return;
    if (await copyToClipboard(data.code.toUpperCase())) {
      setCodeCopied(true);
      window.setTimeout(() => setCodeCopied(false), 2000);
    }
  };

  /* mailto: does nothing on machines with no default mail app. If the page
     keeps focus (no mail app took over), open Gmail compose instead. */
  const shareByEmail = (e: React.MouseEvent) => {
    e.preventDefault();
    if (!urls) return;
    track('email');
    let handedOff = false;
    const onBlur = () => { handedOff = true; };
    window.addEventListener('blur', onBlur, { once: true });
    window.location.href = urls.email;
    window.setTimeout(() => {
      window.removeEventListener('blur', onBlur);
      if (!handedOff && document.hasFocus()) window.open(urls.gmail, '_blank', 'noopener,noreferrer');
    }, 800);
  };

  const offer = data?.offer;
  /* The referrer's first-step reward; the invitee gets nothing from a referral. */
  const firstMessage = fmt(offer?.firstMessageRewardCredits ?? FIRST_MESSAGE_REWARD_CREDITS);
  const paidReward = offer?.referrerRewardCredits ?? REFERRAL_REWARD_CREDITS;
  const headline = fmt(paidReward);
  const total = fmt((offer?.firstMessageRewardCredits ?? FIRST_MESSAGE_REWARD_CREDITS) + paidReward);
  const nextReward = data?.nextReward.credits ?? offer?.referrerRewardCredits ?? REFERRAL_REWARD_CREDITS;
  const urls = data?.link ? shareUrls(data.link) : null;
  const invitees = data?.referrals ?? [];
  const pageCount = Math.max(1, Math.ceil(invitees.length / INVITEES_PER_PAGE));
  const currentPage = Math.min(page, pageCount - 1);
  const pageStart = currentPage * INVITEES_PER_PAGE;
  const pageRows = invitees.slice(pageStart, pageStart + INVITEES_PER_PAGE);

  return (
    <div className="ref-root flex flex-col" style={{ gap: 12 }}>
      <style>{LAYOUT_CSS}</style>

      {/* 1 · The offer — both sides of the deal, on a faint accent wash. */}
      <SettingsCard layout="stack" className="ref-hero" style={{ padding: '16px 18px' }}>
        <div className="ref-offer">
          <div className="flex flex-col" style={{ gap: 6, minWidth: 0 }}>
            <span className="inline-flex items-center" style={{ ...eyebrow, gap: 6 }}>
              <Gift size={13} strokeWidth={2} aria-hidden />
              {t('settingsSections.referrals.offer.eyebrow', { total })}
            </span>
            <span style={{ fontFamily: 'var(--font-content)', fontSize: 15, fontWeight: 600, lineHeight: '20px', color: 'var(--G3-DM)' }}>
              {t('settingsSections.referrals.offer.headline', { total })}
            </span>
            <span style={{ ...text13, fontSize: 12, lineHeight: '17px' }}>
              {t('settingsSections.referrals.offer.body', { firstMessage, headline })}
            </span>
          </div>
          <div className="ref-offer-tiles">
            {[
              { label: t('settingsSections.referrals.offer.tileFirstLabel'), value: `+${firstMessage}`, sub: t('settingsSections.referrals.offer.tileFirstSub') },
              { label: t('settingsSections.referrals.offer.tilePaidLabel'), value: `+${fmt(nextReward)}`, sub: t('settingsSections.referrals.offer.tilePaidSub'), you: true },
            ].map((tile) => (
              <div
                key={tile.label}
                className={tile.you ? 'flex flex-col ref-tile-you' : 'flex flex-col'}
                style={{
                  gap: 2,
                  minWidth: 0,
                  padding: '10px 12px',
                  borderRadius: 10,
                  backgroundColor: 'var(--B5-DM)',
                  border: '1px solid var(--B6-DM)',
                  boxSizing: 'border-box',
                }}
              >
                <span style={{ ...text13, fontSize: 11, lineHeight: '14px' }}>{tile.label}</span>
                <span style={{ fontFamily: 'var(--font-content)', fontSize: 20, lineHeight: '26px', fontWeight: 600, letterSpacing: '-0.01em', color: tile.you ? 'var(--link)' : 'var(--G3-DM)', fontVariantNumeric: 'tabular-nums' }}>
                  {tile.value}
                </span>
                <span style={{ ...text13, fontSize: 11, lineHeight: '14px' }}>{tile.sub}</span>
              </div>
            ))}
          </div>
        </div>
      </SettingsCard>

      {error && (
        <SettingsCard>
          <span style={{ ...text13, color: '#ff7262' }}>{error}</span>
          <button type="button" data-styled onClick={() => void load()} className="connector-action-btn inline-flex items-center justify-center shrink-0" style={btn}>
            {t('common.retry')}
          </button>
        </SettingsCard>
      )}

      {/* 2 · Share — one card: the link and its channels, the scanner beside
          them. On a narrow tab the scanner drops under the link as a row.
          Without referrals.share, a note in its place says whose link it is. */}
      {shareWithheld ? (
      <SettingsCard layout="stack" style={{ gap: 6 }}>
        <div data-testid="referral-share-withheld">
          <CardTitle
            title={t('settingsSections.referrals.withheld.title')}
            subtitle={t('settingsSections.referrals.withheld.subtitle')}
          />
        </div>
      </SettingsCard>
      ) : (
      <SettingsCard layout="stack" style={{ gap: 12 }}>
        <CardTitle title={t('settingsSections.referrals.share.title')} subtitle={t('settingsSections.referrals.share.subtitle')} />
        <div className="ref-share">
          <div className="flex flex-col" style={{ gap: 8, minWidth: 0 }}>
            <div className="ref-link-row">
              {/* Without the min-width:0 wrapper the box refuses to shrink
                  below the link's width and pushes Copy out of the card. */}
              <div style={{ flex: 1, minWidth: 0 }}>
                <SettingsInputBox>
                  <Link2 size={14} strokeWidth={1.8} style={{ color: 'var(--G1-DM)', flexShrink: 0, marginInlineEnd: 8 }} aria-hidden />
                  <span
                    data-testid="referral-link"
                    className="truncate"
                    style={{ fontFamily: 'ui-monospace, SFMono-Regular, Menlo, monospace', fontSize: 12, color: 'var(--G2-DM)', minWidth: 0 }}
                  >
                    {data ? data.link : error ? '—' : t('common.loading')}
                  </span>
                </SettingsInputBox>
              </div>
              <button
                type="button"
                data-styled
                disabled={!data}
                onClick={copy}
                className="ref-copy-btn inline-flex items-center justify-center shrink-0"
                style={{
                  ...btn,
                  height: 36,
                  padding: '0 14px',
                  minWidth: 100,
                  fontSize: 12,
                  border: 0,
                  backgroundColor: 'var(--btn-primary-bg)',
                  color: 'var(--btn-primary-text)',
                  opacity: data ? 1 : 0.5,
                  cursor: data ? 'pointer' : 'not-allowed',
                }}
              >
                {copied ? <Check size={13} strokeWidth={2} aria-hidden /> : <Copy size={13} strokeWidth={1.8} aria-hidden />}
                {copied ? t('common.copied') : t('settingsSections.referrals.share.copyLink')}
              </button>
            </div>
            {urls && (
              <div className="ref-channels">
                <a href={urls.x} target="_blank" rel="noopener noreferrer" data-styled onClick={() => track('x')}
                  className="connector-action-btn inline-flex items-center justify-center" style={{ ...btn, height: 30, fontSize: 12 }}>
                  <XMark /> {t('settingsSections.referrals.share.postOnX')}
                </a>
                <a href={urls.linkedin} target="_blank" rel="noopener noreferrer" data-styled onClick={() => track('linkedin')}
                  className="connector-action-btn inline-flex items-center justify-center" style={{ ...btn, height: 30, fontSize: 12 }}>
                  <Linkedin size={13} strokeWidth={1.8} aria-hidden /> LinkedIn
                </a>
                <a href={urls.email} data-styled onClick={shareByEmail}
                  className="connector-action-btn inline-flex items-center justify-center" style={{ ...btn, height: 30, fontSize: 12 }}>
                  <Mail size={13} strokeWidth={1.8} aria-hidden /> {t('settingsSections.referrals.share.email')}
                </a>
              </div>
            )}
            {/* The code on its own — for the person who types rather than clicks. */}
            {data?.code && (
              <div className="ref-code-row">
                <span className="ref-code-label" style={{ ...text13, fontSize: 12, lineHeight: '17px' }}>{t('settingsSections.referrals.share.codeLabel')}</span>
                <div className="ref-code-end">
                <span
                  data-testid="referral-code"
                  style={{ fontFamily: 'ui-monospace, SFMono-Regular, Menlo, monospace', fontSize: 12, fontWeight: 600, color: 'var(--G3-DM)', letterSpacing: '0.1em', flexShrink: 0 }}
                >
                  {data.code.toUpperCase()}
                </span>
                <button
                  type="button"
                  data-styled
                  onClick={copyCode}
                  aria-label={t('settingsSections.referrals.share.copyCode')}
                  className="connector-action-btn inline-flex items-center justify-center shrink-0"
                  style={{ ...btn, height: 26, padding: '0 9px', fontSize: 12 }}
                >
                  {codeCopied ? <Check size={13} strokeWidth={2} aria-hidden /> : <Copy size={13} strokeWidth={1.8} aria-hidden />}
                  {codeCopied ? t('common.copied') : t('common.copy')}
                </button>
                </div>
              </div>
            )}
          </div>

          {/* The scanner. Always on a white tile, in both themes — a QR on a
              dark tile does not scan on most phone cameras. */}
          {data?.qrSvg && (
            <div className="ref-qr">
              <div
                role="img"
                aria-label={t('settingsSections.referrals.qr.label')}
                data-testid="referral-qr"
                className="ref-qr-tile"
                dangerouslySetInnerHTML={{ __html: data.qrSvg }}
              />
              <div className="ref-qr-meta">
                <div className="flex flex-col" style={{ gap: 2 }}>
                  <span className="font-medium" style={{ ...text13, fontSize: 12, color: 'var(--G2-DM)' }}>{t('settingsSections.referrals.qr.scan')}</span>
                  <span style={{ ...text13, fontSize: 11, lineHeight: '15px' }}>{t('settingsSections.referrals.qr.hint')}</span>
                </div>
                <a
                  href={`data:image/svg+xml;charset=utf-8,${encodeURIComponent(data.qrSvg)}`}
                  download="wpos-invite-qr.svg"
                  onClick={() => track('qr')}
                  data-styled
                  className="connector-action-btn inline-flex items-center justify-center"
                  style={{ ...btn, height: 28, fontSize: 12, width: '100%', boxSizing: 'border-box' }}
                >
                  <Download size={13} strokeWidth={1.8} aria-hidden /> {t('settingsSections.referrals.qr.download')}
                </a>
              </div>
            </div>
          )}
        </div>
      </SettingsCard>
      )}

      {/* 3 · How it works. */}
      <SettingsCard layout="stack" style={{ gap: 14 }}>
        <CardTitle title={t('settingsSections.referrals.how.title')} />
        <div className="ref-steps">
          {[
            { title: t('settingsSections.referrals.how.step1Title'), body: t('settingsSections.referrals.how.step1Body') },
            { title: t('settingsSections.referrals.how.step2Title'), body: t('settingsSections.referrals.how.step2Body', { firstMessage }) },
            { title: t('settingsSections.referrals.how.step3Title'), body: t('settingsSections.referrals.how.step3Body', { headline }) },
          ].map((step, i) => (
            <div key={step.title} className="flex" style={{ gap: 10, minWidth: 0 }}>
              <span
                className="ref-step-dot shrink-0 flex items-center justify-center"
                style={{ width: 24, height: 24, borderRadius: 12, boxSizing: 'border-box', fontFamily: 'var(--font-content)', fontSize: 12, fontWeight: 600, lineHeight: 1 }}
              >
                {i + 1}
              </span>
              <div className="flex flex-col" style={{ gap: 3, minWidth: 0, paddingTop: 2 }}>
                <span style={{ ...text13, fontWeight: 600, color: 'var(--G2-DM)' }}>{step.title}</span>
                <span style={{ ...text13, fontSize: 12, lineHeight: '17px' }}>{step.body}</span>
              </div>
            </div>
          ))}
        </div>
      </SettingsCard>

      {/* 4 · The six numbers, ladder and cap. */}
      {data && (
        <SettingsCard layout="stack" style={{ gap: 14 }}>
          <CardTitle title={t('settingsSections.referrals.stats.title')} />
          <div data-testid="referral-stats" className="ref-stats">
            {[
              { label: t('settingsSections.referrals.stats.invitesSent'), hint: t('settingsSections.referrals.stats.invitesSentHint'), value: data.stats.invitesSent },
              { label: t('settingsSections.referrals.stats.signedUp'), hint: t('settingsSections.referrals.stats.signedUpHint'), value: data.stats.signedUp },
              { label: t('settingsSections.referrals.stats.buildingNow'), hint: t('settingsSections.referrals.stats.buildingNowHint'), value: data.stats.buildingNow },
              { label: t('settingsSections.referrals.stats.pending'), hint: t('settingsSections.referrals.stats.pendingHint'), value: data.stats.pending, pending: true },
              { label: t('settingsSections.referrals.stats.converted'), hint: t('settingsSections.referrals.stats.convertedHint'), value: data.stats.converted },
              { label: t('settingsSections.referrals.stats.creditsEarned'), hint: t('settingsSections.referrals.stats.creditsEarnedHint'), value: data.stats.creditsEarned, credits: true },
            ].map((s) => {
              const lit = s.pending && s.value > 0;
              return (
                <div
                  key={s.label}
                  className="flex flex-col"
                  style={{ gap: 3, minWidth: 0, padding: '10px 12px', borderRadius: 8, backgroundColor: 'var(--B5-DM)', border: `1px solid ${lit ? 'var(--link)' : 'var(--B6-DM)'}` }}
                >
                  <span className="truncate" style={{ ...text13, fontSize: 12, fontWeight: 500, color: lit ? 'var(--link)' : 'var(--G2-DM)' }}>{s.label}</span>
                  <span style={{ fontFamily: 'var(--font-content)', fontSize: 18, lineHeight: '24px', fontWeight: 600, color: 'var(--G3-DM)', fontVariantNumeric: 'tabular-nums' }}>
                    {s.credits ? fmt(s.value) : s.value}
                  </span>
                  <span style={{ ...text13, fontSize: 11, lineHeight: '14px' }}>{s.hint}</span>
                </div>
              );
            })}
          </div>
          {data.stats.pending > 0 && (
            <span style={{ ...text13, lineHeight: '19px' }}>
              {t('settingsSections.referrals.stats.pendingNudge', { count: data.stats.pending, credits: fmt(nextReward) })}
            </span>
          )}
          <div
            className="flex justify-between"
            style={{ ...text13, fontSize: 12, lineHeight: '17px', gap: '6px 16px', flexWrap: 'wrap', paddingTop: 12, borderTop: '1px solid var(--B6-DM)' }}
          >
            <span>{t('settingsSections.referrals.stats.ladder', { firstMessage, headline })}</span>
            <span>{t('settingsSections.referrals.stats.cap', { total })}</span>
          </div>
        </SettingsCard>
      )}

      {/* 5 · Every invitee. */}
      {data && (
        <SettingsCard layout="stack" style={{ gap: 10 }}>
          <CardTitle title={t('settingsSections.referrals.invitees.title')} />
          {data.referrals.length === 0 ? (
            <span style={{ ...text13, lineHeight: '19px' }}>
              {t('settingsSections.referrals.invitees.empty')}
            </span>
          ) : (
            <div data-testid="referral-list">
              {pageRows.map((r) => (
                <div
                  key={r.id}
                  className="flex items-center"
                  style={{ padding: '10px 0', borderTop: '1px solid var(--B6-DM)', gap: 12 }}
                >
                  <div className="flex flex-col" style={{ minWidth: 0, flex: 1, gap: 2 }}>
                    <span className="truncate" style={{ ...text13, color: 'var(--G2-DM)', fontWeight: 500 }}>{r.invitee}</span>
                    <span style={{ ...text13, fontSize: 11, lineHeight: '14px' }}>{t('settingsSections.referrals.invitees.joined', { date: formatDate(r.signedUpAt) })}</span>
                  </div>
                  <span style={{ ...text13, fontSize: 12, flexShrink: 0, color: STATUS_COLOR[r.status] ?? 'var(--G1-DM)', textDecoration: r.status === 'reversed' ? 'line-through' : undefined }}>
                    {STATUS_LABEL[r.status] ? t(STATUS_LABEL[r.status]) : r.status}
                  </span>
                  <span style={{ ...text13, width: 64, textAlign: 'end', flexShrink: 0, color: r.rewardCredits > 0 ? 'var(--G3-DM)' : 'var(--G1-DM)', fontVariantNumeric: 'tabular-nums' }}>
                    {r.rewardCredits > 0 ? `+${fmt(r.rewardCredits)}` : '—'}
                  </span>
                </div>
              ))}
              {pageCount > 1 && (
                <div
                  data-testid="referral-pager"
                  className="flex items-center justify-between"
                  style={{ paddingTop: 10, borderTop: '1px solid var(--B6-DM)', gap: 12 }}
                >
                  <span style={{ ...text13, fontSize: 12, fontVariantNumeric: 'tabular-nums' }}>
                    {t('settingsSections.referrals.invitees.range', { start: pageStart + 1, end: pageStart + pageRows.length, total: invitees.length })}
                  </span>
                  <div className="flex items-center" style={{ gap: 6 }}>
                    <PagerButton label={t('settingsSections.referrals.invitees.previousPage')} disabled={currentPage === 0} onClick={() => setPage(currentPage - 1)}>
                      <ChevronLeft size={14} strokeWidth={2} aria-hidden />
                    </PagerButton>
                    <span style={{ ...text13, fontSize: 12, fontVariantNumeric: 'tabular-nums' }}>
                      {currentPage + 1} / {pageCount}
                    </span>
                    <PagerButton label={t('settingsSections.referrals.invitees.nextPage')} disabled={currentPage >= pageCount - 1} onClick={() => setPage(currentPage + 1)}>
                      <ChevronRight size={14} strokeWidth={2} aria-hidden />
                    </PagerButton>
                  </div>
                </div>
              )}
            </div>
          )}
        </SettingsCard>
      )}

      {/* 6 · Terms, and the same page in the dashboard. */}
      <div className="flex items-start justify-between" style={{ gap: '8px 16px', padding: '4px 4px 0', flexWrap: 'wrap' }}>
        <span style={{ ...text13, fontSize: 12, lineHeight: '18px', flex: '1 1 280px', minWidth: 0 }}>
          {t('settingsSections.referrals.terms', { firstMessage, headline, days: offer?.clawbackDays ?? 30 })}
        </span>
        <a
          href={referralPageUrl(data?.link)}
          target="_blank"
          rel="noopener noreferrer"
          className="inline-flex items-center shrink-0"
          style={{ ...text13, fontSize: 12, fontWeight: 500, gap: 4, color: 'var(--link)', textDecoration: 'none' }}
        >
          <Gift size={12} strokeWidth={1.8} aria-hidden /> {t('settingsSections.referrals.openInDashboard')}
          <ArrowUpRight size={12} strokeWidth={2} aria-hidden />
        </a>
      </div>
    </div>
  );
}
