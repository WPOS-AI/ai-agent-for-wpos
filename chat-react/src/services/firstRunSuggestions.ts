/**
 * First-run starter suggestions: which cards exist, when they show, and how a
 * starter prompt behaves once it is in the composer.
 *
 * The three cards' wording comes from docs/research/first-run-suggestions.md.
 * The prompt wording lives in the English catalog (firstRun.*.prompt) so it is
 * one string the user can read and edit, and a language without a translation
 * falls back to the English prompt.
 *
 * When they show: on the blank New task screen, for everyone, until the person
 * turns them off in Settings > Preferences > Starter suggestions. They are also
 * hidden while the out-of-credits modal is up. There is no first-time-user
 * detection: the same cards show to returning people too.
 *
 * Everything here is plain functions, so the rules are tested without React.
 */

export type FirstRunSuggestionId = 'build-page' | 'redesign' | 'start-from-url';

export interface FirstRunSuggestion {
  id: FirstRunSuggestionId;
  /** Icon name the card maps to (kept as a string so this file has no JSX). */
  icon: 'layout' | 'palette' | 'link';
  titleKey: string;
  helperKey: string;
  promptKey: string;
}

/** The order is the order on screen: strongest evidence first. */
export const FIRST_RUN_SUGGESTIONS: readonly FirstRunSuggestion[] = [
  { id: 'build-page', icon: 'layout', titleKey: 'firstRun.build.title', helperKey: 'firstRun.build.helper', promptKey: 'firstRun.build.prompt' },
  { id: 'redesign', icon: 'palette', titleKey: 'firstRun.redesign.title', helperKey: 'firstRun.redesign.helper', promptKey: 'firstRun.redesign.prompt' },
  { id: 'start-from-url', icon: 'link', titleKey: 'firstRun.url.title', helperKey: 'firstRun.url.helper', promptKey: 'firstRun.url.prompt' },
];

/* ───────────────────────────── when the cards show ───────────────────────────── */

/**
 * What the person chose, if they chose. `null` is "never chose": the cards show
 * by default. `off` and `on` both come from the Settings switch.
 */
export type FirstRunMode = 'on' | 'off' | null;

export interface VisibilityInput {
  /** Out of credits: a blocking modal is up, so starter prompts would only mislead. */
  creditsExhausted: boolean;
  /** The person's own choice from the Settings switch. */
  mode?: FirstRunMode;
}

export function shouldShowFirstRunSuggestions({ creditsExhausted, mode = null }: VisibilityInput): boolean {
  if (creditsExhausted) return false;
  return mode !== 'off';
}

/** Storage can throw (private window, blocked site data), so every access is guarded. */
function safeStorage(): Storage | undefined {
  try { return typeof localStorage === 'undefined' ? undefined : localStorage; } catch { return undefined; }
}

/* ───────────────── the person's own choice, shared across the UI ───────────────── */

/* v2: an "off" saved by the old Hide button (since removed) must not keep the
   cards hidden with no way back. Only the Settings switch writes this now. */
export const FIRST_RUN_MODE_KEY = 'wpchat_first_run_suggestions_mode_v2';

export function readFirstRunMode(storage: Pick<Storage, 'getItem'> | undefined = safeStorage()): FirstRunMode {
  try {
    const v = storage?.getItem(FIRST_RUN_MODE_KEY);
    return v === 'on' || v === 'off' ? v : null;
  } catch { return null; }
}

/* The Settings switch and the welcome screen read the same choice, and the
   screen must see a change at once, so it lives in one small store instead of
   two copies of state. It is kept in memory as well as storage, so
   the switch still works in a window where storage is blocked. */
let cachedMode: FirstRunMode | undefined;
const modeListeners = new Set<() => void>();

export function getFirstRunMode(): FirstRunMode {
  if (cachedMode === undefined) cachedMode = readFirstRunMode();
  return cachedMode;
}

export function setFirstRunMode(mode: 'on' | 'off', storage: Pick<Storage, 'setItem'> | undefined = safeStorage()): void {
  cachedMode = mode;
  try { storage?.setItem(FIRST_RUN_MODE_KEY, mode); } catch { /* kept in memory for this visit */ }
  modeListeners.forEach((fn) => fn());
}

/** Listeners are told on a change here and on a change made in another tab. */
export function subscribeFirstRunMode(fn: () => void): () => void {
  modeListeners.add(fn);
  const onStorage = (e: StorageEvent) => {
    if (e.key !== FIRST_RUN_MODE_KEY) return;
    cachedMode = readFirstRunMode();
    fn();
  };
  if (typeof window !== 'undefined') window.addEventListener('storage', onStorage);
  return () => {
    modeListeners.delete(fn);
    if (typeof window !== 'undefined') window.removeEventListener('storage', onStorage);
  };
}

/** For tests: forget the in-memory copy so the next read goes to storage. */
export function resetFirstRunModeForTests(): void {
  cachedMode = undefined;
  modeListeners.clear();
}

/* ─────────────────── a starter prompt inside the composer ─────────────────── */

/** The first `[placeholder]` of a starter prompt, or null when it has none. */
export function findStarterPlaceholder(text: string): { start: number; end: number; text: string } | null {
  const m = /\[[^[\]\n]+\]/.exec(text);
  return m ? { start: m.index, end: m.index + m[0].length, text: m[0] } : null;
}

export interface StarterFill {
  /** What the composer holds afterwards. */
  value: string;
  /** What to select: the placeholder when there is one, else the end of the text. */
  selection: { start: number; end: number };
  /** The exact placeholder text the person still has to replace, if any. */
  placeholder: string | null;
}

/**
 * Where a starter goes in the composer. An empty box, or one still holding the
 * previous starter untouched, is replaced, so trying a second card does not
 * stack two prompts. Anything the person typed is kept and the starter is
 * added after it.
 */
export function planStarterFill(current: string, lastStarterValue: string | null, starter: string): StarterFill {
  const replace = !current.trim() || (lastStarterValue !== null && current === lastStarterValue);
  const value = replace ? starter : (current.endsWith(' ') ? current + starter : `${current} ${starter}`);
  const offset = value.length - starter.length;
  const ph = findStarterPlaceholder(starter);
  return {
    value,
    selection: ph ? { start: offset + ph.start, end: offset + ph.end } : { start: value.length, end: value.length },
    placeholder: ph ? ph.text : null,
  };
}

/**
 * Hold the first send while the starter's placeholder is still in the text,
 * once. The second send goes through, so a person who really means it is never
 * stuck. Returns where to put the selection back, or null to send now.
 */
export function placeholderHold(
  value: string,
  placeholder: string | null,
  alreadyWarned: boolean,
): { start: number; end: number } | null {
  if (!placeholder || alreadyWarned) return null;
  const start = value.indexOf(placeholder);
  return start === -1 ? null : { start, end: start + placeholder.length };
}
