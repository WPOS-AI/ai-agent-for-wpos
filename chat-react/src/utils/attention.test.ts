import { describe, expect, it } from 'vitest';
import { clearAttentionError, nextAttention } from './attention';

describe('nextAttention', () => {
  it('a later done replaces an earlier error', () => {
    expect(nextAttention({ a: 'error' }, 'a', 'done')).toEqual({ a: 'done' });
  });
  it('a later question replaces an earlier error', () => {
    expect(nextAttention({ a: 'error' }, 'a', 'question')).toEqual({ a: 'question' });
  });
  it('a real failure still sets error', () => {
    expect(nextAttention({ a: 'done' }, 'a', 'error')).toEqual({ a: 'error' });
  });
  it('is a no-op for the same kind', () => {
    const prev = { a: 'done' as const };
    expect(nextAttention(prev, 'a', 'done')).toBe(prev);
  });
});

describe('clearAttentionError', () => {
  it('drops only an error flag', () => {
    expect(clearAttentionError({ a: 'error', b: 'done' }, 'a')).toEqual({ b: 'done' });
    const prev = { a: 'question' as const };
    expect(clearAttentionError(prev, 'a')).toBe(prev);
  });
});
