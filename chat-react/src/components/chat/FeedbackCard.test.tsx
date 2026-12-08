/**
 * Deliverable-feedback card: appears on the backend's `feedback_request` frame
 * (or the pending fetch after connect), takes a 1-5 rating + optional comment,
 * and never blocks the chat when the API fails.
 */
import '@testing-library/jest-dom/vitest';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { FeedbackCard } from '@/components/chat/FeedbackCard';
import { resetFeedbackPromptStore } from '@/hooks/useFeedbackPrompt';
import type { FeedbackPrompt } from '@/services/feedbackApi';

const h = vi.hoisted(() => ({
  handlers: new Map<string, (msg: any) => void>(),
  api: {
    pending: vi.fn(),
    respond: vi.fn(),
    dismiss: vi.fn(),
    optOut: vi.fn(),
  },
}));

vi.mock('@/context/ChatContext', () => ({
  useChat: () => ({ connectionStatus: 'connected' }),
}));

vi.mock('@/services/websocket', () => ({
  getWebSocketService: () => ({
    on: (type: string, handler: (msg: any) => void) => {
      h.handlers.set(type, handler);
      return () => { h.handlers.delete(type); };
    },
  }),
}));

vi.mock('@/services/feedbackApi', () => ({ feedbackApi: h.api }));

const prompt = (over: Partial<FeedbackPrompt> = {}): FeedbackPrompt => ({
  deliverableId: 'd1',
  type: 'landing_page',
  title: 'Spring Sale landing page',
  url: 'https://example.com/spring-sale',
  promptNumber: 1,
  maxPrompts: 3,
  previousRating: null,
  previousComment: null,
  changeSummary: null,
  ...over,
});

const push = (p: FeedbackPrompt) => act(() => { h.handlers.get('feedback_request')?.({ type: 'feedback_request', prompt: p }); });

beforeEach(() => {
  resetFeedbackPromptStore();
  h.handlers.clear();
  h.api.pending.mockReset().mockResolvedValue({ prompt: null });
  h.api.respond.mockReset().mockResolvedValue({ ok: true, status: 'pending', nextPromptAt: null });
  h.api.dismiss.mockReset().mockResolvedValue({ ok: true });
  h.api.optOut.mockReset().mockResolvedValue({ ok: true });
});
afterEach(() => cleanup());

describe('FeedbackCard', () => {
  it('stays hidden until a feedback_request frame arrives, then shows the deliverable', async () => {
    render(<FeedbackCard />);
    expect(screen.queryByTestId('feedback-card')).toBeNull();
    push(prompt());
    expect(await screen.findByTestId('feedback-card')).toBeInTheDocument();
    expect(screen.getByText('How did we do?')).toBeInTheDocument();
    expect(screen.getByText(/Spring Sale landing page/)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: /View it/ })).toHaveAttribute('href', 'https://example.com/spring-sale');
    expect(screen.getByText('What would you change?')).toBeInTheDocument();
    expect(screen.getAllByRole('radio')).toHaveLength(5);
  });

  it('submits the star rating and comment, and a 5 shows the thank-you', async () => {
    const user = userEvent.setup();
    h.api.respond.mockResolvedValue({ ok: true, status: 'satisfied', nextPromptAt: null });
    render(<FeedbackCard />);
    push(prompt());
    await user.click(await screen.findByRole('radio', { name: '5 out of 5 stars' }));
    await user.type(screen.getByLabelText('What would you change?'), '  Love it  ');
    await user.click(screen.getByText('Send feedback'));
    await waitFor(() => expect(h.api.respond).toHaveBeenCalledWith('d1', 5, '  Love it  '));
    expect(await screen.findByText('Thank you! Glad you like it.')).toBeInTheDocument();
  });

  it('a rating under 5 shows the "we\'ll check back" state', async () => {
    const user = userEvent.setup();
    render(<FeedbackCard />);
    push(prompt());
    await user.click(await screen.findByRole('radio', { name: '3 out of 5 stars' }));
    await user.click(screen.getByText('Send feedback'));
    await waitFor(() => expect(h.api.respond).toHaveBeenCalledWith('d1', 3, ''));
    expect(await screen.findByText(/We'll check back after making changes/)).toBeInTheDocument();
  });

  it('will not submit without a rating', async () => {
    const user = userEvent.setup();
    render(<FeedbackCard />);
    push(prompt());
    await user.click(await screen.findByText('Send feedback'));
    expect(h.api.respond).not.toHaveBeenCalled();
    expect(screen.getByRole('alert')).toHaveTextContent('Pick a star rating first.');
  });

  it('the arrow keys move the rating', async () => {
    const user = userEvent.setup();
    render(<FeedbackCard />);
    push(prompt());
    const first = await screen.findByRole('radio', { name: '1 out of 5 stars' });
    first.focus();
    await user.keyboard('{ArrowRight}{ArrowRight}');
    expect(screen.getByRole('radio', { name: '3 out of 5 stars' })).toHaveAttribute('aria-checked', 'true');
  });

  it('"Not now" calls dismiss and closes the card', async () => {
    const user = userEvent.setup();
    render(<FeedbackCard />);
    push(prompt());
    await user.click(await screen.findByText('Not now'));
    await waitFor(() => expect(h.api.dismiss).toHaveBeenCalledWith('d1'));
    await waitFor(() => expect(screen.queryByTestId('feedback-card')).toBeNull());
  });

  it('"Don\'t ask me again" asks to confirm, then calls opt-out', async () => {
    const user = userEvent.setup();
    render(<FeedbackCard />);
    push(prompt());
    await user.click(await screen.findByText("Don't ask me again"));
    expect(h.api.optOut).not.toHaveBeenCalled();
    expect(screen.getByText(/Stop asking for feedback/)).toBeInTheDocument();
    await user.click(screen.getByText('Yes, stop asking'));
    await waitFor(() => expect(h.api.optOut).toHaveBeenCalledTimes(1));
    expect(await screen.findByText(/We won't ask for feedback again/)).toBeInTheDocument();
  });

  it('a follow-up shows the previous rating and what changed', async () => {
    render(<FeedbackCard />);
    push(prompt({
      promptNumber: 2,
      previousRating: 3,
      previousComment: 'Hero is too busy',
      changeSummary: 'Simplified the hero and swapped the photos',
    }));
    const box = await screen.findByTestId('feedback-followup');
    expect(box).toHaveTextContent('Last time you rated this 3 out of 5.');
    expect(box).toHaveTextContent('Hero is too busy');
    expect(box).toHaveTextContent('Simplified the hero and swapped the photos');
  });

  it('a first ask shows no follow-up block', async () => {
    render(<FeedbackCard />);
    push(prompt());
    await screen.findByTestId('feedback-card');
    expect(screen.queryByTestId('feedback-followup')).toBeNull();
  });

  it('picks up a due follow-up from the pending endpoint on connect', async () => {
    h.api.pending.mockResolvedValue({ prompt: prompt({ deliverableId: 'd9', title: 'Pricing page', promptNumber: 2, previousRating: 4 }) });
    render(<FeedbackCard />);
    expect(await screen.findByText(/Pricing page/)).toBeInTheDocument();
    expect(h.api.pending).toHaveBeenCalledTimes(1);
  });

  it('only one card is visible at a time', async () => {
    render(<FeedbackCard />);
    push(prompt({ deliverableId: 'a', title: 'First page' }));
    await screen.findByText(/First page/);
    push(prompt({ deliverableId: 'b', title: 'Second page' }));
    expect(screen.getAllByTestId('feedback-card')).toHaveLength(1);
    expect(screen.queryByText(/Second page/)).toBeNull();
  });

  it('an API error shows inline and the card stays usable', async () => {
    const user = userEvent.setup();
    h.api.respond.mockRejectedValueOnce(Object.assign(new Error('Backend is down'), { status: 502 }));
    render(<FeedbackCard />);
    push(prompt());
    await user.click(await screen.findByRole('radio', { name: '4 out of 5 stars' }));
    await user.click(screen.getByText('Send feedback'));
    expect(await screen.findByRole('alert')).toHaveTextContent('Backend is down');
    // Still usable: retry succeeds.
    await user.click(screen.getByText('Send feedback'));
    await waitFor(() => expect(h.api.respond).toHaveBeenCalledTimes(2));
    expect(await screen.findByText(/We'll check back/)).toBeInTheDocument();
  });

  it('a failing pending fetch never breaks the chat', async () => {
    h.api.pending.mockRejectedValue(new Error('offline'));
    render(<FeedbackCard />);
    await waitFor(() => expect(h.api.pending).toHaveBeenCalled());
    expect(screen.queryByTestId('feedback-card')).toBeNull();
  });
});
