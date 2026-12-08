/**
 * A refusal that came from the BACKEND, not from the local guard.
 *
 * `destination_not_empty` is Migration\Guard asking the question the replace
 * dialog exists to answer. `destination_occupied` is the backend refusing
 * long before any of that is reached: this install is itself a live site on the
 * account, and the paste would take the address of a WordPress that is
 * currently switched on. Answering Yes changes nothing about it — the answer is
 * to deactivate the occupant in the dashboard.
 *
 * The two arrived on the same screen and were handled the same way, because the
 * consent keyed off "is there content on this install", which is true either
 * way. So the user was asked to consent, in the strongest wording this product
 * uses, to a deletion that was not going to happen — and then refused again for
 * exactly the reason as before. The guard's own refusal re-opens the question;
 * this one must not.
 *
 * And the sentence that would have told them what to do instead did not
 * survive the trim: the message is 128 characters against a 118 budget, so it
 * reached the screen as "…Deactivate it in your WPOS dashboard first, then…"
 * with the instruction cut off.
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
const keyField = () =>
  document.querySelector('[data-onboarding-input]') as HTMLInputElement;

const MIGRATION_KEY = 'WPOS-MIG-ABCDEFGH-IJKLMNOP';

const openMigrateTab = () => {
  const tab = Array.from(document.querySelectorAll('[data-onboarding-mode]')).find(
    (b) => (b.textContent ?? '').includes('Migrate'),
  ) as HTMLButtonElement;
  fireEvent.click(tab);
};

/** This install has content, so the local guard genuinely would ask. */
const OCCUPIED = {
  ok: true,
  engine_supported: true,
  needs_confirm: true,
  reasons: ['24 posts and pages', '3 user accounts'],
  engine_note: '',
  engine_limits: [],
};

/* Verbatim from licenseService.js — the length is the point of the first
   test, so it must not be paraphrased here. */
const OCCUPIED_MESSAGE =
  'This install is already a site of its own, with its own chats. '
  + 'Deactivate it in your WPOS dashboard first, then migrate onto it.';

const mockFetch = (validate: Record<string, unknown>) =>
  vi.fn(async (url: string) => {
    if (String(url).includes('/migrate/inspect')) {
      return { ok: true, status: 200, json: async () => OCCUPIED } as Response;
    }
    if (String(url).includes('/validate-license')) {
      return { ok: true, status: 200, json: async () => validate } as Response;
    }
    return { ok: true, status: 200, json: async () => ({}) } as Response;
  });

const paste = async () => {
  render(<LicenseOnboarding />);
  openMigrateTab();
  await waitFor(() => expect(keyField()).toBeTruthy());
  await new Promise((r) => setTimeout(r, 0));
  fireEvent.change(keyField(), { target: { value: MIGRATION_KEY } });
  /* The local gate is real and comes first — answer it, so what the test then
     observes is the SERVER's refusal and nothing else. */
  fireEvent.click(activateButton());
  await waitFor(() => expect(confirmDialog()).toBeTruthy());
  fireEvent.click(confirmYes());
  await waitFor(() => expect(confirmDialog()).toBeNull());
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

describe('a refusal the dialog cannot answer', () => {
  it('keeps the instruction when the message has to be trimmed', async () => {
    vi.stubGlobal('fetch', mockFetch({ valid: false, message: OCCUPIED_MESSAGE }));
    await paste();

    /* The last sentence is the only part that can be acted on, so it is the
       part that survives — the context in front of it is what gets trimmed. */
    await waitFor(() =>
      expect(screen.queryByText(/Deactivate it in your WPOS dashboard first, then migrate onto it\./)).toBeTruthy(),
    );

    /* And the whole thing is still reachable, so nothing is actually lost. */
    const line = screen.getByText(/migrate onto it\./);
    expect(line.getAttribute('title')).toBe(OCCUPIED_MESSAGE);
  });

  it('stops offering consent that would not unblock anything', async () => {
    vi.stubGlobal('fetch', mockFetch({ valid: false, message: OCCUPIED_MESSAGE }));
    await paste();

    await waitFor(() => expect(screen.queryByText(/migrate onto it\./)).toBeTruthy());

    /* The install really does hold content, so `needs_confirm` is still true —
       the question is not re-asked because the thing blocking this paste is
       upstream of it, not because it stopped applying. */
    await new Promise((r) => setTimeout(r, 0));
    expect(confirmDialog(), 'the answer decides nothing here').toBeNull();
    /* And the warning under the field stands down with it: consent to a
       deletion that is not going to happen is the one thing this screen must
       not ask for. */
    expect(screen.queryByText(/Migrating permanently deletes/)).toBeNull();
  });

  it('asks again once the user tries a different key', async () => {
    vi.stubGlobal('fetch', mockFetch({ valid: false, message: OCCUPIED_MESSAGE }));
    await paste();
    await waitFor(() => expect(screen.queryByText(/migrate onto it\./)).toBeTruthy());

    /* A different key is a different attempt; the refusal standing was about
       the last one. */
    fireEvent.change(keyField(), { target: { value: 'WPOS-MIG-ZZZZZZZZ-YYYYYYYY' } });
    await waitFor(() => expect(screen.queryByText(/Migrating permanently deletes/)).toBeTruthy());

    fireEvent.click(activateButton());
    await waitFor(() => expect(confirmDialog()).toBeTruthy());
  });

  it('leaves the guard’s own refusal alone', async () => {
    /* `destination_not_empty` IS the question the dialog answers, so it must
       re-open it — this is the case the upstream rule must not swallow. */
    vi.stubGlobal(
      'fetch',
      mockFetch({
        valid: true,
        connected: false,
        migrated: true,
        content: {
          ran: false,
          queued: false,
          reason: 'destination_not_empty',
          message: 'This site already has content of its own (24 posts and pages). Confirm the replacement to go ahead.',
        },
      }),
    );

    /* Answered before sending, or the CLIENT gate holds and the server is
       never asked — which would test nothing about the server's answer. */
    await paste();

    await waitFor(() => expect(screen.queryByText(/confirm the replacement to go ahead/i)).toBeTruthy());
    await waitFor(() => expect(confirmDialog()).toBeTruthy());
  });
});
