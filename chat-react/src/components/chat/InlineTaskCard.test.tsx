import { afterEach, describe, it, expect } from 'vitest';
import * as React from 'react';
import { cleanup, render } from '@testing-library/react';
import { InlineTaskCard } from './InlineTaskCard';
import type { TodoItem } from '../../types';

/**
 * kanban #1976 — a running task's row in the right-panel/preview-drawer Tasks
 * card (same bug as the composer pill, see utils/taskItems.test.ts) showed
 * only the spinner, no title text at all, whenever the live snapshot's
 * `content` was blank. `activeForm` is a computed progress subtitle
 * (useTodosWithSubSteps always overwrites it), never the title — so the title
 * needs its own fallback chain: content, then activeForm, then a plain
 * status word.
 */
const todo = (status: TodoItem['status'], content: string, activeForm?: string): TodoItem => ({
  content,
  status,
  activeForm,
});

afterEach(cleanup);

// The title is the row's only <p> — querying it directly (rather than
// screen.getByText) avoids colliding with the hover-only status pill, which
// can legitimately show the same words (e.g. both read "In Queue" when a
// pending row has neither content nor activeForm to show).
const title = (container: HTMLElement) => container.querySelector('p')?.textContent;

describe('InlineTaskCard title fallback', () => {
  it('shows the todo content as the title', () => {
    const { container } = render(
      <InlineTaskCard tasks={[todo('in_progress', 'Build the login page', '1 of 3 steps · started 2m ago')]} showHeader />,
    );
    expect(title(container)).toBe('Build the login page');
  });

  it('falls back to activeForm when content is blank, instead of a bare spinner', () => {
    const { container } = render(<InlineTaskCard tasks={[todo('in_progress', '', 'started 2m ago')]} showHeader />);
    expect(title(container)).toBe('started 2m ago');
  });

  it('falls back to a status word when both content and activeForm are blank', () => {
    const { container } = render(<InlineTaskCard tasks={[todo('in_progress', '', undefined)]} showHeader />);
    expect(title(container)).toBe('In progress');
  });

  it('applies the same fallback to a blank-content pending row', () => {
    const { container } = render(<InlineTaskCard tasks={[todo('pending', '')]} showHeader />);
    expect(title(container)).toBe('In Queue');
  });
});
