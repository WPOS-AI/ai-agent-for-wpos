/**
 * Tiny pub/sub for focusing a specific file in the Media Gallery panel
 * from anywhere in the app (today the only producer is the universal
 * search inside NewTabLauncher).
 *
 * Why a bus instead of a context value: the consumer (MediaGalleryPanel)
 * is mounted lazily — when the user clicks a search hit, we both flip
 * activeRightPanel to 'media' AND publish a focus target. Without a
 * persisted "pending" slot, the focus event would fire before the panel
 * mounts and be lost. So this bus exposes:
 *
 *   - `focus(target)` — set the pending target and notify any current
 *     subscribers (so an already-mounted panel reacts immediately).
 *   - `consume()` — read + clear the pending target. Called by the
 *     gallery on mount so it can preselect the right category + filter
 *     on the very first render.
 *   - `subscribe(fn)` — live subscription for the panel-is-already-open
 *     case, where the mount-time `consume()` already ran.
 */
export interface MediaFocusTarget {
  /** WP attachment id when known (numeric); used to prefer an exact
   *  match over a filename collision. */
  id?: number;
  /** Filename (with extension) — drives the gallery search input. */
  filename: string;
  /** MIME hint so the gallery can pick the right category (images /
   *  videos / audio / docs) without re-deriving it. Optional; the
   *  gallery falls back to its own categorizer when omitted. */
  mimeType?: string;
}

let pending: MediaFocusTarget | null = null;
const listeners = new Set<(t: MediaFocusTarget) => void>();

export const mediaFocusBus = {
  focus(target: MediaFocusTarget): void {
    if (!target?.filename) return;
    pending = target;
    for (const l of listeners) {
      try { l(target); } catch { /* keep other subscribers alive */ }
    }
  },
  consume(): MediaFocusTarget | null {
    const t = pending;
    pending = null;
    return t;
  },
  subscribe(fn: (t: MediaFocusTarget) => void): () => void {
    listeners.add(fn);
    return () => { listeners.delete(fn); };
  },
};
