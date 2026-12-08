import '@testing-library/jest-dom/vitest';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { ChatProvider, useChat } from './ChatContext';
import { LayoutProvider } from './LayoutContext';
import { Message } from '../components/chat/Message';
import { DocViewerPanel } from '../components/panels/DocViewerPanel';

const ws = new Proxy({
  on: () => () => {}, onConnect: () => () => {}, onDisconnect: () => () => {}, onFlush: () => () => {},
  onError: () => () => {}, connect: () => Promise.resolve(), conversationId: null,
}, { get: (target, key) => key in target ? target[key as keyof typeof target] : () => undefined });
vi.mock('@/services/websocket', () => ({
  WebSocketService: class {}, getWebSocketService: () => ws, destroyWebSocketService: () => {},
  parkWebSocketService: () => {},
  hasParkedWebSocket: () => false,
  takeParkedWebSocketService: () => false,
}));
vi.mock('@/hooks/useWorkspaceFiles', () => ({ useWorkspaceFiles: () => ({ files: [] }) }));
vi.mock('@/hooks/useSiteMedia', () => ({ useSiteMedia: () => ({ media: [] }) }));

let ctx: ReturnType<typeof useChat>;
function Probe() {
  ctx = useChat();
  const doc = ctx.openedDocs.find(d => d.id === ctx.activeDocId);
  return doc ? <DocViewerPanel path={doc.path} name={doc.name} /> : null;
}
const fetchMock = vi.fn(async (input: RequestInfo | URL) => {
  const isFile = String(input).includes('/upload/serve/');
  return new Response(isFile ? '# Nested workspace report' : JSON.stringify({ conversations: [], hasMore: false }), {
    status: 200, headers: { 'Content-Type': isFile ? 'text/markdown' : 'application/json' },
  });
});
beforeEach(() => {
  localStorage.clear(); sessionStorage.clear(); fetchMock.mockClear();
  vi.stubGlobal('fetch', fetchMock);
  window.wposConfig = {
    apiUrl: 'https://api.test/api', siteId: 'site-1', siteUrl: 'https://site.test',
    wsUrl: 'ws://localhost/ws', token: 'test', restUrl: 'http://localhost/wp-json/', pluginUrl: 'http://localhost/plugin/',
  } as Window['wposConfig'];
});
afterEach(() => { cleanup(); vi.unstubAllGlobals(); delete window.wposConfig; });
function mount(content: string) {
  render(<LayoutProvider><ChatProvider>
    <Message message={{ id: 'artifact', role: 'assistant', timestamp: 1, content }} isLastAssistant />
    <Probe />
  </ChatProvider></LayoutProvider>);
}

it('keeps the folder through Markdown click, real ChatProvider doc state and viewer fetch', async () => {
  mount('[Nested report](/workspace/workspace/report.md)');
  const link = screen.getByRole('link', { name: 'Nested report' });
  expect(link).toHaveAttribute('href', 'https://api.test/api/upload/serve/site-1/workspace/report.md');
  fireEvent.click(link);
  await screen.findByRole('heading', { name: 'Nested workspace report' });
  expect(ctx.openedDocs[0].path).toBe('workspace/report.md');
  const requests = fetchMock.mock.calls.map(([url]) => String(url)).filter(url => url.includes('/upload/serve/'));
  expect(requests).toEqual(['https://api.test/api/upload/serve/site-1/workspace/report.md']);
});

it('keeps repeated folders in inline and linked image URLs and the actual image viewer', async () => {
  mount('![Inline nested](/workspace/workspace/workspace/inline.png)\n\n[![Linked nested](/workspace/workspace/image.png)](/workspace/workspace/image.png)');
  expect(screen.getByAltText('Inline nested')).toHaveAttribute('src', 'https://api.test/api/upload/serve/site-1/workspace/workspace/inline.png');
  const linked = screen.getByAltText('Linked nested');
  expect(linked.closest('a')).toHaveAttribute('href', 'https://api.test/api/upload/serve/site-1/workspace/image.png');
  fireEvent.click(linked);
  await waitFor(() => expect(ctx.openedDocs[0]?.path).toBe('workspace/image.png'));
  expect(screen.getByAltText('image.png')).toHaveAttribute('src', 'https://api.test/api/upload/serve/site-1/workspace/image.png');
});

it('also keeps the folder for bare mentions and absolute filesystem paths', async () => {
  mount('Read /workspace/workspace/bare.md for details.');
  fireEvent.click(screen.getByText('/workspace/workspace/bare.md'));
  await waitFor(() => expect(ctx.openedDocs[0]?.path).toBe('workspace/bare.md'));
  act(() => ctx.openArtifactPreview('/workspace/workspace/absolute.md'));
  await waitFor(() => expect(ctx.openedDocs[ctx.openedDocs.length - 1]?.path).toBe('workspace/absolute.md'));
});
