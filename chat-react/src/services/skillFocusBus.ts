/**
 * Tiny pub/sub for focusing a specific skill in SkillsCatalogPanel from
 * anywhere in the app. Mirrors mediaFocusBus exactly — same "pending +
 * listeners" pattern, same lifecycle.
 *
 * Producer (today): the universal search inside NewTabLauncher.
 * Consumer: SkillsCatalogPanel — reads `consume()` on mount and
 *           `subscribe()` for live updates while open.
 */
export interface SkillFocusTarget {
  /** Skill folder name (e.g. "browser-research") — drives the catalog
   *  search input to filter the list down to that one card. */
  name: string;
}

let pending: SkillFocusTarget | null = null;
const listeners = new Set<(t: SkillFocusTarget) => void>();

export const skillFocusBus = {
  focus(target: SkillFocusTarget): void {
    if (!target?.name) return;
    pending = target;
    for (const l of listeners) {
      try { l(target); } catch { /* keep other subscribers alive */ }
    }
  },
  consume(): SkillFocusTarget | null {
    const t = pending;
    pending = null;
    return t;
  },
  subscribe(fn: (t: SkillFocusTarget) => void): () => void {
    listeners.add(fn);
    return () => { listeners.delete(fn); };
  },
};
