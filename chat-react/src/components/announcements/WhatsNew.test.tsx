/**
 * "What's new": who sees the modal, who sees the banner, and what each
 * button remembers.
 *
 *   existing user   modal once per page load; its X or Got it leaves the banner
 *   new user        banner only; the banner opens the modal
 *   banner X        closed until the announcement's content changes
 *   nothing shows until the conversation list has loaded, and a new user's
 *   first message never pops the modal mid-session.
 */

import * as React from 'react';
import { act, cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const chat = vi.hoisted(() => ({ value: { conversations: [] as unknown[], isLoadingConversations: false } }));
vi.mock('../../context/ChatContext', () => ({ useChat: () => chat.value }));
// The list the component reads, set per test (the real one comes from the
// portal through announcementsFeed, covered in announcementsFeed.test.ts).
const list = vi.hoisted(() => ({ items: [] as Array<import('../../constants/announcements').Announcement> }));
vi.mock('../../services/announcementsFeed', () => ({ useAnnouncementFeed: () => list.items }));

import { WhatsNew, resetWhatsNew, BANNER_ROTATE_MS } from './WhatsNew';
import { announcementsStore } from '../../services/announcementsStore';
import { announcementKey, type Announcement } from '../../constants/announcements';
import { REST_NS_V1 } from '../../constants/legacyProtocol';

const A: Announcement = {
  id: 'assign-sites', title: 'Assign sites to your team', tagline: 'Choose which sites each teammate sees.',
  body: 'A teammate sees nothing until you tick it.',
  media: { video: 'assets/whats-new/assign-sites.mp4', poster: 'assets/whats-new/assign-sites-poster.png' },
};
const B: Announcement = { id: 'playbook', title: 'Introducing Playbook', tagline: 'Your site memory.', body: 'Brand, rules and decisions.' };
const K = announcementKey(A);
const fetchMock = vi.fn((_url: string, _init?: RequestInit) => Promise.resolve(new Response('{}')));
const posts = () => fetchMock.mock.calls.map(([url, init]) => [url, JSON.parse(String(init?.body))]);

/** Mount as the page does: the list first loads, then settles. */
function mount(conversations: unknown[]) {
  chat.value = { conversations: [], isLoadingConversations: true };
  const view = render(<WhatsNew />);
  chat.value = { conversations, isLoadingConversations: false };
  view.rerender(<WhatsNew />);
  return view;
}
const CLOSE = "Close what's new";
const modal = () => screen.queryByRole('dialog');
const banner = () => screen.queryByRole('button', { name: `${A.title}. Open to read more` });

beforeEach(() => {
  resetWhatsNew();
  list.items = [A];
  announcementsStore.reset({ seen: [], closed: [] });
  fetchMock.mockClear();
  vi.stubGlobal('fetch', fetchMock);
  (window as unknown as { wposConfig: object }).wposConfig = { restUrl: `http://site/wp-json/${REST_NS_V1}/`, nonce: 'n1', pluginUrl: 'http://site/wp-content/plugins/wpcursor-ewb/' };
});
afterEach(() => { cleanup(); vi.unstubAllGlobals(); });

describe('WhatsNew', () => {
  it('shows nothing while the conversation list is still loading', () => {
    chat.value = { conversations: [], isLoadingConversations: true };
    render(<WhatsNew />);
    expect(modal()).toBeNull();
    expect(banner()).toBeNull();
  });

  it('an existing user gets the modal once; its X leaves the banner and is remembered', () => {
    mount([{ id: 'c1' }]);
    expect(modal()).toBeTruthy();
    expect(screen.getByRole('heading', { name: A.title })).toBeTruthy();
    expect(banner()).toBeNull(); // the modal first, not both

    fireEvent.click(screen.getByRole('button', { name: CLOSE }));
    expect(modal()).toBeNull();
    expect(banner()).toBeTruthy();
    expect(posts()).toEqual([[`http://site/wp-json/${REST_NS_V1}/announcements`, { ids: [K], action: 'seen' }]]);
    expect(fetchMock.mock.calls[0][1]?.headers).toMatchObject({ 'X-WP-Nonce': 'n1' });

    // Next page load: seen already, so no modal, just the banner.
    cleanup(); resetWhatsNew();
    mount([{ id: 'c1' }]);
    expect(modal()).toBeNull();
    expect(banner()).toBeTruthy();
  });

  it('Got it puts the modal away like its X: the banner stays', () => {
    mount([{ id: 'c1' }]);
    fireEvent.click(screen.getByRole('button', { name: 'Got it' }));
    expect(modal()).toBeNull();
    expect(banner()).toBeTruthy();
    expect(posts().map(([, b]) => b)).toEqual([{ ids: [K], action: 'seen' }]);
  });

  it('Escape and the backdrop put the modal away like its X', () => {
    mount([{ id: 'c1' }]);
    fireEvent.keyDown(window, { key: 'Escape' });
    expect(modal()).toBeNull();
    expect(announcementsStore.get().seen).toContain(K);
  });

  it('a new user gets the banner, not the modal; the banner opens it', () => {
    mount([]);
    expect(modal()).toBeNull();
    expect(banner()).toBeTruthy();
    fireEvent.click(banner()!);
    expect(modal()).toBeTruthy();
    expect(banner()).toBeNull(); // hidden behind the open modal, back when it closes
    // One announcement: no paging, just Got it.
    expect(screen.getByRole('button', { name: 'Got it' })).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Next update' })).toBeNull();
    expect(screen.queryByRole('tablist', { name: 'Updates' })).toBeNull();
    // Closing it keeps the banner (seen, not closed).
    fireEvent.click(screen.getByRole('button', { name: CLOSE }));
    expect(banner()).toBeTruthy();
  });

  it('the banner X closes it for good', () => {
    mount([]);
    fireEvent.click(screen.getByRole('button', { name: "Dismiss what's new" }));
    expect(banner()).toBeNull();
    expect(modal()).toBeNull();
    expect(posts().map(([, b]) => b)).toEqual([{ ids: [K], action: 'closed' }]);
  });

  it('the banner X closes every update in it at once, not just the one on show', () => {
    list.items = [A, B];
    mount([]);
    fireEvent.click(screen.getByRole('button', { name: "Dismiss what's new" }));
    expect(screen.queryByRole('button', { name: /Open to read more/ })).toBeNull();
    // One request for both: one each raced into two rows on the server.
    expect(posts().map(([, b]) => b)).toEqual([{ ids: [announcementKey(A), announcementKey(B)], action: 'closed' }]);
  });

  it('the modal always has every video, closed ones too', () => {
    const C: Announcement = { id: 'sandbox', title: 'Spin up a sandbox', tagline: 'A fresh site.', body: 'Provisioned in one step.' };
    list.items = [A, B, C];
    announcementsStore.reset({ seen: [announcementKey(B)], closed: [announcementKey(B)] });
    mount([]);
    fireEvent.click(banner()!);
    expect(within(screen.getByRole('tablist', { name: 'Updates' })).getAllByRole('tab').map(t => t.getAttribute('aria-label')))
      .toEqual([A.title, B.title, C.title]);
  });

  it('a new user’s first message does not pop the modal mid-session', () => {
    const view = mount([]);
    expect(banner()).toBeTruthy();
    chat.value = { conversations: [{ id: 'c-new' }], isLoadingConversations: false };
    view.rerender(<WhatsNew />);
    expect(modal()).toBeNull();
    expect(banner()).toBeTruthy();
  });

  it('what the page config says was closed stays closed', () => {
    announcementsStore.reset({ seen: [K], closed: [K] });
    mount([{ id: 'c1' }]);
    expect(modal()).toBeNull();
    expect(banner()).toBeNull();
  });

  describe('motion', () => {
    type Anim = { keyframes: Keyframe[]; opts: KeyframeAnimationOptions; onfinish: (() => void) | null };
    let anims: Anim[];
    let reduced: boolean;
    beforeEach(() => {
      anims = [];
      reduced = false;
      (HTMLElement.prototype as unknown as { animate: unknown }).animate = function (keyframes: Keyframe[], opts: KeyframeAnimationOptions) {
        const a: Anim = { keyframes, opts, onfinish: null };
        anims.push(a);
        return a;
      };
      vi.stubGlobal('matchMedia', (q: string) => ({ matches: reduced && q.includes('reduce'), addEventListener() {}, removeEventListener() {} }));
      // jsdom lays nothing out: give the banner and the modal the sizes they have on screen.
      rect = vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (this: HTMLElement) {
        const r = this.getAttribute('role') === 'dialog'
          ? { left: 430, top: 188, width: 580, height: 520 }
          : { left: 490, top: 798, width: 460, height: 78 };
        return { ...r, right: r.left + r.width, bottom: r.top + r.height, x: r.left, y: r.top, toJSON() {} } as DOMRect;
      });
    });
    let rect: { mockRestore(): void; mockImplementation(fn: (this: HTMLElement) => DOMRect): unknown };
    afterEach(() => { delete (HTMLElement.prototype as unknown as { animate?: unknown }).animate; rect.mockRestore(); });
    const dialogAnims = () => anims.filter(a => a.keyframes.some(k => typeof k.transform === 'string' && k.transform !== 'none' && !String(k.transform).startsWith('translateY(10px)')));

    it('opened from the banner, the modal grows out of it', () => {
      mount([]);
      fireEvent.click(banner()!);
      expect(modal()).toBeTruthy();
      // Starts as the banner's exact box (moved onto it, clipped to its size),
      // never scaled, so the text inside is not squashed on the way.
      const grow = anims.find(a => typeof a.keyframes[0].clipPath === 'string');
      expect(grow).toBeTruthy();
      expect(grow!.keyframes[0].transform).toBe('translate(0px, 389px)');
      expect(grow!.keyframes[0].clipPath).toBe('inset(221px 60px round 16px)');
      expect(grow!.keyframes[1].transform).toBe('none');
      expect(anims.some(a => String(a.keyframes[0].transform ?? '').includes('scale('))).toBe(false);
    });

    it('closed after opening from the banner, it folds back into the banner, which takes over', () => {
      mount([]);
      fireEvent.click(banner()!);
      fireEvent.click(screen.getByRole('button', { name: CLOSE }));
      const fold = anims.find(a => a.opts.fill === 'forwards' && typeof a.keyframes[1]?.clipPath === 'string');
      expect(fold!.keyframes[1]).toMatchObject({ transform: 'translate(0px, 389px)', clipPath: 'inset(221px 60px round 16px)' });
      expect(banner()).toBeNull(); // still folding
      act(() => { fold!.onfinish?.(); });
      expect(modal()).toBeNull();
      expect(banner()).toBeTruthy();
      // The banner's words fade in where the card landed, rather than pop.
      expect(anims[anims.length - 1].keyframes).toEqual([{ opacity: 0 }, { opacity: 1 }]);
    });

    it('folds all the way out to a banner wider than the modal (above the composer in a chat)', () => {
      rect.mockImplementation(function (this: HTMLElement) {
        const r = this.getAttribute('role') === 'dialog'
          ? { left: 430, top: 188, width: 580, height: 520 }
          : { left: 345, top: 798, width: 750, height: 78 };
        return { ...r, right: r.left + r.width, bottom: r.top + r.height, x: r.left, y: r.top, toJSON() {} } as DOMRect;
      });
      mount([]);
      fireEvent.click(banner()!);
      fireEvent.click(screen.getByRole('button', { name: CLOSE }));
      const fold = anims.find(a => a.opts.fill === 'forwards' && typeof a.keyframes[1]?.clipPath === 'string');
      // Stretched across to the banner's 750px, clipped down to its height.
      expect(fold!.keyframes[1]).toMatchObject({ transform: `translate(0px, 389px) scale(${750 / 580}, 1)`, clipPath: 'inset(221px 0px round 16px)' });
    });

    it('opened by itself, it rises in instead', () => {
      mount([{ id: 'c1' }]);
      expect(dialogAnims().some(a => a.keyframes[0].transform === 'translateY(16px) scale(0.96)')).toBe(true);
    });

    it('closing plays out first, then closes once, however many times it is pressed', () => {
      mount([{ id: 'c1' }]);
      fireEvent.click(screen.getByRole('button', { name: CLOSE }));
      fireEvent.click(screen.getByRole('button', { name: CLOSE }));
      expect(modal()).toBeTruthy(); // still leaving
      const out = anims.filter(a => a.opts.fill === 'forwards' && a.keyframes[0].transform === 'none');
      expect(out).toHaveLength(1);
      act(() => { out[0].onfinish?.(); });
      expect(modal()).toBeNull();
      expect(posts().map(([, b]) => b)).toEqual([{ ids: [K], action: 'seen' }]);
    });

    it('does not move for someone who asked for reduced motion', () => {
      reduced = true;
      mount([{ id: 'c1' }]);
      expect(anims).toHaveLength(0);
      fireEvent.click(screen.getByRole('button', { name: CLOSE }));
      expect(modal()).toBeNull(); // closes at once
    });
  });

  describe('paging through updates', () => {
    const C: Announcement = { id: 'sandbox', title: 'Spin up a sandbox', tagline: 'A fresh site.', body: 'Provisioned in one step.' };
    const heading = () => screen.getByRole('heading', { level: 2 }).textContent;
    const dialog = () => within(screen.getByRole('dialog'));

    it('the arrows, the dots and the keys all page; Got it only on the last video', () => {
      list.items = [A, B, C];
      mount([]);
      fireEvent.click(banner()!);
      expect(heading()).toBe(A.title);
      expect(dialog().getByRole('button', { name: 'Previous update' }).getAttribute('aria-disabled')).toBe('true');
      expect(dialog().queryByRole('button', { name: 'Got it' })).toBeNull(); // not before the last video

      fireEvent.click(dialog().getByRole('button', { name: 'Next update' }));
      expect(heading()).toBe(B.title);
      fireEvent.click(dialog().getByRole('button', { name: 'Next update' }));
      expect(heading()).toBe(C.title);
      // The last one has nothing next: the changelog takes its place.
      // Last video: forward gives way to Got it, back stays.
      expect(dialog().queryByRole('button', { name: 'Next update' })).toBeNull();
      expect(dialog().getByRole('button', { name: 'Got it' })).toBeTruthy();
      expect(dialog().getByRole('button', { name: 'Previous update' }).getAttribute('aria-disabled')).toBe('false');

      fireEvent.keyDown(window, { key: 'ArrowLeft' });
      expect(heading()).toBe(B.title);
      fireEvent.click(dialog().getByRole('tab', { name: A.title }));
      expect(heading()).toBe(A.title);
      expect(dialog().getByRole('tab', { name: A.title }).getAttribute('aria-selected')).toBe('true');
    });

    it('closing marks every update paged to as seen, and only those', () => {
      list.items = [A, B, C];
      mount([]);
      fireEvent.click(banner()!);
      fireEvent.click(dialog().getByRole('button', { name: 'Next update' }));
      fireEvent.click(dialog().getByRole('button', { name: CLOSE })); // X works on any video
      expect(modal()).toBeNull();
      expect(announcementsStore.get().seen.sort()).toEqual([announcementKey(A), announcementKey(B)].sort());
      expect(banner()).toBeTruthy();
      // In one request, not one per video.
      expect(posts()).toHaveLength(1);
      expect((posts()[0][1] as { ids: string[] }).ids.sort()).toEqual([announcementKey(A), announcementKey(B)].sort());
    });

    it('Got it on the last video marks them all seen and keeps the banner', () => {
      list.items = [A, B, C];
      mount([]);
      fireEvent.click(banner()!);
      fireEvent.keyDown(window, { key: 'ArrowRight' });
      fireEvent.keyDown(window, { key: 'ArrowRight' });
      fireEvent.click(dialog().getByRole('button', { name: 'Got it' }));
      expect(modal()).toBeNull();
      expect(announcementsStore.get().seen.sort()).toEqual([A, B, C].map(announcementKey).sort());
      expect(banner()).toBeTruthy(); // Got it never closes the banner
    });

    it('an existing user lands on the newest update not seen yet', () => {
      list.items = [A, B, C];
      announcementsStore.reset({ seen: [announcementKey(A)], closed: [] });
      mount([{ id: 'c1' }]);
      expect(heading()).toBe(B.title);
    });
  });

  it('sits in the middle of the chat, not the window, the WordPress menu and sidebar aside', () => {
    const area = document.createElement('div');
    area.id = 'wpos-chat-area';
    area.getBoundingClientRect = () => ({ left: 94, top: 32, right: 1440, bottom: 900, width: 1346, height: 868 } as DOMRect);
    document.body.appendChild(area);
    vi.stubGlobal('innerWidth', 1440); vi.stubGlobal('innerHeight', 900);
    try {
      mount([{ id: 'c1' }]);
      const layer = modal()!.parentElement!;
      expect([layer.style.paddingLeft, layer.style.paddingRight, layer.style.paddingTop, layer.style.paddingBottom])
        .toEqual(['110px', '16px', '48px', '16px']);
    } finally { area.remove(); }
  });

  it('falls back to the window’s middle when the chat is too narrow to hold it', () => {
    mount([{ id: 'c1' }]); // jsdom: no chat area on the page
    expect(modal()!.parentElement!.style.paddingLeft).toBe('');
  });

  describe('the banner slides through updates by itself', () => {
    const bannerFor = (x: Announcement) => screen.queryByRole('button', { name: `${x.title}. Open to read more` });
    afterEach(() => { vi.useRealTimers(); });

    it('moves to the next update every few seconds, round and round', () => {
      vi.useFakeTimers();
      list.items = [A, B];
      mount([]);
      expect(bannerFor(A)).toBeTruthy();
      act(() => { vi.advanceTimersByTime(BANNER_ROTATE_MS); });
      expect(bannerFor(B)).toBeTruthy();
      act(() => { vi.advanceTimersByTime(BANNER_ROTATE_MS); });
      expect(bannerFor(A)).toBeTruthy();
    });

    it('holds still while the pointer is on it, and opens the one shown', () => {
      vi.useFakeTimers();
      list.items = [A, B];
      mount([]);
      act(() => { vi.advanceTimersByTime(BANNER_ROTATE_MS); });
      fireEvent.mouseEnter(bannerFor(B)!.closest('.flex-col')!);
      act(() => { vi.advanceTimersByTime(BANNER_ROTATE_MS * 3); });
      expect(bannerFor(B)).toBeTruthy();
      fireEvent.click(bannerFor(B)!);
      expect(screen.getByRole('heading', { level: 2 }).textContent).toBe(B.title);
    });

    it('comes back on the same update after the modal it opened is put away', () => {
      vi.useFakeTimers();
      list.items = [A, B];
      mount([]);
      act(() => { vi.advanceTimersByTime(BANNER_ROTATE_MS); });
      fireEvent.click(bannerFor(B)!);
      fireEvent.click(screen.getByRole('button', { name: CLOSE }));
      expect(bannerFor(B)).toBeTruthy();
    });

    it('does not move by itself for someone who asked for reduced motion', () => {
      vi.useFakeTimers();
      vi.stubGlobal('matchMedia', (q: string) => ({ matches: q.includes('reduce'), addEventListener() {}, removeEventListener() {} }));
      list.items = [A, B];
      mount([]);
      act(() => { vi.advanceTimersByTime(BANNER_ROTATE_MS * 3); });
      expect(bannerFor(A)).toBeTruthy();
    });

    it('a single update does not rotate', () => {
      vi.useFakeTimers();
      mount([]);
      act(() => { vi.advanceTimersByTime(BANNER_ROTATE_MS * 2); });
      expect(bannerFor(A)).toBeTruthy();
    });
  });

  it('with two unseen announcements, the modal opens once per page load, not twice in a row', () => {
    list.items = [A, B];
    mount([{ id: 'c1' }]);
    expect(screen.getByRole('heading', { name: A.title })).toBeTruthy(); // the newest first
    fireEvent.click(screen.getByRole('button', { name: CLOSE }));
    expect(modal()).toBeNull(); // no second modal straight after
    // The next page load brings the one still unseen.
    cleanup(); resetWhatsNew();
    mount([{ id: 'c1' }]);
    expect(screen.getByRole('heading', { name: B.title })).toBeTruthy();
  });

  it('a closed announcement comes back when its video (or text) changes', () => {
    announcementsStore.reset({ seen: [K], closed: [K] });
    mount([]);
    expect(banner()).toBeNull();
    cleanup(); resetWhatsNew();
    list.items = [{ ...A, media: { ...A.media, video: 'assets/whats-new/assign-sites-v2.mp4' } }];
    expect(announcementKey(list.items[0])).not.toBe(K);
    mount([]);
    expect(banner()).toBeTruthy();
  });

  it('plays the video from the plugin folder, poster first', () => {
    mount([]);
    fireEvent.click(banner()!);
    const video = document.querySelector('video')!;
    expect(video.getAttribute('src')).toBe('http://site/wp-content/plugins/wpcursor-ewb/assets/whats-new/assign-sites.mp4');
    expect(video.getAttribute('poster')).toBe('http://site/wp-content/plugins/wpcursor-ewb/assets/whats-new/assign-sites-poster.png');
    expect(screen.getByRole('button', { name: 'Play video' })).toBeTruthy();
  });

  it('shows the still image when an announcement has a poster and no video', () => {
    list.items = [{ id: 'still', title: 'A still', body: 'Body', tagline: 'Tag', media: { poster: 'https://cdn.test/still.png' } }];
    mount([]);
    fireEvent.click(screen.getByRole('button', { name: 'A still. Open to read more' }));
    const dialog = screen.getByRole('dialog');
    expect(dialog.querySelector('video')).toBeNull();
    expect(dialog.querySelector('img[src="https://cdn.test/still.png"]')).toBeTruthy();
  });

  it('reads the starting state from the page config', () => {
    (window as unknown as { wposConfig: object }).wposConfig = {
      restUrl: `http://site/wp-json/${REST_NS_V1}`, announcements: JSON.stringify({ seen: [K], closed: [] }),
    };
    announcementsStore.reset(); // re-read from config
    act(() => { mount([{ id: 'c1' }]); });
    expect(modal()).toBeNull(); // seen: no modal
    expect(banner()).toBeTruthy();
  });
});
