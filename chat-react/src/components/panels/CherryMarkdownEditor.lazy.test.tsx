/**
 * CherryMarkdownEditor loads cherry-markdown on mount instead of at startup
 * (it was ~63% of chat.js). Loading late opens three ways to get it wrong,
 * each of which the rest of the suite would not notice:
 *   - building the editor from the value it was OPENED with, not the current
 *     one, when the user edited during the load;
 *   - building it after the effect was torn down (StrictMode's mount →
 *     unmount → mount shows this as two editors in one host);
 *   - caching a failed load, so Retry can never succeed.
 */
import '@testing-library/jest-dom/vitest';
import * as React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen, fireEvent, waitFor } from '@testing-library/react';

const cherry = vi.hoisted(() => ({
  failNext: 0,
  constructed: [] as Array<{ value: string; editor: { defaultModel: string } }>,
}));

// The editor loads the core build (no mermaid/echarts bundled); mock that path.
vi.mock('cherry-markdown/dist/cherry-markdown.core.js', () => {
  class FakeCherry {
    constructor(opts: { value: string; editor: { defaultModel: string } }) {
      cherry.constructed.push(opts);
    }
    destroy() {}
    getMarkdown() { return ''; }
    setValue() {}
    switchModel() {}
  }
  // A getter, not a throwing factory: Vitest caches the mocked module, so
  // the failure has to happen per load. Reading `default` is how the
  // editor uses the module, so this fails that load the way a 404 would.
  return {
    get default() {
      if (cherry.failNext > 0) {
        cherry.failNext -= 1;
        throw new Error('chunk 404');
      }
      return FakeCherry;
    },
  };
});
vi.mock('cherry-markdown/dist/cherry-markdown.min.css?url', () => ({ default: '/cherry.css' }));

async function freshEditor() {
  // loadCherry() keeps a module-level promise; each test gets its own.
  vi.resetModules();
  return (await import('./CherryMarkdownEditor')).CherryMarkdownEditor;
}

beforeEach(() => {
  cherry.failNext = 0;
  cherry.constructed = [];
  vi.spyOn(console, 'error').mockImplementation(() => {});
});
afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe('CherryMarkdownEditor (lazy cherry-markdown)', () => {
  it('shows a loading state, then builds the editor once', async () => {
    const Editor = await freshEditor();
    render(<Editor mode="preview" value="# hi" />);
    expect(screen.getByRole('status')).toHaveTextContent('Loading editor');

    await waitFor(() => expect(cherry.constructed).toHaveLength(1));
    expect(screen.queryByRole('status'), 'loading overlay should go once the editor is built').toBeNull();
  });

  it('builds from the latest value and mode, not the ones it was opened with', async () => {
    const Editor = await freshEditor();
    const { rerender } = render(<Editor mode="preview" value="old" />);
    rerender(<Editor mode="edit" value="typed while loading" />);

    await waitFor(() => expect(cherry.constructed).toHaveLength(1));
    expect(cherry.constructed[0].value).toBe('typed while loading');
    expect(cherry.constructed[0].editor.defaultModel).toBe('editOnly');
  });

  it('never builds for an effect that was already torn down (one editor under StrictMode)', async () => {
    const Editor = await freshEditor();
    render(<React.StrictMode><Editor mode="preview" value="x" /></React.StrictMode>);

    await waitFor(() => expect(cherry.constructed.length).toBeGreaterThan(0));
    await new Promise((r) => setTimeout(r, 20));
    expect(cherry.constructed, 'the torn-down mount must not build a second editor').toHaveLength(1);
  });

  it('shows a failed state whose Retry fetches again and recovers', async () => {
    cherry.failNext = 1;
    const Editor = await freshEditor();
    render(<Editor mode="preview" value="x" />);

    const alert = await screen.findByRole('alert');
    expect(alert).toHaveTextContent("couldn't load");
    expect(cherry.constructed).toHaveLength(0);

    fireEvent.click(screen.getByRole('button', { name: 'Retry' }));
    await waitFor(() => expect(cherry.constructed).toHaveLength(1));
    expect(screen.queryByRole('alert')).toBeNull();
  });
});
