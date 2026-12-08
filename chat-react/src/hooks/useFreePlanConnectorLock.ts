import * as React from 'react';
import { dashboardUrl } from '../utils/dashboardUrl';

/* Free can connect any connector now (backend limit is uncapped), so nothing is locked by plan. */
const isFree = () => false;

/** Plans that allow 0 connectors (mirrors COMPOSIO_CONNECTION_LIMITS.free in the backend).
 *  Reads the shared settings snapshot only — never triggers a fetch of its own. It also
 *  listens for `wpos:settings-snapshot-loaded`: the composer's connector picker mounts
 *  before the first load finishes, and that load doesn't fire `settings-updated`. */
export function useFreePlanConnectorLock() {
  const [locked, setLocked] = React.useState(isFree);
  React.useEffect(() => {
    const sync = () => setLocked(isFree());
    sync();
    window.addEventListener('wpos:settings-updated', sync);
    window.addEventListener('wpos:settings-snapshot-loaded', sync);
    window.addEventListener('focus', sync);
    return () => {
      window.removeEventListener('wpos:settings-updated', sync);
      window.removeEventListener('wpos:settings-snapshot-loaded', sync);
      window.removeEventListener('focus', sync);
    };
  }, []);
  const openUpgrade = React.useCallback(() => {
    window.open(dashboardUrl('/dashboard/plan'), '_blank', 'noopener');
  }, []);
  return { locked, openUpgrade };
}
