import { describe, it, expect, beforeEach } from 'vitest';
import { extractResultImages, findResultImagePaths, isScreenshotTool } from './toolResultImages';

describe('extractResultImages', () => {
  it('pulls an Anthropic image block out of a mixed content array', () => {
    const urls = extractResultImages([
      { type: 'text', text: '### Result\n- [Screenshot of viewport](audit-home.jpeg)' },
      { type: 'image', source: { type: 'base64', media_type: 'image/jpeg', data: 'QUJD' } },
    ]);
    expect(urls).toEqual(['data:image/jpeg;base64,QUJD']);
  });

  it('accepts the backend-normalised { media_type, data } shape', () => {
    expect(extractResultImages([{ media_type: 'image/png', data: 'QQ==' }]))
      .toEqual(['data:image/png;base64,QQ==']);
  });

  it('defaults a missing media type to png', () => {
    expect(extractResultImages([{ data: 'QQ==' }])).toEqual(['data:image/png;base64,QQ==']);
  });

  it('passes through ready-made data and http URLs', () => {
    expect(extractResultImages(['data:image/png;base64,QQ=='])).toEqual(['data:image/png;base64,QQ==']);
    expect(extractResultImages([{ source: { url: 'https://x/y.png' } }])).toEqual(['https://x/y.png']);
  });

  it('ignores text blocks, junk and non-array input', () => {
    expect(extractResultImages([{ type: 'text', text: 'hi' }])).toEqual([]);
    expect(extractResultImages(['not a url'])).toEqual([]);
    expect(extractResultImages(undefined)).toEqual([]);
    expect(extractResultImages('a string')).toEqual([]);
  });
});

describe('findResultImagePaths', () => {
  beforeEach(() => {
    (window as unknown as { wposConfig: unknown }).wposConfig = {
      apiUrl: 'https://api.test',
      siteId: 'site-1',
    };
  });

  it('serves the screenshot filename named in the tool input', () => {
    expect(findResultImagePaths({ type: 'jpeg', filename: 'audit-home.jpeg' }, undefined))
      .toEqual(['https://api.test/upload/serve/site-1/audit-home.jpeg']);
  });

  it('reads the markdown link out of the result body', () => {
    const result = '### Result\n- [Screenshot of viewport](shots/home.png)\n### Ran Playwright code';
    expect(findResultImagePaths(undefined, result))
      .toEqual(['https://api.test/upload/serve/site-1/shots/home.png']);
  });

  it('normalizes raw tool mount prefixes once, including the legacy bare spelling', () => {
    for (const raw of ['/workspace/a.png', 'workspace/a.png']) {
      expect(findResultImagePaths({ filename: raw }, undefined))
        .toEqual(['https://api.test/upload/serve/site-1/a.png']);
    }
    for (const raw of ['/workspace/workspace/a.png', 'workspace/workspace/a.png']) {
      expect(findResultImagePaths(undefined, `[shot](${raw})`))
        .toEqual(['https://api.test/upload/serve/site-1/workspace/a.png']);
    }
  });

  it('ignores a markdown embed, which the chat body already renders full size', () => {
    // `![alt](url)` is picked up by Message.tsx and shown inline; claiming it
    // here too would put the same picture on screen twice.
    expect(findResultImagePaths(undefined, 'Generated: ![a render](out.png)')).toEqual([]);
    // A plain link is nobody else's, so the card still shows it.
    expect(findResultImagePaths(undefined, 'Saved [the shot](out.png)'))
      .toEqual(['https://api.test/upload/serve/site-1/out.png']);
  });

  it('dedupes a path named by both input and result', () => {
    expect(findResultImagePaths({ filename: 'a.png' }, '[Shot](a.png)'))
      .toHaveLength(1);
  });

  it('ignores non-image inputs and bodies', () => {
    expect(findResultImagePaths({ filename: 'notes.md', path: 'a.txt' }, 'no links here')).toEqual([]);
    expect(findResultImagePaths(undefined, undefined)).toEqual([]);
  });
});

describe('isScreenshotTool', () => {
  it('matches the playwright screenshot tool by name or display name', () => {
    expect(isScreenshotTool('mcp__playwright__browser_take_screenshot')).toBe(true);
    expect(isScreenshotTool('mcp__x__y', 'Browser Take Screenshot')).toBe(true);
    expect(isScreenshotTool('Read', 'Reading file')).toBe(false);
  });
});
