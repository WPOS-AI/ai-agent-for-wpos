/**
 * "Revert this turn": the click only asks a simple "are you sure?"; confirming
 * reverts everything for the turn's run id (force, no conflict choices) and
 * announces it so the preview reloads.
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';

const revertTurn = vi.hoisted(() => vi.fn());
vi.mock('../../services/api', async (importOriginal) => {
  const real = await importOriginal<typeof import('../../services/api')>();
  return { ...real, undoApi: { revertTurn } };
});

import { RevertTurn, TURN_REVERTED_EVENT } from './RevertTurn';

const flush = () => act(async () => { await new Promise((r) => setTimeout(r, 0)); });
afterEach(() => { cleanup(); revertTurn.mockReset(); });

describe('RevertTurn', () => {
  it('click only asks for confirmation, nothing is reverted yet', async () => {
    render(<RevertTurn runId="turn-abc" />);
    fireEvent.click(screen.getByTestId('revert-turn'));
    await flush();
    expect(revertTurn).not.toHaveBeenCalled();
    expect(screen.getByText('Are you sure you want to revert all changes?')).toBeTruthy();
  });

  it('cancel does nothing', async () => {
    render(<RevertTurn runId="turn-abc" />);
    fireEvent.click(screen.getByTestId('revert-turn'));
    fireEvent.click(screen.getByText('Cancel'));
    await flush();
    expect(revertTurn).not.toHaveBeenCalled();
    expect(screen.getByTestId('revert-turn')).toBeTruthy();
  });

  it('confirm reverts everything, reports the count and fires the refresh event', async () => {
    revertTurn.mockResolvedValueOnce({ status: 'restored', restored: [{ id: 1, label: 'page #5' }] });
    const onReverted = vi.fn();
    window.addEventListener(TURN_REVERTED_EVENT, onReverted);
    render(<RevertTurn runId="turn-abc" />);
    fireEvent.click(screen.getByTestId('revert-turn'));
    fireEvent.click(screen.getByTestId('revert-confirm'));
    await flush();
    window.removeEventListener(TURN_REVERTED_EVENT, onReverted);
    expect(revertTurn).toHaveBeenCalledTimes(1);
    expect(revertTurn).toHaveBeenCalledWith('turn-abc', { force: true });
    expect(screen.getByTestId('revert-done').textContent).toBe('Reverted 1 change.');
    expect(onReverted).toHaveBeenCalledTimes(1);
  });

  it('nothing to revert and errors are said plainly', async () => {
    revertTurn.mockResolvedValueOnce({ status: 'nothing' });
    render(<RevertTurn runId="turn-abc" />);
    fireEvent.click(screen.getByTestId('revert-turn'));
    fireEvent.click(screen.getByTestId('revert-confirm'));
    await flush();
    expect(screen.getByText('This turn did not change anything that can be reverted.')).toBeTruthy();
    cleanup();
    revertTurn.mockRejectedValueOnce(new Error('boom'));
    render(<RevertTurn runId="turn-abc" />);
    fireEvent.click(screen.getByTestId('revert-turn'));
    fireEvent.click(screen.getByTestId('revert-confirm'));
    await flush();
    expect(screen.getByText('The revert failed: boom')).toBeTruthy();
  });
});
