import { describe, expect, it } from 'vitest';
import {
  classifyAction,
  extractPathFromText,
  extractSummary,
  parseJsonBody,
  parseJsonLoose,
  stripLineNumbers,
  summarizeToolResult,
} from './toolResultSummary';

const WIN_PATH = 'D:\\app\\workspaces\\site_6bba8be0\\widgets\\mouse_sale\\script.js';

describe('classifyAction', () => {
  it('reads the verb through the MCP prefix', () => {
    expect(classifyAction('mcp__ewb-widgets__update_widget_js')).toBe('update');
    expect(classifyAction('mcp__playwright__browser_take_screenshot')).toBe('screenshot');
    expect(classifyAction('mcp__wp-mcp__list_pages')).toBe('list');
    expect(classifyAction('mcp__workspace-tools__read_workspace_file')).toBe('read');
  });

  it('handles the built-in tools', () => {
    expect(classifyAction('Write')).toBe('write');
    expect(classifyAction('Edit')).toBe('update');
    expect(classifyAction('Grep')).toBe('search');
    expect(classifyAction('Bash')).toBe('run');
  });
});

describe('summarizeToolResult', () => {
  it('builds the headline from the subject and the verb', () => {
    expect(summarizeToolResult({ name: 'Write', input: { file_path: 'a.js' }, result: 'ok' }).title)
      .toBe('File created');
    expect(summarizeToolResult({ name: 'mcp__ewb-widgets__update_widget_js', result: 'ok' }).title)
      .toBe('Widget updated');
    expect(summarizeToolResult({ name: 'mcp__playwright__browser_take_screenshot', result: 'ok' }).title)
      .toBe('Screenshot captured');
  });

  it('names a Playbook read as one, not as a file (#get_playbook)', () => {
    expect(classifyAction('mcp__workspace-tools__get_playbook')).toBe('read');
    expect(summarizeToolResult({ name: 'mcp__workspace-tools__get_playbook', input: { section: 'journal' }, result: '{}' }).title)
      .toMatch(/^Playbook/);
  });

  it('writes the headline in sentence case, so it reads as status and not a button label', () => {
    expect(summarizeToolResult({ name: 'mcp__wp-mcp__wp_create_page', result: '{}' }).title)
      .toBe('Page created');
    expect(summarizeToolResult({ name: 'mcp__ewb-widgets__preview_page', status: 'running' }).title)
      .toBe('Opening preview page');
    expect(summarizeToolResult({ name: 'Grep', result: 'a.js:1:x' }).title)
      .toBe('Search complete');
  });

  it('keeps an acronym subject in capitals mid-sentence', () => {
    expect(summarizeToolResult({ name: 'mcp__docs__read_pdf', status: 'running' }).title)
      .toBe('Reading PDF');
    expect(summarizeToolResult({ name: 'mcp__docs__read_pdf', result: 'x' }).title)
      .toBe('PDF read');
    expect(summarizeToolResult({ name: 'mcp__docs__list_pdfs', status: 'running' }).title)
      .toBe('Listing PDFs');
  });

  it('names the failure when the call errored', () => {
    const view = summarizeToolResult({
      name: 'mcp__ewb-widgets__update_widget_js',
      result: 'Widget not found.',
      isError: true,
    });
    expect(view.status).toBe('error');
    expect(view.title).toBe('Widget update failed');
  });

  it('lifts the path out of the prose and keeps the sentence short', () => {
    const view = summarizeToolResult({
      name: 'mcp__ewb-widgets__update_widget_js',
      input: { widget_id: 'mouse_sale' },
      result: `The file ${WIN_PATH} has been updated successfully. (file state is current in your context - no need to Read it back)`,
    });
    // The full path moves to its own block…
    expect(view.path).toBe(WIN_PATH);
    // …leaving a sentence a human can actually read, with the agent's
    // note-to-self stripped.
    expect(view.summary).toBe('The file script.js has been updated successfully.');
    // And nothing left over, so Details does not echo the same line.
    expect(view.text).toBeUndefined();
  });

  it('prefers an explicit input path over one found in the body', () => {
    const view = summarizeToolResult({
      name: 'Edit',
      input: { file_path: 'src/app.ts' },
      result: `wrote ${WIN_PATH}`,
    });
    expect(view.path).toBe('src/app.ts');
  });

  it('uses a JSON envelope message as the summary and keeps the JSON', () => {
    const view = summarizeToolResult({
      name: 'mcp__wp-mcp__list_pages',
      result: JSON.stringify({ message: 'Found 2 pages', pages: [1, 2] }),
    });
    expect(view.summary).toBe('Found 2 pages');
    expect(view.json).toEqual({ message: 'Found 2 pages', pages: [1, 2] });
    expect(view.text).toBeUndefined();
  });

  it('describes file content instead of quoting its first line', () => {
    // A Read comes back as the file itself. Its first line is "---" or markup,
    // which says nothing in the summary slot.
    const view = summarizeToolResult({
      name: 'Read',
      input: { file_path: '.claude/skills/page-architect/SKILL.md' },
      result: '     1\t---\n     2\tname: page-architect\n     3\tdescription: Build a page.',
    });
    expect(view.title).toBe('File read');
    expect(view.summary).toMatch(/^3 lines, \d+ bytes$/);
    // The content itself is still reachable under Details.
    expect(view.text).toContain('page-architect');
  });

  it('describes markup and raw yaml the same way', () => {
    expect(summarizeToolResult({ name: 'Read', result: '---\nname: x\n' }).summary)
      .toMatch(/lines,/);
    expect(summarizeToolResult({ name: 'Read', result: '<section>\n<h1>Hi</h1>\n</section>' }).summary)
      .toMatch(/lines,/);
  });

  it('reports size in KB once the body is large', () => {
    const view = summarizeToolResult({ name: 'Read', result: '---\n' + 'x'.repeat(4096) });
    expect(view.summary).toMatch(/KB$/);
  });

  it('keeps the body for Details when it says more than the summary', () => {
    const view = summarizeToolResult({
      name: 'mcp__playwright__browser_take_screenshot',
      result: '### Result\n- [Screenshot of viewport](a.jpeg)\n### Ran Playwright code\n```js\nx\n```',
    });
    expect(view.summary).toBe('Screenshot of viewport');
    expect(view.text).toBeTruthy();
  });
});

describe('status and metadata', () => {
  it('reads as Running while the call is still in flight', () => {
    const view = summarizeToolResult({ name: 'mcp__ewb-widgets__sync_widgets', status: 'running' });
    expect(view.status).toBe('running');
    expect(view.title).toBe('Syncing widget');
  });

  it('warns on a result that succeeded but carries warnings', () => {
    const view = summarizeToolResult({
      name: 'mcp__ewb-widgets__diagnose_page',
      input: { page_id: 5802 },
      result: JSON.stringify({ warnings: ['Missing alt text', 'Slow image'], errors: [] }),
    });
    expect(view.status).toBe('warning');
    expect(view.summary).toBe('Finished with 2 warnings, nothing blocking.');
    expect(view.meta).toContainEqual({ label: 'Warnings', value: '2' });
    // A zero count is not a fact worth a row.
    expect(view.meta.some((m) => m.label === 'Errors')).toBe(false);
  });

  it('errors on a reported error list even when the transport did not flag one', () => {
    const view = summarizeToolResult({
      name: 'mcp__ewb-widgets__diagnose_page',
      result: JSON.stringify({ errors: ['Unclosed div'] }),
    });
    expect(view.status).toBe('error');
    expect(view.summary).toBe('Finished with 1 error.');
  });

  it('separates the key facts from the log body', () => {
    const view = summarizeToolResult({
      name: 'mcp__ewb-widgets__preview_page',
      input: { page_id: 5802, title: 'Nova X1 Sale', viewport: 'desktop' },
      result: JSON.stringify({ status: 'loaded', errors: [], warnings: [] }),
    });
    expect(view.title).toBe('Page preview ready');
    expect(view.meta).toContainEqual({ label: 'Viewport', value: 'Desktop' });
    expect(view.meta).toContainEqual({ label: 'Page', value: '5802' });
    // The server's bare `status: "loaded"` is a metadata value, not a sentence.
    expect(view.summary).toBe('Page opened and rendered with no blocking errors.');
  });

  it('leaves a slug alone while title-casing an enum value', () => {
    const view = summarizeToolResult({
      name: 'mcp__wp-mcp__wp_create_page',
      input: { slug: 'nova-x1', viewport: 'desktop' },
      result: '{}',
    });
    expect(view.meta).toContainEqual({ label: 'Slug', value: 'nova-x1' });
    expect(view.meta).toContainEqual({ label: 'Viewport', value: 'Desktop' });
  });

  it('pluralises the headline for a listing and counts what came back', () => {
    const view = summarizeToolResult({
      name: 'mcp__ewb-widgets__list_widgets',
      result: JSON.stringify({ count: 12, widgets: [] }),
    });
    expect(view.title).toBe('Widgets listed');
    expect(view.summary).toBe('Found 12 widgets.');
  });
});

describe('line-numbered file reads', () => {
  const WIDGET_JSON = [
    '     1\t{',
    '     2\t  "name": "mouse_sale",',
    '     3\t  "title": "Mouse Sale Landing",',
    '     4\t  "is_active": true',
    '     5\t}',
  ].join('\n');

  it('sees a .json read as an object, not as numbered text', () => {
    const view = summarizeToolResult({
      name: 'Read',
      input: { file_path: 'widgets/mouse_sale/widget.json' },
      result: WIDGET_JSON,
    });
    expect(view.json).toEqual({ name: 'mouse_sale', title: 'Mouse Sale Landing', is_active: true });
    // Which means a tree renders, not a numbered dump summarised by byte count.
    expect(view.summary).toMatch(/^3 fields, \d+ bytes$/);
    expect(view.text).toBeUndefined();
  });

  it('leaves a non-JSON file read on the text path', () => {
    const view = summarizeToolResult({
      name: 'Read',
      result: '     1\t---\n     2\tname: page-architect\n     3\tdescription: x',
    });
    expect(view.json).toBeUndefined();
    expect(view.summary).toMatch(/lines,/);
  });

  it('does not mangle prose that happens to start with a figure', () => {
    expect(summarizeToolResult({ name: 'Bash', result: '3 files changed\n2 insertions' }).summary)
      .toBe('3 files changed');
    expect(stripLineNumbers('3 files changed\n2 insertions')).toBeUndefined();
  });
});

describe('truncated JSON', () => {
  // The backend clips a persisted result at 600 chars, which lands mid-string
  // inside the one huge field and makes the whole body unparseable.
  const FULL = JSON.stringify({
    success: true,
    has_errors: false,
    output: '<style>#a{--ms-bg:#0a0a10;}</style>'.repeat(40),
  });
  const CUT = FULL.slice(0, 600) + '… (truncated)';

  it('recovers the fields that arrived before the cut', () => {
    const view = summarizeToolResult({
      name: 'mcp__ewb-widgets__test_widget_render',
      input: { widget_id: 4031 },
      result: CUT,
    });
    expect(view.json).toEqual({ success: true, has_errors: false });
    expect(view.jsonTruncated).toBe(true);
    // Which means it renders as a tree, not as an escaped one-line blob.
    expect(view.text).toBeUndefined();
    expect(view.summary).toBe('Rendered without errors.');
  });

  it('does not flag a body that parsed cleanly', () => {
    const view = summarizeToolResult({ name: 'Read', result: FULL });
    expect(view.jsonTruncated).toBeUndefined();
    expect(Object.keys(view.json as object)).toEqual(['success', 'has_errors', 'output']);
  });

  it('leaves prose and unrecoverable bodies to the text path', () => {
    expect(parseJsonLoose('not json at all')).toEqual({ truncated: false });
    // Cut before the first complete pair: nothing to salvage.
    expect(parseJsonLoose('{"output":"<style>#a{')).toEqual({ truncated: false });
  });
});

describe('search results', () => {
  const GREP = [
    'src/components/chat/ToolUseDisplay.tsx:27: import { findResultImagePaths }',
    'src/components/chat/ToolUseDisplay.tsx:88: const resultImages = useMemo(',
    'src/utils/toolResultImages.ts:14: export function extractResultImages(',
  ].join('\n');

  it('counts hits and files instead of quoting one arbitrary match', () => {
    const view = summarizeToolResult({ name: 'Grep', input: { pattern: 'resultImages' }, result: GREP });
    expect(view.summary).toBe('Found 3 matches across 2 files.');
    // The hits themselves stay reachable.
    expect(view.text).toContain('toolResultImages.ts');
  });

  it('keeps a single hit in Details even though the summary only counts it', () => {
    const view = summarizeToolResult({ name: 'Grep', result: 'src/a.ts:12: const x = 1' });
    expect(view.summary).toBe('Found 1 match across 1 file.');
    expect(view.text).toContain('const x = 1');
  });

  it('counts bare paths, as Glob returns them', () => {
    const view = summarizeToolResult({ name: 'Glob', result: 'src/a.tsx\nsrc/b.tsx\nsrc/c.tsx' });
    expect(view.summary).toBe('Found 3 files.');
  });

  it('leaves a prose answer alone when nothing matched', () => {
    expect(summarizeToolResult({ name: 'Grep', result: 'No matches found.' }).summary)
      .toBe('No matches found.');
  });
});

describe('extractSummary', () => {
  it('skips a heading that carries no information', () => {
    expect(extractSummary('### Result\nAll good.').line).toBe('All good.');
  });

  it('reports whether the summary was the whole body', () => {
    expect(extractSummary('Only this.').consumedAll).toBe(true);
    expect(extractSummary('First line.\nSecond line.').consumedAll).toBe(false);
    expect(extractSummary('Line.\n```js\nx\n```').consumedAll).toBe(false);
  });

  it('unwraps markdown links and strips emphasis', () => {
    expect(extractSummary('- **Saved** [home.php](home.php)').line).toBe('Saved home.php');
  });
});

describe('extractPathFromText', () => {
  it('finds a windows path', () => {
    expect(extractPathFromText(`The file ${WIN_PATH} has been updated`)).toBe(WIN_PATH);
  });

  it('finds a posix path', () => {
    expect(extractPathFromText('wrote /app/workspaces/site/widgets/a.js now'))
      .toBe('/app/workspaces/site/widgets/a.js');
  });

  it('returns nothing when there is no path', () => {
    expect(extractPathFromText('nothing to see')).toBeUndefined();
  });
});

describe('parseJsonBody', () => {
  it('accepts objects and arrays only', () => {
    expect(parseJsonBody('{"a":1}')).toEqual({ a: 1 });
    expect(parseJsonBody('[1,2]')).toEqual([1, 2]);
    expect(parseJsonBody('42')).toBeUndefined();
    expect(parseJsonBody('plain text')).toBeUndefined();
    expect(parseJsonBody('{broken')).toBeUndefined();
  });
});

describe('mid-sentence casing follows the UI language', () => {
  it('German keeps its capitalised nouns', async () => {
    const { setLanguage, resetI18nForTests } = await import('../i18n');
    const { midSentenceForTests } = await import('./toolResultSummary');
    await setLanguage('de');
    expect(midSentenceForTests('Seite')).toBe('Seite');
    resetI18nForTests();
    expect(midSentenceForTests('Page')).toBe('page');
  });
});
