/**
 * Pins the subagent log widget onto the same design vocabulary the result pane
 * uses: one of four status states, an action glyph, and a one-line summary of
 * the run, rather than the bare spinner and untitled log list it used to be.
 */
import '@testing-library/jest-dom/vitest';
import { afterEach, beforeAll, describe, expect, it } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { TaskToolWidget } from '@/components/chat/TaskToolWidget';
import type { SubagentLogEntry } from '@/types';

const log = (over: Partial<SubagentLogEntry>): SubagentLogEntry => ({
  timestamp: Date.now(),
  level: 'tool',
  message: 'Reading file',
  ...over,
} as SubagentLogEntry);

// jsdom has no layout engine, and vitest.setup.ts is not wired into the
// config, so the auto-scroll the widget does while streaming needs a stub.
beforeAll(() => {
  if (typeof Element.prototype.scrollIntoView !== 'function') {
    Element.prototype.scrollIntoView = () => {};
  }
});

afterEach(cleanup);

describe('TaskToolWidget', () => {
  it('reads as Running while the subagent is still working', () => {
    render(<TaskToolWidget toolName="site_build" logs={[log({})]} isStreaming />);

    expect(screen.getByText('Running')).toBeInTheDocument();
    expect(screen.getByText('site build')).toBeInTheDocument();
    expect(screen.getByText('1 step so far…')).toBeInTheDocument();
  });

  it('summarises a clean run', () => {
    render(<TaskToolWidget toolName="site_build" logs={[log({}), log({ level: 'success' })]} />);

    expect(screen.getByText('Success')).toBeInTheDocument();
    expect(screen.getByText('2 steps, no errors.')).toBeInTheDocument();
  });

  it('fails the run when it ended on an error', () => {
    render(<TaskToolWidget
      toolName="site_build"
      logs={[log({}), log({ level: 'error', message: 'Widget not found' })]}
    />);

    expect(screen.getByText('Error')).toBeInTheDocument();
    expect(screen.getByText('2 steps, 1 error.')).toBeInTheDocument();
  });

  it('warns when an error was hit but the run carried on past it', () => {
    // An error mid-run that the agent recovered from is not a failed run, and
    // showing it as a clean success would hide that something went wrong.
    render(<TaskToolWidget
      toolName="site_build"
      logs={[log({ level: 'error', message: 'Retrying' }), log({ level: 'success' })]}
    />);

    expect(screen.getByText('Warning')).toBeInTheDocument();
    expect(screen.getByText('2 steps, 1 error.')).toBeInTheDocument();
  });

  it('collapses the log while keeping the summary visible', async () => {
    render(<TaskToolWidget toolName="site_build" logs={[log({ message: 'Reading file' })]} />);

    expect(screen.getByText('Reading file')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button'));

    expect(screen.queryByText('Reading file')).not.toBeInTheDocument();
    expect(screen.getByText('1 step, no errors.')).toBeInTheDocument();
  });
});
