/**
 * Pins the inspector bridge's "agent is working here" markers and the
 * section swap behind "Preview follows the agent's visual edits".
 *
 * The bridge is a plain script injected into the preview iframe
 * (assets/preview-inspector/inspector-bridge.js), so the real file is loaded
 * into jsdom and driven through the same postMessage protocol the chat uses.
 */
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
// ?raw: the real bridge file as text, bundled by Vite like the device-frame SVGs.
import bridgeSrc from '../../../../assets/preview-inspector/inspector-bridge.js?raw';

type Working = {
  set: (d: Record<string, unknown>) => void;
  refresh: (d: Record<string, unknown>) => void;
  swap: (fresh: Document, selector: string) => { ok: boolean; reason?: string; swapped?: number; removed?: number };
  marks: Record<string, unknown>;
  selectorFor: (el: Element) => string;
  snapshot: () => void;
  softRefresh: (d: Record<string, unknown>) => void;
  setBaseline: (html: string | null) => void;
  setRecentPicks: (els: Element[]) => void;
};

const bridge = () => (window as unknown as { __ewbWorking: Working }).__ewbWorking;
const root = () => document.getElementById('ewb-inspector-root');
const outlines = () => Array.from(document.querySelectorAll('#ewb-inspector-root .ewb-work-outline'));
const badges = () => Array.from(document.querySelectorAll('#ewb-inspector-root .ewb-work-badge'));

function page(html: string, pageId = 5) {
  document.body.className = `page page-id-${pageId}`;
  document.body.innerHTML = html;
  // The bridge's UI root was wiped with the body; it re-creates it on demand.
}

function nextMessage(type: string, key: string): Promise<Record<string, unknown>> {
  return new Promise((resolve) => {
    const on = (e: MessageEvent) => {
      if (e.data?.type !== type || e.data?.data?.key !== key) return;
      window.removeEventListener('message', on);
      resolve(e.data.data);
    };
    window.addEventListener('message', on);
  });
}

beforeAll(() => {
  // Indirect eval: runs the IIFE against the jsdom window like a <script>.
  (0, eval)(bridgeSrc);
});

afterEach(() => {
  Object.keys(bridge().marks).forEach((k) => bridge().set({ key: k, state: 'clear' }));
  document.head.querySelectorAll('link, style[id^="elementor"]').forEach((n) => n.remove());
  vi.unstubAllGlobals();
  vi.useRealTimers();
});

describe('ewb-inspector-working', () => {
  it('marks only the picked paragraph when the edit targets every <p>', () => {
    page('<p id="a">One</p><p id="b">Two</p><p id="c">Three</p>');
    const spy = vi.spyOn(Element.prototype, 'getBoundingClientRect').mockReturnValue({ width: 100, height: 20 } as DOMRect);
    bridge().setRecentPicks([document.getElementById('b')!]);
    bridge().set({ key: 'grow', state: 'working', selector: 'p', pageId: 5 });
    expect(outlines()).toHaveLength(1);
    bridge().setRecentPicks([]);
    spy.mockRestore();
  });

  it('still marks every match when nothing was picked', () => {
    page('<p>One</p><p>Two</p>');
    const spy = vi.spyOn(Element.prototype, 'getBoundingClientRect').mockReturnValue({ width: 100, height: 20 } as DOMRect);
    bridge().setRecentPicks([]);
    bridge().set({ key: 'all', state: 'working', selector: 'p', pageId: 5 });
    expect(outlines()).toHaveLength(2);
    spy.mockRestore();
  });

  it('does not mark an unchanged section when its refresh finishes', async () => {
    page('<section class="hero"><p data-nonce="old">Same</p></section>');
    const spy = vi.spyOn(Element.prototype, 'getBoundingClientRect').mockReturnValue({ width: 100, height: 20 } as DOMRect);
    bridge().set({ key: 'unchanged', state: 'working', selector: '.hero', pageId: 5 });
    vi.stubGlobal('fetch', vi.fn(async () => new Response('<body><section class="hero"><p data-nonce="new">Same</p></section></body>')));
    const done = nextMessage('ewb-inspector-refreshed', 'unchanged');
    bridge().refresh({ key: 'unchanged', selector: '.hero', pageId: 5 });
    expect(await done).toMatchObject({ ok: true });
    bridge().set({ key: 'unchanged', state: 'done', selector: '.hero', pageId: 5 });
    expect(outlines()).toHaveLength(0);
    expect(badges()).toHaveLength(0);
    spy.mockRestore();
  });

  it('marks only the Rare Final paragraph when the hero is refreshed', async () => {
    const hero = (text: string) => `<section class="hero"><p>${text}</p><h1>Leave the upkeep.</h1><p>Keep the life.</p><aside>80 residences</aside></section>`;
    page(hero('Rare Final'));
    const spy = vi.spyOn(Element.prototype, 'getBoundingClientRect').mockReturnValue({ width: 100, height: 20 } as DOMRect);
    bridge().set({ key: 'rare', state: 'working', selector: '.hero', pageId: 5 });
    vi.stubGlobal('fetch', vi.fn(async () => new Response(`<body>${hero('Rare Final Release')}</body>`)));
    const done = nextMessage('ewb-inspector-refreshed', 'rare');
    bridge().refresh({ key: 'rare', selector: '.hero', pageId: 5 });
    expect(await done).toMatchObject({ ok: true });
    bridge().set({ key: 'rare', state: 'done', selector: '.hero', pageId: 5 });
    expect(badges().map((badge) => badge.textContent)).toEqual(['Paragraph updated']);
    expect(outlines()).toHaveLength(1);
    spy.mockRestore();
  });

  it('outlines the targeted section with a Working badge, then Updated', () => {
    page('<section data-id="abc">Hero</section><section data-id="def">Footer</section>');

    bridge().set({ key: 't1', state: 'working', selector: '[data-id="abc"]', pageId: 5, label: 'Hero' });
    expect(outlines()).toHaveLength(1);
    expect(outlines()[0].classList.contains('is-working')).toBe(true);
    expect(badges()[0].textContent).toBe('Editing hero…');

    bridge().set({ key: 't1', state: 'done', selector: '[data-id="abc"]', pageId: 5 });
    expect(outlines()[0].classList.contains('is-working')).toBe(false);
    expect(badges()[0].textContent).toBe('Hero updated');
  });

  it('names the element in plain words with a spinner, then a check', () => {
    page('<div data-widget_type="heading.default">Title</div>');
    bridge().set({ key: 'n1', state: 'working', selector: '[data-widget_type]', pageId: 5 });
    expect(badges()[0].textContent).toBe('Editing heading…');
    expect(badges()[0].querySelector('.ewb-work-icon.is-spin')).not.toBeNull();
    bridge().set({ key: 'n1', state: 'done', selector: '[data-widget_type]', pageId: 5 });
    expect(badges()[0].textContent).toBe('Heading updated');
    expect(badges()[0].querySelector('.ewb-work-icon.is-check')).not.toBeNull();
    expect(badges()[0].querySelector('.ewb-work-icon.is-spin')).toBeNull();
  });

  it('arrives through postMessage like every other bridge command', async () => {
    page('<section data-id="abc">Hero</section>');
    const ack = nextMessage('ewb-inspector-working-ack', 'pm');
    // As a MessageEvent from the parent: jsdom's window.postMessage leaves
    // `source` null, and the bridge only obeys window.parent.
    window.dispatchEvent(new MessageEvent('message', { data: { type: 'ewb-inspector-working', data: { key: 'pm', state: 'working', selector: '[data-id="abc"]' } }, source: window.parent }));
    expect(await ack).toEqual({ key: 'pm', found: true });
    expect(outlines()).toHaveLength(1);
  });

  it('shows a page chip, not an outline, when the edit names no element', () => {
    page('<main>content</main>');
    bridge().set({ key: 't2', state: 'working', pageId: 5 });
    expect(outlines()).toHaveLength(0);
    expect(badges()).toHaveLength(1);
    expect(badges()[0].textContent).toBe('Editing page…');
  });

  it('says site, not page, for an edit that names no page (a sync for another page)', () => {
    page('<main>content</main>');
    bridge().set({ key: 't2b', state: 'working' });
    expect(badges()[0].textContent).toBe('Updating site…');
  });

  it('leaves a different page completely alone', () => {
    page('<section data-id="abc">Hero</section>', 5);
    bridge().set({ key: 't3', state: 'working', selector: '[data-id="abc"]', pageId: 9 });
    expect(root()?.querySelector('.ewb-work-outline, .ewb-work-badge') ?? null).toBeNull();
  });

  it('removes the marker at once when the edit fails', () => {
    page('<section data-id="abc">Hero</section>');
    bridge().set({ key: 't4', state: 'working', selector: '[data-id="abc"]' });
    bridge().set({ key: 't4', state: 'error' });
    expect(outlines()).toHaveLength(0);
    expect(badges()).toHaveLength(0);
  });

  it('clear-all takes down every working marker (stop / run end)', () => {
    page('<section data-id="a">A</section><section data-id="b">B</section>');
    bridge().set({ key: 'x', state: 'working', selector: '[data-id="a"]' });
    bridge().set({ key: 'y', state: 'working', selector: '[data-id="b"]' });
    bridge().set({ key: '*', state: 'clear-all' });
    expect(outlines()).toHaveLength(0);
  });

  it('never leaves a stale outline: a working mark times out on its own', () => {
    vi.useFakeTimers();
    page('<section data-id="abc">Hero</section>');
    bridge().set({ key: 't5', state: 'working', selector: '[data-id="abc"]' });
    vi.advanceTimersByTime(120001);
    expect(outlines()).toHaveLength(0);
  });

  it('outlines only the outermost match when selectors nest', () => {
    page('<div data-widget_type="ewb_hero.default"><div class="wp-block-wpcursor-ewb-hero">x</div></div>');
    bridge().set({ key: 't6', state: 'working', selector: '[data-widget_type="ewb_hero.default"], .wp-block-wpcursor-ewb-hero' });
    expect(outlines()).toHaveLength(1);
  });
});

describe('section swap with fallback', () => {
  const parse = (html: string) => new DOMParser().parseFromString(html, 'text/html');

  it('swaps only the targeted section and carries its stylesheet along', () => {
    page('<section data-id="abc">Old hero</section><section data-id="def">Untouched</section>');
    const other = document.querySelector('[data-id="def"]');
    const link = document.createElement('link');
    link.rel = 'stylesheet';
    link.id = 'elementor-post-5-css';
    link.href = 'https://site.test/post-5.css?ver=1';
    document.head.appendChild(link);

    const fresh = parse(
      '<html><head><link rel="stylesheet" id="elementor-post-5-css" href="https://site.test/post-5.css?ver=2"></head>'
      + '<body><section data-id="abc">New hero</section><section data-id="def">Changed elsewhere</section></body></html>',
    );
    expect(bridge().swap(fresh, '[data-id="abc"]')).toMatchObject({ ok: true, swapped: 1 });
    expect(document.querySelector('[data-id="abc"]')?.textContent).toBe('New hero');
    // Nothing outside the target moves — not even a node that changed.
    expect(document.querySelector('[data-id="def"]')).toBe(other);
    expect(other?.textContent).toBe('Untouched');
    expect(document.getElementById('elementor-post-5-css')?.getAttribute('href')).toContain('ver=2');
  });

  it('moves the Updated outline onto the one row that changed, not the whole widget', async () => {
    const menu = (third: string) =>
      '<div class="wp-block-wpcursor-ewb-spud-simple"><ul class="menu">'
      + '<li class="row"><h3>Golden Fries</h3><p>Skinny</p></li>'
      + '<li class="row"><h3>Chunky Chips</h3><p>Thick-cut</p></li>'
      + '<li class="row"><h3>' + third + '</h3><p>Cheese sauce</p></li>'
      + '</ul></div>';
    page(menu('Loaded Cheese Fries'));
    // jsdom has no layout; give every element a box so size filtering keeps them.
    const rect = { x: 0, y: 0, top: 0, left: 0, right: 100, bottom: 20, width: 100, height: 20, toJSON() { return this; } };
    const spy = vi.spyOn(Element.prototype, 'getBoundingClientRect').mockReturnValue(rect as DOMRect);
    const sel = '.wp-block-wpcursor-ewb-spud-simple';
    bridge().set({ key: 'd1', state: 'working', selector: sel, pageId: 5 });
    vi.stubGlobal('fetch', vi.fn(async () => new Response('<body>' + menu('array of array') + '</body>')));
    const done = nextMessage('ewb-inspector-refreshed', 'd1');
    bridge().refresh({ key: 'd1', selector: sel, pageId: 5 });
    expect(await done).toMatchObject({ key: 'd1', ok: true });
    bridge().set({ key: 'd1', state: 'done', selector: sel, pageId: 5 });
    expect(outlines()).toHaveLength(1);
    expect(badges()[0].textContent).toBe('Heading updated');
    spy.mockRestore();
  });

  it('tags the heading whose CSS changed, and ignores incidental attribute churn', async () => {
    const card = (h1Color: string, pillNonce: string) =>
      '<div class="spud-simple"><style>.spud-simple h1 { color: ' + h1Color + '; }</style>'
      + '<span class="pill" data-nonce="' + pillNonce + '">Fresh-cut</span>'
      + '<h1>Hi, I\x27m Muneeb</h1><a class="btn" href="#order">Order now</a></div>';
    page(card('rgb(255, 255, 255)', 'a1'));
    const rect = { x: 0, y: 0, top: 0, left: 0, right: 100, bottom: 20, width: 100, height: 20, toJSON() { return this; } };
    const spy = vi.spyOn(Element.prototype, 'getBoundingClientRect').mockReturnValue(rect as DOMRect);
    const sel = '.spud-simple';
    bridge().set({ key: 'c1', state: 'working', selector: sel, pageId: 5 });
    vi.stubGlobal('fetch', vi.fn(async () => new Response('<body>' + card('rgb(200, 16, 46)', 'b2') + '</body>')));
    const done = nextMessage('ewb-inspector-refreshed', 'c1');
    bridge().refresh({ key: 'c1', selector: sel, pageId: 5 });
    expect(await done).toMatchObject({ key: 'c1', ok: true });
    bridge().set({ key: 'c1', state: 'done', selector: sel, pageId: 5 });
    expect(badges().map((b) => b.textContent)).toEqual(['Heading updated']);
    spy.mockRestore();
  });

  it('does not tag an element just because WordPress turned its emoji into an image', async () => {
    // Live page: wp-emoji has replaced the characters with <img class="emoji">.
    page('<div class="spud-simple"><span class="pill"><img class="emoji" alt="🔥" src="x.svg"> Fresh-cut</span>'
      + '<h1>Hi</h1><a class="btn" href="#o"><img class="emoji" alt="📞" src="y.svg"> Order now</a></div>');
    const rect = { x: 0, y: 0, top: 0, left: 0, right: 100, bottom: 20, width: 100, height: 20, toJSON() { return this; } };
    const spy = vi.spyOn(Element.prototype, 'getBoundingClientRect').mockReturnValue(rect as DOMRect);
    const sel = '.spud-simple';
    bridge().set({ key: 'e1', state: 'working', selector: sel, pageId: 5 });
    // Fresh HTML: raw emoji characters, and only the heading changed.
    vi.stubGlobal('fetch', vi.fn(async () => new Response(
      '<body><div class="spud-simple"><span class="pill">🔥 Fresh-cut</span><h1>Hy</h1><a class="btn" href="#o">📞 Order now</a></div></body>',
    )));
    const done = nextMessage('ewb-inspector-refreshed', 'e1');
    bridge().refresh({ key: 'e1', selector: sel, pageId: 5 });
    expect(await done).toMatchObject({ key: 'e1', ok: true });
    bridge().set({ key: 'e1', state: 'done', selector: sel, pageId: 5 });
    expect(badges().map((b) => b.textContent)).toEqual(['Heading updated']);
    spy.mockRestore();
  });

  it('removes a section the edit deleted', () => {
    page('<section data-id="abc">Gone soon</section>');
    expect(bridge().swap(parse('<body><p>rest</p></body>'), '[data-id="abc"]')).toMatchObject({ ok: true, removed: 1 });
    expect(document.querySelector('[data-id="abc"]')).toBeNull();
  });

  it('refuses (so the parent reloads) when the structure moved', () => {
    page('<div class="wp-block-wpcursor-ewb-card">1</div>');
    const fresh = parse('<body><div class="wp-block-wpcursor-ewb-card">1</div><div class="wp-block-wpcursor-ewb-card">2</div></body>');
    expect(bridge().swap(fresh, '.wp-block-wpcursor-ewb-card')).toMatchObject({ ok: false, reason: 'count-changed' });
  });

  it('refuses when the section is not on the live page', () => {
    page('<main>nothing here</main>');
    expect(bridge().swap(parse('<body><section data-id="abc">x</section></body>'), '[data-id="abc"]'))
      .toMatchObject({ ok: false, reason: 'not-in-live-page' });
  });

  it('refresh fetches the page and reports ok', async () => {
    page('<section data-id="abc">Old</section>');
    vi.stubGlobal('fetch', vi.fn(async () => new Response('<body><section data-id="abc">Fresh</section></body>')));
    const done = nextMessage('ewb-inspector-refreshed', 'r1');
    bridge().refresh({ key: 'r1', selector: '[data-id="abc"]', pageId: 5 });
    expect(await done).toMatchObject({ key: 'r1', ok: true });
    expect(document.querySelector('[data-id="abc"]')?.textContent).toBe('Fresh');
  });

  it('refresh reports failure (parent falls back to a reload) when the fetch fails', async () => {
    page('<section data-id="abc">Old</section>');
    vi.stubGlobal('fetch', vi.fn(async () => new Response('nope', { status: 500 })));
    const done = nextMessage('ewb-inspector-refreshed', 'r2');
    bridge().refresh({ key: 'r2', selector: '[data-id="abc"]', pageId: 5 });
    expect(await done).toMatchObject({ key: 'r2', ok: false });
    expect(document.querySelector('[data-id="abc"]')?.textContent).toBe('Old');
  });

  it('refresh says other-page (parent does nothing) for an edit to another page', async () => {
    page('<section data-id="abc">Old</section>', 5);
    const fetchSpy = vi.fn();
    vi.stubGlobal('fetch', fetchSpy);
    const done = nextMessage('ewb-inspector-refreshed', 'r3');
    bridge().refresh({ key: 'r3', selector: '[data-id="abc"]', pageId: 77 });
    expect(await done).toMatchObject({ key: 'r3', ok: false, reason: 'other-page' });
    expect(fetchSpy).not.toHaveBeenCalled();
  });

  it('a page-level edit swaps the whole page document instead of reloading', async () => {
    page('<div data-elementor-id="5"><section>Old colour</section></div><footer>site footer</footer>');
    const footer = document.querySelector('footer');
    vi.stubGlobal('fetch', vi.fn(async () => new Response(
      '<body><div data-elementor-id="5"><section>New colour</section></div><footer>site footer</footer></body>',
    )));
    const done = nextMessage('ewb-inspector-refreshed', 'r5');
    bridge().refresh({ key: 'r5', swapSelector: '[data-elementor-id="5"]', pageId: 5 });
    expect(await done).toMatchObject({ key: 'r5', ok: true });
    expect(document.querySelector('[data-elementor-id="5"]')?.textContent).toBe('New colour');
    expect(document.querySelector('footer'), 'outside the document is untouched').toBe(footer);
  });

  it('falls back from a new element to the page document', async () => {
    page('<div data-elementor-id="5"><section data-id="old">A</section></div>');
    vi.stubGlobal('fetch', vi.fn(async () => new Response(
      '<body><div data-elementor-id="5"><section data-id="old">A</section><section data-id="new">B</section></div></body>',
    )));
    const done = nextMessage('ewb-inspector-refreshed', 'r6');
    bridge().refresh({ key: 'r6', selector: '[data-id="new"]', swapSelector: '[data-elementor-id="5"]', pageId: 5 });
    expect(await done).toMatchObject({ key: 'r6', ok: true });
    expect(document.querySelector('[data-id="new"]')?.textContent).toBe('B');
  });

  it('never deletes the page body when its document is missing from the fresh page', async () => {
    page('<div data-elementor-id="5"><section>Keep me</section></div>');
    vi.stubGlobal('fetch', vi.fn(async () => new Response('<body><main>switched builder</main></body>')));
    const done = nextMessage('ewb-inspector-refreshed', 'r7');
    bridge().refresh({ key: 'r7', swapSelector: '[data-elementor-id="5"]', pageId: 5 });
    expect(await done).toMatchObject({ key: 'r7', ok: false });
    expect(document.querySelector('[data-elementor-id="5"]')?.textContent).toBe('Keep me');
  });

  it('a page-level edit asks for a reload instead of guessing a section', async () => {
    page('<main>x</main>');
    const done = nextMessage('ewb-inspector-refreshed', 'r4');
    bridge().refresh({ key: 'r4', pageId: 5 });
    expect(await done).toMatchObject({ key: 'r4', ok: false, reason: 'page-level' });
  });
});

describe('soft page refresh (instead of a reload)', () => {
  const serve = (html: string) => vi.stubGlobal('fetch', vi.fn(async () => new Response(html)));
  const doc = (body: string, head = '') => `<html><head>${head}</head><body>${body}</body></html>`;
  afterEach(() => { bridge().setBaseline(null); });
  // jsdom has no layout; give every element a box so size filtering keeps them.
  const box = { x: 0, y: 0, top: 0, left: 0, right: 100, bottom: 20, width: 100, height: 20, toJSON() { return this; } };

  it('never marks an element that only changed invisibly (a nonce), even though it was swapped', async () => {
    const card = (nonce: string, title: string) =>
      `<main><form data-nonce="${nonce}"><button>Order</button></form><h2>${title}</h2></main>`;
    page(card('aaa', 'Menu'));
    bridge().setBaseline(doc(card('aaa', 'Menu')));
    serve(doc(card('bbb', 'Menu')));
    const spy = vi.spyOn(Element.prototype, 'getBoundingClientRect').mockReturnValue(box as DOMRect);
    const done = nextMessage('ewb-inspector-soft-refreshed', 'k9');
    bridge().softRefresh({ key: 'k9' });
    expect(await done).toMatchObject({ ok: true, swapped: 1, marked: false });
    expect(outlines()).toHaveLength(0);
    expect(badges()).toHaveLength(0);
    spy.mockRestore();
  });

  it('swaps only the element that changed between the two server renders', async () => {
    const before = '<header id="top"><h1>Brand</h1><nav>Menu</nav></header>'
      + '<main><section data-id="a"><h2>Old title</h2><p>Copy</p></section><section data-id="b">Other</section></main>';
    page(before);
    const header = document.getElementById('top');
    const other = document.querySelector('[data-id="b"]');
    const copy = document.querySelector('[data-id="a"] p');
    bridge().setBaseline(doc(before));
    serve(doc(before.replace('Old title', 'New title')));

    const done = nextMessage('ewb-inspector-soft-refreshed', 'k1');
    const spy = vi.spyOn(Element.prototype, 'getBoundingClientRect').mockReturnValue(box as DOMRect);
    bridge().softRefresh({ key: 'k1' });
    expect(await done).toMatchObject({ key: 'k1', ok: true, swapped: 1, marked: true });
    expect(outlines()).toHaveLength(1);
    expect(badges()[0].textContent).toBe('Heading updated');
    spy.mockRestore();
    expect(document.querySelector('[data-id="a"] h2')?.textContent).toBe('New title');
    // Everything else is the very same node — nothing repainted.
    expect(document.getElementById('top')).toBe(header);
    expect(document.querySelector('[data-id="b"]')).toBe(other);
    expect(document.querySelector('[data-id="a"] p')).toBe(copy);
  });

  it('matches through what scripts did to the live page (classes added, admin bar gone)', async () => {
    const server = '<div id="wpadminbar">bar</div><section class="hero"><h2>Hi</h2></section><footer>F</footer>';
    page('<section class="hero is-animated"><h2>Hi</h2></section><footer>F</footer>');
    bridge().setBaseline(doc(server));
    serve(doc(server.replace('<footer>F</footer>', '<footer>New footer</footer>')));
    const hero = document.querySelector('section');

    const done = nextMessage('ewb-inspector-soft-refreshed', 'k2');
    bridge().softRefresh({ key: 'k2' });
    expect(await done).toMatchObject({ ok: true, swapped: 1 });
    expect(document.querySelector('footer')?.textContent).toBe('New footer');
    expect(document.querySelector('section')).toBe(hero);
  });

  it('shows a CSS-only change by updating the stylesheet, without touching the page', async () => {
    const body = '<main><p>Same</p></main>';
    page(body);
    const style = document.createElement('style');
    style.textContent = 'p{color:red}';
    document.head.appendChild(style);
    const p = document.querySelector('main p');
    bridge().setBaseline(doc(body, '<style>p{color:red}</style>'));
    serve(doc(body, '<style>p{color:blue}</style>'));

    const done = nextMessage('ewb-inspector-soft-refreshed', 'k3');
    bridge().softRefresh({ key: 'k3' });
    // No mark of its own: the chat marks the edit's target instead.
    expect(await done).toMatchObject({ ok: true, swapped: 0, styles: 1, marked: false });
    expect(style.textContent).toBe('p{color:blue}');
    expect(document.querySelector('main p')).toBe(p);
    style.remove();
  });

  it('reports ok with nothing to do when the page did not change', async () => {
    const body = '<main><p>Same</p></main>';
    page(body);
    bridge().setBaseline(doc(body));
    serve(doc(body));
    const done = nextMessage('ewb-inspector-soft-refreshed', 'k4');
    bridge().softRefresh({ key: 'k4' });
    expect(await done).toMatchObject({ ok: true, swapped: 0, styles: 0, marked: false });
  });

  it('asks for a real reload when the page changed shape', async () => {
    page('<main><p>One</p></main>');
    bridge().setBaseline(doc('<main><p>One</p></main>'));
    serve(doc('<main><p>One</p></main><aside>new top-level block</aside>'));
    const done = nextMessage('ewb-inspector-soft-refreshed', 'k5');
    bridge().softRefresh({ key: 'k5' });
    expect(await done).toMatchObject({ ok: false, reason: 'structure-changed' });
    expect(document.querySelector('aside')).toBeNull();
  });

  it('replaces the parent when a new element appears inside it', async () => {
    const before = '<main><ul class="list"><li>A</li></ul></main>';
    page(before);
    bridge().setBaseline(doc(before));
    serve(doc('<main><ul class="list"><li>A</li><li>B</li></ul></main>'));
    const done = nextMessage('ewb-inspector-soft-refreshed', 'k6');
    bridge().softRefresh({ key: 'k6' });
    expect(await done).toMatchObject({ ok: true, swapped: 1 });
    expect(document.querySelectorAll('ul.list li')).toHaveLength(2);
  });

  it('asks for a reload when it has no baseline to compare with', async () => {
    page('<main>x</main>');
    const fetchSpy = vi.fn();
    vi.stubGlobal('fetch', fetchSpy);
    const done = nextMessage('ewb-inspector-soft-refreshed', 'k7');
    bridge().softRefresh({ key: 'k7' });
    expect(await done).toMatchObject({ ok: false, reason: 'no-baseline' });
    expect(fetchSpy).not.toHaveBeenCalled();
  });

  it('snapshot keeps the current server render as the baseline', async () => {
    const before = '<main><h2>Before</h2></main>';
    page(before);
    serve(doc(before));
    bridge().snapshot();
    await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(1));
    serve(doc('<main><h2>After</h2></main>'));
    const done = nextMessage('ewb-inspector-soft-refreshed', 'k8');
    bridge().softRefresh({ key: 'k8' });
    expect(await done).toMatchObject({ ok: true, swapped: 1 });
    expect(document.querySelector('main h2')?.textContent).toBe('After');
  });
});

describe('picked-element selector', () => {
  it('points back at exactly the picked element when sibling tags mix', () => {
    page('<div class="entry"><h2>Title</h2><p>first</p><blockquote><p>quote</p></blockquote><p class="has-text-color">picked</p><p>after</p></div>');
    const picked = document.querySelectorAll('.entry > p')[1];
    const sel = bridge().selectorFor(picked);
    expect(sel).not.toContain('nth-child');
    const hits = document.querySelectorAll(sel);
    expect(hits).toHaveLength(1);
    expect(hits[0]).toBe(picked);

    bridge().set({ key: 's1', state: 'working', selector: sel, pageId: 5 });
    expect(outlines()).toHaveLength(1);
    expect(badges()[0].textContent).toBe('Editing paragraph…');
  });
});
