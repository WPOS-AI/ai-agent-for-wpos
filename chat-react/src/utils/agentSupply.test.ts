import { describe, it, expect } from 'vitest';
import { parseAgentSupply, runsOnOwnKey, runsOnOwnPlan, supplyProviderLabelKey } from './agentSupply';

describe('parseAgentSupply', () => {
  it('reads the backend shapes', () => {
    expect(parseAgentSupply({ mode: 'byok', kind: 'anthropic_api_key' })).toEqual({ mode: 'byok', kind: 'anthropic_api_key' });
    expect(parseAgentSupply({ mode: 'wpos', kind: null })).toEqual({ mode: 'wpos', kind: null });
    expect(parseAgentSupply({ mode: 'none' })).toEqual({ mode: 'none', kind: null });
  });

  it('returns null for older backends and junk, so nothing changes', () => {
    expect(parseAgentSupply(undefined)).toBeNull();
    expect(parseAgentSupply(null)).toBeNull();
    expect(parseAgentSupply('byok')).toBeNull();
    expect(parseAgentSupply({ mode: 'free' })).toBeNull();
    expect(parseAgentSupply({ kind: 'anthropic_api_key' })).toBeNull();
  });
});

describe('runsOnOwnKey', () => {
  it('is true for the workspace key and the person\'s own plan, nothing else', () => {
    expect(runsOnOwnKey({ mode: 'byok', kind: 'openai_api_key' })).toBe(true);
    expect(runsOnOwnKey({ mode: 'subscription', kind: 'claude_subscription' })).toBe(true);
    expect(runsOnOwnKey({ mode: 'wpos', kind: null })).toBe(false);
    expect(runsOnOwnKey({ mode: 'none', kind: null })).toBe(false);
    expect(runsOnOwnKey(null)).toBe(false);
    expect(runsOnOwnKey(undefined)).toBe(false);
  });
});

describe('supplyProviderLabelKey', () => {
  it('names the provider', () => {
    expect(supplyProviderLabelKey('anthropic_api_key')).toBe('shell.credits.providerAnthropic');
    expect(supplyProviderLabelKey('openai_api_key')).toBe('shell.credits.providerOpenAi');
    expect(supplyProviderLabelKey(null)).toBe('shell.credits.providerGeneric');
  });
});

describe('own Claude plan', () => {
  it('parses and is recognised', () => {
    const s = parseAgentSupply({ mode: 'subscription', kind: 'claude_subscription' });
    expect(s).toEqual({ mode: 'subscription', kind: 'claude_subscription' });
    expect(runsOnOwnPlan(s)).toBe(true);
    expect(runsOnOwnPlan({ mode: 'byok', kind: 'anthropic_api_key' })).toBe(false);
    expect(runsOnOwnPlan(null)).toBe(false);
  });
});
