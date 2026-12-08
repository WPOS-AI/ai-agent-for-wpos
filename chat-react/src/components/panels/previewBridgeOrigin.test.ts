/**
 * Issue #58: the front-end preview bridge (assets/js/preview-bridge.js) used
 * to run click/type for ANY page that framed the site. It now needs the
 * server-injected config, an allow-listed origin, window.parent as source and
 * the per-page handshake token. The real file is evaluated in jsdom.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import bridgeSrc from '../../../../assets/js/preview-bridge.js?raw';

const APP = 'https://app.wpos.ai';
const TOKEN = 'tok_0123456789abcdef0123456789abcdef';

interface Harness { posted: { msg: any; origin: string }[]; fakeParent: Window }

const added: EventListener[] = [];
const realAdd = window.addEventListener.bind(window);

function boot(cfg: unknown = { token: TOKEN, origins: [APP, 'http://localhost'] }): Harness {
  const posted: Harness['posted'] = [];
  const fakeParent = { postMessage: (msg: any, origin: string) => posted.push({ msg, origin }) } as unknown as Window;
  Object.defineProperty(window, 'top', { value: {}, configurable: true });
  Object.defineProperty(window, 'parent', { value: fakeParent, configurable: true });
  (window as any).__WPOS_PREVIEW_BRIDGE = cfg;
  window.addEventListener = ((t: string, fn: EventListener, o?: any) => { if (t === 'message') added.push(fn); realAdd(t, fn, o); }) as any;
  (0, eval)(bridgeSrc);
  window.addEventListener = realAdd as any;
  return { posted, fakeParent };
}

function send(h: Harness, data: any, opts: { origin?: string; source?: unknown } = {}) {
  const ev = new MessageEvent('message', { data, origin: opts.origin ?? APP });
  Object.defineProperty(ev, 'source', { value: 'source' in opts ? opts.source : h.fakeParent });
  window.dispatchEvent(ev);
}

const cmd = (action: string, payload: any, token: string | null = TOKEN) =>
  ({ type: 'wpos_preview_command', action, payload, requestId: 'r1', ...(token === null ? {} : { token }) });

let btn: HTMLButtonElement; let clicks: number; let input: HTMLInputElement; let pw: HTMLInputElement;

beforeEach(() => {
  document.body.innerHTML = '<button id="b">go</button><input id="t" type="text"><input id="p" type="password">';
  btn = document.getElementById('b') as HTMLButtonElement;
  input = document.getElementById('t') as HTMLInputElement;
  pw = document.getElementById('p') as HTMLInputElement;
  clicks = 0;
  btn.addEventListener('click', () => { clicks++; });
});
afterEach(() => {
  // each test evals the script again; drop the listeners that eval added
  added.forEach((fn) => window.removeEventListener('message', fn));
  added.length = 0;
  vi.restoreAllMocks();
  delete (window as any).__WPOS_PREVIEW_BRIDGE;
});

describe('preview bridge hardening (#58)', () => {
  it('ignores a message from a foreign origin even with the right token', () => {
    const h = boot();
    send(h, cmd('click', { selector: '#b' }), { origin: 'https://evil.example' });
    expect(clicks).toBe(0);
    expect(h.posted.filter((p) => p.msg.type === 'wpos_preview_result')).toHaveLength(0);
  });

  it('ignores an allowed origin that has no handshake token or a wrong one', () => {
    const h = boot();
    send(h, cmd('click', { selector: '#b' }, null));
    send(h, cmd('click', { selector: '#b' }, TOKEN.slice(0, -1) + 'x'));
    expect(clicks).toBe(0);
  });

  it('ignores a message whose source is not window.parent', () => {
    const h = boot();
    send(h, cmd('click', { selector: '#b' }), { source: window });
    send(h, cmd('click', { selector: '#b' }), { source: {} });
    expect(clicks).toBe(0);
  });

  it('honours click and replies only to the sender origin with the correct handshake', () => {
    const h = boot();
    send(h, cmd('click', { selector: '#b' }));
    expect(clicks).toBe(1);
    const res = h.posted.find((p) => p.msg.type === 'wpos_preview_result')!;
    expect(res.origin).toBe(APP);
    expect(res.msg.result.success).toBe(true);
  });

  it('only reveals the token in the ready message to allow-listed origins, never "*"', () => {
    const h = boot();
    const ready = h.posted.filter((p) => p.msg.type === 'wpos_preview_ready');
    expect(ready.map((p) => p.origin).sort()).toEqual(['http://localhost', APP].sort());
    expect(h.posted.some((p) => p.origin === '*')).toBe(false);
  });

  it('is inert without server config', () => {
    const h = boot(null);
    send(h, cmd('click', { selector: '#b' }));
    expect(clicks).toBe(0);
    expect(h.posted).toHaveLength(0);
  });

  it('refuses type unless the element was targeted, and never on password fields', () => {
    const h = boot();
    send(h, cmd('type', { selector: '#t', text: 'hello' }));
    expect(input.value).toBe('');
    send(h, cmd('highlight', { selector: '#t' }));
    send(h, cmd('type', { selector: '#t', text: 'hello' }));
    expect(input.value).toBe('hello');
    send(h, cmd('highlight', { selector: '#p' }));
    send(h, cmd('type', { selector: '#p', text: 'secret' }));
    expect(pw.value).toBe('');
  });

  it('refuses click on password and payment fields', () => {
    const h = boot();
    const click = vi.fn();
    pw.addEventListener('click', click);
    send(h, cmd('click', { selector: '#p' }));
    expect(click).not.toHaveBeenCalled();
    document.body.insertAdjacentHTML('beforeend', '<input id="cc" autocomplete="cc-number">');
    document.getElementById('cc')!.addEventListener('click', click);
    send(h, cmd('click', { selector: '#cc' }));
    expect(click).not.toHaveBeenCalled();
  });
});
