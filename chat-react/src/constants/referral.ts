/**
 * Referral programme — the referrer earns 1,000 + 4,000 = 5,000 per referral, no yearly limit.
 *
 * The referrer earns FIRST_MESSAGE_REWARD_CREDITS when their invitee sends a first message, and
 * REFERRAL_REWARD_CREDITS once the invitee's first invoice on Standard or
 * above clears. The full panel (link, stats, history) lives in the dashboard;
 * the chat only links out to it, like the other hardcoded dashboard URLs
 * (see BUY_CREDITS_URL in components/modals/CreditsExhaustedModal.tsx).
 *
 * Copy is deliberately honest: the reward needs someone else to sign up AND
 * pay, so never call it "free credits".
 */
import { t as translate } from '../i18n';
import { isHandoffLocked } from '../utils/handoff';
import { isSubPermissionAvailable } from './panelCapabilities';
import { dashboardUrl } from '../utils/dashboardUrl';

export const REFERRAL_URL = 'https://app.wpos.ai/dashboard/settings/referrals';

/**
 * The Referrals page on the SAME dashboard the invite link points at. The
 * backend builds the link from its own environment's dashboard (local, dev,
 * beta or production), so its origin is the right host for this page too;
 * with no link it falls back to this environment's dashboard (dashboardUrl).
 */
export function referralPageUrl(link?: string | null): string {
  if (link) {
    try {
      return `${new URL(link).origin}/dashboard/settings/referrals`;
    } catch { /* not a URL — fall back to production */ }
  }
  return dashboardUrl('/dashboard/settings/referrals');
}

export const REFERRAL_REWARD_CREDITS = 4000;
/** The invitee gets nothing from a referral; the referrer earns this for their first message. */
export const FIRST_MESSAGE_REWARD_CREDITS = 1000;
/** First message + paid plan — the headline number. */
export const REFERRAL_TOTAL_CREDITS = FIRST_MESSAGE_REWARD_CREDITS + REFERRAL_REWARD_CREDITS;

/** The left-rail card only shows once the balance drops below this. */
export const REFERRAL_CARD_CREDIT_THRESHOLD = 500;

const fmt = (n: number) => n.toLocaleString('en-US');

export const REFERRAL_COPY = {
  /** Left-rail card title. */
  cardTitle: `Get ${fmt(REFERRAL_TOTAL_CREDITS)} credits`,
  /** Left-rail card subline — the task. */
  cardSub: 'Invite anyone',
  /** Out-of-credits modal secondary action, in the current UI language. */
  get exhaustedAction(): string {
    return translate('referral.exhaustedAction', { credits: fmt(REFERRAL_TOTAL_CREDITS) });
  },
};

/* One line for X: short, no dashes, the link rides as its own param. */
const SHARE_TEXT =
  'I build my WordPress site with WPOS. Describe a page and its agent builds it live. ' +
  'Try it with my link:';

/* The email reads like a note from a friend, not a status post: greeting,
   two short paragraphs, the link on its own line, a sign-off. Kept word for
   word in step with the dashboard's copy (user-app src/lib/referrals.ts). */
const EMAIL_SUBJECT = 'Try WPOS for your WordPress site';

function emailBody(link: string): string {
  return [
    'Hi,',
    '',
    'I have been building my WordPress site with WPOS and thought you might like it too.',
    '',
    'You describe the page you want in plain words, and the WPOS agent builds it live on your site while you watch.',
    '',
    'You can sign up with my link here:',
    link,
    '',
    'Cheers',
  ].join('\n');
}

/**
 * Pre-filled share intents, same wording as the dashboard's. The link is
 * encoded so its own ?ref= survives inside the intent URL. Opened in a new
 * tab; nothing is posted on the owner's behalf.
 */
export function shareUrls(link: string): Record<'x' | 'linkedin' | 'email' | 'gmail', string> {
  const text = encodeURIComponent(SHARE_TEXT);
  const url = encodeURIComponent(link);
  const subject = encodeURIComponent(EMAIL_SUBJECT);
  const body = encodeURIComponent(emailBody(link));
  return {
    x: `https://twitter.com/intent/tweet?text=${text}&url=${url}`,
    linkedin: `https://www.linkedin.com/sharing/share-offsite/?url=${url}`,
    email: `mailto:?subject=${subject}&body=${body}`,
    /* Fallback when no desktop mail app claims mailto: — the link is a silent no-op. */
    gmail: `https://mail.google.com/mail/?view=cm&fs=1&su=${subject}&body=${body}`,
  };
}

/**
 * "Every referral earns 4,000 credits" (or a multi-rung sentence) — the ladder
 * the backend returns, as a sentence.
 */
export function ladderSentence(ladder: { upTo: number | null; credits: number }[]): string {
  const ordinal = (n: number) => {
    const s = ['th', 'st', 'nd', 'rd'];
    const v = n % 100;
    return n + (s[(v - 20) % 10] || s[v] || s[0]);
  };
  return ladder
    .map((rung, i) => {
      const from = i === 0 ? 1 : (ladder[i - 1].upTo ?? 0) + 1;
      const credits = fmt(rung.credits);
      if (i === 0) return rung.upTo ? `Referrals ${from}–${rung.upTo} earn ${credits} credits each` : `Every referral earns ${credits} credits`;
      return rung.upTo ? `${from}–${rung.upTo}: ${credits}` : `from the ${ordinal(from)}, ${credits}`;
    })
    .join(' · ');
}

/** Open the dashboard referrals page in a new tab. */
export function openReferrals(): void {
  window.open(dashboardUrl('/dashboard/settings/referrals'), '_blank', 'noopener');
}

/** The two flags the referral gates read. useMemberPermissions() satisfies it. */
export interface ReferralFlags {
  memberRole?: string;
  canViewReferrals?: string;
  canShareReferrals?: string;
}

function referralFlags(live?: ReferralFlags): ReferralFlags {
  if (live) return live;
  const cfg = typeof window !== 'undefined' ? (window.wposConfig ?? window.wpchatNext) : undefined;
  return cfg ?? {};
}

/**
 * Whether the current viewer should see referral prompts.
 *
 * Follows the `referrals.view` grant: owner-only by default, and a manager or
 * operator the owner has given it sees the WORKSPACE's programme (rewards
 * still land on the account). '' — not known yet — falls back to the role, so
 * the owner and a cold start see it and members do not. Nobody behind a
 * handover sees it unless the agency grants it (Handoff → Settings →
 * Referrals, off by default): a client must not be handed the agency's invite
 * link by accident.
 *
 * One gate for every surface — rail card, modal action, Settings tab. Pass the
 * live flags from useMemberPermissions() where a component has them, so a
 * grant switched on or off shows up without a reload.
 */
export function canSeeReferrals(live?: ReferralFlags): boolean {
  if (isHandoffLocked() && !isSubPermissionAvailable('settings.referrals')) return false;
  const flags = referralFlags(live);
  if (flags.canViewReferrals === '1') return true;
  if (flags.canViewReferrals === '0') return false;
  const role = flags.memberRole || '';
  return role === '' || role === 'owner';
}

/**
 * Whether the viewer may copy or share the invite link (`referrals.share`).
 * Same fallback as canSeeReferrals. The backend also withholds the link from
 * /referrals/site-summary without it, so this only decides what is drawn.
 */
export function canShareReferrals(live?: ReferralFlags): boolean {
  if (!canSeeReferrals(live)) return false;
  const flags = referralFlags(live);
  if (flags.canShareReferrals === '1') return true;
  if (flags.canShareReferrals === '0') return false;
  const role = flags.memberRole || '';
  return role === '' || role === 'owner';
}
