/**
 * The right panel's Connectors tab paints like the composer's "Use connector"
 * strip: at once, from the caches the app warmed at boot, with the slow part
 * (the first-party settings snapshot) arriving behind it.
 *
 * What used to happen: the tab held EVERY row behind a loader until three things
 * had landed (catalog, connections, first-party statuses). The third is the
 * slowest request on the page and the strip never waited for it. Now only the
 * five first-party rows wait for it, and show a placeholder where their button
 * goes. The Composio rows still wait for the connections (a connected toolkit
 * must never flash as "Available").
 *
 * Also pinned: the first open sends ONE settings request and the forced
 * re-probe only after it has landed (it used to send both at once), and the
 * grant that hides the panel still means no fetch at all.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { act, cleanup, render, screen, waitFor } from '@testing-library/react';
import { ConnectorsPanel, ConnectorRow } from './SettingsPanel';
import { __resetFirstPartyStatuses } from '../hooks/useConnectorStore';

const toolkits = [
  { slug: 'calendly', name: 'Calendly', description: 'Appointment scheduling', logo_url: 'https://x/c.png', supported_schemes: ['OAUTH2'], composio_managed_auth: true },
  { slug: 'canva', name: 'Canva', description: 'Design suite', logo_url: 'https://x/k.png', supported_schemes: ['OAUTH2'], composio_managed_auth: true },
];

const state = {
  connections: [] as { id: string; toolkitSlug: string; status: string }[],
  connectionsCached: true,
  snapshot: null as any,
  canView: '',
  /* The connections request, when it is not already cached. */
  connectionsRelease: null as null | (() => void),
};

/* Settings requests, in the order they were made, with what was in flight. */
const settings = {
  calls: [] as Array<{ force: boolean; concurrentAtStart: number }>,
  inFlight: 0,
  /* One resolver per call, so a test releases them one at a time. */
  release: [] as Array<(snap: any) => void>,
};

/* One array, returned every time: a store read that returns a new [] on each call looks like a change forever. */
const NO_AUTH_CONFIGS: never[] = [];

const listeners = new Set<() => void>();
const emit = () => listeners.forEach((fn) => fn());

vi.mock('../services/composioApi', async (importOriginal) => ({
  ...(await importOriginal<typeof import('../services/composioApi')>()),
  subscribeComposio: (fn: () => void) => { listeners.add(fn); return () => listeners.delete(fn); },
  getCachedComposioCatalog: () => toolkits,
  getComposioCatalog: async () => toolkits,
  getCachedComposioConnections: () => (state.connectionsCached ? state.connections : null),
  composioConnectionsNeedFetch: () => !state.connectionsCached,
  refreshComposioConnections: () => new Promise((resolve) => {
    state.connectionsRelease = () => { state.connectionsCached = true; emit(); resolve(state.connections); };
  }),
  getCachedComposioAuthConfigs: () => NO_AUTH_CONFIGS,
  refreshComposioAuthConfigs: async () => [],
  invalidateComposioAuthConfigs: () => {},
  invalidateComposioConnections: () => {},
  getToolkitLogo: async () => null,
}));

vi.mock('../services/hostingApi', async (importOriginal) => ({
  ...(await importOriginal<any>()),
  listHostingProviders: async () => [],
}));

vi.mock('../hooks/useMemberPermissions', () => ({
  useMemberPermissions: () => ({ canViewConnectors: state.canView, canConnectConnectors: '', canDisconnectConnectors: '' }),
}));

const chatStub = {
  connectionStatus: 'connected',
  triggerComposioMcpReload: vi.fn(),
  triggerConnectorMcpRefresh: vi.fn(),
  notifyComposioDisconnect: vi.fn(),
  pushNotification: vi.fn(),
};
vi.mock('../context/ChatContext', async (importOriginal) => ({
  ...(await importOriginal<typeof import('../context/ChatContext')>()),
  useChat: () => chatStub,
}));

vi.mock('../services/settingsApi', async (importOriginal) => ({
  ...(await importOriginal<typeof import('../services/settingsApi')>()),
  getCachedSettingsSnapshot: () => state.snapshot,
  invalidateSettingsSnapshot: () => { state.snapshot = null; },
  /* Never answers until the test says so: the slow request. */
  refreshSettingsSnapshot: (force = false) => {
    settings.calls.push({ force, concurrentAtStart: settings.inFlight });
    settings.inFlight += 1;
    return new Promise((resolve) => {
      settings.release.push((snap) => { settings.inFlight -= 1; state.snapshot = snap; resolve(snap); });
    });
  },
}));

const WOO_CONNECTED = { woo: { key_configured: true, secret_configured: true } };
const LOADER = 'Loading integrations';

/* The strip is not this file's business; the module-level re-probe clock is, so
   every test starts a few minutes after the last one. */
let clock = Date.parse('2026-11-07T10:00:00Z');

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'] });
  clock += 10 * 60_000;
  vi.setSystemTime(clock);
  __resetFirstPartyStatuses();
  listeners.clear();
  state.connections = [];
  state.connectionsCached = true;
  state.snapshot = null;
  state.canView = '';
  state.connectionsRelease = null;
  settings.calls = [];
  settings.inFlight = 0;
  settings.release = [];
});
afterEach(() => {
  cleanup();
  vi.useRealTimers();
});

const pendingRows = () => Array.from(document.querySelectorAll('[data-status-pending="true"]'));

describe('first paint of the Connectors tab', () => {
  it('shows the Composio rows at once, without waiting for the first-party statuses', async () => {
    render(<ConnectorsPanel />);

    expect(await screen.findByText('Calendly')).toBeInTheDocument();
    expect(screen.getByText('Canva')).toBeInTheDocument();
    expect(screen.queryByText(LOADER)).toBeNull();
    // ...while the settings snapshot has still not answered.
    expect(settings.release.length).toBeGreaterThan(0);
    expect(state.snapshot).toBeNull();
  });

  it('draws the first-party rows with a placeholder instead of a Connect button until their state is known', async () => {
    render(<ConnectorsPanel />);
    await screen.findByText('Calendly');

    const rows = pendingRows();
    expect(rows.length).toBeGreaterThan(0);
    const woo = rows.find((r) => r.textContent?.includes('WooCommerce'));
    expect(woo, 'WooCommerce row is drawn, pending').toBeTruthy();
    expect(woo!.querySelector('button')).toBeNull(); // no "Connect" on something that may be connected
    expect(woo!.getAttribute('aria-busy')).toBe('true');
    expect(woo!.querySelector('[data-testid="connector-status-pending"]')).toBeTruthy();
  });

  it('settles those rows when the snapshot lands: a connected one moves to Connected, the rest offer Connect', async () => {
    render(<ConnectorsPanel />);
    await screen.findByText('Calendly');
    expect(pendingRows().length).toBeGreaterThan(0);

    await act(async () => { settings.release[0](WOO_CONNECTED); });

    await waitFor(() => expect(pendingRows()).toHaveLength(0));
    const wooRow = screen.getByText('WooCommerce').closest('[role="button"]') as HTMLElement;
    expect(wooRow.textContent).toContain('Connected');
    // a non-pending first-party row now has its real button again
    const stitch = screen.getByText('Google Stitch').closest('[role="button"]') as HTMLElement;
    expect(stitch.querySelector('button')).toBeTruthy();
  });

  it('keeps holding the list back while the live CONNECTIONS are unknown (a connected toolkit must not flash as Available)', async () => {
    state.connectionsCached = false;
    render(<ConnectorsPanel />);

    expect(await screen.findByText(LOADER)).toBeInTheDocument();
    expect(screen.queryByText('Calendly')).toBeNull();

    await act(async () => { state.connectionsRelease?.(); });
    expect(await screen.findByText('Calendly')).toBeInTheDocument();
    expect(screen.queryByText(LOADER)).toBeNull();
  });

  it('a connected Composio toolkit is shown as Connected straight away, with no wait for the snapshot', async () => {
    state.connections = [{ id: 'c1', toolkitSlug: 'calendly', status: 'ACTIVE' }];
    render(<ConnectorsPanel />);

    const row = (await screen.findByText('Calendly')).closest('[role="button"], div') as HTMLElement;
    expect(row.closest('div[style*="border-radius"]')?.textContent ?? row.textContent).toContain('Connected');
    expect(state.snapshot).toBeNull();
  });
});

describe('the settings requests on open', () => {
  it('sends ONE request first, and the forced re-probe only after it has landed', async () => {
    render(<ConnectorsPanel />);
    await screen.findByText('Calendly');

    // Cold open: exactly one request on the wire, and it is the plain one.
    expect(settings.calls).toEqual([{ force: false, concurrentAtStart: 0 }]);

    await act(async () => { settings.release[0](WOO_CONNECTED); });
    await waitFor(() => expect(settings.calls).toHaveLength(2));

    // The re-probe starts after, never alongside, and does not empty the snapshot first.
    expect(settings.calls[1]).toEqual({ force: true, concurrentAtStart: 0 });
    expect(state.snapshot).toEqual(WOO_CONNECTED);
  });

  it('never has two settings requests in flight at once', async () => {
    render(<ConnectorsPanel />);
    await screen.findByText('Calendly');
    await act(async () => { settings.release[0](WOO_CONNECTED); });
    await waitFor(() => expect(settings.calls).toHaveLength(2));
    await act(async () => { settings.release[1](WOO_CONNECTED); });
    expect(Math.max(...settings.calls.map((c) => c.concurrentAtStart))).toBe(0);
  });

  it('a reopen inside the minute revalidates quietly: one plain request, no forced re-probe', async () => {
    const first = render(<ConnectorsPanel />);
    await screen.findByText('Calendly');
    await act(async () => { settings.release[0](WOO_CONNECTED); });
    await waitFor(() => expect(settings.calls).toHaveLength(2));
    await act(async () => { settings.release[1](WOO_CONNECTED); });
    first.unmount();

    settings.calls = [];
    settings.release = [];
    vi.setSystemTime(clock + 20_000); // still inside the 60s window

    render(<ConnectorsPanel />);
    // Straight from the cached snapshot: no placeholder, no loader.
    expect(await screen.findByText('Calendly')).toBeInTheDocument();
    expect(pendingRows()).toHaveLength(0);
    expect(screen.queryByText(LOADER)).toBeNull();
    expect(settings.calls).toEqual([{ force: false, concurrentAtStart: 0 }]);
    await act(async () => { settings.release[0](WOO_CONNECTED); });
    expect(settings.calls).toHaveLength(1);
  });

  it('with the snapshot already warm (boot warm-up) a due re-probe is the ONLY request: no redundant plain read first', async () => {
    state.snapshot = WOO_CONNECTED; // filled at boot
    render(<ConnectorsPanel />);

    // Painted from the warm snapshot at once: no placeholder, no loader.
    expect(await screen.findByText('Calendly')).toBeInTheDocument();
    expect(pendingRows()).toHaveLength(0);
    expect(screen.queryByText(LOADER)).toBeNull();
    expect(settings.calls).toEqual([{ force: true, concurrentAtStart: 0 }]);
    await act(async () => { settings.release[0](WOO_CONNECTED); });
    expect(settings.calls).toHaveLength(1);
  });

  it('closing the tab before the first request lands skips the forced re-probe', async () => {
    const view = render(<ConnectorsPanel />);
    await screen.findByText('Calendly');
    view.unmount();
    await act(async () => { settings.release[0](WOO_CONNECTED); });
    expect(settings.calls).toHaveLength(1);
  });
});

describe('permissions are unchanged', () => {
  it('without "View connectors" nothing is fetched and the explanation is shown', () => {
    state.canView = '0';
    render(<ConnectorsPanel />);
    expect(screen.getByText(/has not given you permission to view connectors/i)).toBeInTheDocument();
    expect(settings.calls).toHaveLength(0);
    expect(screen.queryByText('Calendly')).toBeNull();
  });
});

describe('ConnectorRow statusPending', () => {
  const onButtonClick = vi.fn();
  const onRowClick = vi.fn();

  it('draws a placeholder in place of the button, and the row cannot be pressed', () => {
    const { container } = render(
      <ConnectorRow icon={<span />} name="Figma" buttonLabel="Connect" onButtonClick={onButtonClick} onRowClick={onRowClick} statusPending />,
    );
    const row = container.firstElementChild as HTMLElement;
    expect(row.querySelector('button')).toBeNull();
    expect(row.querySelector('[data-testid="connector-status-pending"]')).toBeTruthy();
    expect(row.getAttribute('role')).toBeNull();
    expect(row.getAttribute('tabindex')).toBeNull();
    row.click();
    expect(onRowClick).not.toHaveBeenCalled();
    expect(row.textContent).not.toContain('Connect');
  });

  it('a normal row is unchanged: a button, and a clickable row', () => {
    const { container } = render(
      <ConnectorRow icon={<span />} name="Figma" buttonLabel="Connect" onButtonClick={onButtonClick} onRowClick={onRowClick} />,
    );
    const row = container.firstElementChild as HTMLElement;
    expect(row.querySelector('button')).toBeTruthy();
    expect(row.getAttribute('role')).toBe('button');
    expect(row.querySelector('[data-testid="connector-status-pending"]')).toBeNull();
    row.click();
    expect(onRowClick).toHaveBeenCalledOnce();
  });
});
