import { describe, it, expect } from 'vitest';
import { formatTokensCompact, formatContextTooltip } from './formatTokens';

describe('formatTokensCompact', () => {
  it.each([
    [0, '0'],
    [950, '950'],
    [999, '999'],
    [1000, '1k'],
    [168_452, '168k'],
    [200_000, '200k'],
    [999_600, '1M'],
    [1_000_000, '1M'],
    [1_234_567, '1.2M'],
    [2_000_000, '2M'],
  ])('%d -> %s', (n, out) => {
    expect(formatTokensCompact(n)).toBe(out);
  });
});

describe('formatContextTooltip', () => {
  it('shows exact tokens, percentage and credits', () => {
    expect(formatContextTooltip(168_452, 1_000_000, 12_345)).toBe(
      '168,452 / 1,000,000 tokens (16.8%) · 12,345 credits used',
    );
  });

  it('omits credits until they load and handles 0 used', () => {
    expect(formatContextTooltip(0, 200_000, null)).toBe('0 / 200,000 tokens (0%)');
  });

  it('singular credit', () => {
    expect(formatContextTooltip(1000, 1_000_000, 1)).toBe('1,000 / 1,000,000 tokens (0.1%) · 1 credit used');
  });
});
