/**
 * The Abilities page's client.
 *
 * Two things here are load-bearing beyond "it calls fetch". The switch route
 * takes ONE body shape per kind of switch ({ability}, {group}, {provider},
 * {expose}) and the plugin tells them apart by key, so a wrong key silently
 * flips the wrong thing. And `researchPrompt` is the whole hand-off to the
 * agent for a plugin WPOS does not know: it has to name the files to read and
 * the tool that opens a gate, and tell the agent to stop at a licence or a key
 * rather than go hunting for one.
 */

import { beforeEach, describe, expect, it, vi } from 'vitest';

const wpRestFetch = vi.hoisted(() => vi.fn());
vi.mock('./api', () => ({ wpRestFetch }));

import { abilitiesApi, abilitySlug, decodeEntities, filterGroups, formatTook, plainRunError, researchPrompt, usableCounts, withExposed, type AbilitiesSnapshot, type AbilityGroup, type AbilityRow, type DormantPlugin } from './abilitiesApi';

const row = (name: string, over: Partial<AbilityRow> = {}): AbilityRow => ({
  name,
  namespace: name.split('/')[0],
  label: name,
  description: '',
  summary: '',
  category: 'site',
  category_label: 'Site',
  annotations: { readonly: true, destructive: false, idempotent: true },
  exposed: true,
  mutating: false,
  scope: 'read',
  enabled: true,
  has_input: false,
  tool_name: `ability_${name.replace(/[^a-z0-9]+/g, '_')}`,
  stats: null,
  ...over,
});

const group = (namespace: string, label: string, abilities: AbilityRow[]): AbilityGroup => ({
  namespace,
  label,
  enabled: true,
  count: abilities.length,
  enabled_count: abilities.length,
  mutating_count: 0,
  categories: [],
  abilities,
});

const groups = [
  group('elementor', 'Elementor', [
    row('elementor/build-composition', { summary: 'Build a section from XML' }),
    row('elementor/publish-document', { label: 'Publish' }),
  ]),
  group('acf', 'Advanced Custom Fields', [row('acf/field-groups', { tool_name: 'ability_acf_field_groups' })]),
];

describe('filterGroups', () => {
  it('returns the same groups for an empty or blank query', () => {
    expect(filterGroups(groups, '')).toBe(groups);
    expect(filterGroups(groups, '   ')).toBe(groups);
  });

  it('keeps a whole group when the group itself matches', () => {
    const out = filterGroups(groups, 'ELEMENTOR');
    expect(out.map((g) => g.namespace)).toEqual(['elementor']);
    expect(out[0].abilities).toHaveLength(2);
  });

  it('narrows to the abilities that match by name, label, summary or tool name', () => {
    expect(filterGroups(groups, 'xml')[0].abilities.map((a) => a.name)).toEqual(['elementor/build-composition']);
    expect(filterGroups(groups, 'publish')[0].abilities.map((a) => a.name)).toEqual(['elementor/publish-document']);
    expect(filterGroups(groups, 'ability_acf_field')[0].namespace).toBe('acf');
  });

  it('drops groups with nothing left, and does not mutate its input', () => {
    expect(filterGroups(groups, 'nothing-like-this')).toEqual([]);
    expect(groups[0].abilities).toHaveLength(2);
  });
});

describe('abilitySlug', () => {
  it('is the part after the namespace', () => {
    expect(abilitySlug('wpos-test/read')).toBe('read');
    expect(abilitySlug('no-namespace')).toBe('no-namespace');
  });
});

describe('researchPrompt', () => {
  const plugin: DormantPlugin = {
    file: 'fake-gated/fake-gated.php',
    name: 'Fake Gated',
    version: '1.4.0',
    plugin_dir: 'wp-content/plugins/fake-gated',
    ability_files: Array.from({ length: 11 }, (_, i) => `includes/abilities-${i}.php`),
    abilities: 0,
  };

  it('names the plugin, the files to read and the tool that opens a gate', () => {
    const prompt = researchPrompt(plugin);
    expect(prompt).toContain('"Fake Gated" (fake-gated/fake-gated.php, v1.4.0)');
    expect(prompt).toContain('wp-content/plugins/fake-gated/includes/abilities-0.php');
    expect(prompt).toContain('wp_abilities_open_gate');
    expect(prompt).toContain('wp_abilities_api_init');
  });

  it('caps the file list so the prompt stays a prompt', () => {
    const prompt = researchPrompt(plugin);
    expect(prompt).toContain('abilities-7.php');
    expect(prompt).not.toContain('abilities-8.php');
  });

  it('tells the agent to stop at a licence or an API key', () => {
    expect(researchPrompt(plugin)).toMatch(/licence, a connection or an API key, stop/);
  });
});

describe('abilitiesApi', () => {
  beforeEach(() => {
    wpRestFetch.mockReset();
    wpRestFetch.mockResolvedValue({});
  });

  const rawLast = () => wpRestFetch.mock.calls[wpRestFetch.mock.calls.length - 1];
  const lastCall = () => {
    const [path, init] = rawLast() as [string, { method?: string; body?: string } | undefined];
    return { path, method: init?.method, body: init?.body ? JSON.parse(init.body) : undefined };
  };

  it('asks for schemas only when told to', async () => {
    await abilitiesApi.get();
    expect(lastCall().path).toBe('/abilities');
    await abilitiesApi.get(true);
    expect(lastCall().path).toBe('/abilities?schemas=true');
  });

  it('sends one body shape per kind of switch', async () => {
    await abilitiesApi.setAbility('acf/field-groups', false);
    expect(lastCall()).toEqual({ path: '/abilities', method: 'PATCH', body: { ability: 'acf/field-groups', enabled: false } });

    await abilitiesApi.setGroup('acf', true);
    expect(lastCall().body).toEqual({ group: 'acf', enabled: true });

    await abilitiesApi.setProvider('acf', true);
    expect(lastCall().body).toEqual({ provider: 'acf', enabled: true });

    await abilitiesApi.setExposed('acf/hidden', true);
    expect(lastCall().body).toEqual({ expose: 'acf/hidden', enabled: true });
  });

  it('addresses rules by id', async () => {
    await abilitiesApi.setRuleEnabled('rule_0123456789', false);
    expect(lastCall()).toEqual({ path: '/abilities/rules/rule_0123456789', method: 'PATCH', body: { enabled: false } });

    await abilitiesApi.deleteRule('rule_0123456789');
    expect(lastCall()).toEqual({ path: '/abilities/rules/rule_0123456789', method: 'DELETE', body: undefined });
  });

  it('keeps the namespace slash in an ability path, and wraps try-it input', async () => {
    await abilitiesApi.getOne('elementor/get-page-structure');
    expect(lastCall().path).toBe('/abilities/elementor/get-page-structure');

    await abilitiesApi.run('elementor/get-page-structure', { post_id: 9 });
    expect(lastCall()).toEqual({ path: '/abilities/elementor/get-page-structure/run', method: 'POST', body: { input: { post_id: 9 } } });
  });

  it('gives the slow calls room: a rescan reads every plugin, a run is someone else\'s code', async () => {
    await abilitiesApi.rescan();
    expect(rawLast()).toEqual(['/abilities/scan', { method: 'POST', timeout: 60_000 }]);
    await abilitiesApi.run('core/get-site-info', null);
    expect((rawLast() as [string, { timeout: number }])[1].timeout).toBe(60_000);
  });

  it('clears the run log', async () => {
    await abilitiesApi.clearRuns();
    expect(lastCall()).toEqual({ path: '/abilities/runs', method: 'DELETE', body: undefined });
  });
});

describe('usableCounts', () => {
  it('counts an ability as usable only when it, its group, and its exposure are all on', () => {
    const groups: AbilityGroup[] = [
      { namespace: 'a', label: 'A', enabled: true, count: 3, enabled_count: 3, mutating_count: 0, categories: [], abilities: [row('a/one'), row('a/two', { exposed: false }), row('a/three', { enabled: false })] },
      { namespace: 'b', label: 'B', enabled: false, count: 1, enabled_count: 1, mutating_count: 0, categories: [], abilities: [row('b/one')] },
    ];
    expect(usableCounts(groups)).toEqual({ usable: 1, total: 4, hidden: 1 });
  });
});

describe('withExposed', () => {
  const snap = (): AbilitiesSnapshot => ({
    supported: true, wp_version: '6.9', total: 1, enabled_total: 1,
    groups: [{ namespace: 'a', label: 'A', enabled: true, count: 1, enabled_count: 1, mutating_count: 0, categories: [], abilities: [row('a/hidden', { exposed: false })] }],
    settings: { disabled: [], disabled_groups: [], exposed: [], updated_at: 0 },
    recent_runs: [], elementor: null,
  });

  it('sets the ability and the owner override list both ways', () => {
    const on = withExposed(snap(), 'a/hidden', true);
    expect(on.groups[0].abilities[0].exposed).toBe(true);
    expect(on.settings.exposed).toEqual(['a/hidden']);
    const off = withExposed(on, 'a/hidden', false);
    expect(off.groups[0].abilities[0].exposed).toBe(false);
    expect(off.settings.exposed).toEqual([]);
  });
});

describe('display helpers', () => {
  it('decodes the HTML entities WordPress hands back', () => {
    expect(decodeEntities('"Saqlain&#039;s WordPress" &amp; &lt;b&gt; &#x2014; &quot;x&quot;')).toBe('"Saqlain\'s WordPress" & <b> \u2014 "x"');
    expect(decodeEntities('&bogus; &#0;')).toBe('&bogus; &#0;');
  });

  it('says "<1 ms" for a sub-millisecond run, not "0 ms"', () => {
    expect(formatTook(0)).toBe('<1 ms');
    expect(formatTook(12)).toBe('12 ms');
  });

  it('maps ability error codes to plain sentences', () => {
    expect(plainRunError('wpos_ability_invalid_input')).toMatch(/did not match/);
    expect(plainRunError('something_else')).toBeNull();
    expect(plainRunError(undefined)).toBeNull();
  });
});
