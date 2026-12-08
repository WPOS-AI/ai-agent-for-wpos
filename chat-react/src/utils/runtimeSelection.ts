import type { ModelChoice } from './modelHandshake';
import { t as translate } from '../i18n';

/** Thinking effort, chosen per chat next to the model (#1629). */
export type EffortLevel = 'low' | 'medium' | 'high' | 'max';

export const EFFORT_LEVELS: readonly EffortLevel[] = ['low', 'medium', 'high', 'max'];

/* Getters, so each read translates in the current language at the moment the
   label is shown (consumers index these like a plain record). */
export const EFFORT_LABELS: Record<EffortLevel, string> = {
  get low() { return translate('notify.effort.low'); },
  get medium() { return translate('notify.effort.medium'); },
  get high() { return translate('notify.effort.high'); },
  get max() { return translate('notify.effort.max'); },
};

/** Speed and credit trade-off shown under each level in the picker. */
export const EFFORT_HINTS: Record<EffortLevel, string> = {
  get low() { return translate('notify.effortHint.low'); },
  get medium() { return translate('notify.effortHint.medium'); },
  get high() { return translate('notify.effortHint.high'); },
  get max() { return translate('notify.effortHint.max'); },
};

export const toEffort = (value: unknown): EffortLevel | null =>
  typeof value === 'string' && (EFFORT_LEVELS as readonly string[]).includes(value) ? value as EffortLevel : null;

export interface RuntimeSelectionFrame {
  conversationId: string | null;
  supported: boolean;
  /** Only the choices this client knows how to show; unknown ones are dropped. */
  choices: ModelChoice[];
  /** Null when the server selected a model this client does not know. */
  model: ModelChoice | null;
  currentModel: ModelChoice | null;
  pending: boolean;
  /** The chat's thinking effort; null when the model takes none (or an older backend). */
  effort: EffortLevel | null;
  /** Levels the selected model accepts; empty hides the effort control. */
  efforts: EffortLevel[];
}

const KNOWN_CHOICES: readonly ModelChoice[] = ['codex', 'gpt-6-astra', 'gpt-6.1-sol', 'gpt-6-luna', 'sonnet', 'opus'];

export const toKnownChoice = (value: unknown): ModelChoice | null =>
  typeof value === 'string' && (KNOWN_CHOICES as readonly string[]).includes(value) ? value as ModelChoice : null;

/** Late frames from a different tab/chat must never change this chat's picker.
 *  A newer backend may list models this build has never heard of: those are
 *  filtered out rather than rejecting the frame (which froze the picker), and an
 *  unknown selected model is reported as null instead of being relabelled as a
 *  model we do support. */
export function readRuntimeSelection(value: unknown, conversationId: string | null): RuntimeSelectionFrame | null {
  if (!value || typeof value !== 'object') return null;
  const frame = value as Record<string, unknown>;
  if (frame.conversationId !== conversationId || frame.supported !== true ||
      !Array.isArray(frame.choices) || typeof frame.pending !== 'boolean' ||
      typeof frame.model !== 'string' || typeof frame.currentModel !== 'string') return null;
  const choices = frame.choices.map(toKnownChoice).filter((c): c is ModelChoice => c !== null);
  return {
    conversationId,
    supported: true,
    choices: [...new Set(choices)],
    model: toKnownChoice(frame.model),
    currentModel: toKnownChoice(frame.currentModel),
    pending: frame.pending,
    // Optional: a backend without effort support simply omits these.
    effort: toEffort(frame.effort),
    efforts: Array.isArray(frame.efforts)
      ? [...new Set(frame.efforts.map(toEffort).filter((e): e is EffortLevel => e !== null))] : [],
  };
}
