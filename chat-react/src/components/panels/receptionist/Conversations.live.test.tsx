/**
 * Site Agents -> Conversations stays current.
 *
 * Reported: the list was fetched once, so a new chat (or a new message on one) only showed after reloading the page, and there
 * was no refresh control. It now has a Refresh button, looks again every 15 seconds while the tab is visible, and again when
 * the tab is shown or focused; older pages already loaded stay.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';

const conversations = vi.fn();
vi.mock('../../../services/receptionistApi', () => ({
  receptionistApi: { conversations: (...a: unknown[]) => conversations(...a), conversation: vi.fn() },
  errorText: (_e: unknown, f: string) => f,
}));
vi.mock('../../../services/chatInputBus', () => ({ chatInputBus: {} }));
vi.mock('../../../i18n/react', () => {
  const t = (k: string, v?: Record<string, unknown>) => (v ? `${k}:${JSON.stringify(v)}` : k);
  return { useT: () => ({ t }) };
});

import { Conversations, mergeNewest } from './sections';

const row = (id: string, at: string, q = id) => ({ id, first_question: q, messages: 2, last_message_at: at, outcome: 'answered', is_test: false, needs_review: false }) as never;

beforeEach(() => { vi.useFakeTimers(); conversations.mockReset(); });
afterEach(() => { cleanup(); vi.useRealTimers(); });

const flush = async () => { await act(async () => { await Promise.resolve(); await Promise.resolve(); }); };

describe('Conversations list', () => {
  it('loads once, then shows a chat that arrives later, on its own', async () => {
    conversations.mockResolvedValueOnce({ conversations: [row('a', '2026-11-11T10:00:00Z', 'hi there')] });
    render(<Conversations />);
    await flush();
    expect(screen.getByText('hi there')).toBeInTheDocument();
    conversations.mockResolvedValue({ conversations: [row('b', '2026-11-11T10:05:00Z', 'new visitor'), row('a', '2026-11-11T10:00:00Z', 'hi there')] });
    await act(async () => { vi.advanceTimersByTime(15_000); });
    await flush();
    expect(screen.getByText('new visitor')).toBeInTheDocument();
    expect(screen.getByText('hi there')).toBeInTheDocument();
  });

  it('has a Refresh button that fetches again', async () => {
    conversations.mockResolvedValue({ conversations: [row('a', '2026-11-11T10:00:00Z')] });
    render(<Conversations />);
    await flush();
    const before = conversations.mock.calls.length;
    fireEvent.click(screen.getByRole('button', { name: /receptionist\.conv\.refresh/ }));
    await flush();
    expect(conversations.mock.calls.length).toBe(before + 1);
  });

  it('a failed background refresh leaves the list and shows no error', async () => {
    conversations.mockResolvedValueOnce({ conversations: [row('a', '2026-11-11T10:00:00Z', 'hi there')] });
    render(<Conversations />);
    await flush();
    conversations.mockRejectedValue(new Error('offline'));
    await act(async () => { vi.advanceTimersByTime(15_000); });
    await flush();
    expect(screen.getByText('hi there')).toBeInTheDocument();
    expect(screen.queryByText('receptionist.error.generic')).toBeNull();
  });

  it('does not poll while the tab is hidden', async () => {
    conversations.mockResolvedValue({ conversations: [row('a', '2026-11-11T10:00:00Z')] });
    render(<Conversations />);
    await flush();
    const before = conversations.mock.calls.length;
    Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'hidden' });
    await act(async () => { vi.advanceTimersByTime(45_000); });
    expect(conversations.mock.calls.length).toBe(before);
    Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'visible' });
  });
});

describe('mergeNewest', () => {
  it('puts fresh rows first, replaces the ones it also has, and keeps older rows already loaded', () => {
    const merged = mergeNewest(
      [row('a', '2026-11-11T10:00:00Z', 'old text'), row('z', '2026-11-10T09:00:00Z')],
      [row('b', '2026-11-11T10:05:00Z'), row('a', '2026-11-11T10:01:00Z', 'new text')],
    );
    expect(merged.map((r) => r.id)).toEqual(['b', 'a', 'z']);
    expect(merged[1].first_question).toBe('new text');
  });

  it('an empty answer keeps what is shown; no list yet takes the answer', () => {
    const cur = [row('a', '2026-11-11T10:00:00Z')];
    expect(mergeNewest(cur, [])).toBe(cur);
    expect(mergeNewest(null, cur)).toBe(cur);
  });
});
