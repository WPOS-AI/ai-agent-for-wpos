/**
 * Typed client for /wpcursor/v1/abilities — the Abilities page.
 *
 * The WordPress Abilities API catalog on this site, grouped by the plugin
 * that registered each ability (Elementor, WooCommerce, …), with the owner's
 * per-ability and per-group switches, the site-MCP tool name each ability
 * gets, and the recent-run log.
 */

import { wpRestFetch } from './api';
import { ERR_ABILITY_NOT_FOUND, ERR_ABILITY_NOT_RUNNABLE } from '../constants/legacyProtocol';

export type AbilityScope = 'read' | 'write' | 'admin';

export interface AbilityAnnotations {
  readonly: boolean | null;
  destructive: boolean | null;
  idempotent: boolean | null;
}

export interface AbilityStats {
  runs: number;
  failures: number;
  last_at: number;
  last_ok: boolean;
}

export interface AbilityRow {
  name: string;
  namespace: string;
  label: string;
  description: string;
  summary: string;
  category: string;
  category_label: string;
  annotations: AbilityAnnotations;
  exposed: boolean;
  mutating: boolean;
  scope: AbilityScope;
  enabled: boolean;
  has_input: boolean;
  tool_name: string;
  stats: AbilityStats | null;
  input_schema?: Record<string, unknown> | null;
  output_schema?: Record<string, unknown> | null;
}

export interface AbilityGroup {
  namespace: string;
  label: string;
  enabled: boolean;
  count: number;
  enabled_count: number;
  mutating_count: number;
  categories: string[];
  abilities: AbilityRow[];
}

export interface AbilityRun {
  name: string;
  caller: 'site-mcp' | 'backend' | 'spa' | 'wp-cli' | 'unknown';
  ok: boolean;
  took_ms: number;
  at: number;
  error: { code?: string; message?: string } | null;
}

export interface ElementorNativeStatus {
  available: boolean;
  elementor_version: string | null;
  elementor_pro_version: string | null;
  atomic_editor_active: boolean | null;
  blockers: string[];
}

/** A plugin WPOS knows how to switch on (ACF, Jetpack, Elementor's Atomic Editor, …). */
export interface AbilityProvider {
  id: string;
  label: string;
  active: boolean;
  active_file: string | null;
  namespaces: string[];
  /** One sentence: what stands between install and registration. */
  gate: string;
  /** true closed, false open, null unknown. */
  gated: boolean | null;
  /** Whether WPOS can open it (an API key or a licence is the owner's to supply). */
  openable: boolean;
  enabled_by_wpos: boolean;
  abilities: number;
  docs_url: string | null;
  note: string;
}

/** A plugin whose source ships Abilities API code but registers nothing. */
export interface DormantPlugin {
  file: string;
  name: string;
  version: string;
  plugin_dir: string;
  ability_files: string[];
  abilities: number;
}

export type AbilityRuleType = 'filter_true' | 'filter_false' | 'option' | 'constant' | 'php';

export interface AbilityRule {
  id: string;
  type: AbilityRuleType;
  label: string;
  plugin: string;
  hook?: string;
  option?: string;
  name?: string;
  value?: unknown;
  code?: string;
  enabled: boolean;
  source: 'owner' | 'agent';
  created_at: number;
  last_error: string | null;
}

export interface AbilityGates {
  providers: AbilityProvider[];
  dormant: DormantPlugin[];
  contributing: { file: string; name: string; version: string; abilities: number }[];
  rules: AbilityRule[];
  /** The owner's overrides only; an ability's own callability is its `exposed` flag. */
  owner_exposed_overrides: string[];
  how_to_call: string;
  research_hint: string;
}

export interface AbilitiesSnapshot {
  supported: boolean;
  wp_version: string;
  total: number;
  enabled_total: number;
  groups: AbilityGroup[];
  settings: { disabled: string[]; disabled_groups: string[]; exposed?: string[]; updated_at: number };
  recent_runs: AbilityRun[];
  elementor: ElementorNativeStatus | null;
  gates?: AbilityGates;
}

export interface AbilityRunResult {
  name: string;
  ran_as_user_id: number;
  took_ms: number;
  result: unknown;
}

export const abilitiesApi = {
  get(withSchemas = false): Promise<AbilitiesSnapshot> {
    return wpRestFetch<AbilitiesSnapshot>(withSchemas ? '/abilities?schemas=true' : '/abilities');
  },

  getOne(name: string): Promise<AbilityRow> {
    return wpRestFetch<AbilityRow>(`/abilities/${name}`);
  },

  setAbility(name: string, enabled: boolean): Promise<AbilitiesSnapshot> {
    return wpRestFetch<AbilitiesSnapshot>('/abilities', {
      method: 'PATCH',
      body: JSON.stringify({ ability: name, enabled }),
    });
  },

  setGroup(namespace: string, enabled: boolean): Promise<AbilitiesSnapshot> {
    return wpRestFetch<AbilitiesSnapshot>('/abilities', {
      method: 'PATCH',
      body: JSON.stringify({ group: namespace, enabled }),
    });
  },

  /** Open or close a known plugin's own gate. */
  setProvider(id: string, enabled: boolean): Promise<AbilitiesSnapshot> {
    return wpRestFetch<AbilitiesSnapshot>('/abilities', {
      method: 'PATCH',
      body: JSON.stringify({ provider: id, enabled }),
    });
  },

  /** Make an ability its author left unexposed callable by agents (next request). */
  setExposed(name: string, exposed: boolean): Promise<AbilitiesSnapshot> {
    return wpRestFetch<AbilitiesSnapshot>('/abilities', {
      method: 'PATCH',
      body: JSON.stringify({ expose: name, enabled: exposed }),
    });
  },

  setRuleEnabled(id: string, enabled: boolean): Promise<AbilitiesSnapshot> {
    return wpRestFetch<AbilitiesSnapshot>(`/abilities/rules/${encodeURIComponent(id)}`, {
      method: 'PATCH',
      body: JSON.stringify({ enabled }),
    });
  },

  deleteRule(id: string): Promise<AbilitiesSnapshot> {
    return wpRestFetch<AbilitiesSnapshot>(`/abilities/rules/${encodeURIComponent(id)}`, { method: 'DELETE' });
  },

  /** Re-read every active plugin's source for Abilities API code. */
  rescan(): Promise<AbilitiesSnapshot> {
    return wpRestFetch<AbilitiesSnapshot>('/abilities/scan', { method: 'POST', timeout: 60_000 });
  },

  /** Read-only abilities only; the route refuses the rest. */
  run(name: string, input: unknown): Promise<AbilityRunResult> {
    return wpRestFetch<AbilityRunResult>(`/abilities/${name}/run`, {
      method: 'POST',
      body: JSON.stringify({ input }),
      timeout: 60_000,
    });
  },

  clearRuns(): Promise<{ cleared: boolean }> {
    return wpRestFetch<{ cleared: boolean }>('/abilities/runs', { method: 'DELETE' });
  },
};

/**
 * What to hand the WPOS agent for a plugin whose abilities are dormant: the
 * files to read and the procedure, so "Ask WPOS" is one click.
 */
export function researchPrompt(plugin: DormantPlugin): string {
  const files = plugin.ability_files.slice(0, 8).map((f) => `${plugin.plugin_dir}/${f}`).join(', ');
  return (
    `The plugin "${plugin.name}" (${plugin.file}, v${plugin.version}) ships WordPress Abilities API code but registers no abilities on this site. ` +
    `Research why and turn them on: read ${files}; find what guards its add_action('wp_abilities_api_init', …) call ` +
    `(an option flag, a filter that defaults to false, a constant, a feature toggle, or a licence/API key); ` +
    `then open it with an ability rule (wp_abilities_open_gate / ability-gates add_rule), verify with the abilities listing, ` +
    `and tell me what you changed. If it needs a licence, a connection or an API key, stop and tell me what I need to do instead.`
  );
}

/** "wpos-test/read" → "read"; the part after the namespace, humanised. */
export function abilitySlug(name: string): string {
  const slash = name.indexOf('/');
  return slash >= 0 ? name.slice(slash + 1) : name;
}

/** Filter groups by a search string over names, labels and summaries. */
export function filterGroups(groups: AbilityGroup[], query: string): AbilityGroup[] {
  const q = query.trim().toLowerCase();
  if (!q) return groups;
  return groups
    .map((g) => {
      const groupHit = g.label.toLowerCase().includes(q) || g.namespace.toLowerCase().includes(q);
      const abilities = groupHit
        ? g.abilities
        : g.abilities.filter(
            (a) =>
              a.name.toLowerCase().includes(q) ||
              a.label.toLowerCase().includes(q) ||
              a.summary.toLowerCase().includes(q) ||
              a.tool_name.toLowerCase().includes(q),
          );
      return { ...g, abilities };
    })
    .filter((g) => g.abilities.length > 0);
}

/** Usable by an agent: switched on (and its group), and exposed by its author or the owner. */
export function isUsable(ability: AbilityRow, group: AbilityGroup): boolean {
  return group.enabled && ability.enabled && ability.exposed;
}

/** Header counts: usable abilities, all abilities, and those hidden by the plugin that added them. */
export function usableCounts(groups: AbilityGroup[]): { usable: number; total: number; hidden: number } {
  let usable = 0;
  let total = 0;
  let hidden = 0;
  for (const g of groups) {
    for (const a of g.abilities) {
      total++;
      if (!a.exposed) hidden++;
      if (isUsable(a, g)) usable++;
    }
  }
  return { usable, total, hidden };
}

/**
 * The snapshot with one ability's exposure set. The PATCH answers with a
 * catalog built in the same request, before the override reaches the
 * registered ability's meta, so its `exposed` flag is one step behind.
 */
export function withExposed(snapshot: AbilitiesSnapshot, name: string, exposed: boolean): AbilitiesSnapshot {
  const toggle = (list: string[] | undefined): string[] => {
    const rest = (list ?? []).filter((n) => n !== name);
    return exposed ? [...rest, name] : rest;
  };
  return {
    ...snapshot,
    groups: snapshot.groups.map((g) => ({
      ...g,
      abilities: g.abilities.map((a) => (a.name === name ? { ...a, exposed } : a)),
    })),
    settings: { ...snapshot.settings, exposed: toggle(snapshot.settings.exposed) },
    gates: snapshot.gates ? { ...snapshot.gates, owner_exposed_overrides: toggle(snapshot.gates.owner_exposed_overrides) } : snapshot.gates,
  };
}

const RUN_ERRORS: Record<string, string> = {
  wpos_ability_invalid_input: 'The input did not match what this ability expects.',
  wpos_ability_permission_denied: 'The user it ran as is not allowed to do this.',
  wpos_ability_failed: 'The ability ran but failed.',
  wpos_ability_disabled: 'This ability is switched off on this site.',
  [ERR_ABILITY_NOT_RUNNABLE]: 'This ability is not available to agents.',
  wpos_ability_not_readonly: 'Only read-only abilities can be tried from this page.',
  [ERR_ABILITY_NOT_FOUND]: 'This ability is not registered on this site.',
  wpos_ability_no_run_user: 'There is no administrator to run it as.',
  ability_reported_error: 'The ability reported an error.',
};

/** A plain sentence for an ability error code, or null when there is none for it. */
export function plainRunError(code: string | undefined | null): string | null {
  return code ? RUN_ERRORS[code] ?? null : null;
}

const CALLERS: Record<AbilityRun['caller'], { label: string; title: string }> = {
  'site-mcp': { label: 'MCP agent', title: 'Run by an agent connected to this site over MCP' },
  backend: { label: 'WPOS agent', title: 'Run by the WPOS agent' },
  spa: { label: 'You', title: 'Run by a logged-in user, e.g. from "Try it" on this page' },
  'wp-cli': { label: 'WP-CLI', title: 'Run from the command line' },
  unknown: { label: 'Unknown', title: 'The caller could not be identified' },
};

/** Who ran it, in plain words. */
export function callerLabel(caller: string): { label: string; title: string } {
  return CALLERS[caller as AbilityRun['caller']] ?? { label: caller, title: 'Who ran it' };
}

/** "0 ms" reads as broken: the timer is real, the run was just under a millisecond. */
export function formatTook(ms: number): string {
  return ms < 1 ? '<1 ms' : `${ms} ms`;
}

const NAMED_ENTITIES: Record<string, string> = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: '\u00a0', hellip: '…', ndash: '–', mdash: '—', lsquo: '‘', rsquo: '’', ldquo: '“', rdquo: '”' };

/** WordPress hands back HTML-encoded strings (get_bloginfo → "Saqlain&#039;s"); show them as text. */
export function decodeEntities(text: string): string {
  return text.replace(/&(#x[0-9a-f]+|#[0-9]+|[a-z]+);/gi, (whole, body: string) => {
    if (body[0] === '#') {
      const cp = body[1] === 'x' || body[1] === 'X' ? parseInt(body.slice(2), 16) : parseInt(body.slice(1), 10);
      return Number.isFinite(cp) && cp > 0 && cp <= 0x10ffff ? String.fromCodePoint(cp) : whole;
    }
    return NAMED_ENTITIES[body.toLowerCase()] ?? whole;
  });
}
