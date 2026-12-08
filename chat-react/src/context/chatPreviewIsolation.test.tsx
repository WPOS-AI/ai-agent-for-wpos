import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, render, waitFor } from '@testing-library/react';
import type { WSMessage } from '../types';

type Handler = (event: any) => void;
class Socket {
  handlers = new Map<string, Set<Handler>>();
  conversationId: string | null = null;
  isConnected = true;
  onConnect = () => () => {};
  onFlush = () => () => {};
  onDisconnect = () => () => {};
  onError = () => () => {};
  connect = vi.fn(async (id?: string) => { this.conversationId = id ?? null; });
  sendPrompt = vi.fn();
  setConversationId = vi.fn((id: string | null) => { this.conversationId = id; });
  on(type: string, handler: Handler) {
    if (!this.handlers.has(type)) this.handlers.set(type, new Set());
    this.handlers.get(type)!.add(handler);
    return () => this.handlers.get(type)?.delete(handler);
  }
  emit(type: string, data: object = {}) {
    if (type === 'conversation_created') this.conversationId = (data as { conversationId: string }).conversationId;
    this.handlers.get(type)?.forEach((h) => h({ type, ...data }));
  }
}
const sockets: Socket[] = [];
let live: Socket | null = null;
const parked = new Map<string, Socket>();
vi.mock('../services/websocket', () => ({
  WebSocketService: class {},
  getWebSocketService: () => {
    if (!live) {
      const socket = new Socket();
      live = new Proxy(socket, { get: (target, key) => key in target ? Reflect.get(target, key) : () => undefined });
      sockets.push(live);
    }
    return live;
  },
  destroyWebSocketService: () => { live = null; },
  hasParkedWebSocket: (id: string) => parked.has(id),
  takeParkedWebSocketService: (id: string) => {
    const socket = parked.get(id);
    if (!socket) return false;
    socket.handlers.clear();
    live = socket;
    parked.delete(id);
    return true;
  },
  discardParkedWebSocketService: (id: string) => parked.delete(id),
  parkWebSocketService: (id: string, signal: (kind: string, id: string) => void, _allow: unknown, preview: (event: WSMessage, id: string) => void) => {
    const socket = live!;
    parked.set(id, socket);
    live = null;
    for (const type of ['tool_use', 'tool_result', 'result']) socket.on(type, (event) => preview(event, id));
    socket.on('result', () => { parked.delete(id); signal('done', id); });
  },
}));

import { ChatProvider, useChat } from './ChatContext';
import { LayoutProvider, useLayout } from './LayoutContext';
let chat: ReturnType<typeof useChat>;
let layout: ReturnType<typeof useLayout>;
function Probe() { chat = useChat(); layout = useLayout(); return null; }
const renderChat = () => render(<LayoutProvider><ChatProvider><Probe /></ChatProvider></LayoutProvider>);
const json = (data: object) => Promise.resolve({ ok: true, status: 200, headers: { get: () => 'application/json' }, json: () => Promise.resolve(data), text: () => Promise.resolve(JSON.stringify(data)) } as unknown as Response);
const history = new Map<string, object[]>();
let slowChat: string | null = null;
let resolveSlow: ((response: Response) => void) | null = null;

beforeEach(() => {
  sockets.length = 0; live = null; parked.clear(); history.clear(); slowChat = null; resolveSlow = null;
  localStorage.clear(); sessionStorage.clear();
  window.wposConfig = { wsUrl: 'ws://test', token: 'test', apiUrl: 'http://api.test/api', restUrl: 'http://site.test/wp-json/', siteUrl: 'http://site.test', pluginUrl: 'http://site.test/plugin/' } as typeof window.wposConfig;
  vi.stubGlobal('fetch', vi.fn((input: RequestInfo | URL) => {
    const id = String(input).match(/\/conversations\/([^/?]+)(?:\?|$)/)?.[1];
    if (id === slowChat) return new Promise<Response>((resolve) => { resolveSlow = resolve; });
    if (id) return json({ conversation: { id, title: id }, messages: history.get(id) ?? [] });
    if (/\/conversations(?:\?|$)/.test(String(input))) return json({ conversations: [], total: 0, hasMore: false });
    return json({});
  }));
});
afterEach(() => { cleanup(); vi.unstubAllGlobals(); });
const begin = async (id: string) => {
  await act(async () => { await chat.sendMessage(`Build ${id}`); });
  await act(async () => { live!.emit('conversation_created', { conversationId: id }); });
};
const pageTool = (socket: Socket, id: number, slug: string) => {
  socket.emit('tool_use', { tool: { id: `tool-${id}`, name: 'mcp__wp-mcp__create_page', displayName: 'Create page', input: {}, status: 'running' } });
  socket.emit('tool_result', { toolId: `tool-${id}`, result: JSON.stringify({ id, url: `http://site.test/${slug}/`, title: slug }) });
};

describe('per-chat previews and connections', () => {
  it('restores page and widget previews independently, including Home → chat', async () => {
    renderChat();
    await begin('A');
    await act(async () => { live!.emit('result', { content: 'Done' }); chat.openPagePreview('http://site.test/a/'); });
    act(() => chat.startNewChat());
    expect(chat.pagePreview).toBeNull();
    expect(chat.widgetPreview).toBeNull();
    await begin('B');
    act(() => { chat.setWidgetPreview({ widgetId: 22, previewUrl: 'http://site.test/widget-b' }); layout.setActiveRightPanel('widget-preview'); });
    await act(async () => { live!.emit('result', { content: 'Done' }); });
    await act(async () => { await chat.selectConversation('A'); });
    expect(chat.pagePreview?.url).toBe('http://site.test/a/');
    expect(chat.widgetPreview).toBeNull();
    await act(async () => { await chat.selectConversation('B'); });
    expect(chat.pagePreview).toBeNull();
    expect(chat.widgetPreview?.widgetId).toBe(22);
    act(() => chat.startNewChat());
    await act(async () => { await chat.selectConversation('A'); });
    expect(chat.pagePreview?.url).toBe('http://site.test/a/');
  });

  it('keeps three running chats on separate sessions and restores a page built in the background', async () => {
    renderChat();
    await begin('A'); const a = live!;
    act(() => chat.openPagePreview('http://site.test/stale/'));
    act(() => chat.startNewChat());
    expect(a.conversationId).toBe('A');
    await begin('B'); const b = live!;
    act(() => chat.openPagePreview('http://site.test/b/'));
    act(() => chat.startNewChat());
    await begin('C'); const c = live!;
    act(() => chat.openPagePreview('http://site.test/c/'));
    expect(new Set([a, b, c]).size).toBe(3);
    await act(async () => { pageTool(a, 101, 'landing'); a.emit('result', { content: 'Landing built' }); });
    expect(chat.pagePreview?.url).toBe('http://site.test/c/');
    expect(c.conversationId).toBe('C');
    await act(async () => { await chat.selectConversation('A'); });
    expect(chat.pagePreview?.url).toBe('http://site.test/landing/');
    expect(live!.connect).toHaveBeenLastCalledWith('A');
    await act(async () => { await chat.selectConversation('B'); });
    expect(live).toBe(b);
    expect(chat.pagePreview?.url).toBe('http://site.test/b/');
  });

  it('authenticates the selected chat before its slow transcript finishes loading', async () => {
    renderChat(); await begin('A');
    act(() => live!.emit('result', { content: 'Done' }));
    slowChat = 'B';
    let selection: Promise<void>;
    act(() => { selection = chat.selectConversation('B'); });
    await waitFor(() => expect(live!.connect).toHaveBeenCalledWith('B'));
    expect(live!.conversationId).toBe('B');
    act(() => chat.startNewChat());
    slowChat = null;
    await act(async () => { resolveSlow!(await json({ conversation: { id: 'B' }, messages: [] })); await selection!; });
    expect(chat.currentConversation).toBeNull();
    expect(live!.conversationId).toBeNull();
  });

  it('keeps a pending page when a background chat is reopened before it finishes', async () => {
    renderChat(); await begin('A'); const a = live!;
    act(() => chat.openPagePreview('http://site.test/old/'));
    act(() => chat.startNewChat()); await begin('B');
    await act(async () => { pageTool(a, 102, 'new-landing'); });
    expect(chat.pagePreview).toBeNull();
    await act(async () => { await chat.selectConversation('A'); });
    expect(live).toBe(a);
    expect(chat.pagePreview?.url).toBe('http://site.test/old/');
    await act(async () => { a.emit('result', { content: 'Built' }); });
    await waitFor(() => expect(chat.pagePreview?.url).toBe('http://site.test/new-landing/'));
  });

  it('recovers the Landing page from its own saved tool results after a reload', async () => {
    history.set('A', [{ id: 'reply', role: 'assistant', content: 'Landing built', metadata: { tools: [{ id: 'create', name: 'mcp__wp-mcp__create_page', input: {}, status: 'success', result: JSON.stringify({ id: 55, url: 'http://site.test/landing/', title: 'Landing' }) }] } }]);
    renderChat();
    await act(async () => { await chat.selectConversation('A'); });
    await waitFor(() => expect(chat.pagePreview?.url).toBe('http://site.test/landing/'));
    expect(layout.activeRightPanel).toBe('page-preview');
  });
});
