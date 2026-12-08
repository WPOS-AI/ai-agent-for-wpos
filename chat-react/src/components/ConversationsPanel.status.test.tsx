/**
 * Sidebar chat list: status ordering (working / waiting for an
 * answer → just finished → the rest), `?` on the open chat while its question is
 * unanswered, and the title search.
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';

const chat = vi.hoisted(() => ({
  conversations: [
    { id: 'a', title: 'Alpha', created_at: '', updated_at: '' },
    { id: 'b', title: 'Bravo', created_at: '', updated_at: '' },
    { id: 'c', title: 'Charlie', created_at: '', updated_at: '' },
    { id: 'd', title: 'Delta', created_at: '', updated_at: '' },
  ],
  currentConversation: { id: 'a' } as { id: string } | null,
  isLoadingConversations: false,
  hasMoreConversations: false,
  deleteConversation: vi.fn(),
  startNewChat: vi.fn(),
  loadMoreConversations: vi.fn(),
  updateConversation: vi.fn(),
  toggleFavorite: vi.fn(),
  usage: null,
  selectConversation: vi.fn(() => Promise.resolve()),
  credits: { credits: 5000, plan: 'pro' },
  conversationAttention: {} as Record<string, 'question' | 'done' | 'running' | 'error'>,
  processingConversationId: null as string | null,
}));

vi.mock('../context/ChatContext', () => ({
  useChat: () => chat,
  DEMO_MODE: false,
}));
vi.mock('../context/LayoutContext', () => ({
  useLayout: () => new Proxy({ conversationsOpen: true }, {
    get: (t, p) => (p in t ? (t as Record<string | symbol, unknown>)[p] : () => undefined),
  }),
}));

const listMock = vi.hoisted(() => vi.fn());
vi.mock('../services/api', async (orig) => {
  const mod = await orig<typeof import('../services/api')>();
  return { ...mod, conversationsApi: { ...mod.conversationsApi, searchContent: listMock } };
});

import { ConversationsPanel } from './ConversationsPanel';
import { questionPresenceBus } from '../services/questionPresenceBus';

const listTitles = () =>
  Array.from(document.querySelectorAll('[data-chat-row]')).map((r) => r.textContent?.trim());

afterEach(() => {
  cleanup();
  chat.conversationAttention = {};
  chat.processingConversationId = null;
  chat.currentConversation = { id: 'a' };
});

describe('sidebar chat list', () => {
  it('shows a red error instead of a completion tick for a failed chat in both views', () => {
    chat.conversationAttention = { a: 'error' };
    chat.currentConversation = { id: 'b' }; // the strip only flags background chats
    render(<ConversationsPanel />);
    const icons = screen.getAllByLabelText('Chat failed');
    expect(icons).toHaveLength(2);
    expect(screen.queryByLabelText('Task completed')).toBeNull();
  });

  it('keeps server order and shows titles without numbering', () => {
    render(<ConversationsPanel />);
    expect(listTitles()).toEqual(['Alpha', 'Bravo', 'Charlie', 'Delta']);
  });

  it('orders working / waiting first, then just finished, then the rest', () => {
    chat.conversationAttention = { d: 'done', c: 'question', b: 'running' };
    render(<ConversationsPanel />);
    expect(listTitles()).toEqual(['Bravo', 'Charlie', 'Delta', 'Alpha']);
  });

  it('puts the chat being processed on top even when it also carries an old tick', () => {
    chat.conversationAttention = { c: 'done' };
    chat.processingConversationId = 'c';
    render(<ConversationsPanel />);
    expect(listTitles()[0]).toBe('Charlie');
  });

  it('does not flag the open chat as waiting; only background chats get the ? hand', () => {
    chat.currentConversation = { id: 'c' };
    chat.conversationAttention = { c: 'question' };
    const release = questionPresenceBus.register();
    try {
      render(<ConversationsPanel />);
      expect(screen.queryAllByLabelText(/Waiting for your answer/).length).toBe(0);
    } finally {
      act(() => release());
    }
  });

  it('replaces the task list with the results panel while searching and restores it after', () => {
    render(<ConversationsPanel />);
    const input = screen.getByPlaceholderText('Search');
    fireEvent.change(input, { target: { value: 'ch' } });
    expect(listTitles()).toEqual([]);
    expect(document.querySelector('[data-search-results]')).toBeTruthy();
    fireEvent.change(input, { target: { value: '' } });
    expect(listTitles()).toEqual(['Alpha', 'Bravo', 'Charlie', 'Delta']);
    expect(document.querySelector('[data-search-results]')).toBeNull();
  });

  it('shows message-snippet results with the match highlighted and opens the chat on click', async () => {
    vi.useFakeTimers();
    listMock.mockResolvedValue({ results: [
      { id: 'd', title: 'Delta', last_message_at: '2026-11-13T10:00:00Z', matching_content: 'Hey, I created the Shutterstock app for beta. Please send it.' },
    ] });
    render(<ConversationsPanel />);
    const input = screen.getByPlaceholderText('Search');
    fireEvent.focus(input);
    fireEvent.change(input, { target: { value: 'shutterstock' } });
    await act(async () => { await vi.advanceTimersByTimeAsync(400); });
    expect(listMock).toHaveBeenCalledWith('shutterstock');
    const hit = document.querySelector('[data-search-hit]') as HTMLElement;
    expect(hit).toBeTruthy();
    expect(hit.querySelector('mark')?.textContent?.toLowerCase()).toBe('shutterstock');
    expect(hit.textContent).toContain('Delta');
    fireEvent.click(hit);
    expect(chat.selectConversation).toHaveBeenCalledWith('d');
    expect((input as HTMLInputElement).value).toBe('');
    vi.useRealTimers();
  });

  it('does not search for a single character and survives a failed search', async () => {
    vi.useFakeTimers();
    listMock.mockClear();
    listMock.mockRejectedValue(new Error('boom'));
    render(<ConversationsPanel />);
    const input = screen.getByPlaceholderText('Search');
    fireEvent.focus(input);
    fireEvent.change(input, { target: { value: 'c' } });
    await act(async () => { await vi.advanceTimersByTimeAsync(400); });
    expect(listMock).not.toHaveBeenCalled();
    fireEvent.change(input, { target: { value: 'ch' } });
    await act(async () => { await vi.advanceTimersByTimeAsync(400); });
    expect(document.querySelector('[data-search-hit]')).toBeNull();
    expect(document.querySelector('[data-search-results]')?.textContent).toContain('Nothing matches that.');
    vi.useRealTimers();
  });

  it('navigates results with the keyboard, opens with Enter and closes with Escape', async () => {
    vi.useFakeTimers();
    listMock.mockResolvedValue({ results: [
      { id: 'b', title: 'Bravo', matching_content: 'alpha one' },
      { id: 'c', title: 'Charlie', matching_content: 'alpha two' },
    ] });
    render(<ConversationsPanel />);
    const input = screen.getByPlaceholderText('Search');
    fireEvent.focus(input);
    fireEvent.change(input, { target: { value: 'alpha' } });
    await act(async () => { await vi.advanceTimersByTimeAsync(400); });
    fireEvent.keyDown(input, { key: 'ArrowDown' });
    fireEvent.keyDown(input, { key: 'Enter' });
    expect(chat.selectConversation).toHaveBeenCalledWith('c');
    fireEvent.change(input, { target: { value: 'alpha' } });
    await act(async () => { await vi.advanceTimersByTimeAsync(400); });
    fireEvent.keyDown(input, { key: 'Escape' });
    expect((input as HTMLInputElement).value).toBe('');
    expect(document.querySelector('[data-search-results]')).toBeNull();
    vi.useRealTimers();
  });

  it('says so when nothing matches', async () => {
    vi.useFakeTimers();
    listMock.mockResolvedValue({ results: [] });
    render(<ConversationsPanel />);
    const input = screen.getByPlaceholderText('Search');
    fireEvent.focus(input);
    fireEvent.change(input, { target: { value: 'zzzz' } });
    await act(async () => { await vi.advanceTimersByTimeAsync(400); });
    expect(document.querySelector('[data-search-results]')?.textContent).toContain('Nothing matches that.');
    vi.useRealTimers();
  });
});
