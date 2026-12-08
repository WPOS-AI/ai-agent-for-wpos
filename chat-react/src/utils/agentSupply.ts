/**
 * What pays for this workspace's agent turns: its own AI provider key
 * ('byok'), the signed-in person's own Claude plan ('subscription'), WPOS
 * credits ('wpos'), or nothing usable yet ('none').
 *
 * The backend sends it on `credits_info` at connect and on `supply_info` for
 * every admitted turn. Older backends send neither, so a missing or malformed
 * value parses to null and the chat behaves exactly as it did before.
 */
export type AgentSupplyMode = 'byok' | 'subscription' | 'wpos' | 'none';

export interface AgentSupply {
  mode: AgentSupplyMode;
  kind: string | null;
}

const MODES: readonly AgentSupplyMode[] = ['byok', 'subscription', 'wpos', 'none'];

export function parseAgentSupply(raw: unknown): AgentSupply | null {
  if (!raw || typeof raw !== 'object') return null;
  const { mode, kind } = raw as { mode?: unknown; kind?: unknown };
  if (typeof mode !== 'string' || !(MODES as readonly string[]).includes(mode)) return null;
  return { mode: mode as AgentSupplyMode, kind: typeof kind === 'string' ? kind : null };
}

/**
 * True when turns cost no WPOS credits: the workspace's own key, or the
 * person's own Claude plan.
 */
export function runsOnOwnKey(supply: AgentSupply | null | undefined): boolean {
  return supply?.mode === 'byok' || supply?.mode === 'subscription';
}

/** True when turns run on the signed-in person's own Claude plan. */
export function runsOnOwnPlan(supply: AgentSupply | null | undefined): boolean {
  return supply?.mode === 'subscription';
}

/** i18n key for the provider behind a supply kind. */
export function supplyProviderLabelKey(kind: string | null | undefined): string {
  if (kind === 'anthropic_api_key') return 'shell.credits.providerAnthropic';
  if (kind === 'openai_api_key') return 'shell.credits.providerOpenAi';
  return 'shell.credits.providerGeneric';
}
