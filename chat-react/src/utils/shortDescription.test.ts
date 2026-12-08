import { describe, it, expect } from 'vitest';
import { shortDescription } from './shortDescription';

/**
 * Row blurbs. The inputs here are real: Composio catalog copy and a skill's
 * agent-facing trigger text, both of which run past a row's width and were
 * being cut mid-clause.
 */
describe('shortDescription', () => {
  it('drops the product name the row already shows', () => {
    expect(shortDescription(
      'Calendly',
      'Calendly is an appointment scheduling tool that automates meeting invitations, availability checks, and more.',
    )).toBe('Appointment scheduling tool that automates meeting…');
  });

  it('keeps the first clause and throws away the "and more" tail', () => {
    expect(shortDescription(
      'Canva',
      'Canva offers a drag-and-drop design suite for creating social media graphics, presentations, and more.',
    )).toBe('Canva offers a drag-and-drop design suite for…');
  });

  it('breaks on a word, never mid-word', () => {
    const out = shortDescription('X', 'aaaa bbbb cccc dddd eeee ffff gggg hhhh iiii jjjj kkkk llll');
    expect(out.endsWith(' ')).toBe(false);
    expect(out.split(' ').pop()).not.toBe('');
    expect(/\s\w{1,3}$/.test(out)).toBe(false);
  });

  it('leaves a blurb that is already short alone', () => {
    expect(shortDescription('Figma', 'Design context · Frames · Assets'))
      .toBe('Design context · Frames · Assets');
  });

  it('survives a name with regex characters in it', () => {
    // A naive `new RegExp(name)` throws on this; the name is escaped.
    expect(() => shortDescription('C++ (beta)', 'C++ (beta) is a thing that does something useful here'))
      .not.toThrow();
  });

  it('handles a missing description', () => {
    expect(shortDescription('Anything', undefined)).toBe('');
    expect(shortDescription('Anything', '   ')).toBe('');
  });
});
