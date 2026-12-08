/**
 * Typed client for /wpcursor/v1/settings/* routes.
 *
 * Phase 2 of the React settings sunset migration. All methods return
 * typed promises mirroring docs/settings-rest-contract.md. Reuses the
 * existing wpRestFetch helper (X-WP-Nonce, timeout, error mapping)
 * from services/api.ts.
 */

import { wpRestFetch } from './api';
import type {
  DeletableSecretKey,
  DeleteSecretResult,
  ElementorPagesResponse,
  HandoffEnableInput,
  HandoffPatchInput,
  HandoffState,
  IntegrationStatus,
  LogoutResponse,
  NativeWidgetsState,
  PreviewPageSummary,
  SecretKey,
  SetSecretResult,
  SettingsPatch,
  SettingsSnapshot,
  SystemInfo,
  UsagePeriod,
  UsageResponse,
  ValidatableKey,
  ValidateResult,
  ValidateWooValue,
} from '../types/settings';

/** Top-level settings. `force` appends `?refresh=1`, which makes the plugin
 *  drop its account-level status caches (first-party / Google / Jotform) and
 *  re-probe the backend — so a connection made elsewhere (e.g. the dashboard)
 *  is reflected immediately instead of waiting out the 60s server transient. */
async function getSettings(force = false): Promise<SettingsSnapshot> {
  return wpRestFetch<SettingsSnapshot>(force ? '/settings?refresh=1' : '/settings');
}

/* ── Session-scoped snapshot cache ──────────────────────────────────
 * Lets the Connectors panel paint instantly from memory and revalidate
 * in the background, the same SWR pattern composioApi uses. `useSettings`
 * keeps its own state (not touched here) — these helpers are for callers
 * that only need a one-shot read (e.g. ConnectorsContent reading
 * `snap.woo.key_configured`). Mutations through `setSecret`/`update`
 * etc. dispatch `wpos:settings-updated`, which the consumers below
 * can listen for to invalidate. */
let _snapshotCache: SettingsSnapshot | null = null;
let _snapshotPromise: Promise<SettingsSnapshot> | null = null;

export function getCachedSettingsSnapshot(): SettingsSnapshot | null {
  return _snapshotCache;
}

export async function refreshSettingsSnapshot(force = false): Promise<SettingsSnapshot> {
  if (!_snapshotPromise) {
    _snapshotPromise = getSettings(force).then(
      (v) => {
        _snapshotCache = v; _snapshotPromise = null;
        // Passive signal (NOT `settings-updated`, whose listeners refetch) so a reader
        // that mounted before the first load can pick the snapshot up.
        if (typeof window !== 'undefined') window.dispatchEvent(new Event('wpos:settings-snapshot-loaded'));
        return v;
      },
      (err) => { _snapshotPromise = null; throw err; },
    );
  }
  return _snapshotPromise;
}

export function invalidateSettingsSnapshot(): void {
  _snapshotCache = null;
  // S9 fix: also drop the in-flight promise. Otherwise an invalidate during
  // a pending fetch lets that fetch repopulate _snapshotCache with the stale
  // pre-invalidation result; nulling it forces the next read to refetch.
  _snapshotPromise = null;
}

export function preloadSettingsSnapshot(): void {
  if (_snapshotCache || _snapshotPromise) return;
  void refreshSettingsSnapshot().catch(() => { /* silent */ });
}

async function updateSettings(patch: SettingsPatch): Promise<SettingsSnapshot> {
  return wpRestFetch<SettingsSnapshot>('/settings', {
    method: 'PATCH',
    body: JSON.stringify(patch),
  });
}

/** Encrypted credentials */
async function setSecret(
  key: SecretKey,
  value: string,
  validate = false,
  /* Only the 'license' key reads this, and only when the pasted key is a
     migration key. A full clone drops every table on this install, so
     Migration\Guard refuses one onto a destination that already holds content
     unless it is told the replacement is wanted — and this path had no way to
     tell it, so the refusal arrived with nothing anywhere to answer it. Default
     false: the guard stays exactly as strict for every caller that does not
     deliberately opt in. */
  confirmReplace = false,
): Promise<SetSecretResult> {
  return wpRestFetch<SetSecretResult>(`/settings/secrets/${encodeURIComponent(key)}`, {
    method: 'PUT',
    body: JSON.stringify({ value, validate, confirm_replace: confirmReplace }),
  });
}

async function clearSecret(key: DeletableSecretKey): Promise<DeleteSecretResult> {
  return wpRestFetch<DeleteSecretResult>(`/settings/secrets/${encodeURIComponent(key)}`, {
    method: 'DELETE',
  });
}

async function validateSecret(
  key: ValidatableKey,
  value?: string | ValidateWooValue,
): Promise<ValidateResult> {
  const body = value !== undefined ? JSON.stringify({ value }) : JSON.stringify({});
  return wpRestFetch<ValidateResult>(`/settings/validate/${encodeURIComponent(key)}`, {
    method: 'POST',
    body,
  });
}

/** Handoff */
// Session cache so the Handoff tab loads /handoff ONCE — re-opening the tab (or
// the settings-updated revalidation event) reuses the cache instead of
// refetching every time. The mutations below return the fresh HandoffState, so
// they update the cache in place with no extra GET. `_handoffInflight` dedups
// concurrent first-loads (e.g. a double mount in the same tick).
let _handoffCache: HandoffState | null = null;
let _handoffInflight: Promise<HandoffState> | null = null;
const handoff = {
  async get(force = false): Promise<HandoffState> {
    if (!force && _handoffCache) return _handoffCache;
    if (!_handoffInflight) {
      _handoffInflight = wpRestFetch<HandoffState>('/handoff')
        .then((s) => { _handoffCache = s; _handoffInflight = null; return s; })
        .catch((e) => { _handoffInflight = null; throw e; });
    }
    return _handoffInflight;
  },
  async enable(input: HandoffEnableInput): Promise<HandoffState> {
    const s = await wpRestFetch<HandoffState>('/handoff/enable', {
      method: 'POST',
      body: JSON.stringify(input),
    });
    _handoffCache = s;
    return s;
  },
  /**
   * Lift the handover. The password is only needed from a locked caller — in
   * an unlock session the server takes the one already typed on the lock
   * screen as proof, so the UI can offer a plain button.
   */
  async disable(password?: string): Promise<HandoffState> {
    const s = await wpRestFetch<HandoffState>('/handoff/disable', {
      method: 'POST',
      body: JSON.stringify(password ? { password } : {}),
    });
    _handoffCache = s;
    return s;
  },
  /** Rotate the handoff password without lifting the handover. */
  async setPassword(password: string): Promise<HandoffState> {
    const s = await wpRestFetch<HandoffState>('/handoff/password', {
      method: 'POST',
      body: JSON.stringify({ password }),
    });
    _handoffCache = s;
    return s;
  },
  /**
   * End this admin's unlock session and return to the client-facing lock
   * screen. Handoff mode itself is untouched, so no password is needed.
   */
  async lock(): Promise<HandoffState> {
    const s = await wpRestFetch<HandoffState>('/handoff/lock', { method: 'POST' });
    _handoffCache = s;
    return s;
  },
  async update(input: HandoffPatchInput): Promise<HandoffState> {
    const s = await wpRestFetch<HandoffState>('/handoff', {
      method: 'PATCH',
      body: JSON.stringify(input),
    });
    _handoffCache = s;
    return s;
  },
};

/** Widget Builder (Elementor preview page) */
const widgetBuilder = {
  async getNativeWidgets(): Promise<NativeWidgetsState> {
    return wpRestFetch<NativeWidgetsState>('/widget-builder/native-widgets');
  },
  async setNativeWidgets(enabled: boolean): Promise<NativeWidgetsState> {
    return wpRestFetch<NativeWidgetsState>('/widget-builder/native-widgets', {
      method: 'PUT',
      body: JSON.stringify({ enabled }),
    });
  },
  async getPreviewPage(): Promise<PreviewPageSummary | null> {
    return wpRestFetch<PreviewPageSummary | null>('/widget-builder/preview-page');
  },
  async listElementorPages(): Promise<ElementorPagesResponse> {
    return wpRestFetch<ElementorPagesResponse>('/widget-builder/elementor-pages');
  },
  async setPreviewPage(id: number): Promise<PreviewPageSummary> {
    return wpRestFetch<PreviewPageSummary>('/widget-builder/preview-page', {
      method: 'PUT',
      body: JSON.stringify({ id }),
    });
  },
  async clearPreviewPage(): Promise<{ deleted: true }> {
    return wpRestFetch<{ deleted: true }>('/widget-builder/preview-page', {
      method: 'DELETE',
    });
  },
};

/** Status + system + usage + auth */
async function integrationStatus(): Promise<IntegrationStatus> {
  return wpRestFetch<IntegrationStatus>('/integration-status');
}

async function systemInfo(): Promise<SystemInfo> {
  return wpRestFetch<SystemInfo>('/system-info');
}

// In-flight dedup per period — collapses concurrent duplicate usage fetches
// (double mount/effect) into a single request.
const _usageInflight = new Map<UsagePeriod, Promise<UsageResponse>>();
async function usage(period: UsagePeriod = 'this_month'): Promise<UsageResponse> {
  const existing = _usageInflight.get(period);
  if (existing) return existing;
  const qs = `?period=${encodeURIComponent(period)}`;
  const p = wpRestFetch<UsageResponse>(`/usage${qs}`).finally(() => {
    _usageInflight.delete(period);
  });
  _usageInflight.set(period, p);
  return p;
}

async function logout(): Promise<LogoutResponse> {
  return wpRestFetch<LogoutResponse>('/auth/logout', { method: 'POST' });
}

/** The one-time auto site-scan's durable, site-level gate (kanban #353).
 *  Fire-and-forget from ChatContext — a dropped request just means the WP
 *  option isn't set yet, so the config read on the NEXT page load still
 *  says '0' and the scan is offered again rather than lost silently.
 *  `conversationId`, when passed, is also stored so the client can exclude
 *  the scan's own conversation from its "earlier work" history note by
 *  exact id instead of guessing from its title. */
const siteScan = {
  async mark(conversationId?: string): Promise<{ saved: true }> {
    return wpRestFetch<{ saved: true }>('/site-scan/mark', {
      method: 'POST',
      body: JSON.stringify(conversationId ? { conversationId } : {}),
    });
  },
};

/** Connector-level actions */
type WooConnectResult = {
  connected: true;
  validated: boolean;
  meta: {
    store_url?: string;
    store_name?: string;
    message?: string;
    /** Why `validated` is what it is. 'skipped' means the credential was
     *  saved but never probed (HTTP site — we won't put a fresh secret on
     *  the wire in plaintext), NOT that anything went wrong. Callers must
     *  branch on this rather than on `validated` alone, or a working
     *  connection on a local/staging site reads as a failure. */
    validation?: 'ok' | 'skipped' | 'failed';
  } | null;
};

type WooDisconnectResult = {
  disconnected: true;
  rows_removed: number;
  warning?: string;
};

const connectors = {
  woo: {
    async connect(): Promise<WooConnectResult> {
      return wpRestFetch<WooConnectResult>('/settings/connectors/woo/connect', {
        method: 'POST',
        body: JSON.stringify({}),
      });
    },
    async disconnect(): Promise<WooDisconnectResult> {
      return wpRestFetch<WooDisconnectResult>('/settings/connectors/woo/disconnect', {
        method: 'POST',
        body: JSON.stringify({}),
      });
    },
  },
};

export const settingsApi = {
  get: getSettings,
  update: updateSettings,
  setSecret,
  clearSecret,
  validate: validateSecret,
  handoff,
  widgetBuilder,
  integrationStatus,
  systemInfo,
  usage,
  logout,
  connectors,
  siteScan,
};

export default settingsApi;
