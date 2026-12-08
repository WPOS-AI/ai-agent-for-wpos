/**
 * Pins the gate in front of a migration that replaces this install.
 *
 * A migration deletes what is on the destination — the full clone drops every
 * table, the entity-level transfer that runs on SQLite still replaces the
 * pages and posts — and `Migration\Guard` refuses the clone onto an install
 * that already holds content unless it is told, in the same request, that the
 * replacement is wanted. The screen used to answer that with a checkbox under
 * the field: on screen before anyone had decided anything, ticked the way
 * cookie banners are, and withheld on exactly the sandboxes the product is
 * most often pointed at.
 *
 * It is a dialog now, opened by the click. What is pinned here:
 *
 *   the gate      clicking "Migrate site here" on the migrate tab SENDS
 *                 NOTHING — it opens the question, naming what will go.
 *   the answer    Cancel sends nothing; Yes sends once, with `confirm_replace`
 *                 true, so the guard is answered before it has to refuse.
 *   every install a fresh install is asked, and so is a SQLite sandbox — the
 *                 transfer that runs there still deletes what is on it.
 *   every click   consent is for the migration about to run. It is not
 *                 remembered across a second attempt.
 *   the recovery  a `destination_not_empty` refusal re-opens the question and
 *                 LEAVES THE KEY IN THE FIELD, so the retry is one click.
 *   the scope     the wrong kind of key deadens the button; no question is
 *                 asked about destroying this install for a key that cannot.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { LicenseOnboarding } from '@/components/LicenseOnboarding';
import { REST_NS_V1 } from '../constants/legacyProtocol';

/* Taken by the attributes the styles already key off, the way the sibling
   suite takes the submit button — the wording of a label is not the contract. */
const activateButton = () =>
  document.querySelector('[data-onboarding-btn]') as HTMLButtonElement;
const confirmDialog = () =>
  document.querySelector('[data-onboarding-confirm] [role="alertdialog"]') as HTMLElement | null;
const confirmYes = () => within(confirmDialog()!).getByRole('button', { name: /yes, migrate here/i });
const confirmCancel = () => within(confirmDialog()!).getByRole('button', { name: /cancel/i });
const keyField = () =>
  document.querySelector('[data-onboarding-input]') as HTMLInputElement;

const MIGRATION_KEY = 'WPOS-MIG-ABCDEFGH-IJKLMNOP';

/** Switch to "Migrate a site" — the only tab whose button replaces this site. */
const openMigrateTab = () => {
  const tab = Array.from(document.querySelectorAll('[data-onboarding-mode]')).find(
    (b) => (b.textContent ?? '').includes('Migrate'),
  ) as HTMLButtonElement;
  fireEvent.click(tab);
};

/**
 * The screen's two calls, answered separately.
 *
 * /migrate/inspect supplies what the dialog names; /validate-license is the
 * submit. Anything else resolves empty rather than throwing, so an unrelated
 * call cannot fail a test about this one.
 */
const mockFetch = (opts: {
  inspect?: Record<string, unknown>;
  validate?: Record<string, unknown>;
}) =>
  vi.fn(async (url: string, init?: RequestInit) => {
    void init;
    if (String(url).includes('/migrate/inspect')) {
      return { ok: true, status: 200, json: async () => opts.inspect ?? {} } as Response;
    }
    if (String(url).includes('/validate-license')) {
      return { ok: true, status: 200, json: async () => opts.validate ?? {} } as Response;
    }
    return { ok: true, status: 200, json: async () => ({}) } as Response;
  });

const validateCalls = (fetchMock: ReturnType<typeof mockFetch>) =>
  fetchMock.mock.calls.filter((c) => String(c[0]).includes('/validate-license'));

/** An install with content on it, as the guard reports one. */
const OCCUPIED = {
  ok: true,
  engine_supported: true,
  needs_confirm: true,
  reasons: ['24 posts and pages', '3 user accounts'],
};

const FRESH = { ok: true, engine_supported: true, needs_confirm: false, reasons: [] };

const setConfig = (extra: Record<string, unknown> = {}) => {
  (window as unknown as Record<string, unknown>).wposConfig = {
    restUrl: `http://localhost/wp-json/${REST_NS_V1}`,
    nonce: 'test-nonce',
    ...extra,
  };
};

/** Migrate tab open, inspect landed, key in the field — one click from the question. */
const ready = async () => {
  render(<LicenseOnboarding />);
  openMigrateTab();
  await waitFor(() => expect(keyField()).toBeTruthy());
  await new Promise((r) => setTimeout(r, 0));
  fireEvent.change(keyField(), { target: { value: MIGRATION_KEY } });
};

beforeEach(() => {
  setConfig();
});

afterEach(() => {
  cleanup();
  /* BOTH, and the second is the one that matters. `restoreAllMocks` does not
     touch a global replaced with `stubGlobal`, so without this the fetch stub
     outlives the file and every later suite in the run gets this one's answers
     — which is a failure reported against somebody else's component. */
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  sessionStorage.clear();
  delete (window as unknown as Record<string, unknown>).wposConfig;
});

describe('the replace gate on the migrate tab', () => {
  it('is not on screen until the click', async () => {
    vi.stubGlobal('fetch', mockFetch({ inspect: OCCUPIED }));
    await ready();

    expect(confirmDialog(), 'a question asked before anything was decided is a form control').toBeNull();
  });

  it('asks before anything is sent, naming what the server counted', async () => {
    const fetchMock = mockFetch({ inspect: OCCUPIED });
    vi.stubGlobal('fetch', fetchMock);
    await ready();

    fireEvent.click(activateButton());

    await waitFor(() => expect(confirmDialog()).toBeTruthy());
    expect(
      within(confirmDialog()!).getByText(/24 posts and pages, 3 user accounts/),
      'the question names what dies, in the server’s own words',
    ).toBeTruthy();
    expect(within(confirmDialog()!).getByText(/cannot be undone/i)).toBeTruthy();
    expect(validateCalls(fetchMock).length, 'an unanswered question must not reach the server').toBe(0);
  });

  it('sends nothing on Cancel', async () => {
    const fetchMock = mockFetch({ inspect: OCCUPIED });
    vi.stubGlobal('fetch', fetchMock);
    await ready();

    fireEvent.click(activateButton());
    await waitFor(() => expect(confirmDialog()).toBeTruthy());
    fireEvent.click(confirmCancel());

    await waitFor(() => expect(confirmDialog()).toBeNull());
    expect(validateCalls(fetchMock).length).toBe(0);
    expect(keyField().value, 'the key stays — declining is not starting over').toBe(MIGRATION_KEY);
  });

  it('sends once, with the consent, on Yes', async () => {
    const fetchMock = mockFetch({
      inspect: OCCUPIED,
      validate: { valid: true, connected: false, content: { queued: true } },
    });
    vi.stubGlobal('fetch', fetchMock);
    await ready();

    fireEvent.click(activateButton());
    await waitFor(() => expect(confirmDialog()).toBeTruthy());
    fireEvent.click(confirmYes());

    await waitFor(() => expect(validateCalls(fetchMock).length).toBe(1));
    expect(confirmDialog(), 'answered, so gone').toBeNull();

    const body = JSON.parse(String((validateCalls(fetchMock)[0][1] as RequestInit).body));
    expect(body.confirm_replace, 'the answer is what the server is told').toBe(true);
    expect(body.license_key).toBe(MIGRATION_KEY);
  });

  it('asks a fresh install too', async () => {
    /* The guard would not refuse here, but a migration still replaces the
       install — and "nothing to lose" is the server's count of five things,
       not the user's. The question costs one click. */
    vi.stubGlobal('fetch', mockFetch({ inspect: FRESH }));
    await ready();

    fireEvent.click(activateButton());

    await waitFor(() => expect(confirmDialog()).toBeTruthy());
    expect(within(confirmDialog()!).getByText(/everything already on this install/i)).toBeTruthy();
  });

  it('asks where the clone engine cannot run at all', async () => {
    /* A trial sandbox on the SQLite drop-in. Bridge::queue hands off to the
       entity-level transfer, which still replaces the pages and posts here —
       so the question is asked, with the page count this install knows. */
    vi.stubGlobal(
      'fetch',
      mockFetch({
        inspect: { ok: true, engine_supported: false, engine: 'sqlite', needs_confirm: false, reasons: [] },
      }),
    );
    setConfig({ localContentCount: '412' });
    await ready();

    fireEvent.click(activateButton());

    await waitFor(() => expect(confirmDialog()).toBeTruthy());
    expect(within(confirmDialog()!).getByText(/412 pages and posts/)).toBeTruthy();
  });

  it('asks again on the next attempt', async () => {
    /* Consent is for the migration about to run. A second click is a second
       migration, whatever key is in the field. */
    const fetchMock = mockFetch({
      inspect: OCCUPIED,
      validate: { valid: false, message: 'This migration key is not valid' },
    });
    vi.stubGlobal('fetch', fetchMock);
    await ready();

    fireEvent.click(activateButton());
    await waitFor(() => expect(confirmDialog()).toBeTruthy());
    fireEvent.click(confirmYes());
    await waitFor(() => expect(validateCalls(fetchMock).length).toBe(1));
    await waitFor(() => expect(activateButton().hasAttribute('disabled')).toBe(false));

    fireEvent.click(activateButton());

    await waitFor(() => expect(confirmDialog()).toBeTruthy());
    expect(validateCalls(fetchMock).length, 'not sent again until answered again').toBe(1);
  });

  it('asks nothing for the wrong kind of key', async () => {
    vi.stubGlobal('fetch', mockFetch({ inspect: OCCUPIED }));
    render(<LicenseOnboarding />);
    openMigrateTab();
    await waitFor(() => expect(keyField()).toBeTruthy());

    /* An ACCOUNT key on the migrate tab. The screen objects and the button
       goes dead — so no question about destroying this install is asked for
       a key that could not. */
    fireEvent.change(keyField(), { target: { value: 'ABCD-EFGH-IJKL-MNOP-QRST' } });

    expect(activateButton().hasAttribute('disabled'), 'the wrong kind of key is refused').toBe(true);
    fireEvent.click(activateButton());
    expect(confirmDialog()).toBeNull();
  });

  it('is withdrawn by a tab change', async () => {
    vi.stubGlobal('fetch', mockFetch({ inspect: OCCUPIED }));
    await ready();
    fireEvent.click(activateButton());
    await waitFor(() => expect(confirmDialog()).toBeTruthy());

    const connectTab = Array.from(document.querySelectorAll('[data-onboarding-mode]')).find(
      (b) => (b.textContent ?? '').includes('Connect'),
    ) as HTMLButtonElement;
    fireEvent.click(connectTab);

    await waitFor(() => expect(confirmDialog()).toBeNull());
  });
});

describe('a refusal that arrives from the server', () => {
  /* The case the whole change exists for: the guard refused, nothing on this
     install was touched, and the screen has to turn that into an answerable
     question instead of "the migration did not finish". */
  const REFUSED = {
    valid: true,
    connected: false,
    content: {
      ran: false,
      queued: false,
      reason: 'destination_not_empty',
      message: 'This site already has content of its own (24 posts and pages). Confirm the replacement to go ahead.',
    },
  };

  it('re-opens the question and keeps the key, so the retry is one click', async () => {
    vi.stubGlobal('fetch', mockFetch({ inspect: FRESH, validate: REFUSED }));
    await ready();

    fireEvent.click(activateButton());
    await waitFor(() => expect(confirmDialog()).toBeTruthy());
    fireEvent.click(confirmYes());
    await waitFor(() => expect(confirmDialog()).toBeNull());

    /* Back, and this time because the SERVER asked. */
    await waitFor(() => expect(confirmDialog()).toBeTruthy());

    expect(keyField().value, 'the key stays — the user is still doing the same thing').toBe(
      MIGRATION_KEY,
    );
    /* `findByText`, not `getByText`. The server's sentence is raised in the
       corner (Toast.tsx) off an effect that watches `error`, so it commits one
       render after the state that opened the dialog — and the wait for the
       dialog returns on the earlier of the two. */
    expect(await screen.findByText(/confirm the replacement to go ahead/i)).toBeTruthy();
  });

  it('does not report it as a migration that stopped part way', async () => {
    vi.stubGlobal('fetch', mockFetch({ inspect: FRESH, validate: REFUSED }));
    await ready();

    fireEvent.click(activateButton());
    await waitFor(() => expect(confirmDialog()).toBeTruthy());
    fireEvent.click(confirmYes());
    await waitFor(() => expect(confirmDialog()).toBeNull());
    await waitFor(() => expect(confirmDialog()).toBeTruthy());

    /* Nothing was written, so nothing is half-copied. Saying otherwise sent
       people looking for content that never existed. */
    expect(screen.queryByText(/the migration did not finish/i)).toBeNull();
  });
});

describe('the dialog itself', () => {
  /* It interrupts to ask about something irreversible, on a WordPress admin
     page full of other things to click. These are the four behaviours that
     make it a stop rather than a panel. */

  it('puts focus on Cancel, not on the button that empties the site', async () => {
    vi.stubGlobal('fetch', mockFetch({ inspect: OCCUPIED }));
    await ready();
    fireEvent.click(activateButton());
    await waitFor(() => expect(confirmDialog()).toBeTruthy());

    /* The user has just pressed Enter or clicked to get here. Whatever the
       keyboard lands on must not be the destructive answer. */
    expect(document.activeElement, 'the safe answer holds focus').toBe(confirmCancel());
  });

  it('closes on Escape without sending', async () => {
    const fetchMock = mockFetch({ inspect: OCCUPIED });
    vi.stubGlobal('fetch', fetchMock);
    await ready();
    fireEvent.click(activateButton());
    await waitFor(() => expect(confirmDialog()).toBeTruthy());

    fireEvent.keyDown(document, { key: 'Escape' });

    await waitFor(() => expect(confirmDialog()).toBeNull());
    expect(validateCalls(fetchMock).length).toBe(0);
  });

  it('closes on the backdrop but not on the panel', async () => {
    const fetchMock = mockFetch({ inspect: OCCUPIED });
    vi.stubGlobal('fetch', fetchMock);
    await ready();
    fireEvent.click(activateButton());
    await waitFor(() => expect(confirmDialog()).toBeTruthy());

    /* A mousedown that lands ON the panel — selecting the count to read it,
       say — is not an answer, and must not be taken as "no". */
    fireEvent.mouseDown(confirmDialog()!);
    expect(confirmDialog(), 'the panel is not a dismiss target').toBeTruthy();

    fireEvent.mouseDown(document.querySelector('[data-wpos-confirm-scrim]')!);
    await waitFor(() => expect(confirmDialog()).toBeNull());
    expect(validateCalls(fetchMock).length).toBe(0);
  });

  it('gives the page back its scroll when it closes', async () => {
    vi.stubGlobal('fetch', mockFetch({ inspect: OCCUPIED }));
    await ready();
    fireEvent.click(activateButton());
    await waitFor(() => expect(confirmDialog()).toBeTruthy());

    /* The admin page behind must not scroll under the blur — and must get its
       scrolling back, since this component is the one that took it away. */
    expect(document.body.style.overflow).toBe('hidden');
    fireEvent.click(confirmCancel());
    await waitFor(() => expect(confirmDialog()).toBeNull());
    expect(document.body.style.overflow).not.toBe('hidden');
  });
});
