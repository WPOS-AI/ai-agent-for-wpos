import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, renderHook } from '@testing-library/react';
import { useMessages } from './useMessages';
import type { StreamEventMessage } from '../types';

describe('streaming while a user steers the active turn', () => {
  beforeEach(() => vi.useFakeTimers());
  afterEach(() => vi.useRealTimers());

  function setup() {
    const { result } = renderHook(() => useMessages());
    const event = (value: StreamEventMessage['event']) => act(() => {
      result.current.handleStreamEvent({ type: 'stream_event', event: value });
    });
    const flush = () => act(() => { vi.advanceTimersByTime(20); });
    const steer = (text: string) => act(() => {
      result.current.addUserMessage(text, undefined, { steerState: 'queued' });
    });
    const assistant = () => result.current.messages.find(m => m.role === 'assistant')!;
    event({ type: 'message_start', message: { id: 'codex-turn', role: 'assistant', model: 'gpt-6-astra' } });
    return { result, event, flush, steer, assistant };
  }

  it('keeps text visible after repeated steers without another message_start', () => {
    const { result, event, flush, steer, assistant } = setup();
    event({ type: 'content_block_start', content_block: { type: 'text', text: '' } });
    event({ type: 'content_block_delta', delta: { type: 'text_delta', text: 'Before. ' } });
    flush();
    steer('Change direction');
    steer('And keep it short');
    event({ type: 'content_block_delta', delta: { type: 'text_delta', text: 'After steering.' } });
    flush();
    expect(assistant().content).toBe('Before. After steering.');
    expect(result.current.messages.filter(m => m.role === 'user').map(m => m.content))
      .toEqual(['Change direction', 'And keep it short']);
    event({ type: 'message_stop' });
    expect(assistant().isStreaming).toBe(false);
  });

  it('flushes a pending text delta when the block stops after a steer', () => {
    const { event, steer, assistant } = setup();
    event({ type: 'content_block_start', content_block: { type: 'text', text: '' } });
    steer('Follow-up');
    event({ type: 'content_block_delta', delta: { type: 'text_delta', text: 'Still working' } });
    event({ type: 'content_block_stop' });
    expect(assistant().content).toBe('Still working');
  });

  it('renders new tools and partial inputs after steering, then attaches their outcome', () => {
    const { result, event, flush, steer, assistant } = setup();
    steer('Read the page first');
    event({ type: 'content_block_start', content_block: { type: 'tool_use', id: 'read', name: 'mcp__wp__get_page' } });
    event({ type: 'content_block_delta', delta: { type: 'input_json_delta', partial_json: '{"page_id":42}' } });
    flush();
    expect(assistant().tools?.[0]?.input).toEqual({ page_id: 42 });
    steer('Then stop');
    event({ type: 'content_block_stop' });
    act(() => result.current.handleToolResult({ type: 'tool_result', toolId: 'read', result: 'Page found', isError: false }));
    expect(assistant().tools?.[0]).toMatchObject({ status: 'success', result: 'Page found', isStreaming: false });
  });

  it('settles the original bubble on message_stop even when the last bubble is a steer', () => {
    const { event, steer, assistant } = setup();
    steer('Follow-up');
    event({ type: 'content_block_delta', delta: { type: 'text_delta', text: 'Final response' } });
    event({ type: 'message_stop' });
    expect(assistant()).toMatchObject({ content: 'Final response', isStreaming: false });
  });

  it('shows command output while running after steering and ignores late progress after completion', () => {
    const { result, event, steer, assistant } = setup();
    event({ type: 'content_block_start', content_block: { type: 'tool_use', id: 'cmd', name: 'Bash' } });
    event({ type: 'content_block_stop' });
    steer('Keep going');
    act(() => result.current.handleToolResult({ type: 'tool_result', toolId: 'cmd', partial: true, result: 'Building 25%' }));
    expect(assistant().tools?.[0]).toMatchObject({ status: 'running', result: 'Building 25%' });
    act(() => result.current.handleToolResult({ type: 'tool_result', toolId: 'cmd', result: 'Done' }));
    act(() => result.current.handleToolResult({ type: 'tool_result', toolId: 'cmd', partial: true, result: 'late' }));
    expect(assistant().tools?.[0]).toMatchObject({ status: 'success', result: 'Done' });
  });
  for (const state of ['not_delivered', 'unconfirmed', 'next_turn'] as const) {
    it(`${state} does not merge a new reply into the preceding answer`, () => {
      const {result,event} = setup();
      act(() => result.current.addUserMessage('follow-up',undefined,{steerState:state}));
      event({type:'message_start',message:{id:'new-answer',role:'assistant',model:'fixture'}});
      expect(result.current.messages.filter(m => m.role==='assistant')).toHaveLength(2);
    });
  }

});
