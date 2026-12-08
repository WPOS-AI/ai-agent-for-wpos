/**
 * Workspace screenshots in Markdown image syntax, and images inside links.
 *
 * - `![shot](/workspace/audit-desktop.png)` rendered with its root-relative src,
 *   which loads from the WP site (404). It now loads from the backend serve URL.
 * - `[![d](/workspace/a.png)](/workspace/a.png)` was split by the image splitter
 *   into `<a …>` / image / `</a>` segments, so a click never reached the link.
 *   Images inside links now stay in the HTML with their link.
 * - `[https://cdn.e.com/a.png](/workspace/a.png)` had its label turned into an
 *   <img> (bare image URL conversion) when the reply had other images.
 */
import { afterAll, beforeAll, describe, expect, it } from 'vitest';
import { renderMarkdown, renderMarkdownBlocks } from './markdown';
import { splitContentAtImages, type ContentSegment } from './splitContentAtImages';

const SERVE = 'https://api.wpos.test/api/upload/serve/site-123';

const parse = (html: string): HTMLDivElement => {
  const div = document.createElement('div');
  div.innerHTML = html;
  return div;
};
const imgs = (html: string): HTMLImageElement[] => Array.from(parse(html).querySelectorAll('img'));
const imageSegs = (segs: ContentSegment[]) =>
  segs.filter((s): s is Extract<ContentSegment, { type: 'image' }> => s.type === 'image');
const htmlOf = (segs: ContentSegment[]): string =>
  segs.map((s) => (s.type === 'html' ? s.content : '')).join('');
const blocksHtml = (md: string): string => renderMarkdownBlocks(md).map((b) => b.html).join('');

function withoutConfig(fn: () => void): void {
  const saved = window.wposConfig;
  delete window.wposConfig;
  try {
    fn();
  } finally {
    window.wposConfig = saved;
  }
}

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

describe('renderer: workspace images', () => {
  it('loads a workspace screenshot from the backend serve URL (full render)', () => {
    const [img] = imgs(renderMarkdown('![shot](/workspace/audit-desktop.png)'));
    expect(img.getAttribute('src')).toBe(`${SERVE}/audit-desktop.png`);
    expect(img.getAttribute('alt')).toBe('shot');
  });

  it('does the same on the streaming path, finished and as the open last block', () => {
    const content = 'Audit done.\n\n![shot](/workspace/audit-desktop.png)\n\nMobile next.';
    expect(imgs(blocksHtml(content)).map((i) => i.getAttribute('src'))).toEqual([`${SERVE}/audit-desktop.png`]);
    expect(imgs(blocksHtml('Audit done.\n\n![shot](/workspace/audit-desktop.png)')).map((i) => i.getAttribute('src')))
      .toEqual([`${SERVE}/audit-desktop.png`]);
  });

  it('accepts workspace/ without a leading slash, nested folders and encoded spaces', () => {
    const srcs = imgs(renderMarkdown(
      '![a](workspace/a.png) ![b](/workspace/shots/desktop/home.png) ![c](/workspace/site%20audit/full%20page.png) ![d](/workspace/a%2520b.png)',
    )).map((i) => i.getAttribute('src'));
    expect(srcs).toEqual([
      `${SERVE}/a.png`,
      `${SERVE}/shots/desktop/home.png`,
      `${SERVE}/site%20audit/full%20page.png`,
      `${SERVE}/a%2520b.png`,
    ]);
  });

  it('keeps alt and title text with entities intact', () => {
    const [img] = imgs(renderMarkdown('![Tom & Jerry "x" <y>](/workspace/a.png "T & \\"q\\" <t>")'));
    expect(img.getAttribute('src')).toBe(`${SERVE}/a.png`);
    expect(img.getAttribute('alt')).toBe('Tom & Jerry "x" <y>');
    expect(img.getAttribute('title')).toBe('T & "q" <t>');
  });

  it('escapes attribute-breaking characters in the path instead of injecting markup', () => {
    const [img] = imgs(renderMarkdown('![x](/workspace/a%22%20onerror=%22alert(1).png)'));
    expect(img.hasAttribute('onerror')).toBe(false);
    expect(img.getAttribute('src')).toBe(`${SERVE}/a%22%20onerror%3D%22alert(1).png`);
  });

  it('renders a traversal or badly-encoded workspace image as its alt text, with no request', () => {
    for (const md of [
      '![secret shot](/workspace/../wp-config.png)',
      '![secret shot](/workspace/%2e%2e/wp-config.png)',
      '![secret shot](/workspace/a%E0%A4%A.png)',
      '![secret shot](/workspace/a//b.png)',
    ]) {
      for (const html of [renderMarkdown(md), blocksHtml(md)]) {
        expect(imgs(html), md).toHaveLength(0);
        expect(parse(html).textContent?.trim(), md).toBe('secret shot');
      }
    }
  });

  it('renders the alt text only (never a WP /workspace src or an empty src) without config', () => {
    withoutConfig(() => {
      for (const html of [renderMarkdown('![no config](/workspace/shot.png)'), blocksHtml('![no config](/workspace/shot.png)')]) {
        expect(imgs(html)).toHaveLength(0);
        expect(html).not.toContain('src=');
        expect(parse(html).textContent?.trim()).toBe('no config');
      }
    });
  });

  it('leaves external and site images exactly as before', () => {
    expect(imgs(renderMarkdown('![hero](https://cdn.example.com/hero.png) ![logo](/wp-content/uploads/logo.png) ![doc](https://example.com/workspace/a.png)'))
      .map((i) => i.getAttribute('src')))
      .toEqual(['https://cdn.example.com/hero.png', '/wp-content/uploads/logo.png', 'https://example.com/workspace/a.png']);
  });

  it('renders a linked workspace screenshot as a workspace link around the served image', () => {
    for (const html of [
      renderMarkdown('[![d](/workspace/a.png)](/workspace/a.png)'),
      blocksHtml('[![d](/workspace/a.png)](/workspace/a.png)'),
    ]) {
      const a = parse(html).querySelector('a')!;
      expect(a.getAttribute('data-workspace-path')).toBe('a.png');
      expect(a.getAttribute('href')).toBe(`${SERVE}/a.png`);
      expect(a.querySelector('img')?.getAttribute('src')).toBe(`${SERVE}/a.png`);
    }
  });
});

describe('splitContentAtImages', () => {
  it('turns a standalone workspace screenshot into an image segment with the serve URL', () => {
    const segs = splitContentAtImages(renderMarkdown('Here it is:\n\n![shot](/workspace/audit-desktop.png)\n\nLooks good.'));
    expect(imageSegs(segs)).toEqual([{ type: 'image', src: `${SERVE}/audit-desktop.png`, alt: 'shot' }]);
    const text = parse(htmlOf(segs)).textContent;
    expect(text).toContain('Here it is:');
    expect(text).toContain('Looks good.');
  });

  it('keeps a linked workspace screenshot whole inside its link', () => {
    const segs = splitContentAtImages(renderMarkdown('[![d](/workspace/a.png)](/workspace/a.png)'));
    expect(segs).toHaveLength(1);
    expect(imageSegs(segs)).toHaveLength(0);
    const a = parse(htmlOf(segs)).querySelector('a')!;
    expect(a.getAttribute('data-workspace-path')).toBe('a.png');
    expect(a.querySelector('img')?.getAttribute('src')).toBe(`${SERVE}/a.png`);
  });

  it('keeps a linked external image inside its link', () => {
    const segs = splitContentAtImages(renderMarkdown('[![Preview](https://cdn.example.com/x.png)](https://example.com/page)'));
    expect(imageSegs(segs)).toHaveLength(0);
    const a = parse(htmlOf(segs)).querySelector('a')!;
    expect(a.getAttribute('href')).toBe('https://example.com/page');
    expect(a.querySelector('img')?.getAttribute('src')).toBe('https://cdn.example.com/x.png');
  });

  it('never leaves an HTML segment with a split (unbalanced) anchor', () => {
    const md = 'Intro\n\n![hero](https://cdn.example.com/hero.png)\n\nSee [![d](/workspace/a.png)](/workspace/a.png) and [![e](https://cdn.example.com/e.png)](https://example.com/e) too.';
    for (const seg of splitContentAtImages(renderMarkdown(md))) {
      if (seg.type !== 'html') continue;
      expect((seg.content.match(/<a\b/g) || []).length, seg.content).toBe((seg.content.match(/<\/a>/g) || []).length);
    }
  });

  it('handles a mixed reply: inline images split out, linked screenshot and document link kept', () => {
    const md = [
      'Intro text.',
      '![hero](https://cdn.example.com/hero.png)',
      'Desktop: [![Desktop](/workspace/audit-desktop.png)](/workspace/audit-desktop.png) and the [full report](/workspace/site-audit-report.md).',
      '![mobile](/workspace/audit-mobile.png)',
      'Closing words.',
    ].join('\n\n');
    const segs = splitContentAtImages(renderMarkdown(md));
    expect(imageSegs(segs).map((s) => s.src)).toEqual(['https://cdn.example.com/hero.png', `${SERVE}/audit-mobile.png`]);
    const rest = parse(htmlOf(segs));
    expect(Array.from(rest.querySelectorAll('a')).map((a) => [a.getAttribute('data-workspace-path'), a.textContent]))
      .toEqual([['audit-desktop.png', ''], ['site-audit-report.md', 'full report']]);
    expect(rest.querySelector('a img')?.getAttribute('src')).toBe(`${SERVE}/audit-desktop.png`);
    expect(rest.textContent).toContain('Intro text.');
    expect(rest.textContent).toContain('Closing words.');
  });

  it('keeps an image-URL label on a workspace or external link as link text when the reply has other images', () => {
    const segs = splitContentAtImages(renderMarkdown(
      '![hero](https://cdn.example.com/hero.png)\n\n[https://cdn.e.com/a.png](/workspace/a.png) · [https://cdn.e.com/b.png](https://example.com/page) · [`https://cdn.e.com/c.png`](https://example.com/c)',
    ));
    expect(imageSegs(segs).map((s) => s.src)).toEqual(['https://cdn.example.com/hero.png']);
    const links = Array.from(parse(htmlOf(segs)).querySelectorAll('a'));
    expect(links.map((a) => [a.getAttribute('href'), a.textContent, a.querySelector('img')])).toEqual([
      [`${SERVE}/a.png`, 'https://cdn.e.com/a.png', null],
      ['https://example.com/page', 'https://cdn.e.com/b.png', null],
      ['https://example.com/c', 'https://cdn.e.com/c.png', null],
    ]);
    expect(links[0].getAttribute('data-workspace-path')).toBe('a.png');
  });

  it('still inlines image links, autolinked image URLs and image URLs in code', () => {
    const segs = splitContentAtImages(renderMarkdown(
      '[Logo](https://cdn.example.com/logo.png)\n\nhttps://cdn.example.com/bare.png\n\n`https://cdn.example.com/code.webp`',
    ));
    expect(imageSegs(segs)).toEqual([
      { type: 'image', src: 'https://cdn.example.com/logo.png', alt: 'Logo' },
      { type: 'image', src: 'https://cdn.example.com/bare.png', alt: '' },
      { type: 'image', src: 'https://cdn.example.com/code.webp', alt: '' },
    ]);
  });

  it('decodes entities in src, alt and title, including a raw ">" in the attribute', () => {
    const segs = splitContentAtImages(renderMarkdown(
      '![Tom & Jerry "x" <y> &lt;z&gt;](https://cdn.example.com/h.png?a=1&b=2 "T & \\"q\\" <t>")',
    ));
    expect(imageSegs(segs)).toEqual([{
      type: 'image',
      src: 'https://cdn.example.com/h.png?a=1&b=2',
      alt: 'Tom & Jerry "x" <y> <z>',
      title: 'T & "q" <t>',
    }]);
    expect(htmlOf(segs)).not.toContain('title=');
  });

  it('keeps a quoted image-link label as the alt text', () => {
    const segs = splitContentAtImages(renderMarkdown('[say "hi" & bye](https://cdn.example.com/l.png)'));
    expect(imageSegs(segs)).toEqual([{ type: 'image', src: 'https://cdn.example.com/l.png', alt: 'say "hi" & bye' }]);
  });

  it('returns a single HTML segment for a reply without images', () => {
    const html = renderMarkdown('Just [a link](https://example.com) and [report](/workspace/r.md).');
    expect(splitContentAtImages(html)).toEqual([{ type: 'html', content: html }]);
  });
});


describe('finished block cache scope', () => {
  it('renders again when configuration arrives after the first render', () => {
    const md = '[Late report](/workspace/late-config.md) ![shot](/workspace/late-config.png)\n\nDone.';
    withoutConfig(() => {
      expect(blocksHtml(md)).not.toContain(`${SERVE}/late-config`);
    });
    expect(blocksHtml(md)).toContain(`${SERVE}/late-config.md`);
    expect(blocksHtml(md)).toContain(`${SERVE}/late-config.png`);
  });

  it('does not reuse another site or API endpoint in cached links and images', () => {
    const md = '[Report](/workspace/cache-scope.md) ![shot](/workspace/cache-scope.png)\n\nDone.';
    expect(blocksHtml(md)).toContain(`${SERVE}/cache-scope.png`);
    const config = window.wposConfig;
    try {
      window.wposConfig = { ...config, siteId: 'other-site', apiUrl: 'https://other.wpos.test/api' } as Window['wposConfig'];
      const html = blocksHtml(md);
      expect(html).not.toContain(SERVE);
      expect(html).toContain('https://other.wpos.test/api/upload/serve/other-site/cache-scope.md');
      expect(html).toContain('https://other.wpos.test/api/upload/serve/other-site/cache-scope.png');
    } finally { window.wposConfig = config; }
  });
});
