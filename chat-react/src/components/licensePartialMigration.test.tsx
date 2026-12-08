/**
 * A migration that finished WITH GAPS must not be shown as a clean one.
 *
 * The entity engine (every trial sandbox runs it) used to record a run that
 * reached the end as `done` whatever it had left behind — a page of posts the
 * source would not send, media that never arrived, Elementor Pro out of time.
 * The screen then said "Copied across: …" in green, and the user found the
 * missing pages by clicking on them.
 *
 * The server now reports that ending as `state: done` + `partial: true` (done,
 * so an older bundle stops polling; the flag, so this one says what it was —
 * see Transfer\Job::state). This pins that the flag is read.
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

const GAP =
  'The migration finished, but part of the site did not come across: 40 pages and posts. Everything else is here. Run the migration again to fetch what is missing.';

const openMigrateTab = () => {
  const tab = Array.from(document.querySelectorAll('[data-onboarding-mode]')).find(
    (b) => (b.textContent ?? '').includes('Migrate'),
  ) as HTMLButtonElement;
  fireEvent.click(tab);
};

const finished = (job: Record<string, unknown> = {}) => ({
  progress: { stage: 'done', label: 'Done', detail: '', engine: 'entity', done: 1, total: 1, percent: 100 },
  job: {
    state: 'done',
    ran: true,
    message: '',
    summary: { posts: 3, tables: {}, errors: [] },
    engine: 'entity',
    limits: [],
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

const migrateDialog = () =>
  document.querySelector('[data-onboarding-confirm] [role="alertdialog"]') as HTMLElement | null;

const runMigration = async (status: Record<string, unknown>) => {
  vi.stubGlobal('fetch', mockFetch(status));
  render(<LicenseOnboarding />);
  openMigrateTab();
  await waitFor(() => expect(keyField()).toBeTruthy());
  fireEvent.change(keyField(), { target: { value: MIGRATION_KEY } });
  fireEvent.click(activateButton());
  await waitFor(() => expect(migrateDialog()).toBeTruthy());
  fireEvent.click(within(migrateDialog()!).getByRole('button', { name: /yes, migrate here/i }));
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

describe('a migration that finished with parts missing', () => {
  it('is shown as unfinished, with what is missing, not as "Copied across"', async () => {
    await runMigration(
      finished({ partial: true, outcome: 'partial', message: GAP, summary: { posts: 3, tables: {}, errors: [GAP] } }),
    );

    await waitFor(() => expect(screen.queryByText(/did not finish/i)).toBeTruthy());
    expect(screen.queryByText(/copied across/i)).toBeNull();
    // Said once, not twice (it is also the first of the summary's errors).
    expect(screen.getAllByText((_, el) => el?.textContent?.includes('40 pages and posts') === true && el.children.length === 0)).toHaveLength(1);
  });

  it('a clean run is still reported as copied across', async () => {
    await runMigration(finished({ partial: false, outcome: 'done' }));

    await waitFor(() => expect(screen.queryByText(/copied across/i)).toBeTruthy());
    expect(screen.queryByText(/did not finish/i)).toBeNull();
  });
});
