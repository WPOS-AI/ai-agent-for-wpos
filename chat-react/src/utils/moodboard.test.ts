import { describe, it, expect, beforeEach } from 'vitest';
import { moodboardColors, moodboardFonts, moodboardImages, moodboardNotes } from './moodboard';
import type { Moodboard } from '../types';

/* Entries as the backend writes them (primekit-2026 on beta, Oct 6 2026). */
const board: Moodboard = {
  name: 'primekit-2026',
  tone: 'bold',
  industry: 'agency',
  entries: [
    { id: 'entry_001', type: 'palette', created_at: '', data: { colors: ['#141B24', '#F5F5F0', '#175CE5', '#141b24'], notes: 'Warm paper canvas' } },
    { id: 'entry_002', type: 'typography', created_at: '', data: { heading: 'HK Grotesk', body: 'Inter', notes: 'Large type' } },
    { id: 'entry_003', type: 'screenshot', created_at: '', data: { url: 'https://www.instrument.com/', image_path: 'figma-primekit/ref.png', image_url: '/api/upload/serve/site_a/figma-primekit/ref.png?exp=1&sig=x', notes: 'Editorial type' } },
    { id: 'entry_004', type: 'screenshot', created_at: '', data: { url: 'https://linear.app', image_path: '/home/x.png' } },
    { id: 'entry_005', type: 'brand_asset', created_at: '', data: { asset_path: 'https://kkg.example/logo.jpeg', image_url: 'https://kkg.example/logo.jpeg', asset_type: 'logo' } },
    { id: 'entry_006', type: 'generated_media', created_at: '', data: { wp_url: 'https://site.example/wp-content/uploads/hero.png', usage: 'hero' } },
    { id: 'entry_007', type: 'note', created_at: '', data: { text: 'Selected work leads.', category: 'layout' } },
  ],
};

describe('moodboard readers', () => {
  beforeEach(() => {
    (window as any).wposConfig = { apiUrl: 'https://api.wpos.test/api', siteId: 'site_a' };
  });

  it('reads palette entries of plain hex strings, without repeats', () => {
    expect(moodboardColors(board).map((c) => c.hex)).toEqual(['#141B24', '#F5F5F0', '#175CE5']);
    expect(moodboardColors(null)).toEqual([]);
  });

  it('turns a heading/body typography entry into two samples', () => {
    expect(moodboardFonts(board).map((f) => [f.fontFamily, f.label])).toEqual([
      ['HK Grotesk', 'Heading · HK Grotesk'],
      ['Inter', 'Body · Inter'],
    ]);
  });

  it('anchors signed serve URLs on the API base and keeps the reference site as a link', () => {
    const [shot, unloadable, logo, hero] = moodboardImages(board);
    expect(shot.src).toBe('https://api.wpos.test/api/upload/serve/site_a/figma-primekit/ref.png?exp=1&sig=x');
    expect(shot.href).toBe('https://www.instrument.com/');
    expect(unloadable.src).toBeUndefined();
    expect(unloadable.href).toBe('https://linear.app');
    expect(logo.src).toBe('https://kkg.example/logo.jpeg');
    expect(hero.src).toBe('https://site.example/wp-content/uploads/hero.png');
  });

  it('never uses the reference page URL as the image', () => {
    const unsigned: Moodboard = { name: 'b', entries: [
      // local_path set but the backend did not sign it (no site): url is still the page.
      { id: 's', type: 'screenshot', created_at: '', data: { url: 'https://www.instrument.com/', local_path: 'moodboards/b/screenshots/s.png' } },
    ] };
    const [shot] = moodboardImages(unsigned);
    expect(shot.src).toBeUndefined();
    expect(shot.href).toBe('https://www.instrument.com/');
  });

  it('only links and loads http(s) URLs', () => {
    const hostile: Moodboard = { name: 'b', entries: [
      { id: 'a', type: 'screenshot', created_at: '', data: { url: 'javascript:alert(1)' } },
      { id: 'b', type: 'screenshot', created_at: '', data: { url: 'data:text/html,<script>1</script>' } },
      { id: 'c', type: 'brand_asset', created_at: '', data: { url: 'javascript:alert(1)', wp_url: 'ftp://x/y.png' } },
      { id: 'd', type: 'screenshot', created_at: '', data: { url: '//evil.example/x', image_url: '/api/upload/serve/../../x' } },
    ] };
    for (const img of moodboardImages(hostile)) {
      expect(img.href).toBeUndefined();
      if (img.src) expect(img.src.startsWith('https://api.wpos.test/api/upload/serve/')).toBe(true);
    }
    expect(moodboardImages(hostile)[2].src).toBeUndefined();
  });

  it('refuses serve URLs with a dot-segment, plain or percent-encoded', () => {
    const climbing: Moodboard = { name: 'b', entries: ['/api/upload/serve/a/../../x', '/api/upload/serve/a/%2e%2e/%2E%2E/x', '/api/upload/serve/a/.%2e/x']
      .map((image_url, i) => ({ id: String(i), type: 'brand_asset', created_at: '', data: { image_url } })) };
    for (const img of moodboardImages(climbing)) expect(img.src).toBeUndefined();
    const ok: Moodboard = { name: 'b', entries: [{ id: 'k', type: 'brand_asset', created_at: '', data: { image_url: '/api/upload/serve/a/ref.png?exp=1&sig=x' } }] };
    expect(moodboardImages(ok)[0].src).toBe('https://api.wpos.test/api/upload/serve/a/ref.png?exp=1&sig=x');
  });

  it('reads notes', () => {
    expect(moodboardNotes(board)).toEqual([{ id: 'entry_007', text: 'Selected work leads.', category: 'layout' }]);
  });
});
