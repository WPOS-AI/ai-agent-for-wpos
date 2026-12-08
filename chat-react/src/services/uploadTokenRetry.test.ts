/**
 * Pins how an upload recovers from a rejected connection token (401).
 *
 * uploadOne has exactly one recovery: mint an UNCACHED token (force) and send
 * the file once more. Never a cached mint: PHP keeps the last token for up to
 * 14 minutes, so an unforced refresh can hand back the very token the backend
 * just rejected, and the retry would re-send the whole file (a bug recording
 * can be hundreds of MB) only to fail the same way. Never a third attempt.
 *
 * Driven through the real fileApi.upload -> uploadOne -> refreshConnectionToken
 * path; only fetch is faked, routed by URL (upload vs token mint).
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fileApi } from '@/services/api';
import { REST_NS_V1 } from '../constants/legacyProtocol';

const UPLOAD_URL = 'http://api.test/api/upload?store=disk';

type Reply = { status: number; body: unknown };
const reply = ({ status, body }: Reply) => ({
  ok: status >= 200 && status < 300,
  status,
  json: () => Promise.resolve(body),
  text: () => Promise.resolve(JSON.stringify(body)),
}) as unknown as Response;

const ok = { status: 200, body: { files: [{ id: 'f1', name: 'rec.webm', path: '/w/rec.webm', relativePath: 'rec.webm' }] } };
const rejected = { status: 401, body: { error: 'Invalid token' } };

let uploadReplies: Reply[];
let mintedToken: string | null;
const fetchMock = vi.fn();

const uploads = () => fetchMock.mock.calls.filter(([url]) => String(url).includes('/upload'));
const mints = () => fetchMock.mock.calls.filter(([url]) => String(url).includes('/token'));
const bearer = (call: unknown[]) => ((call[1] as RequestInit).headers as Record<string, string>).Authorization;
const forced = (call: unknown[]) => JSON.parse(((call[1] as RequestInit).body as string) || '{}').force === true;

beforeEach(() => {
  uploadReplies = [];
  mintedToken = 'fresh-token';
  fetchMock.mockReset();
  fetchMock.mockImplementation((url: string) => {
    if (String(url).includes('/token')) {
      return Promise.resolve(mintedToken
        ? reply({ status: 200, body: { token: mintedToken, cached: false } })
        : reply({ status: 500, body: { message: 'cannot mint' } }));
    }
    const next = uploadReplies.shift();
    if (!next) throw new Error('unexpected extra upload');
    return Promise.resolve(reply(next));
  });
  vi.stubGlobal('fetch', fetchMock);
  (window as unknown as Record<string, unknown>).wposConfig = {
    apiUrl: 'http://api.test/api',
    siteId: 'site_1',
    restUrl: `http://site.test/wp-json/${REST_NS_V1}`,
    nonce: 'nonce-1',
    token: 'rejected-token',
  };
});

afterEach(() => {
  vi.unstubAllGlobals();
  delete (window as unknown as Record<string, unknown>).wposConfig;
});

const upload = () => fileApi.upload([new File(['x'], 'rec.webm', { type: 'video/webm' })], { store: 'disk' });

describe('uploadOne after a 401', () => {
  it('mints an uncached token and sends the file once more, with the new token', async () => {
    uploadReplies = [rejected, ok];
    const result = await upload();

    expect(result.failures).toEqual([]);
    expect(result.files).toHaveLength(1);
    expect(uploads()).toHaveLength(2);
    expect(String(uploads()[0][0])).toBe(UPLOAD_URL);
    expect(bearer(uploads()[0])).toBe('Bearer rejected-token');
    expect(bearer(uploads()[1])).toBe('Bearer fresh-token');
    expect(mints()).toHaveLength(1);
    expect(forced(mints()[0])).toBe(true);
  });

  it('a second 401 is the answer: stops after exactly two uploads, no third', async () => {
    uploadReplies = [rejected, rejected];
    const result = await upload();

    expect(uploads()).toHaveLength(2);
    expect(mints()).toHaveLength(1);
    expect(result.files).toEqual([]);
    expect(result.failures).toEqual([expect.objectContaining({ name: 'rec.webm', status: 401 })]);
  });

  it('when the uncached mint fails, it does not fall back to a cached token and re-upload', async () => {
    uploadReplies = [rejected];
    mintedToken = null;
    const result = await upload();

    expect(uploads()).toHaveLength(1);
    // One forced mint, and no plain (cache-friendly) mint after it.
    expect(mints()).toHaveLength(1);
    expect(forced(mints()[0])).toBe(true);
    expect(result.failures).toEqual([expect.objectContaining({ name: 'rec.webm', status: 401 })]);
  });
});
