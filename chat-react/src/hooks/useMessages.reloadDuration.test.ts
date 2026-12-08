import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, renderHook } from '@testing-library/react';
import { useMessages } from './useMessages';
import type { ResultMessage } from '../types';

/**
 * A page reload mid-run: the turn keeps going on the backend, but this client never saw it
 * start (no start time) and the final result can arrive without a duration. The finished reply
 * must still carry its "Worked for …" duration, measured from the turn's own user message.
 */
describe('result after a reload mid-run', () => {
  const NOW = 1_800_000_000_000;
  beforeEach(() => { vi.useFakeTimers(); vi.setSystemTime(NOW); });
  afterEach(() => vi.useRealTimers());

  function reloaded(userAgoMs: number) {
    const { result } = renderHook(() => useMessages());
    act(() => {
      result.current.setMessages([
        { id: 'u1', role: 'user', content: 'make a page', timestamp: NOW - userAgoMs } as any,
        { id: 'a1', role: 'assistant', content: 'Done.', timestamp: NOW - 1000, isStreaming: true } as any,
      ]);
    });
    return result;
  }
  const assistantStats = (result: ReturnType<typeof reloaded>) =>
    (result.current.messages.find((m) => m.role === 'assistant')?.metadata?.stats ?? {}) as { durationMs?: number };

  it('stamps the time since the user message when the result has no duration', () => {
    const result = reloaded(65_000);
    act(() => result.current.handleResult({ type: 'result' } as ResultMessage));
    expect(assistantStats(result).durationMs).toBe(65_000);
  });

  it("prefers the backend's own duration when it sends one", () => {
    const result = reloaded(65_000);
    act(() => result.current.handleResult({ type: 'result', duration_ms: 7_000 } as ResultMessage));
    expect(assistantStats(result).durationMs).toBe(7_000);
  });

  it('stamps nothing when there is no user message to measure from', () => {
    const { result } = renderHook(() => useMessages());
    act(() => {
      result.current.setMessages([{ id: 'a1', role: 'assistant', content: 'Hi', timestamp: NOW - 1000, isStreaming: true } as any]);
    });
    act(() => result.current.handleResult({ type: 'result' } as ResultMessage));
    expect(assistantStats(result).durationMs).toBeUndefined();
  });
});
