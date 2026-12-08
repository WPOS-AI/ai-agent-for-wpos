/**
 * Hovering the sidebar's panel icon says what a click will do: "Open
 * sidebar" on the collapsed rail, "Close sidebar" in the expanded
 * header. The tooltip hides on press, so the click that swaps the layers
 * never leaves the old label stuck on screen.
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';

const chat = {
  conversations: [{ id: 'c1', title: 'New Chat', created_at: '', updated_at: '' }],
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
};
const layout = vi.hoisted(() => ({ conversationsOpen: false }));

vi.mock('../context/ChatContext', () => ({ useChat: () => chat, DEMO_MODE: false }));
vi.mock('../context/LayoutContext', () => ({
  useLayout: () => new Proxy(layout, {
    get: (t, p) => (p in t ? (t as Record<string | symbol, unknown>)[p] : () => undefined),
  }),
}));

import { ConversationsPanel } from './ConversationsPanel';

/** The tooltip trigger wrapping the control with this aria-label. */
const trigger = (ariaLabel: string) =>
  (document.querySelector(`[aria-label="${ariaLabel}"]`) as HTMLElement).parentElement as HTMLElement;

afterEach(cleanup);

describe('the sidebar panel icon tooltip', () => {
  it('collapsed: hovering the rail icon shows "Open sidebar"', () => {
    layout.conversationsOpen = false;
    render(<ConversationsPanel />);
    expect(screen.queryByText('Open sidebar')).toBeNull();
    fireEvent.mouseEnter(trigger('Open sidebar'));
    expect(screen.getByText('Open sidebar')).toBeInTheDocument();
    fireEvent.mouseLeave(trigger('Open sidebar'));
    expect(screen.queryByText('Open sidebar')).toBeNull();
  });

  it('expanded: hovering the header icon shows "Close sidebar"', () => {
    layout.conversationsOpen = true;
    render(<ConversationsPanel />);
    fireEvent.mouseEnter(trigger('Toggle panel'));
    expect(screen.getByText('Close sidebar')).toBeInTheDocument();
  });

  it('hides on press, so the toggle click leaves no stale label', () => {
    layout.conversationsOpen = false;
    render(<ConversationsPanel />);
    fireEvent.mouseEnter(trigger('Open sidebar'));
    expect(screen.getByText('Open sidebar')).toBeInTheDocument();
    fireEvent.mouseDown(trigger('Open sidebar'));
    expect(screen.queryByText('Open sidebar')).toBeNull();
  });
});
