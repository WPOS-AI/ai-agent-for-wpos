import * as React from 'react';
import { CookingLoader } from './CookingLoader';
import { loadMonaco, wposMonacoTheme } from '../../utils/loadMonaco';
import { useChat } from '../../context/ChatContext';
import { DocFileDropdown, type DocEntry } from './DocFileDropdown';
import { type CodeLangKey } from './langChips';
import { usePageSource } from '../../hooks/usePageSource';
import {
  loadCodeSource,
  loadPageSource,
  codeRefKey,
  codeChildren,
  useSiteCodeFiles,
  encodeRestId,
  throwFriendlyHttpError,
  type CodeFileDescriptor,
  type CodeFileLang,
} from '../../hooks/useSiteCodeFiles';
import { useWidgetsForPage, ensurePageWidgetsLoaded } from '../../hooks/useWidgetsForPage';
import { ComposedPageView, type ComposedToolbarState } from './SiteTreePanel';
import { IconSaveGlyph, IconVersionsGlyph } from './editorToolbarIcons';
import { useT } from '../../i18n/react';
import { t as translate } from '../../i18n';
import { REST_NS_EWB_V2 } from '../../constants/legacyProtocol';

/**
 * CodeViewerPanel — full-pane reader for one opened code file, the Code
 * category's counterpart to DocViewerPanel.
 *
 * A separate panel rather than a branch inside DocViewerPanel because the
 * two resolve their content by different means: a doc is a workspace path
 * fetched through the serve endpoint, a code file is a row in the site
 * (a page, a template part, a snippet) fetched through REST. Sharing the
 * viewer would mean threading a second, mutually-exclusive identity through
 * every one of DocViewerPanel's fetch/preview/dropdown paths.
 *
 * Read-only ONLY for a page/post's CSS/JS chips, its HTML chip once it has
 * on-page widgets (see ComposedPageView, used instead then), and its HTML
 * chip on an Elementor page (post_content is Elementor's fallback markup,
 * not what renders — pageMeta.isElementor, from the same endpoint that
 * supplies the content, gates this): none of those have a single writable
 * source. Everything else here IS editable: snippets save via
 * SnippetEndpoints::updateSnippet (a plain DB row, no rendered form) — same
 * REST calls as Site tree's own SnippetView, kept as an independent
 * implementation rather than shared code, per this panel's own
 * separation-of-concerns reasoning above. Template parts and reusable blocks
 * save via WordPress CORE's own `wp/v2/template-parts` / `wp/v2/blocks` REST
 * controllers, which is real, standard WP behavior — PUTting `content` on a
 * still-theme-file-backed template part is exactly what the core Site Editor
 * does on first customization (it creates the DB override row then). A plain
 * page/post's HTML chip is its raw post_content, which IS a single writable
 * source — it saves via the plugin's own WpEndpoints::updatePage/updatePost
 * (same `PUT .../pages|posts/{id}` other page-editing UI in this app already
 * uses), while its revisions still read from CORE (wp_update_post() tracks
 * them on every save, plugin-triggered or not). Core has no REST "restore"
 * action for either lane, so restoring here fetches the old revision's raw
 * content and PUTs it back as a fresh save, the same non-destructive pattern
 * every other restore in this app uses. */

const FONT_GEIST = 'Geist, Inter Tight, ui-sans-serif, system-ui';

/* Shared with the doc viewer's toolbar so the two strips can't drift: a
   50px band (9px padding + this 32px bar) with a 6px-radius pill. */
const TOOLBAR_BAR_H = 32;
const TOOLBAR_BAR_RADIUS = 6;

const COLOR = {
  panelBg: 'var(--surface-canvas)',   // B3-DM — surround behind the filename strip
  stripBg: 'var(--border-composer)',   // B6-DM — matches the doc viewer's filename pill
  text: 'var(--text-muted)',
  stripText: '#797979', // G1-DM — the filename itself
  iconDim: 'var(--text-placeholder)',   // the pill's search + chevron glyphs
  dim: 'var(--text-placeholder)',
} as const;

function IconCopy() {
  /* copy-01 (Untitled-UI) — the toolbar's own glyph size (14px), matching
     the doc viewer's bare header icons. */
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
      <path d="M2.917 8.75h-.584a1.75 1.75 0 0 1-1.75-1.75V2.333a1.75 1.75 0 0 1 1.75-1.75H7a1.75 1.75 0 0 1 1.75 1.75v.584M7 5.25h4.667a1.75 1.75 0 0 1 1.75 1.75v4.667a1.75 1.75 0 0 1-1.75 1.75H7a1.75 1.75 0 0 1-1.75-1.75V7A1.75 1.75 0 0 1 7 5.25z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconCheck() {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
      <path d="M11.667 3.5L5.25 9.917 2.333 7" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

/* Pill glyphs — verbatim from the doc viewer's filename pill, so the two
   address bars read as the same control. */
function IconPillSearch() {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
      <path d="M12.25 12.25L9.7125 9.7125M11.0833 6.41667C11.0833 8.994 8.994 11.0833 6.41667 11.0833C3.83934 11.0833 1.75 8.994 1.75 6.41667C1.75 3.83934 3.83934 1.75 6.41667 1.75C8.994 1.75 11.0833 3.83934 11.0833 6.41667Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}
function IconPillChevronDown() {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
      <path d="M3.5 5.25L7 8.75L10.5 5.25" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}
function IconPillChevronUp() {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
      <path d="M3.5 8.75L7 5.25L10.5 8.75" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

/**
 * Filename strip — a file-switcher pill, exactly like the doc viewer's.
 *
 * It lists EVERY code file on the site, not just the ones already open in a
 * tab: the point of the control is to reach a file you haven't opened yet
 * (otherwise the tab strip above already does the job). Picking one that IS
 * open switches to its tab; picking one that isn't swaps THIS tab's content
 * in place, so browsing the site's source doesn't leave a trail of pills.
 *
 * It reuses DocFileDropdown rather than cloning it — the picker's grouping is
 * by file extension, which gives Html / Php / Css / Js tabs here for free.
 */
function CodeFilenameStrip({
  file, tabId, activeLang, right,
}: {
  file: CodeFileDescriptor;
  tabId?: string;
  /** Which of this entry's files is on screen — drives the pill's label and
   *  which dropdown row reads as selected. */
  activeLang: CodeFileLang;
  right?: React.ReactNode;
}) {
  const { switchCodeFile } = useChat();
  const { entries } = useSiteCodeFiles();
  const [open, setOpen] = React.useState(false);

  /* Every LANGUAGE file of every entry, not one row per entry: a page's CSS
     and JS are files you'd go looking for by name, and listing only its
     .html made them unreachable from here. The id carries both halves —
     `page:12::css` — so the round trip back into a descriptor is exact.
     DocFileDropdown groups by extension, which turns this into the
     All / Html / Css / Js / Php tab strip for free. */
  const docs = React.useMemo<DocEntry[]>(
    () => entries.flatMap((e) =>
      codeChildren(e).map((c) => ({
        id: `${codeRefKey(e.ref)}::${c.lang}`,
        path: '',
        name: c.name,
      }))),
    [entries],
  );
  const activeKey = `${codeRefKey(file.ref)}::${activeLang}`;

  /* The pill names the file actually on screen — on the CSS chip it reads
     `about.css`, not the entry's `about.html`. */
  const displayName = React.useMemo(() => {
    const entry = entries.find((e) => codeRefKey(e.ref) === codeRefKey(file.ref));
    if (!entry) return file.name;
    return codeChildren(entry).find((c) => c.lang === activeLang)?.name ?? file.name;
  }, [entries, file.ref, file.name, activeLang]);

  const select = (id: string) => {
    const [key, lang] = id.split('::');
    const entry = entries.find((e) => codeRefKey(e.ref) === key);
    if (!entry || !tabId) return;
    /* switchCodeFile handles both cases: a file already in another tab
       activates that tab, anything else swaps this tab's content — and
       either way the descriptor (hence the language) is replaced. */
    switchCodeFile(tabId, {
      ref: entry.ref,
      name: entry.name,
      language: entry.language,
      ext: entry.ext,
      lang: lang as CodeFileLang,
    });
  };

  return (
    /* Geometry copied verbatim from the doc viewer's strip (which in turn
       matches the Preview header): 9px top/bottom, 16 left / 12 right, 12px
       cluster gap, so the pill lands at the same x in all three panels.
       `position: relative` anchors the dropdown. */
    <div
      style={{
        position: 'relative',
        flexShrink: 0,
        paddingTop: 9,
        paddingBottom: 9,
        paddingInlineStart: 16,
        paddingInlineEnd: 12,
        backgroundColor: COLOR.panelBg,
        display: 'flex',
        alignItems: 'center',
        gap: 12,
      }}
    >
      <button
        type="button"
        data-styled
        onClick={() => setOpen((v) => !v)}
        aria-haspopup="dialog"
        aria-expanded={open}
        title={displayName}
        /* `.preview-url-pill` reapplies the #222 fill with !important — WP
           admin's button reset strips the inline backgroundColor, and without
           the class the pill collapses into the bar. Same fix the doc viewer's
           and the Preview tab's pills carry. */
        className="preview-url-pill"
        style={{
          flex: '1 1 0',
          minWidth: 0,
          height: TOOLBAR_BAR_H,
          boxSizing: 'border-box',
          borderRadius: TOOLBAR_BAR_RADIUS,
          backgroundColor: COLOR.stripBg,
          display: 'flex',
          alignItems: 'center',
          gap: 6,
          padding: '0 9px',
          border: 'none',
          cursor: 'pointer',
          color: COLOR.iconDim,
          textAlign: 'start',
          /* `undefined`, not 'visible' — an explicit 'visible' would override
             the `visibility: hidden` the right panel puts on inactive tabs,
             painting this pill over whatever tab is really on screen. */
          visibility: open ? 'hidden' : undefined,
        }}
      >
        <span style={{ display: 'inline-flex', flexShrink: 0, color: COLOR.iconDim }}>
          <IconPillSearch />
        </span>
        <span
          style={{
            flex: 1,
            minWidth: 0,
            fontFamily: FONT_GEIST,
            fontWeight: 500,
            fontSize: 13,
            lineHeight: '16px',
            color: COLOR.stripText,
            whiteSpace: 'nowrap',
            overflow: 'hidden',
            textOverflow: 'ellipsis',
          }}
        >
          {displayName}
        </span>
        <span style={{ display: 'inline-flex', flexShrink: 0, color: COLOR.iconDim }}>
          {open ? <IconPillChevronUp /> : <IconPillChevronDown />}
        </span>
      </button>

      <DocFileDropdown
        open={open}
        onClose={() => setOpen(false)}
        docs={docs}
        activeId={activeKey}
        onSelect={select}
      />

      {right && (
        <div style={{ height: TOOLBAR_BAR_H, display: 'flex', alignItems: 'center', flexShrink: 0 }}>
          {right}
        </div>
      )}
    </div>
  );
}

/** REST root + nonce, same pattern useSiteCodeFiles.ts's private getJson() uses. */
function codeViewerRestConfig(): { restBase: string; nonce: string } {
  const cfg = window.wposConfig ?? window.wpchatNext;
  const restBase = cfg?.restUrl?.replace(/\/wp-json\/.*$/, '/wp-json') || '';
  return { restBase, nonce: cfg?.nonce || '' };
}

interface CodeViewerRevisionMeta {
  id: number;
  created_by: number | null;
  created_by_name: string | null;
  created_at: string;
}

/** Compact version-history flyout — the Site tree viewer (SiteTreePanel.tsx)
 *  has its own copy of this same shape; kept separate rather than shared
 *  since the two Monaco viewers are deliberately independent implementations
 *  (see this file's own docblock on why CodeViewerPanel isn't a branch of
 *  another viewer). */
function CodeViewerVersionsFlyout({
  loading,
  revisions,
  error,
  restoringId,
  onRestore,
  onClose,
}: {
  loading: boolean;
  revisions: CodeViewerRevisionMeta[];
  error: string | null;
  restoringId: number | null;
  onRestore: (id: number) => void;
  onClose: () => void;
}) {
  const { t } = useT();
  return (
    <div
      style={{
        position: 'absolute',
        top: 0,
        insetInlineEnd: 0,
        bottom: 0,
        width: 280,
        backgroundColor: COLOR.panelBg,
        borderInlineStart: `1px solid ${COLOR.dim}`,
        display: 'flex',
        flexDirection: 'column',
        zIndex: 2,
        fontFamily: FONT_GEIST,
      }}
    >
      <div
        style={{
          display: 'flex',
          alignItems: 'center',
          justifyContent: 'space-between',
          padding: '10px 12px',
          borderBottom: `1px solid ${COLOR.dim}`,
          color: COLOR.text,
          fontSize: 13,
          fontWeight: 600,
        }}
      >
        <span>{t('code.editor.versions')}</span>
        <button
          type="button"
          onClick={onClose}
          aria-label={t('common.close')}
          style={{ background: 'transparent', border: 'none', color: COLOR.iconDim, cursor: 'pointer', fontSize: 16, lineHeight: 1 }}
        >
          &times;
        </button>
      </div>
      <div style={{ flex: 1, overflowY: 'auto', padding: 8 }}>
        {loading && <div style={{ padding: 8, color: COLOR.iconDim, fontSize: 12 }}>{t('common.loading')}</div>}
        {error && <div style={{ padding: 8, color: '#e5484d', fontSize: 12 }}>{error}</div>}
        {!loading && !error && revisions.length === 0 && (
          <div style={{ padding: 8, color: COLOR.iconDim, fontSize: 12 }}>
            {t('code.editor.noVersions')}
          </div>
        )}
        {revisions.map((r) => (
          <div
            key={r.id}
            style={{
              display: 'flex',
              alignItems: 'center',
              justifyContent: 'space-between',
              gap: 8,
              padding: '8px 4px',
              borderBottom: `1px solid ${COLOR.stripBg}`,
            }}
          >
            <div style={{ minWidth: 0 }}>
              <div style={{ color: COLOR.text, fontSize: 12, whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' }}>
                {r.created_at}
              </div>
              {r.created_by_name && (
                <div style={{ color: COLOR.iconDim, fontSize: 11 }}>{r.created_by_name}</div>
              )}
            </div>
            <button
              type="button"
              onClick={() => onRestore(r.id)}
              disabled={restoringId !== null}
              style={{
                flexShrink: 0,
                padding: '4px 8px',
                fontSize: 12,
                borderRadius: 4,
                border: `1px solid ${COLOR.dim}`,
                background: COLOR.stripBg,
                color: COLOR.text,
                cursor: restoringId !== null ? 'default' : 'pointer',
              }}
            >
              {restoringId === r.id ? t('code.editor.restoring') : t('code.editor.restore')}
            </button>
          </div>
        ))}
      </div>
    </div>
  );
}

export function CodeViewerPanel({ file, tabId }: { file: CodeFileDescriptor; tabId?: string }) {
  const { t } = useT();
  const containerRef = React.useRef<HTMLDivElement>(null);
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const editorRef = React.useRef<any>(null);
  const [code, setCode] = React.useState<string | null>(null);
  const [error, setError] = React.useState<string | null>(null);
  const [copied, setCopied] = React.useState(false);
  const [monacoReady, setMonacoReady] = React.useState<boolean>(
    () => Boolean((window as unknown as { monaco?: unknown }).monaco),
  );

  /* Shared Monaco singleton — the same instance Site tree's snippet view and
     ArtifactPanel boot, so a code tab costs no extra editor download. */
  React.useEffect(() => {
    if (monacoReady) return;
    let cancelled = false;
    loadMonaco()
      .then(() => { if (!cancelled) setMonacoReady(true); })
      .catch((e) => { if (!cancelled) setError(String(e?.message || e)); });
    return () => { cancelled = true; };
  }, [monacoReady]);

  /* ── Two sources, exactly one of which ever fetches ──
     A page or post shows its RENDERED document, split into HTML / CSS / JS
     the way the Site tree's code view does — that is what "the code of this
     page" means to someone reading it, and post_content alone shows neither
     the theme's markup around it nor a single stylesheet. Globals, blocks
     and snippets have no URL to render, so they keep the direct REST read.
     Both hooks stay unconditional (Rules of Hooks); the inactive one is
     handed `undefined` / short-circuits, so only one hits the network. */
  const ref = file.ref;
  const isPageLike = ref.source === 'page' || ref.source === 'post';
  const pageUrl = ref.source === 'page' || ref.source === 'post' ? ref.url : undefined;
  const page = usePageSource(pageUrl);

  const [lang, setLang] = React.useState<CodeLangKey>(
    () => (file.lang && file.lang !== 'php' ? file.lang : 'html'),
  );
  /* Opening `x.css` from the list lands the tab on the CSS chip. Keyed on
     openSeq as well as lang so re-opening the same child after switching
     chips by hand still snaps back — the lang alone wouldn't have changed. */
  React.useEffect(() => {
    if (file.lang && file.lang !== 'php') setLang(file.lang);
  }, [file.lang, file.openSeq]);

  /* Same shared per-page widget cache Site tree's Pages tab uses — fetched
     here independently since this panel is reached via a different route
     (the Files list / a code-search result) with no SiteTreePanel instance
     necessarily mounted to have already triggered the load. */
  const { widgetsByPageId } = useWidgetsForPage();
  const pageId = isPageLike && typeof ref.id === 'number' ? ref.id : null;
  React.useEffect(() => {
    if (pageId != null) ensurePageWidgetsLoaded(pageId);
  }, [pageId]);
  const pageWidgets = pageId != null ? (widgetsByPageId[pageId] || []) : [];
  const showComposedPage = isPageLike && pageWidgets.length > 0;
  /* ComposedPageView keeps its own save/versions state (per-widget saves,
     a different mechanism from everything else here) but reports it up so
     the SAME toolbar strip below draws its buttons too — inline with the
     search bar, not a second bar underneath it. Reset on refKey change so a
     tab switch never shows the previous composed page's stale controls. */
  const [composedToolbar, setComposedToolbar] = React.useState<ComposedToolbarState | null>(null);
  const refKeyForReset = `${file.ref.source}:${file.ref.id}`;
  React.useEffect(() => { setComposedToolbar(null); }, [refKeyForReset]);

  /* Elementor owns a page's rendering whenever `_elementor_edit_mode` is
     'builder' — post_content is then just Elementor's fallback markup, not
     the page (the same reason PostMigrationRepair treats the two as
     mutually exclusive sources of truth). null until loadPageSource below
     resolves it; isPageContent stays false until it's confirmed false. */
  const [pageMeta, setPageMeta] = React.useState<{ isElementor: boolean; elementorEditUrl: string | null } | null>(null);
  React.useEffect(() => { setPageMeta(null); }, [refKeyForReset]);

  /* Editable dispatch across three independent save mechanisms:
       - snippet          → SnippetEndpoints (custom, wpcursor-ewb/v2)
       - template-part / block → WordPress core (wp/v2), see docblock above
       - page/post HTML chip → the plugin's own pages/posts endpoints
         (WpEndpoints::updatePage/updatePost already accept `content`) — the
         raw post_content, which IS a single writable source PROVIDED
         Elementor doesn't own the page (see pageMeta above); Elementor
         pages' HTML chip stays read-only like their CSS/JS chips do, for
         the same "no single writable source" reason. Composed pages
         (on-page widgets) route around all of this via ComposedPageView
         instead. */
  const isSnippet = ref.source === 'snippet';
  const snippetId = isSnippet ? ref.id : undefined;
  const isTemplatePart = ref.source === 'template-part';
  const isBlock = ref.source === 'block';
  const coreCollection = isTemplatePart ? 'template-parts' : isBlock ? 'blocks' : null;
  /* Not encodeURIComponent(String(ref.id)) — a theme-file-backed template
     part's id is "theme//slug" and the route matches that "/" literally;
     see encodeRestId's docblock in useSiteCodeFiles.ts. */
  const coreId = coreCollection ? encodeRestId(ref.id) : null;
  const isPageContent = isPageLike && !showComposedPage && lang === 'html'
    && pageMeta !== null && !pageMeta.isElementor;
  const pageCollection = ref.source === 'page' ? 'pages' : 'posts';
  const editable = isSnippet || coreCollection !== null || isPageContent;
  /* Core tracks revisions on every wp_update_post() call, including the
     plugin's own — so a page/post's HTML chip reuses the exact core
     revisions read + refetch-then-PUT restore pattern template parts use,
     just against `wp/v2/pages|posts` for the read and the plugin's own
     endpoint (consistent with `save` below) for the restore PUT. */
  const revisionsCollection = coreCollection ?? (isPageContent ? pageCollection : null);
  const revisionsId = coreCollection ? coreId : (isPageContent ? pageId : null);

  const [dirty, setDirty] = React.useState(false);
  const [saving, setSaving] = React.useState(false);
  const [saveError, setSaveError] = React.useState<string | null>(null);
  const [saveOk, setSaveOk] = React.useState(false);
  const savedValueRef = React.useRef<string>('');
  const editableRef = React.useRef(editable);
  editableRef.current = editable;

  const [showVersions, setShowVersions] = React.useState(false);
  const [revisions, setRevisions] = React.useState<CodeViewerRevisionMeta[]>([]);
  const [revisionsLoading, setRevisionsLoading] = React.useState(false);
  const [revisionsError, setRevisionsError] = React.useState<string | null>(null);
  const [restoringId, setRestoringId] = React.useState<number | null>(null);

  const refKey = `${file.ref.source}:${file.ref.id}`;
  React.useEffect(() => {
    /* Composed pages have no single source (ComposedPageView owns them);
       a page/post's CSS/JS chips read the rendered scrape (`page.css` /
       `page.js`) below instead — only the HTML chip fetches raw content
       (and, for a page/post, whether Elementor owns it — see pageMeta). */
    if (showComposedPage) return;
    if (isPageLike && lang !== 'html') return;
    let cancelled = false;
    setCode(null);
    setError(null);
    setDirty(false);
    setSaveError(null);
    setShowVersions(false);
    if (isPageLike) {
      loadPageSource(ref.source as 'page' | 'post', ref.id as number)
        .then((meta) => {
          if (cancelled) return;
          setPageMeta({ isElementor: meta.isElementor, elementorEditUrl: meta.elementorEditUrl });
          /* `body` below ignores this for an Elementor page (falls back to
             the rendered fetch instead), so there's no placeholder-string
             concern here the way there is for the generic branch below. */
          savedValueRef.current = meta.content;
          setCode(meta.content);
        })
        .catch((e) => { if (!cancelled) setError(String(e?.message || e)); });
    } else {
      loadCodeSource(file.ref)
        .then((src) => {
          if (cancelled) return;
          /* Empty content on anything editable is a real, saveable state —
             the "(this file is empty)" placeholder is read-only display copy
             and must never be fed into an editable buffer (saving it would
             write that literal string back as the real content). editableRef,
             not the closed-over `editable`: this effect deliberately excludes
             `editable` from its deps (see below) — a page/post's own branch
             above never reads it at all, and for THIS branch it never
             actually changes mid-flight (snippet/template-part/block have no
             async "editability" answer to wait on), so the ref is exactly as
             current as a dependency would have been, without forcing every
             plain page's pageMeta resolution to re-run this whole effect. */
          const value = editableRef.current ? (src ?? '') : (src || translate('code.editor.fileEmpty'));
          savedValueRef.current = value;
          setCode(value);
        })
        .catch((e) => { if (!cancelled) setError(String(e?.message || e)); });
    }
    return () => { cancelled = true; };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [refKey, isPageLike, lang, showComposedPage]);

  /* A page with no permalink (an unpublished draft, say) has nothing to
     fetch for the rendered CSS/JS chips (or an Elementor HTML chip, which
     falls back to the same rendered view) — say so rather than leaving an
     empty editor under a loader. A plain page's HTML chip needs no URL at
     all: it reads/writes post_content by ID, so even an unpublished draft's
     markup is reachable here. */
  const body: string | null = isPageLike
    ? (isPageContent
        ? code
        : lang === 'html' && pageMeta === null
          ? null // still resolving is_elementor — avoid flashing rendered content that a plain page is about to replace with the editable source
          : !pageUrl
            ? '<!-- This page has no public URL yet, so its rendered source cannot be read. -->'
            : page.error
              ? `<!-- Failed to load page source: ${page.error} -->`
              : page.loading ? null : (lang === 'html' ? page.html : lang === 'css' ? page.css : page.js))
    : code;
  const monacoLang = isPageLike
    ? (lang === 'js' ? 'javascript' : lang)
    : file.language;
  /* Which of the entry's files is on screen. A page follows the chips; a
     snippet is its single language; a global or block is its markup. */
  const activeLang: CodeFileLang = isPageLike
    ? lang
    : ref.source === 'snippet'
      ? (file.language === 'css' ? 'css' : file.language === 'javascript' ? 'js' : 'php')
      : 'html';

  React.useEffect(() => {
    if (!monacoReady || body === null || !containerRef.current) return;
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const monaco = (window as any).monaco;
    if (!editorRef.current) {
      // Code reads left-to-right even in an RTL admin.
      containerRef.current.dir = 'ltr';
      editorRef.current = monaco.editor.create(containerRef.current, {
        value: body,
        language: monacoLang,
        theme: wposMonacoTheme(),
        readOnly: !editableRef.current,
        domReadOnly: !editableRef.current,
        automaticLayout: true,
        minimap: { enabled: false },
        scrollBeyondLastLine: false,
        fontSize: 13,
        lineNumbers: 'on',
        renderLineHighlight: 'none',
        wordWrap: 'on',
        padding: { top: 12, bottom: 12 },
      });
      /* Registered once, at creation — reads editableRef rather than closing
         over this run's `editable`, since the same editor instance can be
         reused across a file switch via the filename pill (see
         CodeFilenameStrip's docblock: "swaps THIS tab's content in place").
         A readOnly model still fires this on programmatic setValue() calls,
         so the ref guard is what keeps a non-snippet file's load from being
         mis-marked dirty. */
      editorRef.current.onDidChangeModelContent(() => {
        if (!editableRef.current) return;
        const v = editorRef.current?.getValue();
        setDirty(v !== savedValueRef.current);
        setSaveOk(false);
      });
    } else {
      editorRef.current.updateOptions({ readOnly: !editable, domReadOnly: !editable });
      // Equality guard: after a save/restore we push the same value back in
      // via setCode() to keep `body` consistent; without this an
      // unconditional setValue() would reset Monaco's undo stack for no
      // content change.
      if (editorRef.current.getValue() !== body) {
        editorRef.current.setValue(body);
      }
      const model = editorRef.current.getModel();
      if (model) monaco.editor.setModelLanguage(model, monacoLang);
    }
  }, [monacoReady, body, monacoLang, editable]);

  React.useEffect(() => () => {
    if (editorRef.current) { editorRef.current.dispose(); editorRef.current = null; }
  }, []);

  const save = React.useCallback(() => {
    if (!editable || !editorRef.current || saving) return;
    const value = editorRef.current.getValue();
    const { restBase, nonce } = codeViewerRestConfig();
    if (!restBase) { setSaveError(translate('code.editor.restUnavailable')); return; }
    const url = isSnippet
      ? `${restBase}/${REST_NS_EWB_V2}/snippets/${snippetId}`
      : isPageContent
        ? `${restBase}/${REST_NS_EWB_V2}/${pageCollection}/${pageId}`
        : `${restBase}/wp/v2/${coreCollection}/${coreId}`;
    const body = isSnippet ? { code: value } : { content: value };
    setSaving(true);
    setSaveError(null);
    fetch(url, {
      method: 'PUT',
      headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify(body),
    })
      .then(async (r) => {
        const data = await r.json().catch(() => ({}));
        if (!r.ok || data?.success === false) {
          throw new Error(data?.error || data?.message || `HTTP ${r.status}`);
        }
        return data;
      })
      .then(() => {
        savedValueRef.current = value;
        setCode(value);
        setDirty(false);
        setSaveOk(true);
        window.setTimeout(() => setSaveOk(false), 2000);
      })
      .catch((e) => setSaveError(String(e?.message || e)))
      .finally(() => setSaving(false));
  }, [editable, isSnippet, snippetId, isPageContent, pageCollection, pageId, coreCollection, coreId, saving]);

  const loadRevisions = React.useCallback(() => {
    if (!editable) return;
    const { restBase, nonce } = codeViewerRestConfig();
    if (!restBase) { setRevisionsError(translate('code.editor.restUnavailable')); return; }
    setRevisionsLoading(true);
    setRevisionsError(null);
    const url = isSnippet
      ? `${restBase}/${REST_NS_EWB_V2}/snippets/${snippetId}/revisions`
      // _embed=author resolves the numeric author id to a display name in
      // one request — core's revision objects otherwise only carry the id.
      // Pages/posts read core's own revisions (wp_update_post() — including
      // the plugin's own save above — tracks them automatically).
      : `${restBase}/wp/v2/${revisionsCollection}/${revisionsId}/revisions?_embed=author`;
    fetch(url, { headers: { 'X-WP-Nonce': nonce }, credentials: 'same-origin' })
      .then((r) => r.ok ? r.json() : throwFriendlyHttpError(r))
      // eslint-disable-next-line @typescript-eslint/no-explicit-any
      .then((data: any) => {
        if (isSnippet) {
          setRevisions((data.revisions || []) as CodeViewerRevisionMeta[]);
          return;
        }
        const list = Array.isArray(data) ? data : [];
        // eslint-disable-next-line @typescript-eslint/no-explicit-any
        setRevisions(list.map((r: any) => ({
          id: r.id,
          created_by: typeof r.author === 'number' ? r.author : null,
          created_by_name: r._embedded?.author?.[0]?.name ?? null,
          created_at: r.date || r.modified || '',
        })));
      })
      .catch((e) => setRevisionsError(String(e?.message || e)))
      .finally(() => setRevisionsLoading(false));
  }, [editable, isSnippet, snippetId, revisionsCollection, revisionsId]);

  const toggleVersions = () => {
    setShowVersions((v) => {
      const next = !v;
      if (next) loadRevisions();
      return next;
    });
  };

  const restore = React.useCallback((revisionId: number) => {
    if (!editable) return;
    const { restBase, nonce } = codeViewerRestConfig();
    if (!restBase) return;
    setRestoringId(revisionId);

    if (isSnippet) {
      fetch(`${restBase}/${REST_NS_EWB_V2}/snippets/${snippetId}/revisions/${revisionId}/restore`, {
        method: 'POST',
        headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
        credentials: 'same-origin',
      })
        .then(async (r) => {
          const data = await r.json().catch(() => ({}));
          if (!r.ok || data?.success === false) {
            throw new Error(data?.error || data?.message || `HTTP ${r.status}`);
          }
          return data as { code?: string };
        })
        .then((data) => {
          const restored = data.code ?? '';
          savedValueRef.current = restored;
          setCode(restored);
          setDirty(false);
          setShowVersions(false);
          loadRevisions();
        })
        .catch((e) => setRevisionsError(String(e?.message || e)))
        .finally(() => setRestoringId(null));
      return;
    }

    // Core has no REST "restore" action — fetch the old revision's raw
    // content, then PUT it back to the parent as a fresh save. Creates a
    // new revision on top rather than mutating history, same as every
    // other restore in this app. The PUT target matches `save` above: the
    // plugin's own endpoint for a page/post, core's for template-parts/blocks.
    const restoreUrl = isPageContent
      ? `${restBase}/${REST_NS_EWB_V2}/${pageCollection}/${pageId}`
      : `${restBase}/wp/v2/${coreCollection}/${coreId}`;
    fetch(`${restBase}/wp/v2/${revisionsCollection}/${revisionsId}/revisions/${revisionId}?context=edit`, {
      headers: { 'X-WP-Nonce': nonce },
      credentials: 'same-origin',
    })
      .then((r) => r.ok ? r.json() : throwFriendlyHttpError(r))
      .then((data: { content?: { raw?: string } }) => {
        /* Guard against a confirmed WP core quirk: a theme-file-backed
           template part's revision list can return malformed entries
           (revision id === the parent's own id) whose /revisions/{id}
           fetch then resolves to nothing. Failing loudly here beats
           silently showing an empty editor while the live template part
           is left untouched (PUTting `content: null` is a no-op server
           side, not a blank-out — isset() is false for JSON null — so a
           naive "restore" would lie about having restored anything). */
        if (typeof data.content?.raw !== 'string') {
          throw new Error(translate('code.editor.revisionUnreadable'));
        }
        const restoredContent = data.content.raw;
        return fetch(restoreUrl, {
          method: 'PUT',
          headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
          credentials: 'same-origin',
          body: JSON.stringify({ content: restoredContent }),
        }).then(async (r2) => {
          const d2 = await r2.json().catch(() => ({}));
          if (!r2.ok) throw new Error(d2?.message || `HTTP ${r2.status}`);
          return restoredContent;
        });
      })
      .then((restoredContent) => {
        savedValueRef.current = restoredContent;
        setCode(restoredContent);
        setDirty(false);
        setShowVersions(false);
        loadRevisions();
      })
      .catch((e) => setRevisionsError(String(e?.message || e)))
      .finally(() => setRestoringId(null));
  }, [editable, isSnippet, snippetId, isPageContent, pageCollection, pageId, coreCollection, coreId, revisionsCollection, revisionsId, loadRevisions]);

  const copy = () => {
    if (body === null) return;
    /* Absent on http:// admin hosts, which local installs still are — fall
       through silently; the editor's own Ctrl+C still works. */
    navigator.clipboard?.writeText(body).then(
      () => {
        setCopied(true);
        window.setTimeout(() => setCopied(false), 1600);
      },
      () => { /* clipboard denied */ },
    );
  };

  /* A composed page's Save/Versions state lives in ComposedPageView (its own
     per-widget save mechanism) but reports up via onToolbarChange so this
     ONE strip draws its buttons too — inline with the search bar for every
     file type, rather than ComposedPageView drawing a second bar under it. */
  const toolbarActive = showComposedPage ? composedToolbar !== null : editable;
  const toolbarDirty = showComposedPage ? (composedToolbar?.dirty ?? false) : dirty;
  const toolbarSaving = showComposedPage ? (composedToolbar?.saving ?? false) : saving;
  const toolbarSaveOk = showComposedPage ? (composedToolbar?.saveOk ?? false) : saveOk;
  const toolbarSaveError = showComposedPage ? (composedToolbar?.saveError ?? null) : saveError;
  const toolbarShowVersions = showComposedPage ? (composedToolbar?.showVersions ?? false) : showVersions;
  const toolbarToggleVersions = showComposedPage ? (composedToolbar?.toggleVersions ?? (() => {})) : toggleVersions;
  const toolbarSave = showComposedPage ? (composedToolbar?.save ?? (() => {})) : save;

  return (
    /* ph-no-capture: the opened file's source stays out of PostHog session replay. */
    <div className="ph-no-capture flex flex-col h-full" style={{ backgroundColor: COLOR.panelBg }}>
      {/* Filename strip — same 50px band / 32px pill geometry as the doc
          viewer's header, and the same click-to-search file switcher. */}
      <CodeFilenameStrip
        file={file}
        tabId={tabId}
        activeLang={activeLang}
        /* Copy rides in the right cluster as a BARE glyph, the same treatment
           the doc viewer gives its own toolbar icons — a filled chip here
           would shorten the pill and break the shared geometry. */
        right={(
          <div style={{ display: 'flex', alignItems: 'center', gap: 8, flexShrink: 0 }}>
            {toolbarActive && toolbarDirty && <span style={{ color: '#dba617', fontSize: 12 }}>{t('code.editor.unsaved')}</span>}
            {toolbarActive && toolbarSaveOk && !toolbarDirty && <span style={{ color: '#5DB473', fontSize: 12 }}>{t('code.editor.saved')}</span>}
            {toolbarActive && toolbarSaveError && <span style={{ color: '#e5484d', fontSize: 12, maxWidth: 160, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }} title={toolbarSaveError}>{toolbarSaveError}</span>}
            {toolbarActive && (
              <button
                type="button"
                data-styled
                onClick={toolbarToggleVersions}
                aria-label={t('code.editor.versions')}
                aria-pressed={toolbarShowVersions}
                title={t('code.editor.versions')}
                style={{
                  width: 22,
                  height: 22,
                  display: 'inline-flex',
                  alignItems: 'center',
                  justifyContent: 'center',
                  padding: 0,
                  borderRadius: 4,
                  border: 'none',
                  background: toolbarShowVersions ? COLOR.stripBg : 'transparent',
                  color: toolbarShowVersions ? COLOR.text : COLOR.iconDim,
                  cursor: 'pointer',
                  flexShrink: 0,
                  transition: 'color 120ms',
                }}
              >
                <IconVersionsGlyph />
              </button>
            )}
            {toolbarActive && (
              <button
                type="button"
                data-styled
                onClick={toolbarSave}
                disabled={!toolbarDirty || toolbarSaving}
                aria-label={toolbarSaving ? t('common.saving') : t('common.save')}
                title={toolbarSaving ? t('common.saving') : t('common.save')}
                style={{
                  width: 22,
                  height: 22,
                  display: 'inline-flex',
                  alignItems: 'center',
                  justifyContent: 'center',
                  padding: 0,
                  borderRadius: 4,
                  border: 'none',
                  background: 'transparent',
                  color: !toolbarDirty || toolbarSaving ? COLOR.iconDim : '#5DB473',
                  cursor: !toolbarDirty || toolbarSaving ? 'default' : 'pointer',
                  flexShrink: 0,
                  transition: 'color 120ms',
                }}
              >
                <IconSaveGlyph />
              </button>
            )}
            <button
              type="button"
              data-styled
              onClick={copy}
              disabled={body === null}
              aria-label={copied ? t('common.copied') : t('code.editor.copySource')}
              title={copied ? t('common.copied') : t('code.editor.copySource')}
              style={{
                width: 22,
                height: 22,
                display: 'inline-flex',
                alignItems: 'center',
                justifyContent: 'center',
                padding: 0,
                borderRadius: 4,
                border: 'none',
                background: 'transparent',
                color: copied ? COLOR.text : COLOR.iconDim,
                cursor: body === null ? 'default' : 'pointer',
                flexShrink: 0,
                transition: 'color 120ms',
              }}
            >
              {copied ? <IconCheck /> : <IconCopy />}
            </button>
          </div>
        )}
      />

      {/* No language chip row: which of the entry's files is on screen is
          chosen where the files are listed — the Code list's child rows and
          this pill's own dropdown, both of which name them individually. A
          third control for the same thing was redundant. */}

      <div className="flex-1 min-h-0" style={{ position: 'relative', display: 'flex', flexDirection: 'column' }}>
        {showComposedPage ? (
          /* Own Monaco instance + save logic (per-widget PUTs, a different
             mechanism from everything else here) — but its Save/Versions
             BUTTONS are drawn above, in the strip's `right` slot, via
             composedToolbar/onToolbarChange (see toolbarActive & friends
             above). `editorRef`/`code`/CodeViewerVersionsFlyout below still
             don't apply here — those belong to the non-composed path. */
          <ComposedPageView pageWidgets={pageWidgets} lang={lang} onToolbarChange={setComposedToolbar} />
        ) : error ? (
          <div style={{ padding: 16, fontFamily: FONT_GEIST, fontSize: 13, color: COLOR.dim }}>
            <div style={{ color: COLOR.text, fontWeight: 600, marginBottom: 4 }}>{t('code.editor.loadFailed')}</div>
            {error}
          </div>
        ) : (
          <>
            {isPageLike && lang === 'html' && pageMeta?.isElementor && (
              <div
                style={{
                  flexShrink: 0,
                  padding: '6px 12px',
                  fontSize: 12,
                  color: COLOR.text,
                  backgroundColor: COLOR.panelBg,
                }}
              >
                {t('code.editor.elementorNotice')}
                {pageMeta.elementorEditUrl && (
                  <>
                    {' '}
                    <a href={pageMeta.elementorEditUrl} target="_blank" rel="noreferrer" style={{ color: '#5B9BD5' }}>
                      {t('code.editor.editInElementor')}
                    </a>
                  </>
                )}
              </div>
            )}
            <div style={{ flex: 1, position: 'relative' }}>
              <div ref={containerRef} style={{ position: 'absolute', inset: 0 }} />
              {(!monacoReady || body === null) && (
                <CookingLoader style={{ position: 'absolute', inset: 0 }} />
              )}
              {editable && showVersions && (
                <CodeViewerVersionsFlyout
                  loading={revisionsLoading}
                  revisions={revisions}
                  error={revisionsError}
                  restoringId={restoringId}
                  onRestore={restore}
                  onClose={() => setShowVersions(false)}
                />
              )}
            </div>
          </>
        )}
      </div>
    </div>
  );
}
