/**
 * "Image source" question: Shutterstock picker, web-image disclaimer, saved
 * preference, and the not-connected path. shutterstockApi is mocked (no network).
 */
import '@testing-library/jest-dom/vitest';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { QuestionBlock, type Question } from './QuestionBlock';
import { IMAGE_SOURCE_PREF_KEY } from '../../utils/imageSource';

vi.setConfig({ testTimeout: 20000 });

const api = vi.hoisted(() => ({
  status: vi.fn(),
  search: vi.fn(),
  importImages: vi.fn(),
}));
vi.mock('../../services/shutterstockApi', () => ({ shutterstockApi: api }));

const WEB_TEXT = 'Images picked from the web may not be licensed for commercial use. WPOS is not responsible if they are used for professional or commercial purposes. Use licensed images (Shutterstock) or AI-generated images for client work.';

const question: Question[] = [{
  header: 'Image source',
  question: 'Where should the images for this page come from?',
  options: [
    { label: 'Shutterstock', description: 'query: modern dental clinic reception' },
    { label: 'AI-generated', description: 'Uses credits' },
    { label: 'Free web images', description: 'Not licensed for commercial use' },
  ],
}];

const hit = (id: string) => ({ id, description: `img ${id}`, previewUrl: `https://thumb/${id}.jpg` });

beforeEach(() => {
  window.localStorage.clear();
  api.status.mockReset().mockResolvedValue({ connected: true });
  api.search.mockReset().mockResolvedValue({ page: 1, totalCount: 2, results: [hit('1'), hit('2')] });
  api.importImages.mockReset().mockResolvedValue({
    items: [
      { attachmentId: 12, url: 'https://site/12.jpg' },
      { attachmentId: 15, url: 'https://site/15.jpg' },
    ],
    failed: [],
  });
});
afterEach(() => cleanup());

const submit = () => screen.getByText('Submit');

describe('Image source question', () => {
  it('Shutterstock opens the picker pre-filled, imports the selection and answers with attachment IDs', async () => {
    const onSubmit = vi.fn();
    const user = userEvent.setup();
    render(<QuestionBlock questions={question} onSubmit={onSubmit} />);
    await user.click(screen.getByText('Shutterstock'));
    await user.click(submit());

    const input = await screen.findByLabelText('Search Shutterstock');
    expect(input).toHaveValue('modern dental clinic reception');
    await waitFor(() => expect(api.search).toHaveBeenCalledWith('modern dental clinic reception', 1));

    await user.click(await screen.findByTestId('ss-result-1'));
    await user.click(screen.getByTestId('ss-result-2'));
    await user.click(screen.getByText('Use selected (2)'));

    await waitFor(() => expect(onSubmit).toHaveBeenCalledTimes(1));
    expect(api.importImages).toHaveBeenCalledWith(['1', '2'], 'modern dental clinic reception');
    const answer = onSubmit.mock.calls[0][0]['Image source'] as string;
    expect(answer).toContain('Shutterstock - use these Media Library attachment IDs: 12, 15');
    expect(answer).not.toContain('thumb');
  });

  it('cancelling the picker sends nothing and the question stays open', async () => {
    const onSubmit = vi.fn();
    const user = userEvent.setup();
    render(<QuestionBlock questions={question} onSubmit={onSubmit} />);
    await user.click(screen.getByText('Shutterstock'));
    await user.click(submit());
    await screen.findByTestId('shutterstock-picker');
    await user.click(screen.getByLabelText('Close'));
    await waitFor(() => expect(screen.queryByTestId('shutterstock-picker')).toBeNull());
    expect(onSubmit).not.toHaveBeenCalled();
    expect(screen.getByText('Submit')).toBeInTheDocument();
  });

  it('when Shutterstock is not connected the option reads Connect Shutterstock and opens connectors without submitting', async () => {
    api.status.mockResolvedValue({ connected: false });
    const onSubmit = vi.fn();
    const onConnect = vi.fn();
    const user = userEvent.setup();
    render(<QuestionBlock questions={question} onSubmit={onSubmit} onConnectShutterstock={onConnect} />);
    await user.click(await screen.findByText('Connect Shutterstock'));
    await user.click(submit());
    await waitFor(() => expect(onConnect).toHaveBeenCalledTimes(1));
    expect(onSubmit).not.toHaveBeenCalled();
    expect(api.search).not.toHaveBeenCalled();
    // The other sources are unaffected.
    expect(screen.getByText(/^AI-generated/)).toBeInTheDocument();
  });

  it('drifted agent labels still show Connect Shutterstock and never register as Shutterstock', async () => {
    api.status.mockResolvedValue({ connected: false });
    const drifted: Question[] = [{
      header: 'Image source',
      question: 'Where should the images come from?',
      options: [
        { label: 'query: landscaped garden lawn', description: '' },
        { label: 'A custom photo made for you (costs credits)', description: '' },
        { label: 'May not be licensed for commercial use', description: '' },
      ],
    }];
    const onSubmit = vi.fn();
    const onConnect = vi.fn();
    const user = userEvent.setup();
    render(<QuestionBlock questions={drifted} onSubmit={onSubmit} onConnectShutterstock={onConnect} />);
    await user.click(await screen.findByText('Connect Shutterstock'));
    await user.click(submit());
    await waitFor(() => expect(onConnect).toHaveBeenCalledTimes(1));
    expect(onSubmit).not.toHaveBeenCalled();
    expect(screen.getByText(/^AI-generated/)).toBeInTheDocument();
    expect(screen.getByText(/^Free web images/)).toBeInTheDocument();
  });

  it('Free web images requires the disclaimer: cancel sends nothing, accept sends the accepted answer', async () => {
    const onSubmit = vi.fn();
    const user = userEvent.setup();
    render(<QuestionBlock questions={question} onSubmit={onSubmit} />);
    await user.click(screen.getByText(/^Free web images/));
    await user.click(submit());
    expect(await screen.findByText(WEB_TEXT)).toBeInTheDocument();
    await user.click(screen.getByText('Cancel'));
    await waitFor(() => expect(screen.queryByText(WEB_TEXT)).toBeNull());
    expect(onSubmit).not.toHaveBeenCalled();

    await user.click(submit());
    await screen.findByText(WEB_TEXT);
    await user.click(screen.getByText('Accept'));
    await waitFor(() => expect(onSubmit).toHaveBeenCalledTimes(1));
    expect(onSubmit.mock.calls[0][0]['Image source']).toBe('Free web images - disclaimer accepted');
  });

  it('AI-generated submits straight away', async () => {
    const onSubmit = vi.fn();
    const user = userEvent.setup();
    render(<QuestionBlock questions={question} onSubmit={onSubmit} />);
    await user.click(screen.getByText(/^AI-generated/));
    await user.click(submit());
    await waitFor(() => expect(onSubmit).toHaveBeenCalledTimes(1));
    expect(onSubmit.mock.calls[0][0]['Image source']).toBe('AI-generated');
    expect(api.search).not.toHaveBeenCalled();
  });

  it('"Always use this source" stores the preference and auto-answers the next question', async () => {
    const user = userEvent.setup();
    const first = vi.fn();
    const { unmount } = render(<QuestionBlock questions={question} onSubmit={first} />);
    await user.click(screen.getByLabelText('Always use this source'));
    await user.click(screen.getByText(/^AI-generated/));
    await user.click(submit());
    await waitFor(() => expect(first).toHaveBeenCalledTimes(1));
    expect(window.localStorage.getItem(IMAGE_SOURCE_PREF_KEY)).toBe('ai');
    unmount();

    const second = vi.fn();
    render(<QuestionBlock questions={question} onSubmit={second} />);
    await waitFor(() => expect(second).toHaveBeenCalledTimes(1));
    expect(second.mock.calls[0][0]['Image source']).toBe('AI-generated');
  });

  it('a stored web preference still shows the disclaimer until it was accepted with the preference', async () => {
    window.localStorage.setItem(IMAGE_SOURCE_PREF_KEY, 'web');
    const onSubmit = vi.fn();
    render(<QuestionBlock questions={question} onSubmit={onSubmit} />);
    expect(await screen.findByText(WEB_TEXT)).toBeInTheDocument();
    expect(onSubmit).not.toHaveBeenCalled();
  });

  it('Reset image source preference clears the stored choice', async () => {
    window.localStorage.setItem(IMAGE_SOURCE_PREF_KEY, 'web');
    const user = userEvent.setup();
    render(<QuestionBlock questions={question} onSubmit={vi.fn()} />);
    await screen.findByText(WEB_TEXT);
    await user.click(screen.getByText('Cancel'));
    await user.click(screen.getByText('Reset image source preference'));
    expect(window.localStorage.getItem(IMAGE_SOURCE_PREF_KEY)).toBeNull();
  });

  it('other questions are untouched: no status call, plain synchronous submit', async () => {
    const onSubmit = vi.fn();
    const user = userEvent.setup();
    render(<QuestionBlock questions={[{ header: 'Layout', question: 'Pick', options: [{ label: 'One' }, { label: 'Two' }] }]} onSubmit={onSubmit} />);
    await user.click(screen.getByText('One'));
    await user.click(submit());
    expect(onSubmit).toHaveBeenCalledTimes(1);
    expect(api.status).not.toHaveBeenCalled();
  });
});
