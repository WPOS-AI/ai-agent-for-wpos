import { describe, expect, it } from 'vitest';
import { openingMessage, ticketMeta } from './SupportPanel';
import type { Ticket } from '../../types';

const base = { id: '1', type: 'bug', title: 'Save broken', status: 'open', priority: 'normal', created_at: '', updated_at: '' } as Ticket;

describe('SupportPanel ticket text', () => {
  it('shows the description under the title (RB-01)', () => {
    expect(openingMessage({ ...base, description: 'Clicked Save, nothing.' })).toBe('Save broken\n\nClicked Save, nothing.');
    expect(openingMessage({ ...base, description: '  ' })).toBe('Save broken');
  });

  it('labels type and severity (RB-06)', () => {
    expect(ticketMeta({ type: 'feature', severity: 'minor' })).toBe('Feature request · Minor');
    expect(ticketMeta({ type: 'question' })).toBe('Question');
  });
});
