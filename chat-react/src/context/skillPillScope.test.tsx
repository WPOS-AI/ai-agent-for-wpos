/**
 * The composer's pending attachments are scoped to the conversation they were added in.
 *
 * They used to be one shared tray, so a skill, image or file attached in one chat showed up in whichever chat was opened
 * next and went out with ITS message (a "Use skill" pill became `@skill message` in an unrelated chat, loading the skill's
 * instructions and spending credits). Through the real ChatProvider and the real sidebar:
 *  - each chat shows only its own pending skills, images, files and dragged-in chats;
 *  - returning to a chat restores its tray exactly as it was;
 *  - a send carries only that chat's tray, and clears only that chat's tray;
 *  - "New task" opens a fresh, empty composer without touching any chat's tray.
 */
import { beforeEach, afterEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render } from '@testing-library/react';

type Handler = (msg: unknown) => void;
const handlers = new Map<string, Set<Handler>>();

const base: Record<string, unknown> = {
  on(type: string, fn: Handler) {
    if (!handlers.has(type)) handlers.set(type, new Set());
    handlers.get(type)!.add(fn);
    return () => handlers.get(type)?.delete(fn);
  },
  onConnect: () => () => {},
  onDisconnect: () => () => {},
  onError: () => () => {},
  onFlush: () => () => {},
  connect: () => Promise.resolve(),
  retryMcpSetupSilently: () => false,
  conversationId: null,
  isConnected: true,
  sendPrompt: vi.fn(),
};
const sentPrompt = () => base.sendPrompt as ReturnType<typeof vi.fn>;

const fakeWs = new Proxy(base, {
  get(target, prop) {
    if (prop in target) return target[prop as string];
    // Any `onXxx(handler)` subscription the provider adds later returns an unsubscribe function, like the real service.
    if (typeof prop === 'string' && /^on[A-Z]/.test(prop)) return () => () => {};
    return () => undefined;
  },
});

vi.mock('@/services/websocket', () => ({
  WebSocketService: class {},
  getWebSocketService: () => fakeWs,
  destroyWebSocketService: () => {},
  parkWebSocketService: () => {},
  hasParkedWebSocket: () => false,
  takeParkedWebSocketService: () => false,
}));

import { ChatProvider, useChat } from '@/context/ChatContext';
import { LayoutProvider } from '@/context/LayoutContext';
import { ConversationsPanel } from '@/components/ConversationsPanel';

let ctx: ReturnType<typeof useChat> | null = null;
function Probe() {
  ctx = useChat();
  return null;
}

const SKILL = 'application/vnd.wpos.skill';
const ids = () => (ctx?.attachedFiles ?? []).map((f) => f.id);
const skills = () => (ctx?.attachedFiles ?? []).filter((f) => f.type === SKILL).map((f) => f.id);
const refs = () => (ctx?.referencedConversations ?? []).map((r) => r.id);
const file = (id: string, type: string) => ({ id, name: id, type, size: 10, path: id });

const TITLES: Record<string, string> = { c1: 'Chat one', c2: 'Chat two', c3: 'Chat three' };
const convo = (id: string) => ({ id, title: TITLES[id], created_at: '2026-11-01T00:00:00Z', updated_at: '2026-11-01T00:00:00Z', message_count: 2, is_favorite: false });
const json = (body: unknown) =>
  Promise.resolve({
    ok: true,
    status: 200,
    headers: { get: () => 'application/json' },
    json: () => Promise.resolve(body),
    text: () => Promise.resolve(JSON.stringify(body)),
  } as unknown as Response);

beforeEach(() => {
  handlers.clear();
  localStorage.clear();
  sessionStorage.clear();
  sentPrompt().mockClear();
  vi.stubGlobal('fetch', vi.fn((url: string, init?: RequestInit) => {
    const u = String(url);
    if (init?.method === 'POST' && /\/conversations$/.test(u)) return json({ conversation: { ...convo('c1'), id: 'fresh', title: 'Fresh' } });
    if (/\/conversations\?/.test(u)) return json({ conversations: ['c1', 'c2', 'c3'].map(convo), hasMore: false, total: 3 });
    const m = /\/conversations\/(c[123])/.exec(u);
    if (m) return json({ conversation: convo(m[1]), messages: [] });
    return json({});
  }));
  (window as unknown as Record<string, unknown>).wposConfig = {
    wsUrl: 'ws://localhost/ws', token: 't', restUrl: 'http://localhost/wp-json/', pluginUrl: 'http://localhost/plugin/', apiUrl: 'http://api.test/api', licenseKey: 'k',
  };
});
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

async function setup() {
  render(<LayoutProvider><ChatProvider><Probe /><ConversationsPanel /></ChatProvider></LayoutProvider>);
  await act(async () => { await new Promise((r) => setTimeout(r, 600)); });
  const open = async (title: string) => {
    const row = Array.from(document.querySelectorAll('*')).find((e) => e.children.length === 0 && e.textContent === title) as HTMLElement | undefined;
    if (!row) throw new Error(`no sidebar row "${title}": ${document.body.textContent?.slice(0, 160)}`);
    await act(async () => { fireEvent.click(row); });
    await act(async () => { await new Promise((r) => setTimeout(r, 80)); });
  };
  return { open };
}

describe('the composer tray belongs to its conversation', () => {
  it('shows each chat only its own skills, images, files and dragged-in chats, and restores them on return', async () => {
    const { open } = await setup();
    await open('Chat one');
    expect(ctx!.currentConversation?.id).toBe('c1');
    act(() => ctx!.attachSkill('component-library'));
    act(() => ctx!.attachExistingFile(file('img-1', 'image/png')));
    act(() => ctx!.attachExistingFile(file('doc-1', 'application/pdf')));
    act(() => ctx!.attachConversationRef({ id: 'c3', title: 'Chat three' }));
    const chatOne = ids();
    expect(chatOne).toEqual(['skill:component-library', 'img-1', 'doc-1']);
    expect(refs()).toEqual(['c3']);

    await open('Chat two');
    expect(ctx!.currentConversation?.id).toBe('c2');
    expect(ids()).toEqual([]); // nothing from chat one
    expect(refs()).toEqual([]);
    act(() => ctx!.attachSkill('composio-mcp'));
    act(() => ctx!.attachExistingFile(file('img-2', 'image/jpeg')));
    expect(ids()).toEqual(['skill:composio-mcp', 'img-2']);

    await open('Chat one');
    expect(ids()).toEqual(chatOne); // exactly as it was
    expect(refs()).toEqual(['c3']);

    await open('Chat two');
    expect(ids()).toEqual(['skill:composio-mcp', 'img-2']);
    expect(refs()).toEqual([]);
  });

  it('removing a pending item removes it from this chat only', async () => {
    const { open } = await setup();
    await open('Chat one');
    act(() => ctx!.attachSkill('component-library'));
    await open('Chat two');
    act(() => ctx!.attachSkill('component-library'));
    act(() => ctx!.removeAttachedFile('skill:component-library'));
    expect(skills()).toEqual([]);
    await open('Chat one');
    expect(skills()).toEqual(['skill:component-library']);
  });

  it("a send carries only that chat's tray and clears only that chat's tray", async () => {
    const { open } = await setup();
    await open('Chat one');
    act(() => ctx!.attachSkill('component-library'));
    act(() => ctx!.attachExistingFile(file('doc-1', 'application/pdf')));
    await open('Chat two');
    act(() => ctx!.attachSkill('composio-mcp'));
    act(() => ctx!.attachExistingFile(file('img-2', 'image/jpeg')));

    // Chat two sends: only its own skill and file go out.
    await act(async () => { await ctx!.sendMessage('what is 2+2?'); });
    expect(sentPrompt()).toHaveBeenCalledTimes(1);
    const [text2, files2] = sentPrompt().mock.calls[0] as [string, Array<{ id: string }>];
    expect(text2).toBe('@composio-mcp what is 2+2?');
    expect((files2 ?? []).map((f) => f.id)).toEqual(['img-2']);
    expect(ids()).toEqual([]); // chat two's tray is consumed

    // Chat one is untouched, and its own send carries only its own.
    await open('Chat one');
    expect(ids()).toEqual(['skill:component-library', 'doc-1']);
    sentPrompt().mockClear();
    await act(async () => { await ctx!.sendMessage('hello'); });
    const [text1, files1] = sentPrompt().mock.calls[0] as [string, Array<{ id: string }>];
    expect(text1).toBe('@component-library hello');
    expect((files1 ?? []).map((f) => f.id)).toEqual(['doc-1']);
    expect(ids()).toEqual([]);
  });

  it('a chat with nothing pending sends a plain message, however many skills other chats have', async () => {
    const { open } = await setup();
    await open('Chat one');
    act(() => ctx!.attachSkill('component-library'));
    await open('Chat three');
    await act(async () => { await ctx!.sendMessage('What is 2+2?'); });
    const [text, files] = sentPrompt().mock.calls[0] as [string, unknown[] | undefined];
    expect(text).toBe('What is 2+2?'); // no @skill leaked in
    expect(files ?? []).toEqual([]);
  });

  it('"New task" opens a fresh, empty composer and leaves every chat\'s tray alone', async () => {
    const { open } = await setup();
    await open('Chat one');
    act(() => ctx!.attachSkill('component-library'));
    act(() => ctx!.startNewChat());
    expect(ctx!.currentConversation).toBeNull();
    expect(ids()).toEqual([]); // a new chat does not inherit chat one's pending skill

    act(() => ctx!.attachSkill('composio-mcp')); // pending in the new chat
    expect(ids()).toEqual(['skill:composio-mcp']);

    await open('Chat two');
    expect(ids()).toEqual([]); // and chat two does not see it either

    act(() => ctx!.startNewChat());
    expect(ids()).toEqual([]); // New task again: a fresh tray, the old new-chat leftovers are gone

    await open('Chat one');
    expect(ids()).toEqual(['skill:component-library']); // chat one still has its own
  });

  it('pending attachments in a new chat go with the chat created from it', async () => {
    const { open } = await setup();
    act(() => ctx!.startNewChat());
    act(() => ctx!.attachSkill('component-library'));
    await act(async () => { await ctx!.createConversation('Fresh'); });
    expect(skills()).toEqual(['skill:component-library']);
    await open('Chat one');
    expect(ids()).toEqual([]);
  });
});
