/**
 * Pins the Handoff tab's action button and layout.
 *
 * 1. The in-flight label follows the action that was pressed. It used to be a
 *    boolean `busy` plus the current mode, so when a successful enable flipped
 *    `mode` to 'on' (with busy still held until the reload) the button read
 *    "Enabling…" → "Disabling…" — and the reverse on disable.
 * 2. One card holds the handoff header, then the agency name, then the
 *    password (first-time fields, or "Set a new password"), then the action.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import type { HandoffState } from '../types/settings';

const snapshot = (over: Partial<HandoffState> = {}): HandoffState => ({
  mode: false,
  unlocked: false,
  agency_name: 'Testing Agency',
  show_widgets: true,
  show_snippets: true,
  show_chat: false,
  logo_url: '',
  primary_color: '',
  has_password: true,
  panels: {},
  recovery_email_masked: '',
  ...over,
} as HandoffState);

const api = vi.hoisted(() => ({
  get: vi.fn(),
  enable: vi.fn(),
  disable: vi.fn(),
  setPassword: vi.fn(),
  lock: vi.fn(),
  update: vi.fn(),
}));

vi.mock('../services/settingsApi', async (importOriginal) => {
  const real = await importOriginal<typeof import('../services/settingsApi')>();
  return { ...real, settingsApi: { ...real.settingsApi, handoff: api } };
});
vi.mock('../context/ChatContext', () => ({
  useChat: () => ({ pushNotification: vi.fn() }),
  DEMO_MODE: false,
}));

import { HandoffContent } from './SettingsPanel';

const flush = () => act(async () => { await new Promise((r) => setTimeout(r, 0)); });

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['setTimeout'], shouldAdvanceTime: true });
  Object.values(api).forEach((f) => f.mockReset());
});

afterEach(() => {
  cleanup();
  vi.useRealTimers();
});

describe('the handoff action button', () => {
  it('keeps saying "Enabling…" after the mode flips to on', async () => {
    api.get.mockResolvedValue(snapshot({ mode: false }));
    let resolveEnable!: (s: HandoffState) => void;
    api.enable.mockReturnValue(new Promise((r) => { resolveEnable = r; }));

    render(<HandoffContent onClose={() => {}} />);
    await flush();

    fireEvent.click(screen.getByRole('button', { name: 'Enable handoff mode' }));
    expect(screen.getByRole('button', { name: 'Enabling…' })).toBeTruthy();

    /* The server answers with mode ON; the reload has not happened yet. */
    await act(async () => { resolveEnable(snapshot({ mode: true, unlocked: true })); });

    expect(screen.queryByText('Disabling…'), 'must not narrate the opposite action').toBeNull();
    expect(screen.getByRole('button', { name: 'Enabling…' })).toBeTruthy();
  });

  it('keeps saying "Disabling…" after the mode flips to off', async () => {
    api.get.mockResolvedValue(snapshot({ mode: true, unlocked: true }));
    let resolveDisable!: (s: HandoffState) => void;
    api.disable.mockReturnValue(new Promise((r) => { resolveDisable = r; }));

    render(<HandoffContent onClose={() => {}} />);
    await flush();

    fireEvent.click(screen.getByRole('button', { name: 'Disable handoff mode' }));
    expect(screen.getByRole('button', { name: 'Disabling…' })).toBeTruthy();

    await act(async () => { resolveDisable(snapshot({ mode: false })); });

    expect(screen.queryByText('Enabling…'), 'must not narrate the opposite action').toBeNull();
    expect(screen.getByRole('button', { name: 'Disabling…' })).toBeTruthy();
  });
});

describe('the handoff tab layout', () => {
  const order = (a: Element, b: Element) =>
    a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING;

  it('keeps header, agency name, password and action in one card, in that order', async () => {
    api.get.mockResolvedValue(snapshot({ mode: false }));
    render(<HandoffContent onClose={() => {}} />);
    await flush();

    const header = screen.getByText('Handoff mode');
    const agency = screen.getByText('Agency name');
    const password = screen.getByText('Password');
    const action = screen.getByRole('button', { name: 'Enable handoff mode' });
    expect(order(header, agency), 'header before agency name').toBeTruthy();
    expect(order(agency, password), 'agency name before password').toBeTruthy();
    expect(order(password, action), 'password before action').toBeTruthy();
    expect(screen.queryByText('Set password'), 'no separate password card').toBeNull();
  });

  it('asks for the agency name before the first password', async () => {
    api.get.mockResolvedValue(snapshot({ mode: false, has_password: false, agency_name: '' }));
    render(<HandoffContent onClose={() => {}} />);
    await flush();

    const agency = screen.getByPlaceholderText('e.g. Acme Web Agency');
    const password = screen.getByPlaceholderText('Handoff password (at least 6 characters)');
    const action = screen.getByRole('button', { name: 'Enable handoff mode' });
    expect(order(agency, password), 'agency name before password').toBeTruthy();
    expect(order(password, action), 'password before action').toBeTruthy();
  });

  it('sends a new password on enable when one is set while handoff is off', async () => {
    api.get.mockResolvedValue(snapshot({ mode: false }));
    api.enable.mockReturnValue(new Promise(() => {}));
    render(<HandoffContent onClose={() => {}} />);
    await flush();

    fireEvent.click(screen.getByRole('button', { name: 'Set a new password' }));
    fireEvent.change(screen.getByPlaceholderText('New password (at least 6 characters)'), { target: { value: 'secret123' } });
    fireEvent.change(screen.getByPlaceholderText('Re-enter password'), { target: { value: 'secret123' } });
    fireEvent.click(screen.getByRole('button', { name: 'Enable handoff mode' }));
    await flush();

    expect(api.enable).toHaveBeenCalledWith(expect.objectContaining({ password: 'secret123' }));
  });

  it('reuses the stored password on enable when no new one is set', async () => {
    api.get.mockResolvedValue(snapshot({ mode: false }));
    api.enable.mockReturnValue(new Promise(() => {}));
    render(<HandoffContent onClose={() => {}} />);
    await flush();

    fireEvent.click(screen.getByRole('button', { name: 'Enable handoff mode' }));
    await flush();

    expect(api.enable).toHaveBeenCalledTimes(1);
    expect(api.enable.mock.calls[0][0]).not.toHaveProperty('password');
  });

  it('rotates the password in place while handoff is on and unlocked', async () => {
    api.get.mockResolvedValue(snapshot({ mode: true, unlocked: true }));
    render(<HandoffContent onClose={() => {}} />);
    await flush();

    fireEvent.click(screen.getByRole('button', { name: 'Set a new password' }));
    expect(screen.getByPlaceholderText('New password (at least 6 characters)')).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Save password' })).toBeTruthy();
  });

  it('asks for a first password beside the Enable button when none is stored', async () => {
    api.get.mockResolvedValue(snapshot({ mode: false, has_password: false }));
    render(<HandoffContent onClose={() => {}} />);
    await flush();

    expect(screen.getByPlaceholderText('Handoff password (at least 6 characters)')).toBeTruthy();
  });
});
