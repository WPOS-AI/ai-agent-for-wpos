/**
 * What Enable refuses on, worded for exactly what is missing.
 *
 * This was one sentence naming both prerequisites whatever the state — so an
 * agency who had filled the name and forgotten the password was told to "enter
 * an agency name and a handoff password" and went looking for a field that was
 * already correct. Naming only the missing half is the difference between an
 * instruction and a riddle; the both-missing wording survives for when both
 * really are.
 *
 * Its own module rather than a local in SettingsPanel.tsx: exporting a
 * non-component from a file full of components breaks React Fast Refresh for
 * that whole file ("export is incompatible"), which costs a full remount of the
 * settings overlay on every edit to it.
 */
import { t as translate } from '../i18n';

export function handoffPrereqMessage(missingName: boolean, missingPassword: boolean): string {
  if (missingName && missingPassword) {
    return translate('errors.handoff.missingBoth');
  }
  if (missingName) return translate('errors.handoff.missingName');
  return translate('errors.handoff.missingPassword');
}
