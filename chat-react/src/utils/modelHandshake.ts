/**
 * What to do with a `model_set` frame from the backend.
 *
 * Extracted from the ChatContext handler so the decision can be tested without
 * rendering a provider — and because it is the point where the two repos'
 * defaults meet. The plugin's initializer falls back to `sonnet`; the backend
 * falls back to `opus`. Nothing reconciled them, which is how the picker came
 * to read "Balanced" over a session that spawned Opus on every turn.
 *
 * The rule that matters: a tier nobody chose must never become a durable
 * account setting. Asserting the initializer's fallback would write it to
 * `accounts.model_preference` — account-wide, outranking the agent floor — so
 * from the first browser that connected, the account's model would be one no
 * human had picked and could not be un-picked.
 */

export type ModelChoice = 'sonnet' | 'opus' | 'codex' | 'gpt-6-astra' | 'gpt-6.1-sol' | 'gpt-6-luna';
export const isCodexChoice = (choice: ModelChoice): boolean =>
  choice === 'codex' || choice === 'gpt-6-astra' || choice === 'gpt-6.1-sol' || choice === 'gpt-6-luna';

/** PostHog kill switches evaluated by the backend and sent on `model_set`. A
 *  flag is only honoured when it is explicitly `false`: absent, malformed or
 *  missing flags mean "enabled", so an outage can never hide a model. */
export type ProviderFlags = Record<string, boolean> | null | undefined;
export const FLAG_CODEX = 'provider-codex-enabled';
export const FLAG_CLAUDE = 'provider-claude-enabled';

export function readProviderFlags(raw: unknown): Record<string, boolean> {
  if (!raw || typeof raw !== 'object') return {};
  const out: Record<string, boolean> = {};
  for (const [k, v] of Object.entries(raw as Record<string, unknown>)) if (typeof v === 'boolean') out[k] = v;
  return out;
}

export function applyProviderFlags(choices: ModelChoice[] | null, flags: ProviderFlags): ModelChoice[] | null {
  if (!choices || !flags) return choices;
  const hideCodex = flags[FLAG_CODEX] === false;
  const hideClaude = flags[FLAG_CLAUDE] === false;
  if (!hideCodex && !hideClaude) return choices;
  return choices.filter((c) => (isCodexChoice(c) ? !hideCodex : !hideClaude));
}

export interface ModelSetFrame {
  model?: string;
  provider?: string;
  runtimeOverride?: boolean;
  /** Absent on older backends, which only sent this when they DID have one. */
  stored?: boolean;
}

export type ModelHandshakeAction =
  /** Backend has a stored preference — take it (this is what syncs devices). */
  | { type: 'adopt'; model: ModelChoice }
  /** Backend has none and this browser holds a real choice — restore it. */
  | { type: 'assert'; model: ModelChoice }
  /** Nobody chose: show what will actually run, but save nothing anywhere. */
  | { type: 'display'; model: ModelChoice }
  /** Unusable frame — leave the picker alone. */
  | { type: 'ignore' };

const TIERS: readonly string[] = ['sonnet', 'opus'];

/** Retired/legacy values older clients and rows still carry. */
export function toTier(value: string | undefined): ModelChoice | null {
  if (!value) return null;
  if (value === 'haiku') return 'sonnet';
  if (value === 'fable' || value === 'fable-1m' || value === 'opus-1m') return 'opus';
  return TIERS.includes(value) ? (value as ModelChoice) : null;
}

/**
 * @param frame        the incoming `model_set` message
 * @param current      the tier the picker is showing right now
 * @param hasChosen    whether a human ever picked a tier in THIS browser
 *                     (localStorage held a value) — not merely what `current`
 *                     happens to be, since the initializer's fallback is
 *                     indistinguishable from a deliberate "Balanced".
 */
export function resolveModelHandshake(
  frame: ModelSetFrame,
  current: ModelChoice,
  hasChosen: boolean,
  savedClaudeChoice?: ModelChoice,
): ModelHandshakeAction {
  if (frame.provider === 'codex' && frame.runtimeOverride) return { type: 'display', model: 'codex' };
  if (frame.stored === false) {
    const chosen = isCodexChoice(current) ? toTier(savedClaudeChoice) : toTier(current);
    if (hasChosen && chosen) return { type: 'assert', model: chosen };
    const announced = toTier(frame.model);
    return announced ? { type: 'display', model: announced } : { type: 'ignore' };
  }

  const adopted = toTier(frame.model);
  return adopted ? { type: 'adopt', model: adopted } : { type: 'ignore' };
}
