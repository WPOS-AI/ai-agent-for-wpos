/**
 * Human-readable action label for a tool call — e.g. "Listing pages",
 * "Writing file home.php", "Creating page" — instead of the raw tool name
 * ("mcp__wp-mcp__list_pages"). Used by the live stream extraction, the WS
 * tool_use handler, and the reload restore so every surface reads the same.
 *
 * Mirrors the backend's hook.js map; kept on the frontend because the PreToolUse
 * hook doesn't fire in every environment, so the frontend must be able to derive
 * a friendly name from the raw tool name + input on its own (#777).
 */

import { t as translate } from '../i18n';

/** Tool name → catalog key of its friendly label (translated when shown). */
const FRIENDLY: Record<string, string> = {
  // WordPress content
  wp_list_pages: 'chat.toolName.listingPages',
  // Builder-bridge's page lister keeps its old Divi name but runs on every
  // site, Divi or not, so it must not read "Divi List Pages" (ISS-1642).
  divi_list_pages: 'chat.toolName.listingPages',
  wp_list_posts: 'chat.toolName.listingPosts',
  wp_get_page: 'chat.toolName.readingPage',
  wp_get_post: 'chat.toolName.readingPost',
  wp_create_page: 'chat.toolName.creatingPage',
  wp_create_post: 'chat.toolName.creatingPost',
  wp_update_page: 'chat.toolName.updatingPage',
  wp_update_post: 'chat.toolName.updatingPost',
  wp_delete_page: 'chat.toolName.deletingPage',
  wp_delete_post: 'chat.toolName.deletingPost',
  wp_list_media: 'chat.toolName.checkingMedia',
  wp_upload_media: 'chat.toolName.uploadingMedia',
  wp_list_menus: 'chat.toolName.checkingMenus',
  wp_list_users: 'chat.toolName.checkingUsers',
  wp_get_options: 'chat.toolName.readingSettings',
  wp_update_options: 'chat.toolName.updatingSettings',
  list_pages: 'chat.toolName.listingPages',
  get_page: 'chat.toolName.readingPage',
  create_page: 'chat.toolName.creatingPage',
  update_page: 'chat.toolName.updatingPage',
  // Widgets
  create_widget: 'chat.toolName.creatingWidget',
  update_widget: 'chat.toolName.updatingWidget',
  get_widget: 'chat.toolName.readingWidget',
  list_widgets: 'chat.toolName.listingWidgets',
  sync_widgets: 'chat.toolName.syncingWidgets',
  init_widget: 'chat.toolName.settingUpWidget',
  delete_widget: 'chat.toolName.deletingWidget',
  test_widget_render: 'chat.toolName.testingWidget',
  create_widget_draft: 'chat.toolName.savingDraft',
  // v2 surface (existing locale keys: no new strings)
  widget_save: 'chat.toolName.updatingWidget',
  widget_edit: 'chat.toolName.updatingWidget',
  widget_create: 'chat.toolName.creatingWidget',
  widget_open: 'chat.toolName.readingWidget',
  widget_list: 'chat.toolName.listingWidgets',
  widget_render_test: 'chat.toolName.testingWidget',
  widget_delete: 'chat.toolName.deletingWidget',
  snippet_save: 'chat.toolName.creatingSnippet',
  snippet_list: 'chat.toolName.listingSnippets',
  site_file_list: 'chat.toolName.listingThemes',
  // Snippets
  create_snippet: 'chat.toolName.creatingSnippet',
  update_snippet: 'chat.toolName.updatingSnippet',
  list_snippets: 'chat.toolName.listingSnippets',
  // Themes
  list_themes: 'chat.toolName.listingThemes',
  // Browser / design
  browser_navigate: 'chat.toolName.openingPage',
  browser_take_screenshot: 'chat.toolName.takingScreenshot',
  browser_click: 'chat.toolName.clicking',
  browser_type: 'chat.toolName.typing',
  browser_snapshot: 'chat.toolName.readingThePage',
  scrape_page: 'chat.toolName.scrapingPage',
  generate_image: 'chat.toolName.generatingImage',
  create_moodboard: 'chat.toolName.creatingMoodboard',
  // PDFs
  generate_pdf: 'chat.toolName.creatingPdf',
  convert_pdf: 'chat.toolName.readingPdf',
  list_pdfs: 'chat.toolName.checkingPdfs',
  delete_pdf: 'chat.toolName.deletingPdf',
  // Search & fetch
  web_search: 'chat.toolName.searchingTheWeb',
  web_fetch: 'chat.toolName.fetchingPage',
  // Standard tools
  ToolSearch: 'chat.toolName.loadingTools',
  TodoWrite: 'chat.toolName.planningTasks',
  // Newer CLI builds track progress here instead of TodoWrite. Same phrasing, so
  // a run reads identically whichever the agent reached for.
  TaskCreate: 'chat.toolName.planningTasks',
  TaskUpdate: 'chat.toolName.updatingTasks',
  TaskList: 'chat.toolName.checkingTasks',
  Read: 'chat.toolName.readingFile',
  Write: 'chat.toolName.writingFile',
  Edit: 'chat.toolName.editingFile',
  Glob: 'chat.toolName.findingFiles',
  Grep: 'chat.toolName.searchingCode',
  Bash: 'chat.toolName.runningCommand',
  Task: 'chat.toolName.runningASubTask',
  Skill: 'chat.toolName.usingASkill',
};

function clip(s: unknown, n = 48): string {
  const str = String(s ?? '').replace(/\s+/g, ' ').trim();
  return str.length > n ? str.slice(0, n - 1) + '…' : str;
}

function basename(p: unknown): string {
  return typeof p === 'string' ? (p.split(/[\\/]/).filter(Boolean).pop() || '') : '';
}

/** A short, human specifier pulled from the tool input ("home.php", "“Home”"). */
function inputDetail(input?: Record<string, unknown>): string {
  if (!input || typeof input !== 'object') return '';
  const i = input as Record<string, any>;
  if (i.file_path) return basename(i.file_path);
  if (i.path) return basename(i.path);
  // Generated files (generate_pdf) and PDF sources (convert_pdf), which are a
  // path OR a URL — without these the line reads as a bare "Creating PDF".
  if (i.filename) return basename(i.filename);
  if (typeof i.source === 'string' && i.source) {
    if (/^https?:\/\//i.test(i.source)) {
      try { return new URL(i.source).hostname.replace(/^www\./, ''); } catch { return clip(i.source, 40); }
    }
    return basename(i.source) || clip(i.source, 40);
  }
  if (i.command || i.description) return clip(i.description || i.command, 52);
  if (i.pattern) return `“${clip(i.pattern, 32)}”`;
  if (i.query) return `“${clip(i.query, 40)}”`;
  if (i.url) {
    try { return new URL(String(i.url)).hostname.replace(/^www\./, ''); } catch { return clip(i.url, 40); }
  }
  if (i.title) return `“${clip(i.title, 40)}”`;
  if (i.name) return `“${clip(i.name, 40)}”`;
  if (i.slug) return clip(i.slug, 40);
  for (const k of ['id', 'post_id', 'page_id', 'widget_id', 'menu_id']) {
    if (i[k] != null && i[k] !== '') return `#${clip(i[k], 16)}`;
  }
  return '';
}

/** Friendly verb phrase for a tool name (no input). */
function friendlyBase(name: string): string {
  if (FRIENDLY[name]) return translate(FRIENDLY[name]);
  if (name.startsWith('mcp__')) {
    const parts = name.split('__');
    const action = parts[2] || parts[1] || name;
    if (FRIENDLY[action]) return translate(FRIENDLY[action]);
    return action.replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase());
  }
  // Standard tools: split camelCase, else snake → spaced.
  if (/[a-z][A-Z]/.test(name)) return name.replace(/([A-Z])/g, ' $1').trim();
  return name.replace(/_/g, ' ');
}

/**
 * Tools whose label stays bare.
 *
 * TaskCreate carries a long `description` that inputDetail would splice in,
 * which bloats the chip and makes every call read differently — defeating the
 * "× 5" grouping that keeps a planning burst compact. The task text belongs in
 * the Tasks panel, which now renders it (see utils/todosBlock.ts).
 */
const NO_INPUT_DETAIL = new Set(['TodoWrite', 'TaskCreate', 'TaskUpdate', 'TaskList']);

/** Full readable label: friendly verb + input specifier ("Writing file home.php"). */
export function formatToolDisplayName(name: string, input?: Record<string, unknown>): string {
  if (!name) return '';
  const base = friendlyBase(name);
  const detail = NO_INPUT_DETAIL.has(name) ? '' : inputDetail(input);
  return detail ? translate('chat.toolName.withDetail', { action: base, detail }) : base;
}
