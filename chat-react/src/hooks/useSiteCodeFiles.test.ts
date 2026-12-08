import { describe, it, expect } from 'vitest';
import { urlPath } from './useSiteCodeFiles';

describe('urlPath', () => {
  it('keeps the query, so a draft page is not labelled as the homepage', () => {
    expect(urlPath('https://site.test/?page_id=3')).toBe('/?page_id=3');
  });

  it('returns the pathname for a pretty permalink', () => {
    expect(urlPath('https://site.test/sample-page/')).toBe('/sample-page/');
  });

  it('returns / for the homepage and empty for no url', () => {
    expect(urlPath('https://site.test/')).toBe('/');
    expect(urlPath('')).toBe('');
  });
});
