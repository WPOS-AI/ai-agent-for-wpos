/**
 * openComposioOAuthPopup — the popup must not be the only witness.
 *
 * The bug this guards: connecting a toolkit the user has no account with yet.
 * They sign up inside the popup, and the provider ends the signup in its own
 * product instead of resuming the OAuth handshake (Intercom lands the new
 * workspace in its inbox with a conversation open). Our callback page is never
 * reached, so no postMessage is ever sent — while Composio is holding live
 * credentials. The old helper sat there until the user gave up, then reported
 * "Window closed": a failure message and a popup that never closed itself, for a
 * connection that had worked. Connecting the same toolkit WITH an existing
 * account was fine, which is exactly why it read as an Intercom-specific fault.
 *
 * So these tests never send a success postMessage. They assert the helper gets
 * there anyway — and that it still calls a genuine abandon a failure.
 */

import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { composioApi, openComposioOAuthPopup } from './composioApi';
import { REST_NS_V1 } from '../constants/legacyProtocol';

/** A popup handle that behaves like one parked on a third-party page. */
function fakePopup() {
    return {
        closed: false,
        close: vi.fn(function (this: { closed: boolean }) { this.closed = true; }),
        location: { href: '' },
    };
}

let popup: ReturnType<typeof fakePopup>;

beforeEach(() => {
    vi.useFakeTimers();
    popup = fakePopup();
    vi.stubGlobal('open', vi.fn(() => popup));
    (window as any).wposConfig = {
        restUrl: `https://site.test/wp-json/${REST_NS_V1}`,
        nonce: 'n',
        apiUrl: 'https://api.test/api',
    };
});

afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('a provider that never redirects back', () => {
    it('resolves ok once the backend reports the connection, with no postMessage at all', async () => {
        // Not connected for the first stretch — the user is still signing up.
        const status = vi.spyOn(composioApi, 'connectStatus')
            .mockResolvedValueOnce({ status: 'INITIATED', connected: false })
            .mockResolvedValueOnce({ status: 'INITIATED', connected: false })
            .mockResolvedValue({ status: 'ACTIVE', connected: true });

        const promise = openComposioOAuthPopup('https://provider.test/oauth', 'intercom', { pollMs: 1000 });

        await vi.advanceTimersByTimeAsync(3500);
        await expect(promise).resolves.toEqual({ ok: true, slug: 'intercom', reason: null });
        expect(status).toHaveBeenCalledWith('intercom', 'site');

        /* The popup is still sitting on the provider's page, and that is where
           the user's attention is — so it gets told the outcome before it goes.
           Yanking it away with no word is what reads as a crash. */
        expect(popup.location.href).toBe('https://api.test/api/composio/connected?slug=intercom');
        expect(popup.close).not.toHaveBeenCalled();

        // The page closes itself; this is the backstop if that was refused.
        await vi.advanceTimersByTimeAsync(2600);
        expect(popup.close).toHaveBeenCalled();
    });

    it('does not believe the callback when it reports failure for a live connection', async () => {
        // An expired state token: /callback cannot verify, so it says not-ok.
        vi.spyOn(composioApi, 'connectStatus').mockResolvedValue({ status: 'ACTIVE', connected: true });

        const promise = openComposioOAuthPopup('https://provider.test/oauth', 'intercom', { pollMs: 60_000 });
        window.postMessage(
            { source: 'wpcursor-composio', ok: false, slug: 'intercom', reason: 'State token invalid or expired' },
            '*',
        );

        await vi.advanceTimersByTimeAsync(50);
        await expect(promise).resolves.toEqual({ ok: true, slug: 'intercom', reason: null });
    });
});

describe('the callback page reports success', () => {
    it('confirms it with the backend and ends in the popup, not by yanking it shut', async () => {
        const status = vi.spyOn(composioApi, 'connectStatus')
            .mockResolvedValue({ status: 'ACTIVE', connected: true });

        const promise = openComposioOAuthPopup('https://provider.test/oauth', 'intercom', { pollMs: 60_000 });
        window.postMessage({ source: 'wpcursor-composio', ok: true, slug: 'intercom' }, '*');

        await vi.advanceTimersByTimeAsync(50);
        await expect(promise).resolves.toEqual({ ok: true, slug: 'intercom', reason: null });
        expect(status).toHaveBeenCalledWith('intercom', 'site');

        // Same ending as a success we worked out ourselves — no special case.
        expect(popup.location.href).toBe('https://api.test/api/composio/connected?slug=intercom');
        expect(popup.close).not.toHaveBeenCalled();
    });

    it('is corroborated but not overruled by a status read that has not caught up', async () => {
        /* The message comes from our own callback page, which only sends it after
           the backend promoted the connection. A lagging read is not grounds for
           inventing the failure this helper exists to stop reporting. */
        vi.spyOn(composioApi, 'connectStatus').mockResolvedValue({ status: null, connected: false });

        const promise = openComposioOAuthPopup('https://provider.test/oauth', 'intercom', { pollMs: 60_000 });
        window.postMessage({ source: 'wpcursor-composio', ok: true, slug: 'intercom' }, '*');

        await vi.advanceTimersByTimeAsync(50);
        await expect(promise).resolves.toEqual({ ok: true, slug: 'intercom', reason: null });
    });
});

describe('a genuine abandon is still a failure', () => {
    it('reports the close reason when the backend has nothing', async () => {
        vi.spyOn(composioApi, 'connectStatus').mockResolvedValue({ status: null, connected: false });

        const promise = openComposioOAuthPopup('https://provider.test/oauth', 'intercom', { pollMs: 60_000 });
        popup.closed = true;

        await vi.advanceTimersByTimeAsync(3000);
        const result = await promise;
        expect(result.ok).toBe(false);
        expect(result.reason).toBe('Window closed');
    });

    it('a failing status poll is not read as connected', async () => {
        vi.spyOn(composioApi, 'connectStatus').mockRejectedValue(new Error('offline'));

        const promise = openComposioOAuthPopup('https://provider.test/oauth', 'intercom', {
            pollMs: 1000,
            timeoutMs: 5000,
        });

        await vi.advanceTimersByTimeAsync(6000);
        const result = await promise;
        expect(result.ok).toBe(false);
        expect(result.reason).toBe('Timed out');
    });
});
