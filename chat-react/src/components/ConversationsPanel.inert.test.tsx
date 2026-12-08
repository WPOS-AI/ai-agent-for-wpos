/**
 * The sidebar keeps both layouts mounted (expanded list, collapsed icon strip)
 * and fades between them. The hidden one must be inert, not just aria-hidden,
 * or Tab still lands on its buttons while it is invisible.
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { cleanup, render } from '@testing-library/react';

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
const layout = vi.hoisted(() => ({ conversationsOpen: true }));

vi.mock('../context/ChatContext', () => ({ useChat: () => chat, DEMO_MODE: false }));
vi.mock('../context/LayoutContext', () => ({
  useLayout: () => new Proxy(layout, {
    get: (t, p) => (p in t ? (t as Record<string | symbol, unknown>)[p] : () => undefined),
  }),
}));

import { ConversationsPanel } from './ConversationsPanel';

/** The two layers: the one shown and the one hidden. */
const layers = (root: HTMLElement) => {
  const all = Array.from(root.querySelectorAll<HTMLElement>('[aria-hidden]'))
    .filter(el => el.getAttribute('aria-hidden') === 'true' || el.getAttribute('aria-hidden') === 'false')
    .filter(el => el.style.position === 'absolute');
  return {
    shown: all.filter(el => el.getAttribute('aria-hidden') === 'false'),
    hidden: all.filter(el => el.getAttribute('aria-hidden') === 'true'),
  };
};

afterEach(cleanup);

describe('the hidden sidebar layer', () => {
  it.each([true, false])('is inert, and only it, when the sidebar is %s', (open) => {
    layout.conversationsOpen = open;
    const { container } = render(<ConversationsPanel />);
    const { shown, hidden } = layers(container);
    expect(shown).toHaveLength(1);
    expect(hidden).toHaveLength(1);
    expect(hidden[0]).toHaveAttribute('inert');
    expect(shown[0]).not.toHaveAttribute('inert');
  });
});
