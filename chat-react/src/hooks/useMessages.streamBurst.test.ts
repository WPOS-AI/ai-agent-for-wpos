import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, renderHook } from '@testing-library/react';
import { useMessages } from './useMessages';
import { stripTodosBlock } from '../utils/todosBlock';
import type { StreamEventMessage } from '../types';

/**
 * Several stream events regularly arrive in ONE burst — the previous round's
 * message_stop, the next round's message_start and its first text deltas —
 * before React renders. The continuation seed for message_start used to be
 * written inside the (deferred) setMessages updater, so it ran AFTER those
 * deltas and overwrote them: the round's first words vanished. On a trial site
 * that cut the opening ```todos fence off a task list (raw JSON shown as a
 * paragraph, the closing fence then opening a code block around the prose) and
 * started another paragraph mid-sentence.
 */
describe('useMessages — events delivered in one burst before a render', () => {
  beforeEach(() => vi.useFakeTimers());
  afterEach(() => vi.useRealTimers());

  type Ev = StreamEventMessage['event'];
  const text = (t: string): Ev => ({ type: 'content_block_delta', delta: { type: 'text_delta', text: t } });
  const textStart: Ev = { type: 'content_block_start', content_block: { type: 'text', text: '' } };
  const toolStart = (id: string, name: string): Ev => ({ type: 'content_block_start', content_block: { type: 'tool_use', id, name } });
  const json = (partial: string): Ev => ({ type: 'content_block_delta', delta: { type: 'input_json_delta', partial_json: partial } });
  const stop: Ev = { type: 'content_block_stop' };
  const start = (id: string): Ev => ({ type: 'message_start', message: { id, role: 'assistant', model: 'claude-test' } });

  function setup() {
    const { result } = renderHook(() => useMessages());
    /** Dispatch events WITHOUT a render between them (one act = one batch). */
    const burst = (...events: Ev[]) => act(() => {
      for (const event of events) result.current.handleStreamEvent({ type: 'stream_event', event });
    });
    const assistants = () => result.current.messages.filter((m) => m.role === 'assistant');
    return { result, burst, assistants };
  }

  it('keeps the first deltas of a continuation round that arrive before the render', () => {
    const { burst, assistants } = setup();
    burst(
      start('msg_1'),
      textStart, text('Updating the address block.'), stop,
      toolStart('t1', 'mcp__wp__update_page'), json('{"id":3}'), stop,
      { type: 'message_stop' },
    );
    burst(
      start('msg_2'),
      textStart, text('I added an '), text('italic reminder line underneath.'), stop,
      { type: 'message_stop' },
    );

    expect(assistants()).toHaveLength(1);
    expect(assistants()[0].content).toBe(
      'Updating the address block.\n\nI added an italic reminder line underneath.',
    );
    expect(assistants()[0].isStreaming).toBe(false);
  });

  it('never leaks a ```todos block whose opening fence arrived in the same burst', () => {
    const { burst, assistants } = setup();
    burst(
      start('msg_1'),
      textStart, text('Let me look at the page.'), stop,
      { type: 'message_stop' },
    );
    burst(
      start('msg_2'),
      textStart,
      text('```todos\n'),
      text('{"todos":[{"content":"Find the privacy page","status":"in_progress"}]}\n```\n\n'),
      text('Found it — page 3, still a **draft**.'),
      stop,
    );

    const content = assistants()[0].content;
    expect(content).toContain('```todos\n{"todos"');
    const shown = stripTodosBlock(content);
    expect(shown, 'no raw task-list JSON in the displayed text').not.toContain('"todos"');
    expect(shown, 'no stray fence that would wrap the prose in a code block').not.toContain('```');
    expect(shown.split(/\n{2,}/)).toEqual(['Let me look at the page.', 'Found it — page 3, still a **draft**.']);
  });

  it('keeps the first deltas of a brand-new bubble that arrive before the render', () => {
    const { result, burst, assistants } = setup();
    act(() => { result.current.addUserMessage('make privacy page clean'); });
    burst(
      start('msg_1'),
      textStart, text('On it. '), text('Reading the page first.'),
    );
    expect(assistants()).toHaveLength(1);
    act(() => { vi.advanceTimersByTime(20); });
    expect(assistants()[0].content).toBe('On it. Reading the page first.');
  });

  it('settles the continued bubble when message_stop lands in the same burst as message_start', () => {
    const { burst, assistants } = setup();
    burst(
      start('msg_1'),
      textStart, text('First.'), stop,
      { type: 'message_stop' },
      start('msg_2'),
      textStart, text('Second.'), stop,
      { type: 'message_stop' },
    );
    expect(assistants()).toHaveLength(1);
    expect(assistants()[0]).toMatchObject({ id: 'msg_1', content: 'First.\n\nSecond.', isStreaming: false });
  });

  it('still opens a new bubble for a new prompt', () => {
    const { result, burst, assistants } = setup();
    burst(
      start('msg_1'),
      textStart, text('Done.'), stop, { type: 'message_stop' },
    );
    act(() => { result.current.addUserMessage('next'); });
    burst(
      start('msg_2'),
      textStart, text('Sure.'), stop, { type: 'message_stop' },
    );
    expect(assistants().map((m) => m.content)).toEqual(['Done.', 'Sure.']);
  });

  it('adopts a bubble a caller queued in the same tick (session_resume) and appends after its text', () => {
    const { result, burst, assistants } = setup();
    act(() => {
      result.current.setMessages((prev) => [
        ...prev,
        { id: 'msg_live', role: 'assistant', content: 'Resumed so far.', timestamp: Date.now(), isStreaming: true },
      ]);
      result.current.handleStreamEvent({ type: 'stream_event', event: start('msg_live') });
      result.current.handleStreamEvent({ type: 'stream_event', event: text(' And more.') });
    });
    act(() => { vi.advanceTimersByTime(20); });
    expect(assistants()).toHaveLength(1);
    expect(assistants()[0]).toMatchObject({ id: 'msg_live', content: 'Resumed so far. And more.' });
  });
});
