import '@testing-library/jest-dom/vitest';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { ShutterstockPickerModal, SHUTTERSTOCK_MAX_SELECT } from './ShutterstockPickerModal';

const api = vi.hoisted(() => ({ status: vi.fn(), search: vi.fn(), importImages: vi.fn() }));
vi.mock('../../services/shutterstockApi', () => ({ shutterstockApi: api }));

const hit = (id: string) => ({ id, description: `img ${id}`, previewUrl: `https://thumb/${id}.jpg` });
const err = (status: number, code?: string, message = 'x') => Object.assign(new Error(message), { status, code });

beforeEach(() => {
  api.search.mockReset().mockResolvedValue({ page: 1, totalCount: 3, results: [hit('1'), hit('2'), hit('3')] });
  api.importImages.mockReset();
});
afterEach(() => cleanup());

describe('ShutterstockPickerModal', () => {
  it('searches with the prefilled query and imports the selection through the licence call', async () => {
    api.importImages.mockResolvedValue({ items: [{ attachmentId: 7, url: 'u' }], failed: [] });
    const onConfirm = vi.fn();
    const user = userEvent.setup();
    render(<ShutterstockPickerModal initialQuery="cats" onConfirm={onConfirm} onCancel={vi.fn()} />);
    await waitFor(() => expect(api.search).toHaveBeenCalledWith('cats', 1));
    await user.click(await screen.findByTestId('ss-result-2'));
    await user.click(screen.getByText('Use selected (1)'));
    await waitFor(() => expect(onConfirm).toHaveBeenCalledWith([{ attachmentId: 7, url: 'u' }]));
    expect(api.importImages).toHaveBeenCalledWith(['2'], 'cats');
  });

  it('Use selected is disabled until something is picked, and caps the selection', async () => {
    api.search.mockResolvedValue({
      page: 1, totalCount: 20,
      results: Array.from({ length: SHUTTERSTOCK_MAX_SELECT + 2 }, (_, i) => hit(String(i + 1))),
    });
    const user = userEvent.setup();
    render(<ShutterstockPickerModal initialQuery="x" onConfirm={vi.fn()} onCancel={vi.fn()} />);
    const btn = await screen.findByText('Use selected (0)');
    expect(btn.closest('button')).toBeDisabled();
    for (let i = 1; i <= SHUTTERSTOCK_MAX_SELECT + 1; i++) await user.click(screen.getByTestId(`ss-result-${i}`));
    expect(screen.getByText(`Use selected (${SHUTTERSTOCK_MAX_SELECT})`)).toBeInTheDocument();
    expect(screen.getByText(`You can select up to ${SHUTTERSTOCK_MAX_SELECT} images.`)).toBeInTheDocument();
  });

  it('shows the Connect Shutterstock button when not connected', async () => {
    api.search.mockRejectedValue(err(409, 'not_connected'));
    const onConnect = vi.fn();
    const user = userEvent.setup();
    render(<ShutterstockPickerModal initialQuery="x" onConfirm={vi.fn()} onCancel={vi.fn()} onConnect={onConnect} />);
    expect(await screen.findByText('Shutterstock is not connected.')).toBeInTheDocument();
    await user.click(screen.getByText('Connect Shutterstock'));
    expect(onConnect).toHaveBeenCalled();
  });

  it('tells the user to reconnect when the saved token is rejected (401)', async () => {
    api.search.mockRejectedValue(err(401));
    render(<ShutterstockPickerModal initialQuery="x" onConfirm={vi.fn()} onCancel={vi.fn()} onConnect={vi.fn()} />);
    expect(await screen.findByText(/rejected the saved token/)).toBeInTheDocument();
  });

  it('does not confirm when every image failed to license', async () => {
    api.importImages.mockResolvedValue({ items: [], failed: [{ id: '1', error: 'No allotment' }] });
    const onConfirm = vi.fn();
    const user = userEvent.setup();
    render(<ShutterstockPickerModal initialQuery="x" onConfirm={onConfirm} onCancel={vi.fn()} />);
    await user.click(await screen.findByTestId('ss-result-1'));
    await user.click(screen.getByText('Use selected (1)'));
    expect(await screen.findByText('No allotment')).toBeInTheDocument();
    expect(onConfirm).not.toHaveBeenCalled();
  });

  it('reports partial failures but still confirms the licensed ones', async () => {
    api.importImages.mockResolvedValue({ items: [{ attachmentId: 5, url: 'u' }], failed: [{ id: '2', error: 'x' }] });
    const onConfirm = vi.fn();
    const user = userEvent.setup();
    render(<ShutterstockPickerModal initialQuery="x" onConfirm={onConfirm} onCancel={vi.fn()} />);
    await user.click(await screen.findByTestId('ss-result-1'));
    await user.click(screen.getByTestId('ss-result-2'));
    await user.click(screen.getByText('Use selected (2)'));
    await waitFor(() => expect(onConfirm).toHaveBeenCalledWith([{ attachmentId: 5, url: 'u' }]));
  });
});
