import * as React from 'react';
import { useT } from '../i18n/react';
import type { DesignSystem } from '../utils/designSystem/designSystem';
import { readHistory, recordLiveRead, snapshotOf, type ChangeEntry } from '../utils/designSystem/changeLog';

/**
 * The Design System's change history (see utils/designSystem/changeLog): what
 * changed in the site's live design since the panel last saw it, and when.
 * Only a finished, error-free read that reported live design data is recorded.
 */
export function useDesignChangeLog(kit: DesignSystem, live: boolean): { entries: ChangeEntry[]; now: number } {
  const { t } = useT();
  const host = kit.site.host || kit.site.name;
  const [entries, setEntries] = React.useState<ChangeEntry[]>(() => readHistory(host));
  const [now, setNow] = React.useState(() => Date.now());

  const snapshot = React.useMemo(() => snapshotOf(kit, {
    content: t('designSystem.search.layoutContent'),
    wide: t('designSystem.search.layoutWide'),
    gap: t('designSystem.search.layoutGap'),
    space: (name) => t('designSystem.change.space', { name }),
    radius: (name) => t('designSystem.change.radius', { name }),
  }), [kit, t]);
  const signature = React.useMemo(() => JSON.stringify(snapshot), [snapshot]);

  React.useEffect(() => {
    if (!live) { setEntries(readHistory(host)); return; }
    const at = Date.now();
    setNow(at);
    setEntries(recordLiveRead(host, snapshot, at, kit.modifiedAt));
    // the signature, not the snapshot object: re-record only when a value differs
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [live, host, signature]);

  // keep the "2h ago" labels honest while the panel stays open
  React.useEffect(() => {
    const id = window.setInterval(() => setNow(Date.now()), 60_000);
    return () => window.clearInterval(id);
  }, []);

  return { entries, now };
}
