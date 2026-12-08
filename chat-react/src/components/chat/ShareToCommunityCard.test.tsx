import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { ShareToCommunityCard, resetShareStatusCache } from './ShareToCommunityCard';
import messageListSource from './MessageList.tsx?raw';

const getShareStatus = vi.fn();
vi.mock('../../services/api', () => ({ communityApi: { getShareStatus: (...a: unknown[]) => getShareStatus(...a) } }));

/** The card under a finished build: it names the page, opens the share flow with the right page and title, goes away when dismissed, and
 *  is not offered for a site that is already in the Community. */
describe('ShareToCommunityCard', () => {
  beforeEach(() => {
    (window as unknown as { wposConfig?: unknown }).wposConfig = { apiUrl: 'https://api.wpos.ai', siteUrl: 'https://shop.example.com', siteName: 'Shop' };
    window.sessionStorage.clear();
    resetShareStatusCache();
    getShareStatus.mockReset();
    getShareStatus.mockResolvedValue({ shared: false, state: null, template: false });
  });
  afterEach(() => { cleanup(); delete (window as unknown as { wposConfig?: unknown }).wposConfig; vi.restoreAllMocks(); });

  it('shows the site and a Share button; Share opens the share flow with the site and its name', async () => {
    const open = vi.spyOn(window, 'open').mockImplementation(() => null);
    render(<ShareToCommunityCard />);
    expect(await screen.findByText('Share this to the Community')).toBeDefined();
    expect(screen.getByText('Shop · shop.example.com')).toBeDefined();
    fireEvent.click(screen.getByRole('button', { name: 'Share' }));
    const u = new URL(String(open.mock.calls[0][0]));
    expect(u.pathname).toBe('/creators/inspiration');
    expect(u.searchParams.get('url')).toBe('https://shop.example.com/');
    expect(u.searchParams.get('title')).toBe('Shop');
  });

  it('a given page and title win over the site', async () => {
    const open = vi.spyOn(window, 'open').mockImplementation(() => null);
    render(<ShareToCommunityCard pageUrl="https://shop.example.com/pricing/" title="Pricing" />);
    fireEvent.click(await screen.findByRole('button', { name: 'Share' }));
    const u = new URL(String(open.mock.calls[0][0]));
    expect(u.searchParams.get('url')).toBe('https://shop.example.com/pricing/');
    expect(u.searchParams.get('title')).toBe('Pricing');
  });

  it('dismissing hides it, and it stays hidden for the session', async () => {
    const first = render(<ShareToCommunityCard />);
    fireEvent.click(await screen.findByRole('button', { name: 'Dismiss' }));
    expect(screen.queryByText('Share this to the Community')).toBeNull();
    first.unmount();
    render(<ShareToCommunityCard />);
    await waitFor(() => expect(getShareStatus).toHaveBeenCalled());
    expect(screen.queryByText('Share this to the Community')).toBeNull();
  });

  it('with no site known there is nothing to share, so nothing is drawn', async () => {
    (window as unknown as { wposConfig?: unknown }).wposConfig = { apiUrl: 'https://api.wpos.ai' };
    const { container } = render(<ShareToCommunityCard />);
    await waitFor(() => expect(getShareStatus).toHaveBeenCalled());
    expect(container.firstChild).toBeNull();
  });

  it('a site that is already shared (published, waiting for review, or as a template) is not offered again', async () => {
    getShareStatus.mockResolvedValue({ shared: true, state: 'published', template: false });
    const { container } = render(<ShareToCommunityCard />);
    await waitFor(() => expect(getShareStatus).toHaveBeenCalled());
    await waitFor(() => expect(container.firstChild).toBeNull());
    expect(screen.queryByText('Share this to the Community')).toBeNull();
  });

  it('waits for the answer instead of flashing a card that then disappears', async () => {
    let release: (v: unknown) => void = () => {};
    getShareStatus.mockReturnValue(new Promise((r) => { release = r; }));
    const { container } = render(<ShareToCommunityCard />);
    expect(container.firstChild).toBeNull();
    release({ shared: true, state: 'pending', template: false });
    await waitFor(() => expect(getShareStatus).toHaveBeenCalledTimes(1));
    expect(container.firstChild).toBeNull();
  });

  it('if the question cannot be answered the card is still offered', async () => {
    getShareStatus.mockRejectedValue(new Error('offline'));
    render(<ShareToCommunityCard />);
    expect(await screen.findByText('Share this to the Community')).toBeDefined();
  });

  it('every card on the page shares one answer (asked once)', async () => {
    render(<><ShareToCommunityCard /><ShareToCommunityCard /><ShareToCommunityCard /></>);
    await waitFor(() => expect(screen.getAllByText('Share this to the Community').length).toBe(3));
    expect(getShareStatus).toHaveBeenCalledTimes(1);
  });
});

/** When the card is offered: after a turn that created a page or changed the site, on that turn (not only the latest), never after a plain chat. */
describe('when the card is offered', () => {
  it('is wired to page output or a site change, for any finished turn, and shares the page that was made', () => {
    expect(messageListSource).toContain('const madePages = actionsMenu ? taskOutputs(slotTools) : [];');
    expect(messageListSource).toContain('actionsMenu && (madePages.length > 0 || turnMayHaveChanges(slotTools))');
    expect(messageListSource).toContain('<ShareToCommunityCard pageUrl={madePage?.url} title={madePage?.title} />');
    // not limited to the latest turn: it stays on the turn that earned it when the next message is sent
    expect(messageListSource).not.toMatch(/actionsMenu && isLatest && turnMayHaveChanges/);
  });
});
