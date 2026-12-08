import { describe, it, expect } from 'vitest';
import { dashboardOrigin, dashboardUrl, dashboardHost } from './dashboardUrl';

describe('dashboardOrigin', () => {
  it.each([
    ['https://beta.api.wpos.ai/api', 'https://beta.app.wpos.ai'],
    ['https://dev.api.wpcursor.com', 'https://dev.app.wpcursor.com'],
    ['https://api.wpcursor.com', 'https://app.wpos.ai'],
    ['https://api.wpos.ai/api', 'https://app.wpos.ai'],
    ['http://localhost:3000/api', 'https://app.wpos.ai'],
    ['not a url', 'https://app.wpos.ai'],
    [undefined, 'https://app.wpos.ai'],
  ])('%s -> %s', (api, origin) => {
    expect(dashboardOrigin(api)).toBe(origin);
  });
});

describe('dashboardUrl', () => {
  it('builds beta links on a beta site (ST-03)', () => {
    expect(dashboardUrl('/dashboard/plan/addon', 'https://beta.api.wpos.ai/api')).toBe('https://beta.app.wpos.ai/dashboard/plan/addon');
    expect(dashboardUrl('dashboard/plan', 'https://beta.api.wpos.ai')).toBe('https://beta.app.wpos.ai/dashboard/plan');
  });

  it('reads the configured API URL by default', () => {
    (window as any).wposConfig = { apiUrl: 'https://beta.api.wpos.ai/api' };
    try {
      expect(dashboardUrl('/dashboard/settings/referrals')).toBe('https://beta.app.wpos.ai/dashboard/settings/referrals');
      expect(dashboardHost()).toBe('beta.app.wpos.ai');
    } finally {
      delete (window as any).wposConfig;
    }
  });
});
