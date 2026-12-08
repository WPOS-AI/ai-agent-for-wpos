/**
 * "My own AI key" in the setup wizard: the key belongs to the site, so it is tested and stored FIRST.
 * A key that does not work must stop the wizard before any agent is created (and shown on the site),
 * and a retry must not create a second agent or re-check a key that is already stored.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';

const calls: string[] = [];
const setup = vi.fn();
const saveKey = vi.fn();

vi.mock('../../../services/receptionistApi', () => ({
  receptionistApi: { setup: (...a: unknown[]) => setup(...a), saveKey: (...a: unknown[]) => saveKey(...a) },
  errorText: (e: unknown, fallback: string) => (e instanceof Error && e.message ? e.message : fallback),
}));
vi.mock('../../../i18n/react', () => {
  const t = (k: string) => k;
  return { useT: () => ({ t }) };
});
vi.mock('./WidgetPreview', () => ({ WidgetPreview: () => null }));

import { Setup } from './Setup';

const state = {
  site_name: 'Sandbox',
  keys: {
    byok_allowed: true,
    providers: ['anthropic', 'openai'],
    verified_models: { anthropic: { fast: ['claude-haiku-5-5'] } },
  },
} as never;

const KEY = 'sk-ant-0123456789abcdef';

function reachKeyStep() {
  fireEvent.click(screen.getByText('receptionist.setup.next')); // 1 → 2
  fireEvent.click(screen.getByText('receptionist.setup.next')); // 2 → 3
  fireEvent.click(screen.getByText('receptionist.supply.byok'));
  fireEvent.change(screen.getByPlaceholderText('sk-ant-…'), { target: { value: KEY } });
}

beforeEach(() => {
  calls.length = 0;
  setup.mockReset().mockImplementation(async () => { calls.push('setup'); return { agent: { id: 'a1' } }; });
  saveKey.mockReset().mockImplementation(async () => { calls.push('saveKey'); return { warning: null, state: {} }; });
});
afterEach(cleanup);

describe('own-key setup', () => {
  it('stores and tests the key first, then creates the agent', async () => {
    const onDone = vi.fn();
    render(<Setup state={state} onDone={onDone} />);
    reachKeyStep();
    fireEvent.click(screen.getByText('receptionist.setup.goLive'));
    await waitFor(() => expect(onDone).toHaveBeenCalledTimes(1));
    expect(calls).toEqual(['saveKey', 'setup']);
    expect(saveKey).toHaveBeenCalledWith(expect.objectContaining({ provider: 'anthropic', api_key: KEY, fast_model: 'claude-haiku-5-5', scope: 'site' }));
    expect(onDone).toHaveBeenCalledWith({ agent: { id: 'a1' } });
  });

  it('a key that does not work creates no agent and shows the reason', async () => {
    saveKey.mockReset().mockImplementation(async () => { calls.push('saveKey'); throw new Error('That key did not work with this model.'); });
    const onDone = vi.fn();
    render(<Setup state={state} onDone={onDone} />);
    reachKeyStep();
    fireEvent.click(screen.getByText('receptionist.setup.goLive'));
    await screen.findByText('That key did not work with this model.');
    expect(setup).not.toHaveBeenCalled();
    expect(onDone).not.toHaveBeenCalled();
  });

  it('a retry after the agent step fails does not re-check the stored key, and creates the agent once', async () => {
    setup.mockReset()
      .mockImplementationOnce(async () => { calls.push('setup'); throw new Error('Backend hiccup'); })
      .mockImplementation(async () => { calls.push('setup'); return { agent: { id: 'a1' } }; });
    const onDone = vi.fn();
    render(<Setup state={state} onDone={onDone} />);
    reachKeyStep();
    fireEvent.click(screen.getByText('receptionist.setup.goLive'));
    await screen.findByText('Backend hiccup');
    fireEvent.click(screen.getByText('receptionist.setup.goLive'));
    await waitFor(() => expect(onDone).toHaveBeenCalledTimes(1));
    expect(calls).toEqual(['saveKey', 'setup', 'setup']);
    expect(saveKey).toHaveBeenCalledTimes(1);
  });

  it('credits is the default and needs no key', async () => {
    const onDone = vi.fn();
    render(<Setup state={state} onDone={onDone} />);
    fireEvent.click(screen.getByText('receptionist.setup.next'));
    fireEvent.click(screen.getByText('receptionist.setup.next'));
    fireEvent.click(screen.getByText('receptionist.setup.goLive'));
    await waitFor(() => expect(onDone).toHaveBeenCalledTimes(1));
    expect(saveKey).not.toHaveBeenCalled();
    expect(setup).toHaveBeenCalledWith(expect.objectContaining({ supply_mode: 'wpos' }));
  });
});
