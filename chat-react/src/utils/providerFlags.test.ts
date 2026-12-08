import { describe, it, expect } from 'vitest';
import { applyProviderFlags, readProviderFlags } from './modelHandshake';

const ALL = ['sonnet', 'opus', 'codex', 'gpt-6-astra'] as const;

describe('provider kill switches', () => {
  it('hides Codex only when its flag is explicitly false', () => {
    expect(applyProviderFlags([...ALL], { 'provider-codex-enabled': false })).toEqual(['sonnet', 'opus']);
  });
  it('hides Claude only when its flag is explicitly false', () => {
    expect(applyProviderFlags([...ALL], { 'provider-claude-enabled': false })).toEqual(['codex', 'gpt-6-astra']);
  });
  it('fails open: missing, empty or malformed flags change nothing', () => {
    expect(applyProviderFlags([...ALL], undefined)).toEqual([...ALL]);
    expect(applyProviderFlags([...ALL], {})).toEqual([...ALL]);
    expect(applyProviderFlags([...ALL], readProviderFlags({ 'provider-codex-enabled': 'false' }))).toEqual([...ALL]);
    expect(readProviderFlags(null)).toEqual({});
  });
  it('passes a null choice list through', () => {
    expect(applyProviderFlags(null, { 'provider-codex-enabled': false })).toBeNull();
  });
});
