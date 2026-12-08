import { describe, it, expect, vi } from 'vitest';
import { render, screen } from '@testing-library/react';

const board = {
  name: 'primekit-2026',
  tone: 'bold',
  industry: 'bold',
  entries: [
    { id: 'e1', type: 'screenshot', created_at: '', data: { url: 'https://www.instrument.com/', notes: 'Editorial type' } },
    { id: 'e2', type: 'palette', created_at: '', data: { colors: ['#141B24'] } },
  ],
};
vi.mock('../../context/ChatContext', () => ({ useChat: () => ({ moodboard: board }) }));

import { MoodboardPanel } from './MoodboardPanel';

describe('MoodboardPanel', () => {
  it('links each reference to its site and renders tone/industry chips', () => {
    const errors = vi.spyOn(console, 'error').mockImplementation(() => {});
    render(<MoodboardPanel />);
    const link = screen.getByRole('link', { name: /instrument\.com/ });
    expect(link.getAttribute('href')).toBe('https://www.instrument.com/');
    expect(link.getAttribute('rel')).toContain('noopener');
    expect(screen.getAllByText('bold')).toHaveLength(2);
    // tone === industry must not produce a duplicate-key warning.
    expect(errors.mock.calls.some((c) => String(c[0]).includes('same key'))).toBe(false);
    errors.mockRestore();
  });
});
