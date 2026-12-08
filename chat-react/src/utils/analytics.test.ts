import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import {
  schedulePostHogLoad,
  cancelPostHogLoad,
  initAnalytics,
  __resetPostHogLoadForTests,
  POSTHOG_SDK_DELAY_MS,
  scrubSecrets,
  phBeforeSend,
  flushEarlyErrors,
  captureBugReported,
  applyAnalyticsTier,
  setAnalyticsEnabled,
  isAnalyticsEnabled,
  trackEvent,
} from './analytics';
import { _resetConsoleLogs, installConsoleCapture, takeEarlyErrors } from '../services/consoleCapture';

describe('schedulePostHogLoad', () => {
  const w = window as any;

  beforeEach(() => {
    vi.useFakeTimers();
    // Analytics is opt-in: these cover the load path after the admin said yes.
    w.wposConfig = { analyticsEnabled: '1' };
    __resetPostHogLoadForTests();
    initAnalytics(() => {});
    w.__loadPostHog = vi.fn();
  });
  afterEach(() => {
    vi.useRealTimers();
    delete w.__loadPostHog; delete w.__startPostHogRecording; delete w.__stopPostHogRecording;
    delete w.wposConfig; delete w.__wpcAnalyticsEnabled;
    __resetPostHogLoadForTests();
  });

  it('loads nothing when the admin has not opted in (unset means off)', () => {
    w.wposConfig = {};
    __resetPostHogLoadForTests();
    schedulePostHogLoad();
    vi.advanceTimersByTime(POSTHOG_SDK_DELAY_MS * 2);
    expect(w.__loadPostHog).not.toHaveBeenCalled();
  });

  it('loads the SDK once, after the short delay', () => {
    schedulePostHogLoad();
    vi.advanceTimersByTime(POSTHOG_SDK_DELAY_MS - 1);
    expect(w.__loadPostHog).not.toHaveBeenCalled();
    vi.advanceTimersByTime(2);
    expect(w.__loadPostHog).toHaveBeenCalledTimes(1);
    expect(w.__loadPostHog).toHaveBeenCalledWith(flushEarlyErrors);
  });

  it('a reconnect reschedules rather than loading twice', () => {
    schedulePostHogLoad();
    vi.advanceTimersByTime(POSTHOG_SDK_DELAY_MS / 2);
    schedulePostHogLoad();
    vi.advanceTimersByTime(POSTHOG_SDK_DELAY_MS * 2);
    expect(w.__loadPostHog).toHaveBeenCalledTimes(1);
  });

  it('does nothing when the loader is absent (analytics disabled)', () => {
    delete w.__loadPostHog;
    expect(() => { schedulePostHogLoad(); vi.advanceTimersByTime(POSTHOG_SDK_DELAY_MS * 2); }).not.toThrow();
  });

  it('cancelPostHogLoad cancels a pending load', () => {
    schedulePostHogLoad();
    cancelPostHogLoad();
    vi.advanceTimersByTime(POSTHOG_SDK_DELAY_MS * 2);
    expect(w.__loadPostHog).not.toHaveBeenCalled();
  });

  it('turning analytics off cancels a pending load; no load is scheduled while off', () => {
    schedulePostHogLoad();
    setAnalyticsEnabled(false);
    vi.advanceTimersByTime(POSTHOG_SDK_DELAY_MS * 2);
    expect(w.__loadPostHog).not.toHaveBeenCalled();
    schedulePostHogLoad();
    vi.advanceTimersByTime(POSTHOG_SDK_DELAY_MS * 2);
    expect(w.__loadPostHog).not.toHaveBeenCalled();
  });

  it('turning it back on loads the SDK without a reload (after the socket authenticated)', () => {
    schedulePostHogLoad();
    setAnalyticsEnabled(false);
    vi.advanceTimersByTime(POSTHOG_SDK_DELAY_MS * 2);
    setAnalyticsEnabled(true);
    vi.advanceTimersByTime(POSTHOG_SDK_DELAY_MS + 1);
    expect(w.__loadPostHog).toHaveBeenCalledTimes(1);
  });

  it('switching on before the socket authenticated loads nothing (the connected handler does)', () => {
    __resetPostHogLoadForTests();
    setAnalyticsEnabled(false);
    setAnalyticsEnabled(true);
    vi.advanceTimersByTime(POSTHOG_SDK_DELAY_MS * 2);
    expect(w.__loadPostHog).not.toHaveBeenCalled();
  });

  it('never starts a screen recording', () => {
    w.__startPostHogRecording = vi.fn(() => true);
    schedulePostHogLoad();
    vi.advanceTimersByTime(60_000);
    expect(w.__startPostHogRecording).not.toHaveBeenCalled();
  });
});

describe('error tracking', () => {
  const w = window as any;
  beforeEach(() => {
    w.wposConfig = { analyticsEnabled: '1' }; // opted in
    __resetPostHogLoadForTests();
  });
  afterEach(() => {
    delete w.posthog; delete w.wposConfig;
    __resetPostHogLoadForTests();
    _resetConsoleLogs();
  });

  it('without opt-in, before_send drops events and nothing is captured', () => {
    delete w.wposConfig;
    __resetPostHogLoadForTests();
    expect(phBeforeSend({ event: 'x', properties: {} })).toBeNull();
    const capture = vi.fn();
    w.posthog = { __loaded: true, capture };
    captureBugReported({ ticket_id: '1' });
    expect(capture).not.toHaveBeenCalled();
  });

  it('scrubs bearer tokens, JWTs, key=value secrets and long opaque keys', () => {
    const out = scrubSecrets(
      'Authorization: Bearer abc.def-123 at /wp-json/x?key=hunter2&page=2 '
      + 'jwt eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.sig '
      + 'license 0123456789abcdef0123456789abcdef01',
    );
    expect(out).not.toMatch(/abc\.def-123|hunter2|eyJhbGci|0123456789abcdef0123456789abcdef01/);
    expect(out).toContain('key=[redacted]');
    expect(out).toContain('page=2');
  });

  it('also removes emails and invite/transfer paths, keeps the text after a token= and UUID ids', () => {
    const uuid = '0190a1b2-c3d4-4e5f-8a9b-0c1d2e3f4a5b';
    const out = scrubSecrets(`failed for bob@client.com at /invite/abc123 GET /x?loginToken=zzz&page=2 site ${uuid}\n    at f (/app/x.js:1:1)`);
    expect(out).not.toMatch(/bob@client\.com|abc123|zzz/);
    expect(out).toContain('/invite/[REDACTED]');
    expect(out).toContain('page=2');
    expect(out).toContain(uuid);
    expect(out).toContain('at f (/app/x.js:1:1)');
  });

  it('leaves ordinary error text alone', () => {
    expect(scrubSecrets("Cannot read properties of undefined (reading 'id')"))
      .toBe("Cannot read properties of undefined (reading 'id')");
  });

  it('before_send scrubs $exception events and passes every other event through untouched', () => {
    const ex = phBeforeSend({
      event: '$exception',
      properties: { $exception_list: [{ type: 'Error', value: 'failed ?token=s3cr3tvalue' }] },
    });
    expect((ex!.properties!.$exception_list as any)[0].value).toBe('failed ?token=[redacted]');

    const other = { event: 'fe_recording_started', properties: { note: 'token=keep-as-is' } };
    expect(phBeforeSend(other)).toBe(other);
    expect(other.properties.note).toBe('token=keep-as-is');
    expect(phBeforeSend(null)).toBeNull();
  });

  it('before_send also cleans dynamic URL properties and the person-profile sets', () => {
    const e = phBeforeSend({
      event: '$pageview',
      properties: { $session_entry_url: 'https://app.wpos.ai/email-verified?email=a%40b.co&loginToken=abc' },
      $set: { $initial_current_url: 'https://app.wpos.ai/signup?invite=pil_1' },
      $set_once: { $initial_referrer: 'https://x.io/?token=t' },
    });
    expect(e!.properties!.$session_entry_url).toBe('https://app.wpos.ai/email-verified?email=[REDACTED]&loginToken=[REDACTED]');
    expect(e!.$set!.$initial_current_url).toBe('https://app.wpos.ai/signup?invite=[REDACTED]');
    expect(e!.$set_once!.$initial_referrer).toBe('https://x.io/?token=[REDACTED]');
  });

  it('before_send redacts secrets in $current_url and $referrer on every event', () => {
    const e = phBeforeSend({
      event: '$pageview',
      properties: {
        $current_url: 'https://site.com/wp-admin/admin.php?page=chat&token=abc123&API_KEY=k1#license=l9',
        $referrer: 'https://other.io/?auth=a1&secret=s1&key=k2&keep=ok',
        other: 'x',
      },
    });
    expect(e!.properties).toEqual({
      $current_url: 'https://site.com/wp-admin/admin.php?page=chat&token=[REDACTED]&API_KEY=[REDACTED]#license=[REDACTED]',
      $referrer: 'https://other.io/?auth=[REDACTED]&secret=[REDACTED]&key=[REDACTED]&keep=ok',
      other: 'x',
    });
    // Missing, non-string and secret-free values are left alone.
    const plain = phBeforeSend({ event: 'x', properties: { $current_url: 'https://a.io/p?tab=1', $referrer: undefined } });
    expect(plain!.properties).toEqual({ $current_url: 'https://a.io/p?tab=1', $referrer: undefined });
    expect(phBeforeSend({ event: 'x' })).toEqual({ event: 'x' });
  });

  it('flushes errors held before the SDK loaded into captureException', () => {
    installConsoleCapture();
    const err = new Error('before sdk');
    window.dispatchEvent(new ErrorEvent('error', { error: err }));
    const captureException = vi.fn();
    w.posthog = { __loaded: true, captureException };
    flushEarlyErrors();
    expect(captureException).toHaveBeenCalledWith(err, { before_sdk_loaded: true });
    expect(takeEarlyErrors()).toEqual([]);
  });

  it('captures bug_reported only when the SDK is loaded', () => {
    captureBugReported({ ticket_id: '1' }); // no SDK: no throw
    const capture = vi.fn();
    w.posthog = { __loaded: true, capture };
    captureBugReported({ ticket_id: '1', has_replay: true });
    expect(capture).toHaveBeenCalledWith('bug_reported', { ticket_id: '1', has_replay: true });
  });
});

// Prod, beta and dev shared one PostHog project with every event saying
// "production". The backend now names its deployment in 'connected'.
describe('applyAnalyticsTier', () => {
  const w = window as unknown as { __wpcPostHogKey?: string; __wpcPostHogEnv?: string; posthog?: any };
  afterEach(() => { delete w.__wpcPostHogKey; delete w.__wpcPostHogEnv; delete w.posthog; });

  it('keeps the key and environment for the loader when the SDK is not loaded yet', () => {
    applyAnalyticsTier({ analyticsKey: 'phc_abcdefghijklmnopqrstuvwxyz', analyticsEnv: 'beta' });
    expect(w.__wpcPostHogKey).toBe('phc_abcdefghijklmnopqrstuvwxyz');
    expect(w.__wpcPostHogEnv).toBe('beta');
  });

  it('registers the environment on a loaded SDK', () => {
    const register = vi.fn();
    w.posthog = { __loaded: true, register };
    applyAnalyticsTier({ analyticsEnv: 'development' });
    expect(register).toHaveBeenCalledWith({ environment: 'development' });
  });

  it('ignores malformed values and an older backend that sends none', () => {
    const register = vi.fn();
    w.posthog = { __loaded: true, register };
    applyAnalyticsTier({ analyticsKey: 'not-a-key', analyticsEnv: 'Beta; drop' });
    applyAnalyticsTier({});
    applyAnalyticsTier(null);
    expect(w.__wpcPostHogKey).toBeUndefined();
    expect(w.__wpcPostHogEnv).toBeUndefined();
    expect(register).not.toHaveBeenCalled();
  });
});

describe('analytics consent (Settings toggle)', () => {
  const w = window as any;
  let sent: Array<Record<string, unknown>>;

  beforeEach(() => {
    vi.useFakeTimers();
    delete w.wposConfig; delete w.wpchatNext;
    __resetPostHogLoadForTests();
    sent = [];
    initAnalytics((m) => { sent.push(m); });
    w.__loadPostHog = vi.fn();
  });
  afterEach(() => {
    vi.useRealTimers();
    delete w.posthog; delete w.__loadPostHog; delete w.wposConfig; delete w.__wpcAnalyticsEnabled;
    __resetPostHogLoadForTests();
    _resetConsoleLogs();
  });

  const loadedPostHog = (optedOut = false) => {
    let out = optedOut;
    const ph = {
      __loaded: true,
      capture: vi.fn(),
      captureException: vi.fn(),
      opt_out_capturing: vi.fn(() => { out = true; }),
      opt_in_capturing: vi.fn(() => { out = false; }),
      has_opted_out_capturing: vi.fn(() => out),
    };
    w.posthog = ph;
    return ph;
  };

  it("reads the page config's '1' / '0' strings (not just booleans)", () => {
    w.wposConfig = { analyticsEnabled: '0' };
    __resetPostHogLoadForTests();
    expect(isAnalyticsEnabled()).toBe(false);
    w.wposConfig = { analyticsEnabled: '1' };
    __resetPostHogLoadForTests();
    expect(isAnalyticsEnabled()).toBe(true);
    // Opt-in: no value (or any other value) means off.
    w.wposConfig = {};
    __resetPostHogLoadForTests();
    expect(isAnalyticsEnabled()).toBe(false);
    w.wposConfig = { analyticsEnabled: 'yes' };
    __resetPostHogLoadForTests();
    expect(isAnalyticsEnabled()).toBe(false);
    // The legacy config name is still read.
    delete w.wposConfig;
    w.wpchatNext = { analyticsEnabled: true };
    __resetPostHogLoadForTests();
    expect(isAnalyticsEnabled()).toBe(true);
    delete w.wpchatNext;
  });

  it('with no consent recorded, relayed events are not sent', () => {
    trackEvent('a');
    expect(sent.filter((m) => m.type === 'track_event')).toHaveLength(0);
  });

  it('OFF: relayed events stop at once, and ON brings them back', () => {
    setAnalyticsEnabled(true);
    trackEvent('a');
    expect(sent.filter((m) => m.type === 'track_event')).toHaveLength(1);
    setAnalyticsEnabled(false);
    trackEvent('b');
    expect(sent.filter((m) => m.type === 'track_event')).toHaveLength(1);
    setAnalyticsEnabled(true);
    trackEvent('c');
    expect(sent.filter((m) => m.type === 'track_event')).toHaveLength(2);
  });

  it('tells the backend each change, so server-side events follow too', () => {
    setAnalyticsEnabled(false);
    setAnalyticsEnabled(true);
    expect(sent.filter((m) => m.type === 'set_analytics_consent')).toEqual([
      { type: 'set_analytics_consent', enabled: false },
      { type: 'set_analytics_consent', enabled: true },
    ]);
  });

  it('keeps the page config in step, so a reconnect authenticates with the latest choice', () => {
    w.wposConfig = { analyticsEnabled: '1' };
    __resetPostHogLoadForTests();
    setAnalyticsEnabled(false);
    expect(w.wposConfig.analyticsEnabled).toBe(false);
    expect(w.__wpcAnalyticsEnabled).toBe(false);
    setAnalyticsEnabled(true);
    expect(w.wposConfig.analyticsEnabled).toBe(true);
  });

  it('OFF stops a loaded SDK (events, page-leave, errors); ON resumes it without a new $opt_in event', () => {
    const ph = loadedPostHog();
    setAnalyticsEnabled(false);
    expect(ph.opt_out_capturing).toHaveBeenCalledTimes(1);
    setAnalyticsEnabled(true);
    expect(ph.opt_in_capturing).toHaveBeenCalledWith({ captureEventName: false });
    expect(w.__loadPostHog).not.toHaveBeenCalled(); // already loaded: nothing to load
  });

  it('before_send drops every event while OFF', () => {
    const ev = { event: 'x', properties: { $current_url: 'https://a.b/?token=1' } };
    setAnalyticsEnabled(false);
    expect(phBeforeSend(ev)).toBeNull();
    setAnalyticsEnabled(true);
    expect(phBeforeSend({ event: 'x', properties: { $current_url: 'https://a.b/?token=1' } })?.properties?.$current_url).toBe('https://a.b/?token=[REDACTED]');
  });

  it('bug reports are not captured while OFF', () => {
    const ph = loadedPostHog();
    setAnalyticsEnabled(false);
    captureBugReported({ ticket_id: 't1' });
    expect(ph.capture).not.toHaveBeenCalled();
    setAnalyticsEnabled(true);
    captureBugReported({ ticket_id: 't2' });
    expect(ph.capture).toHaveBeenCalledWith('bug_reported', { ticket_id: 't2' });
  });

  it('errors held before the SDK loaded or while OFF are dropped; ones after switching ON are sent', () => {
    installConsoleCapture();
    // SDK not loaded (analytics was OFF at page load): uncaught errors are held
    window.dispatchEvent(new ErrorEvent('error', { error: new Error('while off') }));
    setAnalyticsEnabled(false);
    window.dispatchEvent(new ErrorEvent('error', { error: new Error('also while off') }));
    setAnalyticsEnabled(true); // drops everything held while it was off
    const after = new Error('after on');
    window.dispatchEvent(new ErrorEvent('error', { error: after }));
    const ph = loadedPostHog();
    flushEarlyErrors();
    expect(ph.captureException).toHaveBeenCalledTimes(1);
    expect(ph.captureException).toHaveBeenCalledWith(after, { before_sdk_loaded: true });
  });

  it('flushEarlyErrors sends nothing and clears the buffer while OFF', () => {
    installConsoleCapture();
    window.dispatchEvent(new ErrorEvent('error', { error: new Error('held') }));
    setAnalyticsEnabled(false);
    const ph = loadedPostHog();
    flushEarlyErrors();
    expect(ph.captureException).not.toHaveBeenCalled();
    expect(takeEarlyErrors()).toEqual([]);
  });
});
