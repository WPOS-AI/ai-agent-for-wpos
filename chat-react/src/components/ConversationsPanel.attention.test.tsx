/**
 * Background-chat flags in the sidebar: a running chat shows a spinner, one that
 * asked a question a hand, one that finished a tick. A chat with no state shows
 * none of them.
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { cleanup, render, screen } from '@testing-library/react';

const chat = {
  conversations: [
    { id: 'run', title: 'Running chat', created_at: '', updated_at: '' },
    { id: 'ask', title: 'Asking chat', created_at: '', updated_at: '' },
    { id: 'done', title: 'Done chat', created_at: '', updated_at: '' },
    { id: 'idle', title: 'Idle chat', created_at: '', updated_at: '' },
  ],
  currentConversation: null,
  isLoadingConversations: false,
  hasMoreConversations: false,
  deleteConversation: vi.fn(),
  startNewChat: vi.fn(),
  loadMoreConversations: vi.fn(),
  updateConversation: vi.fn(),
  toggleFavorite: vi.fn(),
  usage: null,
  selectConversation: vi.fn(() => Promise.resolve()),
  processingConversationId: null as string | null,
  conversationAttention: { run: 'running', ask: 'question', done: 'done' } as Record<string, string>,
};

vi.mock('../context/ChatContext', () => ({
  useChat: () => chat,
  DEMO_MODE: false,
}));
vi.mock('../context/LayoutContext', () => ({
  useLayout: () => new Proxy({ conversationsOpen: true }, {
    get: (t, p) => (p in t ? (t as Record<string | symbol, unknown>)[p] : () => undefined),
  }),
}));

import { ConversationsPanel } from './ConversationsPanel';

afterEach(cleanup);

describe('sidebar chat flags', () => {
  it('shimmers the running chat, marks a question and a finished chat, leaves idle alone', () => {
    render(<ConversationsPanel />);
    // Running: the title animates like the "thinking" label.
    expect(screen.getByText('Running chat').style.animation).toContain('wpos-shimmer-text');
    expect(screen.getByText('Idle chat').style.animation).toBe('');
    // Same status language in the list and the closed strip: hand / dots, no tick.
    expect(screen.getAllByLabelText('Waiting for your answer').length).toBeGreaterThan(0);
    expect(screen.getAllByLabelText('Working').length).toBeGreaterThan(0);
    const done = screen.getAllByLabelText('Task completed');
    expect(done.length).toBeGreaterThan(0);
    done.forEach((el) => expect(el.querySelector('svg')).toBeNull());
  });

  it('lists no chats on the closed sidebar strip', () => {
    render(<ConversationsPanel />);
    // The strip used to label one icon per chat with its title; now only the list rows carry it.
    expect(screen.queryByLabelText('Running chat')).toBeNull();
    expect(screen.queryByLabelText('Asking chat')).toBeNull();
  });
});
