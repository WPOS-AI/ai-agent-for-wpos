/**
 * Click routing for workspace artifact links in an assistant reply, through the
 * real Message → renderMarkdownBlocks → delegated handleContentClick path.
 *
 * The bug (test.wpos.ai): Codex replied with explicit Markdown links to
 * /workspace/*.md|png. The .md link was intercepted as a site-internal link and
 * opened the page preview (WP 404); the .png links skipped that interception
 * and let the browser navigate to the WP host's /workspace/ URL. Both must open
 * the artifact viewer, while site and external links keep their behaviour.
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

const USER_LINE =
  '[Full audit report](/workspace/site-audit-report.md) · [Desktop screenshot](/workspace/audit-desktop.png) · [Mobile screenshot](/workspace/audit-mobile.png)';

async function renderAssistant(content: string): Promise<void> {
  const { Message } = await import('@/components/chat/Message');
  const message: MessageType = { id: 'assistant-1', role: 'assistant', content, timestamp: 1 };
  render(<Message message={message} isLastAssistant />);
}

const linkByText = (text: string): HTMLElement => screen.getByText(text).closest('a') as HTMLElement;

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

describe('workspace artifact links in an assistant reply', () => {
  it("opens each of the user's three links in the artifact viewer, not the page preview", async () => {
    await renderAssistant(`Audit complete.\n\n${USER_LINE}`);

    for (const [label, path] of [
      ['Full audit report', 'site-audit-report.md'],
      ['Desktop screenshot', 'audit-desktop.png'],
      ['Mobile screenshot', 'audit-mobile.png'],
    ]) {
      openArtifactPreview.mockClear();
      const notPrevented = fireEvent.click(linkByText(label));
      expect(notPrevented, `${label}: browser navigation is cancelled`).toBe(false);
      expect(openArtifactPreview).toHaveBeenCalledExactlyOnceWith(path);
    }
    expect(openPagePreview).not.toHaveBeenCalled();
  });

  it('routes a click on nested label formatting to the artifact viewer', async () => {
    await renderAssistant('See [**Desktop** _screenshot_](/workspace/audit-desktop.png).');

    fireEvent.click(screen.getByText('screenshot'));
    fireEvent.click(screen.getByText('Desktop'));

    expect(openArtifactPreview.mock.calls).toEqual([['audit-desktop.png'], ['audit-desktop.png']]);
    expect(openPagePreview).not.toHaveBeenCalled();
  });

  it('keeps workspace image links routed to the artifact viewer when the reply also has an image', async () => {
    await renderAssistant(`![hero](https://cdn.example.com/hero.png)\n\n${USER_LINE}`);

    fireEvent.click(linkByText('Mobile screenshot'));

    expect(openArtifactPreview).toHaveBeenCalledExactlyOnceWith('audit-mobile.png');
    expect(openPagePreview).not.toHaveBeenCalled();
  });

  it('leaves a modified click to the browser, which follows the backend serve URL', async () => {
    await renderAssistant(USER_LINE);
    const link = linkByText('Full audit report');

    expect(link).toHaveAttribute('href', 'https://api.wpos.test/api/upload/serve/site-123/site-audit-report.md');
    expect(fireEvent.click(link, { metaKey: true })).toBe(true);
    expect(fireEvent.click(link, { ctrlKey: true })).toBe(true);

    expect(openArtifactPreview).not.toHaveBeenCalled();
    expect(openPagePreview).not.toHaveBeenCalled();
  });

  it('still opens bare workspace path mentions in the artifact viewer', async () => {
    await renderAssistant('Saved the report to /workspace/site-audit-report.md for you.');

    fireEvent.click(screen.getByText('/workspace/site-audit-report.md'));

    expect(openArtifactPreview).toHaveBeenCalledExactlyOnceWith('site-audit-report.md');
  });

  it('shows site-internal links in the page preview and does not open a new tab', async () => {
    await renderAssistant('[About](/about/) and [Home](https://test.wpos.ai/)');

    // false = the click was cancelled, so the browser does not follow the link
    // into a new tab; the preview is the only place the page opens.
    expect(fireEvent.click(linkByText('About')), 'a plain click must not open a new tab').toBe(false);
    expect(fireEvent.click(linkByText('Home')), 'a plain click must not open a new tab').toBe(false);

    expect(openPagePreview.mock.calls).toEqual([['https://test.wpos.ai/about/'], ['https://test.wpos.ai/']]);
    expect(openArtifactPreview).not.toHaveBeenCalled();
  });

  it('leaves external links (including ones containing /workspace/) to the browser', async () => {
    await renderAssistant('[Docs](https://example.com/workspace/guide.md)');

    expect(fireEvent.click(linkByText('Docs'))).toBe(true);

    expect(openArtifactPreview).not.toHaveBeenCalled();
    expect(openPagePreview).not.toHaveBeenCalled();
  });
});


describe('links handed back when a task finishes (2026-10-06 report)', () => {
  const FINISHED_TASK =
    '[Hero preview](https://test.wpos.ai/?page_id=42&preview=true#hero) · [Full desktop](?page_id=42&preview=true) · [Mobile](/?page_id=42&preview=true&ewb_viewport=mobile)\n\n'
    + 'This is an unpublished preview. The [site-build workflow](/workspace/.claude/skills/site-build/SKILL.md) requires "Get user approval before proceeding to Phase 1."';

  it('shows each page link in the preview, not in a new tab', async () => {
    await renderAssistant(FINISHED_TASK);

    for (const label of ['Hero preview', 'Full desktop', 'Mobile']) {
      expect(fireEvent.click(linkByText(label)), `${label}: must not open a new tab`).toBe(false);
    }
    expect(openPagePreview.mock.calls).toEqual([
      ['https://test.wpos.ai/?page_id=42&preview=true#hero'],
      ['https://test.wpos.ai/?page_id=42&preview=true'],
      ['https://test.wpos.ai/?page_id=42&preview=true&ewb_viewport=mobile'],
    ]);
    expect(openArtifactPreview).not.toHaveBeenCalled();
  });

  it('shows a skill file the server will not serve as text, not a link to a failing tab', async () => {
    await renderAssistant(FINISHED_TASK);

    const sentence = screen.getByText(/The site-build workflow requires/);
    expect(sentence.closest('a')).toBeNull();
    expect(sentence.querySelector('a')).toBeNull();
    fireEvent.click(sentence);
    expect(openArtifactPreview).not.toHaveBeenCalled();
  });

  it('leaves a link to another host to the browser, in a new tab', async () => {
    await renderAssistant('[Elsewhere](//evil.example/x) and [Lookalike](https://test.wpos.ai.evil.example/)');

    for (const label of ['Elsewhere', 'Lookalike']) {
      const link = linkByText(label);
      expect(link).toHaveAttribute('target', '_blank');
      expect(link).toHaveAttribute('rel', expect.stringContaining('noopener'));
      expect(fireEvent.click(link)).toBe(true);
    }
    expect(openPagePreview).not.toHaveBeenCalled();
  });
});

describe('left-click on links posted after a page is created (regression)', () => {
  const CREATED =
    'Your page is live: [View page](https://test.wpos.ai/about-us/) · [Edit in Elementor](https://test.wpos.ai/wp-admin/post.php?post=42&action=elementor)';

  it('a page link stays in this tab (preview only); wp-admin "Edit in Elementor" still opens a tab', async () => {
    await renderAssistant(CREATED);

    const view = linkByText('View page');
    expect(fireEvent.click(view, { button: 0 }), 'View page: must not open a new tab').toBe(false);
    // The preview cannot show wp-admin, so the click is NOT cancelled: it opens its tab.
    const edit = linkByText('Edit in Elementor');
    expect(fireEvent.click(edit, { button: 0 }), 'Edit in Elementor: left-click was cancelled').toBe(true);
    // Both anchors keep target=_blank, which is what a modified click or the
    // context menu's "Open in new tab" uses.
    for (const link of [view, edit]) {
      expect(link).toHaveAttribute('target', '_blank');
      expect(link).toHaveAttribute('rel', 'noopener noreferrer');
    }
    expect(linkByText('View page')).toHaveAttribute('href', 'https://test.wpos.ai/about-us/');
    expect(linkByText('Edit in Elementor')).toHaveAttribute('href', 'https://test.wpos.ai/wp-admin/post.php?post=42&action=elementor');
  });

  it('follows the front-end page in the preview, but never loads wp-admin there', async () => {
    await renderAssistant(CREATED);

    fireEvent.click(linkByText('View page'));
    fireEvent.click(linkByText('Edit in Elementor'));

    expect(openPagePreview.mock.calls).toEqual([['https://test.wpos.ai/about-us/']]);
  });

  it('points a relative site link at the site, not wp-admin, so a tab it does open is the right page', async () => {
    await renderAssistant('[View page](/?page_id=42)');
    const link = linkByText('View page');

    expect(fireEvent.click(link)).toBe(false);
    expect(openPagePreview).toHaveBeenCalledExactlyOnceWith('https://test.wpos.ai/?page_id=42');
    expect(link).toHaveAttribute('href', 'https://test.wpos.ai/?page_id=42');
    expect(link).toHaveAttribute('target', '_blank');
  });
});

describe('a link click that asks for a tab still gets one', () => {
  const PAGE = '[Pricing](https://test.wpos.ai/pricing/)';

  it.each([
    ['Ctrl', { ctrlKey: true }],
    ['Cmd', { metaKey: true }],
    ['Shift', { shiftKey: true }],
    ['Alt', { altKey: true }],
    ['middle button', { button: 1 }],
  ])('%s-click is left to the browser and does not touch the preview', async (_name, init) => {
    await renderAssistant(PAGE);
    const link = linkByText('Pricing');

    expect(fireEvent.click(link, init)).toBe(true);
    expect(openPagePreview).not.toHaveBeenCalled();
    expect(link).toHaveAttribute('target', '_blank');
    expect(link).toHaveAttribute('href', 'https://test.wpos.ai/pricing/');
  });

  it('a login link is not previewable, so it opens in a tab', async () => {
    await renderAssistant('[Log in](https://test.wpos.ai/wp-login.php)');
    expect(fireEvent.click(linkByText('Log in'))).toBe(true);
    expect(openPagePreview).not.toHaveBeenCalled();
  });

  it('an image link on the site is not a page, so it is left to the browser', async () => {
    await renderAssistant('[Logo](https://test.wpos.ai/wp-content/uploads/logo.png)');
    expect(fireEvent.click(linkByText('Logo'))).toBe(true);
    expect(openPagePreview).not.toHaveBeenCalled();
  });

  it('a plain click does not cancel anything for a link to another site', async () => {
    await renderAssistant('[Docs](https://example.com/guide/)');
    expect(fireEvent.click(linkByText('Docs'))).toBe(true);
    expect(openPagePreview).not.toHaveBeenCalled();
  });
});

describe('untrusted raw HTML artifact attributes', () => {
  it.each(['../../x', 'foo/../x', './x', '/absolute/x', 'foo//x', 'foo\\bar'])('rejects %s before opening a preview', async (path) => {
    await renderAssistant(`<a href="/workspace/x" data-workspace-path="${path}">Unsafe artifact</a>`);
    expect(fireEvent.click(linkByText('Unsafe artifact'))).toBe(false);
    expect(fireEvent.click(linkByText('Unsafe artifact'), { metaKey: true })).toBe(false);
    expect(openArtifactPreview).not.toHaveBeenCalled();
    expect(openPagePreview).not.toHaveBeenCalled();
  });

  it('keeps already-decoded filenames and a real workspace subdirectory intact', async () => {
    await renderAssistant('<a data-workspace-path="workspace/site audit%20report.md">Valid artifact</a>');
    fireEvent.click(linkByText('Valid artifact'));
    expect(openArtifactPreview).toHaveBeenCalledExactlyOnceWith('workspace/site audit%20report.md');
  });
});

/* An AI reply lays out by its OWN text, never by the UI language: in an
   Urdu (RTL) interface an English reply must stay left-to-right, bullets on
   the left. Regression for replies that flipped with the UI direction. */
describe('assistant reply direction', () => {
  it('takes its direction from its content, not the UI language', async () => {
    document.documentElement.setAttribute('dir', 'rtl');
    await renderAssistant('**Navbar:** sticky, with a gradient logo.\n\n- one\n- two');
    const body = document.querySelector('.markdown-content') as HTMLElement;
    expect(body).toHaveAttribute('dir', 'auto');
    document.documentElement.removeAttribute('dir');
  });
});
