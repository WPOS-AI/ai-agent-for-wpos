import type { RightPanelView } from '../context/LayoutContext';
import { hiddenPanelKeys, isPanelAvailable, panelKeyForView, type PanelKey } from './panelCapabilities';
import { t as translate } from '../i18n';

/**
 * The `/` command palette catalogue (kanban #1290 — Atif: "everything in my
 * system should show, and it must properly work").
 *
 * ── The rule ─────────────────────────────────────────────────────────────
 * Every entry here must map to a capability that ALREADY exists and works.
 * A palette is a faster route to shipped features, not a menu of intentions:
 * a command that opens an empty panel or silently no-ops is worse than not
 * listing it, because the user has now been told it exists.
 *
 * Panel commands resolve to a `RightPanelView`, so they are typechecked
 * against the real union — a renamed or deleted panel breaks the build here
 * instead of shipping a dead menu row.
 */

/** What running a command does. Kept declarative so the menu component stays
 *  dumb and the catalogue stays testable without rendering anything. */
export type SlashAction =
  /** Open a right-panel tab. */
  | { kind: 'panel'; panel: RightPanelView }
  /** Call a named ChatContext action. */
  | { kind: 'action'; action: 'newChat' | 'compact' | 'clearContext' | 'stop' }
  /** Open a second-level list (conversations, models). */
  | { kind: 'submenu'; submenu: 'resume' | 'model' }
  /** Open an external URL in a new tab. */
  | { kind: 'link'; url: string };

export interface SlashCommand {
  /** Typed after the slash, e.g. `resume` for `/resume`. */
  name: string;
  /** One-line description, in English. The catalog's source text for
   *  `descriptionKey`, and what filtering always matches on. */
  description: string;
  /** Catalog key for the description shown next to the name. */
  descriptionKey: string;
  /** Extra words that should match this command when filtering. */
  keywords?: string[];
  action: SlashAction;
  /** Only offered while a run is in flight (e.g. /stop). */
  requiresRun?: boolean;
  /** Hidden while a run is in flight (e.g. /clear, which would cut it off). */
  hiddenDuringRun?: boolean;
}

export const SLASH_COMMANDS: readonly SlashCommand[] = [
  // ── Session ────────────────────────────────────────────────────────────
  {
    name: 'resume',
    description: 'Reopen an earlier conversation',
    descriptionKey: 'composer.slash.resume',
    keywords: ['history', 'conversations', 'past', 'previous', 'session'],
    action: { kind: 'submenu', submenu: 'resume' },
  },
  {
    name: 'new',
    description: 'Start a new chat',
    descriptionKey: 'composer.slash.new',
    keywords: ['reset', 'fresh', 'task'],
    action: { kind: 'action', action: 'newChat' },
  },
  {
    name: 'stop',
    description: 'Stop the running task',
    descriptionKey: 'composer.slash.stop',
    keywords: ['abort', 'cancel', 'halt'],
    action: { kind: 'action', action: 'stop' },
    requiresRun: true,
  },
  {
    name: 'compact',
    description: 'Summarise this conversation to free up context',
    descriptionKey: 'composer.slash.compact',
    keywords: ['summarise', 'summarize', 'shrink', 'context'],
    action: { kind: 'action', action: 'compact' },
    hiddenDuringRun: true,
  },
  {
    name: 'clear',
    description: 'Clear the conversation context',
    descriptionKey: 'composer.slash.clear',
    keywords: ['wipe', 'forget', 'reset context'],
    action: { kind: 'action', action: 'clearContext' },
    hiddenDuringRun: true,
  },
  {
    name: 'model',
    description: 'Switch between Balanced and Expert',
    descriptionKey: 'composer.slash.model',
    keywords: ['mode', 'balanced', 'expert', 'sonnet', 'opus'],
    action: { kind: 'submenu', submenu: 'model' },
  },

  // ── Panels ─────────────────────────────────────────────────────────────
  /* Every panel below resolves to one of the ten tab pills in RightPanel.
     That is the whole test of whether a panel command works, and it is not
     obvious from the outside: RightPanel picks the visible body from the
     ACTIVE TAB, and the active tab is derived from the view via
     `fixedTabForView`. A view that map doesn't cover ('plan',
     'search', 'code-files') leaves the tab on whatever was already selected —
     so the command sets a view nothing renders and the user watches the panel
     open onto the New-tab launcher. Three commands shipped that way, plus
     /preview, which used the generic 'activity' view instead of the preview
     surface the launcher's own Preview row uses.

     So: before adding a panel command, check `fixedTabForView` covers its
     view. If it doesn't, the panel needs a pill first — that is a feature, not
     a palette entry. */
  {
    name: 'preview',
    description: 'Open the live site preview',
    descriptionKey: 'composer.slash.preview',
    keywords: ['site', 'activity', 'page'],
    /* 'page-preview', not 'activity' — same view the launcher's Preview row
       uses. It resolves to the Preview pill and falls back to the pending
       loader when no page has been previewed yet; 'activity' resolves to no
       tab at all, which is why this used to open the launcher. */
    action: { kind: 'panel', panel: 'page-preview' },
  },
  {
    name: 'site-tree',
    description: 'Browse pages, components and snippets',
    descriptionKey: 'composer.slash.siteTree',
    keywords: ['tree', 'structure', 'pages', 'navigate'],
    action: { kind: 'panel', panel: 'site-tree' },
  },
  {
    name: 'tasks',
    description: 'Show what the agent is working on',
    descriptionKey: 'composer.slash.tasks',
    keywords: ['todos', 'progress', 'steps', 'plan'],
    action: { kind: 'panel', panel: 'tasks' },
  },
  {
    /* Named for the pill the user actually sees: the tab and the launcher row
       both read "Files". It was called /library while /files pointed at
       'code-files' — a view with no pill AND no body case, so it rendered
       nothing at all. One command, the working view, and the old name kept as
       a keyword so /library still finds it. */
    name: 'files',
    description: 'Images, video and documents',
    descriptionKey: 'composer.slash.files',
    keywords: ['library', 'media', 'assets', 'uploads', 'gallery', 'code', 'source'],
    action: { kind: 'panel', panel: 'media' },
  },
  {
    name: 'branding',
    description: 'Colours, typography and the design system',
    descriptionKey: 'composer.slash.branding',
    keywords: ['design', 'theme', 'style', 'brand', 'fonts', 'moodboard'],
    action: { kind: 'panel', panel: 'design-system' },
  },
  {
    name: 'skills',
    description: 'Browse and add agent skills',
    descriptionKey: 'composer.slash.skills',
    keywords: ['abilities', 'procedures', 'catalog'],
    action: { kind: 'panel', panel: 'skills' },
  },
  {
    name: 'connectors',
    description: 'Connect Figma, Stripe, Slack and more',
    descriptionKey: 'composer.slash.connectors',
    keywords: ['integrations', 'apps', 'tools', 'composio'],
    action: { kind: 'panel', panel: 'connectors' },
  },
  {
    name: 'playbook',
    description: 'Open the playbook',
    descriptionKey: 'composer.slash.playbook',
    keywords: ['guide', 'workflow'],
    action: { kind: 'panel', panel: 'playbook' },
  },
  {
    name: 'settings',
    description: 'Model, connectors, handoff, account and usage',
    descriptionKey: 'composer.slash.settings',
    keywords: ['preferences', 'options', 'config', 'account', 'usage', 'billing'],
    action: { kind: 'panel', panel: 'settings' },
  },

  // ── Help ───────────────────────────────────────────────────────────────
  {
    name: 'bug',
    description: 'Report a bug',
    descriptionKey: 'composer.slash.bug',
    keywords: ['issue', 'problem', 'feedback'],
    action: { kind: 'panel', panel: 'bug' },
  },
  {
    name: 'support',
    description: 'Get help',
    descriptionKey: 'composer.slash.support',
    keywords: ['help', 'contact'],
    action: { kind: 'panel', panel: 'support' },
  },
  {
    name: 'docs',
    description: 'Open the WPOS documentation',
    descriptionKey: 'composer.slash.docs',
    keywords: ['documentation', 'guide', 'manual', 'help'],
    action: { kind: 'link', url: 'https://docs.wpos.ai/' },
  },
];

/**
 * Commands available right now, filtered by the typed query.
 *
 * Matching is prefix-first on the name (so `/se` puts `settings` above
 * `site-tree`), then substring on name, then keywords — a user who types
 * `/integrations` should still find `connectors`.
 *
 * A withheld panel is dropped entirely. The handover gates the launcher, the
 * tab pills, universal search and the `?settings=` deep link; this palette
 * arrived as a fifth route and gated none of them, so a client whose agency had
 * switched Connectors off could type `/connectors` and open it. `hidden`
 * defaults to the live config and is injectable so this stays a pure function
 * under test.
 */
export function filterSlashCommands(
  query: string,
  opts: { isRunning: boolean; hidden?: PanelKey[] },
): SlashCommand[] {
  const q = query.trim().toLowerCase();
  const hidden = opts.hidden ?? hiddenPanelKeys();
  const available = SLASH_COMMANDS.filter((c) => {
    if (c.requiresRun && !opts.isRunning) return false;
    if (c.hiddenDuringRun && opts.isRunning) return false;
    if (c.action.kind === 'panel') {
      const key = panelKeyForView(c.action.panel);
      if (key && !isPanelAvailable(key, hidden)) return false;
    }
    return true;
  });
  if (!q) return available;

  const scored: Array<{ c: SlashCommand; rank: number }> = [];
  for (const c of available) {
    const name = c.name.toLowerCase();
    if (name.startsWith(q)) scored.push({ c, rank: 0 });
    else if (name.includes(q)) scored.push({ c, rank: 1 });
    /* English always matches, so a typed English word finds the command in
       any language; the description as shown in the current language is an
       extra match on top. */
    else if (c.description.toLowerCase().includes(q)
      || translate(c.descriptionKey).toLowerCase().includes(q)) scored.push({ c, rank: 2 });
    else if ((c.keywords ?? []).some((k) => k.toLowerCase().includes(q))) scored.push({ c, rank: 3 });
  }
  return scored.sort((a, b) => a.rank - b.rank || a.c.name.localeCompare(b.c.name)).map((s) => s.c);
}
