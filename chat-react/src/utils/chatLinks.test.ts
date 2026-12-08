import { describe, expect, it } from 'vitest';
import { resolveSitePreviewUrl } from './chatLinks';
import { isProtectedWorkspacePath, parseWorkspaceHref, validateWorkspaceFilePath } from './workspacePath';

const SITE = 'https://test.wpos.ai';
const ADMIN = 'https://test.wpos.ai';
const r = (href: string, site: string | null = SITE, admin: string | null = ADMIN) => resolveSitePreviewUrl(href, site, admin);

describe('resolveSitePreviewUrl: links on the user\'s own site open in the preview', () => {
  it.each([
    // Shapes a finished task hands back for an unpublished page (2026-10-06 report).
    ['https://test.wpos.ai/?page_id=42&preview=true', 'https://test.wpos.ai/?page_id=42&preview=true'],
    ['https://test.wpos.ai/?page_id=42&preview=true#hero', 'https://test.wpos.ai/?page_id=42&preview=true#hero'],
    ['?page_id=42&preview=true', 'https://test.wpos.ai/?page_id=42&preview=true'],
    ['/?page_id=42&preview=true&ewb_viewport=mobile', 'https://test.wpos.ai/?page_id=42&preview=true&ewb_viewport=mobile'],
    ['/about/', 'https://test.wpos.ai/about/'],
    ['https://test.wpos.ai/', 'https://test.wpos.ai/'],
    // Same install, different spelling: scheme and www. do not make it external.
    ['http://test.wpos.ai/landing/', 'https://test.wpos.ai/landing/'],
    ['https://www.test.wpos.ai/landing/', 'https://test.wpos.ai/landing/'],
  ])('%s', (href, expected) => {
    expect(r(href)).toBe(expected);
  });

  it('accepts the wp-admin host when the configured site URL is another address of the install', () => {
    expect(r('https://abc.try.wpos.ai/?page_id=7&preview=true', 'https://abc.trycloudflare.com', 'https://abc.try.wpos.ai'))
      .toBe('https://abc.try.wpos.ai/?page_id=7&preview=true');
  });

  it('keeps a site installed in a subfolder', () => {
    expect(r('?page_id=3', 'https://example.com/blog', 'https://example.com')).toBe('https://example.com/blog/?page_id=3');
  });

  it('matches the port of a local site', () => {
    expect(r('/?page_id=5&preview=true', 'http://localhost:8890', 'http://localhost:8890')).toBe('http://localhost:8890/?page_id=5&preview=true');
    expect(r('http://localhost:9999/', 'http://localhost:8890', 'http://localhost:8890')).toBeNull();
  });
});

describe('resolveSitePreviewUrl: everything else is left to the browser (new tab)', () => {
  it.each([
    'https://example.com/page',
    '//evil.example/x', // protocol-relative used to pass as a site path
    'https://test.wpos.ai.evil.example/', // used to pass the string-prefix check
    'mailto:hi@test.wpos.ai',
    'javascript:alert(1)',
    '#section',
    'https://test.wpos.ai/wp-content/uploads/hero.png',
    '',
  ])('%s', (href) => {
    expect(r(href)).toBeNull();
  });

  it('returns null with no site or admin origin to compare against', () => {
    expect(r('/about/', null, null)).toBeNull();
  });
});

describe('workspace paths the backend refuses to serve', () => {
  it('a skill file under .claude/ is not a file link', () => {
    expect(isProtectedWorkspacePath('.claude/skills/site-build/SKILL.md')).toBe(true);
    expect(isProtectedWorkspacePath('/workspace/.claude/skills/site-build/SKILL.md')).toBe(true);
    expect(parseWorkspaceHref('/workspace/.claude/skills/site-build/SKILL.md')).toBeNull();
    expect(validateWorkspaceFilePath('.claude/skills/site-build/SKILL.md')).toBeNull();
  });

  it('ordinary workspace files still are', () => {
    expect(parseWorkspaceHref('/workspace/screenshots/hero-desktop.png')).toBe('screenshots/hero-desktop.png');
    expect(validateWorkspaceFilePath('reports/site-audit.md')).toBe('reports/site-audit.md');
    expect(isProtectedWorkspacePath('claude-notes/skills.md')).toBe(false);
  });
});
