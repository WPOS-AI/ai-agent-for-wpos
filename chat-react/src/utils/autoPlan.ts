/**
 * The "Auto plan" setting (QA ST-01).
 *
 * Settings → "Auto plan" used to be bound to autoAllowTools — the flag that
 * AUTO-APPROVES permission prompts — so switching it on did the opposite of
 * its label, and nothing about planning ever reached the backend. It is its
 * own setting now, sent on every prompt (websocket.ts sendPrompt), and the
 * backend gates write tools until the user approves a plan
 * (backend services/autoPlanGate.js).
 *
 * Read fresh per prompt, like blockedCapabilities(), so a flip applies to the
 * very next message, including the first message of a new chat.
 */

const KEY = 'wpchat_auto_plan';
/* The key the toggle used to write. It is still the auto-approve key
   ("Allow all" and Settings → "Auto-approve actions" write it). */
const LEGACY_KEY = 'wpchat_auto_allow_tools';
const MIGRATED_KEY = 'wpchat_auto_plan_migrated';

/**
 * One-time migration off the legacy key. Until it runs, an unset
 * wpchat_auto_plan fell back to wpchat_auto_allow_tools, so clicking "Allow
 * all" on a permission prompt (which writes that key) silently turned Auto
 * plan ON from the next prompt, and the backend then asked for a plan
 * approval before every task: the button meant to stop prompts added one.
 *
 * The first time this runs, an unset wpchat_auto_plan is written as OFF and
 * the migration is marked done; the legacy key is never read again. OFF, not
 * the legacy value: that key meant auto-APPROVE both under the old toggle
 * (before Oct 2026 "Auto plan" was wired to it) and under "Allow all", so
 * whoever set it asked for fewer prompts, never for plans. They keep
 * auto-approve itself, shown in Settings -> "Auto-approve actions".
 *
 * Runs at app start (ChatContext seeds its autoPlan state with readAutoPlan)
 * and again, as a no-op, before anything writes the auto-approve key.
 */
export function migrateAutoPlan(): void {
  try {
    if (localStorage.getItem(MIGRATED_KEY) === '1') return;
    if (localStorage.getItem(KEY) === null) {
      localStorage.setItem(KEY, 'false');
    }
    localStorage.setItem(MIGRATED_KEY, '1');
  } catch { /* storage blocked */ }
}

export function readAutoPlan(): boolean {
  try {
    migrateAutoPlan();
    return localStorage.getItem(KEY) === 'true';
  } catch {
    return false;
  }
}

export function writeAutoPlan(v: boolean): void {
  try { localStorage.setItem(KEY, v ? 'true' : 'false'); } catch { /* storage blocked */ }
}
