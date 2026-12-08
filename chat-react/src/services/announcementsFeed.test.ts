/**
 * The "What's new" list comes from the admin portal through the plugin: the
 * page config carries the last good copy, and one refresh per page load reads
 * the plugin's /announcements/feed route. Bad entries are left out, and a
 * failed refresh keeps what is already on screen.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { announcementsFeed } from './announcementsFeed';
import { REST_NS_V1 } from '../constants/legacyProtocol';

const item = (id: string, extra: Record<string, unknown> = {}) => ({
  id, title: `Title ${id}`, body: `Body ${id}`, tagline: `Tagline ${id}`, ...extra,
});
const video = {
  video: 'https://api.test/api/v1/announcements/media/a.mp4',
  poster: 'https://api.test/api/v1/announcements/media/a.png',
  trim: { top: 0.06, bottom: 0.06 },
  aspect: 16 / 9,
};

const fetchMock = vi.fn();
const setConfig = (feed: unknown) => {
  (window as unknown as { wposConfig: object }).wposConfig = {
    restUrl: `http://site/wp-json/${REST_NS_V1}/`, nonce: 'n1', announcementsFeed: JSON.stringify(feed),
  };
};

beforeEach(() => {
  announcementsFeed.reset();
  fetchMock.mockReset();
  vi.stubGlobal('fetch', fetchMock);
});
afterEach(() => { vi.unstubAllGlobals(); });

describe('announcementsFeed', () => {
  it('starts from the copy the page config carries, media included', () => {
    setConfig([item('assign-sites', { media: video })]);
    const [a] = announcementsFeed.get();
    expect(a.id).toBe('assign-sites');
    expect(a.media).toEqual(video);
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it('refreshes once per page load from the plugin route, with the nonce', async () => {
    setConfig([item('old')]);
    fetchMock.mockResolvedValue({ ok: true, json: () => Promise.resolve({ items: [item('new-one'), item('new-two')] }) });
    await announcementsFeed.refresh();
    await announcementsFeed.refresh();
    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(fetchMock.mock.calls[0][0]).toBe(`http://site/wp-json/${REST_NS_V1}/announcements/feed`);
    expect((fetchMock.mock.calls[0][1] as RequestInit).headers).toMatchObject({ 'X-WP-Nonce': 'n1' });
    expect(announcementsFeed.get().map(a => a.id)).toEqual(['new-one', 'new-two']);
  });

  it('a failed refresh keeps what is on screen', async () => {
    setConfig([item('kept')]);
    fetchMock.mockResolvedValue({ ok: false, json: () => Promise.resolve({}) });
    await announcementsFeed.refresh();
    expect(announcementsFeed.get().map(a => a.id)).toEqual(['kept']);
    announcementsFeed.reset();
    fetchMock.mockRejectedValue(new Error('offline'));
    await announcementsFeed.refresh();
    expect(announcementsFeed.get().map(a => a.id)).toEqual(['kept']);
  });

  it('an empty feed means nothing to show, not the old list', async () => {
    setConfig([item('gone')]);
    fetchMock.mockResolvedValue({ ok: true, json: () => Promise.resolve({ items: [] }) });
    await announcementsFeed.refresh();
    expect(announcementsFeed.get()).toEqual([]);
  });

  it('leaves out entries the chat cannot show', () => {
    setConfig([item('ok'), { id: 'no-title', body: 'x' }, null, 'junk', item('no-media', { media: {} })]);
    const list = announcementsFeed.get();
    expect(list.map(a => a.id)).toEqual(['ok', 'no-media']);
    expect(list[1].media).toBeUndefined();
  });

  it('a broken page config is an empty list, never a crash', () => {
    (window as unknown as { wposConfig: object }).wposConfig = { announcementsFeed: '{not json' };
    expect(announcementsFeed.get()).toEqual([]);
  });
});
