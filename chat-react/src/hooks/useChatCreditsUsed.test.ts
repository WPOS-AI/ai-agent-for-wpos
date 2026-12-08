import { act, renderHook, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';

const api = vi.hoisted(() => ({ creditsUsed: vi.fn<(id: string) => Promise<number>>() }));
vi.mock('../services/api', () => ({ conversationsApi: api }));

import { formatCreditsUsed, useChatCreditsUsed } from './useChatCreditsUsed';

afterEach(() => { api.creditsUsed.mockReset(); vi.useRealTimers(); });

describe('formatCreditsUsed', () => {
  it('reads as credits used, with thousands separators and no dollar sign', () => {
    expect(formatCreditsUsed(1240)).toBe('1,240 credits used');
    expect(formatCreditsUsed(1_000_000)).toBe('1,000,000 credits used');
    expect(formatCreditsUsed(0)).toBe('0 credits used');
    expect(formatCreditsUsed(1)).toBe('1 credit used');
    expect(formatCreditsUsed(1240)).not.toContain('$');
  });

  it('never shows a fraction or a negative', () => {
    expect(formatCreditsUsed(12.6)).toBe('13 credits used');
    expect(formatCreditsUsed(-5)).toBe('0 credits used');
  });
});

describe('useChatCreditsUsed', () => {
  it('shows the ledger figure the backend returns for this chat, as is', async () => {
    // The backend sums this chat's ledger debits and refunds to 1240.
    api.creditsUsed.mockResolvedValue(1240);
    const { result } = renderHook(() => useChatCreditsUsed('conv_abc', null));
    await waitFor(() => expect(result.current).toBe(1240));
    expect(api.creditsUsed).toHaveBeenCalledWith('conv_abc');
    expect(formatCreditsUsed(result.current!)).toBe('1,240 credits used');
  });

  it('re-reads the ledger after a turn ends and again once it settles', async () => {
    vi.useFakeTimers();
    api.creditsUsed.mockResolvedValue(100);
    const { rerender } = renderHook(({ k }) => useChatCreditsUsed('conv_abc', k), { initialProps: { k: 1 } });
    expect(api.creditsUsed).toHaveBeenCalledTimes(1);
    rerender({ k: 2 }); // a new usage_update
    expect(api.creditsUsed).toHaveBeenCalledTimes(2);
    await act(async () => { vi.advanceTimersByTime(3000); });
    expect(api.creditsUsed).toHaveBeenCalledTimes(3);
  });

  it('reads nothing without a chat', () => {
    const { result } = renderHook(() => useChatCreditsUsed(null, null));
    expect(result.current).toBeNull();
    expect(api.creditsUsed).not.toHaveBeenCalled();
  });
});
