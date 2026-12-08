/**
 * The bar, and the two ways it lied.
 *
 * 100% MEANT NOTHING. Two of the numbers feeding the clone's percentage are
 * measured against the SOURCE's own estimate — the row count and the file count
 * — and both are routinely low. When the real work overran the estimate the
 * fraction saturated, the last weighted stage filled, and the bar arrived at
 * 100 with tables still being written. A full bar over a running migration is
 * the one reading a progress bar is not allowed to get wrong: it turns "still
 * working" into "finished, and something is broken", and what people do about
 * that is start a second migration on top of the first.
 *
 * AND NOTHING SAID WHAT WAS HAPPENING. The stage → sentence map on this side
 * was written for the entity-level engine, so none of the clone's stage names
 * (db_data, files_sweep, url_rewrite) were in it and every minute of a real
 * migration was captioned with the fallback word "Migrating". With the bar now
 * deliberately held short of 100, that left a screen on which nothing at all
 * changed for minutes at a time.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { LicenseOnboarding } from '@/components/LicenseOnboarding';
import { REST_NS_V1 } from '../constants/legacyProtocol';

const activateButton = () =>
  document.querySelector('[data-onboarding-btn]') as HTMLButtonElement;
const keyField = () =>
  document.querySelector('[data-onboarding-input]') as HTMLInputElement;
const fill = () =>
  document.querySelector('[data-onboarding-progress-fill]') as HTMLElement | null;
const detail = () =>
  document.querySelector('[data-onboarding-progress-detail]') as HTMLElement | null;

const MIGRATION_KEY = 'WPOS-MIG-ABCDEFGH-IJKLMNOP';

const openMigrateTab = () => {
  const tab = Array.from(document.querySelectorAll('[data-onboarding-mode]')).find(
    (b) => (b.textContent ?? '').includes('Migrate'),
  ) as HTMLButtonElement;
  fireEvent.click(tab);
};

/** A clone mid-flight, as /transfer/status reports one. */
const running = (over: Record<string, unknown> = {}) => ({
  progress: {
    stage: 'db_data',
    label: 'Copying the database',
    detail: 'wp_postmeta — table 12 of 34',
    engine: 'clone',
    done: 0,
    total: 0,
    percent: 99,
    ...over,
  },
  job: { state: 'running', ran: null, message: '', summary: {}, token: 'tok' },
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
          content: { ran: null, queued: true, message: '', summary: [], engine: 'clone', limits: [] },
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

const start = async (status: Record<string, unknown>) => {
  vi.stubGlobal('fetch', mockFetch(status));
  render(<LicenseOnboarding />);
  openMigrateTab();
  await waitFor(() => expect(keyField()).toBeTruthy());
  fireEvent.change(keyField(), { target: { value: MIGRATION_KEY } });
  await submitMigration();
  await waitFor(() => expect(fill()).toBeTruthy());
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

describe('the migration progress bar', () => {
  it('never draws a full bar over a run that is still going', async () => {
    /* The server holds it at 99 (CloneJob::percent), and the screen must show
       what it was given rather than rounding its way back to a full bar. */
    await start(running());

    await waitFor(() => expect(screen.queryByText('99%')).toBeTruthy());

    expect(screen.queryByText('100%'), 'a running migration is not a finished one').toBeNull();
    expect(fill()!.style.width).toBe('99%');
  });

  it('names the clone’s own stages instead of the fallback word', async () => {
    await start(running());

    /* 'db_data' is not in this file's legacy stage map and never was — the
       server's label is the only thing that can name it. */
    await waitFor(() => expect(screen.queryByText('Copying the database')).toBeTruthy());
    expect(screen.queryByText('Migrating')).toBeNull();
  });

  it('shows what is being copied right now, under the bar', async () => {
    await start(running());

    /* The line that keeps moving while the percentage is held still. */
    await waitFor(() => expect(detail()).toBeTruthy());
    expect(detail()!.textContent).toBe('wp_postmeta — table 12 of 34');
  });

  it('does not carry one run’s high-water mark into the next', async () => {
    /* The never-backwards rule had no notion of which migration a reading
       belonged to, so a second attempt inherited the first one's number: the
       label came from the new run and the percentage from the old one. That is
       how "Installing themes — 3 of 3" was drawn at 74%, on a stage whose band
       is 30–38. */
    let polls = 0;
    vi.stubGlobal(
      'fetch',
      vi.fn(async (url: string) => {
        if (String(url).includes('/migrate/inspect')) {
          return {
            ok: true,
            status: 200,
            json: async () => ({ ok: true, engine_supported: true, needs_confirm: false, reasons: [] }),
          } as Response;
        }
        if (String(url).includes('/transfer/status')) {
          polls += 1;
          /* First reading: the tail of a previous run. Then a NEW run, earlier
             in its own sequence and with a different id. */
          const p =
            polls <= 1
              ? { stage: 'content', label: 'Copying pages', detail: '', engine: 'entity', run: 'run-1', done: 0, total: 0, percent: 74 }
              : { stage: 'theme', label: 'Installing themes', detail: '3 of 3', engine: 'entity', run: 'run-2', done: 3, total: 3, percent: 34 };
          return {
            ok: true,
            status: 200,
            json: async () => ({
              progress: p,
              job: { state: 'running', ran: null, message: '', summary: {}, token: 'tok' },
            }),
          } as Response;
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
      }),
    );

    render(<LicenseOnboarding />);
    openMigrateTab();
    await waitFor(() => expect(keyField()).toBeTruthy());
    fireEvent.change(keyField(), { target: { value: MIGRATION_KEY } });
    await submitMigration();

    await waitFor(() => expect(screen.queryByText('74%')).toBeTruthy());
    /* The new run's own number, not the old one's. */
    await waitFor(() => expect(screen.queryByText('34%')).toBeTruthy(), { timeout: 4000 });
    expect(screen.queryByText('74%'), 'the previous run does not set this one’s floor').toBeNull();
  });

  it('does not repeat a detail the stage line already carries', async () => {
    /* The legacy engine's item stages get their count appended to the label by
       describeStage; the server sends the same figures as `detail`, and both
       printed is the same number twice, one line apart. */
    await start(
      running({ stage: 'content', label: 'Copying pages', detail: '142 of 380', done: 142, total: 380 }),
    );

    await waitFor(() => expect(screen.queryByText(/Copying pages — 142 of 380/)).toBeTruthy());
    expect(detail(), 'already said one line up').toBeNull();
  });
});

describe('the poll on a site that is busy migrating', () => {
  /* THE READ IS NOT FREE, and the interval was written as though it were. On
     the SQLite drop-in every trial sandbox uses, a status read taken DURING a
     migration was measured at fifteen to twenty seconds — the writer holds the
     database and the reader queues behind it. At 1200ms apart that is a dozen
     requests in flight at once, each holding a PHP worker and an SQLite handle
     taken from the very migration they are all waiting on. */
  it('keeps one reading in flight, however slow the site is', { timeout: 15000 }, async () => {
    let statusCalls = 0;
    /* A status read that never answers — the pathological version of the
       eighteen-second one, and the one that makes the count unambiguous. */
    vi.stubGlobal(
      'fetch',
      vi.fn(async (url: string) => {
        if (String(url).includes('/transfer/status')) {
          statusCalls += 1;
          return new Promise<Response>(() => {});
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
      }),
    );

    render(<LicenseOnboarding />);
    openMigrateTab();
    await waitFor(() => expect(keyField()).toBeTruthy());
    fireEvent.change(keyField(), { target: { value: MIGRATION_KEY } });
    await submitMigration();

    await waitFor(() => expect(statusCalls).toBeGreaterThan(0));

    /* Let the watching effect settle first. It restarts once when the queued
       job is picked up — a new dep, a new interval, one deliberate read — and
       what is being pinned here is not that, it is that the count stops
       growing once nothing about the screen is changing any more. */
    await new Promise((r) => setTimeout(r, 1500));
    const settled = statusCalls;

    /* Three intervals' worth of wall clock with that read still outstanding.
       Before the guard this was one new request every 1200ms, for ever. */
    await new Promise((r) => setTimeout(r, 3600));

    expect(
      statusCalls,
      'a tick that finds the last read still running must do nothing',
    ).toBe(settled);
  });
});
