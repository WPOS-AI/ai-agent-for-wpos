import { describe, expect, it } from 'vitest';
import { SENSITIVE_PARAMS, sanitizeUrl, sanitizeUrlProps } from './sanitizeUrl';

describe('sanitizeUrl', () => {
  it('keeps the same list as user-app and the backend', () => {
    expect([...SENSITIVE_PARAMS]).toEqual([
      'token', 'key', 'license', 'api_key', 'secret', 'auth', 'loginToken', 'email', 'invite', 'nonce', 'wpos_login',
    ]);
  });

  it('redacts only the value of each sensitive parameter', () => {
    expect(sanitizeUrl('https://abc.try.wpos.ai/wp-admin/?wpos_login=s3cr3t&page=wpos'))
      .toBe('https://abc.try.wpos.ai/wp-admin/?wpos_login=[REDACTED]&page=wpos');
    expect(sanitizeUrl('https://app.wpos.ai/email-verified?email=a%40b.co&loginToken=abc.def'))
      .toBe('https://app.wpos.ai/email-verified?email=[REDACTED]&loginToken=[REDACTED]');
    expect(sanitizeUrl('https://app.wpos.ai/signup?invite=pil_1&plan=agency')).toBe('https://app.wpos.ai/signup?invite=[REDACTED]&plan=agency');
    expect(sanitizeUrl('https://app.wpos.ai/integrations/slack/link?nonce=n1')).toBe('https://app.wpos.ai/integrations/slack/link?nonce=[REDACTED]');
    expect(sanitizeUrl('https://x.io/?Token=1&KEY=2#auth=3')).toBe('https://x.io/?Token=[REDACTED]&KEY=[REDACTED]#auth=[REDACTED]');
  });

  it('leaves look-alike names and non-strings alone', () => {
    expect(sanitizeUrl('https://e.com/?emails=1&myemail=2&tokenizer=3&keyword=4')).toBe('https://e.com/?emails=1&myemail=2&tokenizer=3&keyword=4');
    expect(sanitizeUrl(null)).toBeNull();
    expect(sanitizeUrl(undefined)).toBeUndefined();
  });
});

describe('sanitizeUrl: paths, as in user-app', () => {
  it('redacts the secret path segment of invite and transfer links', () => {
    expect(sanitizeUrl('https://app.wpos.ai/invite/abc123?x=1')).toBe('https://app.wpos.ai/invite/[REDACTED]?x=1');
    expect(sanitizeUrl('https://app.wpos.ai/transfer/tok_9')).toBe('https://app.wpos.ai/transfer/[REDACTED]');
    expect(sanitizeUrl('https://app.wpos.ai/login?next=%2Finvite%2Fabc123')).toBe('https://app.wpos.ai/login?next=%2Finvite%2F[REDACTED]');
  });
});

describe('sanitizeUrlProps', () => {
  it('cleans every URL-like string, whatever its key, and leaves the rest alone', () => {
    const out = sanitizeUrlProps({
      $session_entry_url: 'https://app.wpos.ai/email-verified?loginToken=abc',
      $pathname: '/invite/xyz',
      note: 'use a=1&key=2 here',
      count: 3,
    });
    expect(out).toEqual({
      $session_entry_url: 'https://app.wpos.ai/email-verified?loginToken=[REDACTED]',
      $pathname: '/invite/[REDACTED]',
      note: 'use a=1&key=2 here',
      count: 3,
    });
  });
});
