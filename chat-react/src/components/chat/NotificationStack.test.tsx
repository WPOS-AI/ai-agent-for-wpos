import { afterEach, describe, it, expect } from 'vitest';
import * as React from 'react';
import { cleanup, fireEvent, render } from '@testing-library/react';
import { NotificationStack, useTasksPanelState, type TaskItem, type TasksSummary } from './NotificationStack';

/**
 * The Tasks panel strip above the composer (Figma 8425:1604).
 *
 * Two things are pinned here, both consequences of the panel now disappearing
 * the moment every task completes (the rule lives in utils/tasksPanel):
 *
 *  • the header has ONE look for its whole life — "N active · N running" while
 *    a step is flagged, "N active" before anything is, and no settled
 *    "N completed" treatment, because the panel is gone before a plan settles;
 *  • the expand state survives the panel being unmounted. Mid-run a plan can
 *    read all-complete for a beat before the agent appends more tasks, and
 *    while that state lived inside TasksBlock the resulting blink collapsed an
 *    expanded task list out from under the user.
 */
const task = (text: string, status: TaskItem['status']): TaskItem => ({ text, status });

const summary = (over: Partial<TasksSummary> = {}): TasksSummary => ({
  active: 2,
  running: 1,
  items: [task('Create pricing widget', 'running'), task('Add to page', 'pending')],
  ...over,
});

/** The expanded list is always in the DOM — it opens by animating grid rows
 *  from 0fr to 1fr — so THIS is what "expanded" means, not presence of text. */
const isExpanded = (container: HTMLElement): boolean =>
  container.querySelector<HTMLElement>('.grid')?.style.gridTemplateRows === '1fr';

/** Mounts the stack the way ChatInput does: the panel's expand state is owned
 *  by the parent, and `tasks` goes undefined when the panel should hide. */
function Harness({ visible }: { visible: boolean }) {
  const tasksState = useTasksPanelState(false);
  return (
    <NotificationStack
      notifications={[]}
      onDismiss={() => {}}
      tasks={visible ? summary() : undefined}
      tasksState={tasksState}
    />
  );
}

afterEach(cleanup);

describe('the Tasks panel header', () => {
  it('reads "N active · N running" once a step is flagged', () => {
    const { getByText } = render(
      <NotificationStack notifications={[]} onDismiss={() => {}} tasks={summary()} />,
    );

    expect(getByText('2 active · 1 running')).toBeTruthy();
  });

  it('reads just "N active" before anything is flagged', () => {
    const { getByText } = render(
      <NotificationStack notifications={[]} onDismiss={() => {}} tasks={summary({
        active: 3,
        running: 0,
        items: [task('Create pricing widget', 'pending')],
      })} />,
    );

    expect(
      getByText('3 active'),
      'printing "· 0 running" read as an idle row rather than a plan about to start',
    ).toBeTruthy();
  });

  it('has no settled "N completed" treatment left', () => {
    /* An all-complete summary can no longer reach this component through
       ChatInput — the panel unmounts first — so the header must not carry a
       second look for it. */
    const { getByText, queryByText } = render(
      <NotificationStack notifications={[]} onDismiss={() => {}} tasks={summary({
        active: 0,
        running: 0,
        items: [task('Create pricing widget', 'completed')],
      })} />,
    );

    expect(queryByText('1 completed'), 'the dim settled strip is gone').toBeNull();
    expect(getByText('0 active'), 'one header shape, whatever the counts say').toBeTruthy();
  });
});

describe('the Tasks panel expand state', () => {
  it('survives the panel being unmounted mid-run', () => {
    const { container, rerender, getByRole } = render(<Harness visible />);

    fireEvent.click(getByRole('button', { name: /Tasks/ }));
    expect(isExpanded(container), 'the user opened the list').toBe(true);

    // The all-complete beat: ChatInput drops `tasks` and the panel goes away…
    rerender(<Harness visible={false} />);
    expect(container.querySelector('.grid'), 'panel really did unmount').toBeNull();

    // …then the agent appends more work and it comes straight back.
    rerender(<Harness visible />);
    expect(
      isExpanded(container),
      'the blink must not collapse a list the user expanded',
    ).toBe(true);
  });

  it('starts collapsed', () => {
    const { container } = render(<Harness visible />);

    expect(isExpanded(container)).toBe(false);
  });
});
