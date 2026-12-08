/**
 * What the screen says when a narrower engine runs, and when a refusal arrives
 * without a code to explain it.
 *
 * THE FALLBACK WAS INVISIBLE. Where the full clone cannot run — the SQLite
 * drop-in every WPOS trial sandbox uses — Bridge::queue does not refuse the
 * migration, it hands off to the entity-level transfer and the site arrives
 * with less: no user accounts, no comments, and none of the tables no WordPress
 * API enumerates. The screen reported that with the same unqualified
 * "Migration finished" a full clone gets, so the user's first encounter with
 * the difference was a missing table they could only read as a bug.
 *
 * AND THE REFUSAL CODE IS NEW. `content.reason` is the newest field in this
 * exchange; an install on an older build answers the identical refusal with
 * `ran:false` and prose. Keyed on the code alone, the confirm dialog never
 * re-opened for those — the refusal fell through to a panel announcing a
 * half-finished migration on the tab that cannot answer it.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { LicenseOnboarding } from '@/components/LicenseOnboarding';
import { REST_NS_V1 } from '../constants/legacyProtocol';

const activateButton = () =>
  document.querySelector('[data-onboarding-btn]') as HTMLButtonElement;
const confirmDialog = () =>
  document.querySelector('[data-onboarding-confirm] [role="alertdialog"]') as HTMLElement | null;
const confirmYes = () => within(confirmDialog()!).getByRole('button', { name: /yes, migrate here/i });
/* The inspect answer has landed once the note under the field names what the
   server counted — the same moment the old checkbox used to appear. */
const inspected = () => screen.queryByText(/Migrating permanently deletes/);
const keyField = () =>
  document.querySelector('[data-onboarding-input]') as HTMLInputElement;

const MIGRATION_KEY = 'WPOS-MIG-ABCDEFGH-IJKLMNOP';

const openMigrateTab = () => {
  const tab = Array.from(document.querySelectorAll('[data-onboarding-mode]')).find(
    (b) => (b.textContent ?? '').includes('Migrate'),
  ) as HTMLButtonElement;
  fireEvent.click(tab);
};

/* The limits panel's head — the whole row is the disclosure now, so this is
   both the thing that says a limited engine is running and the thing that
   opens the list of what it cannot carry. */

/* Submit on the migrate tab: the click opens the replace dialog and nothing is
   sent until it is answered — so answer it, and what each test then observes
   is the run itself. */
const migrateDialog = () =>
  document.querySelector('[data-onboarding-confirm] [role="alertdialog"]') as HTMLElement | null;
const submitMigration = async () => {
  fireEvent.click(activateButton());
  await waitFor(() => expect(migrateDialog()).toBeTruthy());
  /* Not awaited past the click: the answer closes the dialog in the same
     render that starts the run, and a test watching the FIRST poll's reading
     has to be looking before the second one lands. */
  fireEvent.click(within(migrateDialog()!).getByRole('button', { name: /yes, migrate here/i }));
};

const limitsToggle = () =>
  document.querySelector('[data-onboarding-engine-toggle]') as HTMLButtonElement;

const mockFetch = (opts: {
  inspect?: Record<string, unknown>;
  validate?: Record<string, unknown>;
}) =>
  vi.fn(async (url: string) => {
    if (String(url).includes('/migrate/inspect')) {
      return { ok: true, status: 200, json: async () => opts.inspect ?? {} } as Response;
    }
    if (String(url).includes('/validate-license')) {
      return { ok: true, status: 200, json: async () => opts.validate ?? {} } as Response;
    }
    return { ok: true, status: 200, json: async () => ({}) } as Response;
  });

/** An install with content on it, on a stack the full clone can run. */
const OCCUPIED = {
  ok: true,
  engine_supported: true,
  needs_confirm: true,
  reasons: ['24 posts and pages', '3 user accounts'],
  engine_note: '',
  engine_limits: [],
};

/** The SQLite sandbox: the clone cannot run, so the narrower engine will. */
const LIMITED_ENGINE = {
  ok: true,
  engine_supported: false,
  engine: 'sqlite',
  fresh: null,
  needs_confirm: false,
  reasons: [],
  engine_note:
    'This site runs on SQLite. A full site migration copies a MySQL database directly, so it cannot run here.',
  /* Two halves per limit — see TransferApi::engineLimits. The label is what the
     panel shows by default; the detail sits behind the disclosure. */
  engine_limits: [
    {
      label: 'User accounts and roles',
      detail: 'A user row is a credential, and copying one would overwrite the login here.',
    },
    {
      label: 'Comments and shop orders',
      detail: 'They are records of things that happened to the other site.',
    },
    {
      label: 'Tables no WordPress API lists',
      detail: 'WooCommerce orders, Action Scheduler queues, ACF field stores.',
    },
  ],
};

beforeEach(() => {
  (window as unknown as Record<string, unknown>).wposConfig = {
    restUrl: `http://localhost/wp-json/${REST_NS_V1}`,
    nonce: 'test-nonce',
  };
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  sessionStorage.clear();
  delete (window as unknown as Record<string, unknown>).wposConfig;
});

describe('a migration engine that carries less', () => {
  it('names its limits before anything is pasted', async () => {
    vi.stubGlobal('fetch', mockFetch({ inspect: LIMITED_ENGINE }));
    render(<LicenseOnboarding />);
    openMigrateTab();

    await waitFor(() =>
      expect(document.querySelector('[data-onboarding-engine-note]')).toBeTruthy(),
    );

    /* FOLDED, AND STILL SAYING SO. The list is behind the disclosure, so what
       has to survive the fold is the fact itself: a limited engine is running
       here, and this many things do not cross. Which ones is the click. */
    expect(limitsToggle()).toBeTruthy();
    expect(limitsToggle().getAttribute('aria-expanded')).toBe('false');
    expect(screen.getByText('Limited migration on this install')).toBeTruthy();
    expect(
      screen.getByText(/\b3 things\b/),
      'the count is the warning while the list is closed',
    ).toBeTruthy();
  });

  it('gives the reasoning to whoever asks for it', async () => {
    vi.stubGlobal('fetch', mockFetch({ inspect: LIMITED_ENGINE }));
    render(<LicenseOnboarding />);
    openMigrateTab();
    await waitFor(() =>
      expect(document.querySelector('[data-onboarding-engine-note]')).toBeTruthy(),
    );

    fireEvent.click(limitsToggle());

    expect(limitsToggle().getAttribute('aria-expanded')).toBe('true');
    /* Both halves, in one motion: the things, and why each one is a thing. It
       used to take two clicks — open the panel, then ask "Why?" — for a list
       whose labels are meaningless to anyone who does not already know the
       answer ("Tables no WordPress API lists"). */
    expect(screen.getByText('User accounts and roles')).toBeTruthy();
    expect(screen.getByText('Tables no WordPress API lists')).toBeTruthy();
    expect(screen.getByText(/a user row is a credential/i)).toBeTruthy();
  });

  it('still reads a plain list of sentences from an older build', async () => {
    /* The first version of this field was a flat array of full sentences, and
       any of the three endpoints that carry it may be served by a build that
       predates the split during a rolling update. A string is a real payload,
       not a malformed one: it becomes the label, and there is nothing to
       disclose. */
    vi.stubGlobal(
      'fetch',
      mockFetch({
        inspect: { ...LIMITED_ENGINE, engine_limits: ['User accounts and roles do not cross.'] },
      }),
    );
    render(<LicenseOnboarding />);
    openMigrateTab();

    await waitFor(() => expect(limitsToggle()).toBeTruthy());
    fireEvent.click(limitsToggle());

    expect(screen.queryByText(/user accounts and roles do not cross/i)).toBeTruthy();
    /* The sentence IS the label on this payload, so it stands alone with no
       detail line under it — and the row still counts it. */
    expect(screen.getByText(/\b1 thing\b/)).toBeTruthy();
  });

  it('says nothing where the full clone runs', async () => {
    vi.stubGlobal('fetch', mockFetch({ inspect: OCCUPIED }));
    render(<LicenseOnboarding />);
    openMigrateTab();
    await waitFor(() => expect(inspected()).toBeTruthy());

    /* The clone carries every table and every file by construction. A note
       about limits there is a warning about nothing, on the path this product
       is mostly used on. */
    expect(document.querySelector('[data-onboarding-engine-note]')).toBeNull();
  });

  it('repeats them in the ending, as limits on a success rather than a failure', async () => {
    vi.stubGlobal(
      'fetch',
      mockFetch({
        inspect: LIMITED_ENGINE,
        validate: {
          valid: true,
          connected: false,
          migrated: true,
          content: {
            ran: true,
            queued: false,
            message: '',
            summary: { posts: 12 },
            engine: 'entity',
            limits: LIMITED_ENGINE.engine_limits,
          },
        },
      }),
    );
    render(<LicenseOnboarding />);
    openMigrateTab();
    await waitFor(() => expect(keyField()).toBeTruthy());

    fireEvent.change(keyField(), { target: { value: MIGRATION_KEY } });
    await submitMigration();

    await waitFor(() =>
      expect(document.querySelector('[data-onboarding-engine-limits]')).toBeTruthy(),
    );

    /* Nothing failed — the migration did exactly what this engine can do — so
       the ending must not be dressed as a failure. */
    expect(screen.queryByText(/the migration did not finish/i)).toBeNull();
    expect(screen.queryByText(/the migration did not start/i)).toBeNull();
    expect(screen.getByText(/these did not cross/i)).toBeTruthy();
  });

  it('keeps the limits off a run that failed', async () => {
    /* Five things a narrower engine cannot carry, listed under "the migration
       did not finish", read as five more things that went wrong. The reason it
       stopped is the only thing worth screen space there. */
    vi.stubGlobal(
      'fetch',
      mockFetch({
        inspect: LIMITED_ENGINE,
        validate: {
          valid: true,
          connected: false,
          migrated: true,
          content: {
            ran: false,
            queued: false,
            reason: 'source_unreachable',
            message: 'The site being copied could not be read.',
            engine: 'entity',
            limits: LIMITED_ENGINE.engine_limits,
          },
        },
      }),
    );
    render(<LicenseOnboarding />);
    openMigrateTab();
    await waitFor(() => expect(keyField()).toBeTruthy());

    fireEvent.change(keyField(), { target: { value: MIGRATION_KEY } });
    await submitMigration();

    await waitFor(() => expect(screen.queryByText(/the migration did not start/i)).toBeTruthy());
    expect(document.querySelector('[data-onboarding-engine-limits]')).toBeNull();
  });
});

describe('a refusal that arrives without a reason code', () => {
  const REFUSED_WITHOUT_REASON = {
    valid: true,
    connected: false,
    migrated: true,
    content: {
      ran: false,
      queued: false,
      message:
        'This site already has content of its own (181 posts and pages, 3 user accounts, 50 files in the media library). Confirm the replacement to go ahead.',
      summary: [],
    },
  };

  it('still asks, and does not move the user off the tab', async () => {
    /* Inspect cannot answer before the paste — so the dialog names nothing
       specific, the user answers it, and the send reaches a server that
       refuses without saying why. The probe afterwards is the only thing that
       can tell this apart from a failure. */
    let inspectCalls = 0;
    vi.stubGlobal(
      'fetch',
      vi.fn(async (url: string) => {
        if (String(url).includes('/migrate/inspect')) {
          inspectCalls += 1;
          return inspectCalls === 1
            ? ({ ok: false, status: 500, json: async () => ({}) } as Response)
            : ({ ok: true, status: 200, json: async () => OCCUPIED } as Response);
        }
        if (String(url).includes('/validate-license')) {
          return { ok: true, status: 200, json: async () => REFUSED_WITHOUT_REASON } as Response;
        }
        return { ok: true, status: 200, json: async () => ({}) } as Response;
      }),
    );

    render(<LicenseOnboarding />);
    openMigrateTab();
    await waitFor(() => expect(keyField()).toBeTruthy());
    await new Promise((r) => setTimeout(r, 0));
    expect(inspected(), 'nothing known yet, so nothing named').toBeNull();

    fireEvent.change(keyField(), { target: { value: MIGRATION_KEY } });
    fireEvent.click(activateButton());
    await waitFor(() => expect(confirmDialog()).toBeTruthy());
    fireEvent.click(confirmYes());
    await waitFor(() => expect(confirmDialog()).toBeNull());

    /* Back — the probe found content, so the refusal is the guard's question. */
    await waitFor(() => expect(confirmDialog()).toBeTruthy());

    expect(keyField().value, 'the key stays and the tab does not move').toBe(MIGRATION_KEY);
    expect(screen.queryByText(/the migration did not finish/i)).toBeNull();
    expect(screen.queryByText(/part of the copy landed/i)).toBeNull();
  });

  it('calls a refusal that never started what it is', async () => {
    /* A refusal the confirmation cannot answer — the source could not be read.
       There is no box for this one and the user's next move is another attempt,
       but the panel still must not claim half a site landed on top of theirs. */
    vi.stubGlobal(
      'fetch',
      mockFetch({
        inspect: { ok: true, engine_supported: true, needs_confirm: false, reasons: [] },
        validate: {
          valid: true,
          connected: false,
          migrated: true,
          content: {
            ran: false,
            queued: false,
            reason: 'source_unreachable',
            message: 'The site being copied could not be read (the source site answered 409).',
            summary: [],
          },
        },
      }),
    );

    render(<LicenseOnboarding />);
    openMigrateTab();
    await waitFor(() => expect(keyField()).toBeTruthy());

    fireEvent.change(keyField(), { target: { value: MIGRATION_KEY } });
    await submitMigration();

    await waitFor(() => expect(screen.queryByText(/the migration did not start/i)).toBeTruthy());

    expect(screen.queryByText(/the migration did not finish/i)).toBeNull();
    expect(screen.queryByText(/part of the copy landed/i)).toBeNull();
    expect(
      screen.getByText(/nothing here was changed/i),
      'the one fact the user needs before deciding what to do next',
    ).toBeTruthy();
  });
});

describe('the replace consent dialog', () => {
  /* The single most consequential control on this screen is the product's
     own confirm dialog: a question with a title, the consequence in full, and
     the answer as a labelled button — not a 15px tick that had to be re-read
     to know whether it had been given. */
  it('separates the decision from its consequence', async () => {
    vi.stubGlobal('fetch', mockFetch({ inspect: OCCUPIED }));
    render(<LicenseOnboarding />);
    openMigrateTab();
    await waitFor(() => expect(inspected()).toBeTruthy());
    fireEvent.change(keyField(), { target: { value: MIGRATION_KEY } });
    fireEvent.click(activateButton());
    await waitFor(() => expect(confirmDialog()).toBeTruthy());

    /* The choice is the title; the weight of it is underneath, where it is
       read second rather than not at all; the answer is the button. */
    expect(within(confirmDialog()!).getByText('Migrate this site here?')).toBeTruthy();
    expect(within(confirmDialog()!).getByText(/permanently deletes .* this cannot be undone/i)).toBeTruthy();
    expect(confirmYes()).toBeTruthy();
  });
});
