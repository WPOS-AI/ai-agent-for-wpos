/**
 * The Moodboard page in the Design System's design system: its sections, their
 * counts, the empty state, and that every kind of entry still shows.
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';

const h = vi.hoisted(() => ({ board: null as unknown }));
vi.mock('../../context/ChatContext', () => ({ useChat: () => ({ moodboard: h.board }) }));

import { MoodboardPanel } from './MoodboardPanel';

afterEach(cleanup);

const entry = (id: string, type: string, data: Record<string, unknown>) => ({ id, type, created_at: '', data });

const full = {
  name: 'acme-2026',
  tone: 'warm',
  industry: 'home services',
  entries: [
    entry('e1', 'screenshot', { url: 'https://www.instrument.com/', notes: 'Editorial type' }),
    entry('e2', 'screenshot', { url: 'https://example.com/work', notes: 'Grid rhythm' }),
    entry('e3', 'palette', { colors: [{ hex: '#2F4A3C', name: 'Forest' }, '#B5643F'] }),
    entry('e4', 'font', { fontFamily: 'Playfair Display', fontSize: '28px', fontWeight: '700', label: 'Headline' }),
    entry('e5', 'note', { text: 'Keep it calm, never loud', category: 'tone' }),
  ],
};

describe('MoodboardPanel design', () => {
  it('titles the page with the board name and shows the tone and industry pills', () => {
    h.board = full;
    render(<MoodboardPanel />);
    expect(screen.getByRole('heading', { name: 'acme-2026' })).toBeTruthy();
    expect(screen.getByText("What the agent collected to steer this site's design.")).toBeTruthy();
    expect(screen.getByText('warm')).toBeTruthy();
    expect(screen.getByText('home services')).toBeTruthy();
  });

  it('shows each kind of entry under its own section title, with real counts', () => {
    h.board = full;
    render(<MoodboardPanel />);
    for (const title of ['References', 'Colors']) expect(screen.getByRole('heading', { name: title })).toBeTruthy();
    expect(screen.getByText('2 references')).toBeTruthy();
    expect(screen.getByText('2 colors')).toBeTruthy();
  });

  it('links each reference to its site, safely', () => {
    h.board = full;
    render(<MoodboardPanel />);
    const link = screen.getByRole('link', { name: /instrument\.com/ });
    expect(link.getAttribute('href')).toBe('https://www.instrument.com/');
    expect(link.getAttribute('rel')).toBe('noopener noreferrer');
    expect(link.getAttribute('target')).toBe('_blank');
  });

  it('draws colours with their hex and name', () => {
    h.board = full;
    render(<MoodboardPanel />);
    expect(screen.getByText('#2F4A3C')).toBeTruthy();
    expect(screen.getByText('Forest')).toBeTruthy();
    expect(screen.getByText('#B5643F')).toBeTruthy();
  });

  it('falls back to the page title when the board has no name', () => {
    h.board = { ...full, name: '' };
    render(<MoodboardPanel />);
    expect(screen.getByRole('heading', { name: 'Moodboard' })).toBeTruthy();
  });

  it('shows an empty state, not an empty page, when there is no board', () => {
    h.board = null;
    render(<MoodboardPanel />);
    expect(screen.getByRole('status')).toBeTruthy();
    expect(screen.queryByRole('link')).toBeNull();
  });

  it('keeps an entry with nothing to show or link as a caption among the notes', () => {
    h.board = { name: 'b', tone: '', industry: '', entries: [entry('x', 'brand_asset', { caption: 'Logo files live in the manifest' })] };
    render(<MoodboardPanel />);
    expect(screen.getByText(/Logo files live in the manifest/)).toBeTruthy();
    expect(screen.getByText(/brand asset/)).toBeTruthy();
    expect(screen.getByRole('heading', { name: 'Notes' })).toBeTruthy();
  });

  it('shows no section for an entry type the board does not have', () => {
    h.board = { name: 'b', tone: '', industry: '', entries: [entry('c', 'palette', { colors: ['#112233'] })] };
    render(<MoodboardPanel />);
    expect(screen.queryByRole('heading', { name: 'References' })).toBeNull();
    expect(screen.queryByRole('heading', { name: 'Notes' })).toBeNull();
    expect(screen.getByRole('heading', { name: 'Colors' })).toBeTruthy();
  });
});
