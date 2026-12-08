/**
 * Pins the email + code sign-in (EmailCodeOnboarding, ConnectScreen).
 *
 *  - The first screen is ONE field (email) and Send code, plus the Terms /
 *    Privacy line, and nothing is fetched before Send is clicked.
 *  - Send → code step; the code field takes a paste ("123 456") and submits on
 *    the sixth digit; success reloads into the chat.
 *  - Resend waits out its cooldown; "Use a different email" goes back.
 *  - A wrong code says how many tries are left.
 *  - The licence-key screen is one click away and comes back; Settings'
 *    "deliberate" visit opens it directly.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { EmailCodeOnboarding } from '@/components/EmailCodeOnboarding';
import { ConnectScreen } from '@/components/ConnectScreen';
import { REST_NS_V1 } from '../constants/legacyProtocol';

const REST = `http://localhost/wp-json/${REST_NS_V1}`;
let fetchMock: ReturnType<typeof vi.fn>;
const reload = vi.fn();

function reply(status: number, body: unknown) {
  return Promise.resolve({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) } as Response);
}

beforeEach(() => {
  (window as unknown as Record<string, unknown>).wposConfig = { restUrl: REST, nonce: 'test-nonce' };
  fetchMock = vi.fn();
  vi.stubGlobal('fetch', fetchMock);
  Object.defineProperty(window, 'location', { configurable: true, value: { ...window.location, reload } });
  reload.mockClear();
});

afterEach(() => {
  cleanup();
  sessionStorage.clear();
  vi.unstubAllGlobals();
  vi.useRealTimers();
  delete (window as unknown as Record<string, unknown>).wposConfig;
});

const emailField = () => document.querySelector('[data-email-login-email]') as HTMLInputElement;
const codeField = () => document.querySelector('[data-email-login-code]') as HTMLInputElement;
const submit = () => document.querySelector('[data-email-login-submit]') as HTMLButtonElement;
const bodyOf = (i: number) => JSON.parse(String((fetchMock.mock.calls[i][1] as RequestInit).body));

async function goToCodeStep() {
  fetchMock.mockReturnValueOnce(reply(200, { sent: true, email: 'jane@example.com', expiresInMinutes: 10, resendAfterSeconds: 60 }));
  fireEvent.change(emailField(), { target: { value: ' jane@example.com ' } });
  await act(async () => { fireEvent.click(submit()); });
  await waitFor(() => expect(codeField()).toBeTruthy());
}

describe('email + code sign-in', () => {
  it('opens on one email field with Send code and the legal line, and sends nothing yet', () => {
    render(<EmailCodeOnboarding onUseLicenseKey={() => {}} />);
    expect(document.querySelectorAll('input').length).toBe(1);
    expect(emailField()).toBeTruthy();
    expect(submit().textContent).toBe('Send code');
    const legal = document.querySelector('[data-email-login-legal]') as HTMLElement;
    expect(legal.textContent).toBe('By continuing you agree to the WPOS Terms and Privacy Policy.');
    const hrefs = [...legal.querySelectorAll('a')].map((a) => a.getAttribute('href'));
    expect(hrefs).toEqual(['https://wpos.ai/legal/terms-of-service/', 'https://wpos.ai/legal/privacy-policy/']);
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it('refuses a malformed address without calling the site', async () => {
    render(<EmailCodeOnboarding onUseLicenseKey={() => {}} />);
    fireEvent.change(emailField(), { target: { value: 'nope' } });
    await act(async () => { fireEvent.click(submit()); });
    expect(screen.getByRole('alert').textContent).toBe('Enter a valid email address.');
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it('sends, takes a pasted code, submits on the sixth digit and reloads', async () => {
    render(<EmailCodeOnboarding onUseLicenseKey={() => {}} />);
    await goToCodeStep();
    expect(fetchMock.mock.calls[0][0]).toBe(`${REST}/email-login/send`);
    expect(bodyOf(0)).toEqual({ email: 'jane@example.com' });
    expect((fetchMock.mock.calls[0][1] as RequestInit).headers).toMatchObject({ 'X-WP-Nonce': 'test-nonce' });
    expect(screen.getByText(/We sent a 6-digit code to jane@example.com/)).toBeTruthy();

    fetchMock.mockReturnValueOnce(reply(200, { valid: true, connected: true, created: true }));
    await act(async () => { fireEvent.change(codeField(), { target: { value: '123 456' } }); });
    await waitFor(() => expect(reload).toHaveBeenCalled());
    expect(fetchMock.mock.calls[1][0]).toBe(`${REST}/email-login/verify`);
    expect(bodyOf(1)).toEqual({ email: 'jane@example.com', code: '123456' });
  });

  it('says how many tries are left after a wrong code', async () => {
    render(<EmailCodeOnboarding onUseLicenseKey={() => {}} />);
    await goToCodeStep();
    fetchMock.mockReturnValueOnce(reply(401, { valid: false, code: 'code_incorrect', attemptsLeft: 3, message: 'That code is not correct.' }));
    await act(async () => { fireEvent.change(codeField(), { target: { value: '000000' } }); });
    await waitFor(() => expect(screen.getByRole('alert').textContent).toBe('That code is not correct. 3 tries left.'));
    expect(reload).not.toHaveBeenCalled();
  });

  it('shows the server sentence when the site could not be connected', async () => {
    render(<EmailCodeOnboarding onUseLicenseKey={() => {}} />);
    await goToCodeStep();
    fetchMock.mockReturnValueOnce(reply(409, { valid: false, connected: false, message: 'Your plan allows 1 site.' }));
    await act(async () => { fireEvent.change(codeField(), { target: { value: '111111' } }); });
    await waitFor(() => expect(screen.getByRole('alert').textContent).toBe('Your plan allows 1 site.'));
  });

  it('holds Resend for the cooldown, and "Use a different email" goes back', async () => {
    render(<EmailCodeOnboarding onUseLicenseKey={() => {}} />);
    await goToCodeStep();
    const resend = document.querySelector('[data-email-login-resend]') as HTMLButtonElement;
    expect(resend.disabled).toBe(true);
    expect(resend.textContent).toMatch(/Resend code in \d+s/);
    fireEvent.click(document.querySelector('[data-email-login-change]') as HTMLButtonElement);
    expect(emailField()).toBeTruthy();
    expect(sessionStorage.getItem('wpos-email-login-pending')).toBeNull();
  });

  it('remembers the code step across a reload', async () => {
    sessionStorage.setItem('wpos-email-login-pending', 'jane@example.com');
    render(<EmailCodeOnboarding onUseLicenseKey={() => {}} />);
    expect(codeField()).toBeTruthy();
  });
});

describe('ConnectScreen', () => {
  it('starts on email, switches to the licence screen and back', () => {
    render(<ConnectScreen />);
    expect(emailField()).toBeTruthy();
    fireEvent.click(document.querySelector('[data-email-login-use-key]') as HTMLButtonElement);
    expect(document.querySelector('[data-email-login]')).toBeNull();
    expect(document.querySelector('[data-onboarding-input]')).toBeTruthy();
    fireEvent.click(document.querySelector('[data-license-use-email]') as HTMLButtonElement);
    expect(emailField()).toBeTruthy();
  });

  it('opens the licence screen directly when Settings asked for it', () => {
    sessionStorage.setItem('ewb-license-deliberate', '1');
    render(<ConnectScreen />);
    expect(document.querySelector('[data-email-login]')).toBeNull();
  });
});
