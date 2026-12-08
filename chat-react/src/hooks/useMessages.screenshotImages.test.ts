/**
 * Pins the WS-frame → ToolUse hop for screenshot images: the backend puts the
 * capture on the tool_result frame as `images`, and the tool card reads it off
 * `ToolUse.resultImages`. This is the join between those two halves.
 */
import { describe, expect, it } from 'vitest';
import { act, renderHook } from '@testing-library/react';
import { useMessages } from '@/hooks/useMessages';
import type { StreamEventMessage, ToolResultMessage } from '@/types';

/** The frame shape claudeService emits for a browser screenshot. */
const FRAME = {
  type: 'tool_result',
  toolId: 'toolu_probe',
  result: '### Result\n- [Screenshot of viewport](audit-home.jpeg)',
  images: [{ media_type: 'image/jpeg', data: 'QUJDREVG' }],
  isError: false,
  tool_name: 'mcp__playwright__browser_take_screenshot',
} as unknown as ToolResultMessage;

/** The two stream events that put a running tool on the assistant message. */
const MESSAGE_START = {
  type: 'stream_event',
  event: { type: 'message_start', message: { id: 'msg_probe', model: 'claude-opus-5' } },
} as unknown as StreamEventMessage;

const TOOL_START = {
  type: 'stream_event',
  event: {
    type: 'content_block_start',
    content_block: {
      type: 'tool_use',
      id: 'toolu_probe',
      name: 'mcp__playwright__browser_take_screenshot',
    },
  },
} as unknown as StreamEventMessage;

function toolFrom(result: ReturnType<typeof renderHook<ReturnType<typeof useMessages>, unknown>>['result']) {
  const assistant = result.current.messages.find((m) => m.role === 'assistant');
  return assistant?.tools?.find((t) => t.id === 'toolu_probe');
}

describe('useMessages — screenshot images on tool_result', () => {
  it('normalises the frame images onto the tool as data URLs', () => {
    const { result } = renderHook(() => useMessages());

    act(() => { result.current.handleStreamEvent(MESSAGE_START); });
    act(() => { result.current.handleStreamEvent(TOOL_START); });
    act(() => { result.current.handleToolResult(FRAME); });

    const tool = toolFrom(result);
    expect(tool?.resultImages).toEqual(['data:image/jpeg;base64,QUJDREVG']);
    expect(tool?.status).toBe('success');
    // The text result is untouched.
    expect(tool?.result).toContain('Screenshot of viewport');
  });

  it('carries images through a result that lands before its tool', () => {
    const { result } = renderHook(() => useMessages());

    // Result first — nothing to attach it to yet.
    act(() => { result.current.handleStreamEvent(MESSAGE_START); });
    act(() => { result.current.handleToolResult(FRAME); });
    act(() => { result.current.handleStreamEvent(TOOL_START); });

    expect(toolFrom(result)?.resultImages).toEqual(['data:image/jpeg;base64,QUJDREVG']);
  });

  it('leaves resultImages unset for a frame with no images', () => {
    const { result } = renderHook(() => useMessages());

    act(() => { result.current.handleStreamEvent(MESSAGE_START); });
    act(() => { result.current.handleStreamEvent(TOOL_START); });
    act(() => {
      result.current.handleToolResult({ ...FRAME, images: undefined } as unknown as ToolResultMessage);
    });

    expect(toolFrom(result)?.resultImages).toBeUndefined();
  });
});
