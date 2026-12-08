/**
 * Pins that a question closed with ✕ stays closed after a page refresh.
 *
 * The bug: dismissing only flipped React state, so reloading the page rebuilt
 * the question from history — still unanswered, so still live — and it popped
 * open again. A remount stands in for the refresh here.
 */
import '@testing-library/jest-dom/vitest';
import { afterEach, describe, expect, it } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { QuestionBlock, type Question } from '@/components/chat/QuestionBlock';
import { questionKeyFromText } from '@/utils/dismissedQuestions';

const QUESTIONS: Question[] = [
  { question: 'Which colour for the heading?', header: 'colour', options: [{ label: 'Red' }, { label: 'Blue' }] },
];

afterEach(() => {
  cleanup();
  localStorage.clear();
});

describe('dismissing a question', () => {
  it('stays dismissed after the page is reloaded', () => {
    const first = render(<QuestionBlock questions={QUESTIONS} onSubmit={() => {}} persistKey="tool:toolu_1" />);
    expect(screen.getByText('Which colour for the heading?')).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'Dismiss question' }));
    first.unmount();

    // "Refresh": the same question mounts again from history.
    render(<QuestionBlock questions={QUESTIONS} onSubmit={() => {}} persistKey="tool:toolu_1" />);
    expect(screen.queryByRole('button', { name: 'Dismiss question' }), 'no live question again').toBeNull();
    expect(screen.getByText('Question dismissed')).toBeInTheDocument();
  });

  it('does not hide a different question', () => {
    const first = render(<QuestionBlock questions={QUESTIONS} onSubmit={() => {}} persistKey="tool:toolu_1" />);
    fireEvent.click(screen.getByRole('button', { name: 'Dismiss question' }));
    first.unmount();

    render(<QuestionBlock questions={QUESTIONS} onSubmit={() => {}} persistKey="tool:toolu_2" />);
    expect(screen.getByRole('button', { name: 'Dismiss question' })).toBeInTheDocument();
  });

  it('keys text-parsed questions by their text, which survives a reload', () => {
    const text = 'Pick one:\n```ask\n{"questions":[]}\n```';
    expect(questionKeyFromText('ask', text)).toBe(questionKeyFromText('ask', text));
    expect(questionKeyFromText('ask', text)).not.toBe(questionKeyFromText('ask', text + ' '));
  });
});
