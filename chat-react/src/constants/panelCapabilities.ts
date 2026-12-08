/**
 * The ten right-panel surfaces a handover can withhold, and what withholding
 * each one actually means.
 *
 * One registry, because a panel has to be gated in four unrelated places — the
 * launcher row, the tab pill, universal search, and the `?settings=` deep link
 * — and a fifth list living in the agent's head. When those lists were separate
 * a panel could be hidden from the launcher and still reachable from search.
 *
 * Keys match `FixedTabId` in RightPanel.tsx AND `HANDOFF_PANEL_KEYS` in the
 * plugin's Security.php. All three have to agree; a key that exists in only two
 * of them is a switch that governs nothing.
 */

import { isHandoffLocked } from '../utils/handoff';
import { t as translate } from '../i18n';

export type PanelKey =
  | 'preview'
  | 'site-tree'
  | 'library'
  | 'skills'
  | 'playbook'
  | 'connectors'
  | 'abilities'
  | 'support'
  | 'bug'
  | 'settings'
  | 'branding-kit';

export interface PanelCapability {
  key: PanelKey;
  /** What the agency sees on the switch, and what the client is told is off. */
  label: string;
  /**
   * What the AGENT is forbidden to do when this panel is withheld, phrased as
   * the capability itself rather than the panel.
   *
   * Hiding a panel has to mean the work behind it stops too, or the client
   * simply asks in chat for whatever the panel would have done and gets it —
   * the switch becomes decoration. This string is what the backend turns into
   * a refusal instruction; see the capabilityNote it builds.
   */
  capability: string;
}

/* The English source of every label and capability. The backend gets this
   English (blockedCapabilities); the UI reads PANEL_CAPABILITIES below, whose
   label and capability come from the catalog in the current language. */
const PANEL_CAPABILITIES_EN: Record<PanelKey, PanelCapability> = {
  preview: {
    key: 'preview',
    label: 'Preview',
    capability: 'previewing pages, widgets or artifacts in the panel',
  },
  'site-tree': {
    key: 'site-tree',
    label: 'Site tree',
    capability: 'browsing or reporting the structure of the site',
  },
  library: {
    key: 'library',
    label: 'Files',
    capability: 'browsing, uploading or managing files and media',
  },
  skills: {
    key: 'skills',
    label: 'Skills',
    capability: 'viewing, adding or editing skills',
  },
  playbook: {
    key: 'playbook',
    label: 'Playbook',
    capability: 'viewing or editing the playbook',
  },
  connectors: {
    key: 'connectors',
    label: 'Connectors',
    capability: 'viewing, connecting or disconnecting integrations and their credentials',
  },
  abilities: {
    key: 'abilities',
    label: 'Abilities',
    capability: 'viewing, running or changing which WordPress abilities are enabled',
  },
  support: {
    key: 'support',
    label: 'Support',
    capability: 'opening support tickets on the user’s behalf',
  },
  bug: {
    key: 'bug',
    label: 'Bug report',
    capability: 'filing bug reports',
  },
  settings: {
    key: 'settings',
    label: 'Settings',
    capability: 'reading or changing site settings, licence, usage or account details',
  },
  'branding-kit': {
    key: 'branding-kit',
    label: 'Design System',
    capability: 'viewing or editing the design system',
  },
};

/** Catalog key segment for a panel or sub-permission key: 'site-tree.edit' → 'siteTree.edit'. */
function i18nId(key: string): string {
  return key.replace(/-([a-z])/g, (_m, c: string) => c.toUpperCase());
}

function localisedPanel(def: PanelCapability): PanelCapability {
  const id = i18nId(def.key);
  return {
    key: def.key,
    get label() { return translate(`capabilities.panels.${id}.label`); },
    get capability() { return translate(`capabilities.panels.${id}.capability`); },
  };
}

/** Panel switches with their label and capability in the current UI language. */
export const PANEL_CAPABILITIES: Record<PanelKey, PanelCapability> = Object.fromEntries(
  (Object.keys(PANEL_CAPABILITIES_EN) as PanelKey[]).map((k) => [k, localisedPanel(PANEL_CAPABILITIES_EN[k])])
) as Record<PanelKey, PanelCapability>;

export const PANEL_KEYS = Object.keys(PANEL_CAPABILITIES_EN) as PanelKey[];

/**
 * Sub-permissions — finer switches inside a granted panel.
 *
 * Granting Settings used to be all of it: preferences, the licence, usage and
 * whatever else lives in its tabs. These let the agency grant the panel and
 * still withhold, say, Account or Referrals. A sub-permission only means
 * something while its parent is granted; with the parent off, the parent's own
 * capability already covers the refusal.
 *
 * Keyed `<parent>.<sub>` and stored beside the panel switches
 * (HANDOFF_SUB_PERMISSION_KEYS in Security.php) — same three-way agreement as
 * the panel keys.
 */
export type SubPermissionKey =
  | 'site-tree.edit'
  | 'library.delete'
  | 'skills.manage'
  | 'playbook.edit'
  | 'connectors.connect'
  | 'connectors.disconnect'
  | 'abilities.run'
  | 'support.reply'
  | 'settings.preferences'
  | 'settings.account'
  | 'settings.usage'
  | 'settings.referrals';

export interface SubPermission {
  key: SubPermissionKey;
  parent: PanelKey;
  label: string;
  capability: string;
  /**
   * Shown under the switch when the server cannot fully enforce it, so the
   * agency is not misled. The route behind it belongs to the WPOS backend,
   * which does not know the handoff state; the switch hides the control in
   * the client's view and tells the agent to refuse. Absent = enforced by
   * the plugin (HandoffSubPermissionGate / route permission callbacks).
   */
  enforcementNote?: string;
}

const SUB_PERMISSIONS_EN: Record<SubPermissionKey, SubPermission> = {
  /* Panels whose only controls are navigation (Preview, Branding kit) or
     whose whole point is one action (Bug report) have no sub-permissions —
     the panel switch already says everything. The rest split "look" from
     "change": the panel grants looking, these grant the changes. */
  'site-tree.edit': {
    key: 'site-tree.edit',
    parent: 'site-tree',
    label: 'Edit code',
    capability: 'saving code edits or restoring earlier versions from the site tree',
  },
  'library.delete': {
    key: 'library.delete',
    parent: 'library',
    label: 'Delete files',
    capability: 'deleting files or media',
    enforcementNote: 'Blocked on the server for site media and fonts. Chat workspace files are only hidden from view.',
  },
  'skills.manage': {
    key: 'skills.manage',
    parent: 'skills',
    label: 'Create & edit skills',
    capability: 'creating, editing, duplicating or removing skills',
  },
  'playbook.edit': {
    key: 'playbook.edit',
    parent: 'playbook',
    label: 'Edit playbook',
    capability: 'adding, editing, pinning or retiring playbook entries',
    enforcementNote: 'Hidden in the client’s view only. Not enforced by the server.',
  },
  'connectors.connect': {
    key: 'connectors.connect',
    parent: 'connectors',
    label: 'Connect',
    capability: 'connecting new integrations',
  },
  'connectors.disconnect': {
    key: 'connectors.disconnect',
    parent: 'connectors',
    label: 'Disconnect',
    capability: 'disconnecting integrations',
  },
  'abilities.run': {
    key: 'abilities.run',
    parent: 'abilities',
    label: 'Try abilities',
    capability: 'running abilities from the Abilities panel',
  },
  'support.reply': {
    key: 'support.reply',
    parent: 'support',
    label: 'Reply to tickets',
    capability: 'replying to support tickets',
    enforcementNote: 'Hidden in the client’s view only. Not enforced by the server.',
  },
  'settings.preferences': {
    key: 'settings.preferences',
    parent: 'settings',
    label: 'Preferences',
    capability: 'reading or changing chat preferences',
  },
  'settings.account': {
    key: 'settings.account',
    parent: 'settings',
    label: 'Account',
    capability: 'reading account or licence details',
  },
  'settings.usage': {
    key: 'settings.usage',
    parent: 'settings',
    label: 'Usage',
    capability: 'reading credit usage or billing details',
  },
  /* Off unless granted: it is the agency's own invite link, and rewards land
     in the account that pays. See canSeeReferrals. */
  'settings.referrals': {
    key: 'settings.referrals',
    parent: 'settings',
    label: 'Referrals',
    capability: 'viewing or sharing the referral link and rewards',
  },
};

function localisedSub(def: SubPermission): SubPermission {
  const id = i18nId(def.key);
  const sub: SubPermission = {
    key: def.key,
    parent: def.parent,
    get label() { return translate(`capabilities.subs.${id}.label`); },
    get capability() { return translate(`capabilities.subs.${id}.capability`); },
  };
  if (def.enforcementNote !== undefined) {
    Object.defineProperty(sub, 'enforcementNote', {
      get: () => translate(`capabilities.subs.${id}.enforcementNote`),
      enumerable: true,
    });
  }
  return sub;
}

/** Sub-permissions with their text in the current UI language. */
export const SUB_PERMISSIONS: Record<SubPermissionKey, SubPermission> = Object.fromEntries(
  (Object.keys(SUB_PERMISSIONS_EN) as SubPermissionKey[]).map((k) => [k, localisedSub(SUB_PERMISSIONS_EN[k])])
) as Record<SubPermissionKey, SubPermission>;

export const SUB_PERMISSION_KEYS = Object.keys(SUB_PERMISSIONS_EN) as SubPermissionKey[];

export function subPermissionsOf(parent: PanelKey): SubPermission[] {
  return SUB_PERMISSION_KEYS.map((k) => SUB_PERMISSIONS[k]).filter((s) => s.parent === parent);
}

/**
 * Which switch governs a given right-panel VIEW.
 *
 * The registry above is keyed by PanelKey — what the agency flips. Most
 * enforcement sites work in `RightPanelView` instead (what the panel is
 * currently showing), so they need this translation. It lives here, beside the
 * registry, for the reason stated at the top of this file: a panel gated in one
 * place and not another is not gated. RightPanel's body gate and the `/` command
 * palette both read it.
 *
 * Not a `Record<RightPanelView, …>` because importing LayoutContext here would
 * make a constants module depend on a React context; the two consumers pass a
 * real RightPanelView, so the union is still enforced at the call sites.
 */
const VIEW_PANEL_KEYS: Partial<Record<string, PanelKey>> = {
  settings: 'settings',
  connectors: 'connectors',
  /* Abilities has its own switch. It used to ride on Settings, which gave the
     agency no way to grant one without the other and left the launcher row
     (gated by tab id 'abilities') out of step with the body (gated by
     'settings'). Its default still follows Settings — see
     Security::getHandoffPanels. */
  abilities: 'abilities',
  skills: 'skills',
  playbook: 'playbook',
  support: 'support',
  bug: 'bug',
  media: 'library',
  'site-tree': 'site-tree',
  /* This entry was keyed 'branding-kit' — the TAB id, not the view. No
     `activeRightPanel` is ever 'branding-kit' (the view is 'design-system'), so
     of the ten surfaces the branding panel was the one whose body never checked
     its own switch: withholding it removed the pill and left the panel itself
     reachable by any route that set the view directly. */
  'design-system': 'branding-kit',
  'page-preview': 'preview',
  'widget-preview': 'preview',
  tasks: 'preview',
};

/** The switch governing `view`, or undefined when no switch covers it.
 *
 *  'activity' is deliberately absent: it is the initial value of
 *  `activeRightPanel` and the generic empty body, not the Preview surface.
 *  Mapping it would lock the default state of a panel nobody has navigated to. */
export function panelKeyForView(view: string | null | undefined): PanelKey | undefined {
  return view ? VIEW_PANEL_KEYS[view] : undefined;
}

/**
 * What a withheld surface is labelled with, everywhere it still renders.
 *
 * Withheld panels used to be deleted from the tab bar and the launcher, which
 * left no trace that a switch had done anything: the agency checking their own
 * handover saw a shorter list and could not tell it from a bug, and the client
 * saw a product that simply had fewer features. They are now drawn greyed and
 * unclickable with this label instead, so the absence is legible as a decision.
 *
 * One constant because it appears on the pill's tooltip, the launcher row's
 * chip and the panel body — three sites that must not drift into three
 * different names for the same state.
 */
export const HANDOFF_DISABLED_LABEL = 'Disabled by handoff';

/** HANDOFF_DISABLED_LABEL in the current UI language, for display. */
export function handoffDisabledLabel(): string {
  return translate('capabilities.handoffDisabled');
}

/**
 * Whether a withheld surface should be REMOVED from the UI rather than drawn
 * greyed with the label above.
 *
 * It should. The CLIENT, who arrived without the password, is not owed an
 * inventory of what they were denied: a greyed "Connectors — Disabled by
 * handoff" row tells them a feature exists, that someone decided they may not
 * have it, and hands them something to argue with their agency about. They get
 * a product that simply does not have that surface.
 *
 * The greyed row was for the other audience — an agency admin holding a live
 * unlock, who is owed the inventory because they are looking at their own
 * switches. That audience no longer reaches this code: hiddenPanelKeys()
 * returns an empty list for anyone not behind the handover, so an unlocked
 * admin has nothing withheld to draw either way. The label and the disabled
 * pill survive as the fallback for a config that disagrees with the lock
 * state, which should not happen.
 *
 * Chat preview counts as the client: simulating the client is its only job.
 */
export function withheldPanelsAreHidden(): boolean {
  if (previewHidden !== null) return true;
  return isHandoffLocked();
}

function isPanelKey(value: string): value is PanelKey {
  return Object.prototype.hasOwnProperty.call(PANEL_CAPABILITIES, value);
}

function isSubPermissionKey(value: string): value is SubPermissionKey {
  return Object.prototype.hasOwnProperty.call(SUB_PERMISSIONS, value);
}

/* ── Chat preview ──────────────────────────────────────────────────────
   An agency setting toggles up in Settings and has no way to tell what it
   did: the switches only bite for a client who is behind the handover, and
   the admin looking at them is not. Previously the only way to find out was
   to enable handoff, lock yourself out, and log back in as a client.

   Preview stands in for that. It overrides the injected list in memory so
   the whole app — tabs, launcher, search, deep links, and the capabilities
   sent with each prompt — behaves exactly as it will for the client.

   Deliberately ephemeral: never written to the server, never persisted, and
   gone on reload. It cannot lock anyone out, and a preview left running by
   accident cannot become the real state. */
let previewHidden: string[] | null = null;
const previewListeners = new Set<() => void>();

/** Enter preview, withholding exactly `hidden` (panels and sub-permissions). */
export function startPanelPreview(hidden: Array<PanelKey | SubPermissionKey>): void {
  previewHidden = hidden.filter((k) => isPanelKey(k) || isSubPermissionKey(k));
  previewListeners.forEach((fn) => fn());
}

export function stopPanelPreview(): void {
  previewHidden = null;
  previewListeners.forEach((fn) => fn());
}

export function isPreviewingPanels(): boolean {
  return previewHidden !== null;
}

/**
 * Subscribe to preview changes.
 *
 * The gates below are plain functions, not hooks — they are called from
 * ChatContext and from render paths that have no business holding state. So
 * flipping preview mutates a module value that nothing is watching, and the
 * tab strip would keep painting the old set until something else re-rendered.
 * This is the subscribe half of a useSyncExternalStore pair; see
 * hooks/usePanelPreview.ts.
 */
export function subscribePanelPreview(listener: () => void): () => void {
  previewListeners.add(listener);
  return () => { previewListeners.delete(listener); };
}

/**
 * Every key this handover withholds from whoever is looking — panels and
 * sub-permissions alike, unfiltered. See hiddenPanelKeys for who it bites.
 */
function withheldKeys(): string[] {
  /* Preview wins over the injected list, so an admin who is NOT behind the
     handover still sees what the client will. */
  if (previewHidden !== null) return previewHidden;

  /* Not behind the handover → nothing is withheld. Everything downstream —
     the tab strip, the launcher, universal search, the `?settings=` deep
     link, and the capability list sent with each prompt — reads this one
     function, so this single gate is what keeps the unlocked agency on the
     full product. */
  if (!isHandoffLocked()) return [];

  const cfg = window.wposConfig ?? window.wpchatNext;
  const raw = (cfg as { handoffHiddenPanels?: string } | undefined)?.handoffHiddenPanels;
  if (!raw) return [];

  try {
    const parsed = JSON.parse(raw);
    if (!Array.isArray(parsed)) return [];
    return parsed.filter((k): k is string => typeof k === 'string');
  } catch {
    return [];
  }
}

/**
 * Panels this handover withholds FROM WHOEVER IS LOOKING, read from the config
 * the plugin injected.
 *
 * The switches describe what the handover keeps from the CLIENT, so they bite
 * only for someone actually behind it. An agency admin who has just typed the
 * handoff password is not that someone: they are on their own site, holding
 * their own credentials, looking at the switches they set. Applying the
 * withholding to them too meant the person who owns the site got a greyed
 * Connectors row and an agent that refused to open Preview — with no way to
 * get either back short of turning the whole handover off.
 *
 * So the injected list is honoured only while `handoffMode` says this request
 * is locked. It is still SENT to the unlocked admin (the plugin describes the
 * handover, the app decides what to draw — see ReactChatPage's comment on
 * handoffHiddenPanels); this is where that decision is made.
 *
 * The value arrives JSON-encoded because wp_localize_script stringifies array
 * members, which would make an empty list indistinguishable from an absent
 * one. Anything unparseable is treated as "nothing withheld": a config error
 * must not silently strip a paying customer's panels.
 */
export function hiddenPanelKeys(): PanelKey[] {
  return withheldKeys().filter(isPanelKey);
}

/**
 * Sub-permissions withheld from whoever is looking. A sub-permission under a
 * withheld panel is listed too: the panel is gone, so is everything in it.
 */
export function hiddenSubPermissionKeys(): SubPermissionKey[] {
  const withheld = withheldKeys();
  return SUB_PERMISSION_KEYS.filter(
    (k) => withheld.includes(k) || withheld.includes(SUB_PERMISSIONS[k].parent)
  );
}

/** Whether a given surface is available to whoever is looking at the app. */
export function isPanelAvailable(key: string, hidden: PanelKey[] = hiddenPanelKeys()): boolean {
  return !hidden.includes(key as PanelKey);
}

/** Whether a sub-permission (e.g. 'settings.referrals') is available. */
export function isSubPermissionAvailable(
  key: SubPermissionKey,
  hidden: SubPermissionKey[] = hiddenSubPermissionKeys()
): boolean {
  return !hidden.includes(key);
}

/**
 * Every panel withheld — the "chat only, no side panel" handover.
 *
 * Worth its own check: with nothing left to show, the right column and the
 * chip that opens it are suppressed entirely rather than left as an empty
 * frame the client can open onto nothing.
 */
export function allPanelsHidden(hidden: PanelKey[] = hiddenPanelKeys()): boolean {
  return PANEL_KEYS.every((k) => hidden.includes(k));
}

/**
 * The withheld capabilities, in the shape the backend expects on each prompt.
 *
 * Sent per-prompt rather than per-session on purpose: a toggle can be flipped
 * mid-conversation, and a session-scoped copy would keep honouring the state
 * the socket opened with until the client reloaded.
 *
 * Sub-permissions are listed only under a GRANTED panel — under a withheld
 * one the panel's own line already says it, and repeating it is noise.
 */
export function blockedCapabilities(
  hidden: PanelKey[] = hiddenPanelKeys(),
  hiddenSubs: SubPermissionKey[] = hiddenSubPermissionKeys()
): Array<{ key: PanelKey | SubPermissionKey; label: string; capability: string }> {
  /* English on purpose: this goes to the backend, which turns it into the
     agent's refusal instruction. */
  const panels = hidden.map((key) => {
    const def = PANEL_CAPABILITIES_EN[key];
    return { key: key as PanelKey | SubPermissionKey, label: def.label, capability: def.capability };
  });
  const subs = hiddenSubs
    .map((key) => SUB_PERMISSIONS_EN[key])
    .filter((def) => !hidden.includes(def.parent))
    .map((def) => ({
      key: def.key as PanelKey | SubPermissionKey,
      label: `${PANEL_CAPABILITIES_EN[def.parent].label} › ${def.label}`,
      capability: def.capability,
    }));
  return [...panels, ...subs];
}
