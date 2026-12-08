/**
 * The boot warm-up fills every cache the Connectors surfaces paint from.
 *
 * The settings snapshot and the Composio auth configs both had a warm-up
 * written and never called, so the right panel's Connectors tab fetched them on
 * open, behind a loader, while the composer's strip (which only needs the
 * catalog and the connections) was already instant.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import appSource from '../App.tsx?raw';

const calls: string[] = [];

vi.mock('./composioApi', () => ({
  preloadComposioCatalog: () => { calls.push('catalog'); },
  preloadComposioConnections: () => { calls.push('connections'); },
  preloadComposioAuthConfigs: () => { calls.push('authConfigs'); },
}));
vi.mock('./hostingCache', () => ({
  preloadHostingProviders: () => { calls.push('hosting'); },
}));
vi.mock('./settingsApi', () => ({
  preloadSettingsSnapshot: () => { calls.push('settingsSnapshot'); },
}));

import { warmConnectorCaches } from './connectorWarmup';
import { peekCanViewConnectors, peekCanViewHosting, __resetMemberPermissions } from '../hooks/useMemberPermissions';

beforeEach(() => {
  calls.length = 0;
  __resetMemberPermissions();
  delete (window as unknown as { wposConfig?: unknown }).wposConfig;
});

describe('warmConnectorCaches', () => {
  it('warms the catalog, the connections, the settings snapshot and the auth configs for someone who may view connectors', () => {
    warmConnectorCaches(true);
    expect([...calls].sort()).toEqual(['authConfigs', 'catalog', 'connections', 'settingsSnapshot']);
  });

  it('warms the hosting providers only for someone who may view hosting', () => {
    warmConnectorCaches(true, true);
    expect(calls).toContain('hosting');
    calls.length = 0;
    warmConnectorCaches(true, false);
    expect(calls).not.toContain('hosting');
  });

  it('for someone who may not, keeps today\'s two warm-ups and sends no settings requests', () => {
    warmConnectorCaches(false);
    expect([...calls].sort()).toEqual(['catalog', 'connections']);
    expect(calls).not.toContain('settingsSnapshot');
    expect(calls).not.toContain('authConfigs');
  });
});

describe('peekCanViewConnectors', () => {
  const withGrant = (value: string | undefined) => {
    (window as unknown as { wposConfig?: Record<string, unknown> }).wposConfig = value === undefined ? {} : { canViewConnectors: value };
    __resetMemberPermissions();
  };

  it('unknown counts as allowed, like the panel itself', () => {
    withGrant(undefined);
    expect(peekCanViewConnectors()).toBe(true);
    withGrant('');
    expect(peekCanViewConnectors()).toBe(true);
    withGrant('1');
    expect(peekCanViewConnectors()).toBe(true);
  });

  it('only an explicit "0" withholds it', () => {
    withGrant('0');
    expect(peekCanViewConnectors()).toBe(false);
  });
});

describe('the app root', () => {
  it('runs the connector warm-up at idle, gated on the view grant, instead of the two bare preloads', () => {
    expect(appSource).toContain("import { warmConnectorCaches } from './services/connectorWarmup';");
    expect(appSource).toContain('warmConnectorCaches(peekCanViewConnectors(), peekCanViewHosting());');
    expect(appSource).not.toMatch(/\bpreloadComposioCatalog\(\)/);
    expect(appSource).not.toMatch(/\bpreloadComposioConnections\(\)/);
  });

  it('does not subscribe to the polling permissions hook just to read one flag', () => {
    expect(appSource).not.toMatch(/useMemberPermissions\(\)/);
  });
});
