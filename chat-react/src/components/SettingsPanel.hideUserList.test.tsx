/**
 * Settings → Preferences → Keep user list private (PG-095): a site-wide
 * switch on wpcursor-ewb/v2/privacy, off by default. Hidden until the GET
 * answers; rolled back when the save fails.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';

const privacy = vi.hoisted(() => ({ get: vi.fn(), setHideUserList: vi.fn() }));
const chat = vi.hoisted(() => ({ pushNotification: vi.fn() }));

vi.mock('../services/api', async (orig) => ({ ...(await orig<typeof import('../services/api')>()), privacyApi: privacy }));
vi.mock('../context/ChatContext', async (orig) => ({
  ...(await orig<typeof import('../context/ChatContext')>()),
  useChat: () => ({ pushNotification: chat.pushNotification }),
}));

import { UserListPrivacyRow } from './SettingsPanel';

const sw = () => screen.queryByRole('switch', { name: 'Keep user list private' });

beforeEach(() => {
  document.body.innerHTML = '<div id="wpos-chat-root" dir="ltr"></div>';
  privacy.get.mockReset().mockResolvedValue({ hide_user_list: false, recommended: true });
  privacy.setHideUserList.mockReset().mockImplementation(async (on: boolean) => ({ hide_user_list: on }));
  chat.pushNotification.mockReset();
});
afterEach(cleanup);

describe('Keep user list private switch', () => {
  it('shows OFF once loaded and saves ON', async () => {
    render(<UserListPrivacyRow />);
    await waitFor(() => expect(sw()).toHaveAttribute('aria-checked', 'false'));
    fireEvent.click(sw()!);
    expect(privacy.setHideUserList).toHaveBeenCalledWith(true);
    await waitFor(() => expect(sw()).toHaveAttribute('aria-checked', 'true'));
  });

  it('rolls back when the save fails and says why', async () => {
    privacy.setHideUserList.mockRejectedValue(new Error('AI-powered content operations require a valid license.'));
    render(<UserListPrivacyRow />);
    await waitFor(() => expect(sw()).not.toBeNull());
    fireEvent.click(sw()!);
    await waitFor(() => expect(privacy.setHideUserList).toHaveBeenCalled());
    await waitFor(() => expect(sw()).toHaveAttribute('aria-checked', 'false'));
    expect(chat.pushNotification).toHaveBeenCalledWith(expect.objectContaining({
      type: 'error',
      message: 'Could not change this setting: AI-powered content operations require a valid license.',
    }));
  });

  it('is hidden when the route is missing or refused', async () => {
    privacy.get.mockRejectedValue(new Error('404'));
    render(<UserListPrivacyRow />);
    await waitFor(() => expect(privacy.get).toHaveBeenCalled());
    expect(sw()).toBeNull();
  });
});
