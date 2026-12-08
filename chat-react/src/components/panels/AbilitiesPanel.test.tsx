/**
 * The Abilities page.
 *
 * What an owner does here decides what every agent can do on their site, so
 * the tests follow the clicks that matter: a switch reaches the right API call
 * with the right target, the page redraws from what the server answered (not
 * from what was clicked), a refusal is shown and nothing pretends to have
 * changed, a gate that is not WPOS's to open offers no switch, and "Ask WPOS
 * to enable" drops a real research brief into the chat composer.
 */

import * as React from 'react';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const api = vi.hoisted(() => ({
  get: vi.fn(),
  getOne: vi.fn(),
  setAbility: vi.fn(),
  setGroup: vi.fn(),
  setProvider: vi.fn(),
  setExposed: vi.fn(),
  setRuleEnabled: vi.fn(),
  deleteRule: vi.fn(),
  rescan: vi.fn(),
  run: vi.fn(),
  clearRuns: vi.fn(),
}));

vi.mock('../../services/abilitiesApi', async (importOriginal) => {
  const real = await importOriginal<typeof import('../../services/abilitiesApi')>();
  return { ...real, abilitiesApi: api };
});

import { AbilitiesPanel } from './AbilitiesPanel';
import { chatInputBus } from '../../services/chatInputBus';
import type { AbilitiesSnapshot, AbilityRow } from '../../services/abilitiesApi';

const row = (name: string, over: Partial<AbilityRow> = {}): AbilityRow => ({
  name,
  namespace: name.split('/')[0],
  label: `Label of ${name}`,
  description: '',
  summary: `Does ${name}`,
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

const snapshot = (over: Partial<AbilitiesSnapshot> = {}): AbilitiesSnapshot => ({
  supported: true,
  wp_version: '6.9',
  total: 3,
  enabled_total: 3,
  groups: [
    {
      namespace: 'elementor', label: 'Elementor', enabled: true, count: 2, enabled_count: 2, mutating_count: 1, categories: [],
      abilities: [
        row('elementor/get-page-structure'),
        row('elementor/build-composition', { mutating: true, scope: 'write', annotations: { readonly: false, destructive: false, idempotent: false } }),
      ],
    },
    {
      namespace: 'acf', label: 'Advanced Custom Fields', enabled: true, count: 1, enabled_count: 1, mutating_count: 0, categories: [],
      abilities: [row('acf/hidden-thing', { exposed: false })],
    },
  ],
  settings: { disabled: [], disabled_groups: [], exposed: [], updated_at: 0 },
  recent_runs: [],
  elementor: null,
  gates: {
    providers: [
      { id: 'fluentform', label: 'Fluent Forms', active: true, active_file: 'fluentform/fluentform.php', namespaces: [], gate: 'Off until MCP is enabled in its settings.', gated: true, openable: true, enabled_by_wpos: false, abilities: 0, docs_url: null, note: '' },
      { id: 'akismet', label: 'Akismet', active: true, active_file: 'akismet/akismet.php', namespaces: [], gate: 'Needs an API key.', gated: true, openable: false, enabled_by_wpos: false, abilities: 0, docs_url: null, note: '' },
    ],
    dormant: [
      { file: 'fake-gated/fake-gated.php', name: 'Fake Gated', version: '1.0.0', plugin_dir: 'wp-content/plugins/fake-gated', ability_files: ['inc/abilities.php'], abilities: 0 },
    ],
    contributing: [],
    rules: [],
    owner_exposed_overrides: [],
    how_to_call: '',
    research_hint: '',
  },
  ...over,
});

const loaded = async () => { await screen.findByText('Elementor'); };

beforeEach(() => {
  Object.values(api).forEach((fn) => fn.mockReset());
  api.get.mockResolvedValue(snapshot());
});

afterEach(cleanup);

describe('AbilitiesPanel', () => {
  it('lists each plugin as a group, with its abilities and what a caller needs', async () => {
    render(<AbilitiesPanel />);
    await loaded();

    // acf/hidden-thing is not exposed, so it is not usable and is called out.
    expect(screen.getByText(/2 of 3 abilities usable by agents across 2 groups · 1 hidden by the plugin that added it\./)).toBeTruthy();
    expect(screen.getByText('2/2 on')).toBeTruthy();
    expect(screen.getByText('0/1 on')).toBeTruthy();
    expect(screen.getByText('Advanced Custom Fields')).toBeTruthy();
    expect(screen.getByText('elementor/*')).toBeTruthy();
    // Two groups open by default, so the rows are there without a click.
    expect(screen.getByText('write scope')).toBeTruthy();
    expect(screen.getByText('not exposed')).toBeTruthy();
  });

  it('draws ON and OFF switches like the Settings toggles, so OFF does not read as disabled (ISS-2061 #10)', async () => {
    render(<AbilitiesPanel />);
    await loaded();
    const switches = screen.getAllByRole('switch') as HTMLButtonElement[];
    const on = switches.find((s) => s.getAttribute('aria-checked') === 'true')!;
    const off = switches.find((s) => s.getAttribute('aria-checked') === 'false')!;
    expect(on.style.background).toContain('--accent-green');
    expect(off.style.background).toContain('--border-composer');
    for (const s of [on, off]) {
      expect((s.firstElementChild as HTMLElement).style.background).toMatch(/#fff|255, 255, 255/i);
    }
  });

  it('says so when WordPress has no Abilities API', async () => {
    api.get.mockResolvedValue(snapshot({ supported: false, wp_version: '6.8.1', groups: [], total: 0, enabled_total: 0, gates: undefined }));
    render(<AbilitiesPanel />);
    expect(await screen.findByText(/WordPress 6\.8\.1 has no Abilities API/)).toBeTruthy();
  });

  it('renders switches as divs so the page-wide button reset cannot blank the track', async () => {
    render(<AbilitiesPanel />);
    await loaded();
    const toggle = screen.getByRole('switch', { name: 'Allow elementor/get-page-structure' });
    expect(toggle.tagName).toBe('DIV');
    expect((toggle as HTMLElement).style.background).toContain('--accent-green');
  });

  it('switches one ability off and redraws from the server\'s answer', async () => {
    const after = snapshot({ enabled_total: 2 });
    after.groups[0].abilities[0].enabled = false;
    api.setAbility.mockResolvedValue(after);

    render(<AbilitiesPanel />);
    await loaded();
    const toggle = screen.getByRole('switch', { name: 'Allow elementor/get-page-structure' });
    expect(toggle.getAttribute('aria-checked')).toBe('true');

    fireEvent.click(toggle);
    expect(api.setAbility).toHaveBeenCalledWith('elementor/get-page-structure', false);
    await waitFor(() => expect(screen.getByRole('switch', { name: 'Allow elementor/get-page-structure' }).getAttribute('aria-checked')).toBe('false'));
    expect(screen.getByText(/1 of 3 abilities usable/)).toBeTruthy();
  });

  it('switches a whole group without also toggling the card open or shut', async () => {
    api.setGroup.mockResolvedValue(snapshot());
    render(<AbilitiesPanel />);
    await loaded();

    fireEvent.click(screen.getByRole('switch', { name: 'Allow every Elementor ability' }));
    expect(api.setGroup).toHaveBeenCalledWith('elementor', false);
    await waitFor(() => expect(screen.getByRole('switch', { name: 'Allow elementor/get-page-structure' })).toBeTruthy());
  });

  it('shows a refusal and leaves the switch where it was', async () => {
    api.setAbility.mockRejectedValue(new Error('This site is handed off; abilities are locked.'));
    render(<AbilitiesPanel />);
    await loaded();

    fireEvent.click(screen.getByRole('switch', { name: 'Allow elementor/get-page-structure' }));
    expect(await screen.findByText(/handed off/)).toBeTruthy();
    expect(screen.getByRole('switch', { name: 'Allow elementor/get-page-structure' }).getAttribute('aria-checked')).toBe('true');
  });

  it('opens a known plugin\'s gate, and offers no switch for one only the owner can open', async () => {
    api.setProvider.mockResolvedValue(snapshot());
    render(<AbilitiesPanel />);
    await loaded();

    expect(screen.getByText('Turn on more')).toBeTruthy();
    fireEvent.click(screen.getByRole('switch', { name: 'Turn on Fluent Forms abilities' }));
    expect(api.setProvider).toHaveBeenCalledWith('fluentform', true);

    expect(screen.getByText('needs you')).toBeTruthy();
    expect(screen.queryByRole('switch', { name: 'Turn on Akismet abilities' })).toBeNull();
  });

  it('hands a dormant plugin to the agent as a research brief in the composer', async () => {
    const heard: string[] = [];
    const unsubscribe = chatInputBus.subscribe((text) => heard.push(text));
    render(<AbilitiesPanel />);
    await loaded();

    fireEvent.click(screen.getByRole('button', { name: 'Ask WPOS to enable' }));
    unsubscribe();

    expect(heard).toHaveLength(1);
    expect(heard[0]).toContain('"Fake Gated"');
    expect(heard[0]).toContain('wp-content/plugins/fake-gated/inc/abilities.php');
    expect(heard[0]).toContain('wp_abilities_open_gate');
  });

  it('rescans on request', async () => {
    api.rescan.mockResolvedValue(snapshot());
    render(<AbilitiesPanel />);
    await loaded();
    fireEvent.click(screen.getByRole('button', { name: 'Rescan plugins' }));
    expect(api.rescan).toHaveBeenCalledTimes(1);
  });

  it('lets the owner expose an ability its author hid, from the ability\'s own row', async () => {
    api.getOne.mockResolvedValue(row('acf/hidden-thing', { exposed: false, input_schema: null }));
    api.setExposed.mockResolvedValue(snapshot());
    render(<AbilitiesPanel />);
    await loaded();

    fireEvent.click(screen.getByText('acf/hidden-thing'));
    const expose = await screen.findByRole('switch', { name: 'Expose acf/hidden-thing to agents' });
    expect(expose.getAttribute('aria-checked')).toBe('false');
    // A hidden ability can not be tried from the page either.
    expect(screen.queryByText(/Try it/)).toBeNull();

    fireEvent.click(expose);
    expect(api.setExposed).toHaveBeenCalledWith('acf/hidden-thing', true);
  });

  it('redraws the row after expose and un-expose, without a Refresh', async () => {
    api.getOne.mockResolvedValue(row('acf/hidden-thing', { exposed: false, input_schema: null }));
    // The PATCH answers with a catalog built before the override landed.
    api.setExposed.mockImplementation(async () => snapshot());
    render(<AbilitiesPanel />);
    await loaded();

    fireEvent.click(screen.getByText('acf/hidden-thing'));
    fireEvent.click(await screen.findByRole('switch', { name: 'Expose acf/hidden-thing to agents' }));

    await waitFor(() => expect(screen.getByRole('switch', { name: 'Expose acf/hidden-thing to agents' }).getAttribute('aria-checked')).toBe('true'));
    expect(screen.queryByText('not exposed')).toBeNull();
    expect(screen.getByText(/Try it/)).toBeTruthy();
    expect(screen.getByText(/3 of 3 abilities usable by agents across 2 groups\./)).toBeTruthy();
    expect(screen.getByText('1/1 on')).toBeTruthy();

    // And back: the switch stays, the badge returns, Run is gone.
    fireEvent.click(screen.getByRole('switch', { name: 'Expose acf/hidden-thing to agents' }));
    expect(api.setExposed).toHaveBeenLastCalledWith('acf/hidden-thing', false);
    await waitFor(() => expect(screen.getByRole('switch', { name: 'Expose acf/hidden-thing to agents' }).getAttribute('aria-checked')).toBe('false'));
    expect(screen.getByText('not exposed')).toBeTruthy();
    expect(screen.queryByText(/Try it/)).toBeNull();
    expect(screen.getByText(/2 of 3 abilities usable/)).toBeTruthy();
  });

  it('calls a write ability "write" everywhere, destructive or not', async () => {
    const s = snapshot();
    s.groups[0].abilities[1].annotations.destructive = true;
    api.get.mockResolvedValue(s);
    render(<AbilitiesPanel />);
    await loaded();
    expect(screen.getByText('1 write')).toBeTruthy();
    expect(screen.getByText('write').getAttribute('title')).toMatch(/delete or overwrite/);
    expect(screen.queryByText('destructive')).toBeNull();
  });

  it('hides Copy when an ability takes no input', async () => {
    api.getOne.mockResolvedValue(row('elementor/get-page-structure', { input_schema: null }));
    render(<AbilitiesPanel />);
    await loaded();
    fireEvent.click(screen.getByText('elementor/get-page-structure'));
    expect(await screen.findByText('No input.')).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Copy' })).toBeNull();
  });

  it('shows a try-it result as text, not HTML entities', async () => {
    api.getOne.mockResolvedValue(row('elementor/get-page-structure'));
    api.run.mockResolvedValue({ name: 'elementor/get-page-structure', ran_as_user_id: 1, took_ms: 0, result: { name: 'Saqlain&#039;s WordPress' } });
    render(<AbilitiesPanel />);
    await loaded();
    fireEvent.click(screen.getByText('elementor/get-page-structure'));
    fireEvent.click(await screen.findByRole('button', { name: 'Run' }));
    expect(await screen.findByText(/"Saqlain's WordPress"/)).toBeTruthy();
    expect(screen.getByText(/<1 ms/)).toBeTruthy();
  });

  it('explains a failed run in plain words, with the full message a click away', async () => {
    api.get.mockResolvedValue(snapshot({
      recent_runs: [{ name: 'acf/get-x', caller: 'spa', ok: false, took_ms: 0, at: Math.floor(Date.now() / 1000), error: { code: 'wpos_ability_invalid_input', message: 'Ability "acf/get-x" has invalid input. Reason: id is a required property of input.' } }],
    }));
    render(<AbilitiesPanel />);
    await loaded();

    expect(screen.getByText('You').getAttribute('title')).toMatch(/Try it/);
    expect(screen.getByText('<1 ms')).toBeTruthy();
    const err = screen.getByRole('button', { name: /did not match/ });
    expect(err.getAttribute('title')).toContain('id is a required property of input.');
    fireEvent.click(err);
    expect(screen.getByText(/id is a required property of input\.\s*Code: wpos_ability_invalid_input/)).toBeTruthy();
  });

  it('links an inactive Elementor abilities module to the setting that turns it on', async () => {
    (window as unknown as { wposConfig?: { adminUrl: string } }).wposConfig = { adminUrl: 'https://site.test/wp-admin/' };
    api.get.mockResolvedValue(snapshot({
      elementor: { available: false, elementor_version: '4.2.4', elementor_pro_version: null, atomic_editor_active: null, blockers: ['Elementor did not register its abilities on this site (its MCP module is inactive).'] },
    }));
    render(<AbilitiesPanel />);
    const link = await screen.findByRole('link', { name: 'Elementor → Settings → Features' });
    expect(link.getAttribute('href')).toBe('https://site.test/wp-admin/admin.php?page=elementor-settings#tab-experiments');
    delete (window as unknown as { wposConfig?: unknown }).wposConfig;
  });

  it('runs a read-only ability from the page and never offers that for one that writes', async () => {
    api.getOne.mockImplementation(async (name: string) => row(name, name.includes('build') ? { mutating: true, scope: 'write' } : {}));
    api.run.mockResolvedValue({ name: 'elementor/get-page-structure', ran_as_user_id: 1, took_ms: 12, result: { elements: [] } });
    render(<AbilitiesPanel />);
    await loaded();

    fireEvent.click(screen.getByText('elementor/get-page-structure'));
    fireEvent.click(await screen.findByRole('button', { name: 'Run' }));
    await waitFor(() => expect(api.run).toHaveBeenCalledTimes(1));
    expect(api.run.mock.calls[0][0]).toBe('elementor/get-page-structure');

    fireEvent.click(screen.getByText('elementor/build-composition'));
    expect(await screen.findByText(/they are not run from this page/)).toBeTruthy();
    expect(screen.getAllByRole('button', { name: 'Run' })).toHaveLength(1);
  });

  it('hides the gates while searching and narrows the groups', async () => {
    render(<AbilitiesPanel />);
    await loaded();

    fireEvent.change(screen.getByPlaceholderText(/Search abilities/), { target: { value: 'hidden-thing' } });
    expect(screen.queryByText('Turn on more')).toBeNull();
    expect(screen.queryByText('elementor/*')).toBeNull();
    expect(screen.getByText('acf/*')).toBeTruthy();

    fireEvent.change(screen.getByPlaceholderText(/Search abilities/), { target: { value: 'zzzz' } });
    expect(screen.getByText('Nothing matches.')).toBeTruthy();
  });

  it('reports a failed load instead of an empty page', async () => {
    api.get.mockRejectedValue(new Error('Network down'));
    render(<AbilitiesPanel />);
    expect(await screen.findByText('Network down')).toBeTruthy();
    expect(within(document.body).queryByText('Elementor')).toBeNull();
  });
});
