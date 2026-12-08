import { afterEach, beforeEach, describe, it, expect, vi } from 'vitest';
import { act, cleanup, render, screen, fireEvent, waitFor } from '@testing-library/react';
import { ConnectorPicker } from './ConnectorPicker';
import { CONNECTORS, STATIC_VISIBLE_CONNECTORS } from '../SettingsPanel';
import { __resetFirstPartyStatuses } from '../../hooks/useConnectorStore';

/**
 * The connectors strip above the composer.
 *
 * It reads the REAL first-party catalog rather than a fixture, because the
 * point of exporting CONNECTORS was that the picker and Settings cannot drift;
 * a mock there would let exactly that happen unnoticed. Composio is mocked,
 * since that half is a network call.
 *
 * What is pinned: both sources appear, Composio duplicates of a first-party row
 * are dropped, a toolkit with no supported auth scheme is not offered (its
 * Connect would be a dead button), and grouping follows the live connection.
 */
const toolkits = [
  { slug: 'calendly', name: 'Calendly', description: 'Appointment scheduling', logo_url: 'https://x/c.png', supported_schemes: ['OAUTH2'] },
  { slug: 'canva', name: 'Canva', description: 'Design suite', logo_url: 'https://x/k.png', supported_schemes: ['OAUTH2'] },
  { slug: 'figma', name: 'Figma', description: 'Composio duplicate', supported_schemes: ['OAUTH2'] },
  { slug: 'weird', name: 'Weird', description: 'No supported scheme', supported_schemes: [] },
];

const state = {
  connections: [] as { toolkitSlug: string; status: string }[],
  snapshot: null as any,
  /* The catalog fetch, controllable per case: cached (the default), still in
     flight, or refused. */
  catalogCached: true,
  catalogFails: 0,
  catalogCalls: 0,
  connectionCalls: 0,
  /* Member grants, as the owner set them. '' is "not known yet", which the
     app treats as allowed; '0' is withheld. */
  canView: '',
  canConnect: '',
  connect: vi.fn(),
  /* Workspace hosting providers (Kinsta, …), as listHostingProviders answers. */
  hosting: [] as any[],
  /* Connectors a PostHog `connector-<slug>` flag switches off (normalised slugs). */
  hidden: [] as string[],
};

/* The composio module now IS the store both surfaces read, so the mock has
   to behave like one: a fetch fills the cache and tells its subscribers. */
const listeners = new Set<() => void>();
const emit = () => listeners.forEach((fn) => fn());

vi.mock('../../services/composioApi', () => ({
  subscribeComposio: (fn: () => void) => { listeners.add(fn); return () => listeners.delete(fn); },
  getCachedComposioCatalog: () => (state.catalogCached ? toolkits : null),
  getComposioCatalog: async () => {
    state.catalogCalls += 1;
    if (state.catalogFails > 0) { state.catalogFails -= 1; throw new Error('offline'); }
    state.catalogCached = true;
    emit();
    return toolkits;
  },
  isConnectorHiddenByFlag: (...c: (string | undefined)[]) => c.some((x) => x && state.hidden.includes(x.toLowerCase().replace(/[^a-z0-9]/g, ''))),
  getCachedComposioConnections: () => state.connections,
  composioConnectionsNeedFetch: () => false,
  refreshComposioConnections: async () => { state.connectionCalls += 1; return state.connections; },
  getCachedComposioAuthConfigs: () => [],
  invalidateComposioAuthConfigs: () => {},
  invalidateComposioConnections: () => {},
  /* The connect itself. By default it succeeds from stored credentials (no
     popup), and the backend's row goes ACTIVE. */
  composioApi: { connect: (...a: unknown[]) => state.connect(...a) },
  openComposioOAuthPopup: async () => ({ ok: true, slug: 'calendly', reason: null }),
}));

vi.mock('../../services/hostingApi', async (importOriginal) => ({
  ...(await importOriginal<any>()),
  listHostingProviders: async () => state.hosting,
}));

vi.mock('../../hooks/useMemberPermissions', () => ({
  useMemberPermissions: () => ({
    canViewConnectors: state.canView,
    canConnectConnectors: state.canConnect,
    canDisconnectConnectors: '',
  }),
}));

/* The picker and the detail card it raises both reach for the chat runtime
   (Claude reloads its MCP tools once a connector is live). One stub object,
   not a fresh one per render, so nothing downstream sees its deps move. */
const chatStub = {
  triggerComposioMcpReload: vi.fn(),
  triggerConnectorMcpRefresh: vi.fn(),
  pushNotification: vi.fn(),
};
vi.mock('../../context/ChatContext', async (importOriginal) => ({
  ...(await importOriginal<typeof import('../../context/ChatContext')>()),
  useChat: () => chatStub,
}));

/* The first-party rows read their live status from the settings snapshot.
   Only the fetch is stubbed; the rest of the module is real, because
   SettingsPanel imports plenty else from it. */
vi.mock('../../services/settingsApi', async (importOriginal) => ({
  ...(await importOriginal<typeof import('../../services/settingsApi')>()),
  getCachedSettingsSnapshot: () => state.snapshot,
  refreshSettingsSnapshot: async () => state.snapshot,
}));

afterEach(cleanup);
beforeEach(() => {
  __resetFirstPartyStatuses(); // the shared record outlives a test otherwise
  state.hosting = [];
  state.hidden = [];
  listeners.clear();
  state.connectionCalls = 0;
  chatStub.triggerComposioMcpReload.mockClear();
  state.connect = vi.fn(async () => {
    state.connections = [{ toolkitSlug: 'calendly', status: 'ACTIVE' }];
    return { redirectUrl: null };
  });
  state.canView = '';
  state.canConnect = '';
  state.connections = [];
  state.snapshot = null;
  state.catalogCached = true;
  state.catalogFails = 0;
  state.catalogCalls = 0;
});

function setup() {
  const onPick = vi.fn();
  const onClose = vi.fn();
  render(<ConnectorPicker open onClose={onClose} onPick={onPick} />);
  return { onPick, onClose };
}

/* Each item wraps the Connectors tab's own row; the name rides on the item,
   and a click has to land on the row inside it, as the user's does. */
const names = () => screen.getAllByTestId('connector-item').map((el) => el.getAttribute('data-name'));
const press = (item: Element) => fireEvent.click(item.firstElementChild as Element);
const buttonOf = (item: Element) => item.querySelector('button') as HTMLButtonElement;

describe('ConnectorPicker', () => {
  const firstParty = CONNECTORS.filter((c) => STATIC_VISIBLE_CONNECTORS.has(c.mcpId));

  it('lists the first-party rows and the Composio toolkits together', () => {
    setup();
    for (const c of firstParty) expect(names()).toContain(c.name);
    expect(names()).toContain('Calendly');
    expect(names()).toContain('Canva');
  });

  it('drops a Composio toolkit that duplicates a first-party row', () => {
    setup();
    // Figma ships both ways; the first-party row wins because it is the one
    // with the bespoke detail card.
    expect(names().filter((n) => n === 'Figma')).toHaveLength(1);
  });

  it('leaves out a connector its PostHog flag switches off, first-party or Composio', () => {
    state.hidden = ['canva', 'monday'];
    setup();
    expect(names()).not.toContain('Canva');
    expect(names()).not.toContain('monday.com');
    // Everything else is still offered.
    expect(names()).toContain('Calendly');
  });

  it('leaves out a toolkit the backend cannot set up', () => {
    setup();
    expect(names()).not.toContain('Weird');
  });

  it('puts a live connection at the top, with no heading above it', async () => {
    state.connections = [{ toolkitSlug: 'canva', status: 'ACTIVE' }];
    setup();
    // Canva sorts after Calendly alphabetically, so first place can only come
    // from being connected.
    await waitFor(() => expect(names()[0]).toBe('Canva'));
    expect(document.querySelector('[data-testid^="connector-section-"]')).toBeNull();
  });

  it('lists hosting providers in the same A→Z order, and a connected one at the top', async () => {
    const provider = (id: string, label: string, connection: any = null) => ({
      id, label, docsUrl: '', fields: [], tools: [], connection,
    });
    state.hosting = [
      provider('kinsta', 'Kinsta', { label: null, status: 'connected', connectedAt: '' }),
      provider('cloudways', 'Cloudways'),
    ];
    setup();
    await waitFor(() => expect(names()).toContain('Cloudways'));
    // Kinsta sorts after every A–C row by name; first place comes from being connected.
    expect(names()[0]).toBe('Kinsta');
    // Cloudways takes its alphabetical slot among the others: after Canva, not appended at the end.
    const rest = names().slice(1);
    expect(rest).toEqual([...rest].sort((a, b) => String(a).localeCompare(String(b), undefined, { sensitivity: 'base' })));
    expect(rest.indexOf('Cloudways')).toBe(rest.indexOf('Canva') + 1);
  });

  it('connects a Composio toolkit in place, rather than sending the user away', () => {
    const { onPick, onClose } = setup();
    press(screen.getAllByTestId('connector-item')[0]);
    // The connect flow runs here now; routing to the tab is reserved for rows
    // this picker cannot finish on its own.
    expect(onPick).not.toHaveBeenCalled();
    expect(onClose).not.toHaveBeenCalled();
  });

  it('opens the card for a first-party row here, rather than sending the user to the tab', async () => {
    const { onPick, onClose } = setup();
    const row = screen.getAllByTestId('connector-item')
      .find((el) => el.textContent?.includes('Figma'))!;
    press(row);
    /* The Connectors tab's own detail card, raised over the composer. The
       user asked to use Figma; sending them to a tab to ask again was the
       long way round to the same modal. */
    await waitFor(() => expect(screen.getByPlaceholderText(/Figma personal access token/)).toBeTruthy());
    expect(onPick).not.toHaveBeenCalled();
    expect(onClose).not.toHaveBeenCalled();
  });

  it('says Connected on a first-party row whose credential is saved', async () => {
    /* `CONNECTORS` is a static catalog: every entry in it says 'configure'.
       Read alone it offered Connect to someone who set Figma up an hour ago.
       The settings snapshot is what the Connectors tab resolves this from. */
    state.snapshot = { figma_official: { configured: true } };
    setup();
    const figma = () => screen.getAllByTestId('connector-item')
      .find((el) => el.textContent?.includes('Figma'))!;
    await waitFor(() => expect(figma().textContent).toContain('Connected'));

    /* A rejected token is not the same as never having had one, and it is not
       the same as a working one either: Connect would deny the credential
       exists and Connected would claim it works. */
    cleanup();
    state.snapshot = { figma_official: { configured: true, valid: false } };
    setup();
    await waitFor(() => expect(figma().textContent).toContain('Reconnect'));
  });

  it('shows monday.com once, as a first-party row, even if Composio still lists it', async () => {
    state.snapshot = { monday: { configured: true } };
    state.connections = [{ toolkitSlug: 'monday', status: 'ACTIVE' }];
    setup();
    await waitFor(() => expect(screen.getAllByTestId('connector-item').length).toBeGreaterThan(0));
    const rows = screen.getAllByTestId('connector-item')
      .filter((el) => /monday/i.test(el.textContent || ''));
    expect(rows).toHaveLength(1);
    expect(rows[0].textContent).toContain('Connected');
  });

  it('offers Connect on a row that is not live, and says Connected on one that is', async () => {
    state.connections = [{ toolkitSlug: 'calendly', status: 'ACTIVE' }];
    setup();
    await waitFor(() => expect(names()[0]).toBe('Calendly'));

    const connectedRow = screen.getAllByTestId('connector-item')
      .find((el) => el.textContent?.includes('Calendly'))!;
    expect(connectedRow.textContent).toContain('Connected');
    expect(connectedRow.textContent).not.toContain('Connect ');

    const availableRow = screen.getAllByTestId('connector-item')
      .find((el) => el.textContent?.includes('Canva'))!;
    expect(availableRow.textContent).toContain('Connect');
  });

  it('filters on name or description, and says when nothing matches', () => {
    setup();
    const search = screen.getByTestId('connector-search');
    // readOnly until focused, so focus first — that guard is what stops the
    // browser pouring a saved WP username in after an OAuth round trip.
    fireEvent.focus(search);

    fireEvent.change(search, { target: { value: 'canva' } });
    expect(names()).toEqual(['Canva']);

    // A phrase from Calendly's approved line, which only it carries.
    fireEvent.change(search, { target: { value: 'booking availability' } });
    expect(names()).toEqual(['Calendly']);

    fireEvent.change(search, { target: { value: 'nothingmatchesthis' } });
    expect(screen.queryAllByTestId('connector-item')).toHaveLength(0);
    expect(screen.getByText('No connectors match that.')).toBeTruthy();
  });

  it('shows the rest arriving, instead of looking complete at three rows', async () => {
    /* The three first-party rows need no fetch, so the strip has always had
       something to show. That is exactly what hid a slow catalog: it looked
       finished and simply never grew. */
    state.catalogCached = false;
    setup();
    expect(screen.getAllByTestId('connector-skeleton').length).toBeGreaterThan(0);
    await waitFor(() => expect(names()).toContain('Calendly'));
    expect(screen.queryAllByTestId('connector-skeleton')).toHaveLength(0);
  });

  it('shows a catalog the boot warm-up cached after the strip had mounted', async () => {
    /* The strip collapses rather than unmounting, so it mounts with the
       composer, usually before the warm-up has landed. Opening it later found
       both caches full, fetched nothing, and never read them: three static
       rows and nothing else, with no skeleton and no error to explain why. */
    state.catalogCached = false;
    const props = { onClose: vi.fn(), onPick: vi.fn() };
    const { rerender } = render(<ConnectorPicker open={false} {...props} />);

    state.catalogCached = true; // the warm-up lands in the background
    rerender(<ConnectorPicker open {...props} />);

    await waitFor(() => expect(names()).toContain('Calendly'));
    /* Served from the cache the warm-up filled, not fetched again. */
    expect(state.catalogCalls).toBe(0);
  });

  it('owns up when the catalog will not load, and asks again on request', async () => {
    state.catalogCached = false;
    state.catalogFails = 1;
    setup();

    const retry = await screen.findByText('Try again');
    expect(screen.getByText('Your other connectors could not be loaded.')).toBeTruthy();
    /* The first-party rows are unaffected by a Composio outage and stay
       usable underneath the notice. */
    expect(names()).toContain('Figma');

    fireEvent.click(retry);
    await waitFor(() => expect(names()).toContain('Calendly'));
    expect(screen.queryByText('Try again')).toBeNull();
    expect(state.catalogCalls).toBe(2);
  });

  /* ── One store for both surfaces ─────────────────────────────────────── */

  it('reuses what is already loaded instead of fetching it again', () => {
    // Both caches warm, as after the boot warm-up or a visit to the tab.
    setup();
    expect(names()).toContain('Calendly');
    expect(state.catalogCalls).toBe(0);
    expect(state.connectionCalls).toBe(0);
  });

  it('shows a connection made elsewhere without re-fetching', async () => {
    setup();
    const calendly = () => screen.getAllByTestId('connector-item').find((el) => el.textContent?.includes('Calendly'))!;
    expect(calendly().textContent).toContain('Connect');

    // The Connectors tab connects Calendly: the shared cache changes and says so.
    state.connections = [{ toolkitSlug: 'calendly', status: 'ACTIVE' }];
    await act(async () => { emit(); });

    expect(calendly().textContent).toContain('Connected');
    expect(state.connectionCalls).toBe(0);
  });

  /* ── Permissions: the tab's grants, applied here too ─────────────────── */

  it('shows no connectors, and fetches none, to a member who may not view them', () => {
    state.canView = '0';
    state.catalogCached = false;
    setup();
    expect(screen.getByText(/permission to view connectors/)).toBeTruthy();
    expect(screen.queryAllByTestId('connector-item')).toHaveLength(0);
    expect(state.catalogCalls).toBe(0);
  });

  it('will not connect for a member without the Connect grant', async () => {
    state.canConnect = '0';
    setup();
    const calendly = screen.getAllByTestId('connector-item').find((el) => el.textContent?.includes('Calendly'))!;
    await act(async () => { press(calendly); });
    expect(state.connect).not.toHaveBeenCalled();
  });

  /* ── The success banner: only once the connection really exists ──────── */

  it('raises the connected banner after the backend confirms the connection', async () => {
    setup();
    const calendly = screen.getAllByTestId('connector-item').find((el) => el.textContent?.includes('Calendly'))!;
    await act(async () => { press(calendly); });
    await waitFor(() => expect(chatStub.triggerComposioMcpReload).toHaveBeenCalledWith('calendly', 'Calendly'));
  });

  it('raises no banner when the connect fails', async () => {
    state.connect = vi.fn(async () => { throw new Error('backend down'); });
    const onError = vi.fn();
    render(<ConnectorPicker open onClose={vi.fn()} onPick={vi.fn()} onError={onError} />);
    const calendly = screen.getAllByTestId('connector-item').find((el) => el.textContent?.includes('Calendly'))!;
    await act(async () => { press(calendly); });
    await waitFor(() => expect(onError).toHaveBeenCalledWith('backend down'));
    expect(chatStub.triggerComposioMcpReload).not.toHaveBeenCalled();
  });

  /* The list is a ScrollFadeList, the design system's scroll fades; the fade
     behaviour itself is covered in ScrollFadeList.test. */
  it('fades the list edge while there is more to scroll', () => {
    setup();
    const list = document.querySelector('.ewb-lib-scroll-y') as HTMLElement;
    Object.defineProperty(list, 'scrollHeight', { configurable: true, value: 900 });
    Object.defineProperty(list, 'clientHeight', { configurable: true, value: 320 });
    Object.defineProperty(list, 'scrollTop', { configurable: true, writable: true, value: 0 });
    fireEvent.scroll(list);
    expect(screen.getByTestId('scroll-fade-bottom')).toBeTruthy();
  });

  it('has no close button; a press outside the prompt box closes it, a press inside does not', () => {
    const onClose = vi.fn();
    const boundary = { current: null as HTMLDivElement | null };
    render(
      <div>
        <div ref={(el) => { boundary.current = el; }} data-testid="prompt-box">
          <ConnectorPicker open onClose={onClose} onPick={vi.fn()} boundary={boundary} />
        </div>
        <button type="button">elsewhere</button>
      </div>,
    );
    expect(screen.queryByRole('button', { name: /^Close/ })).toBeNull();
    fireEvent.pointerDown(screen.getByTestId('prompt-box'));
    expect(onClose).not.toHaveBeenCalled();
    fireEvent.pointerDown(screen.getByText('elsewhere'));
    expect(onClose).toHaveBeenCalledTimes(1);
    fireEvent.keyDown(document, { key: 'Escape' });
    expect(onClose).toHaveBeenCalledTimes(2);
  });

  it('collapses its track when closed, rather than unmounting', () => {
    const { container } = render(<ConnectorPicker open={false} onClose={vi.fn()} onPick={vi.fn()} />);
    expect(container.querySelector<HTMLElement>('.grid')?.style.gridTemplateRows).toBe('0fr');
  });
});
