/**
 * Pins the connect handshake's one dangerous case: a browser that has never
 * chosen a model must not write one.
 *
 * The plugin's initializer falls back to 'sonnet' and the backend's to 'opus',
 * and `model` alone cannot tell "the user picked Balanced" from "nobody picked
 * anything". The first version of this handshake asserted `model` regardless —
 * which sent set_model, wrote accounts.model_preference account-wide, and (since
 * a stored tier outranks the agent floor) pinned every account to whatever the
 * first browser to connect happened to default to. Nobody would have chosen it
 * and nobody could tell it had been chosen for them.
 *
 * Reviewer's ask on plugin PR #310: "a browser with no saved
 * preference does not write one" is the assertion that stops this reopening.
 */
import { describe, expect, it } from 'vitest';
import { resolveModelHandshake } from '@/utils/modelHandshake';

describe('Codex runtime override', () => {
  it('displays the server override without replacing an existing Claude preference', () => {
    expect(resolveModelHandshake({ model: 'codex', provider: 'codex', runtimeOverride: true, stored: true }, 'opus', true))
      .toEqual({ type: 'display', model: 'codex' });
  });

  it('does not write the runtime override back when returning to Claude', () => {
    expect(resolveModelHandshake({ model: 'opus', stored: false }, 'codex', true))
      .toEqual({ type: 'display', model: 'opus' });
    expect(resolveModelHandshake({ model: 'sonnet', stored: true }, 'codex', true))
      .toEqual({ type: 'adopt', model: 'sonnet' });
  });
});

describe('backend has no stored preference (stored: false)', () => {
  it('does not assert when nobody has chosen — shows what will run instead', () => {
    const action = resolveModelHandshake({ model: 'opus', stored: false }, 'sonnet', false);
    expect(action).toEqual({ type: 'display', model: 'opus' });
    // 'display' is the whole point: no set_model, no localStorage write, so the
    // account stays unset and the agent floor keeps applying.
    expect(action.type).not.toBe('assert');
  });

  it('asserts a real choice this browser holds', () => {
    // Someone picked Balanced here, but the account row is empty — the write
    // failed, or the account was reset. That is a decision worth restoring.
    expect(resolveModelHandshake({ model: 'opus', stored: false }, 'sonnet', true))
      .toEqual({ type: 'assert', model: 'sonnet' });
  });

  it('leaves the picker alone if the announced fallback is unusable', () => {
    expect(resolveModelHandshake({ model: 'gpt-4', stored: false }, 'sonnet', false))
      .toEqual({ type: 'ignore' });
    expect(resolveModelHandshake({ stored: false }, 'sonnet', false))
      .toEqual({ type: 'ignore' });
  });
});

describe('backend has a stored preference', () => {
  it('adopts it — this is what carries a switch between devices', () => {
    expect(resolveModelHandshake({ model: 'opus', stored: true }, 'sonnet', false))
      .toEqual({ type: 'adopt', model: 'opus' });
  });

  it('adopts when stored is absent, for older backends', () => {
    // They only ever sent model_set when they DID have a preference, so an
    // absent flag must not be read as "this is my fallback".
    expect(resolveModelHandshake({ model: 'opus' }, 'sonnet', false))
      .toEqual({ type: 'adopt', model: 'opus' });
  });

  it('folds legacy tiers an old backend may echo back', () => {
    expect(resolveModelHandshake({ model: 'haiku', stored: true }, 'opus', true))
      .toEqual({ type: 'adopt', model: 'sonnet' });
    for (const legacy of ['fable', 'fable-1m', 'opus-1m']) {
      expect(resolveModelHandshake({ model: legacy, stored: true }, 'sonnet', true))
        .toEqual({ type: 'adopt', model: 'opus' });
    }
  });

  it('ignores a model it cannot display', () => {
    expect(resolveModelHandshake({ model: 'something-else', stored: true }, 'sonnet', true))
      .toEqual({ type: 'ignore' });
  });
});
