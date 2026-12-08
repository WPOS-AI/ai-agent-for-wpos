import * as React from 'react';
import { isSubPermissionAvailable, type SubPermissionKey } from '../constants/panelCapabilities';
import { usePanelPreview } from './usePanelPreview';

/**
 * Whether the viewer may use a handoff sub-permission (e.g. 'library.delete').
 *
 * Always true for anyone not behind a handover. Re-reads on Chat preview
 * flips; the injected list itself only changes on a page load, which the
 * handoff permissions watcher triggers when the agency changes a switch.
 */
export function useSubPermission(key: SubPermissionKey): boolean {
  const previewing = usePanelPreview();
  // eslint-disable-next-line react-hooks/exhaustive-deps
  return React.useMemo(() => isSubPermissionAvailable(key), [key, previewing]);
}
