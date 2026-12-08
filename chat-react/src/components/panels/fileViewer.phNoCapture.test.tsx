/**
 * Pins the PostHog session-replay exclusion on the file viewers. A file opened
 * from the Files panel ("Open file") lands in its own right-panel tab, rendered
 * by DocViewerPanel (image / video / audio / PDF / text) or CodeViewerPanel —
 * NOT inside MediaGalleryPanel, so the gallery's own ph-no-capture never covered
 * it and replays showed the customer's photo. Each viewer root must carry the
 * class itself (rrweb blockSelector in ReactChatPage.php).
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render } from '@testing-library/react';

const { pending } = vi.hoisted(() => ({ pending: () => new Promise<never>(() => {}) }));

vi.mock('../../context/ChatContext', () => ({
  // openedDocs / openedCode feed the filename dropdowns; everything else is a callback.
  useChat: () => new Proxy({}, { get: (_t, k) => (String(k).startsWith('opened') ? [] : vi.fn()) }),
}));
vi.mock('../../hooks/useWorkspaceFiles', () => ({
  useWorkspaceFiles: () => ({ files: [], loading: false, error: null, refresh: vi.fn() }),
}));
vi.mock('../../hooks/useSiteMedia', () => ({
  useSiteMedia: () => ({ media: [], loading: false, error: null, refresh: vi.fn() }),
}));
vi.mock('../../utils/serveFetch', () => ({ serveText: vi.fn(pending) }));
vi.mock('./PdfCanvasViewer', () => ({
  PdfCanvasViewer: () => <canvas data-testid="pdf" />,
  clampZoom: (z: number) => z,
  ZOOM_STEP: 0.1,
  ZOOM_MIN: 0.5,
  ZOOM_MAX: 3,
}));
vi.mock('../../utils/loadMonaco', () => ({ loadMonaco: vi.fn(pending), wposMonacoTheme: {} }));
vi.mock('../../hooks/usePageSource', () => ({ usePageSource: () => ({}) }));
vi.mock('../../hooks/useWidgetsForPage', () => ({
  useWidgetsForPage: () => [],
  ensurePageWidgetsLoaded: vi.fn(),
}));
vi.mock('./SiteTreePanel', () => ({ ComposedPageView: () => null }));
vi.mock('../../hooks/useSiteCodeFiles', async (orig) => ({
  ...(await orig<typeof import('../../hooks/useSiteCodeFiles')>()),
  useSiteCodeFiles: () => ({ entries: [], loading: false, error: null, refresh: vi.fn() }),
  loadCodeSource: vi.fn(pending),
  loadPageSource: vi.fn(pending),
}));

import { DocViewerPanel } from './DocViewerPanel';
import { CodeViewerPanel } from './CodeViewerPanel';

afterEach(cleanup);

const rootOf = (container: HTMLElement) => container.firstElementChild as HTMLElement;

describe('ph-no-capture on the file viewers', () => {
  it.each([
    ['image', 'atif-photo-1.jpg', 'img'],
    ['video', 'clip.mp4', 'video'],
    ['audio', 'voice.mp3', 'audio'],
    ['PDF', 'contract.pdf', 'canvas'],
    ['text', 'notes.md', null],
  ])('%s viewer: the root carries it and wraps the content', (_kind, name, mediaTag) => {
    const { container } = render(<DocViewerPanel path={`https://example.com/wp-content/uploads/${name}`} name={name} />);
    const root = container.querySelector('.ph-no-capture') as HTMLElement;
    expect(root).not.toBeNull();
    // One class, on the viewer's own root (inside PreviewMaximizeWrapper for a
    // PDF): it wraps the filename strip (the name) as well as the content.
    expect(container.querySelectorAll('.ph-no-capture')).toHaveLength(1);
    if (mediaTag) expect(root.querySelector(mediaTag)).not.toBeNull();
    expect(root.textContent).toContain(name);
  });

  it('code viewer: the root carries it', () => {
    const { container } = render(
      <CodeViewerPanel
        file={{ ref: { source: 'snippet', id: 7 } as any, name: 'my-snippet.php', language: 'php' as any, ext: 'PHP' }}
      />,
    );
    expect(rootOf(container).classList.contains('ph-no-capture')).toBe(true);
  });
});
