import * as React from 'react';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { NativeWidgetsSection } from './NativeWidgetsSection';

const api = vi.hoisted(() => ({ getNativeWidgets: vi.fn(), setNativeWidgets: vi.fn() }));
vi.mock('../../services/settingsApi', () => ({ settingsApi: { widgetBuilder: api } }));
const disabled = { enabled: false, elementor_ready: true, can_change: true, message: null };
beforeEach(() => { vi.resetAllMocks(); api.getNativeWidgets.mockResolvedValue(disabled); });
afterEach(cleanup);

const SWITCH = { name: 'Native Elementor widgets' };
const toggle = () => screen.getByRole('switch', SWITCH);
const isOn = (el: HTMLElement) => el.getAttribute('aria-checked') === 'true';
const isDisabled = (el: HTMLElement) => el.getAttribute('aria-disabled') === 'true';
const ready = () => waitFor(() => expect(isDisabled(toggle())).toBe(false));

it('saves the requested opt-in and redraws from the server, then allows disable', async () => {
  api.setNativeWidgets.mockResolvedValueOnce({ ...disabled, enabled: true }).mockResolvedValueOnce(disabled);
  render(<NativeWidgetsSection />);
  await ready();
  fireEvent.click(toggle());
  await waitFor(() => expect(isOn(toggle())).toBe(true));
  expect(api.setNativeWidgets).toHaveBeenCalledWith(true);
  expect(screen.getByRole('status').textContent).toContain('Reload the Elementor editor');
  await ready();
  fireEvent.click(toggle());
  await waitFor(() => expect(isOn(toggle())).toBe(false));
  expect(api.setNativeWidgets).toHaveBeenLastCalledWith(false);
});

it('keeps the current state and shows the server refusal when widgets are in use', async () => {
  api.getNativeWidgets.mockResolvedValue({ ...disabled, enabled: true });
  api.setNativeWidgets.mockRejectedValue(new Error('Replace native widgets before disabling.'));
  render(<NativeWidgetsSection />);
  await ready();
  fireEvent.click(toggle());
  expect((await screen.findByRole('alert')).textContent).toContain('Replace native widgets');
  expect(isOn(toggle())).toBe(true);
  expect(screen.queryByRole('status')).toBeNull();
});

it.each([
  { ...disabled, elementor_ready: false, message: 'Requires Elementor V4.' },
  { ...disabled, can_change: false, message: 'Managed by site code.' },
])('withholds the action when prerequisites or permissions block it', async (state) => {
  api.getNativeWidgets.mockResolvedValue(state);
  render(<NativeWidgetsSection />);
  await screen.findByText(state.message);
  expect(isDisabled(toggle())).toBe(true);
  fireEvent.click(toggle());
  expect(api.setNativeWidgets).not.toHaveBeenCalled();
});

it('prevents duplicate writes while saving and trusts the returned state', async () => {
  let resolve!: (state: typeof disabled) => void;
  api.setNativeWidgets.mockReturnValue(new Promise((r) => { resolve = r; }));
  render(<NativeWidgetsSection />);
  await ready();
  fireEvent.click(toggle());
  fireEvent.click(toggle());
  expect(api.setNativeWidgets).toHaveBeenCalledTimes(1);
  expect(isDisabled(toggle())).toBe(true);
  resolve({ ...disabled, enabled: true });
  await waitFor(() => expect(isOn(toggle())).toBe(true));
});

it('offers retry after a failed initial read', async () => {
  api.getNativeWidgets.mockRejectedValueOnce(new Error('Network unavailable'));
  render(<NativeWidgetsSection />);
  await screen.findByRole('alert');
  fireEvent.click(screen.getByRole('button', { name: 'Retry loading native widget settings' }));
  await waitFor(() => expect(screen.queryByRole('alert')).toBeNull());
  await ready();
});
