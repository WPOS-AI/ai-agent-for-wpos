/** Members without the "connect connectors" grant can browse but not import Shutterstock images. */
import '@testing-library/jest-dom/vitest';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import { QuestionBlock, type Question } from './QuestionBlock';
import { ShutterstockPickerModal } from './ShutterstockPickerModal';

vi.setConfig({ testTimeout: 20000 });

const api = vi.hoisted(() => ({ status: vi.fn(), search: vi.fn(), importImages: vi.fn() }));
vi.mock('../../services/shutterstockApi', () => ({ shutterstockApi: api }));
const perms = vi.hoisted(() => ({ canConnectConnectors: '' }));
vi.mock('../../hooks/useMemberPermissions', () => ({
  useMemberPermissions: () => ({ canConnectConnectors: perms.canConnectConnectors }),
}));

const question: Question[] = [{
  header: 'Image source',
  question: 'Where should the images for this page come from?',
  options: [
    { label: 'Shutterstock', description: 'query: dental clinic' },
    { label: 'AI-generated', description: 'Uses credits' },
    { label: 'Free web images', description: 'Not licensed for commercial use' },
  ],
}];
const hit = (id: string) => ({ id, description: `img ${id}`, previewUrl: `https://thumb/${id}.jpg` });

beforeEach(() => {
  window.localStorage.clear();
  perms.canConnectConnectors = '';
  api.status.mockReset().mockResolvedValue({ connected: true });
  api.search.mockReset().mockResolvedValue({ page: 1, totalCount: 1, results: [hit('1')] });
});
afterEach(() => cleanup());

describe('Shutterstock import gate', () => {
  it('member without the grant: picker still searches, Use selected stays disabled with a tooltip', async () => {
    perms.canConnectConnectors = '0';
    render(<ShutterstockPickerModal initialQuery="x" onConfirm={vi.fn()} onCancel={vi.fn()} />);
    await screen.findByTestId('ss-result-1');
    screen.getByTestId('ss-result-1').click();
    const btn = (await screen.findByText(/Use selected/)).closest('button')!;
    expect(btn).toBeDisabled();
    expect(btn).toHaveAttribute('title', 'Ask your workspace owner to let you import images');
  });

  it('member without the grant: Shutterstock is not offered as an image source', () => {
    perms.canConnectConnectors = '0';
    render(<QuestionBlock questions={question} onSubmit={vi.fn()} />);
    expect(screen.queryByText('Shutterstock')).not.toBeInTheDocument();
    expect(screen.getByText(/AI-generated/)).toBeInTheDocument();
  });

  it.each(['1', ''])('owner / granted member (flag %j): unchanged', async (flag) => {
    perms.canConnectConnectors = flag;
    const { unmount } = render(<ShutterstockPickerModal initialQuery="x" onConfirm={vi.fn()} onCancel={vi.fn()} />);
    await screen.findByTestId('ss-result-1');
    screen.getByTestId('ss-result-1').click();
    const btn = (await screen.findByText('Use selected (1)')).closest('button')!;
    expect(btn).toBeEnabled();
    expect(btn).not.toHaveAttribute('title');
    unmount();
    render(<QuestionBlock questions={question} onSubmit={vi.fn()} />);
    expect(screen.getByText('Shutterstock')).toBeInTheDocument();
  });
});
