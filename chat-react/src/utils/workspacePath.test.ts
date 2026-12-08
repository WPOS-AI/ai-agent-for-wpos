import { afterEach, describe, expect, it } from 'vitest';
import { getArtifactServeUrl, normalizeWorkspaceFilePath, parseWorkspaceHref } from './workspacePath';

describe('canonical workspace file paths', () => {
  afterEach(() => { delete window.wposConfig; });

  it('strips an absolute mount prefix once while preserving a relative workspace folder', () => {
    for (const [input, expected] of [
      ['/workspace/report.md', 'report.md'],
      ['/workspace/workspace/report.md', 'workspace/report.md'],
      ['workspace/report.md', 'workspace/report.md'],
      ['/workspace/workspace/workspace/image.png', 'workspace/workspace/image.png'],
      ['///workspace//report.md', 'report.md'],
      ['/reports/report.md', 'reports/report.md'],
    ]) {
      expect(normalizeWorkspaceFilePath(input)).toBe(expected);
      expect(normalizeWorkspaceFilePath(normalizeWorkspaceFilePath(input))).toBe(expected);
    }
  });

  it('serves decoded relative paths without treating a real folder as the mount prefix', () => {
    window.wposConfig = { apiUrl: 'https://api.test/api', siteId: 'site-1' } as Window['wposConfig'];
    const base = 'https://api.test/api/upload/serve/site-1/';
    expect(getArtifactServeUrl('workspace/report.md')).toBe(base + 'workspace/report.md');
    expect(getArtifactServeUrl('/workspace/workspace/image.png')).toBe(base + 'workspace/image.png');
    expect(getArtifactServeUrl(parseWorkspaceHref('/workspace/workspace/a%2520b.md')!)).toBe(base + 'workspace/a%2520b.md');
    expect(getArtifactServeUrl('workspace/a b.png', 'site-2')).toBe('https://api.test/api/upload/serve/site-2/workspace/a%20b.png');
    expect(getArtifactServeUrl('https://media.test/workspace/image.png')).toBe('https://media.test/workspace/image.png');
  });
});

describe('parseWorkspaceHref', () => {
  it('accepts the explicit /workspace/ and workspace/ prefixes', () => {
    expect(parseWorkspaceHref('/workspace/site-audit-report.md')).toBe('site-audit-report.md');
    expect(parseWorkspaceHref('workspace/audit-desktop.png')).toBe('audit-desktop.png');
    expect(parseWorkspaceHref('/workspace/reports/2026/audit.md')).toBe('reports/2026/audit.md');
  });

  it('rejects anything that is not an explicit workspace path', () => {
    for (const href of [
      'https://example.com/workspace/report.md',
      '//workspace/report.md',
      './workspace/report.md',
      '/about/',
      '/wp-content/uploads/workspace/a.png',
      '/Workspace/report.md',
      'javascript:alert(1)//workspace/x.md',
      '/workspace/',
      '/workspace',
    ]) {
      expect(parseWorkspaceHref(href), href).toBeNull();
    }
  });

  it('decodes percent-encoding exactly once', () => {
    expect(parseWorkspaceHref('/workspace/site%20audit%20report.md')).toBe('site audit report.md');
    expect(parseWorkspaceHref('/workspace/site audit.md')).toBe('site audit.md');
    // %2520 is a literal "%20" in the file name, not a second round of encoding.
    expect(parseWorkspaceHref('/workspace/a%2520b.md')).toBe('a%20b.md');
  });

  it('drops the query string and fragment', () => {
    expect(parseWorkspaceHref('/workspace/report.md#findings')).toBe('report.md');
    expect(parseWorkspaceHref('/workspace/audit.png?v=2')).toBe('audit.png');
  });

  it('rejects traversal, empty segments, encoded separators, control chars and bad encoding', () => {
    for (const href of [
      '/workspace/../wp-config.php',
      '/workspace/a/../../b.md',
      '/workspace/./a.md',
      '/workspace/%2e%2e/wp-config.php',
      '/workspace/a%2F..%2Fb.md',
      '/workspace/a%5C..%5Cb.md',
      '/workspace/a//b.md',
      '/workspace/dir/',
      '/workspace/a%00.md',
      '/workspace/a%0A.md',
      '/workspace/bad%E0%A4%A.md',
    ]) {
      expect(parseWorkspaceHref(href), href).toBeNull();
    }
  });
});
