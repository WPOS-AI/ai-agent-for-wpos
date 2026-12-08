/**
 * Workspace screenshots and linked images in an assistant reply, through the
 * real Message → renderMarkdown/renderMarkdownBlocks → splitContentAtImages →
 * ChatImage / delegated handleContentClick path.
 *
 * `![shot](/workspace/audit-desktop.png)` must show the actual screenshot (the
 * backend serve URL, with the lightbox), and a linked screenshot
 * `[![d](/workspace/a.png)](/workspace/a.png)` must stay one link whose click
 * opens the artifact viewer — the image splitter used to cut it out of its <a>.
 */
import '@testing-library/jest-dom/vitest';
import { afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import type { Message as MessageType } from '@/types';

vi.setConfig({ testTimeout: 20000 });

const { openArtifactPreview, openPagePreview } = vi.hoisted(() => ({
  openArtifactPreview: vi.fn(),
  openPagePreview: vi.fn(),
}));

vi.mock('@/context/ChatContext', () => ({
  useChat: () => ({
    sendMessage: vi.fn(),
    sendQuestionAnswer: vi.fn(),
    sendRevisionSelection: vi.fn(),
    openArtifactPreview,
    openPagePreview,
    isProcessing: false,
  }),
}));

const SERVE = 'https://api.wpos.test/api/upload/serve/site-123';

async function renderAssistant(content: string): Promise<HTMLElement> {
  const { Message } = await import('@/components/chat/Message');
  const message: MessageType = { id: 'assistant-1', role: 'assistant', content, timestamp: 1 };
  return render(<Message message={message} isLastAssistant />).container;
}

const srcs = (root: HTMLElement): (string | null)[] =>
  Array.from(root.querySelectorAll('img')).map((i) => i.getAttribute('src'));

beforeAll(() => {
  window.wposConfig = {
    apiUrl: 'https://api.wpos.test/api',
    siteId: 'site-123',
    siteUrl: 'https://test.wpos.ai',
  } as unknown as Window['wposConfig'];
});

afterAll(() => {
  delete window.wposConfig;
});

beforeEach(() => {
  openArtifactPreview.mockClear();
  openPagePreview.mockClear();
});

afterEach(() => {
  cleanup();
});

describe('workspace images in an assistant reply', () => {
  it('shows a standalone workspace screenshot from the serve URL and opens the lightbox', async () => {
    const root = await renderAssistant('Desktop:\n\n![Desktop & "hero" shot](/workspace/audit-desktop.png "Home <1440px>")\n\nDone.');

    const img = screen.getByAltText('Desktop & "hero" shot');
    expect(img).toHaveAttribute('src', `${SERVE}/audit-desktop.png`);
    expect(img).toHaveAttribute('title', 'Home <1440px>');
    expect(img.closest('a')).toBeNull();
    expect(root).toHaveTextContent('Desktop:');
    expect(root).toHaveTextContent('Done.');

    fireEvent.click(img);

    expect(screen.getByRole('button', { name: 'Close' })).toBeInTheDocument();
    expect(srcs(root)).toEqual([`${SERVE}/audit-desktop.png`, `${SERVE}/audit-desktop.png`]);
    expect(openArtifactPreview).not.toHaveBeenCalled();
    expect(openPagePreview).not.toHaveBeenCalled();
  });

  it('opens a linked workspace screenshot in the artifact viewer, not the lightbox', async () => {
    const root = await renderAssistant('[![Desktop screenshot](/workspace/audit-desktop.png)](/workspace/audit-desktop.png)');

    const img = screen.getByAltText('Desktop screenshot');
    expect(img).toHaveAttribute('src', `${SERVE}/audit-desktop.png`);
    const link = img.closest('a');
    expect(link).toHaveAttribute('data-workspace-path', 'audit-desktop.png');
    expect(link).toHaveAttribute('href', `${SERVE}/audit-desktop.png`);

    expect(fireEvent.click(img), 'browser navigation is cancelled').toBe(false);

    expect(openArtifactPreview).toHaveBeenCalledExactlyOnceWith('audit-desktop.png');
    expect(openPagePreview).not.toHaveBeenCalled();
    expect(screen.queryByRole('button', { name: 'Close' })).toBeNull();
    expect(srcs(root)).toEqual([`${SERVE}/audit-desktop.png`]);
  });

  it('leaves a modified click on a linked screenshot to the browser (serve URL)', async () => {
    await renderAssistant('[![Desktop screenshot](/workspace/audit-desktop.png)](/workspace/audit-desktop.png)');
    const img = screen.getByAltText('Desktop screenshot');

    expect(fireEvent.click(img, { metaKey: true })).toBe(true);
    expect(fireEvent.click(img, { ctrlKey: true })).toBe(true);
    expect(fireEvent.click(img, { shiftKey: true })).toBe(true);

    expect(img.closest('a')).toHaveAttribute('href', `${SERVE}/audit-desktop.png`);
    expect(openArtifactPreview).not.toHaveBeenCalled();
    expect(openPagePreview).not.toHaveBeenCalled();
  });

  it('handles a mixed reply: inline images, a linked screenshot and a workspace document link', async () => {
    const root = await renderAssistant([
      'Intro text.',
      '![hero](https://cdn.example.com/hero.png)',
      'Desktop: [![Desktop screenshot](/workspace/shots/audit%20desktop.png)](/workspace/shots/audit%20desktop.png) and the [full report](/workspace/site-audit-report.md).',
      '![Mobile screenshot](/workspace/audit-mobile.png)',
      'Closing words.',
    ].join('\n\n'));

    expect(srcs(root)).toEqual([
      'https://cdn.example.com/hero.png',
      `${SERVE}/shots/audit%20desktop.png`,
      `${SERVE}/audit-mobile.png`,
    ]);
    expect(root).toHaveTextContent('Intro text.');
    expect(root).toHaveTextContent('Closing words.');

    fireEvent.click(screen.getByAltText('Desktop screenshot'));
    fireEvent.click(screen.getByText('full report'));
    expect(openArtifactPreview.mock.calls).toEqual([['shots/audit desktop.png'], ['site-audit-report.md']]);
    expect(screen.queryByRole('button', { name: 'Close' })).toBeNull();

    // The standalone ones are still ChatImages with the lightbox.
    fireEvent.click(screen.getByAltText('Mobile screenshot'));
    expect(screen.getByRole('button', { name: 'Close' })).toBeInTheDocument();
    expect(openArtifactPreview).toHaveBeenCalledTimes(2);
    expect(openPagePreview).not.toHaveBeenCalled();
  });

  it('keeps a linked external image as a link the browser follows', async () => {
    await renderAssistant('![hero](https://cdn.example.com/hero.png)\n\n[![Preview](https://cdn.example.com/x.png)](https://example.com/page)');

    const img = screen.getByAltText('Preview');
    expect(img.closest('a')).toHaveAttribute('href', 'https://example.com/page');

    expect(fireEvent.click(img)).toBe(true);
    expect(screen.queryByRole('button', { name: 'Close' })).toBeNull();
    expect(openArtifactPreview).not.toHaveBeenCalled();
    expect(openPagePreview).not.toHaveBeenCalled();
  });

  it('keeps an image-URL label on a workspace link as clickable text when the reply has other images', async () => {
    const root = await renderAssistant('![hero](https://cdn.example.com/hero.png)\n\n[https://cdn.e.com/a.png](/workspace/a.png)');

    expect(srcs(root)).toEqual(['https://cdn.example.com/hero.png']);
    const link = screen.getByText('https://cdn.e.com/a.png');
    expect(link.tagName).toBe('A');

    expect(fireEvent.click(link)).toBe(false);
    expect(openArtifactPreview).toHaveBeenCalledExactlyOnceWith('a.png');
  });

  it('never requests a bad workspace path; the alt text is shown instead', async () => {
    const root = await renderAssistant('![hero](https://cdn.example.com/hero.png)\n\nBad: ![secret shot](/workspace/../wp-config.png) end.');

    expect(srcs(root)).toEqual(['https://cdn.example.com/hero.png']);
    expect(root).toHaveTextContent('Bad: secret shot end.');
  });

  it('never requests WP /workspace or the page itself without config', async () => {
    const saved = window.wposConfig;
    delete window.wposConfig;
    try {
      const root = await renderAssistant('![no config shot](/workspace/audit-desktop.png)');
      expect(root.querySelector('img')).toBeNull();
      expect(root).toHaveTextContent('no config shot');
    } finally {
      window.wposConfig = saved;
    }
  });
});
