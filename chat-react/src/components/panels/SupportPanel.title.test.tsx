/**
 * Pins that an open ticket does not repeat its title as a heading above the
 * thread. The title is already the first line of the opening message bubble
 * (openingMessage) and the row in the ticket list, so a third copy between the
 * Bug / Open chips and the bubble only read as noise.
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';

const TICKET = {
  id: 't1',
  title: 'Checkout button does nothing',
  description: '',
  type: 'bug',
  status: 'open',
  created_at: '2026-10-18T00:11:00Z',
  updated_at: '2026-10-18T00:11:00Z',
};

vi.mock('../../services/api', () => ({
  ticketsApi: {
    getCachedTickets: () => [TICKET],
    listCached: vi.fn(async () => ({ tickets: [TICKET] })),
    setCachedTickets: vi.fn(),
    get: vi.fn(async () => ({ ticket: TICKET, responses: [], attachments: [] })),
    markRead: vi.fn(async () => {}),
    addResponse: vi.fn(),
  },
}));
vi.mock('../../context/ChatContext', () => ({
  useChat: () => ({ resetTicketUnreadCount: () => {} }),
}));
vi.mock('../../context/LayoutContext', () => ({
  useLayout: () => ({ setActiveRightPanel: () => {} }),
}));
vi.mock('../../hooks/useSubPermission', () => ({ useSubPermission: () => true }));

import { SupportPanel } from './SupportPanel';

// jsdom has no scrollIntoView; the panel scrolls the thread end into view.
Element.prototype.scrollIntoView = () => {};

afterEach(cleanup);

describe('SupportPanel ticket detail', () => {
  it('shows the title in the list row and the opening bubble only, not as a heading', async () => {
    render(<SupportPanel />);
    fireEvent.click(screen.getByText(TICKET.title));
    // The reply box only renders once the ticket detail has loaded.
    await screen.findByPlaceholderText(/type a reply/i);
    // List row + opening bubble. A heading above the thread would make it 3.
    expect(screen.getAllByText(TICKET.title)).toHaveLength(2);
  });
});
