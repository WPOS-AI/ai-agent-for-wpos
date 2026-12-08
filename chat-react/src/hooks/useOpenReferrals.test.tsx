/**
 * The gift card and the out-of-credits action open Settings → Referrals by
 * EVENT, because on the empty screen the right panel is not mounted and only
 * App owns the state that reveals it. Setting layout state alone looked right
 * in a unit test and did nothing in the real plugin — this pins the event.
 */
import { describe, expect, it, vi } from 'vitest';
import { renderHook } from '@testing-library/react';
import { OPEN_REFERRALS_EVENT, useOpenReferrals } from './useOpenReferrals';

describe('useOpenReferrals', () => {
  it('fires the reveal event, then the caller’s afterOpen', () => {
    const order: string[] = [];
    const listener = () => order.push('event');
    window.addEventListener(OPEN_REFERRALS_EVENT, listener);
    const afterOpen = vi.fn(() => order.push('after'));
    const { result } = renderHook(() => useOpenReferrals(afterOpen));
    result.current();
    window.removeEventListener(OPEN_REFERRALS_EVENT, listener);
    expect(order).toEqual(['event', 'after']);
  });
});
