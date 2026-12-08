/**
 * Pins the structured tool-result pane: every MCP tool renders as a status
 * badge and action headline, the file it touched, a human summary, and the
 * full body folded away under Details. Screenshots additionally show the
 * capture itself rather than the filename its text result links to.
 */
import '@testing-library/jest-dom/vitest';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { ToolUseDisplay, ToolActivityGroup } from '@/components/chat/ToolUseDisplay';
import type { ToolUse } from '@/types';

vi.mock('@/context/ChatContext', () => ({
  useChat: () => ({ openArtifactPreview: vi.fn() }),
}));

/** The text half of a real browser_take_screenshot result. */
const SCREENSHOT_RESULT = [
  '### Result',
  '- [Screenshot of viewport](audit-home.jpeg)',
  '### Ran Playwright code',
  '```js',
  "await page.screenshot({ path: 'audit-home.jpeg', type: 'jpeg' });",
  '```',
].join('\n');

function screenshotTool(over: Partial<ToolUse> = {}): ToolUse {
  return {
    id: 'toolu_1',
    name: 'mcp__playwright__browser_take_screenshot',
    displayName: 'Browser Take Screenshot audit-home.jpeg',
    input: { type: 'jpeg', filename: 'audit-home.jpeg' },
    status: 'success',
    result: SCREENSHOT_RESULT,
    ...over,
  };
}

/** Expand the collapsed tool tag so the result pane renders. */
async function expand() {
  await userEvent.click(screen.getAllByRole('button')[0]);
}

/** Open the Details disclosure inside the result pane. */
async function openDetails() {
  await userEvent.click(screen.getByRole('button', { name: /details/i }));
}

beforeEach(() => {
  (window as unknown as { wposConfig: unknown }).wposConfig = {
    apiUrl: 'https://api.test',
    siteId: 'site-1',
  };
});
afterEach(cleanup);

describe('ToolUseDisplay — structured result', () => {
  it('keeps a running command visible after another command of the same name completed', async () => {
    const base: ToolUse = { id: 'first', name: 'Bash', displayName: 'Execute command', input: {}, status: 'success', result: 'Previous output' };
    render(<ToolActivityGroup narration="Checking the build" isStreaming tools={[
      base, { ...base, id: 'second', status: 'running', result: 'Compiling 50%' },
    ]} />);
    await userEvent.click(screen.getByRole('button', { name: 'Checking the build' }));
    const commands = screen.getAllByRole('button', { name: 'Execute command' });
    expect(commands).toHaveLength(2);
    await userEvent.click(commands[1]);
    expect(screen.getByText('Compiling 50%', { selector: 'pre' })).toBeInTheDocument();
    expect(screen.getByText('Live output')).toBeInTheDocument();
  });
  it('shows command output while running and updates it before completion', async () => {
    const tool: ToolUse = { id: 'command', name: 'Bash', displayName: 'Bash', input: { command: 'build' }, status: 'running', result: 'Installing dependencies' };
    const { rerender } = render(<ToolUseDisplay tool={tool} />);
    await expand();
    expect(screen.getByText('Live output')).toBeInTheDocument();
    expect(screen.getByText('Installing dependencies', { selector: 'pre' })).toBeInTheDocument();
    rerender(<ToolUseDisplay tool={{ ...tool, result: 'Compiling pages' }} />);
    expect(screen.getByText('Compiling pages', { selector: 'pre' })).toBeInTheDocument();
    expect(screen.getByText('Running', { exact: true })).toBeInTheDocument();
    rerender(<ToolUseDisplay tool={{ ...tool, status: 'success', result: 'Build completed' }} />);
    expect(screen.queryByText('Live output')).not.toBeInTheDocument();
    expect(screen.queryByText('Running', { exact: true })).not.toBeInTheDocument();
  });
  it('leads with an action headline and the file that was touched', async () => {
    render(<ToolUseDisplay tool={screenshotTool()} />);
    await expand();

    expect(screen.getByText('Screenshot captured')).toBeInTheDocument();
    // The path block carries the full path, in its own code element.
    expect(screen.getByText('audit-home.jpeg', { selector: 'code' })).toBeInTheDocument();
  });

  it('shows a human summary and folds the raw body under Details', async () => {
    render(<ToolUseDisplay tool={screenshotTool()} />);
    await expand();

    // Summary is the first meaningful line, with the "Result" heading skipped.
    expect(screen.getByText(/Screenshot of viewport/)).toBeInTheDocument();
    // The Playwright code is not on screen until Details is opened.
    expect(screen.queryByText(/Ran Playwright code/)).not.toBeInTheDocument();

    await openDetails();
    expect(screen.getByText(/Ran Playwright code/)).toBeInTheDocument();
  });

  it('renders a JSON result as a collapsible tree, not a blob', async () => {
    render(<ToolUseDisplay tool={{
      id: 'toolu_json',
      name: 'mcp__wp-mcp__list_pages',
      displayName: 'Listing pages',
      input: {},
      status: 'success',
      result: JSON.stringify({ message: 'Found 2 pages', pages: [{ id: 1 }, { id: 2 }] }),
    }} />);
    await expand();

    // The envelope's own message becomes the summary line.
    expect(screen.getByText('Found 2 pages')).toBeInTheDocument();

    await openDetails();
    // Keys render as JSON keys, and each branch can be folded away.
    expect(screen.getByText('"pages"')).toBeInTheDocument();
    expect(screen.queryByText(/2 items/)).not.toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: 'Collapse pages' }));
    expect(screen.getByText(/2 items/)).toBeInTheDocument();
  });

  it('marks a failed call as an error', async () => {
    render(<ToolUseDisplay tool={{
      id: 'toolu_err',
      name: 'mcp__ewb-widgets__update_widget_html',
      displayName: 'Updating widget',
      input: { path: 'widgets/hero/template.html' },
      status: 'error',
      isError: true,
      result: 'Widget not found.',
    }} />);
    await expand();

    expect(screen.getByText('Widget update failed')).toBeInTheDocument();
    expect(screen.getByText('Widget not found.')).toBeInTheDocument();
  });

  it('renders the returned screenshot inline', async () => {
    render(<ToolUseDisplay tool={screenshotTool({ resultImages: ['data:image/jpeg;base64,QUJD'] })} />);
    await expand();

    expect(screen.getByRole('img')).toHaveAttribute('src', 'data:image/jpeg;base64,QUJD');
  });

  it('falls back to serving the workspace file named in the tool input', async () => {
    render(<ToolUseDisplay tool={screenshotTool()} />);
    await expand();

    expect(screen.getByRole('img'))
      .toHaveAttribute('src', 'https://api.test/upload/serve/site-1/audit-home.jpeg');
  });

  it('captions the thumbnail with the filename the tool used', async () => {
    render(<ToolUseDisplay tool={screenshotTool({ resultImages: ['data:image/jpeg;base64,QUJD'] })} />);
    await expand();

    const figure = screen.getByRole('figure');
    expect(within(figure).getByText('audit-home.jpeg')).toBeInTheDocument();
  });

  it('opens the capture full size when the thumbnail is clicked', async () => {
    render(<ToolUseDisplay tool={screenshotTool({ resultImages: ['data:image/jpeg;base64,QUJD'] })} />);
    await expand();

    expect(screen.getAllByRole('img')).toHaveLength(1);
    await userEvent.click(screen.getByTitle('Open full size'));

    // The lightbox mounts a second copy of the image at full size.
    expect(screen.getAllByRole('img')).toHaveLength(2);
    expect(screen.getByLabelText('Close')).toBeInTheDocument();
  });

  it('drops an image that fails to load, leaving the rest of the pane intact', async () => {
    render(<ToolUseDisplay tool={screenshotTool()} />);
    await expand();

    fireEvent.error(screen.getByRole('img'));

    expect(screen.queryByRole('img')).not.toBeInTheDocument();
    expect(screen.getByText('Screenshot captured')).toBeInTheDocument();
  });

  it('renders a file read as highlighted code with a real gutter', async () => {
    const html = [
      '     1\t<div class="bi">',
      '     2\t  <header class="bi-header">',
      '     3\t  </header>',
      '     4\t</div>',
    ].join('\n');
    const { container } = render(<ToolUseDisplay tool={{
      id: 'toolu_code',
      name: 'Read',
      displayName: 'Reading file',
      input: { file_path: 'widgets/blog_index/template.html' },
      status: 'success',
      result: html,
    }} />);
    await expand();
    await openDetails();

    // Highlighted, so the markup is tokenised rather than dumped as one string.
    expect(container.querySelector('code.hljs.language-html')).toBeTruthy();
    // The gutter is presentation, not content: it is aria-hidden and the code
    // itself no longer carries the numbers.
    const gutter = container.querySelector('[aria-hidden="true"].select-none');
    expect(gutter?.textContent).toBe('1\n2\n3\n4');
    expect(container.querySelector('code.hljs')?.textContent).not.toContain('1\t<div');
  });

  it('keeps logs and prose on the plain block, with paths still clickable', async () => {
    const { container } = render(<ToolUseDisplay tool={{
      id: 'toolu_log',
      name: 'Bash',
      displayName: 'Running command',
      input: { command: 'npm test' },
      status: 'success',
      result: 'Ran 12 tests.\nAll passed.',
    }} />);
    await expand();
    await openDetails();

    expect(container.querySelector('code.hljs')).toBeNull();
    expect(screen.getByText(/All passed\./)).toBeInTheDocument();
  });

  it('renders streaming arguments as a tree, not as escaped text', async () => {
    // A half-written Edit call: file_path has landed, the rest has not.
    const partial = '{"file_path": "widgets/blog_index/widget.json", "old_string": "{\\n  \\"name\\"';
    render(<ToolUseDisplay tool={{
      id: 'toolu_stream',
      name: 'Edit',
      displayName: 'Editing file',
      input: {},
      status: 'running',
      isStreaming: true,
      streamingInput: partial,
    }} />);
    await expand();

    // The field that arrived reads as a JSON key/value…
    expect(screen.getByText('"file_path"')).toBeInTheDocument();
    expect(screen.getByText('"widgets/blog_index/widget.json"')).toBeInTheDocument();
    // …and the raw escaped blob is nowhere on screen.
    expect(screen.queryByText(/\\n {2}\\"name\\"/)).not.toBeInTheDocument();
    expect(screen.getByText('Still arriving…')).toBeInTheDocument();
  });

  it('keeps the running badge while the call is in flight', async () => {
    render(<ToolUseDisplay tool={{
      id: 'toolu_run',
      name: 'Edit',
      displayName: 'Editing file',
      input: { file_path: 'a.json' },
      status: 'running',
    }} />);
    await expand();

    expect(screen.getByText('Running')).toBeInTheDocument();
    expect(screen.getByText('Updating file')).toBeInTheDocument();
  });

  it('shows no image for an ordinary non-image tool', async () => {
    render(<ToolUseDisplay tool={{
      id: 'toolu_2',
      name: 'Read',
      displayName: 'Reading file',
      input: { file_path: 'notes.md' },
      status: 'success',
      result: 'line one',
    }} />);
    await expand();

    expect(screen.queryByRole('img')).not.toBeInTheDocument();
    expect(screen.getByText('File read')).toBeInTheDocument();
    expect(screen.getByText('line one')).toBeInTheDocument();
  });
});

/**
 * Bug: the result row was a tinted SUCCESS pill plus a bold, icon-led
 * "Page Created", so it looked like a pair of CTA buttons and users tried to
 * click it. It is one plain status line now: "✓ Success · Page created".
 */
describe('ToolUseDisplay — result row is a status line, not a button', () => {
  async function renderCreatePage() {
    render(<ToolUseDisplay tool={{
      id: 'toolu_page',
      name: 'mcp__wp-mcp__wp_create_page',
      displayName: 'Create Page "TROVE"',
      input: { title: 'TROVE', status: 'publish', template: 'wpcursor-fullwidth' },
      status: 'success',
      result: JSON.stringify({ id: 42, message: "Page 'TROVE' created successfully." }),
    }} />);
    await expand();
    return screen.getByText('Page created');
  }

  it('is not a control and sits in no control', async () => {
    const headline = await renderCreatePage();
    expect(headline.closest('button, a, [role="button"]')).toBeNull();
  });

  it('has no pill or box anywhere in the row', async () => {
    const headline = await renderCreatePage();
    const row = headline.parentElement!;
    expect(within(row).getByText('Success')).toBeInTheDocument();
    // A tinted background or rounded border is what made it read as a button.
    for (const el of [row, ...Array.from(row.querySelectorAll('*'))]) {
      expect(el.getAttribute('style') ?? '').not.toMatch(/background/);
      expect(el.getAttribute('class') ?? '').not.toMatch(/\b(?:rounded|border|bg-)/);
    }
  });

  it('shows one glyph, the status check, not a verb icon beside the headline', async () => {
    const headline = await renderCreatePage();
    const row = headline.parentElement!;
    expect(row.querySelectorAll('svg')).toHaveLength(1);
    expect(row.querySelector('svg')).toHaveClass('lucide-check');
  });

  it('is regular weight and muted, not bold body text', async () => {
    const headline = await renderCreatePage();
    expect(headline).toHaveClass('font-normal', 'text-[var(--text-muted)]');
    expect(headline).not.toHaveClass('font-semibold');
    expect(headline).not.toHaveClass('font-bold');
    expect(within(headline.parentElement!).getByText('Success')).not.toHaveClass('uppercase');
  });
});

describe('ToolUseDisplay — grouped calls', () => {
  it('renders one card per call when a "× N" group is expanded', async () => {
    const base: ToolUse = { id: 'c1', name: 'Bash', displayName: 'Running command', input: { command: 'ls' }, status: 'success', result: 'out-1' };
    const calls = [1, 2, 3, 4].map((n) => ({ ...base, id: `c${n}`, input: { command: `cmd-${n}` }, result: `out-${n}` }));
    render(<ToolActivityGroup tools={calls} durationMs={4000} />);
    await userEvent.click(screen.getByRole('button', { name: /worked for/i }));
    const badge = screen.getByRole('button', { name: /Running command\s*× 4/ });
    await userEvent.click(badge);
    const cards = screen.getAllByTestId('tool-call-card');
    expect(cards).toHaveLength(4);
    cards.forEach((card, i) => {
      expect(within(card).getByText(`${i + 1} of 4`)).toBeInTheDocument();
      expect(within(card).getByText(new RegExp(`cmd-${i + 1}`))).toBeInTheDocument();
    });
  });
});

describe('bottom collapse toggle repeats the header label', () => {
  const done: ToolUse = { id: 'd1', name: 'Bash', displayName: 'Execute command', input: {}, status: 'success', result: 'ok' };

  it('says "Worked for …" once the turn has settled', async () => {
    render(<ToolActivityGroup tools={[done]} durationMs={4000} />);
    await userEvent.click(screen.getByRole('button', { name: /worked for/i }));
    // The header toggle is hidden while expanded; the one left is the bottom one.
    expect(screen.getAllByRole('button', { name: /worked for/i })).toHaveLength(1);
  });

  it('shows the live narration while the turn is still running', async () => {
    render(<ToolActivityGroup narration="Checking the build" isStreaming tools={[done, { ...done, id: 'd2', status: 'running' }]} />);
    await userEvent.click(screen.getByRole('button', { name: 'Checking the build' }));
    // The narration shows once, at the top, and there is no bottom toggle at all.
    expect(screen.getAllByText('Checking the build')).toHaveLength(1);
    expect(screen.getAllByRole('button', { name: 'Checking the build' })).toHaveLength(1);
    expect(screen.queryByRole('button', { name: /worked for/i })).toBeNull();
    // The header still collapses the list.
    await userEvent.click(screen.getByRole('button', { name: 'Checking the build' }));
  });
});

describe('settled row shows the effort the turn ran at (ISS-1644)', () => {
  const tool: ToolUse = { id: 'e1', name: 'Bash', displayName: 'Running command', input: { command: 'ls' }, status: 'success', result: 'out' };
  it('prefixes the credits with the effort', () => {
    render(<ToolActivityGroup tools={[tool]} durationMs={4000} creditsUsed={12} effort="high" />);
    expect(screen.getByText('High effort · 12 credits used')).toBeInTheDocument();
  });
  it('shows credits alone when the model takes no effort', () => {
    render(<ToolActivityGroup tools={[tool]} durationMs={4000} creditsUsed={1} />);
    expect(screen.getByText('1 credit used')).toBeInTheDocument();
  });
});

describe('a stopped turn says so (ISS-1642)', () => {
  it('reads "Stopped by you" instead of "Worked for"', () => {
    const tool: ToolUse = { id: 's1', name: 'Bash', displayName: 'Running command', input: {}, status: 'success', result: 'out' };
    render(<ToolActivityGroup tools={[tool]} durationMs={3000} stopped />);
    expect(screen.getByText('Stopped by you')).toBeInTheDocument();
    expect(screen.queryByText(/Worked for/)).toBeNull();
  });
});

describe('expanded tools list can be closed from its end (ISS-1752)', () => {
  const tool: ToolUse = { id: 'x1', name: 'Bash', displayName: 'Running command', input: { command: 'ls' }, status: 'success', result: 'out' };
  it('repeats the "Worked for" toggle at the end while expanded and collapses the list', async () => {
    render(<ToolActivityGroup tools={[tool]} durationMs={4000} />);
    expect(screen.getAllByRole('button', { name: /worked for/i })).toHaveLength(1);
    await userEvent.click(screen.getByRole('button', { name: /worked for/i }));
    expect(screen.getByRole('button', { name: /Running command/ })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Close' })).not.toBeInTheDocument();
    // Only one "Worked for" row while expanded: the top one hides, the end one stays.
    const toggles = screen.getAllByRole('button', { name: /worked for/i });
    expect(toggles).toHaveLength(1);
    await userEvent.click(toggles[0]);
    expect(screen.getAllByRole('button', { name: /worked for/i })).toHaveLength(1);
    expect(screen.queryByRole('button', { name: /Running command/ })).not.toBeInTheDocument();
  });
});
