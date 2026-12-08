/**
 * Spinning verbs for the working indicator (Ali, 21 Aug 2026, sandbox branch).
 *
 * Replaces the single static "Thinking" with a short rotating set of verbs so a
 * turn reads as alive rather than stuck. Rules: every verb describes something
 * the agent actually does in this build (reads the site, plans, drafts, checks);
 * no marketing words; present participle; one or two words.
 *
 * Cadence was 2.2s, which felt frantic on long tasks; 3.6s keeps the indicator
 * calm. A short turn still reads as alive without a verb tick — the pixel-grid
 * loader and the shimmer sweep carry the motion.
 */
import { t as translate } from '../i18n';

/* Catalog keys, one per verb, in display order. The English text lives in the
   catalog (spinner.*); read them through spinnerVerbs() when showing one, so
   the words follow the current UI language. */
export const SPINNER_VERB_KEYS: readonly string[] = [
  'spinner.thinking',
  'spinner.readingYourSite',
  'spinner.planning',
  'spinner.drafting',
  'spinner.refining',
  'spinner.almostThere',
];

/** The verbs in the current UI language. Call at display time. */
export function spinnerVerbs(): string[] {
  return SPINNER_VERB_KEYS.map((key) => translate(key));
}

/** Milliseconds each verb stays up before the next fades in. */
export const SPINNER_VERB_INTERVAL_MS = 3600;
