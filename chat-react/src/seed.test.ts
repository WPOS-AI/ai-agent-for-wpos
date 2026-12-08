/**
 * WI-05 seed test — proves the vitest scaffold works end to end:
 * TS transform, `@/` alias resolution, jsdom environment, and coverage.
 *
 * Exercises small pure utils only. Real suites land in WI-30+.
 */
import { describe, expect, it } from 'vitest';
import { cn } from '@/utils/cn';
import { truncateText, truncateWords } from '@/utils/truncateText';

describe('WI-05 vitest scaffold seed', () => {
  it('cn merges class names and drops falsy values', () => {
    expect(cn('a', false, 'b', null, undefined, 'c')).toBe('a b c');
    expect(cn()).toBe('');
  });

  it('truncateText returns short text unchanged', () => {
    expect(truncateText('short', 100)).toBe('short');
  });

  it('truncateText cuts at a word boundary and appends the ellipsis', () => {
    expect(truncateText('This is a very long description that goes on', 20)).toBe(
      'This is a very long…'
    );
  });

  it('truncateWords keeps the first N words and strips dangling punctuation', () => {
    expect(truncateWords('one two, three four', 2)).toBe('one two…');
    expect(truncateWords('one two', 8)).toBe('one two');
  });

  it('runs in a jsdom environment', () => {
    const el = document.createElement('div');
    el.textContent = 'jsdom is live';
    document.body.appendChild(el);
    expect(document.body.textContent).toContain('jsdom is live');
  });
});
