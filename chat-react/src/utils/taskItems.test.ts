import { describe, it, expect } from 'vitest';
import { toTaskItems } from './taskItems';
import type { TodoItem } from '../types';

/**
 * kanban #1976 — a running task's row showed only the spinner, no text at
 * all, next to it. Root cause: useTodosWithSubSteps always overwrites
 * `activeForm` with a computed progress subtitle, so when a block/TodoWrite
 * snapshot retitled a task mid-turn and left `content` blank, the row had
 * nothing to show for a title — `text: t.content` rendered as an empty
 * string and the status pill stayed hidden until hover.
 */
const todo = (status: TodoItem['status'], content: string, activeForm?: string): TodoItem => ({
  content,
  status,
  activeForm,
});

// A translate stub that returns the key itself, so assertions can check
// which key toTaskItems reached for without needing the real i18n catalog.
const translate = (key: string) => key;

describe('toTaskItems', () => {
  it('shows the todo content as the title when present', () => {
    const [item] = toTaskItems([todo('in_progress', 'Build the login page', '1 of 3 steps · started 2m ago')], {}, translate);
    expect(item.text).toBe('Build the login page');
    expect(item.subtitle).toBe('1 of 3 steps · started 2m ago');
  });

  it('falls back to activeForm when content is blank, so a running row is never bare', () => {
    const [item] = toTaskItems([todo('in_progress', '', 'started 2m ago')], {}, translate);
    expect(item.text).toBe('started 2m ago');
    // Already promoted to the title — the hover pill must not repeat it.
    expect(item.subtitle).toBeUndefined();
  });

  it('falls back to a translated status word when both content and activeForm are blank', () => {
    const [item] = toTaskItems([todo('in_progress', '', undefined)], {}, translate);
    expect(item.text).toBe('chat.task.status.inProgress');
  });

  it('applies the same fallback to a blank-content pending row', () => {
    const [item] = toTaskItems([todo('pending', '')], {}, translate);
    expect(item.text).toBe('chat.task.status.pending');
    expect(item.status).toBe('pending');
  });

  it('applies the same fallback to a blank-content completed row', () => {
    const [item] = toTaskItems([todo('completed', '', 'Finished in 4m')], {}, translate);
    expect(item.text).toBe('Finished in 4m');
  });

  it('sorts running first, then pending, then completed', () => {
    const items = toTaskItems(
      [todo('completed', 'done'), todo('pending', 'next up'), todo('in_progress', 'now running')],
      {},
      translate,
    );
    expect(items.map((i) => i.text)).toEqual(['now running', 'next up', 'done']);
  });

  it('carries sub-steps keyed by the raw todo content, not the fallback title', () => {
    const [item] = toTaskItems(
      [todo('in_progress', 'Build the login page')],
      { 'Build the login page': [{ toolName: 'Edit', content: 'Editing login.php', status: 'running', durationLabel: '2s' }] },
      translate,
    );
    expect(item.subSteps).toEqual([{ text: 'Editing login.php', status: 'running', durationLabel: '2s' }]);
  });
});
