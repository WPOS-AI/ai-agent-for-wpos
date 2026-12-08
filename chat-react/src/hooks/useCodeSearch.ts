import * as React from 'react';
import { t as translate } from '../i18n';
import { REST_NS_EWB_V2 } from '../constants/legacyProtocol';

/**
 * Debounced "find in files" code search for the Site Tree. Hits
 * `GET /wpcursor-ewb/v2/search/code?q=` which greps widget templates
 * (HTML/CSS/JS) and snippet code server-side and returns per-file line
 * matches. Empty/short queries return no results without a network call.
 */

export interface CodeSearchMatch {
  line: number;
  text: string;
}

export interface CodeSearchResult {
  kind: 'widget' | 'snippet';
  id: number;
  name: string;
  title: string;
  lang: string; // 'html' | 'css' | 'js' | 'php' | 'javascript'
  matches: CodeSearchMatch[];
}

interface CodeSearchState {
  results: CodeSearchResult[];
  total: number;
  loading: boolean;
  error: string | null;
}

const MIN_QUERY = 2;
const DEBOUNCE_MS = 250;

function getRestBase(): string | null {
  const cfg = window.wposConfig ?? window.wpchatNext;
  if (!cfg?.restUrl) return null;
  return cfg.restUrl.replace(/\/wp-json\/.*$/, '/wp-json');
}
function getNonce(): string {
  const cfg = window.wposConfig ?? window.wpchatNext;
  return cfg?.nonce || '';
}

const EMPTY: CodeSearchState = { results: [], total: 0, loading: false, error: null };

export function useCodeSearch(query: string): CodeSearchState {
  const [state, setState] = React.useState<CodeSearchState>(EMPTY);

  React.useEffect(() => {
    const q = query.trim();
    if (q.length < MIN_QUERY) {
      setState(EMPTY);
      return;
    }
    const base = getRestBase();
    if (!base) {
      setState({ ...EMPTY, error: translate('errors.restUrlUnavailable') });
      return;
    }

    const controller = new AbortController();
    const timer = setTimeout(async () => {
      setState((s) => ({ ...s, loading: true, error: null }));
      try {
        const res = await fetch(
          `${base}/${REST_NS_EWB_V2}/search/code?q=${encodeURIComponent(q)}`,
          {
            headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': getNonce() },
            credentials: 'same-origin',
            signal: controller.signal,
          },
        );
        if (!res.ok) throw new Error(`HTTP ${res.status}`);
        const data: { results?: CodeSearchResult[]; total?: number } = await res.json();
        setState({
          results: Array.isArray(data.results) ? data.results : [],
          total: typeof data.total === 'number' ? data.total : 0,
          loading: false,
          error: null,
        });
      } catch (e) {
        if (controller.signal.aborted) return;
        setState({ ...EMPTY, error: e instanceof Error ? e.message : String(e) });
      }
    }, DEBOUNCE_MS);

    return () => { clearTimeout(timer); controller.abort(); };
  }, [query]);

  return state;
}
