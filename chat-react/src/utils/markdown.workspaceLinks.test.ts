/**
 * Explicit Markdown links to workspace artifacts. Codex replied on test.wpos.ai
 * with the line below; the renderer emitted plain a.markdown-link anchors to
 * `/workspace/...`, which Message.tsx then opened as (404) site pages. They now
 * carry data-workspace-path (the artifact viewer's hook) and the backend serve
 * URL as href.
 */
import { afterAll, beforeAll, describe, expect, it } from 'vitest';
import { renderMarkdown, renderMarkdownBlocks } from './markdown';
import { splitContentAtImages } from './splitContentAtImages';

const USER_LINE =
  '[Full audit report](/workspace/site-audit-report.md) · [Desktop screenshot](/workspace/audit-desktop.png) · [Mobile screenshot](/workspace/audit-mobile.png)';

const SERVE = 'https://api.wpos.test/api/upload/serve/site-123';

const anchors = (html: string): HTMLAnchorElement[] => {
  const div = document.createElement('div');
  div.innerHTML = html;
  return Array.from(div.querySelectorAll('a'));
};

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

function expectUserLinks(links: HTMLAnchorElement[]): void {
  expect(links.map((a) => a.textContent)).toEqual(['Full audit report', 'Desktop screenshot', 'Mobile screenshot']);
  expect(links.map((a) => a.getAttribute('data-workspace-path'))).toEqual([
    'site-audit-report.md',
    'audit-desktop.png',
    'audit-mobile.png',
  ]);
  expect(links.map((a) => a.getAttribute('href'))).toEqual([
    `${SERVE}/site-audit-report.md`,
    `${SERVE}/audit-desktop.png`,
    `${SERVE}/audit-mobile.png`,
  ]);
  for (const a of links) {
    expect(a.className).toBe('markdown-link');
    expect(a.getAttribute('target')).toBe('_blank');
    expect(a.getAttribute('rel')).toBe('noopener noreferrer');
  }
}

describe('explicit workspace Markdown links', () => {
  it("renderMarkdown tags the user's three links as workspace artifacts", () => {
    expectUserLinks(anchors(renderMarkdown(USER_LINE)));
  });

  it('renderMarkdownBlocks (the streaming path) does the same, finished and mid-stream', () => {
    const content = `Audit finished.\n\n${USER_LINE}\n\nLet me know what to fix first.`;
    const blocks = renderMarkdownBlocks(content);
    expectUserLinks(anchors(blocks.map((b) => b.html).join('')));

    // Streamed up to the end of the link line: the open last block renders the same.
    const partial = renderMarkdownBlocks(`Audit finished.\n\n${USER_LINE}`);
    expectUserLinks(anchors(partial.map((b) => b.html).join('')));
  });

  it('keeps nested label formatting', () => {
    const [a] = anchors(renderMarkdown('[**Desktop** _screenshot_](/workspace/audit-desktop.png)'));
    expect(a.getAttribute('data-workspace-path')).toBe('audit-desktop.png');
    expect(a.innerHTML).toBe('<strong>Desktop</strong> <em>screenshot</em>');
  });

  it('accepts workspace/ without the leading slash and nested folders', () => {
    const [a] = anchors(renderMarkdown('[widget notes](workspace/widgets/hero/notes.md)'));
    expect(a.getAttribute('data-workspace-path')).toBe('widgets/hero/notes.md');
    expect(a.getAttribute('href')).toBe(`${SERVE}/widgets/hero/notes.md`);
  });

  it('decodes an encoded space once and re-encodes it once for the serve URL', () => {
    const [a] = anchors(renderMarkdown('[report](/workspace/site%20audit%20report.md)'));
    expect(a.getAttribute('data-workspace-path')).toBe('site audit report.md');
    expect(a.getAttribute('href')).toBe(`${SERVE}/site%20audit%20report.md`);

    const [b] = anchors(renderMarkdown('[report](/workspace/a%2520b.md)'));
    expect(b.getAttribute('data-workspace-path')).toBe('a%20b.md');
    expect(b.getAttribute('href')).toBe(`${SERVE}/a%2520b.md`);
  });

  it('escapes attribute-breaking characters instead of injecting markup', () => {
    const html = renderMarkdown('[x](/workspace/a%22%20onmouseover=%22alert(1).md)');
    const [a] = anchors(html);
    expect(a.getAttribute('data-workspace-path')).toBe('a" onmouseover="alert(1).md');
    expect(a.hasAttribute('onmouseover')).toBe(false);
    expect(a.getAttribute('href')).toBe(`${SERVE}/a%22%20onmouseover%3D%22alert(1).md`);
  });

  it('renders a traversal or badly-encoded workspace link as its label only', () => {
    for (const md of [
      '[secrets](/workspace/../wp-config.php)',
      '[secrets](/workspace/%2e%2e/wp-config.php)',
      '[bad](/workspace/a%E0%A4%A.md)',
    ]) {
      const html = renderMarkdown(md);
      expect(anchors(html), md).toHaveLength(0);
      expect(html).toContain(md.slice(1, md.indexOf(']')));
    }
  });

  it('omits the href (never a WP /workspace URL) when the serve URL cannot be built', () => {
    const saved = window.wposConfig;
    delete window.wposConfig;
    try {
      const [a] = anchors(renderMarkdown('[no config report](/workspace/no-config.md)'));
      expect(a.getAttribute('data-workspace-path')).toBe('no-config.md');
      expect(a.hasAttribute('href')).toBe(false);
    } finally {
      window.wposConfig = saved;
    }
  });

  it('leaves site, external and non-workspace links exactly as before', () => {
    const links = anchors(renderMarkdown(
      '[About](/about/) [Home](https://test.wpos.ai/) [Docs](https://example.com/workspace/guide.md) [Logo](https://cdn.example.com/logo.png)',
    ));
    expect(links.map((a) => a.outerHTML)).toEqual([
      '<a href="/about/" class="markdown-link" target="_blank" rel="noopener noreferrer">About</a>',
      '<a href="https://test.wpos.ai/" class="markdown-link" target="_blank" rel="noopener noreferrer">Home</a>',
      '<a href="https://example.com/workspace/guide.md" class="markdown-link" target="_blank" rel="noopener noreferrer">Docs</a>',
      '<a href="https://cdn.example.com/logo.png" class="markdown-link" target="_blank" rel="noopener noreferrer">Logo</a>',
    ]);
  });

  it('bare workspace mentions still become ewb-workspace-link chips', () => {
    const [a] = anchors(renderMarkdown('Saved to /workspace/site-audit-report.md.'));
    expect(a.className).toBe('ewb-workspace-link');
    expect(a.getAttribute('data-workspace-path')).toBe('site-audit-report.md');
  });

  it('the image splitter keeps a workspace image link as a link, but still inlines other image links', () => {
    const html = renderMarkdown(
      '![hero](https://cdn.example.com/hero.png)\n\n[Desktop screenshot](/workspace/audit-desktop.png) [Logo](https://cdn.example.com/logo.png)',
    );
    const segments = splitContentAtImages(html);
    const images = segments.filter((s) => s.type === 'image').map((s) => (s as { src: string }).src);
    expect(images).toEqual(['https://cdn.example.com/hero.png', 'https://cdn.example.com/logo.png']);
    const htmlOut = segments.filter((s) => s.type === 'html').map((s) => (s as { content: string }).content).join('');
    const [a] = anchors(htmlOut);
    expect(a.getAttribute('data-workspace-path')).toBe('audit-desktop.png');
    expect(a.textContent).toBe('Desktop screenshot');
  });
});
