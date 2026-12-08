/**
 * Whether the "update plugin" banner should be offered on mount.
 *
 * sessionStorage is per-TAB. The dashboard's "Build with AI" button opens the
 * plugin in a new tab (fresh sessionStorage), while opening the plugin
 * directly usually reuses a tab that already carries `wpos_update_applied`
 * from an earlier update or dismissal. That flag used to suppress the banner
 * for ANY version, so the direct path never showed a newer release while the
 * dashboard path did. It now only suppresses the exact version that was just
 * applied (covering the post-update reload, before WordPress's cached update
 * check catches up). Dismissal is not persisted at all — it hides the banner
 * for the current page only.
 */
export const UPDATE_APPLIED_KEY = 'wpos_update_applied';

export interface PluginUpdateGateConfig {
  updateAvailable?: boolean;
  updateVersion?: string;
  canUpdatePlugin?: string;
}

export function shouldOfferPluginUpdate(
  config: PluginUpdateGateConfig | null | undefined,
  appliedVersion: string | null,
): boolean {
  if (!config?.updateAvailable) return false;
  // A member whose owner withheld sites.updatePlugin: the route would refuse
  // them, so don't offer the button. '' (unknown) still shows it.
  if (config.canUpdatePlugin === '0') return false;
  const offered = config.updateVersion || '';
  if (appliedVersion && offered && appliedVersion === offered) return false;
  return true;
}

/**
 * Where "Update now" must send the person instead of the plugin's own update
 * route, or null to use that route. The free (WordPress.org) edition has no
 * self-updater (`features.self_updater === false`): core updates it, so the
 * button opens core's updates screen. A missing features map or key means
 * the full edition, which updates itself.
 */
export function coreUpdateRedirect(
  config: { features?: Record<string, boolean>; adminUrl?: string } | null | undefined,
): string | null {
  if (config?.features?.self_updater !== false) return null;
  const adminUrl = config.adminUrl || '/wp-admin/';
  return `${adminUrl.replace(/\/?$/, '/')}update-core.php`;
}

export function readAppliedUpdateVersion(): string | null {
  try {
    return sessionStorage.getItem(UPDATE_APPLIED_KEY);
  } catch {
    return null;
  }
}
