/**
 * Which agent tool calls change what a VISITOR sees, and where on the page.
 *
 * Drives the preview's "follow the agent's edits" behaviour (see
 * useVisualEditFollower): a visual edit outlines the section being worked on
 * inside the live preview, then swaps just that section when the edit lands.
 *
 * ALLOWLIST, default not visual. A tool that is not named here never touches
 * the preview — snippet edits, code files, PHP, options, settings, media
 * uploads and every read-only tool included. The one snippet tool listed is
 * sync_snippets (a non-dry run), which pushes CSS the page renders. Getting this wrong in the permissive direction
 * is the expensive mistake: a snippet toggle that outlines the page, or a
 * settings write that reloads it, is exactly the "disturbed preview" the
 * behaviour exists to avoid.
 */

import { REST_NS_EWB_V2_RE_SOURCE } from '../constants/legacyProtocol';
import { blockWrapperSelectors } from '../constants/blockNames';

export type VisualScope =
  /** One page's content changed; `selector` narrows it to a section. */
  | 'page'
  /** A widget changed; every instance on whatever page is shown is affected. */
  | 'widget'
  /** Site-wide look (theme tokens, header/footer, templates): always reload. */
  | 'global';

export interface VisualEdit {
  scope: VisualScope;
  /** Post id the edit applies to, when the tool names one. */
  pageId?: number;
  /** CSS selector for the section(s) being changed; absent = page-level only. */
  selector?: string;
  /** Wider region to swap when `selector` can't be (a page-level edit, or an
   *  element that is new). The Elementor document for the page — swapping it
   *  shows every change to the page's body without reloading the frame. */
  swapSelector?: string;
  /** Short human label for the badge ("Hero", "pricing_table"…). */
  label?: string;
  /** A widget edit whose id didn't resolve to a name (yet) — the widget list
   *  may simply be older than the widget. */
  widgetId?: number;
}

/** Tool suffixes (after the last `__`) by MCP server. */
const PAGE_TOOLS: Record<string, readonly string[]> = {
  'wp-mcp': [
    'add_element', 'remove_element', 'clear_page_elements', 'convert_to_elementor',
    'update_page', 'wp_update_post',
    'gb_set_page_content', 'gb_add_block', 'gb_remove_block', 'gb_add_widget_to_page',
    // Only when the key is _elementor_data — see classifyVisualEdit.
    'update_post_meta',
  ],
  'builder-bridge': [
    'divi_set_page_elements', 'divi_update_element', 'divi_add_element',
    'divi_remove_element', 'divi_move_element', 'divi_restore_backup',
  ],
  'ewb-widgets': ['add_widget_to_page', 'clear_widgets_from_page'],
};

const WIDGET_TOOLS: readonly string[] = [
  'update_widget', 'update_widget_html', 'update_widget_css', 'update_widget_js',
  'patch_widget_html', 'patch_widget_css', 'patch_widget_js',
  'replace_in_widget_template', 'update_widget_controls', 'update_widget_datasource',
  'rollback_widget_revision', 'select_widget_revision', 'toggle_widget',
];

const GLOBAL_TOOLS: Record<string, readonly string[]> = {
  'wp-mcp': [
    'site_set_header', 'site_set_footer', 'site_create_header', 'site_create_footer',
    'site_update_header_conditions', 'site_update_footer_conditions',
    'site_remove_header', 'site_remove_footer',
    'cpt_set_header_template', 'cpt_set_footer_template',
    'cpt_create_header_template', 'cpt_create_footer_template',
    'cpt_remove_header_footer_template',
  ],
  'ewb-themes': ['update_theme_tokens', 'update_theme_css', 'activate_theme'],
  'ewb-templates': ['update_template_html', 'update_template_css', 'activate_template'],
  'ewb-components': ['update_component_template', 'update_component_css', 'update_component_props'],
  'builder-bridge': ['divi_set_page_settings'],
};

/* The gateway serves wp-mcp and ewb-widgets under split / role-scoped names
   (mcp-gateway SERVER_META): wp-mcp-core, wp-mcp-extras, wp-mcp-editor,
   ewb-widgets-core, ewb-widgets-extras. Only a stale .mcp.json still uses the
   bare names — matching those alone meant no edit was ever "visual" on a real
   site, so the preview never outlined or refreshed anything. */
const SERVER_ALIASES: Record<string, string> = {
  'wp-mcp-core': 'wp-mcp',
  'wp-mcp-extras': 'wp-mcp',
  'wp-mcp-editor': 'wp-mcp',
  'ewb-widgets-core': 'ewb-widgets',
  'ewb-widgets-extras': 'ewb-widgets',
  'ewb-snippets-once': 'ewb-snippets',
  // v2 consolidated surface (WPOS_TOOL_SURFACE=v2): the role-scoped names fold back to `wpos`.
  'wpos-builder': 'wpos',
  'wpos-editor': 'wpos',
  'wpos-readonly': 'wpos',
  'wpos-commerce': 'wpos',
};

/* v2 surface tools that change what a visitor sees. Same allowlist rule as above: a tool not named
   here never touches the preview (widget_open, widget_list, widget_diagnose, snippet_*, wp_api_read,
   wp_api_search/details are all absent on purpose). The widget tools identify the widget by `name`. */
const WPOS_WIDGET_TOOLS: readonly string[] = ['widget_save', 'widget_create', 'widget_edit', 'widget_publish', 'widget_delete'];
const WPOS_GLOBAL_TOOLS: readonly string[] = ['site_file_save', 'site_file_activate', 'site_file_delete'];

const EWB_V2_PAGE_RE = new RegExp(`^\\/${REST_NS_EWB_V2_RE_SOURCE}\\/(pages|posts)\\/(\\d+)`);
const EWB_V2_COLLECTION_RE = new RegExp(`^\\/${REST_NS_EWB_V2_RE_SOURCE}\\/(pages|posts)$`);
const EWB_V2_GLOBAL_RE = new RegExp(`^\\/(wp\\/v2\\/(templates|template-parts|global-styles|menus|menu-items|navigation)|${REST_NS_EWB_V2_RE_SOURCE}\\/(site-header|site-footer|site-header-footer|themes|templates|components))`);

/** wp_api_write routes that change a page body (page scope) or the whole look (global). */
function classifyWpApiWrite(inp: Record<string, unknown>): VisualEdit | null {
  const method = typeof inp.method === 'string' ? inp.method.toUpperCase() : '';
  const route = typeof inp.route === 'string' ? inp.route.toLowerCase() : '';
  if (!route || method === 'GET' || inp.dry_run === true) return null;
  const page = /^\/wp\/v2\/(pages|posts)\/(\d+)/.exec(route) || EWB_V2_PAGE_RE.exec(route);
  if (page) {
    const pageId = num(page[2]);
    return { scope: 'page', pageId, swapSelector: pageId !== undefined ? `[data-elementor-id="${pageId}"]` : undefined };
  }
  if (/^\/wp\/v2\/(pages|posts)$/.test(route) || EWB_V2_COLLECTION_RE.test(route)) return { scope: 'page' };
  if (EWB_V2_GLOBAL_RE.test(route)) return { scope: 'global' };
  return null;
}

/** The push step of each file-first workflow, by server. */
const SYNC_TOOLS: Record<string, string> = {
  'ewb-widgets': 'sync_widgets',
  'ewb-snippets': 'sync_snippets',
  'ewb-themes': 'sync_themes',
  'ewb-templates': 'sync_templates',
  'ewb-components': 'sync_components',
};

/** `mcp__<server>__<tool>` → { server, suffix }. Non-MCP names → server ''.
 *  Split / role-scoped server names are folded back to their base server. */
export function splitToolName(name: string): { server: string; suffix: string } {
  const parts = (name || '').split('__');
  if (parts.length >= 3 && parts[0] === 'mcp') {
    return { server: SERVER_ALIASES[parts[1]] ?? parts[1], suffix: parts[parts.length - 1] };
  }
  return { server: '', suffix: parts[parts.length - 1] || '' };
}

function num(v: unknown): number | undefined {
  const n = typeof v === 'string' ? Number(v) : v;
  return typeof n === 'number' && Number.isFinite(n) && n > 0 ? n : undefined;
}

/** Only ids that can safely go inside an attribute selector. Elementor ids are
 *  short hex; anything else is refused rather than escaped. */
function safeToken(v: unknown): string | undefined {
  if (typeof v !== 'string' && typeof v !== 'number') return undefined;
  const s = String(v);
  return /^[A-Za-z0-9_-]{1,64}$/.test(s) ? s : undefined;
}

/**
 * Every wrapper an EWB widget renders under: the Elementor widget container
 * (`data-widget_type="ewb_<name>.default"`, the outermost node, so a swap
 * brings its inline <style>/<script> along) and the Gutenberg block wrapper.
 */
export function widgetSelector(name: string): string | undefined {
  const n = safeToken(name);
  if (!n) return undefined;
  const dashed = n.replace(/_/g, '-');
  return [
    `[data-widget_type="ewb_${n}.default"]`,
    ...blockWrapperSelectors(dashed),
  ].join(', ');
}

/**
 * Classify one tool call. `widgetNameById` resolves the numeric widget_id most
 * widget tools take into the slug the page's DOM is keyed on.
 * Returns null for anything that is not a visual change.
 */
export function classifyVisualEdit(
  toolName: string,
  input: Record<string, unknown> | undefined,
  widgetNameById?: (id: number) => string | undefined,
): VisualEdit | null {
  const { server, suffix } = splitToolName(toolName);
  if (!server) return null;
  const inp = input ?? {};

  if (GLOBAL_TOOLS[server]?.includes(suffix)) return { scope: 'global' };

  if (server === 'wpos') {
    if (WPOS_GLOBAL_TOOLS.includes(suffix)) return { scope: 'global' };
    if (suffix === 'wp_api_write') return classifyWpApiWrite(inp);
    if (suffix === 'widget_place') {
      if (inp.action !== 'add' && inp.action !== 'clear') return null;
      const pageId = num(inp.page_id);
      return { scope: 'page', pageId, swapSelector: pageId !== undefined ? `[data-elementor-id="${pageId}"]` : undefined, label: typeof inp.name === 'string' ? inp.name : undefined };
    }
    if (WPOS_WIDGET_TOOLS.includes(suffix)) {
      if (inp.dry_run === true) return null;
      const name = typeof inp.name === 'string' ? inp.name : undefined;
      const selector = name ? widgetSelector(name) : undefined;
      return selector ? { scope: 'widget', selector, label: name } : { scope: 'global' };
    }
    return null;
  }

  /* File-first edits: the agent edits workspace files, then a sync pushes
     them to WordPress — the moment the page actually changes. A dry run
     pushes nothing. */
  if (SYNC_TOOLS[server] === suffix) {
    if (inp.dry_run === true) return null;
    if (server === 'ewb-widgets') {
      const names = Array.isArray(inp.widgets) ? inp.widgets.filter((n): n is string => typeof n === 'string') : [];
      const selectors = names.map(widgetSelector).filter((s): s is string => !!s);
      if (selectors.length && selectors.length === names.length) {
        return { scope: 'widget', selector: selectors.join(', '), label: names.join(', ') };
      }
    }
    if (server === 'ewb-snippets' || server === 'ewb-widgets') {
      /* No section to name: outlined on what the person picked (if anything)
         while it runs, then the bridge answers "page-level" and the follower
         reloads the preview once. */
      return { scope: 'page' };
    }
    return { scope: 'global' };
  }

  if (server === 'ewb-widgets' && WIDGET_TOOLS.includes(suffix)) {
    const id = num(inp.widget_id ?? inp.id);
    const name =
      (typeof inp.widget_name === 'string' && inp.widget_name) ||
      (typeof inp.name === 'string' && inp.name) ||
      (id !== undefined ? widgetNameById?.(id) : undefined);
    const selector = name ? widgetSelector(name) : undefined;
    // Without a selector a widget edit has no page to point at — the widget
    // may or may not be on the page that is shown. Fall back to a reload of
    // whatever is on screen rather than guessing.
    if (selector) return { scope: 'widget', selector, label: String(name) };
    return id !== undefined ? { scope: 'global', widgetId: id } : { scope: 'global' };
  }

  if (PAGE_TOOLS[server]?.includes(suffix)) {
    if (suffix === 'update_post_meta' && inp.meta_key !== '_elementor_data' && inp.key !== '_elementor_data') {
      return null;
    }
    // Title/status/parent-only page updates don't change the rendered body.
    if ((suffix === 'update_page' || suffix === 'wp_update_post')
      && inp.content === undefined && inp.template === undefined
      && inp.featured_image === undefined && inp.title === undefined) {
      return null;
    }
    const pageId = num(inp.page_id ?? inp.post_id ?? inp.id);
    const elementId = safeToken(inp.element_id);
    return {
      scope: 'page',
      pageId,
      selector: elementId ? `[data-id="${elementId}"]` : undefined,
      swapSelector: pageId !== undefined ? `[data-elementor-id="${pageId}"]` : undefined,
      label: typeof inp.widget_type === 'string' ? inp.widget_type : undefined,
    };
  }

  return null;
}

/**
 * The page the latest run last edited successfully — the tools after the
 * last user message — or undefined when no edit in it named a page.
 */
export function lastEditedPageId(
  messages: ReadonlyArray<{ role?: string; tools?: ReadonlyArray<unknown> }>,
): number | undefined {
  for (let i = messages.length - 1; i >= 0; i--) {
    const m = messages[i];
    if (m.role === 'user') return undefined;
    if (m.role !== 'assistant' || !m.tools) continue;
    for (let j = m.tools.length - 1; j >= 0; j--) {
      const t = m.tools[j] as { name?: string; input?: Record<string, unknown>; status?: string } | undefined;
      if (!t?.name || t.status !== 'success') continue;
      const pageId = classifyVisualEdit(t.name, t.input)?.pageId;
      if (pageId !== undefined) return pageId;
    }
  }
  return undefined;
}

/**
 * Where the preview should be when the latest run completes: the last page an
 * edit named, else — when the run made a page-less edit (widget / snippet) on
 * a picked element — the page that element was picked on. Undefined when the
 * run did no page work.
 */
export function completionPageTarget(
  messages: ReadonlyArray<{ role?: string; content?: string; tools?: ReadonlyArray<unknown> }>,
  siteUrl?: string,
): { pageId: number } | { url: string } | undefined {
  const pageId = lastEditedPageId(messages);
  if (pageId !== undefined) return { pageId };
  let pageless = false;
  let mentioned: string | undefined;
  for (let i = messages.length - 1; i >= 0; i--) {
    const m = messages[i];
    if (m.role === 'user') {
      if (!pageless) return undefined;
      /* The element's page when one was picked; otherwise the site page the
         agent's reply points the person at ("please refresh …/simple-widget/")
         — a widget edit names no page, and the site keeps no widget→page map. */
      const url = pickedPageUrl(m.content) ?? mentioned;
      return url ? { url } : undefined;
    }
    if (m.role !== 'assistant') continue;
    if (!mentioned && siteUrl && m.content) mentioned = lastSitePageUrl(m.content, siteUrl);
    if (!m.tools) continue;
    for (const raw of m.tools) {
      const t = raw as { name?: string; input?: Record<string, unknown>; status?: string } | undefined;
      if (!t?.name || t.status !== 'success') continue;
      const e = classifyVisualEdit(t.name, t.input);
      // A widget edit given only a widget_id classifies as global here (no
      // id→name lookup), but it is still work on a page's widget.
      if (e && (e.scope !== 'global' || splitToolName(t.name).server === 'ewb-widgets')) pageless = true;
    }
  }
  return undefined;
}

/** The widget id the latest run last edited successfully (ewb-widgets tools). */
export function lastEditedWidgetId(
  messages: ReadonlyArray<{ role?: string; tools?: ReadonlyArray<unknown> }>,
): number | undefined {
  for (let i = messages.length - 1; i >= 0; i--) {
    const m = messages[i];
    if (m.role === 'user') return undefined;
    if (m.role !== 'assistant' || !m.tools) continue;
    for (let j = m.tools.length - 1; j >= 0; j--) {
      const t = m.tools[j] as { name?: string; input?: Record<string, unknown>; status?: string } | undefined;
      if (!t?.name || t.status !== 'success' || splitToolName(t.name).server !== 'ewb-widgets') continue;
      const id = Number(t.input?.widget_id);
      if (Number.isFinite(id) && id > 0 && classifyVisualEdit(t.name, t.input)) return id;
    }
  }
  return undefined;
}

export interface CompletionPage {
  url: string;
  pageId?: number;
  title?: string;
  reloadKey?: number;
}

const normPageUrl = (u: string) => u.split('#')[0].replace(/\/+$/, '');

/**
 * The page the preview shows once a run completes, or null to leave it as is.
 *
 * - `parked`: what the run's tool handlers queued (a page a tool returned the
 *   URL of, or a reload of the page on screen).
 * - A parked DIFFERENT page wins — a tool named it explicitly.
 * - Otherwise the page the run's edits named (completionPageTarget). When that
 *   isn't the page on screen, switch to it — whether or not the Preview is the
 *   tab showing. Asking for a change on another page while looking at this one
 *   used to leave the preview here, reloading the untouched page.
 * - Same page: the parked reload; with none, reload only when the Preview is
 *   not on screen (on screen, the follower already swapped the sections live).
 */
export function resolveCompletionPage(opts: {
  messages: ReadonlyArray<{ role?: string; content?: string; tools?: ReadonlyArray<unknown> }>;
  siteUrl: string;
  shown: CompletionPage | null;
  parked: CompletionPage | null;
  pages: ReadonlyArray<{ id: number; url: string; title?: string }>;
  previewVisible: boolean;
  /** The page the iframe really shows when the person clicked through to
   *  another one inside it (`shown` still names the page it was pointed at). */
  liveUrl?: string | null;
}): CompletionPage | null {
  const { messages, parked, pages, previewVisible } = opts;
  const base = opts.siteUrl.replace(/\/+$/, '');
  const state = opts.shown;
  // A parked page other than the state's is one a tool named — it wins.
  if (parked && (!state || normPageUrl(parked.url) !== normPageUrl(state.url))) return parked;
  /* Anything else parked is just a reload of the state page. When the person
     browsed to another page inside the preview, THAT is what's on screen, so
     compare and reload against it — a reload must never pull them back to
     the page the preview was first pointed at. */
  const browsed = !!state && !!opts.liveUrl && normPageUrl(opts.liveUrl) !== normPageUrl(state.url);
  const bump = (state?.reloadKey ?? 0) + 1;
  const shown: CompletionPage | null = browsed
    ? { url: opts.liveUrl!, pageId: pages.find((x) => normPageUrl(x.url) === normPageUrl(opts.liveUrl!))?.id, reloadKey: bump }
    : state;
  const reloadShown = parked && shown ? { ...shown, reloadKey: Math.max(parked.reloadKey ?? 0, bump) } : parked;

  const t = completionPageTarget(messages, base);
  let next: CompletionPage | undefined;
  if (t && 'pageId' in t) {
    const p = pages.find((x) => x.id === t.pageId);
    if (p) next = { url: p.url, pageId: p.id, title: p.title };
    else if (base) next = { url: `${base}/?page_id=${t.pageId}`, pageId: t.pageId };
  } else if (t && 'url' in t) {
    const p = pages.find((x) => normPageUrl(x.url) === normPageUrl(t.url));
    next = { url: p?.url ?? t.url, pageId: p?.id, title: p?.title };
  }

  const shownId = shown
    ? shown.pageId ?? pages.find((x) => normPageUrl(x.url) === normPageUrl(shown.url))?.id
    : undefined;
  const isShown = !!next && !!shown && (
    (next.pageId !== undefined && next.pageId === shownId)
    || normPageUrl(next.url) === normPageUrl(shown.url)
  );
  /* Switching to a URL the state already holds (browsed away, edit was on the
     original page) needs a bumped reloadKey or the iframe never reloads. */
  if (next && !isShown) {
    const sameAsState = !!state && normPageUrl(next.url) === normPageUrl(state.url);
    return { ...next, reloadKey: sameAsState ? bump : 0 };
  }
  if (reloadShown) return reloadShown;
  if (next && shown && !previewVisible) return { ...shown, reloadKey: bump };
  return null;
}

export function isVisualTool(toolName: string, input?: Record<string, unknown>): boolean {
  return classifyVisualEdit(toolName, input, () => undefined) !== null;
}

/**
 * Selectors of the elements the person PICKED in the preview for this request.
 * The composer appends one "[Element Reference]" block per pick, each with a
 * `selector: <css>` line (ChatInput / buildElementReference). When the agent's
 * edit names no element of its own — "make this blue" usually lands as a
 * page-level write — these are the honest answer to "where is it working".
 */
export function pickedSelectors(userText: string | undefined): string[] {
  if (!userText || !userText.includes('[Element Reference')) return [];
  const out: string[] = [];
  for (const m of userText.matchAll(/^selector: (.+)$/gm)) {
    const sel = m[1].trim();
    if (sel && sel.length <= 500 && !out.includes(sel)) out.push(sel);
  }
  return out;
}

/** The last front-end page URL of this site mentioned in `text` — not admin,
 *  REST, AJAX or asset URLs. */
export function lastSitePageUrl(text: string, siteUrl: string): string | undefined {
  const base = siteUrl.replace(/\/+$/, '');
  if (!base) return undefined;
  const found = text.match(/https?:\/\/[^\s)<>"'\]]+/g) ?? [];
  for (let i = found.length - 1; i >= 0; i--) {
    const u = found[i].replace(/[.,;:!?]+$/, '');
    if (u !== base && !u.startsWith(base + '/')) continue;
    if (/\/(wp-admin|wp-json|wp-content|wp-includes)(\/|$)|admin-ajax\.php|wp-login\.php/.test(u)) continue;
    return u;
  }
  return undefined;
}

/** The page the person picked elements on for this request — the `page:`
 *  line of the first [Element Reference] block that has one. */
export function pickedPageUrl(userText: string | undefined): string | undefined {
  if (!userText || !userText.includes('[Element Reference')) return undefined;
  const m = userText.match(/^page: (https?:\/\/\S+)$/m);
  return m ? m[1] : undefined;
}

/* ── Preference: follow the agent's edits in the preview ─────────── */

export const FOLLOW_EDITS_KEY = 'wpos_preview_follow_edits';
export const FOLLOW_EDITS_EVENT = 'wpos:preview-follow-edits';

/** On unless the person turned it off. Storage can throw (private mode). */
export function getFollowEditsEnabled(): boolean {
  try {
    return window.localStorage.getItem(FOLLOW_EDITS_KEY) !== '0';
  } catch {
    return true;
  }
}

export function setFollowEditsEnabled(on: boolean): void {
  try {
    window.localStorage.setItem(FOLLOW_EDITS_KEY, on ? '1' : '0');
  } catch { /* storage blocked — the in-memory event still applies it */ }
  window.dispatchEvent(new CustomEvent(FOLLOW_EDITS_EVENT, { detail: on }));
}
