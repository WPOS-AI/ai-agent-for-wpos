/**
 * Settings → Referrals in the plugin.
 *
 * The tab shows the owner's real invite link from the backend and the six
 * numbers. What matters:
 *  - the link shown and copied is exactly the backend's (a stale or rebuilt
 *    link would credit nobody),
 *  - a copy counts toward "Invites sent" — optimistically, and a failed count
 *    never blocks the copy,
 *  - a backend failure says so and offers a retry instead of an empty tab,
 *  - the pending nudge appears only when someone is actually on trial,
 *  - the tab's gate: owners (or an unknown role on cold start) only.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import type { SiteReferralSummary } from '../../services/api';
// `?raw` rather than node:fs: this tsconfig carries Vite's types, not Node's
import src from './ReferralsContent.tsx?raw';

const api = vi.hoisted(() => ({ getSummary: vi.fn(), recordShare: vi.fn() }));
const clip = vi.hoisted(() => ({ copyToClipboard: vi.fn() }));

vi.mock('../../services/api', async (importOriginal) => {
  const real = await importOriginal<typeof import('../../services/api')>();
  return { ...real, referralsApi: api };
});
vi.mock('../../utils/clipboard', () => clip);

import { ReferralsContent } from './ReferralsContent';
import { canSeeReferrals, canShareReferrals, ladderSentence, REFERRAL_URL, referralPageUrl, shareUrls } from '../../constants/referral';

const LINK = 'https://app.wpos.ai/signup?ref=k7mq2vxp';
const summary = (over: Partial<SiteReferralSummary> = {}): SiteReferralSummary => ({
  code: 'k7mq2vxp',
  link: LINK,
  qrSvg: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 29 29"><path d="M0 0h7v7H0z"/></svg>',
  offer: {
    inviteeBonusCredits: 500,
    firstMessageRewardCredits: 1000,
    referrerRewardCredits: 4000,
    ladder: [{ upTo: null, credits: 4000 }],
    clawbackDays: 30,
  },
  stats: { invitesSent: 3, signedUp: 2, buildingNow: 1, pending: 1, converted: 1, creditsEarned: 2500 },
  nextReward: { credits: 4000, capped: false },
  referrals: [
    { id: 'r1', invitee: 'Sara (sa•••@studio.io)', status: 'trialing', rewardCredits: 0, signedUpAt: '2026-09-20T00:00:00Z' },
    { id: 'r2', invitee: 'Priya (pr•••@bloom.co)', status: 'rewarded', rewardCredits: 2500, signedUpAt: '2026-09-01T00:00:00Z' },
  ],
  ...over,
});

const flush = () => act(async () => { await new Promise((r) => setTimeout(r, 0)); });

beforeEach(() => {
  api.getSummary.mockReset();
  api.recordShare.mockReset().mockResolvedValue(undefined);
  clip.copyToClipboard.mockReset().mockResolvedValue(true);
});
afterEach(() => {
  cleanup();
  window.wposConfig = undefined;
});

describe('ReferralsContent', () => {
  it('shows the backend link, the offer and the six numbers', async () => {
    api.getSummary.mockResolvedValue(summary());
    render(<ReferralsContent />);
    await flush();
    expect(screen.getByTestId('referral-link').textContent).toBe(LINK);
    expect(screen.getByText('Get 5,000 credits per referral')).toBeTruthy();
    expect(screen.getByText('Invite anyone. Get 5,000 credits.')).toBeTruthy();
    const stats = screen.getByTestId('referral-stats').textContent || '';
    for (const label of ['Invites sent', 'Signed up', 'Building now', 'Pending: on trial', 'Converted to paid', 'Credits earned']) {
      expect(stats, `missing "${label}"`).toContain(label);
    }
    expect(stats).toContain('2,500');
    expect(screen.queryByText(/free credits/i), 'never promise free credits').toBeNull();
  });

  it('copies exactly the backend link without counting it as an invite', async () => {
    api.getSummary.mockResolvedValue(summary());
    render(<ReferralsContent />);
    await flush();
    await act(async () => { fireEvent.click(screen.getByRole('button', { name: /Copy link/ })); });
    expect(clip.copyToClipboard).toHaveBeenCalledWith(LINK);
    expect(api.recordShare).not.toHaveBeenCalled();
    expect(screen.getByRole('button', { name: /Copied/ })).toBeTruthy();
    expect(screen.getByTestId('referral-stats').textContent, 'copy is not an invite').toContain('Invites sent3');
  });

  it('copies the bare referral code with its own button', async () => {
    api.getSummary.mockResolvedValue(summary());
    render(<ReferralsContent />);
    await flush();
    await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Copy referral code' })); });
    expect(clip.copyToClipboard).toHaveBeenCalledWith('K7MQ2VXP');
    expect(screen.getByRole('button', { name: 'Copy referral code' }).textContent).toBe('Copied');
  });

  it('Email falls back to Gmail compose when no mail app takes over', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout'] });
    const open = vi.spyOn(window, 'open').mockReturnValue(null);
    vi.spyOn(document, 'hasFocus').mockReturnValue(true);
    api.getSummary.mockResolvedValue(summary());
    render(<ReferralsContent />);
    await act(async () => { await vi.runAllTimersAsync(); });
    fireEvent.click(screen.getByRole('link', { name: /Email/ }));
    expect(api.recordShare).toHaveBeenCalledWith('email');
    act(() => { vi.advanceTimersByTime(900); });
    expect(open).toHaveBeenCalledWith(shareUrls(LINK).gmail, '_blank', 'noopener,noreferrer');
    vi.useRealTimers();
    vi.restoreAllMocks();
  });

  it('a failed copy is not counted', async () => {
    api.getSummary.mockResolvedValue(summary());
    clip.copyToClipboard.mockResolvedValue(false);
    render(<ReferralsContent />);
    await flush();
    await act(async () => { fireEvent.click(screen.getByRole('button', { name: /Copy link/ })); });
    expect(api.recordShare).not.toHaveBeenCalled();
  });

  it('nudges about invitees on trial only when there are some', async () => {
    api.getSummary.mockResolvedValue(summary());
    render(<ReferralsContent />);
    await flush();
    expect(screen.getByText(/in their trial — a nudge now is worth 4,000 credits/)).toBeTruthy();
    cleanup();
    api.getSummary.mockResolvedValue(summary({ stats: { ...summary().stats, pending: 0 } }));
    render(<ReferralsContent />);
    await flush();
    expect(screen.queryByText(/a nudge now/)).toBeNull();
  });

  it('a backend failure is stated, with a working retry', async () => {
    api.getSummary.mockRejectedValueOnce(new Error('Referrals belong to the workspace owner'));
    render(<ReferralsContent />);
    await flush();
    expect(screen.getByText('Referrals belong to the workspace owner')).toBeTruthy();
    expect((screen.getByRole('button', { name: /Copy link/ }) as HTMLButtonElement).disabled, 'nothing to copy').toBe(true);
    api.getSummary.mockResolvedValue(summary());
    await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Retry' })); });
    await flush();
    expect(screen.getByTestId('referral-link').textContent).toBe(LINK);
  });

  it('has everything the dashboard page has: share intents, QR, steps, ladder, full list', async () => {
    api.getSummary.mockResolvedValue(summary());
    render(<ReferralsContent />);
    await flush();
    const urls = shareUrls(LINK);
    expect(screen.getByRole('link', { name: /Post on X/ }).getAttribute('href')).toBe(urls.x);
    expect(screen.getByRole('link', { name: /LinkedIn/ }).getAttribute('href')).toBe(urls.linkedin);
    expect(screen.getByRole('link', { name: /Email/ }).getAttribute('href')).toBe(urls.email);
    expect(screen.getByTestId('referral-qr').innerHTML).toContain('<svg');
    expect(screen.getByText('Scan to join')).toBeTruthy();
    expect(screen.getByTestId('referral-code').textContent, 'the bare code, for people who type it').toBe('K7MQ2VXP');
    expect(screen.getByRole('link', { name: /Download QR/ }).getAttribute('download')).toBe('wpos-invite-qr.svg');
    for (const step of ['Share your link', 'They sign up and start', 'They go paid']) expect(screen.getByText(step)).toBeTruthy();
    expect(screen.getByText('1,000 on their first message + 4,000 when they go paid')).toBeTruthy();
    expect(screen.getByText('5,000 credits per referral · no limit')).toBeTruthy();
    expect(screen.queryByText(/this year|a year|annual/i), 'no yearly limit anywhere').toBeNull();
    const list = screen.getByTestId('referral-list').textContent || '';
    expect(list).toContain('Sara (sa•••@studio.io)');
    expect(list).toContain('Pending: on trial');
    expect(list).toContain('+2,500');
    expect(screen.getByRole('link', { name: /Open in dashboard/ }).getAttribute('href')).toBe(REFERRAL_URL);
  });

  it('every share channel counts toward "Invites sent"', async () => {
    api.getSummary.mockResolvedValue(summary());
    render(<ReferralsContent />);
    await flush();
    for (const name of [/Post on X/, /LinkedIn/, /Email/, /Download QR/]) {
      const a = screen.getByRole('link', { name });
      a.addEventListener('click', (e) => e.preventDefault(), { once: true });
      fireEvent.click(a);
    }
    expect(api.recordShare.mock.calls.map((c) => c[0])).toEqual(['x', 'linkedin', 'email', 'qr']);
    expect(screen.getByTestId('referral-stats').textContent).toContain('Invites sent7');
  });

  it('a missing QR drops only the QR, not the tab', async () => {
    api.getSummary.mockResolvedValue(summary({ qrSvg: null }));
    render(<ReferralsContent />);
    await flush();
    expect(screen.queryByTestId('referral-qr')).toBeNull();
    expect(screen.getByTestId('referral-link').textContent).toBe(LINK);
  });

  it('"Open in dashboard" goes to the same environment as the invite link', async () => {
    const local = 'http://localhost:3001/signup?ref=k7mq2vxp';
    api.getSummary.mockResolvedValue(summary({ link: local }));
    render(<ReferralsContent />);
    await flush();
    expect(screen.getByTestId('referral-link').textContent).toBe(local);
    expect(screen.getByRole('link', { name: /Open in dashboard/ }).getAttribute('href'))
      .toBe('http://localhost:3001/dashboard/settings/referrals');
  });

  it('an empty programme says what will appear, not a blank card', async () => {
    api.getSummary.mockResolvedValue(summary({ referrals: [] }));
    render(<ReferralsContent />);
    await flush();
    expect(screen.getByText(/No invitees yet/)).toBeTruthy();
  });
});

describe('share helpers', () => {
  it('keep the link — ?ref= included — intact inside each intent', () => {
    const urls = shareUrls(LINK);
    expect(new URL(urls.x).searchParams.get('url')).toBe(LINK);
    expect(new URL(urls.linkedin).searchParams.get('url')).toBe(LINK);
    expect(decodeURIComponent(urls.email)).toContain(LINK);
    expect(decodeURIComponent(urls.x).toLowerCase()).not.toContain('free credits');
  });
  it('the referrals page follows the link host, production only as a fallback', () => {
    expect(referralPageUrl('https://beta.app.wpos.ai/signup?ref=x')).toBe('https://beta.app.wpos.ai/dashboard/settings/referrals');
    expect(referralPageUrl('https://dev.app.wpcursor.com/signup?ref=x')).toBe('https://dev.app.wpcursor.com/dashboard/settings/referrals');
    expect(referralPageUrl(null)).toBe(REFERRAL_URL);
    expect(referralPageUrl('not a url')).toBe(REFERRAL_URL);
  });
  it('ladder reads as a sentence', () => {
    expect(ladderSentence([{ upTo: 3, credits: 2500 }, { upTo: null, credits: 3500 }])).toBe('Referrals 1–3 earn 2,500 credits each · from the 4th, 3,500');
    expect(ladderSentence([{ upTo: null, credits: 2500 }])).toBe('Every referral earns 2,500 credits');
  });
});

describe('the Referrals tab gate', () => {
  it('owners and the cold-start unknown role see it; members do not', () => {
    window.wposConfig = { memberRole: 'owner' } as typeof window.wposConfig;
    expect(canSeeReferrals()).toBe(true);
    window.wposConfig = { memberRole: '' } as typeof window.wposConfig;
    expect(canSeeReferrals()).toBe(true);
    for (const role of ['manager', 'operator']) {
      window.wposConfig = { memberRole: role } as typeof window.wposConfig;
      expect(canSeeReferrals(), role).toBe(false);
    }
  });
});

describe('ReferralsContent invitee pagination', () => {
  const many = (n: number) => Array.from({ length: n }, (_, i) => ({
    id: `r${i + 1}`, invitee: `Invitee ${i + 1}`, status: 'signed_up' as const, rewardCredits: 0, signedUpAt: '2026-09-01T00:00:00Z',
  }));
  const rows = () => (screen.getByTestId('referral-list').textContent || '').match(/Invitee \d+/g) ?? [];

  it('shows no pager with 6 or fewer invitees', async () => {
    api.getSummary.mockResolvedValue(summary({ referrals: many(6) }));
    render(<ReferralsContent />);
    await flush();
    expect(rows()).toHaveLength(6);
    expect(screen.queryByTestId('referral-pager')).toBeNull();
  });

  it('pages 6 at a time after that', async () => {
    api.getSummary.mockResolvedValue(summary({ referrals: many(14) }));
    render(<ReferralsContent />);
    await flush();
    expect(rows()).toEqual(['Invitee 1', 'Invitee 2', 'Invitee 3', 'Invitee 4', 'Invitee 5', 'Invitee 6']);
    expect(screen.getByTestId('referral-pager').textContent).toContain('1–6 of 14');
    expect(screen.getByLabelText('Previous page').getAttribute('aria-disabled')).toBe('true');

    fireEvent.click(screen.getByLabelText('Next page'));
    expect(rows()[0]).toBe('Invitee 7');
    fireEvent.click(screen.getByLabelText('Next page'));
    expect(rows()).toEqual(['Invitee 13', 'Invitee 14']);
    expect(screen.getByTestId('referral-pager').textContent).toContain('13–14 of 14');
    expect(screen.getByLabelText('Next page').getAttribute('aria-disabled')).toBe('true');

    fireEvent.click(screen.getByLabelText('Previous page'));
    expect(rows()[0]).toBe('Invitee 7');
  });
});

describe('referral grants (referrals.view / referrals.share)', () => {
  it('lets a member the owner granted see it, and follows a revoke', () => {
    window.wposConfig = { memberRole: 'operator', canViewReferrals: '1', canShareReferrals: '0' } as typeof window.wposConfig;
    expect(canSeeReferrals()).toBe(true);
    expect(canShareReferrals()).toBe(false);
    expect(canSeeReferrals({ memberRole: 'operator', canViewReferrals: '0' })).toBe(false);
    expect(canShareReferrals({ memberRole: 'manager', canViewReferrals: '1', canShareReferrals: '1' })).toBe(true);
  });

  it('falls back to the role while the grant is not known', () => {
    expect(canSeeReferrals({ memberRole: 'manager', canViewReferrals: '' })).toBe(false);
    expect(canSeeReferrals({ memberRole: 'owner', canViewReferrals: '' })).toBe(true);
    expect(canShareReferrals({ memberRole: '', canViewReferrals: '', canShareReferrals: '' })).toBe(true);
  });

  it('never shares without view', () => {
    expect(canShareReferrals({ memberRole: 'manager', canViewReferrals: '0', canShareReferrals: '1' })).toBe(false);
  });

  it('shows the numbers but not the link when sharing is withheld', async () => {
    api.getSummary.mockResolvedValue(summary({ code: null, link: null, qrSvg: null, canShare: false }));
    render(<ReferralsContent />);
    await flush();
    expect(screen.getByTestId('referral-share-withheld')).toBeTruthy();
    expect(screen.queryByTestId('referral-link')).toBeNull();
    expect(screen.queryByTestId('referral-qr')).toBeNull();
    expect(screen.queryByRole('button', { name: /Copy link/ })).toBeNull();
    expect(screen.getByTestId('referral-stats').textContent).toContain('Invites sent');
  });
});

describe('the Copy link button answers the pointer as clearly as its neighbours', () => {
  it('has no 10% opacity hover; its hover moves the fill and adds a ring', () => {
    expect(src).not.toContain('hover:opacity-90');
    expect(src).toMatch(/\.ref-copy-btn:not\(:disabled\):hover[\s\S]*color-mix\(in srgb, var\(--btn-primary-bg\) 78%, var\(--btn-primary-text\)\)/);
    expect(src).toMatch(/\.ref-copy-btn:not\(:disabled\):hover[\s\S]*box-shadow: 0 0 0 3px/);
  });
});
