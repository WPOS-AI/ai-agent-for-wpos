import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import { ShareToCommunityCard, resetShareStatusCache } from './ShareToCommunityCard';
import { isMemberSeat } from '../../utils/communityShare';
import previewPanelSource from '../panels/PagePreviewPanel.tsx?raw';

const getShareStatus = vi.fn();
vi.mock('../../services/api', () => ({ communityApi: { getShareStatus: (...a: unknown[]) => getShareStatus(...a) } }));

const setConfig = (extra: Record<string, unknown> = {}) => {
  (window as unknown as { wposConfig?: unknown }).wposConfig = { apiUrl: 'https://api.wpos.ai', siteUrl: 'https://shop.example.com', siteName: 'Shop', ...extra };
};

/** WPOS Community is the workspace owner's: a member seat is offered no Share card and no Share button (the dashboard refuses them anyway). */
describe('Share to Community for a workspace member', () => {
  beforeEach(() => {
    window.sessionStorage.clear();
    resetShareStatusCache();
    getShareStatus.mockReset();
    getShareStatus.mockResolvedValue({ shared: false, state: null, template: false });
  });
  afterEach(() => { cleanup(); delete (window as unknown as { wposConfig?: unknown }).wposConfig; vi.restoreAllMocks(); });

  it('a member seat (manager or operator) is recognised by the server-rendered role; an owner (no role) is not', () => {
    setConfig({ memberRole: 'manager' });
    expect(isMemberSeat()).toBe(true);
    setConfig({ memberRole: 'operator' });
    expect(isMemberSeat()).toBe(true);
    setConfig({ memberRole: '' });
    expect(isMemberSeat()).toBe(false);
    setConfig();
    expect(isMemberSeat()).toBe(false);
  });

  it('a member seat gets no Share card, and the card does not even ask whether the site is shared', async () => {
    setConfig({ memberRole: 'operator' });
    const { container } = render(<ShareToCommunityCard pageUrl="https://shop.example.com/about" title="About" />);
    await waitFor(() => expect(container.textContent).toBe(''));
    expect(screen.queryByText('Share this to the Community')).toBeNull();
    expect(getShareStatus).not.toHaveBeenCalled();
  });

  it('the owner still gets the card, exactly as before', async () => {
    setConfig({ memberRole: '' });
    render(<ShareToCommunityCard />);
    expect(await screen.findByText('Share this to the Community')).toBeDefined();
    expect(getShareStatus).toHaveBeenCalledTimes(1);
  });

  it('the preview header passes no Share action to a member seat, and still passes it to the owner', () => {
    expect(previewPanelSource).toContain('onShare={isMemberSeat() ? undefined : () => openCommunityShare(');
  });
});
