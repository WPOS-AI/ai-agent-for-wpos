import { describe, it, expect } from 'vitest';
import { handoffPrereqMessage } from './handoffPrereq';

/**
 * The refusal names only what is actually missing.
 *
 * One combined sentence for every case is what this replaced: an agency who had
 * filled the name and forgotten the password was told to enter both, and went
 * looking for a field that was already correct.
 */
describe('handoffPrereqMessage', () => {
  it('asks for the name alone when only the name is missing', () => {
    const msg = handoffPrereqMessage(true, false);
    expect(msg).toBe('Please enter an agency name first.');
    expect(msg.toLowerCase()).not.toContain('password');
  });

  it('asks for the password alone when only the password is missing', () => {
    const msg = handoffPrereqMessage(false, true);
    expect(msg).toBe('Please enter a handoff password.');
    expect(msg.toLowerCase()).not.toContain('agency name');
  });

  it('asks for both only when both are missing', () => {
    expect(handoffPrereqMessage(true, true)).toBe(
      'Please enter an agency name and a handoff password.'
    );
  });
});
