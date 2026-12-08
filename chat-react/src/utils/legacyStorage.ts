/**
 * Browser storage keys from before the WPOS rename.
 *
 * The app's localStorage / sessionStorage keys moved from `wpcursor*` names to
 * `wpos*` names. Once, at startup, each old key that is still present is read,
 * written under its new name (unless the new one is already set: the new value
 * wins) and deleted, so a returning user keeps their panel widths, dismissed
 * notices and preferences. The left-hand names are the migration map.
 */

/** Old key => new key. */
export const LEGACY_STORAGE_KEYS: ReadonlyArray<readonly [string, string]> = [
  ['wpcursor:chatWidthPct', 'wpos:chatWidthPct'],
  ['wpcursor:has-tickets', 'wpos:has-tickets'],
  ['wpcursor:files-panel:hidden-ids', 'wpos:files-panel:hidden-ids'],
  ['wpcursor.imageSource.always', 'wpos.imageSource.always'],
  ['wpcursor.imageSource.webDisclaimerAccepted', 'wpos.imageSource.webDisclaimerAccepted'],
  ['wpcursor_conversation_agents', 'wpos_conversation_agents'],
  ['wpcursor_notify_dismissed', 'wpos_notify_dismissed'],
  ['wpcursor_update_applied', 'wpos_update_applied'],
  ['wpcursor_chunk_reload_at', 'wpos_chunk_reload_at'],
  ['wpcursor_dismissed_questions', 'wpos_dismissed_questions'],
  ['wpcursor_preview_follow_edits', 'wpos_preview_follow_edits'],
  ['wpcursor_last_preview_url', 'wpos_last_preview_url'],
];

/** Old key prefix => new key prefix (keys with a per-site suffix). */
export const LEGACY_STORAGE_PREFIXES: ReadonlyArray<readonly [string, string]> = [
  ['wpcursor-design-system-history:', 'wpos-design-system-history:'],
];

function migrateOne(store: Storage, oldKey: string, newKey: string): void {
  const value = store.getItem(oldKey);
  if (value === null) return;
  if (store.getItem(newKey) === null) store.setItem(newKey, value);
  store.removeItem(oldKey);
}

/** Move every old key in both storages to its new name. Safe to call repeatedly. */
export function migrateLegacyStorageKeys(): void {
  const stores: Storage[] = [];
  try { if (typeof localStorage !== 'undefined') stores.push(localStorage); } catch { /* blocked */ }
  try { if (typeof sessionStorage !== 'undefined') stores.push(sessionStorage); } catch { /* blocked */ }
  for (const store of stores) {
    try {
      for (const [oldKey, newKey] of LEGACY_STORAGE_KEYS) migrateOne(store, oldKey, newKey);
      const keys: string[] = [];
      for (let i = 0; i < store.length; i++) {
        const k = store.key(i);
        if (k !== null) keys.push(k);
      }
      for (const k of keys) {
        for (const [oldPrefix, newPrefix] of LEGACY_STORAGE_PREFIXES) {
          if (k.startsWith(oldPrefix)) migrateOne(store, k, newPrefix + k.slice(oldPrefix.length));
        }
      }
    } catch {
      /* quota or privacy mode: the old keys simply stay where they are */
    }
  }
}
