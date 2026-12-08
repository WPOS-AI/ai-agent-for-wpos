import * as React from 'react';
import { useSitePages } from './useSitePages';
import { useSiteComponents } from './useSiteComponents';
import { useSiteSnippets } from './useSiteSnippets';
import { t as translate } from '../i18n';
import { REST_NS_EWB_V2 } from '../constants/legacyProtocol';

/**
 * The site's own source, as a flat file list for the Files panel's Code
 * category.
 *
 * The site has no checkout to open: pages and posts live as post_content in
 * the DB, globals as template parts, design fragments as reusable blocks, and
 * PHP/JS/CSS customisations as rows in the snippets table. This composes the
 * four listings already fetched elsewhere in the app into one list of
 * openable documents, so "show me the code of this page" has somewhere to
 * land.
 *
 * Listing is cheap (four cached requests, shared with Site tree and the page
 * picker); bodies are not, so each entry carries a `load()` the viewer calls
 * when the file is actually opened rather than being fetched up front.
 */

/** Monaco language ids — handed straight to setModelLanguage. */
export type CodeLang = 'html' | 'php' | 'javascript' | 'css' | 'json';

/**
 * Where a code file's source comes from.
 *
 * Deliberately plain data rather than a bound `load()` closure: an opened
 * code file becomes a right-panel TAB, and a tab has to survive being held
 * in React state, re-listed and re-rendered long after the list that
 * produced it unmounted. A closure would pin that list's whole scope; a
 * descriptor re-resolves through loadCodeSource whenever the viewer needs it.
 */
export type CodeRef =
  /* `url` rides along for pages and posts so the viewer can fetch the
     RENDERED document (full <!DOCTYPE> → </html>, plus its stylesheets and
     scripts) rather than only the post_content stored in the DB. */
  | { source: 'page'; id: number; url?: string }
  | { source: 'post'; id: number; url?: string }
  | { source: 'template-part'; id: string }
  | { source: 'block'; id: string }
  | { source: 'snippet'; id: number };

/** The per-language files one code entry is made of. */
export type CodeFileLang = 'html' | 'css' | 'js' | 'php';

/** The minimum a code TAB needs to render itself — everything serialisable. */
export interface CodeFileDescriptor {
  ref: CodeRef;
  /** File-ish name: "about-us.html", "my-snippet.php". */
  name: string;
  language: CodeLang;
  /** Uppercase chip / extension label ("HTML", "PHP", ...). */
  ext: string;
  /** Which of the entry's files to open on — the child row that was clicked.
   *  A page is ONE tab with three language chips, not three tabs, so this is
   *  the chip the tab lands on rather than a separate identity. */
  lang?: CodeFileLang;
  /** Bumped on every open. Without it, re-clicking the same child row after
   *  switching chips by hand would leave `lang` unchanged and the tab stuck
   *  on the chip the user had moved to. */
  openSeq?: number;
}

/** One row under an expanded entry: "checkout.css", "checkout.js", … */
export interface CodeChild {
  name: string;
  lang: CodeFileLang;
  /** Chip wording, shared with the viewer's language strip. */
  label: string;
}

/**
 * The files an entry is made of.
 *
 * A page is rendered by the theme, so it genuinely HAS markup, stylesheets
 * and scripts — the three the Site tree lists under it. A global, a block or
 * a snippet is a single stored source, so it lists exactly one.
 */
export function codeChildren(entry: CodeEntry): CodeChild[] {
  const base = entry.name.replace(/\.[^.]+$/, '');
  switch (entry.ref.source) {
    case 'page':
    case 'post':
      return [
        { name: `${base}.html`, lang: 'html', label: 'HTML / Twig' },
        { name: `${base}.css`, lang: 'css', label: 'CSS' },
        { name: `${base}.js`, lang: 'js', label: 'JavaScript' },
      ];
    case 'snippet': {
      const lang: CodeFileLang = entry.language === 'css' ? 'css'
        : entry.language === 'javascript' ? 'js' : 'php';
      const label = lang === 'css' ? 'CSS' : lang === 'js' ? 'JavaScript' : 'PHP';
      return [{ name: entry.name, lang, label }];
    }
    default:
      return [{ name: `${base}.html`, lang: 'html', label: 'HTML / Twig' }];
  }
}

export interface CodeEntry extends CodeFileDescriptor {
  /** Unique across every kind — also the React key and the selection token. */
  id: string;
  /** Row caption under the name — permalink path, or what the file is. */
  detail: string;
  /** Right-hand label, the Code list's equivalent of Uploaded/Generated. */
  kind: 'Page' | 'Post' | 'Global' | 'Component' | 'Snippet';
}

/** Stable identity for a ref — dedupes "open" so one file gets one tab. */
export function codeRefKey(ref: CodeRef): string {
  return `${ref.source}:${ref.id}`;
}

/**
 * A theme-file-backed template part's id is `theme//slug` (a literal double
 * slash — WordPress core's own convention, see block-template-utils.php).
 * The wp/v2 template-parts/blocks route matches that "/" literally as a
 * path separator; percent-encoding the WHOLE id into one segment (%2F%2F)
 * makes the route 404 — WordPress's rewrite matching never sees two
 * segments to match against. Encode each side, keep the separators raw.
 */
export function encodeRestId(id: string | number): string {
  const str = String(id);
  const segments = str.split('/');
  /* Every id reaching this function comes from this site's own listings
     today — a numeric id, or a template-part slug WordPress has already
     sanitised — so a "." or ".." segment isn't reachable in practice. Guard
     it anyway: encodeURIComponent doesn't touch ".", and a URL parser
     resolves ".."/".", so leaving "/" literal for an id shaped like that
     would walk the request (and the PUT/DELETE that follows it) to a
     different REST route. Fall back to fully encoding the id instead —
     it'll 404 rather than resolve somewhere unintended. */
  if (segments.some((s) => s === '.' || s === '..')) {
    return encodeURIComponent(str);
  }
  return segments.map(encodeURIComponent).join('/');
}

interface PageSource {
  content: string;
  /** True when Elementor owns the page's rendering (`_elementor_edit_mode
   *  === 'builder'`) — post_content is then just Elementor's fallback
   *  markup, not the page, the same reason its CSS/JS chips are read-only. */
  isElementor: boolean;
  elementorEditUrl: string | null;
}

/** Fetches a page/post's raw source AND its Elementor status in one call —
 *  callers that need to decide whether the content is safe to edit (not
 *  just display it) should use this instead of loadCodeSource. */
export function loadPageSource(source: 'page' | 'post', id: number): Promise<PageSource> {
  return getJson<{ content?: string; is_elementor?: boolean; elementor_edit_url?: string | null }>(
    `/${REST_NS_EWB_V2}/${source === 'page' ? 'pages' : 'posts'}/${encodeRestId(id)}`,
  ).then((d) => ({
    content: d.content ?? '',
    /* Fail closed: only a server that positively answers `false` counts as
       "confirmed not Elementor". `is_elementor !== false` — not
       `Boolean(is_elementor)` — so a response that omits the field
       (a future/different endpoint shape) falls on the read-only side,
       the same as a response that actually says `true`. */
    isElementor: d.is_elementor !== false,
    elementorEditUrl: d.elementor_edit_url ?? null,
  }));
}

/**
 * Fetch a code file's raw source.
 *
 * Pages and posts go through the plugin's own reader, which returns raw
 * post_content — core's wp/v2 hands back RENDERED output unless asked for
 * context=edit, and rendered output is not what "the code of this page"
 * means. Template parts and blocks have no plugin endpoint, so they use
 * wp/v2 with context=edit, which is what carries `content.raw`.
 */
export function loadCodeSource(ref: CodeRef): Promise<string> {
  switch (ref.source) {
    case 'page':
    case 'post':
      return loadPageSource(ref.source, ref.id).then((d) => d.content);
    case 'template-part':
    case 'block':
      return getJson<{ content?: { raw?: string } | string }>(
        `/wp/v2/${ref.source === 'template-part' ? 'template-parts' : 'blocks'}/${encodeRestId(ref.id)}?context=edit`,
      ).then((d) => (typeof d.content === 'string' ? d.content : d.content?.raw ?? ''));
    case 'snippet':
      return getJson<{ code?: string }>(`/${REST_NS_EWB_V2}/snippets/${encodeRestId(ref.id)}`).then((d) => d.code ?? '');
  }
}

function restRoot(): string {
  const cfg = window.wposConfig ?? window.wpchatNext;
  const rest = cfg?.restUrl || '';
  return rest.replace(/\/wp-json\/.*$/, '/wp-json');
}

/** A bare "HTTP 404" tells a reader nothing actionable — WordPress's own
 *  REST error body already carries a human `message` (e.g. "No route was
 *  found matching the URL and request method"), so surface that first and
 *  fall back to a status-keyed sentence only when the body isn't JSON. */
export function friendlyHttpError(status: number, body: unknown): string {
  const wpMessage = body && typeof body === 'object' && typeof (body as { message?: unknown }).message === 'string'
    ? (body as { message: string }).message
    : null;
  if (wpMessage) return wpMessage;
  if (status === 404) return translate('errors.codeFile.notFound');
  if (status === 401 || status === 403) return translate('errors.codeFile.noPermission');
  if (status >= 500) return translate('errors.codeFile.serverTrouble');
  return translate('errors.codeFile.requestFailed', { status });
}

/** Same `friendlyHttpError` treatment for a fetch() Response CodeViewerPanel
 *  builds by hand (revisions list / single-revision / restore) rather than
 *  through getJson — those want the friendly message too, not a bare
 *  "HTTP 404", but need their own headers/method so they can't just call
 *  getJson itself. */
export async function throwFriendlyHttpError(res: Response): Promise<never> {
  const body = await res.json().catch(() => null);
  throw new Error(friendlyHttpError(res.status, body));
}

async function getJson<T>(path: string): Promise<T> {
  const root = restRoot();
  if (!root) throw new Error(translate('errors.restEndpointUnavailable'));
  const cfg = window.wposConfig ?? window.wpchatNext;
  const res = await fetch(`${root}${path}`, {
    headers: { 'X-WP-Nonce': cfg?.nonce || '' },
    credentials: 'same-origin',
  });
  if (!res.ok) return throwFriendlyHttpError(res);
  return res.json() as Promise<T>;
}

/** Title → file-ish slug. Falls back to the id so a row is never nameless. */
function fileName(title: string, fallbackId: string | number, ext: string): string {
  const slug = title
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '');
  return `${slug || String(fallbackId)}.${ext}`;
}

/** Permalink → just its path, which is what identifies the page to a reader.
 *  The query stays: a draft's permalink is `/?page_id=3`, and the bare
 *  pathname `/` would label it as the homepage. */
export function urlPath(url: string): string {
  if (!url) return '';
  try {
    const u = new URL(url);
    return (u.pathname || '/') + u.search;
  } catch {
    return url;
  }
}

function snippetLang(language: string): { language: CodeLang; ext: string; fileExt: string } {
  if (language === 'css') return { language: 'css', ext: 'CSS', fileExt: 'css' };
  if (language === 'javascript') return { language: 'javascript', ext: 'JS', fileExt: 'js' };
  return { language: 'php', ext: 'PHP', fileExt: 'php' };
}

export function useSiteCodeFiles(): { entries: CodeEntry[]; loading: boolean } {
  const { pages, loading: pagesLoading } = useSitePages();
  const { components, loading: componentsLoading } = useSiteComponents();
  const { snippets, loading: snippetsLoading } = useSiteSnippets();

  const entries = React.useMemo<CodeEntry[]>(() => {
    const pageEntries: CodeEntry[] = [];
    const postEntries: CodeEntry[] = [];
    for (const p of pages) {
      const isPage = p.type === 'page';
      const entry: CodeEntry = {
        id: `${p.type}:${p.id}`,
        ref: { source: isPage ? 'page' : 'post', id: p.id, url: p.url || undefined },
        name: fileName(p.title, p.id, 'html'),
        detail: urlPath(p.url) || p.status,
        kind: isPage ? 'Page' : 'Post',
        language: 'html',
        ext: 'HTML',
      };
      (isPage ? pageEntries : postEntries).push(entry);
    }

    const globals: CodeEntry[] = [];
    const blocks: CodeEntry[] = [];
    for (const c of components) {
      const rawId = c.id.replace(/^(tpl|block):/, '');
      const isTemplatePart = c.id.startsWith('tpl:');
      const entry: CodeEntry = {
        id: c.id,
        ref: { source: isTemplatePart ? 'template-part' : 'block', id: rawId },
        name: fileName(c.title, rawId, 'html'),
        detail: isTemplatePart
          ? (c.area ? `template part · ${c.area.toLowerCase()}` : 'template part')
          : 'reusable block',
        kind: isTemplatePart ? 'Global' : 'Component',
        language: 'html',
        ext: 'HTML',
      };
      (isTemplatePart ? globals : blocks).push(entry);
    }

    const snippetEntries: CodeEntry[] = snippets.map((s) => {
      const lang = snippetLang(s.language);
      return {
        id: `snippet:${s.id}`,
        ref: { source: 'snippet' as const, id: s.id },
        name: fileName(s.title, s.id, lang.fileExt),
        detail: s.isActive ? 'active' : 'inactive',
        kind: 'Snippet' as const,
        language: lang.language,
        ext: lang.ext,
      };
    });

    /* Pages first, then posts, globals, components, snippets — the order a
       person looks for them in, and the same order the Site tree uses. */
    return [...pageEntries, ...postEntries, ...globals, ...blocks, ...snippetEntries];
  }, [pages, components, snippets]);

  return { entries, loading: pagesLoading || componentsLoading || snippetsLoading };
}
