import { afterEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { HandoffPermissions } from './HandoffPermissions';
import type { PanelKey } from '../../constants/panelCapabilities';

afterEach(cleanup);

const KEYS: PanelKey[] = ['library', 'settings', 'bug'];

describe('HandoffPermissions', () => {
  it('counts the allowed panels and labels each card by its state', () => {
    render(
      <HandoffPermissions
        keys={KEYS}
        panels={{ library: true, 'library.delete': false, settings: false, bug: true }}
        onPatch={() => {}}
      />
    );
    expect(screen.getByText('2 of 3 panels allowed')).toBeTruthy();
    expect(screen.getByText('0 of 1')).toBeTruthy(); // Files, delete withheld
    expect(screen.getByText('Off')).toBeTruthy(); // Settings
    expect(screen.getByText('Full access')).toBeTruthy(); // Bug report
  });

  it('folds a granted panel open onto its sub-permissions and patches one key', async () => {
    const onPatch = vi.fn();
    render(<HandoffPermissions keys={KEYS} panels={{ settings: true }} onPatch={onPatch} />);

    expect(screen.queryByRole('switch', { name: 'Allow Settings › Referrals' })).toBeNull();
    fireEvent.click(screen.getByText('Settings'));
    fireEvent.click(screen.getByRole('switch', { name: 'Allow Settings › Referrals' }));

    await act(async () => {});
    expect(onPatch).toHaveBeenCalledWith({ 'settings.referrals': false });
  });

  it('never shows sub-permissions under a withheld panel', () => {
    render(<HandoffPermissions keys={KEYS} panels={{ settings: false }} onPatch={() => {}} />);
    fireEvent.click(screen.getByText('Settings'));
    expect(screen.queryByRole('switch', { name: 'Allow Settings › Account' })).toBeNull();
  });

  it('restricts every panel in one patch', async () => {
    const onPatch = vi.fn();
    render(<HandoffPermissions keys={KEYS} panels={{}} onPatch={onPatch} />);
    fireEvent.click(screen.getByText('Restrict all'));
    await act(async () => {});
    expect(onPatch).toHaveBeenCalledTimes(1);
    expect(onPatch).toHaveBeenCalledWith({ library: false, settings: false, bug: false });
  });
});

describe('HandoffPermissions — instant, queued switches', () => {
  it('flips on click before the server answers, and sends quick clicks one at a time', async () => {
    let release: () => void = () => {};
    const calls: Array<Record<string, boolean>> = [];
    const onPatch = vi.fn((patch: Record<string, boolean>) => {
      calls.push(patch);
      return new Promise<void>((r) => { release = r; });
    });
    render(<HandoffPermissions keys={KEYS} panels={{ library: true, bug: true, settings: true }} onPatch={onPatch} />);

    const files = screen.getByRole('switch', { name: 'Allow Files' });
    const bug = screen.getByRole('switch', { name: 'Allow Bug report' });
    fireEvent.click(files);
    fireEvent.click(bug);

    // Both drawn off at once, neither waiting on the server.
    expect(files.getAttribute('aria-checked')).toBe('false');
    expect(bug.getAttribute('aria-checked')).toBe('false');

    // But only the first patch is in flight.
    await act(async () => {});
    expect(calls).toEqual([{ library: false }]);

    await act(async () => { release(); });
    await act(async () => {});
    expect(calls).toEqual([{ library: false }, { bug: false }]);
  });

  it('springs back to the server state when a save does not take', async () => {
    const onPatch = vi.fn(() => Promise.reject(new Error('nope')));
    render(<HandoffPermissions keys={KEYS} panels={{ library: true }} onPatch={onPatch} />);
    const files = screen.getByRole('switch', { name: 'Allow Files' });

    fireEvent.click(files);
    expect(files.getAttribute('aria-checked')).toBe('false');

    await act(async () => {});
    await act(async () => {});
    expect(files.getAttribute('aria-checked')).toBe('true');
  });
});
