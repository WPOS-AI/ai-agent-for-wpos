import type { Conversation, Message } from '../types';

// Get config from WordPress — support both wposConfig (ewb) and wpchatNext (wpchat-next)
const getConfig = () => window.wposConfig ?? window.wpchatNext;

const DEFAULT_TIMEOUT_MS = 30000;

/** A file the backend rejected as already present in the workspace. Carries
 *  the existing copy's workspace-relative path so the client can attach that
 *  instead of failing the upload. */
export interface UploadDuplicate {
  name: string;
  existingPath: string;
}

export class ApiError extends Error {
  constructor(
    message: string,
    public status: number,
    public code?: string,
    /** Populated on a 409 DUPLICATE_FILE so the caller can attach the
     *  existing workspace copy rather than surfacing a hard error. */
    public duplicates?: UploadDuplicate[]
  ) {
    super(message);
    this.name = 'ApiError';
  }
}

export class TimeoutError extends Error {
  constructor(message: string = 'Request timed out') {
    super(message);
    this.name = 'TimeoutError';
  }
}

// S8 fix: a 204 No Content or an empty body (common for DELETE) makes
// response.json() throw SyntaxError, which surfaces as a spurious error.
// Guard for those cases and return null so void/optional return types are
// satisfied without parsing an absent body.
async function parseJsonBody<T>(response: Response): Promise<T> {
  if (response.status === 204) return null as T;
  const text = await response.text();
  if (!text) return null as T;
  return JSON.parse(text) as T;
}

function createTimeoutController(timeoutMs: number = DEFAULT_TIMEOUT_MS): {
  controller: AbortController;
  cleanup: () => void;
} {
  const controller = new AbortController();
  const timeoutId = setTimeout(() => {
    controller.abort();
  }, timeoutMs);

  return {
    controller,
    cleanup: () => clearTimeout(timeoutId),
  };
}

// The backend JWT handed to the page at load time (wposConfig.token)
// expires after ~15 min (see Api::getConnectionToken / ReactChatPage), but
// a chat tab commonly stays open longer than that with no reload — every
// call then 401s forever. `POST /wpcursor/v1/token` (Api::getConnectionToken,
// registered in Api.php) already mints a fresh one; on a 401 we fetch a new
// token, patch it into the live config object, and retry the request once.
// A shared in-flight promise stops concurrent 401s from each firing their
// own refresh.
let tokenRefreshPromise: Promise<string | null> | null = null;
let tokenRefreshIsForced = false;

/**
 * Mint a fresh backend JWT and patch it into the live config object, so every
 * later HTTP call — and the WebSocket handshake, which reads `config.token`
 * too — uses it.
 *
 * `force` bypasses PHP's 14-minute token cache. Needed when the token we hold
 * was REJECTED rather than merely aged out (backend re-issued its signing key,
 * the site was re-registered, the cached copy is simply the same bad token):
 * without it, `POST /token` happily hands back the very token that just failed
 * and the retry is guaranteed to fail too.
 */
export function refreshConnectionToken(force = false): Promise<string | null> {
  // Share the in-flight request so concurrent 401s don't each mint a token —
  // EXCEPT when a forced refresh arrives while a plain one is running, since
  // that one may resolve to the cached (bad) token.
  if (tokenRefreshPromise && (!force || tokenRefreshIsForced)) {
    return tokenRefreshPromise;
  }

  // `force` rides the JSON body, not the query string: restUrl is sometimes the
  // `?rest_route=/wpcursor/v1` form (sites with plain permalinks), where an
  // appended `?force=1` would be swallowed into the route value and 404.
  const request = wpRestFetch<{ token: string; cached: boolean }>('/token', {
    method: 'POST',
    ...(force ? { body: JSON.stringify({ force: true }) } : {}),
  })
    .then((res) => {
      const config = getConfig();
      if (config && res?.token) config.token = res.token;
      return res?.token ?? null;
    })
    .catch(() => null);

  const tracked: Promise<string | null> = request.finally(() => {
    // Only clear if we're still the current attempt — a forced refresh may
    // have superseded us while this one was in flight.
    if (tokenRefreshPromise === tracked) {
      tokenRefreshPromise = null;
      tokenRefreshIsForced = false;
    }
  });

  tokenRefreshPromise = tracked;
  tokenRefreshIsForced = force;
  return tracked;
}


async function apiFetch<T>(
  endpoint: string,
  options: RequestInit & { timeout?: number } = {},
  isRetry = false
): Promise<T> {
  const config = getConfig();

  if (!config?.apiUrl) {
    throw new ApiError('API URL not configured', 500);
  }

  const url = `${config.apiUrl}${endpoint}`;
  const { timeout = DEFAULT_TIMEOUT_MS, ...fetchOptions } = options;

  const { controller, cleanup } = createTimeoutController(timeout);

  try {
    const response = await fetch(url, {
      ...fetchOptions,
      signal: controller.signal,
      headers: {
        'Content-Type': 'application/json',
        'X-Site-ID': config.siteId || '',
        'Authorization': `Bearer ${config.token || ''}`,
        ...fetchOptions.headers,
      },
    });

    if (!response.ok) {
      // Expired token — refresh once and replay this exact request before
      // giving up. isRetry guards against looping if the backend still
      // says 401 with a freshly-minted token (e.g. license actually revoked).
      if (response.status === 401 && !isRetry) {
        const newToken = await refreshConnectionToken();
        if (newToken) {
          return apiFetch<T>(endpoint, options, true);
        }
      }

      const errorData = await response.json().catch(() => ({}));
      throw new ApiError(
        // Most backend routes answer { error }, not { message }; reading only
        // `message` turned every one into the generic text below.
        errorData.message || errorData.error || 'API request failed',
        response.status,
        errorData.code
      );
    }

    return parseJsonBody<T>(response);
  } catch (error) {
    if (error instanceof Error && error.name === 'AbortError') {
      throw new TimeoutError(`Request timed out after ${timeout}ms`);
    }
    throw error;
  } finally {
    cleanup();
  }
}

// Conversation API responses
interface ConversationsResponse {
  conversations: Conversation[];
  hasMore: boolean;
  total: number;
}

interface ConversationResponse {
  conversation: Conversation;
  messages: Message[];
}

// Conversations API
/** The account's saved Appearance choice (Workspace -> Settings). */
export const accountThemeApi = {
  async get(): Promise<'light' | 'dark' | 'system' | null> {
    const res = await apiFetch<{ theme: 'light' | 'dark' | 'system' | null }>('/license/theme');
    return res?.theme ?? null;
  },
  /** Saves a theme picked in Command Center on the account, so Workspace shows the same one. */
  async set(theme: 'light' | 'dark' | 'system'): Promise<void> {
    await apiFetch<{ theme: string }>('/license/theme', { method: 'PUT', body: JSON.stringify({ theme }) });
  },
};

export const conversationsApi = {
  async list(params: {
    page?: number;
    limit?: number;
    search?: string;
    favorites?: boolean;
  } = {}): Promise<ConversationsResponse> {
    const { page = 1, limit = 20, search, favorites } = params;
    const queryParams = new URLSearchParams({
      page: String(page),
      limit: String(limit),
    });

    if (search) queryParams.set('search', search);
    if (favorites) queryParams.set('favorites', 'true');

    return apiFetch<ConversationsResponse>(`/conversations?${queryParams}`);
  },

  /** Title + message-content search; each hit carries the matching message text. */
  async searchContent(q: string, limit = 20): Promise<{
    results: Array<{ id: string; title: string; last_message_at?: string | number | null; matching_content?: string | null }>;
  }> {
    const params = new URLSearchParams({ q, limit: String(limit) });
    return apiFetch(`/conversations/search?${params}`);
  },

  async get(id: string): Promise<ConversationResponse> {
    return apiFetch<ConversationResponse>(`/conversations/${id}`);
  },

  async create(title?: string): Promise<{ conversation: Conversation }> {
    return apiFetch<{ conversation: Conversation }>('/conversations', {
      method: 'POST',
      body: JSON.stringify({ title }),
    });
  },

  async update(
    id: string,
    data: { title?: string; isFavorite?: boolean }
  ): Promise<{ conversation: Conversation }> {
    return apiFetch<{ conversation: Conversation }>(`/conversations/${id}`, {
      method: 'PATCH',
      body: JSON.stringify(data),
    });
  },

  async delete(id: string): Promise<void> {
    await apiFetch(`/conversations/${id}`, {
      method: 'DELETE',
    });
  },

  /** Credits this chat has been charged, from the backend's credit ledger
   *  (the same rows billing uses), never recomputed from tokens here. */
  async creditsUsed(id: string): Promise<number> {
    const res = await apiFetch<{ credits_used?: number }>(`/conversations/${id}/cost`);
    return Math.max(0, Number(res?.credits_used) || 0);
  },

  async toggleFavorite(id: string, isFavorite: boolean): Promise<{ conversation: Conversation }> {
    return this.update(id, { isFavorite });
  },
};

// File upload
/** A single file the backend pulled out of an uploaded .zip (kanban #8). */
export interface ExtractedZipFile {
  name: string;
  relativePath: string;
  size: number;
}
/** Present on a .zip's UploadedFileResponse — the media the backend
 *  extracted from the archive into a sibling `<name>-extracted/` folder. */
export interface ExtractedZipInfo {
  extractedTo: string;
  fileCount: number;
  files: ExtractedZipFile[];
  truncated: boolean;
  /** Present when this zip re-upload RESTORED missing media into an existing
   *  extracted folder (rather than a fresh extraction): `fileCount`/`files` are
   *  the restored items and `alreadyPresentCount` is how many were already
   *  there. Lets the composer show "restored N, M already existed". */
  restored?: boolean;
  alreadyPresentCount?: number;
  /** Basenames of files the zip contained that the user had ALREADY uploaded
   *  standalone — dropped from the extraction so they don't show twice. Drives
   *  the "already exists" notice on a fresh zip upload. */
  skippedExisting?: string[];
  /** Media files (image/video/audio) the backend pulled out of the archive
   *  and pushed into the WP media library instead of leaving on disk — these do
   *  NOT appear in `files` (which is disk-only). `duplicate` marks ones that
   *  already existed in the library. Drives a Media Library refresh + notice. */
  wpMedia?: Array<{ name: string; size: number; mimeType: string; wpMediaId: number; wpUrl: string; duplicate?: boolean }>;
  /** Fonts pulled from the archive and registered in the WP Fonts Library
   *  (not the media library). Drives a Fonts-source refresh + notice. */
  wpFonts?: UploadedFontInfo[];
  /** True when EVERY item in this re-uploaded zip already existed in WP
   *  (content-hash matched) and nothing new landed — drives an "already
   *  uploaded" notice instead of "added N files". */
  allDuplicate?: boolean;
  /** Entries the backend left out (wrong type, nested archive, active SVG…). */
  skipped?: Array<{ name: string; reason: string }>;
}

/** A font the backend registered in the WordPress Fonts Library. */
export interface UploadedFontInfo {
  id: number;
  /** Original upload/extraction filename — set for fonts a .zip carried, used
   *  in the consolidated "already exists" notice. */
  name?: string;
  family: string;
  family_id?: number;
  slug?: string;
  weight?: string;
  style?: string;
  url?: string;
  filename?: string;
  size?: number;
  duplicate?: boolean;
}
export interface UploadedFileResponse {
  id: string;
  name: string;
  storedName: string;
  path: string;
  relativePath: string;
  size: number;
  mimeType: string;
  uploadedAt: string;
  extracted?: ExtractedZipInfo;
  /** Set when the backend refused to extract this .zip (secure extraction);
   *  nothing from the archive was added. See utils/zipExtractMessage. */
  extractError?: string;
  /** Set when the backend pushed this media file straight into the WordPress
   *  media library (image/video/audio/font) instead of the workspace disk.
   *  `store === 'wp'`, `wpMediaId` is the attachment ID and `wpUrl` the public
   *  media URL. Such files have no meaningful `path`/`relativePath`. */
  store?: 'wp';
  wpMediaId?: number;
  wpUrl?: string;
  /** True when the file was NOT uploaded because an identical copy (same
   *  content hash) already exists in the WP media library — the caller
   *  attaches that existing attachment (wpMediaId/wpUrl) and shows an
   *  "already exists" notice instead of adding a second copy. */
  duplicate?: boolean;
  /** True when this upload was a font routed to the WP Fonts Library (not the
   *  media library). `font` carries the registered font's details. Such
   *  responses have no `wpMediaId`/`path` — the caller refreshes the Fonts
   *  source and notifies instead of attaching a media pill. */
  isFont?: boolean;
  font?: UploadedFontInfo;
  /** True when this is a DOCUMENT mirrored to WP media: it carries both a
   *  `wpMediaId`/`wpUrl` (so it shows in the media library + Docs tab) AND a
   *  hidden local `relativePath` the agent can Read. The Files panel shows it
   *  via WP media (NOT the workspace tree), so the client must NOT inject it as
   *  a workspace file — it just refreshes the media source. */
  mirroredDoc?: boolean;
}

// Per-file timeout. With per-file requests the browser handles concurrency
// (~6 in-flight per origin), so 200 MB on a slow link gets its own 10 min
// window without starving the rest.
const UPLOAD_TIMEOUT_MS = 600000; // 10 minutes per file

/* Upload burst control (kanban #524, 30-image crash).
 * The WPOS API host runs HTTP/2, so the browser multiplexes every upload
 * request onto one connection at once — and the edge nginx counts each
 * HTTP/2 stream as a connection: `limit_conn 10` + `limit_req 10r/s
 * burst=20` killed ~20 of 30 parallel uploads (rejections surface as
 * 404/503 with an HTML body). Cap our own concurrency well below the
 * edge limits and retry transient rejections with backoff. */
const UPLOAD_CONCURRENCY = 3;
const UPLOAD_MAX_ATTEMPTS = 3; // 1 try + 2 retries
const UPLOAD_RETRY_BASE_MS = 900;
// 404 is retryable HERE only because this route always exists on the
// backend — a 404 on /api/upload is the edge's masked 503 (error_page
// 503 → missing /50x.html). 4xx validation errors are NOT retried.
const UPLOAD_RETRYABLE_STATUSES = new Set([404, 408, 425, 429, 500, 502, 503, 504]);

/* Where the backend should put the file. Default (undefined) routes media
 * (image/video/audio/font) into the WordPress media library, which drops the
 * response's `relativePath`. Pass 'disk' when the caller needs to persist a
 * workspace path — e.g. a bug recording, which a support ticket stores as
 * `recording_path` and plays back through the signed serve URL. */
export type UploadStore = 'disk';

async function uploadOne(file: File, store?: UploadStore, isRetry = false): Promise<UploadedFileResponse> {
  const config = getConfig();
  const formData = new FormData();
  formData.append('files', file);

  const { controller, cleanup } = createTimeoutController(UPLOAD_TIMEOUT_MS);

  try {
    const response = await fetch(`${config?.apiUrl}/upload${store ? `?store=${store}` : ''}`, {
      method: 'POST',
      signal: controller.signal,
      headers: {
        'X-Site-ID': config?.siteId || '',
        'Authorization': `Bearer ${config?.token || ''}`,
      },
      body: formData,
    });

    // Stale/rejected token (page open past its 24h life, key re-issued): mint a
    // fresh one and retry once, same as apiFetch does.
    if (response.status === 401 && !isRetry && await refreshConnectionToken(true)) {
      return uploadOne(file, store, true);
    }

    if (!response.ok) {
      const errorData = await response.json().catch(() => ({}));
      let errorMessage = errorData.message || errorData.error || 'Upload failed';

      if (typeof errorMessage === 'string') {
        errorMessage = errorMessage
          .replace(/File path:?\s*[^\s]+/gi, 'File')
          .replace(/path:?\s*[^\s]+/gi, '')
          .trim();
      }

      throw new ApiError(
        errorMessage,
        response.status,
        errorData.code,
        Array.isArray(errorData.duplicates) ? errorData.duplicates : undefined,
      );
    }

    const data = await response.json();
    // A media file whose bytes already exist in the WP library comes back with
    // an empty `files` and a single `wpDuplicates` entry — surface it as a
    // duplicate-marked response so the caller attaches the existing attachment
    // instead of failing with "no file metadata".
    if ((!data?.files || !data.files[0]) && Array.isArray(data?.wpDuplicates) && data.wpDuplicates[0]) {
      return { ...data.wpDuplicates[0], duplicate: true } as UploadedFileResponse;
    }
    // A font routed to the WP Fonts Library comes back with empty `files` and a
    // single `fonts` entry — surface it as a font-marked response so the caller
    // refreshes the Fonts source instead of failing with "no file metadata".
    if ((!data?.files || !data.files[0]) && Array.isArray(data?.fonts) && data.fonts[0]) {
      const font = data.fonts[0];
      return {
        id: String(font.id),
        name: font.filename || font.name || font.family || `font-${font.id}`,
        mimeType: 'font/*',
        size: font.size ?? 0,
        isFont: true,
        font,
        duplicate: !!font.duplicate,
      } as UploadedFileResponse;
    }
    // Backend always wraps a single file in `{ success, files: [...] }`.
    if (!data?.files || !data.files[0]) {
      throw new ApiError('Upload returned no file metadata', response.status);
    }
    // A single-file POST can still carry a wpDuplicates entry if the backend
    // both stored something and matched a dupe; the common case is one-or-other.
    return data.files[0] as UploadedFileResponse;
  } catch (error) {
    if (error instanceof Error && error.name === 'AbortError') {
      throw new TimeoutError(
        `Upload of "${file.name}" timed out after ${UPLOAD_TIMEOUT_MS / 1000} seconds`,
      );
    }
    throw error;
  } finally {
    cleanup();
  }
}

/** True for failures worth a retry: edge rate-limit rejections (incl.
 * the masked-503 404), server hiccups, and network drops. Validation
 * errors (400/401/403/413/415) and per-file timeouts are final. */
function isRetryableUploadError(error: unknown): boolean {
  if (error instanceof TimeoutError) return false;
  if (error instanceof ApiError) return UPLOAD_RETRYABLE_STATUSES.has(error.status);
  // fetch network failure (TypeError) or other transport-level error
  return error instanceof Error && error.name !== 'AbortError';
}

const sleep = (ms: number) => new Promise<void>((r) => setTimeout(r, ms));

async function uploadWithRetry(file: File, store?: UploadStore): Promise<UploadedFileResponse> {
  let lastError: unknown;
  for (let attempt = 1; attempt <= UPLOAD_MAX_ATTEMPTS; attempt++) {
    try {
      return await uploadOne(file, store);
    } catch (err) {
      lastError = err;
      if (attempt === UPLOAD_MAX_ATTEMPTS || !isRetryableUploadError(err)) throw err;
      // 900ms, 1800ms (+ jitter) — long enough for the edge's 10r/s
      // token bucket to drain, short enough to feel instant.
      await sleep(UPLOAD_RETRY_BASE_MS * attempt + Math.random() * 300);
    }
  }
  throw lastError;
}

export interface UploadFailure {
  name: string;
  message: string;
  /** HTTP status when the backend rejected the file, so callers can word
   *  the failure for a person rather than echo the raw server text. */
  status?: number;
  /** Keep transport failures distinguishable after the batch uploader turns
   *  individual thrown errors into serializable result objects. */
  kind?: 'timeout';
}

export const fileApi = {
  /* Uploads each file as its own POST through a small worker pool.
   * Concurrency stays below the edge's per-IP connection limit (HTTP/2
   * streams each count as a connection there), transient rejections are
   * retried per file, and one bad file no longer discards the uploads
   * that succeeded — successes and failures are reported separately. */
  async upload(files: File[], opts?: { store?: UploadStore }): Promise<{
    success: boolean;
    files: (UploadedFileResponse & { sourceFile: File })[];
    failures: UploadFailure[];
    duplicates: UploadDuplicate[];
  }> {
    if (files.length === 0) return { success: true, files: [], failures: [], duplicates: [] };

    const results: (UploadedFileResponse | null)[] = new Array(files.length).fill(null);
    const failures: UploadFailure[] = [];
    // Files the backend rejected because an identical copy already lives in the
    // workspace (409 DUPLICATE_FILE). These are NOT failures — the caller
    // attaches the existing copy from `existingPath` instead of re-uploading.
    const duplicates: UploadDuplicate[] = [];
    let cursor = 0;

    const worker = async () => {
      while (cursor < files.length) {
        const index = cursor++;
        const file = files[index];
        try {
          results[index] = await uploadWithRetry(file, opts?.store);
        } catch (err) {
          if (err instanceof ApiError && err.code === 'DUPLICATE_FILE' && err.duplicates?.length) {
            for (const d of err.duplicates) duplicates.push(d);
          } else {
            failures.push({
              name: file.name,
              message: err instanceof Error && err.message ? err.message : 'Upload failed',
              ...(err instanceof ApiError ? { status: err.status } : {}),
              ...(err instanceof TimeoutError ? { kind: 'timeout' as const } : {}),
            });
          }
        }
      }
    };

    await Promise.all(
      Array.from({ length: Math.min(UPLOAD_CONCURRENCY, files.length) }, worker),
    );

    return {
      success: failures.length === 0,
      duplicates,
      // Keep selection order; drop slots whose upload failed. Pair each
      // response with the exact original File it came from (by array
      // position, not by name) — when two picked files share the same
      // name (e.g. two different photos both called "photo.jpg"), a
      // name-based lookup on the caller's side would resolve both to
      // whichever file matched first, silently duplicating one preview
      // and losing the other's content everywhere it's rendered.
      files: results
        .map((r, i) => (r ? { ...r, sourceFile: files[i] } : null))
        .filter((r): r is UploadedFileResponse & { sourceFile: File } => r !== null),
      failures,
    };
  },
};

// Workspace file tree
export interface WorkspaceFileNode {
  name: string;
  type: 'file' | 'directory';
  path: string;
  size?: number;
  mimeType?: string;
  children?: WorkspaceFileNode[];
}

export const workspaceApi = {
  async listFiles(): Promise<{ success: boolean; tree: WorkspaceFileNode[] }> {
    return apiFetch<{ success: boolean; tree: WorkspaceFileNode[] }>('/upload/workspace-files');
  },
  /* Permanently deletes a single workspace file by its relative path
     (e.g. `uploads/foo.mp4` or `images/bar.png`). The backend returns
     2xx on success; on failure the promise rejects and the caller can
     fall back to a local-hide stopgap. */
  async deleteFile(path: string): Promise<{ success: boolean }> {
    const encoded = encodeURIComponent(path);
    return apiFetch<{ success: boolean }>(`/upload/workspace-files?path=${encoded}`, {
      method: 'DELETE',
    });
  },
  /* Permanently deletes several workspace files in ONE request — used by
     the gallery's multi-select delete instead of firing one DELETE per
     file, which at scale (100+ selected) blew past the tunnel's per-IP
     rate limit and surfaced as 429s. */
  async bulkDeleteFiles(paths: string[]): Promise<{ success: boolean; deleted: string[]; failed: { path: string; error: string }[] }> {
    return apiFetch<{ success: boolean; deleted: string[]; failed: { path: string; error: string }[] }>('/upload/workspace-files/bulk-delete', {
      method: 'POST',
      body: JSON.stringify({ paths }),
    });
  },
};

// Credits API
export const creditsApi = {
  async getBalance(): Promise<{ credits: number; plan: string }> {
    return apiFetch('/credits/balance');
  },
};

// Referrals API — Settings → Referrals. Owner-only on the backend (a member
// key gets 403); the account is the site token's, never a parameter.
export type ReferralStatus = 'signed_up' | 'activated' | 'trialing' | 'converted' | 'rewarded' | 'reversed';
export type ReferralShareChannel = 'copy' | 'qr' | 'x' | 'linkedin' | 'email';
export interface SiteReferralSummary {
  /** Null, like `link`, for a member without `referrals.share`. */
  code: string | null;
  link: string | null;
  /** Server-rendered QR for `link`; null if the render failed or sharing is withheld. */
  qrSvg: string | null;
  /** False when the viewer holds referrals.view but not referrals.share. Absent on older backends (= owner). */
  canShare?: boolean;
  offer: {
    inviteeBonusCredits: number;
    /** Paid to the referrer when the invitee sends their first message. */
    firstMessageRewardCredits?: number;
    referrerRewardCredits: number;
    ladder: { upTo: number | null; credits: number }[];
    clawbackDays: number;
  };
  stats: { invitesSent: number; signedUp: number; buildingNow: number; pending: number; converted: number; creditsEarned: number };
  nextReward: { credits: number; capped: boolean };
  referrals: { id: string; invitee: string; status: ReferralStatus; rewardCredits: number; signedUpAt: string; convertedAt?: string | null; rewardedAt?: string | null }[];
}
export const referralsApi = {
  async getSummary(): Promise<SiteReferralSummary> {
    return apiFetch('/referrals/site-summary');
  },
  /** Counts toward "Invites sent". Best-effort — never blocks the copy. */
  async recordShare(channel: ReferralShareChannel): Promise<void> {
    await apiFetch('/referrals/site-share', { method: 'POST', body: JSON.stringify({ channel }) }).catch(() => {});
  },
};

// Community: has this site's account already shared the site? (the "Share this to the Community" card stays away once it has)
export interface CommunityShareStatus { shared: boolean; state: 'published' | 'pending' | null; template: boolean }
export const communityApi = {
  async getShareStatus(): Promise<CommunityShareStatus> {
    return apiFetch('/community/share-status');
  },
};

// Agents API
export const agentsApi = {
  async list(): Promise<{ agents: Array<{ id: string; name: string; description: string; icon: string }> }> {
    return apiFetch('/agents');
  },
};

// MCP Status API
export const mcpApi = {
  async getStatus(): Promise<{ configured: string[]; currentConfig: Record<string, unknown> }> {
    return apiFetch('/mcp-status');
  },
};

// Plans API
export const plansApi = {
  async list(conversationId: string): Promise<{ plans: Array<{ id: string; title: string; filename: string; content_preview?: string; created_at: string; updated_at: string }> }> {
    return apiFetch(`/conversations/${conversationId}/plans`);
  },
};

// Playbook API — the per-site self-growing memory. Every write answers with
// the whole saved playbook, so the panel redraws from what the server kept.
import type { PlaybookData, PlaybookKind } from '../types/playbook';
import { REST_NS_EWB_V1, REST_NS_EWB_V2, REST_NS_V1_SUFFIX_RE } from '../constants/legacyProtocol';
type PlaybookWrite = { playbook: PlaybookData; id?: string };
const playbookWrite = (path: string, method: 'POST' | 'PATCH', body?: object) =>
  apiFetch<PlaybookWrite>(`/playbook${path}`, { method, ...(body ? { body: JSON.stringify(body) } : {}) });
const pbId = (id: string) => encodeURIComponent(id);
export const playbookApi = {
  async get(): Promise<{ playbook: PlaybookData }> {
    return apiFetch<{ playbook: PlaybookData }>('/playbook');
  },
  addEntry: (body: { ch: string; text: string; kind?: PlaybookKind; scope?: string[]; pinned?: boolean }) =>
    playbookWrite('/entries', 'POST', body),
  updateEntry: (id: string, body: { text?: string; kind?: PlaybookKind; scope?: string[]; pinned?: boolean; pinWhy?: string }) =>
    playbookWrite(`/entries/${pbId(id)}`, 'PATCH', body),
  retireEntry: (id: string) => playbookWrite(`/entries/${pbId(id)}/retire`, 'POST'),
  confirmEntry: (id: string, text?: string) =>
    playbookWrite(`/entries/${pbId(id)}/confirm`, 'POST', text === undefined ? {} : { text }),
  dismissEntry: (id: string) => playbookWrite(`/entries/${pbId(id)}/dismiss`, 'POST'),
  /** Entry `id` replaces `replaces` (the older one is kept in history as replaced). */
  replaceEntry: (id: string, replaces: string) => playbookWrite(`/entries/${pbId(id)}/replace`, 'POST', { replaces }),
  acceptInbox: (id: string, text?: string) =>
    playbookWrite(`/inbox/${pbId(id)}/accept`, 'POST', text === undefined ? {} : { text }),
  dismissInbox: (id: string) => playbookWrite(`/inbox/${pbId(id)}/dismiss`, 'POST'),
  resolveChallenge: (id: string, decision: 'keep' | 'exception') =>
    playbookWrite(`/inbox/${pbId(id)}/resolve`, 'POST', { decision }),
  promoteBranch: (id: string) => playbookWrite(`/branches/${pbId(id)}/promote`, 'POST'),
};

// Scraped Pages API
export const scrapedPagesApi = {
  async list(conversationId: string): Promise<{ pages: Array<{ url: string; title: string; path: string }> }> {
    return apiFetch(`/conversations/${conversationId}/scraped-pages`);
  },
};

// Connector Token API (uses WordPress REST, not backend API)
// Exported so settingsApi.ts can reuse the same nonce/timeout/error plumbing.
export async function wpRestFetch<T>(
  endpoint: string,
  options: RequestInit & { timeout?: number } = {}
): Promise<T> {
  const config = getConfig();
  if (!config?.restUrl) {
    throw new ApiError('REST URL not configured', 500);
  }

  const base = config.restUrl.replace(/\/+$/, '');
  const url = `${base}${endpoint}`;
  const { timeout = DEFAULT_TIMEOUT_MS, ...fetchOptions } = options;
  const { controller, cleanup } = createTimeoutController(timeout);

  try {
    const response = await fetch(url, {
      ...fetchOptions,
      signal: controller.signal,
      headers: {
        'Content-Type': 'application/json',
        'X-WP-Nonce': config.nonce || '',
        ...fetchOptions.headers,
      },
    });

    if (!response.ok) {
      const errorData = await response.json().catch(() => ({}));
      throw new ApiError(
        errorData.error || errorData.message || 'Request failed',
        response.status,
        errorData.code
      );
    }

    // S8 fix: guard 204/empty body before parsing (e.g. DELETE responses).
    return parseJsonBody<T>(response);
  } catch (error) {
    if (error instanceof Error && error.name === 'AbortError') {
      throw new TimeoutError(`Request timed out after ${timeout}ms`);
    }
    throw error;
  } finally {
    cleanup();
  }
}

// Undo ledger API (WordPress REST — wpcursor-ewb/v1 namespace). Unlike the other
// helpers this returns the body of a 409 conflict too: the diff is the point.
export interface UndoChange {
  id: number;
  kind: string;
  object_id: number;
  key: string;
  label: string;
  restored?: boolean;
  reason?: string;
  conflict?: { reason?: string; fields?: Record<string, unknown>; changed?: boolean; detail?: string };
}
export interface UndoResult {
  status: 'restored' | 'partial' | 'failed' | 'conflict' | 'dry_run' | 'nothing';
  run_id?: string;
  undo_run_id?: string;
  message?: string;
  would_restore?: number;
  clean?: number;
  objects?: UndoChange[];
  restored?: UndoChange[];
  conflicts?: UndoChange[];
  failed?: UndoChange[];
  skipped?: UndoChange[];
  partial?: boolean;
  skipped_unrecorded?: number;
}
export interface RevertTurnOptions { dry_run?: boolean; skip_conflicts?: boolean; force?: boolean }

export const undoApi = {
  async revertTurn(runId: string, opts: RevertTurnOptions = {}): Promise<UndoResult> {
    const config = getConfig();
    if (!config?.restUrl) throw new ApiError('REST URL not configured', 500);
    const base = config.restUrl.replace(REST_NS_V1_SUFFIX_RE, REST_NS_EWB_V1);
    const { controller, cleanup } = createTimeoutController(60000);
    try {
      const response = await fetch(`${base}/undo/revert-turn`, {
        method: 'POST',
        signal: controller.signal,
        headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce || '' },
        body: JSON.stringify({ run_id: runId, ...opts }),
      });
      const body = await response.json().catch(() => ({}));
      if (response.status === 409 || response.status === 404 || response.ok) {
        return (body && body.status ? body : { status: response.status === 404 ? 'nothing' : 'failed', message: body?.message }) as UndoResult;
      }
      throw new ApiError(body?.message || body?.error || 'Request failed', response.status, body?.code);
    } catch (error) {
      if (error instanceof Error && error.name === 'AbortError') throw new TimeoutError('Request timed out');
      throw error;
    } finally {
      cleanup();
    }
  },
};

// Widgets API (WordPress REST — wpcursor-ewb/v2 namespace)
async function wpRestV2Fetch<T>(
  endpoint: string,
  options: RequestInit & { timeout?: number } = {}
): Promise<T> {
  const config = getConfig();
  if (!config?.restUrl) {
    throw new ApiError('REST URL not configured', 500);
  }

  // restUrl is wpcursor/v1 — we need wpcursor-ewb/v2
  const base = config.restUrl.replace(REST_NS_V1_SUFFIX_RE, REST_NS_EWB_V2);
  const url = `${base}${endpoint}`;
  const { timeout = DEFAULT_TIMEOUT_MS, ...fetchOptions } = options;
  const { controller, cleanup } = createTimeoutController(timeout);

  try {
    const response = await fetch(url, {
      ...fetchOptions,
      signal: controller.signal,
      headers: {
        'Content-Type': 'application/json',
        'X-WP-Nonce': config.nonce || '',
        ...fetchOptions.headers,
      },
    });

    if (!response.ok) {
      const errorData = await response.json().catch(() => ({}));
      throw new ApiError(
        errorData.error || errorData.message || 'Request failed',
        response.status,
        errorData.code
      );
    }

    // S8 fix: guard 204/empty body before parsing (e.g. DELETE responses).
    return parseJsonBody<T>(response);
  } catch (error) {
    if (error instanceof Error && error.name === 'AbortError') {
      throw new TimeoutError(`Request timed out after ${timeout}ms`);
    }
    throw error;
  } finally {
    cleanup();
  }
}

export interface WidgetsListResponse {
  widgets: Array<{
    id: number;
    name: string;
    title: string;
    icon: string;
    is_active: boolean;
    created_at: string;
    updated_at: string;
  }>;
  pagination: {
    page: number;
    per_page: number;
    total: number;
    total_pages: number;
  };
}

export const widgetsApi = {
  async list(params: { page?: number; per_page?: number; search?: string } = {}): Promise<WidgetsListResponse> {
    const { page = 1, per_page = 100, search } = params;
    const qp = new URLSearchParams({ page: String(page), per_page: String(per_page) });
    if (search) qp.set('search', search);
    return wpRestV2Fetch<WidgetsListResponse>(`/widgets?${qp}`);
  },

  async toggle(id: number): Promise<{ id: number; is_active: boolean }> {
    return wpRestV2Fetch(`/widgets/${id}/toggle`, { method: 'POST' });
  },

  async duplicate(id: number): Promise<{ widget: { id: number; name: string; title: string } }> {
    return wpRestV2Fetch(`/widgets/${id}/duplicate`, { method: 'POST' });
  },

  async delete(id: number): Promise<void> {
    await wpRestV2Fetch(`/widgets/${id}`, { method: 'DELETE' });
  },

  async exportBundle(params: { widget_ids?: number[]; all_widgets?: boolean; all_themes?: boolean; all_snippets?: boolean }): Promise<{ success: boolean; bundle: Record<string, unknown> }> {
    return wpRestV2Fetch('/bundles/export', {
      method: 'POST',
      body: JSON.stringify(params),
    });
  },

  async importBundle(bundle: Record<string, unknown>): Promise<{ success: boolean; widgets: { created: number; updated: number; skipped: number; failed: number } }> {
    return wpRestV2Fetch('/bundles/import', {
      method: 'POST',
      body: JSON.stringify({ bundle, conflict_strategy: 'skip' }),
    });
  },
};

// AgentSEO Engine API (WordPress REST — wpcursor-ewb/v2 namespace)
export interface SeoEngineState {
  // Matches SeoEngineProvider::state() — the backend returns 'wpos_seo' for the
  // rendering state. ('agentseo' is only a legacy *input* alias accepted by the
  // POST route; it is never returned, so the UI must compare against 'wpos_seo'.)
  state: 'legacy' | 'shadow' | 'wpos_seo';
  states: string[];
  renders_head: boolean;
  dual_writing: boolean;
  canary_last: unknown;
  parity: { ready?: boolean; checked?: number; passed?: number; failed?: number } | null;
}

// Session cache, same shape as the `handoff` cache above — the Preferences
// tab unmounts AgentSeoEngineSection on every tab switch, so without this a
// remount re-fetched /seo/engine every time you came back to Preferences.
// `force` bypasses it (post-mutation); get() with no args reuses the cache
// so a remount paints instantly instead of re-hitting the network.
let _seoEngineCache: SeoEngineState | null = null;
let _seoEngineInflight: Promise<SeoEngineState> | null = null;

export const seoEngineApi = {
  async get(force = false): Promise<SeoEngineState> {
    if (!force && _seoEngineCache) return _seoEngineCache;
    if (!_seoEngineInflight) {
      _seoEngineInflight = wpRestV2Fetch<SeoEngineState>('/seo/engine')
        .then((s) => { _seoEngineCache = s; _seoEngineInflight = null; return s; })
        .catch((e) => { _seoEngineInflight = null; throw e; });
    }
    return _seoEngineInflight;
  },

  async setState(state: string, force = false): Promise<{ state: string; renders_head: boolean }> {
    const qp = new URLSearchParams({ state });
    if (force) qp.set('force', 'true');
    const result = await wpRestV2Fetch<{ state: string; renders_head: boolean }>(`/seo/engine?${qp}`, { method: 'POST' });
    _seoEngineCache = null; // invalidate — next get() re-fetches the full state (parity/canary_last, etc.)
    return result;
  },

  /** Guarded enable — runs the same shadow→migrate→verify→canary flow as the
   *  old wp-admin AgentSEO Engine page, so a non-fresh site doesn't need
   *  parity to already be green before this can act. */
  async guidedEnable(): Promise<{ message: string; state: string; renders_head: boolean }> {
    const result = await wpRestV2Fetch<{ message: string; state: string; renders_head: boolean }>('/seo/engine/enable', { method: 'POST' });
    _seoEngineCache = null;
    return result;
  },
};

/** Site privacy switches (PG-095), GET/POST wpcursor-ewb/v2/privacy. */
export interface PrivacySettings {
  hide_user_list: boolean;
  recommended?: boolean;
  effect?: string;
}

export const privacyApi = {
  async get(): Promise<PrivacySettings> {
    return wpRestV2Fetch<PrivacySettings>('/privacy');
  },

  async setHideUserList(on: boolean): Promise<PrivacySettings> {
    return wpRestV2Fetch<PrivacySettings>('/privacy', {
      method: 'POST',
      body: JSON.stringify({ hide_user_list: on }),
    });
  },
};

// Snippets API (WordPress REST — wpcursor-ewb/v2 namespace)
export interface Snippet {
  id: number;
  name: string;
  title: string;
  description: string;
  language: string;
  execution_type: string;
  hook_name: string;
  hook_priority: number;
  is_active: boolean;
  error_count: number;
  last_error: string | null;
  created_at: string;
  updated_at: string;
}

export interface SnippetsListResponse {
  snippets: Snippet[];
  total: number;
}

export const snippetsApi = {
  async list(): Promise<SnippetsListResponse> {
    return wpRestV2Fetch<SnippetsListResponse>('/snippets');
  },

  async toggle(id: number): Promise<{ success: boolean; active: boolean }> {
    return wpRestV2Fetch(`/snippets/${id}/toggle`, { method: 'POST' });
  },

  async duplicate(id: number): Promise<{ success: boolean; snippet_id: number }> {
    return wpRestV2Fetch(`/snippets/${id}/duplicate`, { method: 'POST' });
  },

  async delete(id: number): Promise<{ success: boolean }> {
    return wpRestV2Fetch(`/snippets/${id}`, { method: 'DELETE' });
  },
};

export const connectorApi = {
  async saveToken(connector: string, token: string): Promise<{ success: boolean; connector: string }> {
    return wpRestFetch('/connector-token', {
      method: 'POST',
      body: JSON.stringify({ connector, token }),
    });
  },

  async getStatus(): Promise<{ connectors: Record<string, boolean> }> {
    return wpRestFetch('/connector-token');
  },

  async revokeToken(connector: string): Promise<{ success: boolean; connector: string }> {
    return wpRestFetch('/connector-token', {
      method: 'DELETE',
      body: JSON.stringify({ connector }),
    });
  },
};

// ==================== TICKETS API ====================

// Session-shared cache for the (unfiltered) ticket list. SupportPanel and
// NewTabLauncher both need it; without this they each fire their own /tickets
// request on mount (and again on every re-open). One cache + an in-flight
// promise collapses all of those into a single network call.
let _ticketsCache: import('../types').Ticket[] | null = null;
let _ticketsInflight: Promise<{ tickets: import('../types').Ticket[]; total: number }> | null = null;

export const ticketsApi = {
  async list(params?: { status?: string }): Promise<{ tickets: import('../types').Ticket[]; total: number }> {
    const qs = new URLSearchParams();
    if (params?.status) qs.set('status', params.status);
    return apiFetch(`/tickets?${qs}`);
  },

  /** Cached, deduped full list. Returns the cache instantly when warm; while a
   *  fetch is in flight, concurrent callers share the same promise. Pass
   *  `force: true` after a mutation to bypass the cache. */
  async listCached(force = false): Promise<{ tickets: import('../types').Ticket[]; total: number }> {
    if (!force && _ticketsCache) {
      return { tickets: _ticketsCache, total: _ticketsCache.length };
    }
    if (force) _ticketsInflight = null;
    if (!_ticketsInflight) {
      _ticketsInflight = this.list()
        .then((r) => { _ticketsCache = r.tickets; _ticketsInflight = null; return r; })
        .catch((e) => { _ticketsInflight = null; throw e; });
    }
    return _ticketsInflight;
  },

  /** Current cached list, or null if never fetched this session. */
  getCachedTickets(): import('../types').Ticket[] | null {
    return _ticketsCache;
  },

  /** Replace the cached list (e.g. after a local mutation) without refetching. */
  setCachedTickets(tickets: import('../types').Ticket[]): void {
    _ticketsCache = tickets;
  },

  /** Drop the cache so the next listCached() refetches. */
  invalidateCache(): void {
    _ticketsCache = null;
    _ticketsInflight = null;
  },

  async get(id: string): Promise<{ ticket: import('../types').Ticket; responses: import('../types').TicketResponse[]; attachments?: import('../types').TicketFile[] }> {
    return apiFetch(`/tickets/${id}`);
  },

  /** One attachment's bytes (RB-08). An <img src> can't carry the bearer
   *  token, so callers turn this Blob into an object URL. */
  async attachmentBlob(ticketId: string, attachmentId: string, isRetry = false): Promise<Blob> {
    const config = getConfig();
    if (!config?.apiUrl) throw new ApiError('API URL not configured', 500);
    const res = await fetch(
      `${config.apiUrl}/tickets/${encodeURIComponent(ticketId)}/attachments/${encodeURIComponent(attachmentId)}`,
      { headers: { 'X-Site-ID': config.siteId || '', 'Authorization': `Bearer ${config.token || ''}` } },
    );
    if (res.status === 401 && !isRetry && (await refreshConnectionToken())) {
      return this.attachmentBlob(ticketId, attachmentId, true);
    }
    if (!res.ok) throw new ApiError('Could not load the attachment', res.status);
    return res.blob();
  },

  async create(data: {
    type?: string;
    title: string;
    description?: string;
    severity?: string;
    diagnostics?: Record<string, unknown>;
    recording?: string;
  }): Promise<{ success: boolean; ticket: import('../types').Ticket }> {
    return apiFetch('/tickets', {
      method: 'POST',
      body: JSON.stringify(data),
    });
  },

  async addResponse(
    ticketId: string,
    content: string,
    attachments?: import('../types').TicketAttachmentUpload[],
  ): Promise<{ response: import('../types').TicketResponse; attachments?: import('../types').TicketFile[] }> {
    return apiFetch(`/tickets/${ticketId}/responses`, {
      method: 'POST',
      body: JSON.stringify(attachments?.length ? { content, attachments } : { content }),
      // Base64 files take longer than a text reply to cross the wire.
      ...(attachments?.length ? { timeout: 120_000 } : {}),
    });
  },

  async getUnreadCount(): Promise<{ count: number }> {
    return apiFetch('/tickets/unread-count');
  },

  async markRead(ticketId: string): Promise<{ success: boolean }> {
    return apiFetch(`/tickets/${ticketId}/read`, {
      method: 'PATCH',
    });
  },
};

export default {
  conversations: conversationsApi,
  files: fileApi,
  workspace: workspaceApi,
  credits: creditsApi,
  connectors: connectorApi,
  agents: agentsApi,
  mcp: mcpApi,
  plans: plansApi,
  scrapedPages: scrapedPagesApi,
  snippets: snippetsApi,
  tickets: ticketsApi,
};
