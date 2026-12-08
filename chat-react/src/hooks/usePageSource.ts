import * as React from 'react';

/* ── usePageSource — the rendered source of a page, split by language.
   Fetches the page URL and extracts what each language chip shows:
     - HTML  -> the full fetched HTML response
     - CSS   -> inline <style> blocks + each <link rel="stylesheet"> href,
                fetched and concatenated with CSS-comment markers naming
                each source
     - JS    -> inline <script> bodies + each <script src> file,
                concatenated with line-comment markers naming each source
   Module-scope cache keys results by page URL so toggling chips never
   refetches, and re-entering Code mode for the same page is instant. */

export interface PageSource {
  html: string;
  css: string;
  js: string;
  loading: boolean;
  error: string | null;
}

/* Bounded LRU rather than an open map. Session-scoped, so the ceiling used
   to be "pages viewed in one sitting" — fine for the tree, where a page is
   picked deliberately, and less fine now the Files panel lists every page
   and someone can click through them in sequence. Map preserves insertion
   order, so re-inserting on read and dropping from the front is the whole
   LRU. Same treatment as _sslBelief (#412). */
const SOURCE_CACHE_MAX = 256;
const sourceCache = new Map<string, { html: string; css: string; js: string }>();

function cacheGet(url: string) {
  const hit = sourceCache.get(url);
  if (hit) {
    sourceCache.delete(url);
    sourceCache.set(url, hit);
  }
  return hit;
}

function cacheSet(url: string, value: { html: string; css: string; js: string }) {
  sourceCache.delete(url);
  sourceCache.set(url, value);
  while (sourceCache.size > SOURCE_CACHE_MAX) {
    const oldest = sourceCache.keys().next().value;
    if (oldest === undefined) break;
    sourceCache.delete(oldest);
  }
}

/**
 * Fetch every URL, at most `limit` at a time, preserving input order.
 *
 * A builder-built page carries 30–60 stylesheets and scripts between them,
 * and firing all of them at once is a burst the browser queues badly and
 * the origin sees as a spike. It mattered less when only the Site tree
 * reached this code and a page was a deliberate single selection; the Code
 * list makes it reachable by clicking down a list of every page on the site.
 *
 * Failures resolve to a comment in the file's own syntax rather than
 * rejecting, so one dead asset never costs the whole extraction.
 */
async function fetchAllLimited(
  urls: string[],
  comment: (url: string, message: string) => string,
  limit = 6,
): Promise<Array<{ url: string; body: string }>> {
  const out: Array<{ url: string; body: string }> = new Array(urls.length);
  let next = 0;
  const worker = async () => {
    for (;;) {
      const i = next++;
      if (i >= urls.length) return;
      const url = urls[i];
      try {
        const r = await fetch(url, { credentials: 'same-origin' });
        out[i] = { url, body: await r.text() };
      } catch (e: any) {
        out[i] = { url, body: comment(url, e?.message || String(e)) };
      }
    }
  };
  await Promise.all(Array.from({ length: Math.min(limit, urls.length) }, worker));
  return out;
}

export function usePageSource(url?: string): PageSource {
  const [state, setState] = React.useState<PageSource>(() => {
    const cached = url ? cacheGet(url) : undefined;
    if (cached) return { ...cached, loading: false, error: null };
    return { html: '', css: '', js: '', loading: !!url, error: null };
  });

  React.useEffect(() => {
    if (!url) {
      setState({ html: '', css: '', js: '', loading: false, error: null });
      return;
    }
    const cached = cacheGet(url);
    if (cached) {
      setState({ ...cached, loading: false, error: null });
      return;
    }
    let cancelled = false;
    setState((s) => ({ ...s, loading: true, error: null }));
    (async () => {
      try {
        const resp = await fetch(url, { credentials: 'same-origin' });
        const html = await resp.text();
        if (cancelled) return;
        const doc = new DOMParser().parseFromString(html, 'text/html');

        /* ---- CSS extraction ---- */
        const inlineStyles = Array.from(doc.querySelectorAll('style'))
          .map((s) => s.textContent || '')
          .filter(Boolean);
        const linkHrefs = Array.from(
          doc.querySelectorAll<HTMLLinkElement>('link[rel="stylesheet"]'),
        )
          .map((l) => l.getAttribute('href'))
          .filter((h): h is string => !!h)
          .map((h) => {
            try { return new URL(h, url).href; } catch { return h; }
          });
        const externalCss = await fetchAllLimited(
          linkHrefs,
          (_href, message) => `/* failed to fetch: ${message} */`,
        );
        if (cancelled) return;
        const cssParts: string[] = [];
        inlineStyles.forEach((c, i) => {
          cssParts.push(`/* === inline <style> #${i + 1} === */\n${c}`);
        });
        externalCss.forEach(({ url: href, body }) => {
          cssParts.push(`/* === ${href} === */\n${body}`);
        });
        const css = cssParts.join('\n\n') || '/* No stylesheets found on this page. */';

        /* ---- JS extraction ---- */
        const scriptEls = Array.from(doc.querySelectorAll('script'));
        const inlineJs = scriptEls
          .filter((s) => !s.src && s.textContent)
          .map((s) => s.textContent || '');
        const scriptSrcs = scriptEls
          .filter((s) => !!s.src)
          .map((s) => s.getAttribute('src'))
          .filter((s): s is string => !!s)
          .map((s) => {
            try { return new URL(s, url).href; } catch { return s; }
          });
        const externalJs = await fetchAllLimited(
          scriptSrcs,
          (_src, message) => `// failed to fetch: ${message}`,
        );
        if (cancelled) return;
        const jsParts: string[] = [];
        inlineJs.forEach((c, i) => {
          jsParts.push(`// === inline <script> #${i + 1} ===\n${c}`);
        });
        externalJs.forEach(({ url: src, body }) => {
          jsParts.push(`// === ${src} ===\n${body}`);
        });
        const js = jsParts.join('\n\n') || '// No scripts found on this page.';

        if (cancelled) return;
        const result = { html, css, js };
        cacheSet(url, result);
        setState({ ...result, loading: false, error: null });
      } catch (e: any) {
        if (cancelled) return;
        setState({
          html: '',
          css: '',
          js: '',
          loading: false,
          error: e?.message || String(e),
        });
      }
    })();
    return () => { cancelled = true; };
  }, [url]);

  return state;
}
