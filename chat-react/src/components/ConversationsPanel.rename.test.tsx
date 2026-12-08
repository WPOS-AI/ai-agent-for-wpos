/**
 * Renaming a chat from the sidebar: pencil → type → Enter or tick saves and
 * drops straight back to the normal row (edit + delete icons). There is no
 * cancel X, and the input can't get stuck open when the save fails.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';

const updateConversation = vi.fn();
const chat = {
  conversations: [{ id: 'c1', title: 'New Chat', created_at: '', updated_at: '' }],
  currentConversation: null,
  isLoadingConversations: false,
  hasMoreConversations: false,
  deleteConversation: vi.fn(),
  startNewChat: vi.fn(),
  loadMoreConversations: vi.fn(),
  updateConversation,
  toggleFavorite: vi.fn(),
  usage: null,
  selectConversation: vi.fn(() => Promise.resolve()),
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

const startEditing = () => {
  fireEvent.click(screen.getByLabelText('Rename'));
  return screen.getByDisplayValue('New Chat') as HTMLInputElement;
};

beforeEach(() => {
  updateConversation.mockReset();
  updateConversation.mockResolvedValue(undefined);
});
afterEach(cleanup);

describe('renaming a chat', () => {
  it('shows only the tick while editing — no cancel X', () => {
    render(<ConversationsPanel />);
    startEditing();
    expect(screen.getByLabelText('Save name')).toBeInTheDocument();
    expect(screen.queryByLabelText('Delete')).toBeNull();
  });

  it('Enter saves and brings the edit/delete icons back', async () => {
    render(<ConversationsPanel />);
    const input = startEditing();
    fireEvent.change(input, { target: { value: 'Mouse kit page' } });
    fireEvent.keyDown(input, { key: 'Enter' });

    expect(updateConversation).toHaveBeenCalledWith('c1', { title: 'Mouse kit page' });
    await waitFor(() => expect(screen.getByLabelText('Rename')).toBeInTheDocument());
    expect(screen.getByLabelText('Delete')).toBeInTheDocument();
  });

  it('the tick saves too', () => {
    render(<ConversationsPanel />);
    const input = startEditing();
    fireEvent.change(input, { target: { value: 'Mouse kit page' } });
    fireEvent.click(screen.getByLabelText('Save name'));
    expect(updateConversation).toHaveBeenCalledWith('c1', { title: 'Mouse kit page' });
  });

  it('closes the input even when the save fails', async () => {
    updateConversation.mockRejectedValue(new Error('Conversation not found'));
    render(<ConversationsPanel />);
    const input = startEditing();
    fireEvent.change(input, { target: { value: 'Mouse kit page' } });
    fireEvent.keyDown(input, { key: 'Enter' });
    await waitFor(() => expect(screen.getByLabelText('Rename')).toBeInTheDocument());
  });

  it('an unchanged or empty name just closes without a request', () => {
    render(<ConversationsPanel />);
    fireEvent.keyDown(startEditing(), { key: 'Enter' });
    const input = startEditing();
    fireEvent.change(input, { target: { value: '   ' } });
    fireEvent.keyDown(input, { key: 'Enter' });
    expect(updateConversation).not.toHaveBeenCalled();
  });
});
