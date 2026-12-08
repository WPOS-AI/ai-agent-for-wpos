import { describe, it, expect } from 'vitest';
import { setupSteps } from './ComposioSetupModal';

describe('setupSteps', () => {
  it('tells a Jotform user exactly where the API key is', () => {
    const steps = setupSteps({ slug: 'jotform', name: 'Jotform' }, 'API_KEY');
    expect(steps.join(' ')).toContain('My Account > API');
    expect(steps.join(' ')).not.toMatch(/composio/i);
  });

  it('falls back to generic key steps naming the toolkit', () => {
    const steps = setupSteps({ slug: 'acme', name: 'Acme' }, 'API_KEY');
    expect(steps[0]).toBe('Sign in to your Acme account.');
    expect(steps[1]).toContain('create a new API key');
  });

  it('points OAuth setups at the redirect URL link', () => {
    expect(setupSteps({ slug: 'x', name: 'X' }, 'OAUTH2').join(' ')).toContain('Redirect URL');
  });
});
