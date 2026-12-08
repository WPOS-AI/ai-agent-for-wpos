import { describe, it, expect } from 'vitest';
import { isTasksPanelVisible } from './tasksPanel';
import type { TodoItem } from '../types';

/**
 * When the Tasks panel above the composer is on screen.
 *
 * The behaviour these pin, in the order the rule checks them: no plan hides it,
 * a stopped run hides it until something is running again, and an all-complete
 * plan hides it once the run ends. Not mid-run: hiding there made the box
 * close and reopen every time the agent re-wrote or extended its plan.
 */
const todo = (status: TodoItem['status'], content: string = status): TodoItem => ({ content, status });

const LIVE = { isRunActive: true, runStopped: false };
const IDLE = { isRunActive: false, runStopped: false };

describe('the Tasks panel visibility rule', () => {
  it('hides when the agent has written no plan', () => {
    expect(isTasksPanelVisible([], LIVE)).toBe(false);
  });

  it('shows a plan with work left', () => {
    expect(isTasksPanelVisible([todo('in_progress'), todo('pending')], LIVE)).toBe(true);
  });

  it('shows a plan the agent has only just written, before anything is flagged', () => {
    expect(
      isTasksPanelVisible([todo('pending'), todo('pending')], LIVE),
      'an all-pending first snapshot is a live plan, not a finished one',
    ).toBe(true);
  });

  it('stays up through an all-complete moment mid-run, so it opens once per run', () => {
    expect(
      isTasksPanelVisible([todo('completed'), todo('completed')], LIVE),
      'hiding here made the box close and reopen each time the agent re-wrote its plan',
    ).toBe(true);
  });

  it('does not blink when the agent appends tasks after finishing the plan (regression)', () => {
    const frames = [
      [todo('in_progress', 'a'), todo('pending', 'b')],
      [todo('completed', 'a'), todo('completed', 'b')],
      [todo('completed', 'a'), todo('completed', 'b'), todo('in_progress', 'c')],
      [todo('completed', 'a'), todo('completed', 'b'), todo('completed', 'c')],
    ];
    expect(frames.map((f) => isTasksPanelVisible(f, LIVE))).toEqual([true, true, true, true]);
  });

  it('hides a finished plan once the run ends too', () => {
    expect(isTasksPanelVisible([todo('completed')], IDLE)).toBe(false);
  });

  /* The rule itself is only about the todos handed to it. In the app an idle run
     never reaches here with an unfinished row — settleTodosAtRunEnd closes the
     checklist first, which is what stops a "In Queue" row parking above the
     composer for good — so this pins the pure function, not a live state. */
  it('hides an unfinished plan once the run ends normally, the run is settled as done', () => {
    expect(
      isTasksPanelVisible([todo('completed'), todo('pending')], IDLE),
      'a run that ended without a stop finished, so leftover rows are not shown',
    ).toBe(false);
  });

  it('hides everything after the user stops the run', () => {
    expect(
      isTasksPanelVisible([todo('in_progress'), todo('pending')], { isRunActive: false, runStopped: true }),
      'stopped/queued tasks are no longer wanted (#736)',
    ).toBe(false);
  });

  it('comes back when a new run starts, without waiting for the next send', () => {
    expect(
      isTasksPanelVisible([todo('in_progress')], { isRunActive: true, runStopped: true }),
      'a resumed run un-suppresses the panel the stop had hidden',
    ).toBe(true);
  });
});
