/**
 * The Preview remembers the page it last showed, per site, so the next visit
 * starts loading it at once instead of waiting on the page-list request.
 */
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { getPreviewLiveUrl, lastPreviewUrl, setPreviewLiveUrl } from './previewLiveUrl';

const setSite = (siteUrl: string) => {
  (window as unknown as { wposConfig: unknown }).wposConfig = { siteUrl };
};

beforeEach(() => setSite('https://shop.test'));
afterEach(() => localStorage.clear());

describe('lastPreviewUrl', () => {
  it('keeps live and remembered navigation separate for each chat and Home', () => {
    setPreviewLiveUrl('https://shop.test/old-global/');
    expect(lastPreviewUrl('A')).toBeNull();
    setPreviewLiveUrl('https://shop.test/a/', 'A');
    setPreviewLiveUrl('https://shop.test/b/', 'B');
    expect(getPreviewLiveUrl('A')).toBe('https://shop.test/a/');
    expect(getPreviewLiveUrl('B')).toBe('https://shop.test/b/');
    expect(lastPreviewUrl('A')).toBe('https://shop.test/a/');
    expect(lastPreviewUrl('B')).toBe('https://shop.test/b/');
    expect(lastPreviewUrl()).toBe('https://shop.test/old-global/');
    setPreviewLiveUrl(null, 'A');
    expect(getPreviewLiveUrl('A')).toBeNull();
    expect(getPreviewLiveUrl('B')).toBe('https://shop.test/b/');
  });
  it('remembers the page the preview showed', () => {
    setPreviewLiveUrl('https://shop.test/about/');
    expect(lastPreviewUrl()).toBe('https://shop.test/about/');
  });

  it('never hands one site the page of another', () => {
    setPreviewLiveUrl('https://shop.test/about/');
    setSite('https://other.test');
    expect(lastPreviewUrl()).toBeNull();
  });

  it('ignores admin, REST and off-site URLs', () => {
    setPreviewLiveUrl('https://shop.test/contact/');
    setPreviewLiveUrl('https://shop.test/wp-admin/post.php?post=3');
    setPreviewLiveUrl('https://shop.test/wp-json/wp/v2/pages');
    setPreviewLiveUrl('https://elsewhere.test/');
    setPreviewLiveUrl('https://shop.test.evil.test/');
    expect(lastPreviewUrl()).toBe('https://shop.test/contact/');
  });

  it('is empty before anything was shown', () => {
    expect(lastPreviewUrl()).toBeNull();
  });
});
