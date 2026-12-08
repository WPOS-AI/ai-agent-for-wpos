import * as React from 'react';
import { t as translate } from '../i18n';
import { REST_NS_EWB_V2 } from '../constants/legacyProtocol';

/**
 * Fetches a single WPOS widget's source templates (HTML/Twig, CSS, JS) by
 * its registry id via `GET /wpcursor-ewb/v2/widgets/{id}`. Used by the Site
 * Tree code editor to scope the view to one selected widget instead of the
 * whole page.
 *
 * Results are cached per widget id (module-level) so toggling the HTML/CSS/JS
 * language chips or re-selecting the same widget never refetches. Pass a
 * nullish id to no-op (the hook returns empty, non-loading state) — this lets
 * callers keep the hook unconditional while only fetching when a widget is
 * actually selected.
 */

export interface WidgetSource {
  html: string;
  css: string;
  js: string;
  loading: boolean;
  error: string | null;
  /** Push a freshly-saved/rolled-back template set into both this hook's
   *  state and the module cache, so the Site tree's widget editor doesn't
   *  need a refetch to show what it just wrote, and a later remount of
   *  the same widget id doesn't show stale pre-save content either. */
  setSource: (next: { html: string; css: string; js: string }) => void;
}

type WidgetTemplates = { html: string; css: string; js: string };

const cache = new Map<number, WidgetTemplates>();

function getRestBase(): string | null {
  const cfg = window.wposConfig ?? window.wpchatNext;
  if (!cfg?.restUrl) return null;
  return cfg.restUrl.replace(/\/wp-json\/.*$/, '/wp-json');
}
function getNonce(): string {
  const cfg = window.wposConfig ?? window.wpchatNext;
  return cfg?.nonce || '';
}

/**
 * Fetch (or return the cached copy of) one widget's templates. Exported so
 * SiteTreePanel's composed whole-page editor — which needs EVERY widget on
 * a page at once, not the single id useWidgetSource() scopes to — can share
 * the same cache instead of running a parallel, uncoordinated fetch/cache
 * of its own.
 */
export async function fetchWidgetSource(widgetId: number): Promise<WidgetTemplates> {
  if (cache.has(widgetId)) {
    return cache.get(widgetId)!;
  }
  const base = getRestBase();
  if (!base) throw new Error(translate('errors.restUrlUnavailable'));
  const res = await fetch(`${base}/${REST_NS_EWB_V2}/widgets/${widgetId}`, {
    headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': getNonce() },
    credentials: 'same-origin',
  });
  if (!res.ok) throw new Error(`HTTP ${res.status}`);
  const data: { templates?: { html?: string; css?: string; js?: string } } = await res.json();
  const t = data?.templates ?? {};
  const result: WidgetTemplates = {
    html: typeof t.html === 'string' ? t.html : '',
    css: typeof t.css === 'string' ? t.css : '',
    js: typeof t.js === 'string' ? t.js : '',
  };
  cache.set(widgetId, result);
  return result;
}

/** Push a freshly-saved template set into the shared cache — same cache
 *  `useWidgetSource`'s own `setSource` writes to, so a save made from the
 *  composed page editor is immediately reflected if the same widget is
 *  then opened individually, and vice versa. */
export function setWidgetSourceCacheEntry(widgetId: number, next: WidgetTemplates): void {
  cache.set(widgetId, next);
}

type WidgetSourceState = Omit<WidgetSource, 'setSource'>;

const EMPTY: WidgetSourceState = { html: '', css: '', js: '', loading: false, error: null };

export function useWidgetSource(widgetId?: number | null): WidgetSource {
  const [state, setState] = React.useState<WidgetSourceState>(() => {
    if (widgetId != null && cache.has(widgetId)) {
      return { ...cache.get(widgetId)!, loading: false, error: null };
    }
    return { ...EMPTY, loading: widgetId != null };
  });

  React.useEffect(() => {
    if (widgetId == null) {
      setState(EMPTY);
      return;
    }
    if (cache.has(widgetId)) {
      setState({ ...cache.get(widgetId)!, loading: false, error: null });
      return;
    }
    let cancelled = false;
    setState((s) => ({ ...s, loading: true, error: null }));
    fetchWidgetSource(widgetId)
      .then((result) => { if (!cancelled) setState({ ...result, loading: false, error: null }); })
      .catch((e) => { if (!cancelled) setState({ ...EMPTY, error: e instanceof Error ? e.message : String(e) }); });
    return () => { cancelled = true; };
  }, [widgetId]);

  const setSource = React.useCallback((next: { html: string; css: string; js: string }) => {
    if (widgetId == null) return;
    cache.set(widgetId, next);
    setState({ ...next, loading: false, error: null });
  }, [widgetId]);

  return { ...state, setSource };
}
