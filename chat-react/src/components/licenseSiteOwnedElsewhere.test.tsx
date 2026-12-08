/**
 * One site, one workspace.
 *
 * The backend refuses connecting a site that already belongs to another WPOS
 * workspace (credit farming: same site, new email, fresh free credits). The
 * only way forward is support, so the refusal must reach the screen whole and
 * carry a "Contact support" action, and must not offer the ways out that other
 * refusals have ("Buy a site", "Connect this site anyway").
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { LicenseOnboarding } from '@/components/LicenseOnboarding';
import { REST_NS_V1 } from '../constants/legacyProtocol';

const MESSAGE = 'This site is already linked to another WPOS workspace. To move it to this workspace, please contact support.';

const keyField = () => document.querySelector('[data-onboarding-input]') as HTMLInputElement;
const activateButton = () => document.querySelector('[data-onboarding-btn]') as HTMLButtonElement;

const mockFetch = (validate: Record<string, unknown>) =>
  vi.fn(async (url: string) => {
    if (String(url).includes('/validate-license')) {
      return { ok: true, status: 200, json: async () => validate } as Response;
    }
    return { ok: true, status: 200, json: async () => ({}) } as Response;
  });

const connectWithKey = async (key = 'ABCD-EFGH-IJKL-MNOP-QRST') => {
  render(<LicenseOnboarding />);
  await waitFor(() => expect(keyField()).toBeTruthy());
  fireEvent.change(keyField(), { target: { value: key } });
  await waitFor(() => expect(activateButton().hasAttribute('disabled')).toBe(false));
  fireEvent.click(activateButton());
};

beforeEach(() => {
  (window as unknown as Record<string, unknown>).wposConfig = {
    restUrl: `http://localhost/wp-json/${REST_NS_V1}`,
    nonce: 'test-nonce',
  };
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  sessionStorage.clear();
  delete (window as unknown as Record<string, unknown>).wposConfig;
});

describe('a site that belongs to another workspace', () => {
  it('shows the whole message with a Contact support action that opens the support page', async () => {
    const open = vi.spyOn(window, 'open').mockImplementation(() => null);
    vi.stubGlobal('fetch', mockFetch({
      valid: false, connected: false, message: MESSAGE,
      code: 'site_owned_by_another_workspace', supportUrl: 'https://app.wpos.ai/dashboard/support?topic=site-transfer',
    }));
    await connectWithKey();

    await waitFor(() => expect(screen.queryByText(/please contact support\./)).toBeTruthy());
    expect(screen.getByText(/already linked to another WPOS workspace/)).toBeTruthy();
    const button = screen.getByRole('button', { name: 'Contact support' });
    expect(screen.queryByRole('button', { name: /Buy a site|Connect this site anyway/ })).toBeNull();

    fireEvent.click(button);
    expect(open).toHaveBeenCalledWith('https://app.wpos.ai/dashboard/support?topic=site-transfer', '_blank', 'noopener');
  });

  it.each([
    ['beta', 'https://beta.api.wpos.ai', 'https://beta.app.wpos.ai/dashboard/support?topic=site-transfer'],
    ['dev', 'https://dev.api.wpcursor.com', 'https://dev.app.wpcursor.com/dashboard/support?topic=site-transfer'],
    ['production', 'https://api.wpos.ai', 'https://app.wpos.ai/dashboard/support?topic=site-transfer'],
  ])('sends a %s site to ITS OWN dashboard support page, not the production app (the backend always names app.wpos.ai)', async (_env, apiUrl, expected) => {
    (window as unknown as { wposConfig: Record<string, unknown> }).wposConfig.apiUrl = apiUrl;
    const open = vi.spyOn(window, 'open').mockImplementation(() => null);
    vi.stubGlobal('fetch', mockFetch({
      valid: false, message: MESSAGE, code: 'site_owned_by_another_workspace', supportUrl: 'https://app.wpos.ai/dashboard/support?topic=site-transfer',
    }));
    await connectWithKey();
    fireEvent.click(await screen.findByRole('button', { name: 'Contact support' }));
    expect(open).toHaveBeenCalledWith(expected, '_blank', 'noopener');
  });

  it('only ever opens the dashboard support page: another address from the backend is ignored', async () => {
    (window as unknown as { wposConfig: Record<string, unknown> }).wposConfig.apiUrl = 'https://beta.api.wpos.ai';
    const open = vi.spyOn(window, 'open').mockImplementation(() => null);
    vi.stubGlobal('fetch', mockFetch({
      valid: false, message: MESSAGE, code: 'site_owned_by_another_workspace', supportUrl: 'https://example.com/phish?x=1',
    }));
    await connectWithKey();
    fireEvent.click(await screen.findByRole('button', { name: 'Contact support' }));
    expect(open).toHaveBeenCalledWith('https://beta.app.wpos.ai/dashboard/support', '_blank', 'noopener');
  });

  it('falls back to the support page when the link is missing or not https', async () => {
    const open = vi.spyOn(window, 'open').mockImplementation(() => null);
    vi.stubGlobal('fetch', mockFetch({
      valid: false, message: MESSAGE, code: 'site_owned_by_another_workspace', supportUrl: 'javascript:alert(1)',
    }));
    await connectWithKey();
    fireEvent.click(await screen.findByRole('button', { name: 'Contact support' }));
    expect(open).toHaveBeenCalledWith('https://app.wpos.ai/dashboard/support', '_blank', 'noopener');
  });

  it('is not offered for other refusals, and is withdrawn when the key changes', async () => {
    vi.stubGlobal('fetch', mockFetch({ valid: false, message: 'Invalid license key' }));
    await connectWithKey();
    await waitFor(() => expect(screen.queryByText(/Invalid license key/)).toBeTruthy());
    expect(screen.queryByRole('button', { name: 'Contact support' })).toBeNull();

    cleanup();
    vi.stubGlobal('fetch', mockFetch({ valid: false, message: MESSAGE, code: 'site_owned_by_another_workspace' }));
    await connectWithKey();
    await screen.findByRole('button', { name: 'Contact support' });
    fireEvent.change(keyField(), { target: { value: 'WXYZ-EFGH-IJKL-MNOP-QRST' } });
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Contact support' })).toBeNull());
  });
});
