import * as React from 'react';
import { inlineX } from '../../utils/direction';
import { useSitePages } from '../../hooks/useSitePages';
import type { SitePage } from '../../hooks/useSitePages';
import { useSiteWidgets } from '../../hooks/useSiteWidgets';
import type { SiteWidget } from '../../hooks/useSiteWidgets';
import { useSiteSnippets } from '../../hooks/useSiteSnippets';
import type { SiteSnippet } from '../../hooks/useSiteSnippets';
import { usePluginFiles, fileEditorEnabled } from '../../hooks/usePluginFiles';
import { refreshSiteTree } from '../../hooks/refreshSiteTree';
import type { PluginFileEntry } from '../../hooks/usePluginFiles';
import { isHandoffLocked } from '../../utils/handoff';
import { useWidgetsForPage, ensurePageWidgetsLoaded, prefetchPageWidgets } from '../../hooks/useWidgetsForPage';
import type { PageWidget } from '../../hooks/useWidgetsForPage';
import { useWidgetSource, fetchWidgetSource, setWidgetSourceCacheEntry } from '../../hooks/useWidgetSource';
import { useCodeSearch, type CodeSearchResult } from '../../hooks/useCodeSearch';
import { loadMonaco, wposMonacoTheme } from '../../utils/loadMonaco';
import { CookingLoader } from './CookingLoader';
import { useSubPermission } from '../../hooks/useSubPermission';
/* Verbatim Figma icon SVGs — node 5733:2540 ("Source") and 5865:24051
   ("Source"). Imported as raw strings so the original Figma paths bundle
   into chat.js with no asset-URL hop. Each icon is wrapped in a tiny
   inline component that injects the SVG via dangerouslySetInnerHTML. */
import svgFile04   from '../../icons/site-tree/file-04.svg?raw';
import svgDatabase from '../../icons/site-tree/database-01.svg?raw';
import svgCode02   from '../../icons/site-tree/code-02.svg?raw';
import svgCode01   from '../../icons/site-tree/code-01.svg?raw';
import svgSearch   from '../../icons/site-tree/search-md.svg?raw';
import svgEye      from '../../icons/site-tree/eye.svg?raw';
/* The language chips + the page-source hook are shared with the Files
   panel's code viewer — one implementation, two surfaces. */
import { LangChip, IconHtml, IconCss, IconJs, IconPhp } from './langChips';
import { usePageSource } from '../../hooks/usePageSource';
import { IconSaveGlyph, IconVersionsGlyph } from './editorToolbarIcons';
import { useT } from '../../i18n/react';
import { t as translate } from '../../i18n';
import { REST_NS_EWB_V2 } from '../../constants/legacyProtocol';
import { blockWrapperSelectors } from '../../constants/blockNames';

/**
 * SiteTreePanel — Figma 5733:2540 ("Source").
 *
 * Two-pane explorer for the active WordPress site:
 *   • LEFT rail   — collapsible tree with four top-level groups
 *                   (Pages, Components, Widgets, Snippets). Pages comes
 *                   from the live WP REST via `useSitePages`; the other
 *                   three are placeholder stubs until backing endpoints
 *                   land. Each expanded leaf can show its own sub-items
 *                   (page sections, widget instances, etc.).
 *   • RIGHT pane  — viewer for the selected node. Header strip carries a
 *                   breadcrumb + a `Code` chip (toggle the raw source);
 *                   body is currently a placeholder until the selection
 *                   model lands.
 *
 * Tokens come from globals.css (var(--B*-DM), var(--G*-DM)) so the panel
 * stays in sync with the rest of the chat surface. Font is var(--font-geist).
 */

const FONT = 'var(--font-geist, "Geist", "Inter Tight", ui-sans-serif, system-ui)';

// Symmetric 25/50 bounds — the left rail (tree) stays between 25% and 50%
// of the panel width. Neither side can collapse below those limits, which
// keeps the tree readable and the preview pane usable at every drag
// position. Mirrors App.tsx's MIN_CHAT_PCT / MAX_CHAT_PCT pattern.
const MIN_RAIL_PCT = 35;
const MAX_RAIL_PCT = 50;
// Default rail width as a % of the container — matches the Figma 290:669
// split (~30% rail, ~70% preview) at the design's 960px panel width.
const DEFAULT_RAIL_PCT = 30;

/* ── Icons — verbatim Figma exports (see imports above). ──
   Each icon is a tiny wrapper around dangerouslySetInnerHTML so the
   browser parses the raw SVG once and React just reuses the node. */

function RawSvg({ raw, size, color, rotate }: { raw: string; size: number; color?: string; rotate?: number }) {
  return (
    <span
      aria-hidden
      className="ewb-stree-icon"
      style={{
        display: 'inline-flex',
        width: size,
        height: size,
        color,
        transform: rotate !== undefined ? `rotate(${rotate}deg)` : undefined,
        transition: rotate !== undefined ? 'transform 120ms' : undefined,
      }}
      dangerouslySetInnerHTML={{ __html: raw }}
    />
  );
}

function IconChevronDown({ open = true }: { open?: boolean }) {
  /* Figma export at 16×16, B6-DM stroke. Rotate -90° for collapsed state. */
  const raw = `<svg width="16" height="16" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M4 6L8 10L12 6" stroke="currentColor" stroke-width="1.3" stroke-linecap="round" stroke-linejoin="round"/></svg>`;
  return <RawSvg raw={raw} size={16} rotate={open ? 0 : -90} />;
}

function IconFile({ size = 14, color }: { size?: number; color?: string }) {
  return <RawSvg raw={svgFile04} size={size} color={color} />;
}

function IconDatabase({ size = 14, color }: { size?: number; color?: string }) {
  return <RawSvg raw={svgDatabase} size={size} color={color} />;
}

function IconBrackets({ size = 16, color }: { size?: number; color?: string }) {
  /* `code-02` from Figma — angle-bracket pair used as the Components /
     Widgets / Snippets group icon. Stroke color set per-group below. */
  return <RawSvg raw={svgCode02} size={size} color={color} />;
}

function IconSearch({ size = 14, color }: { size?: number; color?: string }) {
  return <RawSvg raw={svgSearch} size={size} color={color} />;
}

function IconCodeChip({ size = 16, color }: { size?: number; color?: string }) {
  /* `code-01` from Figma — used in the Code header chip (Visual variant). */
  return <RawSvg raw={svgCode01} size={size} color={color} />;
}

function IconEye({ size = 16, color }: { size?: number; color?: string }) {
  return <RawSvg raw={svgEye} size={size} color={color} />;
}


/* ── Tree data shape ── */

type GroupKey = 'pages' | 'posts' | 'components' | 'widgets' | 'snippets' | 'plugin-files';

/* Posts are WordPress content just like pages — same preview, same per-id
   widget list, same `page:<id>` leaf ids (WP ids are unique across both). */
function isPageGroup(g: GroupKey | undefined): boolean {
  return g === 'pages' || g === 'posts';
}

interface TreeLeaf {
  id: string;
  label: string;
  url?: string;
  sections?: { id: string; label: string }[];
}

interface TreeGroup {
  key: GroupKey;
  label: string;
  items: TreeLeaf[];
  loading?: boolean;
}

/* Per-group accent colors — verbatim from Figma 5733:2540.
     - Pages    blue   #9BBAD4 — file-04 icon on standalone leaves
                                  (Services / Features / Bookings)
     - Components       — no lead icon in this design state (chevron only)
     - Widgets  salmon #AC7E70 — code-02 brackets
     - Snippets green  #5DB473 — code-02 brackets (was wrongly purple) */
const GROUP_ACCENT: Record<GroupKey, string> = {
  pages:      '#9BBAD4', // blue (used for leaf file-04 icons under Pages)
  posts:      '#9BBAD4', // same as Pages — posts are the same kind of leaf
  components: '#9BBAD4', // unused — Components shows chevron only
  widgets:    '#AC7E70', // salmon
  snippets:   '#5DB473', // green
  'plugin-files': '#D4B15F', // amber — distinct from the DB-backed groups above,
                              // signals "this is a real on-disk file", not a row
};

/* Sub-section database-01 icon color — Figma renders the nested item
   glyphs (Header / Hero / Services / Features / Timeline / Faqs / Cta /
   Footer) in purple. Distinct hue from any group accent so the nested
   level reads as its own depth. */
const SECTION_ICON_COLOR = '#8D77AA';

/* Catalog segment per group, for its empty-state copy. */
const GROUP_I18N: Record<GroupKey, string> = {
  pages: 'pages',
  posts: 'posts',
  components: 'components',
  widgets: 'widgets',
  snippets: 'snippets',
  'plugin-files': 'pluginFiles',
};

/* Empty section sentinel — pages/components start with no sections until
   their preview iframe loads. extractSectionsFromDoc then walks the page
   DOM to find which of the canonical sections (Header, Hero, Services,
   Features, Timeline, Faqs, Cta, Footer) actually exist on that page,
   and only those get surfaced under the leaf. The visual design of each
   sub-row (database-01 icon, indent, hover) is unchanged — we just hide
   the rows for sections that aren't really there. */
const EMPTY_SECTIONS: TreeLeaf['sections'] = [];

/* The same canonical 8 sections we used to show statically. Each entry
   has a list of selectors used to test whether the page contains that
   section — if any selector matches, the row is included. Selectors are
   intentionally permissive (id + class + heading text) so themes that
   name their sections differently still light up. */
const CANONICAL_SECTIONS: Array<{
  id: string;
  labelKey: string;
  selectors: string[];
  /** Heading regex fallback when no element-level signal exists. */
  headingMatch?: RegExp;
}> = [
  { id: 'header',   labelKey: 'siteTree.section.header',   selectors: ['header', '.site-header', '#header', '[class*="header" i]'] },
  { id: 'hero',     labelKey: 'siteTree.section.hero',     selectors: ['#hero', '.hero', '[class*="hero" i]', '[id*="hero" i]'] },
  { id: 'services', labelKey: 'siteTree.section.services', selectors: ['#services', '.services', '[class*="services" i]', '[id*="services" i]'], headingMatch: /services/i },
  { id: 'features', labelKey: 'siteTree.section.features', selectors: ['#features', '.features', '[class*="features" i]', '[id*="features" i]'], headingMatch: /features/i },
  { id: 'timeline', labelKey: 'siteTree.section.timeline', selectors: ['#timeline', '.timeline', '[class*="timeline" i]', '[id*="timeline" i]'], headingMatch: /timeline/i },
  { id: 'faqs',     labelKey: 'siteTree.section.faqs',     selectors: ['#faqs', '.faqs', '#faq', '.faq', '[class*="faq" i]', '[id*="faq" i]'], headingMatch: /\bfaqs?\b/i },
  { id: 'cta',      labelKey: 'siteTree.section.cta',      selectors: ['#cta', '.cta', '[class*="cta" i]', '[id*="cta" i]'], headingMatch: /\bcta\b/i },
  { id: 'footer',   labelKey: 'siteTree.section.footer',   selectors: ['footer', '.site-footer', '#footer', '[class*="footer" i]'] },
];

/* The page's own top-level content blocks — Gutenberg groups/sections,
   Elementor containers — in on-page order. A page built without WPOS
   widgets has no registry children, so these are what the tree lists
   under it. Descends through lone wrappers so one outer group holding
   every section still yields the sections, not the wrapper. */
const CONTENT_ROOT_SELECTORS = [
  '[data-elementor-type="wp-page"]',
  '[data-elementor-type="wp-post"]',
  '.wp-block-post-content',
  '.entry-content',
  'main',
];
function contentSectionElements(doc: Document): HTMLElement[] {
  let rootEl: Element | null = null;
  for (const sel of CONTENT_ROOT_SELECTORS) {
    try { rootEl = doc.querySelector(sel); } catch { rootEl = null; }
    if (rootEl) break;
  }
  if (!rootEl) return [];
  const blocks = (el: Element): HTMLElement[] => Array.from(el.children).filter((c): c is HTMLElement => {
    if (['SCRIPT', 'STYLE', 'LINK', 'TEMPLATE', 'NOSCRIPT'].includes(c.tagName)) return false;
    return (c.textContent || '').trim().length > 0 || !!c.querySelector('img, video, iframe, svg');
  });
  let kids = blocks(rootEl);
  while (kids.length === 1 && blocks(kids[0]).length > 1) kids = blocks(kids[0]);
  return kids;
}

function contentSectionLabel(el: HTMLElement, index: number): string {
  const heading = el.matches('h1, h2, h3, h4') ? el : el.querySelector('h1, h2, h3, h4');
  const text = (heading?.textContent || el.getAttribute('aria-label') || '').replace(/\s+/g, ' ').trim();
  if (!text) return translate('siteTree.sectionNumber', { n: index + 1 });
  return text.length > 40 ? `${text.slice(0, 39)}…` : text;
}

/* Sections for a page leaf, read from its loaded preview. The page's own
   content blocks when it has any; otherwise the canonical regions
   (Header / Hero / … / Footer) the document contains. */
export function extractSectionsFromDoc(doc: Document): Array<{ id: string; label: string }> {
  const content = contentSectionElements(doc);
  if (content.length > 0) {
    return content.map((el, i) => ({ id: `sec:${i}`, label: contentSectionLabel(el, i) }));
  }
  return CANONICAL_SECTIONS.filter((s) => {
    for (const sel of s.selectors) {
      try { if (doc.querySelector(sel)) return true; } catch { /* invalid sel — skip */ }
    }
    if (s.headingMatch) {
      const headings = Array.from(doc.querySelectorAll('h1, h2, h3'));
      if (headings.some((h) => s.headingMatch!.test(h.textContent || ''))) return true;
    }
    return false;
  }).map(({ id, labelKey }) => ({ id, label: translate(labelKey) }));
}

/* Stubs for the groups WP doesn't expose yet — empty arrays so the
   group header still collapses/expands but the body reads as "no items
   yet" once selected. */
const STUB_COMPONENTS: TreeLeaf[] = [];
const STUB_WIDGETS: TreeLeaf[] = [];
const STUB_SNIPPETS: TreeLeaf[] = [];

/* ── Tree builders — one dedicated builder per group.

   Kept separate (rather than a shared "leaf with sections" path) so the
   Components tab can't accidentally pick up Pages' homepage-DOM section
   list. A Component is its own file bundle (header.html / .css / .js),
   not a page region — so it must NOT share the Pages resolver. */

function slugify(s: string): string {
  return s.toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
}

/* Component → file children. Each top-level component (an EWB widget) expands
   into its HTML/Twig, CSS, and JS sources. Filename base is the widget's
   canonical slug (e.g. "f1_footer") so files read as f1_footer.html / .css /
   .js — the same identity the code view scopes to via /v2/widgets/{id}. */
function getComponentFiles(w: SiteWidget): Array<{ id: string; label: string }> {
  const base = w.name || slugify(w.title) || 'component';
  return [
    { id: 'html', label: `${base}.html` },
    { id: 'css',  label: `${base}.css` },
    { id: 'js',   label: `${base}.js` },
  ];
}

/* Pages-tab children resolver: ONLY the WPOS widgets actually assigned
   to this page, in their on-page order (read from Elementor data via
   `GET /${REST_NS_EWB_V2}/pages/{id}/widgets`).

   - Site-wide partials (Header / Footer / Sidebar) can never show up
     here — they're not EWB widgets in `_elementor_data`, so the endpoint
     never returns them. Components-tab territory only.
   - Sub-row id = Elementor element_id so PreviewIframe can scroll-to
     the widget wrapper (`[data-id="…"]`) when the user clicks it.
     Falls back to `widget:<name>` when the element_id is missing so
     the row is still uniquely keyed. */
function getWidgetsForPage(
  pageId: number,
  widgetsByPageId: Record<number, PageWidget[]>,
): TreeLeaf['sections'] {
  const widgets = widgetsByPageId[pageId];
  if (!widgets || widgets.length === 0) return EMPTY_SECTIONS;
  return widgets.map((w) => ({
    id: w.element_id || `widget:${w.name}`,
    label: w.title || w.name || translate('siteTree.untitledWidget'),
  }));
}

/* Children are the page's WPOS widgets when it has any; otherwise the
   content sections its preview exposed (`sectionsByLeaf`, filled once the
   page has been opened) — so a page built without widgets isn't empty. */
function buildPagesTree(
  pages: SitePage[],
  widgetsByPageId: Record<number, PageWidget[]>,
  sectionsByLeaf: Record<string, TreeLeaf['sections']>,
): TreeLeaf[] {
  return pages.map((p) => {
    const id = `page:${p.id}`;
    const widgets = getWidgetsForPage(p.id, widgetsByPageId);
    return {
      id,
      label: p.title || translate('siteTree.untitled'),
      url: p.url,
      sections: widgets && widgets.length > 0 ? widgets : (sectionsByLeaf[id] ?? EMPTY_SECTIONS),
    };
  });
}

/* Top-level Components feed: the EWB widget registry, surfaced as a flat
   component library (Header / Footer / Hero / Checkout Header / etc.). Each
   leaf id is `widget:<registry id>` so selecting a file scopes the code view
   to that widget's own html/css/js via /v2/widgets/{id} — identical to the
   Pages-tab widget code view. No leaf carries a page URL, so the code view
   can never fall back to full-page source. */
function buildComponentsTree(widgets: SiteWidget[]): TreeLeaf[] {
  return widgets.map((w) => ({
    id: `widget:${w.id}`,
    label: w.title || translate('siteTree.untitled'),
    /* No `url` — components are code-only; their source is fetched by widget
       id, never by loading a page. */
    sections: getComponentFiles(w),
  }));
}

function buildSnippetsTree(snippets: SiteSnippet[]): TreeLeaf[] {
  return snippets.map((s) => {
    const ext = s.language === 'php' ? 'php'
      : s.language === 'javascript' ? 'js'
      : 'css';
    const baseTitle = (s.title || `Snippet #${s.id}`)
      .replace(/[^a-zA-Z0-9 _-]+/g, '')
      .trim() || `snippet-${s.id}`;
    return {
      id: `snippet:${s.id}`,
      label: s.title || translate('siteTree.snippetNumber', { id: s.id }),
      url: s.url,
      sections: [{ id: 'file', label: `${baseTitle}.${ext}` }],
    };
  });
}

/* Plugin Files — the plugin's own editable source, flattened from
   FileEditorEndpoints's tree (see usePluginFiles.ts). One leaf per file,
   labeled by its full relative path (not just the basename) since two
   files across the tree commonly share a basename (index.php, etc.) and
   the flat list has no nesting to disambiguate them otherwise. */
function buildPluginFilesTree(files: PluginFileEntry[]): TreeLeaf[] {
  return files.map((f) => ({ id: `pluginfile:${f.path}`, label: f.path }));
}

function pluginFileIcon(path: string): React.ReactNode {
  const ext = path.split('.').pop()?.toLowerCase() || '';
  if (ext === 'php') return <IconPhp size={16} />;
  if (ext === 'js' || ext === 'jsx' || ext === 'ts' || ext === 'tsx') return <IconJs size={16} />;
  if (ext === 'css' || ext === 'scss') return <IconCss size={16} />;
  if (ext === 'html' || ext === 'twig') return <IconHtml size={16} />;
  return <IconFile size={16} />;
}

/* ── Tree row primitives ── */

interface GroupHeaderProps {
  group: GroupKey;
  label: string;
  open: boolean;
  onToggle: () => void;
}

function GroupHeader({ group, label, open, onToggle }: GroupHeaderProps) {
  /* All visible groups (Pages, Components, Snippets) are expandable —
     they each have item lists underneath that the user can toggle. So
     every group header uses the chevron in its leading slot for
     consistency. The earlier code-02 icon variant (kept for Widgets /
     legacy non-expandable groups) is no longer wired since those groups
     are hidden from the tree. */
  const isExpandable = isPageGroup(group) || group === 'components' || group === 'snippets' || group === 'plugin-files';
  const accent = GROUP_ACCENT[group];
  return (
    <button
      type="button"
      onClick={onToggle}
      data-styled
      className="ewb-stree-group"
      aria-expanded={open}
      style={{
        display: 'flex',
        alignItems: 'center',
        /* Figma: chevron/icon at x=21 from rail, label at x=47 → 10px gap
           (chevron ends at x=37 = 21+16; label starts at x=47). */
        gap: 10,
        width: '100%',
        height: 32,
        padding: 0,
        background: 'transparent',
        border: 'none',
        color: 'var(--text-body)',
        fontFamily: FONT,
        fontWeight: 400,
        fontSize: 15,
        lineHeight: '20px',
        cursor: 'pointer',
        textAlign: 'start',
      }}
    >
      {isExpandable ? (
        <span style={{ display: 'inline-flex', color: 'var(--text-muted)' }}>
          <IconChevronDown open={open} />
        </span>
      ) : (
        <IconBrackets size={16} color={accent} />
      )}
      <span>{label}</span>
    </button>
  );
}

interface LeafRowProps {
  label: string;
  open: boolean;
  selected: boolean;
  hasSections: boolean;
  /** Optional icon override — when provided, replaces the default
   *  chevron in the leading slot. Used by Snippets to show the
   *  code-bracket icon per the Figma reference. */
  icon?: React.ReactNode;
  onToggle: () => void;
  onSelect: () => void;
}

function LeafRow({ label, open, selected, hasSections, icon, onToggle, onSelect }: LeafRowProps) {
  const { t } = useT();
  /* Figma pattern: expandable leaves (Homepage) → chevron only, no
     file-04. Non-expandable leaves (Services / Features / Bookings) →
     file-04 in pages-accent blue, no chevron. The lead element takes the
     same slot in both states so the leaf labels line up vertically. */
  return (
    <div
      style={{
        position: 'relative',
        display: 'flex',
        alignItems: 'center',
        gap: 10,
        height: 32,
        /* Figma: Homepage chevron at x=1007 = 47 from rail edge. Body
           padding=21 → leaf paddingLeft=26 lands chevron at 47. */
        paddingInlineStart: 26,
        color: selected ? 'var(--text-body)' : 'var(--text-muted)',
        fontFamily: FONT,
        fontWeight: 400,
        fontSize: 15,
        lineHeight: '20px',
        cursor: 'pointer',
      }}
      onClick={onSelect}
    >
      {/* Outer hierarchy line — Figma "Line 40" at x=29 from rail.
          Body padding=21 → left=8 within the row lands at x=29. Drawn as
          a full-row segment so consecutive leaves stack visually into
          one continuous line down the Pages group. */}
      <span
        aria-hidden
        style={{
          position: 'absolute',
          insetInlineStart: 8,
          top: 0,
          bottom: 0,
          width: 1,
          backgroundColor: 'var(--border-composer)',
        }}
      />
      {/* Icon slot — defaults to chevron for pages/components (they can
         carry dynamic sections beneath), overridden to a static icon for
         row kinds that don't expand (snippets get the code-bracket icon
         per Figma reference). The chevron stays a real button so it can
         toggle on click; the override renders as a non-interactive span. */}
      {icon ? (
        <span style={{ display: 'inline-flex', color: 'var(--G1-DM)' }}>{icon}</span>
      ) : (
        <button
          type="button"
          onClick={(e) => { e.stopPropagation(); onToggle(); }}
          aria-label={open ? t('siteTree.collapse') : t('siteTree.expand')}
          aria-expanded={open}
          data-styled
          className="ewb-stree-chevron"
          style={{
            display: 'inline-flex',
            background: 'transparent',
            border: 'none',
            padding: 0,
            color: 'var(--G1-DM)',
            cursor: 'pointer',
            /* Dim slightly when no sections detected yet so the chevron
               still reads correctly but doesn't promise content that
               isn't there. */
            opacity: hasSections ? 1 : 0.6,
          }}
        >
          <IconChevronDown open={open} />
        </button>
      )}
      <span style={{ whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' }}>{label}</span>
    </div>
  );
}

interface SectionRowProps {
  label: string;
  selected: boolean;
  /** Optional icon override — when provided, replaces the default
   *  database-01 glyph in the section's leading slot. Snippets use this
   *  to show a language-specific icon (PHP / JS / CSS) next to the
   *  filename row so the row reads like a VSCode file tree. */
  icon?: React.ReactNode;
  onSelect: () => void;
}

function SectionRow({ label, selected, icon, onSelect }: SectionRowProps) {
  return (
    <div
      onClick={onSelect}
      style={{
        position: 'relative',
        display: 'flex',
        alignItems: 'center',
        gap: 8,
        height: 30,
        /* Figma: section database-01 at x=1033 = 73 from rail edge.
           Body padding=21 → section paddingLeft=52 lands icon at 73. */
        paddingInlineStart: 52,
        color: selected ? 'var(--text-body)' : 'var(--G1-DM)',
        fontFamily: FONT,
        fontWeight: 400,
        fontSize: 14,
        lineHeight: '20px',
        cursor: 'pointer',
      }}
    >
      {/* Outer hierarchy line — Figma "Line 40" at x=29 from rail.
          Body padding=21 → left=8 within the row lands at x=29. Section
          rows are NESTED so they also render this outer line, keeping
          continuity through Homepage's expanded section block. */}
      <span
        aria-hidden
        style={{
          position: 'absolute',
          insetInlineStart: 8,
          top: 0,
          bottom: 0,
          width: 1,
          backgroundColor: 'var(--border-composer)',
        }}
      />
      {/* Inner hierarchy line — Figma "Line 41" at x=55 from rail.
          Body padding=21 → left=34 lands at x=55. Connects the
          database-01 glyphs of the nested sections under Homepage. */}
      <span
        aria-hidden
        style={{
          position: 'absolute',
          insetInlineStart: 34,
          top: 0,
          bottom: 0,
          width: 1,
          backgroundColor: 'var(--border-composer)',
        }}
      />
      <span style={{ display: 'inline-flex', color: SECTION_ICON_COLOR }}>
        {icon ?? <IconDatabase />}
      </span>
      <span style={{ whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' }}>{label}</span>
    </div>
  );
}

/* ── Panel ── */

interface Selection {
  group: GroupKey;
  leafId?: string;
  sectionId?: string;
}

export function SiteTreePanel() {
  const { t } = useT();
  const { pages, loading: pagesLoading } = useSitePages();
  const { widgets: siteWidgets, loading: componentsLoading } = useSiteWidgets();
  const { snippets, loading: snippetsLoading } = useSiteSnippets();
  const { files: pluginFiles, loading: pluginFilesLoading, error: pluginFilesError } = usePluginFiles();
  const [query, setQuery] = React.useState('');
  const [openGroups, setOpenGroups] = React.useState<Record<GroupKey, boolean>>({
    pages: true,
    posts: false,
    components: false,
    widgets: false,
    snippets: false,
    'plugin-files': false,
  });
  const [openLeaves, setOpenLeaves] = React.useState<Record<string, boolean>>({});
  const [selection, setSelection] = React.useState<Selection | null>(null);
  /* Unsaved-edit guard. Whichever editor is mounted reports its dirty state
     here; leaving it (another page/component/file, another language chip,
     Visual mode) would silently drop the edit, so ask first. */
  const codeDirtyRef = React.useRef(false);
  const onCodeDirtyChange = React.useCallback((d: boolean) => { codeDirtyRef.current = d; }, []);
  const [pendingLeave, setPendingLeave] = React.useState<(() => void) | null>(null);
  /* Runs `action` now when nothing is unsaved; otherwise parks it behind the
     in-app "unsaved changes" popup (bottom of the pane, not a browser dialog). */
  const guardLeave = (action: () => void) => {
    if (!codeDirtyRef.current) { action(); return; }
    setPendingLeave(() => action);
  };
  const selectGuarded = (next: Selection) => guardLeave(() => setSelection(next));
  /* Per-leaf section list, populated by PreviewIframe after the page's
     DOM is parsed. Keyed by leaf id (e.g. "page:409"). Empty / missing
     means "no sections yet" — leaf renders flat (no chevron). */
  const [sectionsByLeaf, setSectionsByLeaf] = React.useState<Record<string, TreeLeaf['sections']>>({});
  /* Right-pane mode — 'visual' renders the live iframe preview (Figma
     5733:2540 / image.png). 'code' swaps to a code editor surface with
     HTML/CSS/JS file-type chips (Figma 5865:24051). The Visual chip in
     the top strip toggles between them. */
  const [mode, setMode] = React.useState<'visual' | 'code'>('visual');
  /* Snippets + Components are code-only — neither has a meaningful visual
     preview (snippets are raw code blobs; components surface their HTML /
     CSS / JS source). When either is selected we force the right-pane
     into code mode and hide the Visual toggle. Pages keep the toggle. */
  const isSnippetSelected = selection?.group === 'snippets';
  const isComponentSelected = selection?.group === 'components';
  const isPluginFileSelected = selection?.group === 'plugin-files';
  const isCodeOnlySelected = isSnippetSelected || isComponentSelected || isPluginFileSelected;
  const effectiveMode: 'visual' | 'code' = isCodeOnlySelected ? 'code' : mode;
  /* Resizable left rail — user drags the vertical splitter between the
     tree (left) and the preview pane (right) to change the rail width.
     Stored as a percentage of the container width so the layout scales
     correctly when the chat panel itself resizes (mirrors App.tsx's
     chatWidthPct pattern). Clamped to [MIN_RAIL_PCT, MAX_RAIL_PCT]
     in the mousemove handler so neither side collapses.

     Drag is gated on Code mode — in Visual mode we force the rail back
     to DEFAULT_RAIL_PCT and hide the splitter. The iframe preview is
     the primary surface there, so we don't want the rail bulging into
     it. The stored railPct is preserved across mode flips so widening
     the tree in Code mode is restored when the user returns to it. */
  const [railPct, setRailPct] = React.useState(DEFAULT_RAIL_PCT);
  const containerRef = React.useRef<HTMLDivElement>(null);
  const isDraggingRef = React.useRef(false);
  /* Origin captured on mousedown so mousemove applies a delta from the
     click point, not an absolute mouse-relative-to-container position.
     Without this, the divider snaps to wherever the cursor sits on the
     first frame (and again whenever the stored railPct sits outside the
     [MIN, MAX] clamp — e.g. the initial DEFAULT_RAIL_PCT=30 vs MIN=35
     case that produced the snippet-open jump). */
  const dragOriginRef = React.useRef<{ startX: number; startPct: number; rectWidth: number } | null>(null);
  /* Drag is enabled ONLY when a snippet is selected (snippets are always
     code-mode, so `effectiveMode === 'code'` is implicit). Pages and
     Components keep a fixed-width rail in both Visual and Code modes —
     resizing the tree only makes sense for the snippet code view, where
     the user often wants more room to see long filenames in the tree
     and the actual code editor side-by-side. */
  const isDragEnabled = isSnippetSelected || isPluginFileSelected;
  /* When drag is enabled the rendered width is clamped into the
     draggable range so the divider's visible position always matches a
     reachable startPct — otherwise opening a snippet shows the rail at
     DEFAULT_RAIL_PCT (30%) but the first mousedown immediately moves
     into [35, 50], producing a visible snap. */
  const effectiveRailPct = isDragEnabled
    ? Math.max(MIN_RAIL_PCT, Math.min(MAX_RAIL_PCT, railPct))
    : DEFAULT_RAIL_PCT;
  React.useEffect(() => {
    const onMove = (e: MouseEvent) => {
      const origin = dragOriginRef.current;
      if (!isDraggingRef.current || !origin || origin.rectWidth <= 0) return;
      const deltaPct = (inlineX(e.clientX - origin.startX) / origin.rectWidth) * 100;
      setRailPct(Math.max(MIN_RAIL_PCT, Math.min(MAX_RAIL_PCT, origin.startPct + deltaPct)));
    };
    const onUp = () => {
      if (!isDraggingRef.current) return;
      isDraggingRef.current = false;
      dragOriginRef.current = null;
      document.body.style.cursor = '';
      document.body.style.userSelect = '';
    };
    window.addEventListener('mousemove', onMove);
    window.addEventListener('mouseup', onUp);
    return () => {
      window.removeEventListener('mousemove', onMove);
      window.removeEventListener('mouseup', onUp);
    };
  }, []);
  /* Active language in code mode. Defaults to HTML (Atif's preference) — the
     chips swap freely without affecting selection. */
  const [codeLang, setCodeLang] = React.useState<'html' | 'css' | 'js'>('html');

  /* When a Component file sub-row is clicked (e.g. footer.html), sync the
     code-view's active language to match. The sub-row id is the file's
     short tag — 'html' / 'css' / 'js' — assigned by getComponentFiles. */
  React.useEffect(() => {
    if (selection?.group !== 'components') return;
    const sid = selection.sectionId;
    if (sid === 'html' || sid === 'css' || sid === 'js') {
      setCodeLang(sid);
    }
  }, [selection]);

  /* Lazy per-page widget loader. Cache lives in useWidgetsForPage; this
     just subscribes so any fetch resolution re-renders the tree. The
     actual fetch is kicked by ensurePageWidgetsLoaded(pageId) when a
     page leaf is expanded (effect below). */
  const { widgetsByPageId } = useWidgetsForPage();

  /* Build the visible groups via dedicated per-group builders. Each tab
     has its own leaf/children resolver so the Components tab can't pick
     up Pages' homepage-DOM section list, and the Pages tab can't pick up
     site-wide globals — Pages reads directly from the WPOS widget
     registry, scoped per pageId. */
  const groups: TreeGroup[] = React.useMemo(() => {
    const base: TreeGroup[] = [
      { key: 'pages',      label: t('siteTree.group.pages'),      items: buildPagesTree(pages.filter((p) => p.type === 'page'), widgetsByPageId, sectionsByLeaf), loading: pagesLoading },
      { key: 'posts',      label: t('siteTree.group.posts'),      items: buildPagesTree(pages.filter((p) => p.type === 'post'), widgetsByPageId, sectionsByLeaf), loading: pagesLoading },
      { key: 'components', label: t('siteTree.group.components'), items: buildComponentsTree(siteWidgets),         loading: componentsLoading },
      { key: 'snippets',   label: t('siteTree.group.snippets'),   items: buildSnippetsTree(snippets),             loading: snippetsLoading },
    ];
    // Plugin Files writes the plugin's own .php — never exposed to a handed-off
    // client (the REST endpoint refuses them outright; hiding the group here
    // means the feature isn't even visible to ask about). See usePluginFiles.
    // Absent entirely in the free edition (features.file_editor === false).
    if (!isHandoffLocked() && fileEditorEnabled()) {
      base.push({ key: 'plugin-files', label: t('siteTree.group.pluginFiles'), items: buildPluginFilesTree(pluginFiles), loading: pluginFilesLoading });
    }
    return base;
  }, [pages, pagesLoading, siteWidgets, componentsLoading, snippets, snippetsLoading, widgetsByPageId, sectionsByLeaf, pluginFiles, pluginFilesLoading, t]);

  /* The lists are cached for the whole Command Center session, so re-read
     them whenever the tree is opened and whenever the person comes back to
     this tab — a page published in wp-admin or another tab shows up without
     a full reload. Agent runs refresh it on completion (ChatContext). */
  React.useEffect(() => {
    refreshSiteTree();
    let last = Date.now();
    const onFocus = () => {
      if (document.visibilityState === 'hidden' || Date.now() - last < 5000) return;
      // Coming back from another tab must not reload the lists under an
      // editor with unsaved edits: the refreshed source would overwrite them.
      if (codeDirtyRef.current) return;
      last = Date.now();
      refreshSiteTree({ pageWidgets: true });
    };
    window.addEventListener('focus', onFocus);
    document.addEventListener('visibilitychange', onFocus);
    return () => {
      window.removeEventListener('focus', onFocus);
      document.removeEventListener('visibilitychange', onFocus);
    };
  }, []);

  /* Pre-populate every page's widget list so the user sees widget counts
     without expanding each page first. The first page (auto-selected below)
     loads at once; the rest queue a few at a time so they don't crowd out
     the page preview that is loading right now. */
  React.useEffect(() => {
    const ids = pages.map((p) => Number(p.id)).filter((id) => Number.isFinite(id) && id > 0);
    if (!ids.length) return;
    ensurePageWidgetsLoaded(ids[0]);
    prefetchPageWidgets(ids.slice(1));
  }, [pages]);

  // A page the person opens jumps the queue.
  React.useEffect(() => {
    const m = selection?.leafId?.match(/^page:(\d+)$/);
    if (m) ensurePageWidgetsLoaded(Number(m[1]));
  }, [selection]);

  /* Auto-select the first page once it loads — matches the Figma where
     Homepage is highlighted by default. */
  React.useEffect(() => {
    if (selection || pages.length === 0) return;
    const first = pages.find((p) => p.type === 'page') ?? pages[0];
    if (first) {
      setSelection({ group: first.type === 'post' ? 'posts' : 'pages', leafId: `page:${first.id}` });
      setOpenLeaves((prev) => ({ ...prev, [`page:${first.id}`]: true }));
    }
  }, [pages, selection]);

  /* Search — case-insensitive substring across leaf + section labels.
     Groups stay visible even when empty; filtered leaves auto-expand
     so matched sections aren't hidden behind a collapsed parent. */
  const filteredGroups = React.useMemo(() => {
    const q = query.trim().toLowerCase();
    if (!q) return groups;
    return groups.map((g) => ({
      ...g,
      items: g.items
        .map((leaf) => {
          const labelHit = leaf.label.toLowerCase().includes(q);
          const sectionHits = leaf.sections?.filter((s) => s.label.toLowerCase().includes(q));
          if (labelHit) return leaf;
          if (sectionHits && sectionHits.length > 0) return { ...leaf, sections: sectionHits };
          return null;
        })
        .filter((x): x is TreeLeaf => x !== null),
    }));
  }, [groups, query]);

  /* Selected leaf for the right-pane viewer. */
  const selected = React.useMemo(() => {
    if (!selection?.leafId) return null;
    const group = groups.find((g) => g.key === selection.group);
    return group?.items.find((l) => l.id === selection.leafId) ?? null;
  }, [groups, selection]);

  /* When a widget sub-row is selected in the Pages tab, resolve the matching
     registry widget so the code view can scope to that widget's own source
     instead of the whole page. The sub-row id is the widget's element_id
     (or the `widget:<name>` synthetic fallback) per getWidgetsForPage. When
     the page itself — not a widget — is selected, this is null and the code
     view falls back to the full page source. */
  const selectedWidget = React.useMemo<PageWidget | null>(() => {
    if (!isPageGroup(selection?.group) || !selection?.sectionId || !selection.leafId) return null;
    const pageId = Number(selection.leafId.replace(/^page:/, ''));
    if (!Number.isFinite(pageId)) return null;
    const widgets = widgetsByPageId[pageId] || [];
    return widgets.find((w) => (w.element_id || `widget:${w.name}`) === selection.sectionId) ?? null;
  }, [selection, widgetsByPageId]);

  /* Components tab: resolve the selected component leaf (a registry widget,
     `widget:<id>`) to a PageWidget so the code view scopes to that widget's
     own html/css/js via useWidgetSource — the exact same path the Pages tab
     uses. Resolved from the leaf id alone (not the file sub-row) so the source
     is in place the moment a component is picked; the file chips only switch
     which template (html/css/js) is shown. Never carries a URL, so the code
     view can't fall back to whole-page source. */
  const selectedComponentWidget = React.useMemo<PageWidget | null>(() => {
    if (selection?.group !== 'components' || !selection.leafId) return null;
    const id = Number(selection.leafId.replace(/^widget:/, ''));
    if (!Number.isFinite(id)) return null;
    const w = siteWidgets.find((x) => x.id === id);
    if (!w) return null;
    return { id: w.id, name: w.name, title: w.title, element_id: null, exists: true };
  }, [selection, siteWidgets]);

  /* Whole-page selection (Pages tab, no specific widget row picked) with at
     least one on-page widget — routes to ComposedPageView instead of
     CodeView's read-only rendered-output fallback. A page with zero widgets
     (or whose widget list hasn't resolved yet) still falls through to
     CodeView, which is the only thing that CAN show anything for it. */
  const selectedPageWidgets = React.useMemo<PageWidget[]>(() => {
    if (!isPageGroup(selection?.group) || selection?.sectionId || !selection?.leafId) return [];
    const pageId = Number(selection.leafId.replace(/^page:/, ''));
    if (!Number.isFinite(pageId)) return [];
    return widgetsByPageId[pageId] || [];
  }, [selection, widgetsByPageId]);
  const showComposedPage = selectedPageWidgets.length > 0;

  /* "Find in code" — debounced server-side search across widget templates +
     snippet code, surfaced as a VS Code-style results list under the tree
     whenever the search box has a query. */
  const codeSearch = useCodeSearch(query);
  /* When a result is clicked we open that widget/snippet file in a code
     overlay on the right pane, scrolled to the matched line. Cleared the
     moment the user picks anything in the tree (selection change). */
  const [codeTarget, setCodeTarget] = React.useState<CodeTargetState | null>(null);
  React.useEffect(() => { setCodeTarget(null); }, [selection]);

  return (
    <div
      ref={containerRef}
      style={{
        display: 'flex',
        height: '100%',
        minHeight: 0,
        /* Figma 5733:2540 — entire panel background is B3-DM (var(--surface-canvas)).
           The right pane body (B3.5-DM) overlays this; the left rail
           inherits B3-DM directly. Was B4-DM (var(--bg-elevated)) → too dark vs
           design and out of sync with the right pane's header strip. */
        backgroundColor: 'var(--surface-canvas)',
        fontFamily: FONT,
        color: 'var(--text-muted)',
      }}
    >
      {/* ── Left rail — search + tree ────────────────────────────── */}
      <div
        style={{
          /* Percentage-based width — uses the user-dragged railPct in
             Code mode, falls back to the design default in Visual mode
             (drag disabled there). flexShrink:0 so a too-wide preview
             can't squeeze the rail back out. */
          width: `${effectiveRailPct}%`,
          flexShrink: 0,
          display: 'flex',
          flexDirection: 'column',
          minHeight: 0,
        }}
      >
        {/* Search bar — Figma 5733:2644 (267×32, B5-DM, radius 6).
           y=59 from panel top (header is 50 tall), so 9px above the
           search and 9px below = 50px row matching the header height. */}
        <div
          style={{
            height: 50,
            padding: '9px 12px',
            borderBottom: '1px solid var(--border-composer)',
            boxSizing: 'border-box',
          }}
        >
          <div
            style={{
              display: 'flex',
              alignItems: 'center',
              /* Figma: search-md icon at x=9 from pill left edge, placeholder
                 text at x=29 (= 9 + 14 + 6). So inner padding=9, gap=6. */
              gap: 6,
              height: 32,
              padding: '0 9px',
              backgroundColor: 'var(--surface-composer)',
              borderRadius: 6,
              color: 'var(--G1-DM)',
            }}
          >
            <IconSearch />
            <input
              type="text"
              value={query}
              onChange={(e) => setQuery(e.target.value)}
              placeholder={t('siteTree.searchPlaceholder')}
              style={{
                flex: 1,
                minWidth: 0,
                background: 'transparent',
                border: 'none',
                outline: 'none',
                color: 'var(--text-muted)',
                fontFamily: FONT,
                fontWeight: 500,
                fontSize: 13,
                lineHeight: '16px',
                padding: 0,
              }}
            />
          </div>
        </div>

        {/* Tree body — scroll only this region so the search stays pinned.
           Left padding 21px places the group chevron at x=21 from the rail
           edge (matches Figma: Pages chevron at x=981 - rail x=960 = 21).
           Search bar above uses 12px to match its pill's 12px L gutter;
           tree gets more left padding so the chevron has breathing room. */}
        <div
          className="ewb-stree-scroll"
          style={{
            flex: 1,
            minHeight: 0,
            overflowY: 'auto',
            overflowX: 'hidden',
            paddingBlock: '12px 24px', paddingInline: '21px 12px',
          }}
        >
          {query.trim().length >= 2 && (
            <CodeSearchResults
              state={codeSearch}
              onPick={(r, line) => setCodeTarget({
                kind: r.kind, id: r.id, name: r.name, title: r.title, lang: r.lang, gotoLine: line,
                highlight: query.trim(),
              })}
            />
          )}
          {filteredGroups.map((group, idx) => {
            const open = openGroups[group.key];
            return (
              <div key={group.key} style={{ marginTop: idx === 0 ? 0 : 8 }}>
                <GroupHeader
                  group={group.key}
                  label={group.label}
                  open={open}
                  onToggle={() =>
                    setOpenGroups((p) => ({ ...p, [group.key]: !p[group.key] }))
                  }
                />
                {open && (
                  <div style={{ marginTop: 2 }}>
                    {group.loading && group.items.length === 0 && (
                      <div
                        style={{
                          paddingInlineStart: 24,
                          color: 'var(--text-placeholder)',
                          fontSize: 13,
                          lineHeight: '20px',
                          height: 24,
                        }}
                      >
                        {t('common.loading')}
                      </div>
                    )}
                    {!group.loading && group.items.length === 0 && (
                      <div
                        style={{
                          paddingInlineStart: 24,
                          color: 'var(--text-placeholder)',
                          fontSize: 13,
                          lineHeight: '20px',
                          height: group.key === 'plugin-files' && pluginFilesError ? undefined : 24,
                          whiteSpace: 'normal',
                        }}
                      >
                        {group.key === 'plugin-files' && pluginFilesError
                          ? pluginFilesError
                          : query.trim()
                            ? t('siteTree.noMatches')
                            : t(`siteTree.groupEmpty.${GROUP_I18N[group.key]}`)}
                      </div>
                    )}
                    {group.items.map((leaf) => {
                      const leafOpen = !!openLeaves[leaf.id];
                      const hasSections = !!(leaf.sections && leaf.sections.length > 0);
                      const isLeafSelected = selection?.leafId === leaf.id && !selection?.sectionId;
                      return (
                        <div key={leaf.id}>
                          <LeafRow
                            label={leaf.label}
                            open={leafOpen}
                            selected={isLeafSelected}
                            hasSections={hasSections}
                            /* Plugin Files is a flat list (no nested file
                               children the way Snippets/Components have) —
                               the language glyph goes straight on the
                               top-level row, replacing the otherwise-inert
                               expand chevron. */
                            icon={group.key === 'plugin-files' ? pluginFileIcon(leaf.label) : undefined}
                            onToggle={() =>
                              setOpenLeaves((p) => ({ ...p, [leaf.id]: !p[leaf.id] }))
                            }
                            onSelect={() => selectGuarded({ group: group.key, leafId: leaf.id })}
                          />
                          {leafOpen && hasSections && (
                            <div>
                              {leaf.sections!.map((sec) => {
                                const isSecSel =
                                  selection?.leafId === leaf.id &&
                                  selection?.sectionId === sec.id;
                                /* Sub-row icon resolution. Snippets +
                                   Components both surface real code files
                                   as sub-rows, so they get the matching
                                   brand glyph (HTML5 / CSS3 / JS / PHP)
                                   to read like a VSCode file tree. Pages
                                   keep the default database-01 — their
                                   sub-rows are page regions, not files. */
                                const sectionIcon = group.key === 'snippets'
                                  ? (() => {
                                      const snippetId = Number(leaf.id.replace(/^snippet:/, ''));
                                      const meta = snippets.find((s) => s.id === snippetId);
                                      const lang = meta?.language || 'php';
                                      /* 20px — large enough that the
                                         brand glyph (PHP / JS / CSS) is
                                         clearly readable in the tree,
                                         matching the row's text size. */
                                      return lang === 'php' ? <IconPhp size={20} />
                                        : lang === 'javascript' ? <IconJs size={20} />
                                        : <IconCss size={20} />;
                                    })()
                                  : group.key === 'components'
                                  ? (sec.id === 'html' ? <IconHtml size={20} />
                                     : sec.id === 'css'  ? <IconCss size={20} />
                                     : sec.id === 'js'   ? <IconJs size={20} />
                                     : undefined)
                                  : undefined;
                                return (
                                  <SectionRow
                                    key={sec.id}
                                    label={sec.label}
                                    selected={isSecSel}
                                    icon={sectionIcon}
                                    onSelect={() =>
                                      selectGuarded({
                                        group: group.key,
                                        leafId: leaf.id,
                                        sectionId: sec.id,
                                      })
                                    }
                                  />
                                );
                              })}
                            </div>
                          )}
                        </div>
                      );
                    })}
                  </div>
                )}
              </div>
            );
          })}
        </div>
      </div>

      {/* ── Vertical resizer — drag to change rail width.
           Only interactive in Code mode (drag disabled in Visual). In
           Visual mode the splitter renders as a plain 1px separator
           with no cursor hint and no mousedown handler, so the rail
           stays locked at DEFAULT_RAIL_PCT.
           4px hit area centred over the 1px visible separator so the
           cursor target is comfortable even though the line itself is
           thin. */}
      <div
        role={isDragEnabled ? 'separator' : undefined}
        aria-orientation={isDragEnabled ? 'vertical' : undefined}
        onMouseDown={isDragEnabled ? (e: React.MouseEvent) => {
          if (!containerRef.current) return;
          const rect = containerRef.current.getBoundingClientRect();
          if (rect.width <= 0) return;
          /* startPct mirrors effectiveRailPct's clamp so the first
             mousemove delta is applied from the divider's rendered
             position. Without this, a stored railPct outside [MIN, MAX]
             would make the first frame snap into the clamp. */
          const startPct = Math.max(MIN_RAIL_PCT, Math.min(MAX_RAIL_PCT, railPct));
          dragOriginRef.current = {
            startX: e.clientX,
            startPct,
            rectWidth: rect.width,
          };
          isDraggingRef.current = true;
          if (railPct !== startPct) setRailPct(startPct);
          /* Suppress text selection + force the resize cursor across the
             whole document during the drag — otherwise mousing over text
             mid-drag changes the cursor + risks selecting random copy. */
          document.body.style.cursor = 'col-resize';
          document.body.style.userSelect = 'none';
        } : undefined}
        style={{
          width: isDragEnabled ? 4 : 1,
          marginInlineStart: isDragEnabled ? -1 : 0,
          marginInlineEnd: isDragEnabled ? -1 : 0,
          cursor: isDragEnabled ? 'col-resize' : 'default',
          flexShrink: 0,
          borderInlineStart: '1px solid var(--border-composer)',
          borderInlineEnd: isDragEnabled ? '1px solid transparent' : undefined,
          backgroundColor: 'transparent',
          zIndex: 1,
        }}
      />

      {/* ── Right pane — breadcrumb + content viewer ───────────────── */}
      <div
        style={{
          /* Takes the remaining horizontal space after the rail + splitter.
             flex:1 plus minWidth:0 lets the preview shrink rather than
             pushing horizontal scroll on the parent. */
          flex: '1 1 0',
          minWidth: 0,
          display: 'flex',
          flexDirection: 'column',
          minHeight: 0,
          /* Anchor for the code-search overlay (CodeTargetView) which covers
             the whole right pane when a search result is opened. */
          position: 'relative',
        }}
      >
        {/* Code-search result opened from the tree — full-pane overlay showing
            that widget/snippet file scrolled to the matched line. */}
        {codeTarget && (
          <CodeTargetView target={codeTarget} onClose={() => setCodeTarget(null)} />
        )}
        {pendingLeave && (
          <UnsavedChangesToast
            message={translate('code.editor.discardConfirmLeave')}
            onKeep={() => setPendingLeave(null)}
            onDiscard={() => {
              const run = pendingLeave;
              codeDirtyRef.current = false;
              setPendingLeave(null);
              run();
            }}
          />
        )}
        {/* Top strip — Figma 5733:2540 / 5865:24051 right pane.
           Verbatim Figma geometry (Rectangle 346913182 + layout coords):
             - Pane width 669, header 50 tall, padding 12L / 12R, 9 vert
             - Visual mode: 12 pad + breadcrumb pill 561 + 8 gap + Code 76 + 12 pad
             - Code mode:   12 pad + HTML 121 + 4 + CSS 71 + 4 + JS 111
                            + spacer + Visual 82 + 12 pad
           (= 12+561+8+76+12 = 669; matches right pane width exactly.)
           In Code mode there's NO breadcrumb — the chips REPLACE it.
           Background: Rectangle 346913182 fills B3-DM (var(--surface-canvas)) — the
           header is DARKER than the panel body (B3.5-DM), so the pill's
           B5-DM (var(--surface-composer)) fill reads clearly against it. */}
        <div
          style={{
            display: 'flex',
            alignItems: 'center',
            gap: 8,
            height: 50,
            padding: '9px 12px',
            borderBottom: '1px solid var(--border-composer)',
            backgroundColor: 'var(--surface-canvas)',
            boxSizing: 'border-box',
          }}
        >
          {effectiveMode === 'visual' ? (
            /* Breadcrumb pill — Figma 5846:24018: file-04 + selection
               label, content centered within the 561-wide B5-DM pill
               (file-04 + "Homepage" sit at x=1501 inside the bg starting
               at x=1263, ≈ centered). */
            <div
              style={{
                display: 'flex',
                alignItems: 'center',
                justifyContent: 'center',
                gap: 6,
                flex: '1 1 auto',
                height: 32,
                padding: '0 10px',
                borderRadius: 6,
                backgroundColor: 'var(--surface-composer)',
                color: 'var(--G1-DM)',
                fontFamily: FONT,
                fontWeight: 500,
                fontSize: 13,
                lineHeight: '16px',
                boxSizing: 'border-box',
                overflow: 'hidden',
              }}
            >
              <IconFile color="var(--G1-DM)" />
              <span
                style={{
                  whiteSpace: 'nowrap',
                  overflow: 'hidden',
                  textOverflow: 'ellipsis',
                }}
              >
                {selected ? selected.label : t('siteTree.nothingSelected')}
              </span>
            </div>
          ) : isSnippetSelected && selected ? (
            /* Snippet in (forced) Code mode — show only the matching
               language chip (PHP / JS / CSS). No HTML/Twig chip and no
               toggle between languages since a snippet is one file. */
            (() => {
              const snippetId = Number(selected.id.replace(/^snippet:/, ''));
              const meta = snippets.find((s) => s.id === snippetId);
              const lang = meta?.language || 'php';
              const icon = lang === 'php' ? <IconPhp /> : lang === 'javascript' ? <IconJs /> : <IconCss />;
              const labelText = lang === 'php' ? 'PHP' : lang === 'javascript' ? 'JavaScript' : 'CSS';
              const width = lang === 'javascript' ? 111 : 71;
              return (
                <div style={{ display: 'flex', alignItems: 'center', gap: 4, flex: '0 0 auto' }}>
                  <LangChip active width={width} onClick={() => { /* one lang per snippet */ }}>
                    {icon}
                    <span>{labelText}</span>
                  </LangChip>
                </div>
              );
            })()
          ) : isPluginFileSelected && selected ? (
            /* Plugin file in (forced) Code mode — the file's own path, not
               a language chip: a flat list of real files has no per-entry
               "language" the way a DB row does, and the path is what
               disambiguates same-named files across the tree. */
            <div
              style={{
                display: 'flex',
                alignItems: 'center',
                gap: 6,
                flex: '1 1 auto',
                height: 32,
                padding: '0 10px',
                borderRadius: 6,
                backgroundColor: 'var(--B5-DM)',
                color: 'var(--G1-DM)',
                fontFamily: FONT,
                fontWeight: 500,
                fontSize: 13,
                lineHeight: '16px',
                boxSizing: 'border-box',
                overflow: 'hidden',
              }}
            >
              {pluginFileIcon(selected.label)}
              <span style={{ whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' }}>
                {selected.label}
              </span>
            </div>
          ) : (
            /* Code mode lang chips — Figma 5876:919 / 5876:927 / (third
               rect) hold the chip bgs at widths 121 / 71 / 111. Active
               chip uses B6-DM bg (darker — reads "selected" against
               B3.5-DM neighbours), inactive uses B3.5-DM. 4px gap between
               chips, all flex-shrink:0 so the row never collapses. */
            <div style={{ display: 'flex', alignItems: 'center', gap: 4, flex: '0 1 auto', minWidth: 0 }}>
              <LangChip
                active={codeLang === 'html'}
                width={121}
                onClick={() => guardLeave(() => setCodeLang('html'))}
              >
                <IconHtml />
                <span>HTML / Twig</span>
              </LangChip>
              <LangChip
                active={codeLang === 'css'}
                width={71}
                onClick={() => guardLeave(() => setCodeLang('css'))}
              >
                <IconCss />
                <span>CSS</span>
              </LangChip>
              <LangChip
                active={codeLang === 'js'}
                width={111}
                onClick={() => guardLeave(() => setCodeLang('js'))}
              >
                <IconJs />
                <span>JavaScript</span>
              </LangChip>
            </div>
          )}
          {/* Spacer pushes the Visual/Code toggle to the right edge in
             Code mode (chips are flex:0 0 auto, so they don't grow). In
             Visual mode the breadcrumb pill needs ALL the remaining width
             — rendering a flex:1 spacer here would split that space 50/50
             with the pill, leaving an empty band on the right. */}
          {effectiveMode === 'code' && <div style={{ flex: 1 }} />}
          {/* Visual / Code toggle — Figma 5856:24031 + 5870:901 (radius 8).
              Hidden entirely for code-only selections (snippets + components
              — neither has a meaningful visual preview) so the right-pane
              header just shows the language chip instead. */}
          {!isCodeOnlySelected && (
          <button
            type="button"
            data-styled
            className="ewb-stree-code"
            onClick={() => guardLeave(() => setMode((m) => (m === 'visual' ? 'code' : 'visual')))}
            style={{
              display: 'inline-flex',
              alignItems: 'center',
              justifyContent: 'center',
              gap: 6,
              /* Figma 5856:24031 (Code, 76 wide) / 5865:24161 (Visual,
                 82 wide). Both 32 tall, 8px radius.
                 Fill is fill_ZK50XD = #1B2534 — a deep blue-teal that
                 reads as the right-pane action color (NOT B5-DM gray —
                 the Code chip is the only accent surface in the header).
                 flex-shrink:0 so chips never squeeze the toggle out. */
              flex: '0 0 auto',
              width: mode === 'visual' ? 76 : 82,
              height: 32,
              padding: 0,
              backgroundColor: 'var(--row-active)',
              border: 'none',
              borderRadius: 8,
              color: 'var(--text-body)',
              fontFamily: FONT,
              fontWeight: 500,
              fontSize: 13,
              lineHeight: '16px',
              cursor: 'pointer',
            }}
          >
            {mode === 'visual' ? (
              <>
                <IconCodeChip /> {t('siteTree.modeCode')}
              </>
            ) : (
              <>
                <IconEye /> {t('siteTree.modeVisual')}
              </>
            )}
          </button>
          )}
        </div>

        {/* Body — live page preview (iframe) when the selection has a URL,
            otherwise the section outline (for stub leaves with no URL yet)
            or an empty-state hint. Iframe is keyed on the URL so picking
            a different page swaps src cleanly without leaving the prior
            page's bg lingering. */}
        <div
          style={{
            flex: 1,
            minHeight: 0,
            overflow: 'hidden',
            position: 'relative',
            /* Right-pane body — Figma Rectangle 346913164 fills B3.5-DM
               (var(--surface-canvas)). Sits BELOW the B3-DM header strip so the page
               preview surface reads slightly lighter than the header
               (the iframe will overpaint this once mounted; this colour
               only shows during load + at the iframe edges). */
            backgroundColor: 'var(--surface-canvas)',
          }}
        >
          {effectiveMode === 'code' ? (
            /* Snippets and plugin files render their own raw source via
               SnippetView / PluginFileView; a whole-page selection with
               on-page widgets composes and edits them via ComposedPageView;
               everything else (a widget/component row, or a page with no
               widgets) falls back to CodeView. */
            isSnippetSelected && selected ? (
              (() => {
                const snippetId = Number(selected.id.replace(/^snippet:/, ''));
                const meta = snippets.find((s) => s.id === snippetId);
                return (
                  <SnippetView
                    key={selected.id}
                    snippetId={snippetId}
                    language={meta?.language || 'php'}
                    onDirtyChange={onCodeDirtyChange}
                  />
                );
              })()
            ) : isPluginFileSelected && selected ? (
              <PluginFileView key={selected.id} path={selected.label} onDirtyChange={onCodeDirtyChange} />
            ) : showComposedPage && selected ? (
              <ComposedPageView key={selected.id} pageWidgets={selectedPageWidgets} lang={codeLang} onDirtyChange={onCodeDirtyChange} />
            ) : (
              <CodeView lang={codeLang} url={selected?.url} widget={selectedWidget ?? selectedComponentWidget} onDirtyChange={onCodeDirtyChange} />
            )
          ) : selected?.url ? (
            /* key={selected.id} (NOT url) forces a fresh mount on every
               leaf change — including switches between two Components that
               share the same homepage URL. Without this, clicking from one
               Component row to another leaves the iframe untouched (URL
               didn't change), so the user sees no visible response and
               thinks the click did nothing. The remount also resets the
               PreviewIframe's `ready` state so the admin-bar / scrollbar
               CSS gets re-injected fresh for the new selection.

               `scrollToSection` is the user-clicked sub-row id (header,
               hero, services, …). PreviewIframe uses it to scroll the
               loaded page to the matching region after onLoad fires. We
               key only by leaf id so changing the section does NOT remount
               the iframe — it just re-runs the scroll effect, which is
               instant and preserves the loaded page state. */
            <PreviewIframe
              key={selected.id}
              url={selected.url}
              label={selected.label}
              scrollToSection={selection?.sectionId}
              onSectionsExtracted={(sections) => {
                setSectionsByLeaf((prev) => ({ ...prev, [selected.id]: sections }));
              }}
            />
          ) : !selected ? (
            <div style={{ padding: '20px 24px', color: 'var(--text-placeholder)', fontSize: 14, lineHeight: '22px' }}>
              {t('siteTree.pickPrompt')}
            </div>
          ) : (
            <div className="ewb-stree-scroll" style={{ padding: '20px 24px', overflowY: 'auto', height: '100%' }}>
              <div
                style={{
                  color: 'var(--text-body)',
                  fontSize: 16,
                  fontWeight: 500,
                  lineHeight: '24px',
                  marginBottom: 12,
                }}
              >
                {selected.label}
              </div>
              {selected.sections && selected.sections.length > 0 && (
                <>
                  <div
                    style={{
                      color: 'var(--G1-DM)',
                      fontSize: 14,
                      lineHeight: '22px',
                      marginBottom: 16,
                    }}
                  >
                    {t('siteTree.sectionsInItem')}
                  </div>
                  {selected.sections.map((sec) => (
                    <div
                      key={sec.id}
                      style={{
                        display: 'flex',
                        alignItems: 'center',
                        gap: 8,
                        height: 28,
                        color: 'var(--text-muted)',
                        fontSize: 14,
                      }}
                    >
                      <span style={{ color: 'var(--G1-DM)', display: 'inline-flex' }}>
                        <IconDatabase />
                      </span>
                      {sec.label}
                    </div>
                  ))}
                </>
              )}
            </div>
          )}
        </div>
      </div>
    </div>
  );
}


/* PreviewIframe — wraps the selected page in an iframe and KEEPS IT
   HIDDEN until the WP admin bar has been killed via injected CSS. Without
   this gate the admin bar paints for ~1 frame after `onLoad` fires (when
   we inject the hide rules) and the user sees a black-strip flash that
   then disappears — the "blink and then hidden" UX bug.

   Same-origin requirement: chat and preview both served from the WP host,
   so contentDocument is reachable. If the document is cross-origin (e.g.
   user previewing an off-site URL) we still flip ready=true on load so
   the iframe surfaces — the admin bar wouldn't be there anyway. */
/* Locate an element inside the iframe document that matches the section
   id the user clicked (e.g. "hero", "footer", "services"). Tries multiple
   selector strategies in order from most-specific to most-permissive:
     1. exact id match (`#hero`)
     2. tag fast-path (header/footer → `<header>` / `<footer>`)
     3. WordPress block selectors (data attributes from Gutenberg)
     4. case-insensitive partial match on id/class
     5. headings whose text contains the section label
   Returns null if nothing matches — the scroll is then a no-op. */
export function findSectionElement(doc: Document, sectionId: string): HTMLElement | null {
  /* Gutenberg WPOS widget handle: `gb:<slug>:<instance>`.
     A widget shows up under several class variants depending on which
     wrapper rendered it:
       • `.wp-block-wpcursor-ewb-<slug>` — WP-core auto-generated wrapper
         on every dynamic block; uses the block-name verbatim (dashes).
       • `.ewb-widget-<slug>`            — GutenbergRegistry wrapper; uses
         the RAW widget name from the registry, so dashes in the block
         name become underscores (e.g. block `ks-hero` → class
         `ewb-widget-ks_hero`). Try both spellings.
     The Nth match (per the per-slug index in the handle) is the target. */
  if (/^sec:\d+$/.test(sectionId)) {
    return contentSectionElements(doc)[Number(sectionId.slice(4))] ?? null;
  }
  if (sectionId.startsWith('gb:')) {
    const parts = sectionId.slice(3).split(':');
    const slug = parts.slice(0, -1).join(':') || parts[0];
    const idx = Number(parts[parts.length - 1]);
    if (slug) {
      const cleanSlug = slug.replace(/[^a-zA-Z0-9_-]/g, '');
      const underscoreSlug = cleanSlug.replace(/-/g, '_');
      const selectors = [
        ...blockWrapperSelectors(cleanSlug),
        `.ewb-widget-${underscoreSlug}`,
        `.ewb-widget-${cleanSlug}`,
      ];
      for (const sel of selectors) {
        try {
          const matches = doc.querySelectorAll<HTMLElement>(sel);
          const pick = matches[Number.isFinite(idx) && idx >= 0 ? idx : 0] || matches[0];
          if (pick) return pick;
        } catch { /* invalid selector — try next */ }
      }
    }
  }
  /* Elementor wraps each widget in `<div data-id="<element_id>">`. Pages-tab
     sub-rows use that element_id when the page is Elementor-built. */
  try {
    const byDataId = doc.querySelector<HTMLElement>(`[data-id="${sectionId.replace(/"/g, '\\"')}"]`);
    if (byDataId) return byDataId;
  } catch { /* invalid selector — fall through to the canonical-id path */ }
  const id = sectionId.toLowerCase();
  const exact = doc.getElementById(id);
  if (exact) return exact;
  if (id === 'header') {
    const h = doc.querySelector<HTMLElement>('header, .site-header, [class*="header" i]');
    if (h) return h;
  }
  if (id === 'footer') {
    const f = doc.querySelector<HTMLElement>('footer, .site-footer, [class*="footer" i]');
    if (f) return f;
  }
  const block = doc.querySelector<HTMLElement>(`[data-block-name*="${id}" i], [data-slug*="${id}" i]`);
  if (block) return block;
  const partial = doc.querySelector<HTMLElement>(`[id*="${id}" i], [class*="${id}" i]`);
  if (partial) return partial;
  /* Heading text fallback — useful when section names map to actual
     h1/h2/h3 copy on the page ("Services", "FAQs"). */
  const headings = Array.from(doc.querySelectorAll<HTMLElement>('h1, h2, h3'));
  for (const h of headings) {
    if ((h.textContent || '').toLowerCase().includes(id)) return h;
  }
  return null;
}


/** Shared REST root + nonce resolver — same pattern useSiteCodeFiles.ts uses. */
function siteTreeRestConfig(): { restBase: string; nonce: string } {
  const cfg = window.wposConfig ?? window.wpchatNext;
  const restBase = cfg?.restUrl?.replace(/\/wp-json\/.*$/, '/wp-json') || '';
  return { restBase, nonce: cfg?.nonce || '' };
}

interface SnippetRevisionMeta {
  id: number;
  /** Absent for widget revisions (RevisionRepository's widget table has no
   *  content_hash column — it snapshots the whole widget row, not one
   *  content string). Never rendered, only used by callers to dedupe. */
  content_hash?: string;
  created_by: number | null;
  created_by_name: string | null;
  created_at: string;
  // (created_at is a UTC "YYYY-MM-DD HH:MM:SS" string — see formatRevisionTime)
}

/** Revision timestamps arrive as UTC without a zone marker; show them in the
 *  viewer's local time instead of a bare UTC string. */
function formatRevisionTime(createdAt: string): string {
  const d = new Date(createdAt.replace(' ', 'T') + 'Z');
  return Number.isNaN(d.getTime()) ? createdAt : d.toLocaleString();
}

/** Version-history flyout, shared shape for snippets, plugin files, and
 *  widget/component templates — each caller supplies its own list/restore
 *  REST calls. */
function VersionsFlyout({
  loading,
  revisions,
  error,
  restoringId,
  onRestore,
  onClose,
}: {
  loading: boolean;
  revisions: SnippetRevisionMeta[];
  error: string | null;
  restoringId: number | null;
  onRestore: (id: number) => void;
  onClose: () => void;
}) {
  /* Handoff sub-permission site-tree.edit: browsing stays, saving and restoring can be withheld. */
  const { t } = useT();
  const canEditCode = useSubPermission('site-tree.edit');
  return (
    <div
      style={{
        position: 'absolute',
        top: 0,
        insetInlineEnd: 0,
        bottom: 0,
        width: 280,
        backgroundColor: 'var(--B3-DM)',
        borderInlineStart: '1px solid var(--B6-DM)',
        display: 'flex',
        flexDirection: 'column',
        zIndex: 2,
      }}
    >
      <div
        style={{
          display: 'flex',
          alignItems: 'center',
          justifyContent: 'space-between',
          padding: '10px 12px',
          borderBottom: '1px solid var(--B6-DM)',
          color: 'var(--G3-DM)',
          fontSize: 13,
          fontWeight: 600,
        }}
      >
        <span>{t('code.editor.versions')}</span>
        <button
          type="button"
          onClick={onClose}
          aria-label={t('common.close')}
          style={{ background: 'transparent', border: 'none', color: 'var(--G1-DM)', cursor: 'pointer', fontSize: 16, lineHeight: 1 }}
        >
          &times;
        </button>
      </div>
      <div style={{ flex: 1, overflowY: 'auto', padding: 8 }}>
        {loading && <div style={{ padding: 8, color: 'var(--G1-DM)', fontSize: 12 }}>{t('common.loading')}</div>}
        {error && <div style={{ padding: 8, color: '#e5484d', fontSize: 12 }}>{error}</div>}
        {!loading && !error && revisions.length === 0 && (
          <div style={{ padding: 8, color: 'var(--G1-DM)', fontSize: 12 }}>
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
              borderBottom: '1px solid var(--B6-DM)',
            }}
          >
            <div style={{ minWidth: 0 }}>
              <div style={{ color: 'var(--G2-DM)', fontSize: 12, whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' }}>
                {formatRevisionTime(r.created_at)}
              </div>
              {r.created_by_name && (
                <div style={{ color: 'var(--G0-DM)', fontSize: 11 }}>{r.created_by_name}</div>
              )}
            </div>
            <button
              type="button"
              onClick={() => onRestore(r.id)}
              disabled={restoringId !== null || !canEditCode}
              style={{
                flexShrink: 0,
                padding: '4px 8px',
                fontSize: 12,
                borderRadius: 4,
                border: '1px solid var(--B6-DM)',
                background: 'var(--B5-DM)',
                color: 'var(--G2-DM)',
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

/* SnippetView — editable Monaco editor for the selected snippet's code.
   Snippets aren't pages so they can't be iframe-previewed; instead we
   fetch their raw code from /wpcursor-ewb/v2/snippets/{id} and render it
   with VSCode-grade syntax highlighting (same Monaco singleton as the
   page Source view + ArtifactPanel).

   Editable (unlike CodeViewerPanel's read-only viewer, and unlike this
   panel's own CodeView for pages/components): a snippet is a single DB
   row with a real REST update endpoint and no rendered/derived form, so
   "save this back" is unambiguous — there's no live page markup a save
   here could accidentally clobber. Every save snapshots the prior code
   into the file_revisions table first (SnippetEndpoints::updateSnippet),
   so a bad edit can always be rolled back via the Versions flyout. */
function SnippetView({ snippetId, language, gotoLine, highlight, onDirtyChange }: { snippetId: number; language: 'php' | 'javascript' | 'css'; gotoLine?: number; highlight?: string; onDirtyChange?: (dirty: boolean) => void }) {
  /* Handoff sub-permission site-tree.edit: browsing stays, saving and restoring can be withheld. */
  const { t } = useT();
  const canEditCode = useSubPermission('site-tree.edit');
  const containerRef = React.useRef<HTMLDivElement>(null);
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const editorRef = React.useRef<any>(null);
  const [code, setCode] = React.useState<string | null>(null);
  const [error, setError] = React.useState<string | null>(null);
  const [monacoReady, setMonacoReady] = React.useState<boolean>(
    () => Boolean((window as unknown as { monaco?: unknown }).monaco),
  );
  const [dirty, setDirty] = React.useState(false);
  const [saving, setSaving] = React.useState(false);
  const [saveError, setSaveError] = React.useState<string | null>(null);
  const [saveOk, setSaveOk] = React.useState(false);
  const savedCodeRef = React.useRef<string | null>(null);
  React.useEffect(() => { onDirtyChange?.(dirty); }, [dirty, onDirtyChange]);

  const [showVersions, setShowVersions] = React.useState(false);
  const [revisions, setRevisions] = React.useState<SnippetRevisionMeta[]>([]);
  const [revisionsLoading, setRevisionsLoading] = React.useState(false);
  const [revisionsError, setRevisionsError] = React.useState<string | null>(null);
  const [restoringId, setRestoringId] = React.useState<number | null>(null);

  /* Boot Monaco (singleton — shared with CodeView + ArtifactPanel). */
  React.useEffect(() => {
    if (monacoReady) return;
    let cancelled = false;
    loadMonaco()
      .then(() => { if (!cancelled) setMonacoReady(true); })
      .catch((e) => { if (!cancelled) setError(String(e?.message || e)); });
    return () => { cancelled = true; };
  }, [monacoReady]);

  /* Fetch the snippet's code on mount / id change. */
  React.useEffect(() => {
    let cancelled = false;
    const { restBase, nonce } = siteTreeRestConfig();
    if (!restBase) { setError(translate('code.editor.restUnavailable')); return; }
    setCode(null);
    setError(null);
    setDirty(false);
    setSaveError(null);
    setShowVersions(false);
    fetch(`${restBase}/${REST_NS_EWB_V2}/snippets/${snippetId}`, {
      headers: { 'X-WP-Nonce': nonce },
      credentials: 'same-origin',
    })
      .then((r) => r.ok ? r.json() : Promise.reject(new Error(`HTTP ${r.status}`)))
      .then((data: { code?: string }) => {
        if (cancelled) return;
        const initial = data.code || '// (empty snippet)';
        savedCodeRef.current = initial;
        setCode(initial);
      })
      .catch((e) => { if (!cancelled) setError(String(e?.message || e)); });
    return () => { cancelled = true; };
  }, [snippetId]);

  /* Wire the editor once Monaco + code are both ready. Editable — dirty
     tracking compares the live buffer against the last-saved snapshot. */
  React.useEffect(() => {
    if (!monacoReady || code === null || !containerRef.current) return;
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const monaco = (window as any).monaco;
    if (!editorRef.current) {
      // Code reads left-to-right even in an RTL admin.
      containerRef.current.dir = 'ltr';
      editorRef.current = monaco.editor.create(containerRef.current, {
        value: code,
        language,
        /* The app's theme, not always dark. Monaco's theme is GLOBAL: creating
           an editor with 'wpos-dark' switched every editor on the page to
           dark, so opening anything in the Site tree put its code on black in
           light mode. useTheme keeps it in step when the user toggles. */
        theme: wposMonacoTheme(),
        readOnly: false,
        automaticLayout: true,
        minimap: { enabled: false },
        scrollBeyondLastLine: false,
        fontSize: 13,
        lineNumbers: 'on',
        renderLineHighlight: 'none',
        wordWrap: 'on',
        padding: { top: 12, bottom: 12 },
      });
      editorRef.current.onDidChangeModelContent(() => {
        const v = editorRef.current?.getValue();
        setDirty(v !== savedCodeRef.current);
        setSaveOk(false);
      });
    } else {
      editorRef.current.setValue(code);
      const model = editorRef.current.getModel();
      if (model) monaco.editor.setModelLanguage(model, language);
    }
  }, [monacoReady, code, language]);

  /* Jump to a line and highlight the matched term when opened from a
     code-search result. */
  React.useEffect(() => {
    if (!monacoReady || code === null || !editorRef.current) return;
    if (!gotoLine || gotoLine < 1) return;
    revealAndHighlight(editorRef.current, gotoLine, highlight);
  }, [monacoReady, code, gotoLine, highlight]);

  React.useEffect(() => () => {
    if (editorRef.current) { editorRef.current.dispose(); editorRef.current = null; }
  }, []);

  const save = React.useCallback(() => {
    if (!editorRef.current || saving) return;
    const value = editorRef.current.getValue();
    const { restBase, nonce } = siteTreeRestConfig();
    if (!restBase) { setSaveError(translate('code.editor.restUnavailable')); return; }
    setSaving(true);
    setSaveError(null);
    fetch(`${restBase}/${REST_NS_EWB_V2}/snippets/${snippetId}`, {
      method: 'PUT',
      headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({ code: value }),
    })
      .then(async (r) => {
        const data = await r.json().catch(() => ({}));
        if (!r.ok || data?.success === false) {
          throw new Error(data?.error || data?.message || `HTTP ${r.status}`);
        }
        return data;
      })
      .then(() => {
        savedCodeRef.current = value;
        setDirty(false);
        setSaveOk(true);
        window.setTimeout(() => setSaveOk(false), 2000);
      })
      .catch((e) => setSaveError(String(e?.message || e)))
      .finally(() => setSaving(false));
  }, [snippetId, saving]);

  const loadRevisions = React.useCallback(() => {
    const { restBase, nonce } = siteTreeRestConfig();
    if (!restBase) { setRevisionsError(translate('code.editor.restUnavailable')); return; }
    setRevisionsLoading(true);
    setRevisionsError(null);
    fetch(`${restBase}/${REST_NS_EWB_V2}/snippets/${snippetId}/revisions`, {
      headers: { 'X-WP-Nonce': nonce },
      credentials: 'same-origin',
    })
      .then((r) => r.ok ? r.json() : Promise.reject(new Error(`HTTP ${r.status}`)))
      .then((data: { revisions?: SnippetRevisionMeta[] }) => setRevisions(data.revisions || []))
      .catch((e) => setRevisionsError(String(e?.message || e)))
      .finally(() => setRevisionsLoading(false));
  }, [snippetId]);

  const toggleVersions = () => {
    setShowVersions((v) => {
      const next = !v;
      if (next) loadRevisions();
      return next;
    });
  };

  const restore = React.useCallback((revisionId: number) => {
    const { restBase, nonce } = siteTreeRestConfig();
    if (!restBase) return;
    setRestoringId(revisionId);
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
        savedCodeRef.current = restored;
        setCode(restored);
        setDirty(false);
        setShowVersions(false);
        loadRevisions();
      })
      .catch((e) => setRevisionsError(String(e?.message || e)))
      .finally(() => setRestoringId(null));
  }, [snippetId, loadRevisions]);

  if (error) {
    return (
      <div style={{ position: 'absolute', inset: 0, padding: 16, color: 'var(--G1-DM)', fontSize: 13 }}>
        {t('siteTree.snippetLoadFailed', { error: String(error) })}
      </div>
    );
  }

  return (
    <div style={{ position: 'absolute', inset: 0, backgroundColor: 'var(--surface-composer)', display: 'flex', flexDirection: 'column' }}>
      <div
        style={{
          flexShrink: 0,
          display: 'flex',
          alignItems: 'center',
          justifyContent: 'flex-end',
          gap: 8,
          height: 36,
          padding: '0 10px',
          borderBottom: '1px solid var(--B6-DM)',
          backgroundColor: 'var(--B3-DM)',
        }}
      >
        {dirty && <span style={{ color: '#dba617', fontSize: 12 }}>{t('code.editor.unsavedChanges')}</span>}
        {saveOk && !dirty && <span style={{ color: '#5DB473', fontSize: 12 }}>{t('code.editor.saved')}</span>}
        {saveError && <span style={{ color: '#e5484d', fontSize: 12 }}>{saveError}</span>}
        <button
          type="button"
          onClick={toggleVersions}
          aria-label={t('code.editor.versions')}
          aria-pressed={showVersions}
          title={t('code.editor.versions')}
          style={{
            width: 24,
            height: 24,
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'center',
            padding: 0,
            borderRadius: 4,
            border: 'none',
            background: showVersions ? 'var(--B6-DM)' : 'transparent',
            color: 'var(--G2-DM)',
            cursor: 'pointer',
          }}
        >
          <IconVersionsGlyph />
        </button>
        <button
          type="button"
          onClick={save}
          disabled={!dirty || saving || !canEditCode}
          aria-label={saving ? t('common.saving') : t('common.save')}
          title={saving ? t('common.saving') : t('common.save')}
          style={{
            width: 24,
            height: 24,
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'center',
            padding: 0,
            borderRadius: 4,
            border: 'none',
            background: 'transparent',
            color: !dirty || saving ? 'var(--G0-DM)' : '#5DB473',
            cursor: !dirty || saving ? 'default' : 'pointer',
          }}
        >
          <IconSaveGlyph />
        </button>
      </div>
      <div style={{ flex: 1, position: 'relative' }}>
        <div ref={containerRef} style={{ position: 'absolute', inset: 0 }} />
        {(!monacoReady || code === null) && (
          <CookingLoader caption={t('siteTree.loadingCode')} style={{ position: 'absolute', inset: 0 }} />
        )}
        {showVersions && (
          <VersionsFlyout
            loading={revisionsLoading}
            revisions={revisions}
            error={revisionsError}
            restoringId={restoringId}
            onRestore={restore}
            onClose={() => setShowVersions(false)}
          />
        )}
      </div>
    </div>
  );
}

/** Monaco language id for a plugin file, by extension. */
function pluginFileLanguage(path: string): string {
  const ext = path.split('.').pop()?.toLowerCase() || '';
  switch (ext) {
    case 'php': return 'php';
    case 'js': case 'jsx': return 'javascript';
    case 'ts': case 'tsx': return 'typescript';
    case 'css': return 'css';
    case 'scss': return 'scss';
    case 'json': return 'json';
    case 'md': return 'markdown';
    case 'html': case 'twig': return 'html';
    default: return 'plaintext';
  }
}

/* PluginFileView — editable Monaco editor for a real on-disk plugin file,
   the Plugin Files group's counterpart to SnippetView. Backed by
   FileEditorEndpoints (src/Rest/FileEditorEndpoints.php) rather than a DB
   row: saves carry a base_hash so a save based on a stale copy is refused
   (409) instead of silently clobbering a concurrent edit, PHP saves are
   lint-checked server-side before they touch disk, and every save
   snapshots the previous content into the same file_revisions table
   SnippetView's Versions flyout reads (just keyed by path instead of
   "snippet:{id}"). */
function PluginFileView({ path, onDirtyChange }: { path: string; onDirtyChange?: (dirty: boolean) => void }) {
  /* Handoff sub-permission site-tree.edit: browsing stays, saving and restoring can be withheld. */
  const { t } = useT();
  const canEditCode = useSubPermission('site-tree.edit');
  const containerRef = React.useRef<HTMLDivElement>(null);
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const editorRef = React.useRef<any>(null);
  const [code, setCode] = React.useState<string | null>(null);
  const [error, setError] = React.useState<string | null>(null);
  const [monacoReady, setMonacoReady] = React.useState<boolean>(
    () => Boolean((window as unknown as { monaco?: unknown }).monaco),
  );
  const [dirty, setDirty] = React.useState(false);
  const [saving, setSaving] = React.useState(false);
  const [saveError, setSaveError] = React.useState<string | null>(null);
  const [saveOk, setSaveOk] = React.useState(false);
  const savedCodeRef = React.useRef<string | null>(null);
  React.useEffect(() => { onDirtyChange?.(dirty); }, [dirty, onDirtyChange]);
  const baseHashRef = React.useRef<string | null>(null);

  const [showVersions, setShowVersions] = React.useState(false);
  const [revisions, setRevisions] = React.useState<SnippetRevisionMeta[]>([]);
  const [revisionsLoading, setRevisionsLoading] = React.useState(false);
  const [revisionsError, setRevisionsError] = React.useState<string | null>(null);
  const [restoringId, setRestoringId] = React.useState<number | null>(null);

  const language = pluginFileLanguage(path);

  React.useEffect(() => {
    if (monacoReady) return;
    let cancelled = false;
    loadMonaco()
      .then(() => { if (!cancelled) setMonacoReady(true); })
      .catch((e) => { if (!cancelled) setError(String(e?.message || e)); });
    return () => { cancelled = true; };
  }, [monacoReady]);

  React.useEffect(() => {
    let cancelled = false;
    const { restBase, nonce } = siteTreeRestConfig();
    if (!restBase) { setError(translate('code.editor.restUnavailable')); return; }
    setCode(null);
    setError(null);
    setDirty(false);
    setSaveError(null);
    setShowVersions(false);
    fetch(`${restBase}/${REST_NS_EWB_V2}/file-editor/file?path=${encodeURIComponent(path)}`, {
      headers: { 'X-WP-Nonce': nonce },
      credentials: 'same-origin',
    })
      .then(async (r) => {
        const data = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(data?.message || `HTTP ${r.status}`);
        return data as { content?: string; content_hash?: string };
      })
      .then((data) => {
        if (cancelled) return;
        const initial = data.content ?? '';
        savedCodeRef.current = initial;
        baseHashRef.current = data.content_hash ?? null;
        setCode(initial);
      })
      .catch((e) => { if (!cancelled) setError(String(e?.message || e)); });
    return () => { cancelled = true; };
  }, [path]);

  React.useEffect(() => {
    if (!monacoReady || code === null || !containerRef.current) return;
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const monaco = (window as any).monaco;
    if (!editorRef.current) {
      // Code reads left-to-right even in an RTL admin.
      containerRef.current.dir = 'ltr';
      editorRef.current = monaco.editor.create(containerRef.current, {
        value: code,
        language,
        /* The app's theme, not always dark. Monaco's theme is GLOBAL: creating
           an editor with 'wpos-dark' switched every editor on the page to
           dark, so opening anything in the Site tree put its code on black in
           light mode. useTheme keeps it in step when the user toggles. */
        theme: wposMonacoTheme(),
        readOnly: false,
        automaticLayout: true,
        minimap: { enabled: false },
        scrollBeyondLastLine: false,
        fontSize: 13,
        lineNumbers: 'on',
        renderLineHighlight: 'none',
        wordWrap: 'on',
        padding: { top: 12, bottom: 12 },
      });
      editorRef.current.onDidChangeModelContent(() => {
        const v = editorRef.current?.getValue();
        setDirty(v !== savedCodeRef.current);
        setSaveOk(false);
      });
    } else {
      editorRef.current.setValue(code);
      const model = editorRef.current.getModel();
      if (model) monaco.editor.setModelLanguage(model, language);
    }
  }, [monacoReady, code, language]);

  React.useEffect(() => () => {
    if (editorRef.current) { editorRef.current.dispose(); editorRef.current = null; }
  }, []);

  const save = React.useCallback(() => {
    if (!editorRef.current || saving) return;
    const value = editorRef.current.getValue();
    const { restBase, nonce } = siteTreeRestConfig();
    if (!restBase) { setSaveError(translate('code.editor.restUnavailable')); return; }
    setSaving(true);
    setSaveError(null);
    fetch(`${restBase}/${REST_NS_EWB_V2}/file-editor/file`, {
      method: 'PUT',
      headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({ path, content: value, base_hash: baseHashRef.current }),
    })
      .then(async (r) => {
        const data = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(data?.message || `HTTP ${r.status}`);
        return data as { content_hash?: string };
      })
      .then((data) => {
        savedCodeRef.current = value;
        baseHashRef.current = data.content_hash ?? baseHashRef.current;
        setDirty(false);
        setSaveOk(true);
        window.setTimeout(() => setSaveOk(false), 2000);
      })
      .catch((e) => setSaveError(String(e?.message || e)))
      .finally(() => setSaving(false));
  }, [path, saving]);

  const loadRevisions = React.useCallback(() => {
    const { restBase, nonce } = siteTreeRestConfig();
    if (!restBase) { setRevisionsError(translate('code.editor.restUnavailable')); return; }
    setRevisionsLoading(true);
    setRevisionsError(null);
    fetch(`${restBase}/${REST_NS_EWB_V2}/file-editor/file/revisions?path=${encodeURIComponent(path)}`, {
      headers: { 'X-WP-Nonce': nonce },
      credentials: 'same-origin',
    })
      .then((r) => r.ok ? r.json() : Promise.reject(new Error(`HTTP ${r.status}`)))
      .then((data: { revisions?: SnippetRevisionMeta[] }) => setRevisions(data.revisions || []))
      .catch((e) => setRevisionsError(String(e?.message || e)))
      .finally(() => setRevisionsLoading(false));
  }, [path]);

  const toggleVersions = () => {
    setShowVersions((v) => {
      const next = !v;
      if (next) loadRevisions();
      return next;
    });
  };

  /* restoreRevision only hands back {path, content_hash, restored_from} —
     the content itself is re-fetched afterward rather than threaded
     through the restore response, keeping the two REST contracts (save
     vs. restore) symmetric with FileEditorEndpoints' own shape. */
  const restore = React.useCallback((revisionId: number) => {
    const { restBase, nonce } = siteTreeRestConfig();
    if (!restBase) return;
    setRestoringId(revisionId);
    fetch(`${restBase}/${REST_NS_EWB_V2}/file-editor/file/restore`, {
      method: 'POST',
      headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({ revision_id: revisionId }),
    })
      .then(async (r) => {
        const data = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(data?.message || `HTTP ${r.status}`);
      })
      .then(() => fetch(`${restBase}/${REST_NS_EWB_V2}/file-editor/file?path=${encodeURIComponent(path)}`, {
        headers: { 'X-WP-Nonce': nonce },
        credentials: 'same-origin',
      }))
      .then((r2) => r2.ok ? r2.json() : Promise.reject(new Error(`HTTP ${r2.status}`)))
      .then((data: { content?: string; content_hash?: string }) => {
        const restored = data.content ?? '';
        savedCodeRef.current = restored;
        baseHashRef.current = data.content_hash ?? null;
        setCode(restored);
        setDirty(false);
        setShowVersions(false);
        loadRevisions();
      })
      .catch((e) => setRevisionsError(String(e?.message || e)))
      .finally(() => setRestoringId(null));
  }, [path, loadRevisions]);

  if (error) {
    return (
      <div style={{ position: 'absolute', inset: 0, padding: 16, color: 'var(--G1-DM)', fontSize: 13 }}>
        {t('siteTree.fileLoadFailed', { path, error: String(error) })}
      </div>
    );
  }

  return (
    <div style={{ position: 'absolute', inset: 0, backgroundColor: 'var(--surface-composer)', display: 'flex', flexDirection: 'column' }}>
      <div
        style={{
          flexShrink: 0,
          display: 'flex',
          alignItems: 'center',
          justifyContent: 'flex-end',
          gap: 8,
          height: 36,
          padding: '0 10px',
          borderBottom: '1px solid var(--B6-DM)',
          backgroundColor: 'var(--B3-DM)',
        }}
      >
        {dirty && <span style={{ color: '#dba617', fontSize: 12 }}>{t('code.editor.unsavedChanges')}</span>}
        {saveOk && !dirty && <span style={{ color: '#5DB473', fontSize: 12 }}>{t('code.editor.saved')}</span>}
        {saveError && <span style={{ color: '#e5484d', fontSize: 12 }}>{saveError}</span>}
        <button
          type="button"
          onClick={toggleVersions}
          aria-label={t('code.editor.versions')}
          aria-pressed={showVersions}
          title={t('code.editor.versions')}
          style={{
            width: 24,
            height: 24,
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'center',
            padding: 0,
            borderRadius: 4,
            border: 'none',
            background: showVersions ? 'var(--B6-DM)' : 'transparent',
            color: 'var(--G2-DM)',
            cursor: 'pointer',
          }}
        >
          <IconVersionsGlyph />
        </button>
        <button
          type="button"
          onClick={save}
          disabled={!dirty || saving || !canEditCode}
          aria-label={saving ? t('common.saving') : t('common.save')}
          title={saving ? t('common.saving') : t('common.save')}
          style={{
            width: 24,
            height: 24,
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'center',
            padding: 0,
            borderRadius: 4,
            border: 'none',
            background: 'transparent',
            color: !dirty || saving ? 'var(--G0-DM)' : '#5DB473',
            cursor: !dirty || saving ? 'default' : 'pointer',
          }}
        >
          <IconSaveGlyph />
        </button>
      </div>
      <div style={{ flex: 1, position: 'relative' }}>
        <div ref={containerRef} style={{ position: 'absolute', inset: 0 }} />
        {(!monacoReady || code === null) && (
          <CookingLoader caption={t('siteTree.loadingCode')} style={{ position: 'absolute', inset: 0 }} />
        )}
        {showVersions && (
          <VersionsFlyout
            loading={revisionsLoading}
            revisions={revisions}
            error={revisionsError}
            restoringId={restoringId}
            onRestore={restore}
            onClose={() => setShowVersions(false)}
          />
        )}
      </div>
    </div>
  );
}

function PreviewIframe({
  url,
  label,
  scrollToSection,
  onSectionsExtracted,
}: {
  url: string;
  label: string;
  scrollToSection?: string;
  /** Fires once after iframe load with the sections this page actually
   *  has (subset of the canonical 8). Parent uses it to populate the
   *  tree leaf's sub-rows. */
  onSectionsExtracted?: (sections: Array<{ id: string; label: string }>) => void;
}) {
  const { t } = useT();
  const [ready, setReady] = React.useState(false);
  const iframeRef = React.useRef<HTMLIFrameElement>(null);
  const wrapRef = React.useRef<HTMLDivElement>(null);
  /* Desktop viewport width fed to the iframe. The page renders at this
     width (desktop breakpoint), then the CSS transform scales it down to
     fit the pane horizontally so nothing is cut off. */
  const DESKTOP_VIEWPORT_WIDTH = 1280;
  /* Scale = panel width / DESKTOP_VIEWPORT_WIDTH, clamped to ≤1.
     Recomputed on every resize. 1 means the pane is wide enough to show
     1:1; smaller values shrink the desktop render to fit. */
  const [scale, setScale] = React.useState(1);
  React.useEffect(() => {
    const wrap = wrapRef.current;
    if (!wrap) return;
    const update = () => {
      const w = wrap.clientWidth;
      if (w <= 0) return;
      setScale(Math.min(1, w / DESKTOP_VIEWPORT_WIDTH));
    };
    update();
    const ro = new ResizeObserver(update);
    ro.observe(wrap);
    return () => ro.disconnect();
  }, []);
  /* Real page height in iframe-pixel units (unscaled). Drives the iframe
     element's `height` so we don't leave empty black space below the
     actual content. Default 100/scale% so the iframe still covers the
     pane vertically before the first measurement lands. */
  const [contentHeight, setContentHeight] = React.useState<number | null>(null);
  /* Re-measure scrollHeight on every content change so async loads
     (images, fonts, late-bound JS) don't leave the iframe undersized. */
  React.useEffect(() => {
    if (!ready) return;
    const frame = iframeRef.current;
    if (!frame) return;
    let ro: ResizeObserver | null = null;
    const measure = () => {
      try {
        const doc = frame.contentDocument;
        if (!doc) return;
        const h = Math.max(
          doc.documentElement.scrollHeight,
          doc.body?.scrollHeight ?? 0,
        );
        if (h > 0) setContentHeight(h);
      } catch { /* cross-origin — leave height as the percentage fallback */ }
    };
    measure();
    try {
      const doc = frame.contentDocument;
      if (doc?.body) {
        ro = new ResizeObserver(measure);
        ro.observe(doc.body);
      }
    } catch { /* ignore */ }
    return () => { ro?.disconnect(); };
  }, [ready]);
  /* Tracks the element we last highlighted so we can clear its outline
     before applying a new one (otherwise switching sections would leave
     multiple highlighted rings stacked on the page). */
  const lastHighlightRef = React.useRef<HTMLElement | null>(null);

  /* Re-scroll + highlight whenever the section selection changes (also
     fires once on initial ready=true flip via the dependency on `ready`).
     Doesn't remount the iframe — just walks the already-loaded document. */
  React.useEffect(() => {
    if (!ready) return;
    const frame = iframeRef.current;
    if (!frame) return;
    try {
      const doc = frame.contentDocument;
      if (!doc) return;
      /* Clear previous highlight before applying a new one. */
      if (lastHighlightRef.current) {
        lastHighlightRef.current.style.outline = '';
        lastHighlightRef.current.style.outlineOffset = '';
        lastHighlightRef.current.style.boxShadow = '';
        lastHighlightRef.current.style.transition = '';
        lastHighlightRef.current = null;
      }
      if (!scrollToSection) return;
      const el = findSectionElement(doc, scrollToSection);
      if (!el) return;
      el.scrollIntoView({ behavior: 'smooth', block: 'start' });
      /* Bright accent outline so the cue is visible on BOTH light theme
         backgrounds (white hero sections) and dark ones (footers). The
         previous #1B2534 nearly disappeared on dark surfaces. Inset
         shadow guarantees visibility even when a parent uses
         overflow:hidden and clips the outline. transition keeps the
         appearance smooth as the user clicks between sections. */
      el.style.outline = '3px solid #3D8BFD';
      el.style.outlineOffset = '-3px';
      el.style.boxShadow =
        '0 0 0 3px #3D8BFD inset, 0 0 0 8px rgba(61, 139, 253, 0.25) inset';
      el.style.transition = 'outline-color 120ms, box-shadow 120ms';
      lastHighlightRef.current = el;
    } catch { /* cross-origin or sandbox lock — silent */ }
  }, [ready, scrollToSection]);

  /* Documents already prepared — the early reveal below and the real `load`
     both call prepareFrame, and each document is prepared once. */
  const preparedDocsRef = React.useRef(new WeakSet<Document>());
  const prepareFrame = React.useCallback(() => {
    const frame = iframeRef.current;
    try {
      const doc = frame?.contentDocument;
      if (doc) {
        if (preparedDocsRef.current.has(doc)) return;
        preparedDocsRef.current.add(doc);
        /* WordPress admin-bar suppression — three layers:
             1. Drop WP's `#admin-bar-inline-css` (the inline style
                that sets `html { margin-top: 32px !important }` —
                `!important` from inline beats any normal CSS).
             2. Remove the `#wpadminbar` node + `.admin-bar` /
                `.wp-toolbar` classes and any inline marginTop on
                <html>. This wins against bar flashes on reload
                and on in-iframe link navigation (each new doc
                is prepared again).
             3. Inject our own `<style>` as defence-in-depth in
                case a theme/plugin re-injects the bar via JS
                after the initial parse. */
        const pruneAdminBar = () => {
          try {
            doc.getElementById('admin-bar-inline-css')?.remove();
            doc.getElementById('wpadminbar')?.remove();
            doc.documentElement.classList.remove('admin-bar', 'wp-toolbar');
            doc.body?.classList.remove('admin-bar');
            if (doc.documentElement.style.marginTop) {
              doc.documentElement.style.marginTop = '';
            }
          } catch { /* fresh-doc race — swallow */ }
        };
        pruneAdminBar();

        if (!doc.querySelector('#ewb-stree-hide-adminbar')) {
          const style = doc.createElement('style');
          style.id = 'ewb-stree-hide-adminbar';
          style.textContent = `
            #wpadminbar { display: none !important; }
            html { margin-top: 0 !important; padding-top: 0 !important; }
            html.admin-bar, body.admin-bar { margin-top: 0 !important; padding-top: 0 !important; }
            html[style*="margin-top"] { margin-top: 0 !important; }
            /* Hide the iframe's scrollbar — wheel/touch scrolling still
               works, but the visual bar is removed so the preview reads
               as a clean canvas without the WP admin chrome leaking in. */
            html, body { scrollbar-width: none !important; -ms-overflow-style: none !important; }
            html::-webkit-scrollbar, body::-webkit-scrollbar,
            *::-webkit-scrollbar { display: none !important; width: 0 !important; height: 0 !important; }
          `;
          (doc.head || doc.documentElement).appendChild(style);
        }

        /* A couple of timed passes for the inline <style>/classes WP adds
           after DOMContentLoaded — the !important sheet above already hides
           any late bar. Not a subtree MutationObserver: one that mutates the
           DOM it watches is how the main preview once froze the plugin. */
        window.setTimeout(pruneAdminBar, 400);
        window.setTimeout(pruneAdminBar, 1500);

        /* Hide the iframe + reshow the CookingLoader the moment
           the user navigates inside the preview (clicking a link
           or pressing Cmd+R inside the iframe). Without this the
           fresh WordPress page paints with its admin bar visible
           for a few hundred ms BEFORE pruneAdminBar can run on it —
           the user sees the WP strip flash. The new document is
           prepared again and flips ready back. */
        try {
          const win = frame?.contentWindow;
          if (win) {
            const hideOnUnload = () => setReady(false);
            win.addEventListener('beforeunload', hideOnUnload);
            win.addEventListener('pagehide', hideOnUnload);
          }
        } catch { /* cross-origin — silent */ }

        /* Tell the parent which of the canonical 8 sections this
           page actually has so the tree shows only those rows. */
        if (onSectionsExtracted) {
          onSectionsExtracted(extractSectionsFromDoc(doc));
        }
      }
    } catch { /* cross-origin or sandbox lock — silent */ }
    setReady(true);
  }, [onSectionsExtracted]);

  /* Reveal the page as soon as its document is parsed, like the Preview tab —
     not at `load`, which waits for every image, font and third-party script
     and kept "Cooking preview" up for many seconds on a slow host. Images
     keep streaming in underneath, as in a normal tab. */
  React.useEffect(() => {
    if (ready) return;
    const timer = window.setInterval(() => {
      try {
        const frame = iframeRef.current;
        const doc = frame?.contentDocument;
        const href = frame?.contentWindow?.location?.href;
        if (!doc || !href || href === 'about:blank') return;
        if (preparedDocsRef.current.has(doc)) return; // the page being left
        if (doc.readyState === 'loading' || !doc.body || doc.body.childElementCount === 0) return;
        window.clearInterval(timer);
        prepareFrame();
      } catch {
        window.clearInterval(timer); // cross-origin: only `load` can tell us
      }
    }, 120);
    return () => window.clearInterval(timer);
  }, [ready, prepareFrame]);

  return (
    <div
      ref={wrapRef}
      style={{
        position: 'absolute',
        inset: 0,
        backgroundColor: 'var(--surface-canvas)',
        /* overflowX hides the sub-pixel overshoot from the 1280px →
           scaled-down iframe so no horizontal scrollbar appears.
           overflowY:auto lets the user wheel-scroll through long pages
           — the iframe's own scrollbar is hidden via injected CSS, so
           this wrapper scrollbar is the only vertical control. */
        /* No wrapper scroll — the iframe is sized to the pane's viewport and
           scrolls its content INTERNALLY (like the Preview tab). This gives the
           page a real, scrollable viewport so scroll / IntersectionObserver /
           ScrollTrigger entrance animations actually fire as the user scrolls,
           instead of the page being rendered as one tall, non-scrolling iframe
           where those triggers never run and animated content stays hidden. */
        overflowX: 'hidden',
        overflowY: 'hidden',
      }}
    >
      <iframe
        ref={iframeRef}
        src={url}
        title={t('siteTree.previewTitle', { label })}
        referrerPolicy="no-referrer"
        sandbox="allow-same-origin allow-scripts allow-forms"
        onLoad={prepareFrame}
        style={{
          /* Iframe renders at full desktop width (1280px) — the page
             sees a desktop viewport and uses its desktop layout. CSS
             transform then scales it down to fit the pane horizontally
             so nothing is cut off. Height is the pane's viewport height
             (in unscaled iframe px = pane / scale) so the page scrolls
             INTERNALLY like the Preview tab — giving it a real scrollable
             viewport so entrance animations fire. (Previously this was the
             full measured scrollHeight, making one tall non-scrolling iframe
             where scroll-triggered animations never ran.) */
          width: DESKTOP_VIEWPORT_WIDTH,
          height: `${100 / scale}%`,
          border: 0,
          /* White like the Preview tab: a page whose theme sets no body
             background relies on the browser default white, not the panel. */
          backgroundColor: '#fff',
          display: 'block',
          transform: `scale(${scale})`,
          transformOrigin: 'top left',
          /* visibility (not display) so the iframe still loads + onLoad
             still fires while it's invisible. opacity also works but
             visibility is cheaper and doesn't trigger fade transitions.
             `undefined` — NOT 'visible' — for the ready state: the right
             panel keeps inactive tabs mounted under `visibility: hidden`,
             and an explicit 'visible' on a descendant OVERRIDES that, so
             this iframe kept painting over whichever tab was actually on
             screen. Leaving it unset inherits the hidden ancestor. */
          visibility: ready ? undefined : 'hidden',
        }}
      />
      {/* While the iframe is loading (and hidden), cover the panel with the
          shared CookingLoader so the user sees the same spinner UX they get
          in PagePreviewPanel — never a blank black screen. Unmounts the
          moment `ready` flips to true on onLoad. */}
      {!ready && (
        <CookingLoader style={{ position: 'absolute', inset: 0 }} />
      )}
    </div>
  );
}

/* CodeView — read-only source preview rendered with Monaco (the actual
   VSCode editor) loaded via the shared loader util. This gives us real
   VSCode syntax highlighting + folding + selection / find. Theme is
   `vs-dark`; language switches as the user toggles the chip row. */
/* Reveal a line in a Monaco editor and, when a search term is supplied,
   select its first occurrence on that line so the span is highlighted —
   Monaco's selection-highlight then marks the other occurrences too, like
   VS Code's "find in files" jump. Falls back to placing the cursor when the
   term isn't found on the line. */
// eslint-disable-next-line @typescript-eslint/no-explicit-any
function revealAndHighlight(editor: any, line: number, term?: string): void {
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const monaco = (window as any).monaco;
  const model = editor?.getModel?.();
  if (term && model && monaco) {
    const lineText = model.getLineContent(line) || '';
    const idx = lineText.toLowerCase().indexOf(term.toLowerCase());
    if (idx >= 0) {
      const range = new monaco.Range(line, idx + 1, line, idx + 1 + term.length);
      editor.setSelection(range);
      editor.revealRangeInCenter(range);
      return;
    }
  }
  editor.revealLineInCenter(line);
  editor.setPosition({ lineNumber: line, column: 1 });
}

/** Which REST sub-route + JSON body key a widget-template save uses, per language. */
function widgetSaveTarget(lang: 'html' | 'css' | 'js'): { route: string; bodyKey: string } {
  if (lang === 'css') return { route: 'css', bodyKey: 'css_template' };
  if (lang === 'js') return { route: 'js', bodyKey: 'js_template' };
  return { route: 'html', bodyKey: 'html_template' };
}

function CodeView({ lang, url, widget, gotoLine, highlight, onDirtyChange }: { lang: 'html' | 'css' | 'js'; url?: string; widget?: PageWidget | null; gotoLine?: number; highlight?: string; onDirtyChange?: (dirty: boolean) => void }) {
  /* Handoff sub-permission site-tree.edit: browsing stays, saving and restoring can be withheld. */
  const { t } = useT();
  const canEditCode = useSubPermission('site-tree.edit');
  const isWidget = !!widget;
  /* A widget present on the page but absent from the registry (id === null)
     is an orphan — it has no editable source, and we must NOT silently fall
     back to the full page source for it. */
  const orphanWidget = isWidget && widget!.id == null;
  const widgetId = isWidget && widget!.id != null ? widget!.id : undefined;
  /* Editable exactly when there's a real widget row behind the view — a
     registry widget's templates are a normal DB column with an existing
     save + revision API (WidgetEndpoints::updateWidgetHtml/Css/Js,
     .../revisions, .../rollback — the same routes the AI agent already
     uses). A whole PAGE has no such target: it's rendered theme output
     assembled from many sources, so there's nothing single to write back. */
  const editable = isWidget && widgetId != null;

  /* Exactly one source ever fetches. When a widget is selected we pass
     url=undefined to usePageSource (no page fetch); when no widget is
     selected we pass widgetId=undefined to useWidgetSource (no widget fetch).
     Both hooks stay unconditional (Rules of Hooks) but only the active one
     hits the network — so a selected widget never loads the whole page. */
  const page = usePageSource(isWidget ? undefined : url);
  const ws = useWidgetSource(widgetId);
  const { html, css, js, loading, error } = isWidget ? ws : page;

  /* Whether a real, loadable target is selected (a page URL, or a registry
     widget). Orphan widgets have nothing to load. Drives the loader + the
     value-push gate in the Monaco effects below. */
  const hasTarget = isWidget ? !orphanWidget : !!url;
  const isLoading = hasTarget && loading;

  const langBody = lang === 'html' ? html : lang === 'css' ? css : js;
  /* Empty per-widget templates are common (e.g. a static widget with no JS).
     Show a scoped placeholder rather than a blank editor. usePageSource
     already supplies its own "nothing found" defaults for pages. */
  const widgetEmptyComment =
    lang === 'css' ? '/* This widget has no CSS. */'
      : lang === 'js' ? '// This widget has no JavaScript.'
        : '<!-- This widget has no HTML/Twig. -->';

  /* Source content for the editor. While loading we leave the editor
     empty (don't push a `// Loading…` placeholder) — the CookingLoader
     overlay covers the editor during fetch so the user sees the same
     loader UX as the page preview. */
  const source =
    orphanWidget
      ? `// "${widget!.title || widget!.name}" isn't in the widget registry — no editable source.`
      : !hasTarget
        ? '// Select a page or widget to see its source.'
        : error
          ? `// Failed to load ${isWidget ? 'widget' : 'page'} source: ${error}`
          : (langBody || (isWidget ? widgetEmptyComment : langBody));
  /* Monaco's language IDs differ slightly from our chip keys. */
  const monacoLang = lang === 'js' ? 'javascript' : lang;
  const containerRef = React.useRef<HTMLDivElement>(null);
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const editorRef = React.useRef<any>(null);
  const [monacoReady, setMonacoReady] = React.useState<boolean>(
    () => Boolean((window as unknown as { monaco?: unknown }).monaco),
  );
  const [monacoFailed, setMonacoFailed] = React.useState<string | null>(null);

  /* Editing state — only meaningful when `editable`, but declared
     unconditionally (Rules of Hooks). The change listener is attached once,
     at editor creation, so it reads `editable`/`lang`/`widgetId` through
     refs kept current every render rather than closing over stale values. */
  const [dirty, setDirty] = React.useState(false);
  const [saving, setSaving] = React.useState(false);
  const [saveError, setSaveError] = React.useState<string | null>(null);
  const [saveOk, setSaveOk] = React.useState(false);
  const savedValueRef = React.useRef<string>('');
  const loadedKeyRef = React.useRef<string>('');
  React.useEffect(() => { onDirtyChange?.(dirty); }, [dirty, onDirtyChange]);
  const editableRef = React.useRef(editable);
  const langRef = React.useRef(lang);
  const widgetIdRef = React.useRef(widgetId);
  editableRef.current = editable;
  langRef.current = lang;
  widgetIdRef.current = widgetId;

  const [showVersions, setShowVersions] = React.useState(false);
  const [revisions, setRevisions] = React.useState<SnippetRevisionMeta[]>([]);
  const [revisionsLoading, setRevisionsLoading] = React.useState(false);
  const [revisionsError, setRevisionsError] = React.useState<string | null>(null);
  const [restoringId, setRestoringId] = React.useState<number | null>(null);

  /* Re-baseline dirty tracking whenever the selected widget or language
     chip changes (and its content has actually finished loading) — NOT on
     every `source` change, since save()/restore() below push a fresh
     `source` via ws.setSource() and handle their own baseline reset;
     re-triggering here too would just be redundant. */
  React.useEffect(() => {
    if (!editable || isLoading) return;
    savedValueRef.current = source;
    setDirty(false);
    setSaveError(null);
    setSaveOk(false);
    setShowVersions(false);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [widgetId, lang, isLoading, editable]);

  /* Boot Monaco once (singleton — shared with ArtifactPanel). */
  React.useEffect(() => {
    if (monacoReady) return;
    let cancelled = false;
    loadMonaco()
      .then(() => { if (!cancelled) setMonacoReady(true); })
      .catch((e) => { if (!cancelled) setMonacoFailed(String(e?.message || e)); });
    return () => { cancelled = true; };
  }, [monacoReady]);

  /* Create / update the editor. Container stays mounted across language +
     URL switches; we only swap the model value + language, never the DOM
     host, so the editor instance held in editorRef never points at a
     detached node. While the source is still being fetched (`loading`),
     we skip the value push so the editor doesn't flash placeholder text —
     the CookingLoader overlay sits on top until the source is ready. */
  React.useEffect(() => {
    if (!monacoReady || !containerRef.current) return;
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const monaco = (window as any).monaco;
    if (!editorRef.current) {
      // Code reads left-to-right even in an RTL admin.
      containerRef.current.dir = 'ltr';
      editorRef.current = monaco.editor.create(containerRef.current, {
        value: isLoading ? '' : source,
        language: monacoLang,
        /* The app's theme, not always dark. Monaco's theme is GLOBAL: creating
           an editor with 'wpos-dark' switched every editor on the page to
           dark, so opening anything in the Site tree put its code on black in
           light mode. useTheme keeps it in step when the user toggles. */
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
        smoothScrolling: true,
        padding: { top: 12, bottom: 12 },
      });
      /* Registered once, at creation — reads editable/lang/widgetId through
         refs (kept current every render, see above) rather than closing
         over this effect run's values, since the SAME editor instance is
         reused across widget/page switches (CodeView never remounts). A
         readOnly model still fires this on programmatic setValue() calls
         (only real keystrokes are blocked), so the editableRef guard is
         what keeps a page selection from being marked dirty when its
         source loads. */
      editorRef.current.onDidChangeModelContent(() => {
        if (!editableRef.current) return;
        const v = editorRef.current?.getValue();
        setDirty(v !== savedValueRef.current);
        setSaveOk(false);
      });
      return;
    }
    // Keep readOnly in sync — the same editor instance persists across a
    // page ↔ widget selection change, which flips `editable`.
    editorRef.current.updateOptions({ readOnly: !editable, domReadOnly: !editable });
    if (isLoading) return;
    // Equality guard: without it, ws.setSource() after a successful save
    // (below) recomputes `source` to the value we just wrote, and an
    // unconditional setValue() here would reset Monaco's undo stack right
    // after every save for no content change.
    /* A background refresh (tab regained focus, agent run finished) can hand
       back a fresh `source` for the SAME widget/language. If the user has
       unsaved edits in the editor, keep them instead of overwriting. */
    const loadKey = `${widgetIdRef.current ?? ''}|${langRef.current}`;
    const sameDoc = loadedKeyRef.current === loadKey;
    loadedKeyRef.current = loadKey;
    if (sameDoc && editableRef.current && editorRef.current.getValue() !== savedValueRef.current) {
      return;
    }
    if (editorRef.current.getValue() !== source) {
      // Re-baseline BEFORE the push: setValue fires the change listener
      // synchronously, and a stale baseline (previous component's source)
      // would flag the freshly loaded, untouched code as "Unsaved changes".
      if (editableRef.current) savedValueRef.current = source;
      editorRef.current.setValue(source);
      if (editableRef.current) setDirty(false);
    }
    const model = editorRef.current.getModel();
    if (model) monaco.editor.setModelLanguage(model, monacoLang);
  }, [monacoReady, source, monacoLang, isLoading, editable]);

  /* Jump to a specific line and highlight the matched term (used when opened
     from a code-search result). Runs after the source value is in place so
     the line exists. Selecting the match makes Monaco light up that span and
     — via its selection-highlight — the other occurrences too, like VS Code. */
  React.useEffect(() => {
    if (!monacoReady || !editorRef.current || isLoading) return;
    if (!gotoLine || gotoLine < 1) return;
    revealAndHighlight(editorRef.current, gotoLine, highlight);
  }, [monacoReady, isLoading, gotoLine, highlight, source]);

  /* Dispose on unmount only. */
  React.useEffect(() => () => {
    if (editorRef.current) { editorRef.current.dispose(); editorRef.current = null; }
  }, []);

  const save = React.useCallback(() => {
    if (!editable || widgetId == null || !editorRef.current || saving) return;
    const value = editorRef.current.getValue();
    const { restBase, nonce } = siteTreeRestConfig();
    if (!restBase) { setSaveError(translate('code.editor.restUnavailable')); return; }
    const { route, bodyKey } = widgetSaveTarget(lang);
    setSaving(true);
    setSaveError(null);
    fetch(`${restBase}/${REST_NS_EWB_V2}/widgets/${widgetId}/${route}`, {
      method: 'PUT',
      headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({ [bodyKey]: value }),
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
        setDirty(false);
        setSaveOk(true);
        window.setTimeout(() => setSaveOk(false), 2000);
        ws.setSource({
          html: lang === 'html' ? value : ws.html,
          css: lang === 'css' ? value : ws.css,
          js: lang === 'js' ? value : ws.js,
        });
      })
      .catch((e) => setSaveError(String(e?.message || e)))
      .finally(() => setSaving(false));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [editable, widgetId, lang, saving, ws.html, ws.css, ws.js]);

  const loadRevisions = React.useCallback(() => {
    if (widgetId == null) return;
    const { restBase, nonce } = siteTreeRestConfig();
    if (!restBase) { setRevisionsError(translate('code.editor.restUnavailable')); return; }
    setRevisionsLoading(true);
    setRevisionsError(null);
    fetch(`${restBase}/${REST_NS_EWB_V2}/widgets/${widgetId}/revisions`, {
      headers: { 'X-WP-Nonce': nonce },
      credentials: 'same-origin',
    })
      .then((r) => r.ok ? r.json() : Promise.reject(new Error(`HTTP ${r.status}`)))
      .then((data: { revisions?: SnippetRevisionMeta[] }) => setRevisions(data.revisions || []))
      .catch((e) => setRevisionsError(String(e?.message || e)))
      .finally(() => setRevisionsLoading(false));
  }, [widgetId]);

  const toggleVersions = () => {
    setShowVersions((v) => {
      const next = !v;
      if (next) loadRevisions();
      return next;
    });
  };

  /* rollback only reports success — unlike SnippetView/PluginFileView's
     restore, it never echoes the restored content back (it's a full-widget
     rollback, not one field), so a refetch of the widget is what actually
     repopulates the editor. */
  const restore = React.useCallback((revisionId: number) => {
    if (widgetId == null) return;
    const { restBase, nonce } = siteTreeRestConfig();
    if (!restBase) return;
    setRestoringId(revisionId);
    fetch(`${restBase}/${REST_NS_EWB_V2}/widgets/${widgetId}/rollback`, {
      method: 'POST',
      headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({ revision_id: revisionId }),
    })
      .then(async (r) => {
        const data = await r.json().catch(() => ({}));
        if (!r.ok || data?.success === false) {
          throw new Error(data?.error || data?.message || `HTTP ${r.status}`);
        }
      })
      .then(() => fetch(`${restBase}/${REST_NS_EWB_V2}/widgets/${widgetId}`, {
        headers: { 'X-WP-Nonce': nonce },
        credentials: 'same-origin',
      }))
      .then((r2) => r2.ok ? r2.json() : Promise.reject(new Error(`HTTP ${r2.status}`)))
      .then((data: { templates?: { html?: string; css?: string; js?: string } }) => {
        const t = data.templates ?? {};
        const fresh = { html: t.html ?? '', css: t.css ?? '', js: t.js ?? '' };
        ws.setSource(fresh);
        savedValueRef.current = fresh[lang];
        setDirty(false);
        setShowVersions(false);
        loadRevisions();
      })
      .catch((e) => setRevisionsError(String(e?.message || e)))
      .finally(() => setRestoringId(null));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [widgetId, lang, loadRevisions]);

  if (monacoFailed) {
    return (
      <div style={{ position: 'absolute', inset: 0, padding: 16, color: 'var(--G1-DM)', fontSize: 13 }}>
        {t('siteTree.editorLoadFailed', { error: String(monacoFailed) })}
      </div>
    );
  }

  /* Show the CookingLoader during BOTH phases that block real content:
       1. Monaco itself is still bootstrapping (AMD loader fetching)
       2. A page URL is selected and its source is in flight
     Same loader UI as the page preview so the two surfaces feel like one
     coherent loading state. */
  const showLoader = !monacoReady || isLoading;

  return (
    <div style={{ position: 'absolute', inset: 0, backgroundColor: 'var(--surface-composer)', display: 'flex', flexDirection: 'column' }}>
      {editable && (
        <div
          style={{
            flexShrink: 0,
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'flex-end',
            gap: 8,
            height: 36,
            padding: '0 10px',
            borderBottom: '1px solid var(--B6-DM)',
            backgroundColor: 'var(--B3-DM)',
          }}
        >
          {dirty && <span style={{ color: '#dba617', fontSize: 12 }}>{t('code.editor.unsavedChanges')}</span>}
          {saveOk && !dirty && <span style={{ color: '#5DB473', fontSize: 12 }}>{t('code.editor.saved')}</span>}
          {saveError && <span style={{ color: '#e5484d', fontSize: 12 }}>{saveError}</span>}
          <button
            type="button"
            onClick={toggleVersions}
            aria-label={t('code.editor.versions')}
            aria-pressed={showVersions}
            title={t('code.editor.versions')}
            style={{
              width: 24,
              height: 24,
              display: 'flex',
              alignItems: 'center',
              justifyContent: 'center',
              padding: 0,
              borderRadius: 4,
              border: 'none',
              background: showVersions ? 'var(--B6-DM)' : 'transparent',
              color: 'var(--G2-DM)',
              cursor: 'pointer',
            }}
          >
            <IconVersionsGlyph />
          </button>
          <button
            type="button"
            onClick={save}
            disabled={!dirty || saving || !canEditCode}
            aria-label={saving ? t('common.saving') : t('common.save')}
            title={saving ? t('common.saving') : t('common.save')}
            style={{
              width: 24,
              height: 24,
              display: 'flex',
              alignItems: 'center',
              justifyContent: 'center',
              padding: 0,
              borderRadius: 4,
              border: 'none',
              background: 'transparent',
              color: !dirty || saving ? 'var(--G0-DM)' : '#5DB473',
              cursor: !dirty || saving ? 'default' : 'pointer',
            }}
          >
            <IconSaveGlyph />
          </button>
        </div>
      )}
      <div style={{ flex: 1, position: 'relative' }}>
        <div ref={containerRef} style={{ position: 'absolute', inset: 0 }} />
        {showLoader && (
          <CookingLoader caption={t('siteTree.loadingCode')} style={{ position: 'absolute', inset: 0 }} />
        )}
        {editable && showVersions && (
          <VersionsFlyout
            loading={revisionsLoading}
            revisions={revisions}
            error={revisionsError}
            restoringId={restoringId}
            onRestore={restore}
            onClose={() => setShowVersions(false)}
          />
        )}
      </div>
    </div>
  );
}

/* ── Composed whole-page editor ──

   A page has no single stored source — it's assembled at render time from
   the theme wrapper, Elementor page data, and every widget placed on it.
   "Make the page editable" was resolved (explicit user choice, over the
   alternative of freezing a static HTML override that would silently stop
   reflecting future widget edits) as: show the page as its on-page widgets'
   RAW templates concatenated in page order, each one delimited by a marker
   comment carrying its widget id; edit inside a block and Save re-parses
   the buffer by those markers and PUTs each CHANGED block back to its own
   widget via the same /widgets/{id}/html|css|js routes CodeView already
   uses. Content outside a marker pair (or a moved/deleted marker) is never
   saved anywhere — silently dropping such an edit would be worse than not
   allowing it, so the intro comment says so up front and a save that can't
   find a widget's markers is refused rather than partially applied for it. */

interface ComposedSegment {
  widgetId: number;
  name: string;
  title: string;
  html: string;
  css: string;
  js: string;
}

const COMPOSED_INTRO_HTML =
  '<!-- This page is shown as its widgets\' raw templates, one block per widget, in page order.\n'
  + '     Edit INSIDE a "start/end" marker pair and Save — that block is written back to its own widget.\n'
  + '     Content outside any marker pair, or a moved/deleted marker, is NOT saved. -->\n\n';
const COMPOSED_INTRO_CSSJS =
  '/* This page is shown as its widgets\' raw templates, one block per widget, in page order.\n'
  + '   Edit INSIDE a "start/end" marker pair and Save — that block is written back to its own widget.\n'
  + '   Content outside any marker pair, or a moved/deleted marker, is NOT saved. */\n\n';

function composedDelim(lang: 'html' | 'css' | 'js', text: string): string {
  return lang === 'html' ? `<!-- ${text} -->` : `/* ${text} */`;
}

function segmentLabel(segment: ComposedSegment): string {
  return (segment.title || segment.name || `widget ${segment.widgetId}`).replace(/[\r\n]/g, ' ');
}

function buildComposedBuffer(lang: 'html' | 'css' | 'js', segments: ComposedSegment[]): string {
  const intro = lang === 'html' ? COMPOSED_INTRO_HTML : COMPOSED_INTRO_CSSJS;
  const blocks = segments.map((s) => {
    const body = lang === 'html' ? s.html : lang === 'css' ? s.css : s.js;
    const label = segmentLabel(s);
    return `${composedDelim(lang, `ewb-widget:${s.widgetId}:start — ${label}`)}\n${body}\n${composedDelim(lang, `ewb-widget:${s.widgetId}:end`)}`;
  });
  return intro + blocks.join('\n\n');
}

function escapeRegExp(s: string): string {
  return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

/** Extract one widget's current block content from an edited composed
 *  buffer, or null if its marker pair can't be found intact. Non-greedy up
 *  to the first (escaped) end-tag occurrence — simpler and safer than a
 *  negated character class, which breaks for the CSS/JS end tag (a
 *  star-slash): "not-star, star" back to back is an invalid
 *  double-quantifier in JS regex. */
function extractComposedSegment(buffer: string, lang: 'html' | 'css' | 'js', widgetId: number): string | null {
  const startTag = escapeRegExp(lang === 'html' ? '<!--' : '/*');
  const endTag = escapeRegExp(lang === 'html' ? '-->' : '*/');
  const startRe = new RegExp(`${startTag}\\s*ewb-widget:${widgetId}:start.*?${endTag}\\n?`);
  const endRe = new RegExp(`${startTag}\\s*ewb-widget:${widgetId}:end\\s*${endTag}`);
  const startMatch = buffer.match(startRe);
  if (!startMatch || startMatch.index === undefined) return null;
  const contentStart = startMatch.index + startMatch[0].length;
  const endMatch = buffer.slice(contentStart).match(endRe);
  if (!endMatch || endMatch.index === undefined) return null;
  return buffer.slice(contentStart, contentStart + endMatch.index).replace(/\n$/, '');
}

/**
 * Per-widget version history for the composed page editor — a flat list of
 * revisions doesn't make sense here (each block belongs to a DIFFERENT
 * widget with its own independent history), so this is a list of
 * collapsible per-widget sections, each lazily loading its own revisions
 * on first expand (same GET/POST rollback routes CodeView's single-widget
 * Versions button already uses).
 *
 * Restoring rewrites `segments` in the parent, which rebuilds the WHOLE
 * composed buffer and pushes it into the editor — that would silently
 * discard any unsaved edit sitting in a DIFFERENT widget's block. So a
 * restore is refused with a confirm() up front (before the rollback API
 * call, which is otherwise irreversible from here) whenever the page has
 * unsaved changes, regardless of which widget the edit was in.
 */
function ComposedVersionsFlyout({
  segments,
  hasUnsavedEdits,
  onRestored,
  onClose,
}: {
  segments: ComposedSegment[];
  hasUnsavedEdits: boolean;
  onRestored: (widgetId: number, templates: { html: string; css: string; js: string }) => void;
  onClose: () => void;
}) {
  /* Handoff sub-permission site-tree.edit: browsing stays, saving and restoring can be withheld. */
  const { t } = useT();
  const canEditCode = useSubPermission('site-tree.edit');
  const [openWidgetId, setOpenWidgetId] = React.useState<number | null>(null);
  const [revisionsByWidget, setRevisionsByWidget] = React.useState<Record<number, SnippetRevisionMeta[]>>({});
  const [loadingWidgetId, setLoadingWidgetId] = React.useState<number | null>(null);
  const [errorByWidget, setErrorByWidget] = React.useState<Record<number, string>>({});
  const [restoringId, setRestoringId] = React.useState<number | null>(null);

  const loadRevisions = React.useCallback((widgetId: number) => {
    const { restBase, nonce } = siteTreeRestConfig();
    if (!restBase) {
      setErrorByWidget((p) => ({ ...p, [widgetId]: translate('code.editor.restUnavailable') }));
      return;
    }
    setLoadingWidgetId(widgetId);
    setErrorByWidget((p) => { const n = { ...p }; delete n[widgetId]; return n; });
    fetch(`${restBase}/${REST_NS_EWB_V2}/widgets/${widgetId}/revisions`, {
      headers: { 'X-WP-Nonce': nonce },
      credentials: 'same-origin',
    })
      .then((r) => r.ok ? r.json() : Promise.reject(new Error(`HTTP ${r.status}`)))
      .then((data: { revisions?: SnippetRevisionMeta[] }) => {
        setRevisionsByWidget((p) => ({ ...p, [widgetId]: data.revisions || [] }));
      })
      .catch((e) => setErrorByWidget((p) => ({ ...p, [widgetId]: String(e?.message || e) })))
      .finally(() => setLoadingWidgetId((cur) => (cur === widgetId ? null : cur)));
  }, []);

  const toggle = (widgetId: number) => {
    setOpenWidgetId((cur) => {
      const next = cur === widgetId ? null : widgetId;
      if (next !== null && !revisionsByWidget[widgetId]) loadRevisions(widgetId);
      return next;
    });
  };

  const restore = (widgetId: number, revisionId: number) => {
    if (hasUnsavedEdits && !window.confirm(translate('siteTree.composed.restoreConfirm'))) {
      return;
    }
    const { restBase, nonce } = siteTreeRestConfig();
    if (!restBase) return;
    setRestoringId(revisionId);
    fetch(`${restBase}/${REST_NS_EWB_V2}/widgets/${widgetId}/rollback`, {
      method: 'POST',
      headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({ revision_id: revisionId }),
    })
      .then(async (r) => {
        const data = await r.json().catch(() => ({}));
        if (!r.ok || data?.success === false) {
          throw new Error(data?.error || data?.message || `HTTP ${r.status}`);
        }
      })
      // rollback only reports success — refetch to get the restored content, same as CodeView's own restore().
      .then(() => fetch(`${restBase}/${REST_NS_EWB_V2}/widgets/${widgetId}`, {
        headers: { 'X-WP-Nonce': nonce },
        credentials: 'same-origin',
      }))
      .then((r2) => r2.ok ? r2.json() : Promise.reject(new Error(`HTTP ${r2.status}`)))
      .then((data: { templates?: { html?: string; css?: string; js?: string } }) => {
        const t = data.templates ?? {};
        onRestored(widgetId, { html: t.html ?? '', css: t.css ?? '', js: t.js ?? '' });
        loadRevisions(widgetId);
      })
      .catch((e) => setErrorByWidget((p) => ({ ...p, [widgetId]: String(e?.message || e) })))
      .finally(() => setRestoringId(null));
  };

  return (
    <div
      style={{
        position: 'absolute',
        top: 0,
        insetInlineEnd: 0,
        bottom: 0,
        width: 320,
        backgroundColor: 'var(--B3-DM)',
        borderInlineStart: '1px solid var(--B6-DM)',
        display: 'flex',
        flexDirection: 'column',
        zIndex: 2,
      }}
    >
      <div
        style={{
          display: 'flex',
          alignItems: 'center',
          justifyContent: 'space-between',
          padding: '10px 12px',
          borderBottom: '1px solid var(--B6-DM)',
          color: 'var(--G3-DM)',
          fontSize: 13,
          fontWeight: 600,
        }}
      >
        <span>{t('siteTree.composed.versionsPerWidget')}</span>
        <button
          type="button"
          onClick={onClose}
          aria-label={t('common.close')}
          style={{ background: 'transparent', border: 'none', color: 'var(--G1-DM)', cursor: 'pointer', fontSize: 16, lineHeight: 1 }}
        >
          &times;
        </button>
      </div>
      <div style={{ flex: 1, overflowY: 'auto', padding: 8 }}>
        {segments.map((s) => {
          const open = openWidgetId === s.widgetId;
          const revisions = revisionsByWidget[s.widgetId];
          return (
            <div key={s.widgetId} style={{ marginBottom: 4 }}>
              <button
                type="button"
                onClick={() => toggle(s.widgetId)}
                style={{
                  width: '100%',
                  textAlign: 'start',
                  display: 'flex',
                  alignItems: 'center',
                  justifyContent: 'space-between',
                  padding: '6px 6px',
                  background: open ? 'var(--B5-DM)' : 'transparent',
                  border: 'none',
                  borderRadius: 4,
                  color: 'var(--G2-DM)',
                  fontSize: 12,
                  cursor: 'pointer',
                }}
              >
                <span style={{ overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{segmentLabel(s)}</span>
                <span style={{ flexShrink: 0, color: 'var(--G0-DM)' }}>{open ? '▾' : '▸'}</span>
              </button>
              {open && (
                <div style={{ paddingInlineStart: 8 }}>
                  {loadingWidgetId === s.widgetId && <div style={{ padding: 6, color: 'var(--G0-DM)', fontSize: 12 }}>{t('common.loading')}</div>}
                  {errorByWidget[s.widgetId] && <div style={{ padding: 6, color: '#e5484d', fontSize: 12 }}>{errorByWidget[s.widgetId]}</div>}
                  {revisions && revisions.length === 0 && (
                    <div style={{ padding: 6, color: 'var(--G0-DM)', fontSize: 12 }}>{t('siteTree.composed.noVersions')}</div>
                  )}
                  {(revisions || []).map((r) => (
                    <div
                      key={r.id}
                      style={{
                        display: 'flex',
                        alignItems: 'center',
                        justifyContent: 'space-between',
                        gap: 8,
                        padding: '6px 4px',
                        borderBottom: '1px solid var(--B6-DM)',
                      }}
                    >
                      <div style={{ minWidth: 0 }}>
                        <div style={{ color: 'var(--G2-DM)', fontSize: 11, whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' }}>
                          {formatRevisionTime(r.created_at)}
                        </div>
                        {r.created_by_name && (
                          <div style={{ color: 'var(--G0-DM)', fontSize: 10 }}>{r.created_by_name}</div>
                        )}
                      </div>
                      <button
                        type="button"
                        onClick={() => restore(s.widgetId, r.id)}
                        disabled={restoringId !== null || !canEditCode}
                        style={{
                          flexShrink: 0,
                          padding: '3px 6px',
                          fontSize: 11,
                          borderRadius: 4,
                          border: '1px solid var(--B6-DM)',
                          background: 'var(--B5-DM)',
                          color: 'var(--G2-DM)',
                          cursor: restoringId !== null ? 'default' : 'pointer',
                        }}
                      >
                        {restoringId === r.id ? t('code.editor.restoring') : t('code.editor.restore')}
                      </button>
                    </div>
                  ))}
                </div>
              )}
            </div>
          );
        })}
      </div>
    </div>
  );
}

/* Exported (unlike SnippetView/PluginFileView, kept file-local) — this is
   the one piece CodeViewerPanel.tsx shares rather than reimplements. The
   marker-based parse/save logic is subtle enough (see extractComposedSegment
   above — already had one real regex bug caught only by a standalone test)
   that duplicating it across two files would just be two places to
   independently get right and keep in sync. */
/** What a composed page's Save/Versions controls need to render — reported
 *  up via `onToolbarChange` so the SAME outer toolbar strip CodeViewerPanel
 *  already draws for every other file type (inline with the search bar, not
 *  a separate bar below it) can draw these too, instead of ComposedPageView
 *  keeping its own visually-disconnected header row. The underlying save
 *  logic and `showVersions` state stay right here — only the buttons move. */
export interface ComposedToolbarState {
  ready: boolean;
  dirty: boolean;
  saving: boolean;
  saveError: string | null;
  saveOk: boolean;
  showVersions: boolean;
  toggleVersions: () => void;
  save: () => void;
}

export function ComposedPageView({
  pageWidgets, lang, onToolbarChange, onDirtyChange,
}: {
  pageWidgets: PageWidget[];
  lang: 'html' | 'css' | 'js';
  onToolbarChange?: (state: ComposedToolbarState) => void;
  onDirtyChange?: (dirty: boolean) => void;
}) {
  /* Handoff sub-permission site-tree.edit: browsing stays, saving and restoring can be withheld. */
  const { t } = useT();
  const canEditCode = useSubPermission('site-tree.edit');
  const containerRef = React.useRef<HTMLDivElement>(null);
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const editorRef = React.useRef<any>(null);
  const [monacoReady, setMonacoReady] = React.useState<boolean>(
    () => Boolean((window as unknown as { monaco?: unknown }).monaco),
  );
  const [segments, setSegments] = React.useState<ComposedSegment[] | null>(null);
  const [orphanTitles, setOrphanTitles] = React.useState<string[]>([]);
  const [error, setError] = React.useState<string | null>(null);
  const [dirty, setDirty] = React.useState(false);
  React.useEffect(() => { onDirtyChange?.(dirty); }, [dirty, onDirtyChange]);
  const [saving, setSaving] = React.useState(false);
  const [saveError, setSaveError] = React.useState<string | null>(null);
  const [saveOk, setSaveOk] = React.useState(false);
  const [showVersions, setShowVersions] = React.useState(false);
  const savedBufferRef = React.useRef<string>('');
  const langRef = React.useRef(lang);
  langRef.current = lang;

  const widgetIdsKey = pageWidgets.map((w) => w.id ?? 'orphan').join(',');

  React.useEffect(() => {
    if (monacoReady) return;
    let cancelled = false;
    loadMonaco()
      .then(() => { if (!cancelled) setMonacoReady(true); })
      .catch((e) => { if (!cancelled) setError(String(e?.message || e)); });
    return () => { cancelled = true; };
  }, [monacoReady]);

  /* Fetch every on-page widget's templates in parallel, in page order.
     Orphan widgets (present on the page but not in the registry) are
     listed separately rather than silently dropped, so the composed view
     can say why a section is missing instead of just omitting it. */
  React.useEffect(() => {
    let cancelled = false;
    setSegments(null);
    setError(null);
    setDirty(false);
    setSaveError(null);
    setShowVersions(false);
    const registryWidgets = pageWidgets.filter((w): w is PageWidget & { id: number } => w.id != null);
    const orphans = pageWidgets.filter((w) => w.id == null).map((w) => w.title || w.name || translate('siteTree.untitled'));
    setOrphanTitles(orphans);

    Promise.all(registryWidgets.map((w) => fetchWidgetSource(w.id)))
      .then((results) => {
        if (cancelled) return;
        const built: ComposedSegment[] = registryWidgets.map((w, i) => ({
          widgetId: w.id,
          name: w.name || '',
          title: w.title || '',
          ...results[i],
        }));
        setSegments(built);
      })
      .catch((e) => { if (!cancelled) setError(String(e?.message || e)); });
    return () => { cancelled = true; };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [widgetIdsKey]);

  const buffer = segments === null ? null : buildComposedBuffer(lang, segments);

  /* Re-baseline whenever the buffer is freshly built from network/cache
     data (widget list changed, or lang chip switched) — matches the rest
     of this file's chip-switch behavior, which also doesn't guard against
     losing an unsaved edit on a chip click. */
  React.useEffect(() => {
    if (buffer === null) return;
    savedBufferRef.current = buffer;
    setDirty(false);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [buffer]);

  React.useEffect(() => {
    if (!monacoReady || buffer === null || !containerRef.current) return;
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const monaco = (window as any).monaco;
    const monacoLang = lang === 'js' ? 'javascript' : lang;
    if (!editorRef.current) {
      // Code reads left-to-right even in an RTL admin.
      containerRef.current.dir = 'ltr';
      editorRef.current = monaco.editor.create(containerRef.current, {
        value: buffer,
        language: monacoLang,
        /* The app's theme, not always dark. Monaco's theme is GLOBAL: creating
           an editor with 'wpos-dark' switched every editor on the page to
           dark, so opening anything in the Site tree put its code on black in
           light mode. useTheme keeps it in step when the user toggles. */
        theme: wposMonacoTheme(),
        readOnly: false,
        automaticLayout: true,
        minimap: { enabled: false },
        scrollBeyondLastLine: false,
        fontSize: 13,
        lineNumbers: 'on',
        renderLineHighlight: 'none',
        wordWrap: 'on',
        padding: { top: 12, bottom: 12 },
      });
      editorRef.current.onDidChangeModelContent(() => {
        const v = editorRef.current?.getValue();
        setDirty(v !== savedBufferRef.current);
        setSaveOk(false);
      });
      return;
    }
    if (editorRef.current.getValue() !== buffer) {
      editorRef.current.setValue(buffer);
    }
    const model = editorRef.current.getModel();
    if (model) monaco.editor.setModelLanguage(model, monacoLang);
  }, [monacoReady, buffer, lang]);

  React.useEffect(() => () => {
    if (editorRef.current) { editorRef.current.dispose(); editorRef.current = null; }
  }, []);

  const save = React.useCallback(() => {
    if (!editorRef.current || saving || segments === null) return;
    const currentBuffer = editorRef.current.getValue();
    const currentLang = langRef.current;

    const missing: string[] = [];
    const changed: Array<{ segment: ComposedSegment; value: string }> = [];
    for (const segment of segments) {
      const extracted = extractComposedSegment(currentBuffer, currentLang, segment.widgetId);
      if (extracted === null) {
        missing.push(segmentLabel(segment));
        continue;
      }
      const original = currentLang === 'html' ? segment.html : currentLang === 'css' ? segment.css : segment.js;
      if (extracted !== original) {
        changed.push({ segment, value: extracted });
      }
    }

    if (missing.length > 0) {
      setSaveError(translate('siteTree.composed.markersMissing', { names: missing.join(', ') }));
      return;
    }
    if (changed.length === 0) {
      setDirty(false);
      return;
    }

    setSaving(true);
    setSaveError(null);
    const { restBase, nonce } = siteTreeRestConfig();
    if (!restBase) { setSaveError(translate('code.editor.restUnavailable')); setSaving(false); return; }
    const { route, bodyKey } = widgetSaveTarget(currentLang);

    Promise.allSettled(
      changed.map(({ segment, value }) =>
        fetch(`${restBase}/${REST_NS_EWB_V2}/widgets/${segment.widgetId}/${route}`, {
          method: 'PUT',
          headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
          credentials: 'same-origin',
          body: JSON.stringify({ [bodyKey]: value }),
        })
          .then(async (r) => {
            const data = await r.json().catch(() => ({}));
            if (!r.ok || data?.success === false) {
              throw new Error(data?.error || data?.message || `HTTP ${r.status}`);
            }
            return { segment, value };
          }),
      ),
    ).then((results) => {
      const failed: string[] = [];
      const updatedSegments = segments.map((s) => ({ ...s }));
      results.forEach((r, i) => {
        const { segment, value } = changed[i];
        if (r.status === 'fulfilled') {
          const idx = updatedSegments.findIndex((s) => s.widgetId === segment.widgetId);
          if (idx !== -1) {
            if (currentLang === 'html') updatedSegments[idx].html = value;
            else if (currentLang === 'css') updatedSegments[idx].css = value;
            else updatedSegments[idx].js = value;
          }
          setWidgetSourceCacheEntry(segment.widgetId, {
            html: currentLang === 'html' ? value : segment.html,
            css: currentLang === 'css' ? value : segment.css,
            js: currentLang === 'js' ? value : segment.js,
          });
        } else {
          failed.push(`${segmentLabel(segment)} (${r.reason instanceof Error ? r.reason.message : String(r.reason)})`);
        }
      });

      setSegments(updatedSegments);
      if (failed.length > 0) {
        setSaveError(translate('siteTree.composed.partialSave', { saved: changed.length - failed.length, total: changed.length, failed: failed.join('; ') }));
      } else {
        setSaveOk(true);
        window.setTimeout(() => setSaveOk(false), 2000);
      }
      setSaving(false);
    });
  }, [saving, segments]);

  /* A restore from ComposedVersionsFlyout only touches ONE widget's
     templates; the buffer rebuild that follows (via the `segments` →
     `buffer` memo below) necessarily regenerates every OTHER widget's
     block too, from the same `segments` data — but since those weren't
     touched, their content is unchanged, so the rebuild is a no-op for
     them. The flyout itself is what blocks this when the page has unsaved
     edits (see its own docblock), since by the time this runs the
     rollback has already happened server-side. */
  const handleRestored = React.useCallback((widgetId: number, templates: { html: string; css: string; js: string }) => {
    setWidgetSourceCacheEntry(widgetId, templates);
    setSegments((prev) => prev === null ? prev : prev.map((s) => (s.widgetId === widgetId ? { ...s, ...templates } : s)));
  }, []);

  const toggleVersions = React.useCallback(() => setShowVersions((v) => !v), []);

  /* Report the toolbar's current state up on every change — CodeViewerPanel
     draws the actual Save/Versions buttons in its own strip (inline with the
     search bar, same as every other file type) rather than this component
     keeping a second, visually-disconnected header row for them. The save
     logic and `showVersions` state stay right here; only the buttons move. */
  React.useEffect(() => {
    onToolbarChange?.({
      ready: segments !== null,
      dirty,
      saving,
      saveError,
      saveOk,
      showVersions,
      toggleVersions,
      save,
    });
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [segments, dirty, saving, saveError, saveOk, showVersions, toggleVersions, save]);

  if (error) {
    return (
      <div style={{ position: 'absolute', inset: 0, padding: 16, color: 'var(--G1-DM)', fontSize: 13 }}>
        {t('siteTree.composed.widgetsLoadFailed', { error: String(error) })}
      </div>
    );
  }

  const showLoader = !monacoReady || segments === null;

  return (
    <div style={{ position: 'absolute', inset: 0, backgroundColor: 'var(--surface-composer)', display: 'flex', flexDirection: 'column' }}>
      {/* Site tree's own page-node selection renders this with no
          `onToolbarChange` (see its call site) — every OTHER viewer there
          (CodeView, SnippetView, PluginFileView) draws its own bordered
          36px/24px header bar for Save/Versions, so this falls back to the
          same bar rather than leaving a composed page's whole-widgets view
          the only one in that panel with no controls at all. CodeViewerPanel
          (Files ▸ Code) passes `onToolbarChange` and draws these inline with
          its search-bar strip instead, so it skips this bar entirely. */}
      {!onToolbarChange && (
        <div
          style={{
            flexShrink: 0,
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'flex-end',
            gap: 8,
            height: 36,
            padding: '0 10px',
            borderBottom: '1px solid var(--B6-DM)',
            backgroundColor: 'var(--B3-DM)',
          }}
        >
          {orphanTitles.length > 0 && (
            <span style={{ color: 'var(--G0-DM)', fontSize: 12, marginInlineEnd: 'auto' }} title={orphanTitles.join(', ')}>
              {t('siteTree.composed.sectionsNotEditable', { count: orphanTitles.length })}
            </span>
          )}
          {dirty && <span style={{ color: '#dba617', fontSize: 12 }}>{t('code.editor.unsavedChanges')}</span>}
          {saveOk && !dirty && <span style={{ color: '#5DB473', fontSize: 12 }}>{t('code.editor.saved')}</span>}
          {saveError && <span style={{ color: '#e5484d', fontSize: 12 }}>{saveError}</span>}
          <button
            type="button"
            onClick={toggleVersions}
            disabled={segments === null}
            aria-label={t('code.editor.versions')}
            aria-pressed={showVersions}
            title={t('code.editor.versions')}
            style={{
              width: 24,
              height: 24,
              display: 'flex',
              alignItems: 'center',
              justifyContent: 'center',
              padding: 0,
              borderRadius: 4,
              border: 'none',
              background: showVersions ? 'var(--B6-DM)' : 'transparent',
              color: 'var(--G2-DM)',
              cursor: segments === null ? 'default' : 'pointer',
            }}
          >
            <IconVersionsGlyph />
          </button>
          <button
            type="button"
            onClick={save}
            disabled={!dirty || saving || !canEditCode}
            aria-label={saving ? t('common.saving') : t('common.save')}
            title={saving ? t('common.saving') : t('common.save')}
            style={{
              width: 24,
              height: 24,
              display: 'flex',
              alignItems: 'center',
              justifyContent: 'center',
              padding: 0,
              borderRadius: 4,
              border: 'none',
              background: 'transparent',
              color: !dirty || saving ? 'var(--G0-DM)' : '#5DB473',
              cursor: !dirty || saving ? 'default' : 'pointer',
            }}
          >
            <IconSaveGlyph />
          </button>
        </div>
      )}
      {onToolbarChange && orphanTitles.length > 0 && (
        <div
          style={{
            flexShrink: 0,
            padding: '6px 12px',
            fontSize: 12,
            color: 'var(--G0-DM)',
            backgroundColor: 'var(--surface-canvas)',
          }}
          title={orphanTitles.join(', ')}
        >
          {t('siteTree.composed.sectionsNotEditable', { count: orphanTitles.length })}
        </div>
      )}
      <div style={{ flex: 1, position: 'relative' }}>
        <div ref={containerRef} style={{ position: 'absolute', inset: 0 }} />
        {showLoader && (
          <CookingLoader caption={t('siteTree.loadingCode')} style={{ position: 'absolute', inset: 0 }} />
        )}
        {showVersions && segments !== null && (
          <ComposedVersionsFlyout
            segments={segments}
            hasUnsavedEdits={dirty}
            onRestored={handleRestored}
            onClose={() => setShowVersions(false)}
          />
        )}
      </div>
    </div>
  );
}

/* A code-search result opened from the tree: the widget/snippet file to show
   in the right-pane overlay, plus the line to scroll to. */
interface CodeTargetState {
  kind: 'widget' | 'snippet';
  id: number;
  name: string;
  title: string;
  lang: string;     // raw result lang: html|css|js (widget) or php|javascript|css (snippet)
  gotoLine: number;
  highlight: string; // the search term — selected/highlighted in the editor
}

/* Small file-type glyph for a result row / overlay header. */
function langIcon(lang: string): React.ReactNode {
  if (lang === 'css') return <IconCss />;
  if (lang === 'js' || lang === 'javascript') return <IconJs />;
  if (lang === 'php') return <IconPhp />;
  return <IconHtml />;
}

/* ── CodeSearchResults — VS Code-style "find in files" list shown in the
   left rail when the search box has a query. Each result is one file
   (a widget's html/css/js are separate files) with its matching lines;
   clicking a line opens that file at the line via onPick. */
function CodeSearchResults({
  state,
  onPick,
}: {
  state: ReturnType<typeof useCodeSearch>;
  onPick: (result: CodeSearchResult, line: number) => void;
}) {
  const { t } = useT();
  const { results, total, loading, error } = state;
  return (
    <div style={{ marginBottom: 14 }}>
      <div
        style={{
          display: 'flex',
          alignItems: 'center',
          gap: 6,
          marginBottom: 6,
          color: 'var(--G1-DM)',
          fontFamily: FONT,
          fontSize: 11,
          fontWeight: 600,
          letterSpacing: 0.3,
          textTransform: 'uppercase',
        }}
      >
        <span>{t('siteTree.search.codeMatches')}</span>
        {!loading && !error && <span style={{ color: 'var(--text-placeholder)' }}>{total}</span>}
      </div>

      {loading && (
        <div style={{ color: 'var(--text-placeholder)', fontSize: 13, lineHeight: '20px' }}>{t('siteTree.search.searching')}</div>
      )}
      {!loading && error && (
        <div style={{ color: 'var(--accent-red)', fontSize: 12, lineHeight: '18px' }}>{t('siteTree.search.failed', { error: String(error) })}</div>
      )}
      {!loading && !error && results.length === 0 && (
        <div style={{ color: 'var(--text-placeholder)', fontSize: 13, lineHeight: '20px' }}>{t('siteTree.search.noMatches')}</div>
      )}

      {!loading && !error && results.map((r) => {
        const fileLabel = r.kind === 'widget' ? `${r.title}.${r.lang}` : r.title;
        return (
          <div key={`${r.kind}:${r.id}:${r.lang}`} style={{ marginBottom: 8 }}>
            <div
              style={{
                display: 'flex',
                alignItems: 'center',
                gap: 6,
                color: 'var(--text-muted)',
                fontFamily: FONT,
                fontSize: 12,
                fontWeight: 500,
                whiteSpace: 'nowrap',
                overflow: 'hidden',
              }}
            >
              <span style={{ color: 'var(--text-placeholder)', display: 'inline-flex', flexShrink: 0 }}>{langIcon(r.lang)}</span>
              <span style={{ flex: 1, minWidth: 0, overflow: 'hidden', textOverflow: 'ellipsis' }}>{fileLabel}</span>
              <span style={{ color: 'var(--text-placeholder)', flexShrink: 0 }}>{r.matches.length}</span>
            </div>
            <div style={{ marginTop: 2 }}>
              {r.matches.map((m, i) => (
                <button
                  key={`${m.line}-${i}`}
                  type="button"
                  data-styled
                  className="ewb-codesearch-row"
                  onClick={() => onPick(r, m.line)}
                  title={`${fileLabel}:${m.line}`}
                  style={{
                    display: 'flex',
                    alignItems: 'baseline',
                    gap: 8,
                    width: '100%',
                    maxWidth: '100%',
                    boxSizing: 'border-box',
                    overflow: 'hidden',
                    textAlign: 'start',
                    background: 'transparent',
                    border: 'none',
                    cursor: 'pointer',
                    padding: '2px 6px',
                    borderRadius: 4,
                  }}
                >
                  <span
                    style={{
                      flexShrink: 0,
                      minWidth: 26,
                      textAlign: 'end',
                      color: 'var(--text-placeholder)',
                      fontFamily: 'monospace',
                      fontSize: 11,
                    }}
                  >
                    {m.line}
                  </span>
                  <span
                    style={{
                      flex: 1,
                      minWidth: 0,
                      color: 'var(--G1-DM)',
                      fontFamily: 'monospace',
                      fontSize: 11,
                      whiteSpace: 'pre',
                      overflow: 'hidden',
                      textOverflow: 'ellipsis',
                    }}
                  >
                    {m.text}
                  </span>
                </button>
              ))}
            </div>
          </div>
        );
      })}
    </div>
  );
}

/* ── CodeTargetView — full right-pane overlay rendering one widget/snippet
   file (opened from a code-search result) scrolled to the matched line.
   Reuses CodeView (widget, by id) / SnippetView (snippet, by id). */
function CodeTargetView({ target, onClose }: { target: CodeTargetState; onClose: () => void }) {
  const { t } = useT();
  const isSnippet = target.kind === 'snippet';
  const snippetLang: 'php' | 'javascript' | 'css' =
    target.lang === 'javascript' ? 'javascript' : target.lang === 'css' ? 'css' : 'php';
  const widgetLang: 'html' | 'css' | 'js' =
    target.lang === 'css' ? 'css' : target.lang === 'js' ? 'js' : 'html';
  const fileLabel = isSnippet ? target.title : `${target.title}.${target.lang}`;
  /* Close must not silently drop edits: the editor below owns the dirty
     state, so it reports it up and Close asks before discarding. */
  const [editorDirty, setEditorDirty] = React.useState(false);
  const [askClose, setAskClose] = React.useState(false);
  const handleClose = () => {
    if (editorDirty) { setAskClose(true); return; }
    onClose();
  };

  return (
    <div
      style={{
        position: 'absolute',
        inset: 0,
        zIndex: 5,
        display: 'flex',
        flexDirection: 'column',
        backgroundColor: 'var(--surface-canvas)',
      }}
    >
      <div
        style={{
          display: 'flex',
          alignItems: 'center',
          gap: 8,
          height: 50,
          padding: '9px 12px',
          borderBottom: '1px solid var(--border-composer)',
          backgroundColor: 'var(--surface-canvas)',
          boxSizing: 'border-box',
          flexShrink: 0,
        }}
      >
        <span style={{ color: 'var(--text-placeholder)', display: 'inline-flex', flexShrink: 0 }}>{langIcon(target.lang)}</span>
        <span
          style={{
            color: 'var(--text-muted)',
            fontFamily: FONT,
            fontSize: 13,
            fontWeight: 500,
            overflow: 'hidden',
            textOverflow: 'ellipsis',
            whiteSpace: 'nowrap',
          }}
        >
          {fileLabel}
        </span>
        <span style={{ color: 'var(--text-placeholder)', fontFamily: FONT, fontSize: 12, flexShrink: 0 }}>
          {t('siteTree.lineNumber', { line: target.gotoLine })}
        </span>
        <div style={{ flex: 1 }} />
        <button
          type="button"
          data-styled
          className="ewb-stree-code"
          onClick={handleClose}
          style={{
            display: 'inline-flex',
            alignItems: 'center',
            justifyContent: 'center',
            gap: 6,
            flex: '0 0 auto',
            height: 32,
            padding: '0 12px',
            backgroundColor: 'var(--surface-composer)',
            border: 'none',
            borderRadius: 8,
            color: 'var(--text-muted)',
            fontFamily: FONT,
            fontWeight: 500,
            fontSize: 13,
            lineHeight: '16px',
            cursor: 'pointer',
          }}
        >
          {t('common.close')}
        </button>
      </div>
      <div style={{ position: 'relative', flex: 1, minHeight: 0, minWidth: 0, overflow: 'hidden' }}>
        {isSnippet ? (
          <SnippetView key={`csnip-${target.id}`} snippetId={target.id} language={snippetLang} gotoLine={target.gotoLine} highlight={target.highlight} onDirtyChange={setEditorDirty} />
        ) : (
          <CodeView
            onDirtyChange={setEditorDirty}
            key={`cwidget-${target.id}-${widgetLang}`}
            lang={widgetLang}
            widget={{ id: target.id, name: target.name, title: target.title, element_id: null, exists: true }}
            gotoLine={target.gotoLine}
            highlight={target.highlight}
          />
        )}
      </div>
      {askClose && (
        <UnsavedChangesToast
          message={t('code.editor.discardConfirm')}
          onKeep={() => setAskClose(false)}
          onDiscard={() => { setAskClose(false); onClose(); }}
        />
      )}
    </div>
  );
}

/* Small bottom popup (same spot/feel as the Site Agents toasts) asking whether
   to discard unsaved code edits. Replaces the browser's native confirm. */
function UnsavedChangesToast({ message, onKeep, onDiscard }: { message: string; onKeep: () => void; onDiscard: () => void }) {
  const { t } = useT();
  return (
    <div
      role="alertdialog"
      aria-live="assertive"
      style={{
        position: 'absolute',
        insetInline: 12,
        bottom: 12,
        zIndex: 20,
        display: 'flex',
        flexDirection: 'column',
        gap: 10,
        padding: '12px 14px',
        borderRadius: 12,
        border: '1px solid var(--border-composer)',
        backgroundColor: 'var(--surface-composer)',
        boxShadow: '0 8px 24px rgba(0,0,0,0.35)',
        fontFamily: FONT,
      }}
    >
      <span style={{ fontSize: 13, lineHeight: '18px', color: 'var(--text-body)' }}>{message}</span>
      <div style={{ display: 'flex', gap: 8, justifyContent: 'flex-end' }}>
        <button
          type="button"
          data-styled
          autoFocus
          onClick={onKeep}
          style={{ height: 30, padding: '0 12px', borderRadius: 8, border: '1px solid var(--border-composer)', background: 'transparent', color: 'var(--text-body)', fontFamily: FONT, fontSize: 13, cursor: 'pointer' }}
        >
          {t('code.editor.keepEditing')}
        </button>
        <button
          type="button"
          data-styled
          onClick={onDiscard}
          style={{ height: 30, padding: '0 12px', borderRadius: 8, border: 'none', background: '#e5484d', color: '#fff', fontFamily: FONT, fontSize: 13, fontWeight: 500, cursor: 'pointer' }}
        >
          {t('code.editor.discard')}
        </button>
      </div>
    </div>
  );
}
