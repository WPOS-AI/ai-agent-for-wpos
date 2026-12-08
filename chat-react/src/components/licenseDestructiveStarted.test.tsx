/**
 * "Nothing on this install was changed" is a promise, and it has to be true.
 *
 * A migration that fails before it writes anything and one that fails after it
 * has emptied the destination are the same screen with opposite meanings. Get
 * it wrong in the reassuring direction and the user is told their site is
 * untouched at the exact moment it is not — so they do not restore it, do not
 * re-run, and find out from a visitor.
 *
 * THE SCREEN USED TO GUESS, from three numbers on the job summary:
 *
 *     started: ran || summary.tables > 0 || summary.rows > 0 || summary.files > 0
 *
 * Those are the CLONE's shape. The entity-level engine — the one every WPOS
 * trial sandbox runs, because the clone cannot work on the SQLite drop-in —
 * reports `tables` as an ARRAY and carries no `rows` and no `files` at all. So
 * `Number({...}) || 0` made every count 0, the expression collapsed to `ran`,
 * and a failed entity run printed "Nothing on this install was changed".
 *
 * That engine force-deletes this install's posts and terms at its `clearing`
 * stage, less than half way through. Everything after it — content, settings,
 * media — can still fail. So the false reassurance covered most of the run, on
 * the engine most destinations use.
 *
 * `TransferApi::importPayload` already writes a breadcrumb for precisely this
 * question (`wpos_transfer_in_progress`, set immediately before the delete
 * and cleared only on success) because, in its own words, it "is the one state
 * the user must not have to infer from an empty site". The status payload now
 * carries it as `destructive_started`, and this pins that the screen believes
 * the destination over its own arithmetic.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { LicenseOnboarding } from '@/components/LicenseOnboarding';
import { REST_NS_V1 } from '../constants/legacyProtocol';

const activateButton = () =>
  document.querySelector('[data-onboarding-btn]') as HTMLButtonElement;
const keyField = () =>
  document.querySelector('[data-onboarding-input]') as HTMLInputElement;

const MIGRATION_KEY = 'WPOS-MIG-ABCDEFGH-IJKLMNOP';

const openMigrateTab = () => {
  const tab = Array.from(document.querySelectorAll('[data-onboarding-mode]')).find(
    (b) => (b.textContent ?? '').includes('Migrate'),
  ) as HTMLButtonElement;
  fireEvent.click(tab);
};

/**
 * A failed run as /transfer/status reports one.
 *
 * `summary` defaults to the ENTITY engine's shape — `tables` an object, no rows,
 * no files — because that is the shape the old inference could not read.
 */
const failed = (job: Record<string, unknown> = {}) => ({
  progress: { stage: 'failed', label: 'Stopped', detail: '', engine: 'entity', done: 0, total: 0, percent: 41 },
  job: {
    state: 'failed',
    ran: false,
    message: 'The source site could not be read.',
    summary: { tables: {}, errors: [] },
    ...job,
  },
});

const mockFetch = (status: Record<string, unknown>) =>
  vi.fn(async (url: string) => {
    if (String(url).includes('/migrate/inspect')) {
      return {
        ok: true,
        status: 200,
        json: async () => ({ ok: true, engine_supported: true, needs_confirm: false, reasons: [] }),
      } as Response;
    }
    if (String(url).includes('/transfer/status')) {
      return { ok: true, status: 200, json: async () => status } as Response;
    }
    if (String(url).includes('/validate-license')) {
      return {
        ok: true,
        status: 200,
        json: async () => ({
          valid: true,
          connected: false,
          migrated: true,
          content: { ran: null, queued: true, message: '', summary: [], engine: 'entity', limits: [] },
        }),
      } as Response;
    }
    return { ok: true, status: 200, json: async () => ({}) } as Response;
  });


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

const runUntilOutcome = async (status: Record<string, unknown>) => {
  vi.stubGlobal('fetch', mockFetch(status));
  render(<LicenseOnboarding />);
  openMigrateTab();
  await waitFor(() => expect(keyField()).toBeTruthy());
  fireEvent.change(keyField(), { target: { value: MIGRATION_KEY } });
  await submitMigration();
  /* The outcome panel replaces the bar once the poll reports a terminal state. */
  await waitFor(() => expect(screen.queryByText(/did not (start|finish)/i)).toBeTruthy());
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

describe('what the screen says a failed migration did to this install', () => {
  it('does not claim an emptied site was untouched, whatever the counts say', async () => {
    /* THE REGRESSION. The entity summary carries no readable counts, so the old
       inference said "nothing was changed" — over a destination whose posts and
       terms had already been force-deleted. */
    await runUntilOutcome(failed({ destructive_started: true }));

    expect(
      screen.queryByText(/nothing here was changed/i),
      'the destination said it had already been cleared',
    ).toBeNull();
    expect(screen.queryByText(/did not finish/i)).toBeTruthy();
  });

  it('does say so when the run really did stop before writing', async () => {
    /* The reassurance is worth keeping when it is true — a clone that fails in
       `preparing` has dropped nothing, and telling the user that saves them a
       restore they do not need. */
    await runUntilOutcome(failed({ destructive_started: false }));

    expect(screen.queryByText(/the migration did not start/i)).toBeTruthy();
    expect(screen.queryByText(/nothing here was changed/i)).toBeTruthy();
  });

  it('falls back to the counts when an older plugin sends no answer', async () => {
    /* `destructive_started` absent — the field is newer than some installs.
       A clone summary with real counts still reads as "this was started". */
    await runUntilOutcome(
      failed({ summary: { tables: 12, rows: 3181, files: 4025, errors: [] } }),
    );

    expect(
      screen.queryByText(/nothing here was changed/i),
      'counts prove work landed even without the breadcrumb',
    ).toBeNull();
  });

  it('and still says nothing was changed when the counts are genuinely zero', async () => {
    await runUntilOutcome(failed({ summary: { tables: 0, rows: 0, files: 0, errors: [] } }));

    expect(screen.queryByText(/the migration did not start/i)).toBeTruthy();
  });
});
