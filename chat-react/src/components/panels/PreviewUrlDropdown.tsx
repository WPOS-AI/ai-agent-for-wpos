import * as React from 'react';
import { useSitePages } from '../../hooks/useSitePages';
import { useSiteWidgets } from '../../hooks/useSiteWidgets';
import { useLayout } from '../../context/LayoutContext';
import { useT } from '../../i18n/react';
import { t as translate } from '../../i18n';
import { REST_NS_EWB_V1 } from '../../constants/legacyProtocol';

/**
 * Page-picker popover — Figma node 4880:395 (page-picker section).
 *
 * Pixel-perfect spec from Figma (verbatim measurements):
 *  - Card: 806×337, bg var(--surface-composer), 1px border var(--surface-hover), radius 6
 *  - Search row (top, full width): 32px tall, 1px bottom border, search-md
 *    icon at x:9 / chevron-up at x:783, "Services" placeholder text 13/16 #797979
 *  - Body row: 305px tall, two columns
 *      • Left section 474×305, 1px right border (separator)
 *          - Tabs strip 32px tall: Pages/Globals/Components, gap matches
 *            Figma label x positions (18, 74, 139); active "Pages" var(--text-muted)
 *            with 1px bottom-tab underline; inactive var(--text-placeholder); 1px bottom border
 *          - List below: 9px horizontal padding, rows 28×457 with 5px radius;
 *            active row bg var(--border-composer) + var(--text-muted) text + right-aligned "39m ago"
 *            in var(--text-placeholder) / 11/16
 *      • Right section 332×305, padding 16
 *          - Thumbnail 300×169, bg var(--text-body), radius 6
 *          - "Published" 13/20 medium #36864A
 *          - Footer "Tip: Use @ in prompt box to mention" 13/16 #797979
 *            with bold var(--text-body) prefix, 1px top border spanning full width
 *
 * Animation: card is always mounted; opacity + transform: scaleY(0.4)
 * (transform-origin top) makes it look like it unfolds from the pill on
 * open. Cubic-bezier(.16,1,.3,1) for snappy ease-out.
 */

export interface PreviewPage {
  id: string;
  title: string;
  /** Relative-time label shown next to the active row, e.g. "39m ago". */
  lastModified?: string;
  published?: boolean;
  /** Optional thumbnail src for the right-hand preview card. */
  thumbnailUrl?: string;
  /** Block-theme template-part area (`header` | `footer` | `uncategorized` | …).
   *  Set on Globals rows so the right-pane iframe can scroll/highlight the
   *  matching region of the home page on hover. */
  area?: string;
  /** Template-part slug (e.g. `header`, `footer-newsletter`). Used as a
   *  fallback locator when `area` doesn't disambiguate (multiple headers). */
  templateSlug?: string;
}

interface Props {
  open: boolean;
  onClose: () => void;
  pages: PreviewPage[];
  /** Blog posts shown by the Blog Posts tab. Same shape as `pages` — each
   *  `id` is the post's public URL, so selecting/previewing a post follows
   *  the identical iframe path as a page. Defaults to empty when omitted. */
  posts?: PreviewPage[];
  activePageId?: string;
  onSelectPage?: (id: string) => void;
}

/* Globals (template parts) were merged into the Components tab — see the
   sourceList composition below. The dropdown surfaces three tabs: Pages,
   Components (template parts followed by reusable blocks), and Blog Posts.
   Keep the underlying `globals` / `components` state separate so fetch
   cadence + refresh logic don't have to be reworked. */
type DropdownTab = 'pages' | 'components' | 'posts';

const CARD_BG = 'var(--surface-composer)';
const BORDER = 'var(--surface-hover)';
const ROW_ACTIVE_BG = 'var(--border-composer)';
const TEXT_PRIMARY = 'var(--text-placeholder)';
const TEXT_ACTIVE = 'var(--text-muted)';
const TEXT_INACTIVE = '#797979';
const TEXT_MUTED = 'var(--text-placeholder)';
const PUBLISHED = '#36864A';
const DRAFT = 'var(--text-placeholder)';
/* Dark preview background — used both for the wrapper placeholder while
   the iframe loads AND injected as the iframe `<body>` background during
   Globals/Components isolation, so the centered region sits on the same
   dark surface as the rest of the dropdown card (var(--surface-composer)) instead of the
   theme's default white. */
const THUMB_BG = 'var(--border-composer)';

function IconSearch() {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
      <path d="M12.25 12.25L9.7125 9.7125M11.0833 6.41667C11.0833 8.994 8.994 11.0833 6.41667 11.0833C3.83934 11.0833 1.75 8.994 1.75 6.41667C1.75 3.83934 3.83934 1.75 6.41667 1.75C8.994 1.75 11.0833 3.83934 11.0833 6.41667Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconChevronUp() {
  return (
   <svg width="14" height="14" viewBox="0 0 14 14" fill="none" xmlns="http://www.w3.org/2000/svg">
<path d="M3.5 8.75L7 5.25L10.5 8.75" stroke="var(--text-placeholder)" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round"/>
</svg>

  );
}

function IconFile() {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
      <path d="M3.5 1.75h4.083l3.21 3.5v6.417a.875.875 0 0 1-.876.875H3.5a.875.875 0 0 1-.875-.875V2.625A.875.875 0 0 1 3.5 1.75z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M7.583 1.75v3.208a.292.292 0 0 0 .292.292h2.918" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

/** Convert a WP date string to a Figma-style short relative label
 *  ("39m ago"). Accepts both `modified_gmt` ("YYYY-MM-DDTHH:MM:SS", UTC,
 *  no Z suffix — WP omits it) and `modified` (same format, but in the
 *  site's local timezone). Pass `isGmt` so we can append "Z" to GMT
 *  values and let the browser parse them as UTC; local values are parsed
 *  in the browser's timezone, which is wrong by the site/browser offset
 *  but acceptable for a relative label. Returns undefined when the
 *  string is unparseable. Mirrors PagePreviewPanel.relativeTime. */
function relativeTimeFromWp(value: string, isGmt: boolean): string | undefined {
  const ts = Date.parse(isGmt ? `${value}Z` : value);
  if (!Number.isFinite(ts) || ts <= 0) return undefined;
  const diff = Math.max(0, Date.now() - ts);
  const m = Math.floor(diff / 60000);
  if (m < 1) return translate('preview.time.justNow');
  if (m < 60) return translate('preview.time.minutesAgo', { n: m });
  const h = Math.floor(m / 60);
  if (h < 24) return translate('preview.time.hoursAgo', { n: h });
  const d = Math.floor(h / 24);
  if (d < 7) return translate('preview.time.daysAgo', { n: d });
  const w = Math.floor(d / 7);
  if (w < 4) return translate('preview.time.weeksAgo', { n: w });
  const mo = Math.floor(d / 30);
  if (mo < 12) return translate('preview.time.monthsAgo', { n: mo });
  return translate('preview.time.yearsAgo', { n: Math.floor(d / 365) });
}

function useDismiss(open: boolean, onClose: () => void, ref: React.RefObject<HTMLElement>) {
  React.useEffect(() => {
    if (!open) return;
    const onMouseDown = (e: MouseEvent) => {
      if (ref.current && !ref.current.contains(e.target as Node)) onClose();
    };
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') onClose(); };
    document.addEventListener('mousedown', onMouseDown);
    document.addEventListener('keydown', onKey);
    return () => {
      document.removeEventListener('mousedown', onMouseDown);
      document.removeEventListener('keydown', onKey);
    };
  }, [open, onClose, ref]);
}

export function PreviewUrlDropdown({ open, onClose, pages, posts, activePageId, onSelectPage }: Props) {
  const rootRef = React.useRef<HTMLDivElement>(null);
  const inputRef = React.useRef<HTMLInputElement>(null);
  const [tab, setTab] = React.useState<DropdownTab>('pages');
  const [query, setQuery] = React.useState('');
  const { t } = useT();
  useDismiss(open, onClose, rootRef);

  /* Keep the latest posts in a ref so the open-effect below can decide
     which tab to start on WITHOUT listing `posts` in its dep array — a new
     posts array identity (arrives when the REST fetch lands) would
     otherwise re-run the effect and wipe the user's in-progress search. */
  const postsRef = React.useRef(posts);
  postsRef.current = posts;

  /* Close on splitter drag — the dropdown stretches with `left:12 / right:12`,
     so any width change re-flows the thumbnails, search row, and tab labels
     while the user is dragging. Closing it the moment dragging starts keeps
     the dropdown stable (no text reflow / thumbnail rescale during the drag). */
  const { splitterDragging } = useLayout();
  React.useEffect(() => {
    if (open && splitterDragging) onClose();
  }, [open, splitterDragging, onClose]);
  /* Real-time data: re-fetch the page list every time the user opens the
     dropdown so freshly-created pages show up without a hard reload. The
     hook's module-level cache is shared with PagePreviewPanel/WidgetPreviewPanel,
     so calling refresh here updates `pages` for the parent on the next render. */
  const { refresh: refreshSitePages } = useSitePages();

  React.useEffect(() => {
    if (open) {
      setQuery('');
      /* Open on the tab that matches what's CURRENTLY being previewed:
         component (`widget:<id>`) → Components; an id that matches a known
         blog post → Blog Posts; otherwise Pages. Previously it always reset
         to Pages, so opening the dropdown while viewing a component (or now a
         post) forced the user to switch tabs manually every time. */
      setTab(
        activePageId?.startsWith('widget:')
          ? 'components'
          : (postsRef.current ?? []).some((p) => p.id === activePageId)
            ? 'posts'
            : 'pages',
      );
      requestAnimationFrame(() => inputRef.current?.focus());
      void refreshSitePages();
    }
  }, [open, refreshSitePages, activePageId]);

  /* Hovered page row drives the right-pane preview — falls back to the
     selected page when nothing is hovered. `id` is the full page URL (set
     by PagePreviewPanel/WidgetPreviewPanel via SitePage.url), so we can
     pipe it straight into an iframe src below. */
  const [hoveredId, setHoveredId] = React.useState<string | null>(null);
  React.useEffect(() => { if (!open) setHoveredId(null); }, [open]);

  /* Components tab — reusable block HTML cache. Keyed by full row id
     (`block:<wpId>`); value is the rendered HTML from
     /wp-json/wp/v2/blocks/<id>?_fields=content. Populated lazily on
     hover (see the fetch effect below). The isolation effect injects
     this HTML into the home iframe's body to render the block with the
     theme's CSS active, then collapses everything else around it. */
  const [blockHtml, setBlockHtml] = React.useState<Record<string, string>>({});

  /* The thumbnail container is flex-sized so its actual width depends on
     the dropdown's rendered width. Track it so we can scale a fixed-size
     virtual iframe (1600×900, desktop-ish) to fill the container exactly.
     Without this the iframe overflows or under-fills the gray box. */
  const thumbWrapRef = React.useRef<HTMLDivElement>(null);
  const [thumbWidth, setThumbWidth] = React.useState(0);
  React.useEffect(() => {
    if (!open) return;
    const el = thumbWrapRef.current;
    if (!el) return;
    const ro = new ResizeObserver(([entry]) => setThumbWidth(entry.contentRect.width));
    ro.observe(el);
    return () => ro.disconnect();
  }, [open]);
  /* Virtual rendering width of the preview iframe. 1600 was too wide —
     content scaled down so far that text became unreadable strips at
     typical 280–330px right-pane sizes (effective scale ~0.18). 1200 is
     closer to a real desktop content width; the extra scale makes the
     rendered region (header / footer / block) read as a sensible
     thumbnail of the live site rather than a thin band. The 169:300
     aspect ratio is preserved → iframe height = 1200 × 169/300 = 676. */
  const VIRTUAL_W = 1200;
  const thumbScale = thumbWidth > 0 ? thumbWidth / VIRTUAL_W : 0;

  /* Responsive layout — observe the dropdown card itself (via rootRef,
     which is the same element). Below ~560px wide the two-column body
     squeezes the right preview pane to the point of uselessness, so we
     collapse to a single-column "list only" mode and let the list claim
     the full width. The breakpoint matches where the Figma 474:332 ratio
     stops being legible (left list under ~330px wraps awkwardly).
     The card height is clamped via CSS `min()` + `100dvh` (no JS) so
     short viewports don't get the card extending past the bottom edge. */
  const [cardWidth, setCardWidth] = React.useState(0);
  React.useEffect(() => {
    if (!open) return;
    const el = rootRef.current;
    if (!el) return;
    const ro = new ResizeObserver(([entry]) => setCardWidth(entry.contentRect.width));
    ro.observe(el);
    return () => ro.disconnect();
  }, [open]);
  const compact = cardWidth > 0 && cardWidth < 560;

  /* Dynamic card height — when the dropdown stretches wide (right panel
     dragged left), the right pane (`flex: '332 1 0'`) grows wider and the
     thumbnail wrapper (`aspectRatio: 300 / 169`) grows TALLER in
     proportion. Without growing the card, the thumb overflows the fixed
     337px body and clips the bottom of the preview, the Published / Draft
     badge below it, and the Tip footer. We mirror the flex math here to
     compute the minimum card height that lets everything fit:
       thumb inner width = right_pane_width − 32 (16px L/R padding)
       thumb height       = inner × 169 / 300
       right-pane content = 16 + thumb_h + 7 + 20 + 16 + 40
                          (pad-top + thumb + gap + Published + pad-bot + Tip)
       card body needed   = right-pane content
       card height needed = 32 (header) + body
     In `compact` mode the right pane is hidden, so there's nothing to
     grow for — fall back to the Figma 337 baseline. */
  const computedCardHeight = React.useMemo(() => {
    const BASELINE = 337;
    if (compact || cardWidth <= 0) return BASELINE;
    const rightPaneWidth = cardWidth * (332 / (474 + 332));
    const thumbInnerWidth = Math.max(0, rightPaneWidth - 32);
    const thumbHeight = thumbInnerWidth * (169 / 300);
    const required = 32 + (16 + thumbHeight + 7 + 20 + 16 + 40);
    return Math.max(BASELINE, Math.ceil(required));
  }, [cardWidth, compact]);

  /* Globals (block-theme template parts: header, footer, sidebar, …) and
     Components (synced reusable blocks). Fetched on dropdown open from the
     core REST API; cached for the lifetime of the open state. Both lists
     are mapped to the shared PreviewPage shape so the row renderer below
     stays single-pass.

     Globals use a non-URL id (`tpl:<slug>`) since template parts don't
     have a public render URL — this naturally trips the http(s) regex
     guard above and keeps them out of the iframe-preview path. Same for
     components (`block:<id>`). */
  const [globals, setGlobals] = React.useState<PreviewPage[]>([]);
  const [components, setComponents] = React.useState<PreviewPage[]>([]);
  /* Map of `theme//slug` → unix mtime, fetched from the EWB plugin's
     /template-part-mtimes endpoint. WP's REST controller leaves
     `modified` empty for theme-shipped template parts (they live on
     disk, not in the DB), so we read the file mtime server-side and
     merge it into the row label below. Empty until the dropdown opens. */
  const [tplMtimes, setTplMtimes] = React.useState<Record<string, number>>({});
  /* Per-list "have we already fetched this session" flag. Without it,
     every dropdown open re-hits /template-parts and /blocks even though
     the data hasn't changed — wasteful and noticeable on slow shared
     hosts. We don't gate on `globals.length > 0` because an empty list
     is also a valid loaded state (theme has no template parts). The
     flags are reset only when the dropdown is force-closed via prop
     change, so the data persists across open/close cycles within a
     session. */
  const globalsLoadedRef = React.useRef(false);
  const componentsLoadedRef = React.useRef(false);
  React.useEffect(() => {
    if (!open) return;
    const needGlobals = !globalsLoadedRef.current;
    const needComponents = !componentsLoadedRef.current;
    if (!needGlobals && !needComponents) return;
    const cfg = window.wposConfig ?? window.wpchatNext;
    const restRoot = cfg?.restUrl?.replace(/\/wp-json\/.*$/, '/wp-json');
    if (!restRoot) return;
    const headers: HeadersInit = { 'X-WP-Nonce': cfg?.nonce || '' };

    let cancelled = false;
    if (needGlobals) (async () => {
      try {
        /* Parallel-fetch the file-mtime map. Theme-shipped parts have
           no DB modified time; this endpoint reads filemtime() so the
           hover label can show "39m ago"-style relative time the same
           way Pages do. Failure here is non-fatal — globals still
           render, just without time labels for theme-shipped parts. */
        fetch(`${restRoot}/${REST_NS_EWB_V1}/template-part-mtimes`, {
          headers, credentials: 'same-origin',
        })
          .then((r) => (r.ok ? r.json() : null))
          .then((data: Record<string, number> | null) => {
            if (!cancelled && data && typeof data === 'object') setTplMtimes(data);
          })
          .catch(() => { /* endpoint unavailable — empty map is fine */ });
      } catch { /* ignore */ }

      try {
        /* Request both `modified_gmt` (UTC, parsed reliably) and
           `modified` (site-local, fallback) — older WP versions skipped
           `modified_gmt` from the templates schema, but recent ones
           expose it for user-modified parts and we get accurate
           "39m ago" labels without the timezone drift the local field
           would introduce. Theme-shipped parts may still leave both
           empty; that's fine, the row just shows no time (matching the
           Pages-tab behavior). */
        const res = await fetch(
          `${restRoot}/wp/v2/template-parts?per_page=100&_fields=id,slug,title,area,modified_gmt,modified,source,theme`,
          { headers, credentials: 'same-origin' }
        );
        if (!res.ok) return;
        const raw: Array<{ id: string | number; slug?: string; title?: { rendered?: string }; area?: string; modified_gmt?: string; modified?: string; source?: string; theme?: string }> = await res.json();
        if (cancelled) return;
        /* Each template part has its own title (e.g. "Footer Newsletter",
           "Header with large title"). Earlier we collapsed the list by
           `area`, which produced 4× "Header" / 4× "Footer" rows — visually
           identical and indistinguishable to the user. Use the real title
           and dedupe the React key by the WP-provided composite id (e.g.
           `twentytwentyfive//footer`), which is globally unique even when
           a theme and a plugin both ship a `footer` slug. */
        const stripTags = (s: string) => s.replace(/<[^>]+>/g, '').trim();
        const mapped = raw.map((r) => {
          const title = stripTags(r.title?.rendered || r.slug || String(r.id)) || translate('preview.dropdown.templatePart', { id: r.id });
          return {
            wpId: String(r.id),
            slug: r.slug,
            title,
            source: r.source,
            theme: r.theme,
            modifiedGmt: r.modified_gmt,
            modified: r.modified,
            area: r.area,
          };
        });
        /* When two distinct template parts still share a display title
           (theme's "Footer" + plugin's "Footer"), suffix the source so the
           user can tell them apart. Plain titles stay clean. */
        const titleCounts = mapped.reduce<Record<string, number>>((acc, m) => {
          acc[m.title] = (acc[m.title] ?? 0) + 1;
          return acc;
        }, {});
        setGlobals(mapped.map((m) => {
          /* Prefer `modified_gmt` (UTC, unambiguous) when WP exposes it
             on the templates schema; fall back to site-local `modified`
             for older WP versions. Theme-shipped parts that have neither
             show no time on hover — same behavior as Pages, no visible
             text label like "Footer" / "Header" gets injected. */
          const time =
            (m.modifiedGmt ? relativeTimeFromWp(m.modifiedGmt, true) : undefined) ||
            (m.modified ? relativeTimeFromWp(m.modified, false) : undefined);
          return {
            id: `tpl:${m.wpId}`,
            title: titleCounts[m.title] > 1 && m.source
              ? `${m.title} (${m.source})`
              : m.title,
            lastModified: time,
            published: true,
            area: m.area,
            templateSlug: m.slug,
          };
        }));
        // Mark loaded only on a successful response so transient errors
        // (network blip, 5xx) get retried on the next open instead of
        // sticking the user with an empty list forever.
        globalsLoadedRef.current = true;
      } catch { /* endpoint missing on classic themes — silently empty */ }
    })();

    if (needComponents) (async () => {
      try {
        /* Drop the `status=publish,private` filter — the REST schema rejects
           `private` for any user lacking `read_private_posts` and returns
           `Status is forbidden` (HTTP 400), which empties the list for most
           non-super-admin sessions. Default `status=publish` is sufficient. */
        const res = await fetch(
          `${restRoot}/wp/v2/blocks?per_page=100&_fields=id,title,modified_gmt`,
          { headers, credentials: 'same-origin' }
        );
        if (!res.ok) return;
        const raw: Array<{ id: number; title?: { rendered?: string }; modified_gmt?: string }> = await res.json();
        if (cancelled) return;
        /* Dedupe by REST id — WP guarantees uniqueness, but we belt-and-
           suspender it here so a misbehaving cache or duplicate response
           can't render the same block twice in the picker. */
        const seen = new Set<number>();
        setComponents(raw.filter((r) => {
          if (seen.has(r.id)) return false;
          seen.add(r.id);
          return true;
        }).map((r) => ({
          id: `block:${r.id}`,
          title: (r.title?.rendered || translate('preview.dropdown.block', { id: r.id })).replace(/<[^>]+>/g, '').trim() || translate('preview.dropdown.block', { id: r.id }),
          lastModified: r.modified_gmt ? relativeTimeFromWp(r.modified_gmt, true) : undefined,
          published: true,
        })));
        componentsLoadedRef.current = true;
      } catch { /* no reusable blocks */ }
    })();

    return () => { cancelled = true; };
  }, [open]);

  /* Merge the file-mtime map into the globals list: any row that didn't
     get a `lastModified` from the WP REST `modified` field gets one
     synthesized from filemtime via the EWB endpoint. Result is the list
     used by the picker (search/render). Pages and components are not
     remixed here — they have their own mtime sources or none. */
  const globalsWithTime = React.useMemo<PreviewPage[]>(() => {
    if (!Object.keys(tplMtimes).length) return globals;
    return globals.map((g) => {
      if (g.lastModified) return g;
      // Strip the `tpl:` prefix to recover the WP id (`theme//slug`).
      const wpId = g.id.startsWith('tpl:') ? g.id.slice(4) : g.id;
      const mtime = tplMtimes[wpId];
      if (!mtime) return g;
      // Reuse relativeTimeFromWp by formatting unix-mtime as ISO without
      // the trailing Z; the helper appends Z when isGmt=true and parses
      // it as UTC, which is exactly what filemtime returns.
      const iso = new Date(mtime * 1000).toISOString().replace('Z', '');
      const time = relativeTimeFromWp(iso, true);
      return time ? { ...g, lastModified: time } : g;
    });
  }, [globals, tplMtimes]);

  /* Site home URL — used as the iframe src for Globals/Components rows so
     the right-pane preview matches the Pages preview style (real frontend
     iframe, scaled down). Computing once is fine; the WP runtime config
     never changes within a session. */
  const homeUrl = React.useMemo(() => {
    const cfg = window.wposConfig ?? window.wpchatNext;
    return (cfg?.siteUrl || '').replace(/\/$/, '');
  }, []);

  /* admin-ajax base for the per-widget preview render — same endpoint the
     WidgetPreviewPanel uses (`ewb_chat_widget_preview`), so a Components row
     in this dropdown renders the exact widget the rest of the app shows. */
  const ajaxUrl = React.useMemo(() => {
    const cfg = window.wposConfig ?? window.wpchatNext;
    return (cfg?.siteUrl || '').replace(/\/$/, '') + '/wp-admin/admin-ajax.php';
  }, []);
  const widgetPreviewUrl = React.useCallback(
    (wid: string) => `${ajaxUrl}?action=ewb_chat_widget_preview&widget_id=${wid}`,
    [ajaxUrl],
  );

  /* Components tab data = the EWB widget registry (same source as the Site
     Tree's Components tab), so the two stay consistent. Each row id is
     `widget:<id>`; the preview resolves to the widget render endpoint above
     rather than the old template-part / reusable-block isolation path. */
  const { widgets: siteWidgets } = useSiteWidgets();
  const widgetComponents = React.useMemo<PreviewPage[]>(
    () => siteWidgets.map((w) => ({
      id: `widget:${w.id}`,
      title: w.title || t('preview.dropdown.untitled'),
      lastModified: w.modified
        ? relativeTimeFromWp(new Date(w.modified).toISOString().replace('Z', ''), true)
        : undefined,
      published: true,
    })),
    [siteWidgets, t],
  );

  /* Source list for the current tab — Pages and Blog Posts come from props
     (parent owns them); Components is the EWB widget registry
     (widgetComponents above). */
  const postsList = posts ?? [];
  const sourceList =
    tab === 'pages' ? pages : tab === 'posts' ? postsList : widgetComponents;
  const filtered = sourceList.filter((p) => p.title.toLowerCase().includes(query.toLowerCase()));
  /* Default selection (placeholder + preview fallback) tracks the active tab
     AND honors the parent-controlled `activePageId` on every tab — so opening
     the dropdown while previewing a specific component (e.g. "Lumio-footer")
     or blog post highlights/previews THAT item instead of snapping to the
     first row. Falls back to the first item when the active id isn't in the
     current tab. */
  const selected =
    tab === 'pages'
      ? (pages.find((p) => p.id === activePageId) ?? filtered[0] ?? pages[0])
      : tab === 'posts'
        ? (postsList.find((p) => p.id === activePageId) ?? filtered[0] ?? postsList[0])
        : (widgetComponents.find((p) => p.id === activePageId) ?? filtered[0] ?? sourceList[0]);
  /* Hovered row drives the right-pane preview — only resolve against the
     active tab's list; hoveredId is reset on tab switch so cross-tab
     fallback (which previously could resolve a hovered page id while on
     Globals) is no longer needed. */
  const previewPage = (hoveredId && sourceList.find((p) => p.id === hoveredId)) || selected;
  /* Resolve the iframe src for the current preview target:
       - Pages: their `id` is the full page URL → use it directly.
       - Globals / Components: no public URL, so fall back to the site's
         home page. This gives the user a real "live page" iframe (same
         shape as the Pages preview) without the double-wrapping bug from
         block-renderer/core/template-part rendering header/footer twice. */
  const previewUrl = previewPage
    ? (previewPage.id.startsWith('widget:')
        ? widgetPreviewUrl(previewPage.id.slice('widget:'.length))
        : /^https?:\/\//i.test(previewPage.id)
          ? previewPage.id
          : (homeUrl || null))
    : null;

  /* Fetch the rendered HTML for the hovered reusable block (if not
     cached). Runs on every hover change; the cache short-circuits after
     the first fetch per block. We don't prefetch all blocks on dropdown
     open because the list can be long and this endpoint can be slow on
     sites with heavy block plugins. */
  React.useEffect(() => {
    if (!open || !previewPage) return;
    const id = previewPage.id;
    if (!id.startsWith('block:')) return;
    if (blockHtml[id] !== undefined) return;
    const cfg = window.wposConfig ?? window.wpchatNext;
    const restRoot = cfg?.restUrl?.replace(/\/wp-json\/.*$/, '/wp-json');
    if (!restRoot) return;
    const wpId = id.slice('block:'.length);
    const headers: HeadersInit = { 'X-WP-Nonce': cfg?.nonce || '' };
    let cancelled = false;
    (async () => {
      try {
        const res = await fetch(
          `${restRoot}/wp/v2/blocks/${wpId}?_fields=content`,
          { headers, credentials: 'same-origin' }
        );
        if (!res.ok) {
          if (!cancelled) setBlockHtml((prev) => ({ ...prev, [id]: '' }));
          return;
        }
        const data: { content?: { rendered?: string } } = await res.json();
        if (cancelled) return;
        setBlockHtml((prev) => ({ ...prev, [id]: data.content?.rendered ?? '' }));
      } catch {
        if (!cancelled) setBlockHtml((prev) => ({ ...prev, [id]: '' }));
      }
    })();
    return () => { cancelled = true; };
  }, [open, previewPage, blockHtml]);

  /* Preloaded iframe pool. We mount one iframe per page (capped) the first
     time the dropdown opens, hidden behind the active one. By the time the
     user hovers a row, that page's iframe is already loaded — swap is
     instant. Cap at 3 (home + the two most recent pages): it was 12, and
     twelve full WordPress page renders fired at once saturated the host —
     on local Docker every request, including the page actually being
     previewed, queued for 6–14s behind them. Pages beyond the
     cap fall back to the on-demand single-iframe path used in the inactive
     branch below. We grow `preloadedUrls` monotonically (never shrink it
     after open) so loaded iframes stay in the DOM and don't reload when
     filtering changes the visible list. */
  const [preloadedUrls, setPreloadedUrls] = React.useState<string[]>([]);
  const PRELOAD_CAP = 3;
  React.useEffect(() => {
    if (!open) return;
    setPreloadedUrls((prev) => {
      const next = [...prev];
      /* Seed the home page first so the Globals/Components hover preview
         (which uses homeUrl as its src) is already warm by the time the
         user moves their cursor onto a tpl: / block: row. */
      if (homeUrl && !next.includes(homeUrl)) next.push(homeUrl);
      for (const p of pages) {
        if (next.length >= PRELOAD_CAP) break;
        if (!/^https?:\/\//i.test(p.id)) continue;
        if (!next.includes(p.id)) next.push(p.id);
      }
      return next.length === prev.length ? prev : next;
    });
  }, [open, pages, homeUrl]);
  /* Reset the pool when the dropdown closes so reopening with a different
     site (rare, but possible after WP option changes) doesn't show stale
     iframes from a previous host. */
  React.useEffect(() => { if (!open) setPreloadedUrls([]); }, [open]);

  /* Track which iframe URLs have fired their `load` event so the spinner
     overlay below knows when content is ready. Stored as a Set in state
     so any iframe can flip the bit and React rerenders the overlay.
     Cleared when the dropdown closes (alongside the preload pool). */
  const [loadedUrls, setLoadedUrls] = React.useState<Set<string>>(new Set());
  React.useEffect(() => { if (!open) setLoadedUrls(new Set()); }, [open]);
  const markLoaded = React.useCallback((url: string) => {
    setLoadedUrls((prev) => {
      if (prev.has(url)) return prev;
      const next = new Set(prev);
      next.add(url);
      return next;
    });
  }, []);

  /* The right-pane preview is "loading" when:
     - Pages: the target page URL hasn't fired onLoad yet.
     - Globals: the home iframe (which we isolate inside) hasn't loaded.
     - Components: home iframe not loaded OR the block's rendered HTML
       fetch hasn't returned yet (`blockHtml[id]` still undefined). */
  const isTplRow = !!previewPage && previewPage.id.startsWith('tpl:');
  const isBlockRow = !!previewPage && previewPage.id.startsWith('block:');
  const isWidgetRow = !!previewPage && previewPage.id.startsWith('widget:');
  const isPageRow = !!previewPage && /^https?:\/\//i.test(previewPage.id);
  const homeReady = !homeUrl || loadedUrls.has(homeUrl);
  const pageReady = !previewUrl || loadedUrls.has(previewUrl);
  const blockReady = !isBlockRow || (previewPage ? blockHtml[previewPage.id] !== undefined : true);
  const isLoading =
    /* Widget rows render their own admin-ajax iframe (like pages) — show the
       loader until that iframe's URL fires onLoad. */
    ((isPageRow || isWidgetRow) && !pageReady) ||
    ((isTplRow || isBlockRow) && (!homeReady || !blockReady));

  /* Globals + Components hover behavior: when the user hovers a template
     part or reusable-block row, the right-pane iframe shows ONLY that
     region. For Globals we locate the existing element (header / footer /
     .wp-block-template-part[data-slug]) on the home page. For Components
     we inject the fetched block HTML into a host div appended to <body>
     and isolate to that — this gets the theme's CSS for free without a
     separate srcDoc + stylesheet wiring. We walk the ancestor chain of
     the matched element and hide every sibling not on the chain, then
     scroll to top. On re-hover we restore previously-hidden elements via
     the `data-wpc-prev-display` stash, so toggling tabs doesn't leave
     the page broken. Same-origin only — silently no-ops cross-origin. */
  React.useEffect(() => {
    if (!open) return;
    const wrap = thumbWrapRef.current;
    if (!wrap) return;
    const isTpl = !!previewPage && previewPage.id.startsWith('tpl:');
    const isBlock = !!previewPage && previewPage.id.startsWith('block:');

    const iframes = Array.from(wrap.querySelectorAll('iframe'));
    const visible = iframes.find((f) => f.style.visibility !== 'hidden') ?? iframes[0];
    if (!visible) return;

    const apply = () => {
      try {
        const doc = visible.contentDocument;
        const win = visible.contentWindow;
        if (!doc || !win) return;

        // Restore anything we previously hid before re-isolating.
        doc.querySelectorAll<HTMLElement>('[data-wpc-isolate-hidden]').forEach((el) => {
          el.style.display = el.dataset.wpcPrevDisplay ?? '';
          delete el.dataset.wpcPrevDisplay;
          el.removeAttribute('data-wpc-isolate-hidden');
        });

        // Restore body styles (centering / dark bg) we may have applied
        // for an earlier isolated render. Stashed JSON is the body's own
        // inline-style values prior to our overrides; absent values
        // restore to empty (which falls back to the stylesheet cascade).
        const stash = doc.body.dataset.wpcOrigStyles;
        if (stash) {
          try {
            const orig = JSON.parse(stash) as Record<string, string>;
            for (const k of Object.keys(orig)) {
              (doc.body.style as unknown as Record<string, string>)[k] = orig[k];
            }
          } catch { /* malformed stash — ignore */ }
          delete doc.body.dataset.wpcOrigStyles;
        }

        // Restore any per-target background overrides we applied so the
        // chain root keeps the theme's surface color (and its text stays
        // readable) instead of inheriting our dark body bg.
        doc.querySelectorAll<HTMLElement>('[data-wpc-bg-applied]').forEach((el) => {
          el.style.backgroundColor = el.dataset.wpcOrigBg ?? '';
          delete el.dataset.wpcOrigBg;
          el.removeAttribute('data-wpc-bg-applied');
        });

        if ((!isTpl && !isBlock) || !previewPage) {
          // Pages tab → leave page intact, reset scroll. Also remove any
          // leftover injected block-host so the home page doesn't render
          // the last-hovered component when we tab back.
          doc.querySelectorAll('[data-wpc-block-host]').forEach((n) => n.remove());
          win.scrollTo({ top: 0 });
          return;
        }

        let target: HTMLElement | null = null;
        if (isTpl) {
          const area = previewPage.area;
          if (area === 'header') target = doc.querySelector('header');
          else if (area === 'footer') target = doc.querySelector('footer');
          if (!target && previewPage.templateSlug) {
            target = doc.querySelector<HTMLElement>(
              `.wp-block-template-part[data-slug="${previewPage.templateSlug}"]`
            );
          }
        } else if (isBlock) {
          const html = blockHtml[previewPage.id];
          // HTML still fetching — wait. Don't render a stale block-host.
          if (html === undefined) return;
          // Reuse a single host div across hovers; just swap innerHTML so
          // we don't churn the DOM (and incur a re-parse) for every
          // mouseenter on a different component.
          let host = doc.querySelector<HTMLElement>('[data-wpc-block-host]');
          if (!host) {
            host = doc.createElement('div');
            host.setAttribute('data-wpc-block-host', '');
            // Padding keeps the rendered block off the iframe edges; the
            // theme's body styles still drive typography/colors.
            host.style.padding = '24px';
            doc.body.appendChild(host);
          }
          host.innerHTML = html || '<!-- empty block -->';
          target = host;
        }
        if (!target) return; // couldn't locate — leave page intact.

        // Build the ancestor chain (target → … → <body>). Then for every
        // node on the chain, hide its siblings that aren't also on the
        // chain. This collapses the rendered page down to just the column
        // containing the target, preserving the theme's wrapper styles.
        const chain = new Set<Element>();
        let node: Element | null = target;
        while (node) { chain.add(node); node = node.parentElement; }

        chain.forEach((el) => {
          const parent = el.parentElement;
          if (!parent) return;
          Array.from(parent.children).forEach((sib) => {
            if (chain.has(sib)) return;
            const h = sib as HTMLElement;
            if (h.hasAttribute('data-wpc-isolate-hidden')) return;
            h.dataset.wpcPrevDisplay = h.style.display;
            h.style.display = 'none';
            h.setAttribute('data-wpc-isolate-hidden', '');
          });
        });

        // Capture the theme's natural body background BEFORE we override
        // it. We stash on a dataset key (one shot per iframe load) so
        // subsequent hovers reuse the same value. Transparent / unset →
        // assume white, since most public-facing themes render dark text
        // on a white canvas. We re-apply this color to the visible chain
        // root below so its text remains readable instead of disappearing
        // against our dark surround.
        if (!doc.body.dataset.wpcOrigBgComputed) {
          const cb = win.getComputedStyle(doc.body).backgroundColor;
          const isTransparent = !cb || cb === 'rgba(0, 0, 0, 0)' || cb === 'transparent';
          doc.body.dataset.wpcOrigBgComputed = isTransparent ? '#ffffff' : cb;
        }
        const themeBg = doc.body.dataset.wpcOrigBgComputed!;

        // Center the isolated region inside the iframe's visible area.
        // We stash the body's inline-style values first so the restore
        // path on the next hover/tab-switch can roll them back exactly.
        // `min-height: 100vh` makes the body fill the iframe element
        // (1600 × 901 virtual px); flex centers the single visible chain
        // root inside that. `background: THUMB_BG` matches the dropdown
        // card so the surrounding area reads as part of the card, not as
        // an empty white pane. `margin: 0` defeats theme defaults that
        // would offset the centered child from the top.
        if (!doc.body.dataset.wpcOrigStyles) {
          doc.body.dataset.wpcOrigStyles = JSON.stringify({
            display: doc.body.style.display,
            flexDirection: doc.body.style.flexDirection,
            alignItems: doc.body.style.alignItems,
            justifyContent: doc.body.style.justifyContent,
            minHeight: doc.body.style.minHeight,
            margin: doc.body.style.margin,
            padding: doc.body.style.padding,
            boxSizing: doc.body.style.boxSizing,
            backgroundColor: doc.body.style.backgroundColor,
          });
        }
        // Column direction: cross axis is horizontal, default
        // align-items: stretch makes the chain root span the body's
        // content width (1280px after padding) instead of shrinking to
        // its content width — which is what `display: flex` with row
        // direction was doing, collapsing headers/footers into a narrow
        // band. justify-content: center keeps vertical centering on the
        // main axis (now vertical).
        doc.body.style.display = 'flex';
        doc.body.style.flexDirection = 'column';
        doc.body.style.alignItems = 'stretch';
        doc.body.style.justifyContent = 'center';
        doc.body.style.minHeight = '100vh';
        doc.body.style.margin = '0';
        // No body padding — the smaller VIRTUAL_W (1200px) already
        // gives the rendered region a sensible width relative to the
        // preview pane, so headers/footers fill the iframe edge-to-edge
        // exactly the way they do on the live site. Vertical centering
        // is handled by the column flex `justify-content: center` above.
        doc.body.style.padding = '0';
        doc.body.style.boxSizing = 'border-box';
        doc.body.style.backgroundColor = THUMB_BG;

        // Give the visible chain root its theme bg back so its text
        // contrasts the same way it does on the live page. Stashed inline
        // bg restores cleanly on the next hover/tab-switch via the
        // `data-wpc-bg-applied` cleanup pass at the top of apply().
        if (!target.hasAttribute('data-wpc-bg-applied')) {
          target.dataset.wpcOrigBg = target.style.backgroundColor;
          target.setAttribute('data-wpc-bg-applied', '');
        }
        target.style.backgroundColor = themeBg;

        win.scrollTo({ top: 0 });
      } catch {
        /* Cross-origin — nothing we can do. */
      }
    };

    // Run once now (iframe is preloaded on dropdown open) and again on
    // each load so a fresh navigation re-applies the isolation.
    apply();
    visible.addEventListener('load', apply);
    return () => visible.removeEventListener('load', apply);
  }, [open, previewPage, previewUrl, blockHtml]);

  /* Strip the WP admin bar inside each preview iframe — same-origin so
     we can reach into contentDocument and inject a stylesheet. WP's
     admin-bar CSS pushes <html> down by 32px (46 on mobile); we zero
     that out too so the page renders flush against the top of the
     scaled-down thumbnail. Wrapped in try/catch in case a page somehow
     ends up cross-origin (redirect to external login, etc.). */
  const stripAdminBar = React.useCallback((e: React.SyntheticEvent<HTMLIFrameElement>) => {
    try {
      const doc = e.currentTarget.contentDocument;
      if (!doc) return;
      const style = doc.createElement('style');
      style.setAttribute('data-wpc-preview', '');
      style.textContent =
        '#wpadminbar{display:none!important}' +
        'html{margin-top:0!important}' +
        'body.admin-bar{padding-top:0!important}' +
        '@media screen and (max-width:782px){html{margin-top:0!important}}';
      doc.head.appendChild(style);
    } catch {
      /* Cross-origin — nothing we can do from JS. */
    }
  }, []);

  /* Full-viewport scrim — Figma node 4899:963, rgba(0,0,0,0.38).
     Rendered as a sibling of the card (no portal) so they share a stacking
     context — that's what lets the card (z-60) sit visibly *above* the
     scrim (z-55). Portaling to <body> moves the scrim into a higher
     stacking context than the card's parent and pushes it on top.
     `position: fixed` still escapes the parent visually, so it dims the
     entire viewport. useDismiss already closes on mousedown outside
     rootRef, which covers scrim clicks. */
  return (
    <>
      <div
        aria-hidden
        style={{
          position: 'fixed',
          inset: 0,
          backgroundColor: 'rgba(0, 0, 0, 0.38)',
          zIndex: 55,
          opacity: open ? 1 : 0,
          transition: open
            ? 'opacity 220ms cubic-bezier(.2,.8,.2,1)'
            : 'opacity 160ms ease',
          pointerEvents: open ? 'auto' : 'none',
        }}
      />
      <div
        ref={rootRef}
        role="dialog"
        aria-label={t('preview.dropdown.ariaLabel')}
        aria-hidden={!open}
        style={{
          position: 'absolute',
          // Match Figma card position: x:12 / y:9 within the 50px header.
          // Extends ~287px below the header when open (337px total height).
          top: 9,
          left: 12,
          right: 12,
          zIndex: 60,
          backgroundColor: CARD_BG,
          // Border only paints when open — keeps the closed state invisible.
          border: open ? `1px solid ${BORDER}` : '1px solid transparent',
          borderRadius: 6,
          boxShadow: 'none',
          overflow: 'hidden',
          display: 'flex',
          flexDirection: 'column',
          /* Responsive height — Figma baseline is 337px; `computedCardHeight`
             grows it when the right pane is wide enough that the 16:9
             thumbnail would otherwise clip the Published badge + Tip footer.
             Clamped to dynamic viewport height so a short window doesn't
             push the card past the bottom edge. `100dvh` (not `100vh`)
             accounts for mobile chrome that hides on scroll. */
          height: open ? `min(${computedCardHeight}px, calc(100dvh - 80px))` : 32,
          maxHeight: open ? `min(${computedCardHeight}px, calc(100dvh - 80px))` : 32,
          opacity: open ? 1 : 0,
          transform: open ? 'translateY(0) scale(1)' : 'translateY(-2px) scale(0.985)',
          transformOrigin: 'top',
          transition: open
            ? 'height 320ms cubic-bezier(.2,.8,.2,1), ' +
            'max-height 320ms cubic-bezier(.2,.8,.2,1), ' +
            'opacity 180ms ease 40ms, ' +
            'transform 280ms cubic-bezier(.2,.8,.2,1), ' +
            'border-color 200ms ease'
            : 'height 220ms cubic-bezier(.4,0,.2,1), ' +
            'max-height 220ms cubic-bezier(.4,0,.2,1), ' +
            'opacity 140ms ease, ' +
            'transform 220ms cubic-bezier(.4,0,.2,1), ' +
            'border-color 160ms ease',
          pointerEvents: open ? 'auto' : 'none',
          fontFamily: 'Geist, Inter Tight, ui-sans-serif, system-ui',
        }}
      >
        {/* Search row — overlays / replaces the pill. */}
        <div
          style={{
            height: 32,
            display: 'flex',
            alignItems: 'center',
            gap: 6,
            padding: '0 9px',
            flexShrink: 0,
            borderBottom: `1px solid ${BORDER}`,
          }}
        >
          <span style={{ display: 'inline-flex', flexShrink: 0, color: TEXT_INACTIVE }}>
            <IconSearch />
          </span>
          <input
            ref={inputRef}
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            placeholder={selected?.title || t('common.search')}
            className="preview-url-dropdown-input"
            style={{
              flex: 1,
              minWidth: 0,
              background: 'transparent',
              border: 'none',
              outline: 'none',
              color: TEXT_PRIMARY,
              fontFamily: 'inherit',
              fontWeight: 500,
              fontSize: 13,
              lineHeight: '16px',
              padding: 0,
            }}
          />
          <button
            type="button"
            data-styled
            onClick={onClose}
            aria-label={t('preview.dropdown.close')}
            style={{
              display: 'inline-flex',
              alignItems: 'center',
              justifyContent: 'center',
              width: 18,
              height: 18,
              background: 'transparent',
              border: 'none',
              padding: 0,
              cursor: 'pointer',
              // Figma spec uses the primary text color (G1-DM var(--text-body))
              // for the close-chevron, not the placeholder inactive grey.
              // The chevron is an actionable affordance — same brightness
              // as input text, so it reads as a button rather than a
              // disabled icon.
              color: TEXT_PRIMARY,
              flexShrink: 0,
            }}
          >
            <IconChevronUp />
          </button>
        </div>

        {/* Body — left list + right preview, full height of remaining card.
          Columns scale proportionally to match the Figma 474:332 ratio
          regardless of card width (header may be narrower than 806). On
          narrow viewports (`compact`) the right preview pane is dropped
          and the list takes the full width — keeps the picker usable on
          tablet/mobile where the right panel is squeezed. */}
        <div style={{ flex: 1, display: 'flex', minHeight: 0 }}>
          {/* Left section: tabs (32px) + scrollable list */}
          <div
            style={{
              flex: compact ? '1 1 0' : '474 1 0',
              display: 'flex',
              flexDirection: 'column',
              borderInlineEnd: compact ? 'none' : `1px solid ${BORDER}`,
              minWidth: 0,
            }}
          >
            {/* Tabs strip — 32px tall, 1px bottom border (Figma B7-DM var(--surface-hover))
              acts as the divider between tabs and the page list below. */}
            <div
              style={{
                height: 32,
                display: 'flex',
                alignItems: 'center',
                gap: 18,
                paddingInlineStart: 18,
                flexShrink: 0,
                borderBottom: `1px solid ${BORDER}`,
              }}
            >
              {/* Figma label widths (38/47/78) locked as fixed widths so
                  the rendered x-positions stay at 18/74/139 regardless of
                  which font in the stack actually paints. Without this,
                  Geist falling back to system-ui drifts each label by 1–3px
                  and the gap between tabs reads as uneven. */}
              {(
                [
                  { id: 'pages',      label: t('preview.dropdown.tabPages'),      width: 38 },
                  { id: 'components', label: t('preview.dropdown.tabComponents'), width: 78 },
                  { id: 'posts',      label: t('preview.dropdown.tabPosts'),      width: 38 },
                ] as { id: DropdownTab; label: string; width: number }[]
              ).map(({ id, label, width }) => {
                const active = tab === id;
                return (
                  <button
                    key={id}
                    type="button"
                    data-styled
                    onClick={() => { setTab(id); setQuery(''); setHoveredId(null); }}
                    className={`preview-tab ${active ? 'preview-tab--active' : ''}`}
                    style={{
                      cursor: 'pointer',
                      padding: 0,
                      width,
                      flex: '0 0 auto',
                      textAlign: 'start',
                      fontFamily: 'inherit',
                      fontSize: 13,
                      lineHeight: '16px',
                      fontWeight: 500,
                      transition: 'color 120ms',
                    }}
                  >
                    {label}
                  </button>
                );
              })}
            </div>

            {/* Page list — 9px horizontal padding so 28px row is 457 wide
              within the 474 column (matches Figma active-row layout).
              `preview-page-list` class hides the scrollbar (still scrolls). */}
            <div
              className="preview-page-list"
              style={{
                flex: 1,
                overflowY: 'auto',
                padding: '14px 9px',
                display: 'flex',
                flexDirection: 'column',
                gap: 4,
                minHeight: 0,
                /* Soft fade at the top + bottom edges so rows fade out as they
                   scroll under the tabs strip / past the bottom, instead of a
                   hard cut. Matches the dark dropdown surface. */
                WebkitMaskImage:
                  'linear-gradient(to bottom, transparent 0, #000 18px, #000 calc(100% - 18px), transparent 100%)',
                maskImage:
                  'linear-gradient(to bottom, transparent 0, #000 18px, #000 calc(100% - 18px), transparent 100%)',
              }}
            >
              {filtered.length === 0 && (
                <div style={{ color: TEXT_MUTED, fontSize: 13, padding: '6px 9px' }}>
                  {query
                    ? t('preview.dropdown.noMatches')
                    : tab === 'components'
                      ? t('preview.dropdown.noWidgets')
                      : tab === 'posts'
                        ? t('preview.dropdown.noPosts')
                        : t('preview.dropdown.noPages')}
                </div>
              )}
              {filtered.map((p) => {
                /* Active treatment (bg + right-aligned time) follows the
                   right-pane preview target — i.e. the hovered row when
                   hovering, falling back to the originally-active page.
                   This is what makes the highlight + "39m ago" timestamp
                   travel with the cursor through the list. */
                const isActive = !!previewPage && p.id === previewPage.id;
                const showTime = isActive && !!p.lastModified;
                return (
                  <button
                    key={p.id}
                    type="button"
                    data-styled
                    className="preview-page-row"
                    onClick={(e) => {
                      onSelectPage?.(p.id);
                      /* Blur the row before closing — otherwise the dropdown
                         gets aria-hidden=true while still containing focus,
                         which trips the WAI-ARIA accessibility warning. */
                      e.currentTarget.blur();
                      onClose();
                    }}
                    onMouseEnter={() => setHoveredId(p.id)}
                    onFocus={() => setHoveredId(p.id)}
                    onMouseLeave={() => setHoveredId((prev) => prev === p.id ? null : prev)}
                    data-active={isActive ? 'true' : undefined}
                    style={{
                      display: 'flex',
                      alignItems: 'center',
                      gap: 6,
                      height: 28,
                      padding: '0 9px',
                      borderRadius: 5,
                      cursor: 'pointer',
                      textAlign: 'start',
                      fontFamily: 'inherit',
                      fontSize: 13,
                      lineHeight: '16px',
                      fontWeight: 500,
                      flexShrink: 0,
                      minWidth: 0,
                      transition: 'background-color 120ms, color 120ms',
                    }}
                  >
                    <span style={{ display: 'inline-flex', flexShrink: 0, color: 'currentColor' }}>
                      <IconFile />
                    </span>
                    <span
                      style={{
                        flex: 1,
                        minWidth: 0,
                        whiteSpace: 'nowrap',
                        overflow: 'hidden',
                        textOverflow: 'ellipsis',
                      }}
                    >
                      {p.title}
                    </span>
                    {/* Inline Published / Draft chip — only in compact
                        mode, where the right-side preview pane (which
                        normally hosts this badge) is hidden. Keeps the
                        publication status visible at every drag width. */}
                    {compact && p.published !== undefined && (
                      <span
                        style={{
                          color: p.published ? PUBLISHED : DRAFT,
                          fontSize: 11,
                          lineHeight: '16px',
                          fontWeight: 500,
                          flexShrink: 0,
                        }}
                      >
                        {p.published ? t('preview.dropdown.published') : t('preview.dropdown.draft')}
                      </span>
                    )}
                    {showTime && (
                      <span
                        style={{
                          color: TEXT_MUTED,
                          fontSize: 11,
                          lineHeight: '16px',
                          fontWeight: 500,
                          flexShrink: 0,
                        }}
                      >
                        {p.lastModified}
                      </span>
                    )}
                  </button>
                );
              })}
            </div>
          </div>

          {/* Right section: preview card + tip footer. Hidden in `compact`
            mode (card narrower than 560px) so the page list gets the full
            width on small viewports. */}
          {!compact && (
            <div
              style={{
                flex: '332 1 0',
                minWidth: 0,
                display: 'flex',
                flexDirection: 'column',
              }}
            >
              <div
                style={{
                  flex: 1,
                  minHeight: 0,
                  padding: 16,
                  display: 'flex',
                  flexDirection: 'column',
                  gap: 7,
                  /* Clip the thumbnail when the available height is
                     less than its width-driven 300:169 ratio — without
                     this the "Published" badge below could be pushed
                     into the tip footer underneath. */
                  overflow: 'hidden',
                }}
              >
                {/* Live preview thumbnail — scales a real iframe of the page
                down to fit. We virtualize the iframe at 1600×900 and scale
                via transform so the rendered page reflects desktop layout
                rather than a mobile-narrow viewport. The iframe is keyed
                by URL so React swaps it (and triggers a fresh load) when
                hover changes. Browser caches the response, so the second
                hover on the same page is instant. */}
                <div
                  ref={thumbWrapRef}
                  style={{
                    position: 'relative',
                    /* Pixel-perfect Figma 5775:2320 — the right pane is
                       now pinned at 332 wide with 16px padding (= 300
                       inner), so aspectRatio 300:169 lands at exactly
                       300×169 — same as Figma. */
                    aspectRatio: '300 / 169',
                    background: previewPage?.thumbnailUrl
                      ? `center/cover no-repeat url(${previewPage.thumbnailUrl})`
                      : THUMB_BG,
                    borderRadius: 6,
                    /* IMPORTANT: do NOT add `flex: 1, minHeight: 0` here.
                       Previously this wrapper had both `aspectRatio` AND
                       `flex: 1` — when the right pane was taller than 169px
                       the flex sizing grew the wrapper PAST the aspect
                       ratio, while the iframe inside (scaled to a strict
                       300×169 box) stayed at 169px tall. Result: a band
                       of empty `THUMB_BG` below the iframe, growing as
                       the splitter widened the dropdown. Letting
                       aspectRatio alone size the wrapper keeps thumbnail
                       and iframe in lockstep at every dropdown width. */
                    flexShrink: 0,
                    width: '100%',
                    maxWidth: '100%',
                    overflow: 'hidden',
                    /* The iframe inside is `transform: scale(...)`-ed; in
                       WebKit/Blink that creates its own stacking context and
                       `overflow: hidden + border-radius` on this wrapper can
                       fail to clip the transformed corners (squares leak
                       past the rounded edge). `isolation: isolate` + explicit
                       clip-path forces a clean rounded clip regardless of
                       what children do with transforms. */
                    isolation: 'isolate',
                    clipPath: 'inset(0 round 6px)',
                    transition: 'background 160ms ease',
                  }}
                >
                  {open && thumbScale > 0 && preloadedUrls.map((url) => {
                    const isVisible = url === previewUrl;
                    return (
                      <iframe
                        key={url}
                        src={url}
                        title={t('preview.dropdown.pagePreview')}
                        loading="eager"
                        className="ph-no-capture"
                        sandbox="allow-same-origin allow-scripts"
                        scrolling="no"
                        onLoad={(e) => { stripAdminBar(e); markLoaded(url); }}
                        aria-hidden={!isVisible}
                        style={{
                          position: 'absolute',
                          top: 0,
                          left: 0,
                          width: VIRTUAL_W,
                          height: VIRTUAL_W * (169 / 300),
                          border: 'none',
                          transform: `scale(${thumbScale})`,
                          transformOrigin: 'top left',
                          pointerEvents: 'none',
                          background: THUMB_BG,
                          /* visibility (not display:none) so all iframes keep
                             loading in the background while only the active
                             one paints — flipping display:none would unload
                             the document in some browsers. `undefined` rather
                             than 'visible' so the thumb still inherits the
                             `visibility: hidden` the right panel puts on an
                             inactive tab instead of overriding it and painting
                             over whatever tab is really on screen. */
                          visibility: isVisible ? undefined : 'hidden',
                          zIndex: isVisible ? 1 : 0,
                        }}
                      />
                    );
                  })}
                  {/* Fallback for pages beyond the preload cap — load on demand. */}
                  {open && thumbScale > 0 && previewUrl && !preloadedUrls.includes(previewUrl) && (
                    <iframe
                      key={previewUrl}
                      src={previewUrl}
                      title={previewPage?.title ?? t('preview.dropdown.pagePreview')}
                      loading="eager"
                      sandbox="allow-same-origin allow-scripts"
                      scrolling="no"
                      onLoad={(e) => { stripAdminBar(e); markLoaded(previewUrl); }}
                      style={{
                        position: 'absolute',
                        top: 0,
                        left: 0,
                        width: VIRTUAL_W,
                        height: VIRTUAL_W * (169 / 300),
                        border: 'none',
                        transform: `scale(${thumbScale})`,
                        transformOrigin: 'top left',
                        pointerEvents: 'none',
                        background: THUMB_BG,
                        zIndex: 1,
                      }}
                    />
                  )}
                  {/* Loading overlay — same 8-spoke sweep animation as
                      CookingLoader, just sized down to 24px and without
                      the caption so it fits the thumbnail. Translucent
                      bg keeps the partial thumbnail visible underneath. */}
                  {isLoading && (
                    <div
                      aria-hidden
                      style={{
                        position: 'absolute',
                        inset: 0,
                        pointerEvents: 'none',
                        zIndex: 2,
                        backgroundColor: 'var(--loading-veil-bg)',
                        display: 'flex',
                        alignItems: 'center',
                        justifyContent: 'center',
                      }}
                    >
                      <style>{`
                        @keyframes ewb-cooking-spoke {
                          0%   { opacity: 1; }
                          100% { opacity: 0.15; }
                        }
                        .ewb-cooking-spoke {
                          animation: ewb-cooking-spoke 1s linear infinite;
                        }
                      `}</style>
                      <svg
                        width="24"
                        height="24"
                        viewBox="0 0 56.27 56.27"
                        fill="none"
                        xmlns="http://www.w3.org/2000/svg"
                      >
                        <g stroke="var(--text-body)" strokeWidth="5" strokeLinecap="round" strokeLinejoin="round">
                          <line className="ewb-cooking-spoke" x1="28.135" y1="4.68921" x2="28.135" y2="14.0675" style={{ animationDelay: '0s' }} />
                          <line className="ewb-cooking-spoke" x1="44.7309" y1="11.7228" x2="38.0994" y2="18.3543" style={{ animationDelay: '-0.875s' }} />
                          <line className="ewb-cooking-spoke" x1="51.5808" y1="28.135" x2="42.2024" y2="28.135" style={{ animationDelay: '-0.75s' }} />
                          <line className="ewb-cooking-spoke" x1="44.7309" y1="44.7309" x2="38.0994" y2="38.0994" style={{ animationDelay: '-0.625s' }} />
                          <line className="ewb-cooking-spoke" x1="28.135" y1="42.2024" x2="28.135" y2="51.5808" style={{ animationDelay: '-0.5s' }} />
                          <line className="ewb-cooking-spoke" x1="11.5391" y1="44.7309" x2="18.1705" y2="38.0994" style={{ animationDelay: '-0.375s' }} />
                          <line className="ewb-cooking-spoke" x1="14.0675" y1="28.135" x2="4.68921" y2="28.135" style={{ animationDelay: '-0.25s' }} />
                          <line className="ewb-cooking-spoke" x1="11.5391" y1="11.7228" x2="18.1705" y2="18.3543" style={{ animationDelay: '-0.125s' }} />
                        </g>
                      </svg>
                    </div>
                  )}
                </div>
                {previewPage && (
                  <span
                    style={{
                      display: 'inline-flex',
                      alignItems: 'baseline',
                      gap: 6,
                      fontSize: 13,
                      lineHeight: '20px',
                      fontWeight: 500,
                      /* Never shrink — the thumbnail above does the
                         shrinking via flex:1 / minHeight:0 instead. */
                      flexShrink: 0,
                    }}
                  >
                    <span style={{ color: previewPage.published ? PUBLISHED : DRAFT }}>
                      {previewPage.published ? t('preview.dropdown.published') : t('preview.dropdown.draft')}
                    </span>
                  </span>
                )}
              </div>
              <div
                style={{
                  padding: '12px 16px',
                  color: TEXT_INACTIVE,
                  fontSize: 13,
                  lineHeight: '16px',
                  fontWeight: 500,
                  flexShrink: 0,
                }}
              >
                {' '} <span> {t('preview.dropdown.tipLabel')}</span> {t('preview.dropdown.tip')}
              </div>
            </div>
          )}
        </div>
      </div>
    </>
  );
}
