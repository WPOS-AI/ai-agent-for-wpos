import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { communityOrigin, communityShareUrl, openCommunityShare } from './communityShare';

/**
 * "Share to Community" from the plugin: the link opens the WPOS share flow with the right page and title, never a wp-admin or editor
 * address, and nothing when there is nothing public to share.
 */
describe('communityShareUrl', () => {
  beforeEach(() => { (window as unknown as { wposConfig?: unknown }).wposConfig = { apiUrl: 'https://api.wpos.ai' }; });
  afterEach(() => { delete (window as unknown as { wposConfig?: unknown }).wposConfig; });

  it('opens the dashboard Creators page with share=1, the page and its title', () => {
    const link = communityShareUrl({ pageUrl: 'https://shop.example.com/pricing/', title: 'Pricing' })!;
    const u = new URL(link);
    expect(u.origin + u.pathname).toBe('https://app.wpos.ai/creators/inspiration');
    expect(u.searchParams.get('share')).toBe('1');
    expect(u.searchParams.get('url')).toBe('https://shop.example.com/pricing/');
    expect(u.searchParams.get('title')).toBe('Pricing');
    expect(u.searchParams.get('from')).toBe('plugin');
  });

  it('uses the site when no page is known, and the page when both are', () => {
    expect(new URL(communityShareUrl({ siteUrl: 'https://shop.example.com' })!).searchParams.get('url')).toBe('https://shop.example.com/');
    expect(new URL(communityShareUrl({ siteUrl: 'https://shop.example.com', pageUrl: 'https://shop.example.com/about/' })!).searchParams.get('url')).toBe('https://shop.example.com/about/');
  });

  it('is the beta dashboard on a beta backend', () => {
    (window as unknown as { wposConfig?: unknown }).wposConfig = { apiUrl: 'https://beta.api.wpos.ai' };
    expect(communityShareUrl({ siteUrl: 'https://shop.example.com' })!.startsWith('https://beta.app.wpos.ai/creators/inspiration?')).toBe(true);
  });

  it('trims the title to 80 characters and collapses its spaces; no title, no title param', () => {
    const long = new URL(communityShareUrl({ siteUrl: 'https://a.example.com', title: `  ${'word '.repeat(40)}` })!).searchParams.get('title')!;
    expect(long.length).toBeLessThanOrEqual(80);
    expect(long).not.toMatch(/\s{2}/);
    expect(new URL(communityShareUrl({ siteUrl: 'https://a.example.com', title: '   ' })!).searchParams.has('title')).toBe(false);
  });

  it('never shares an editor or admin address; the preview flags are stripped from a page', () => {
    expect(communityShareUrl({ pageUrl: 'https://a.example.com/wp-admin/post.php?post=4&action=edit' })).toBeNull();
    expect(communityShareUrl({ pageUrl: 'https://a.example.com/wp-login.php' })).toBeNull();
    const u = new URL(communityShareUrl({ pageUrl: 'https://a.example.com/home/?elementor-preview=4&preview=true&x=1#top' })!);
    expect(u.searchParams.get('url')).toBe('https://a.example.com/home/?x=1');
  });

  it('only http(s) pages; nothing public means no link', () => {
    expect(communityShareUrl({ pageUrl: 'javascript:alert(1)' })).toBeNull();
    expect(communityShareUrl({ pageUrl: 'file:///etc/passwd', siteUrl: '' })).toBeNull();
    expect(communityShareUrl({})).toBeNull();
  });

  it('openCommunityShare opens it in a new tab without an opener; false when there is nothing to share', () => {
    const open = vi.spyOn(window, 'open').mockImplementation(() => null);
    expect(openCommunityShare({ pageUrl: 'https://shop.example.com/pricing/', title: 'Pricing' })).toBe(true);
    expect(open).toHaveBeenCalledTimes(1);
    expect(String(open.mock.calls[0][0])).toContain('/creators/inspiration?share=1&url=https%3A%2F%2Fshop.example.com%2Fpricing%2F');
    expect(open.mock.calls[0][1]).toBe('_blank');
    expect(open.mock.calls[0][2]).toBe('noopener');
    expect(openCommunityShare({})).toBe(false);
    expect(open).toHaveBeenCalledTimes(1);
    open.mockRestore();
  });
});

/** Where the share link goes follows the environment: local to local, beta to beta, dev to dev, main to app.wpos.ai. */
describe('communityOrigin', () => {
  const page = { protocol: 'http:', hostname: 'localhost' };
  it.each([
    ['http://192.168.1.4:3000', 'http://localhost:3001'],            // the developer's own backend on the LAN, as in this repo's local site
    ['http://localhost:3000/api', 'http://localhost:3001'],
    ['http://127.0.0.1:3000', 'http://localhost:3001'],
    ['http://host.docker.internal:3000', 'http://localhost:3001'],
    ['http://10.0.0.7:3000', 'http://localhost:3001'],
    ['http://172.20.1.2:3000', 'http://localhost:3001'],
    ['https://beta.api.wpos.ai/api', 'https://beta.app.wpos.ai'],
    ['https://dev.api.wpcursor.com', 'https://dev.app.wpcursor.com'],
    ['https://api.wpos.ai/api', 'https://app.wpos.ai'],
    ['https://api.wpcursor.com', 'https://app.wpos.ai'],
    [undefined, 'https://app.wpos.ai'],
    ['not a url', 'https://app.wpos.ai'],
  ])('%s -> %s', (api, origin) => {
    expect(communityOrigin(api, page)).toBe(origin);
  });

  it('a local backend opens the local dashboard on the address the browser already uses for the site', () => {
    expect(communityOrigin('http://192.168.1.4:3000', { protocol: 'http:', hostname: '192.168.1.4' })).toBe('http://192.168.1.4:3001');
    expect(communityOrigin('http://192.168.1.4:3000', { protocol: 'http:', hostname: 'mysite.local' })).toBe('http://mysite.local:3001');
    // a public page name never becomes the dashboard host
    expect(communityOrigin('http://192.168.1.4:3000', { protocol: 'https:', hostname: 'tunnel.example.com' })).toBe('https://localhost:3001');
  });

  it('the share link itself follows it (a local site shares to the local dashboard, never production)', () => {
    (window as unknown as { wposConfig?: unknown }).wposConfig = { apiUrl: 'http://192.168.1.4:3000/api' };
    try {
      const link = communityShareUrl({ siteUrl: 'http://localhost:8890', title: 'WPOS' })!;
      expect(link.startsWith('http://localhost:3001/creators/inspiration?share=1&url=http%3A%2F%2Flocalhost%3A8890%2F&from=plugin')).toBe(true);
      expect(link).not.toContain('app.wpos.ai');
    } finally { delete (window as unknown as { wposConfig?: unknown }).wposConfig; }
  });
});
