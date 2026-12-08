import * as React from 'react';
import { useFreePlanConnectorLock } from '../../hooks/useFreePlanConnectorLock';
import { portalRoot } from '../../utils/direction';
import * as ReactDOM from 'react-dom';
import { X } from 'lucide-react';
import { ConnectorRow, composioRowIcon, favicon } from '../SettingsPanel';
import {
  connectHostingProvider,
  startHostingOAuth,
  disconnectHostingProvider,
  hostingToolSummary,
  HOSTING_DOMAINS,
  type HostingProvider,
} from '../../services/hostingApi';
import { getCachedHostingProviders, refreshHostingProviders } from '../../services/hostingCache';
import { t as translate } from '../../i18n';
import { useT } from '../../i18n/react';

import { HOSTING_OAUTH_MESSAGE } from '../../constants/legacyProtocol';
/**
 * Hosting providers as rows in the Connectors tab — the Hosting category.
 *
 * The connection is the WORKSPACE's, held on the backend: connecting Kinsta
 * here is the same act as connecting it in the WPOS dashboard, and either side
 * shows the other's. Rows are the tab's own ConnectorRow, and the key dialog
 * is ComposioSetupModal's frame, so the list reads as one list.
 *
 * Gated by the member's hosting grants (useMemberPermissions → canViewHosting
 * etc., enforced again by Chat/Security.php on every route).
 */

// Shipped brand favicons (SettingsPanel `favicon`); never google.com/s2/favicons.
function providerIcon(p: HostingProvider): React.ReactElement {
  const domain = HOSTING_DOMAINS[p.id];
  return composioRowIcon(p.id, domain ? favicon(domain) : undefined);
}

/** One hosting provider, ready to sit in a connector list by its name. */
export interface HostingEntry {
  key: string;
  /** Sort key: the provider's label. */
  name: string;
  /** Connected (or expired: saved, only needs renewing) - sorts with the connected group. */
  connected: boolean;
  node: React.ReactElement;
}

/**
 * The hosting providers as list entries, so a surface can merge them into its
 * own order (connected first, then A→Z) instead of appending a block after it.
 * `modal` is the key dialog; render it once, anywhere.
 */
export function useHostingEntries({
  enabled = true,
  query,
  canConnect,
  canDisconnect,
  compact = false,
  onModalChange,
}: {
  enabled?: boolean;
  /** The surface's search text, lowercased and trimmed. */
  query: string;
  canConnect: boolean;
  canDisconnect: boolean;
  /** The composer strip's denser row, as its other connector rows use. */
  compact?: boolean;
  /** The key dialog is portalled over the app: the composer strip holds
   *  itself open while it is up, so typing a key doesn't dismiss it. */
  onModalChange?: (open: boolean) => void;
}): { entries: HostingEntry[]; error: string | null; modal: React.ReactNode } {
  const { t } = useT();
  const { locked, openUpgrade } = useFreePlanConnectorLock();
  // Seeded from the boot warm-up, so the rows are on screen on the first frame;
  // the load below only revalidates.
  const [providers, setProviders] = React.useState<HostingProvider[] | null>(() => getCachedHostingProviders());
  const [error, setError] = React.useState<string | null>(null);
  const [modal, setModal] = React.useState<HostingProvider | null>(null);
  const [busyId, setBusyId] = React.useState<string | null>(null);

  React.useEffect(() => { onModalChange?.(!!modal); }, [modal, onModalChange]);

  const load = React.useCallback(async () => {
    try {
      setProviders(await refreshHostingProviders());
      setError(null);
    } catch (err: any) {
      setError(err?.message || translate('settingsSections.hosting.loadError'));
      setProviders([]);
    }
  }, []);

  React.useEffect(() => { if (enabled) void load(); }, [enabled, load]);

  const disconnect = async (p: HostingProvider) => {
    if (!window.confirm(t('settingsSections.hosting.disconnectConfirm', { provider: p.label }))) return;
    setBusyId(p.id);
    try {
      await disconnectHostingProvider(p.id);
      await load();
    } catch (err: any) {
      setError(err?.message || t('settingsSections.hosting.disconnectError', { provider: p.label }));
    } finally {
      setBusyId(null);
    }
  };

  const entries: HostingEntry[] = (enabled ? providers || [] : [])
    .filter((p) => !query || p.label.toLowerCase().includes(query) || p.id.includes(query) || 'hosting'.includes(query))
    .map((p) => {
      const connected = p.connection?.status === 'connected';
      const expired = p.connection?.status === 'expired';
      const busy = busyId === p.id;
      const open = () => setModal(p);
      const key = `hosting-${p.id}`;

      let node: React.ReactElement;
      if (connected) {
        node = (
          <ConnectorRow
            key={key}
            compact={compact}
            icon={providerIcon(p)}
            name={p.connection?.label ? `${p.label} · ${p.connection.label}` : p.label}
            connected
            buttonLabel={busy ? t('settingsSections.hosting.disconnecting') : canDisconnect ? t('common.disconnect') : t('common.connected')}
            buttonDisabled={busy || !canDisconnect}
            buttonBusy={busy}
            onButtonClick={() => void disconnect(p)}
          />
        );
      } else if (expired) {
        node = (
          <ConnectorRow
            key={key}
            compact={compact}
            icon={providerIcon(p)}
            name={p.label}
            description={t('settingsSections.hosting.expired', { provider: p.label })}
            descriptionTone="warning"
            buttonLabel={t('settingsSections.hosting.reconnect')}
            buttonDisabled={!canConnect}
            onButtonClick={open}
          />
        );
      } else {
        node = (
          <ConnectorRow
            key={key}
            compact={compact}
            icon={providerIcon(p)}
            name={p.label}
            description={t('settingsSections.hosting.description', { summary: hostingToolSummary(p.tools) })}
            buttonLabel={locked ? t('connectors.upgradeToConnect') : t('common.connect')}
            buttonDisabled={locked ? false : !canConnect}
            onButtonClick={locked ? openUpgrade : open}
          />
        );
      }
      return { key, name: p.label, connected: connected || expired, node };
    });

  return {
    entries,
    error,
    modal: modal ? (
      <HostingSetupModal
        provider={modal}
        onClose={() => setModal(null)}
        onConnected={() => { setModal(null); void load(); }}
      />
    ) : null,
  };
}

/** Connected first, then A→Z: the order every connector list uses. */
export function byConnectedThenName(a: { connected: boolean; name: string }, b: { connected: boolean; name: string }) {
  return Number(b.connected) - Number(a.connected) || a.name.localeCompare(b.name, undefined, { sensitivity: 'base' });
}

/** The hosting providers on their own (the Hosting category): connected first, then A→Z. */
export function HostingConnectorRows(props: {
  query: string;
  canConnect: boolean;
  canDisconnect: boolean;
  compact?: boolean;
  onModalChange?: (open: boolean) => void;
}) {
  const { entries, error, modal } = useHostingEntries(props);
  return (
    <>
      {error && (
        <p style={{ fontFamily: 'var(--font-content)', fontSize: 13, color: 'var(--status-error-accent)', padding: '4px' }}>
          {error}
        </p>
      )}
      {[...entries].sort(byConnectedThenName).map((e) => e.node)}
      {modal}
    </>
  );
}

/** The connect dialog. Exported for its sign-in wait to be tested. */
export function HostingSetupModal({
  provider,
  onClose,
  onConnected,
}: {
  provider: HostingProvider;
  onClose: () => void;
  onConnected: () => void;
}) {
  const { t } = useT();
  const [values, setValues] = React.useState<Record<string, string>>({});
  const [submitting, setSubmitting] = React.useState(false);
  /* Waiting on the sign-in popup: the dialog can still be closed (that cancels the wait). */
  const [waiting, setWaiting] = React.useState(false);
  const cancelWait = React.useRef<(() => void) | null>(null);
  const blocking = submitting && !waiting;
  React.useEffect(() => () => { cancelWait.current?.(); }, []);
  const [error, setError] = React.useState<string | null>(null);

  React.useEffect(() => {
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape' && !blocking) onClose(); };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [onClose, blocking]);

  /* Popup sign-in: the backend's callback page posts the outcome back, and a closed
     popup is checked against the provider list (the message can be lost). */
  async function handleOAuth() {
    setSubmitting(true);
    setError(null);
    let popup: Window | null = null;
    try {
      popup = window.open('about:blank', 'wpos-hosting-oauth', 'width=600,height=720');
      if (!popup) throw new Error(t('settingsSections.hosting.modal.popupBlocked'));
      popup.location.href = await startHostingOAuth(provider.id);
      /* popup.closed is not trustworthy: once the provider's page severs the opener (COOP) it reads true
         straight away. So the provider list is what decides, polled until it shows a fresh connection. */
      const before = provider.connection?.lastVerifiedAt || provider.connection?.updatedAt || null;
      setWaiting(true);
      const outcome = await new Promise<{ ok: boolean; message?: string; cancelled?: boolean }>((resolve) => {
        let finished = false;
        const done = (r: { ok: boolean; message?: string; cancelled?: boolean }) => {
          if (finished) return;
          finished = true;
          window.removeEventListener('message', onMsg);
          window.clearInterval(timer);
          cancelWait.current = null;
          resolve(r);
        };
        cancelWait.current = () => done({ ok: false, cancelled: true });
        const onMsg = (e: MessageEvent) => {
          if (e.data?.type !== HOSTING_OAUTH_MESSAGE) return;
          /* Success is only believed from this site's own completion page; the backend's page speaks for failures. */
          if (e.data.ok && e.origin !== window.location.origin) return;
          done({ ok: !!e.data.ok, message: e.data.message });
        };
        window.addEventListener('message', onMsg);
        const deadline = Date.now() + 3 * 60 * 1000;
        const timer = window.setInterval(async () => {
          if (Date.now() > deadline) { done({ ok: false, message: t('settingsSections.hosting.modal.signInTimeout') }); return; }
          try {
            const fresh = (await refreshHostingProviders()).find((p) => p.id === provider.id);
            if (fresh?.connection?.status === 'connected' && (fresh.connection.lastVerifiedAt || fresh.connection.updatedAt) !== before) done({ ok: true });
          } catch (_) { /* keep waiting */ }
        }, 2000);
      });
      setWaiting(false);
      if (outcome.cancelled) { try { popup?.close(); } catch (_) { /* already closed */ } return; }
      try { popup?.close(); } catch (_) { /* already closed */ }
      if (!outcome.ok) throw new Error(outcome.message || t('settingsSections.hosting.connectError', { provider: provider.label }));
      onConnected();
    } catch (err: any) {
      setWaiting(false);
      try { popup?.close(); } catch (_) { /* already closed */ }
      setError(err?.message || t('settingsSections.hosting.connectError', { provider: provider.label }));
      setSubmitting(false);
    }
  }

  async function handleSubmit() {
    const missing = provider.fields.find((f) => !f.optional && !values[f.name]?.trim());
    if (missing) { setError(t('settingsSections.hosting.fieldRequired', { field: missing.label })); return; }
    setSubmitting(true);
    setError(null);
    try {
      await connectHostingProvider(provider.id, values);
      onConnected();
    } catch (err: any) {
      setError(err?.message || t('settingsSections.hosting.connectError', { provider: provider.label }));
      setSubmitting(false);
    }
  }

  const destructive = provider.tools.filter((tool) => tool.destructive).length;
  const reconnect = provider.connection?.status === 'expired';

  const modal = (
    <div
      className="ewb-composio-modal ph-no-capture fixed inset-0 z-[10000] flex items-center justify-center"
      style={{ background: 'rgba(5, 5, 5, 0.74)' }}
      onClick={() => !blocking && onClose()}
    >
      <div
        className="relative bg-[var(--bg-elevated)] border border-[var(--border-input)] rounded-[12px]"
        style={{ width: 520, maxWidth: '95vw', maxHeight: '90vh', overflow: 'auto' }}
        onClick={(e) => e.stopPropagation()}
      >
        <div className="flex items-start justify-between px-[30px] pt-[24px] pb-[16px] border-b border-[var(--border-input)]">
          <div className="flex items-center gap-[14px]">
            <span className="w-[36px] h-[36px] inline-flex items-center justify-center overflow-hidden rounded-[6px]">
              {providerIcon(provider)}
            </span>
            <div>
              <h2 className="text-[18px] font-semibold text-[var(--text-primary)] leading-tight">
                {reconnect ? t('settingsSections.hosting.modal.reconnectTitle', { provider: provider.label }) : t('settingsSections.hosting.modal.connectTitle', { provider: provider.label })}
              </h2>
              <p className="text-[13px] text-[var(--text-dim)] mt-[2px]">
                {t('settingsSections.hosting.modal.subtitle', { provider: provider.label })}
              </p>
            </div>
          </div>
          <button
            onClick={onClose}
            disabled={blocking}
            className="text-[var(--text-dim)] hover:text-[var(--text-primary)] transition-colors p-[4px]"
            aria-label={t('common.close')}
          >
            <X size={20} />
          </button>
        </div>

        <form
          className="px-[30px] py-[24px]"
          onSubmit={(e) => { e.preventDefault(); void handleSubmit(); }}
        >
          {provider.oauth && (
            <>
              <button
                type="button"
                onClick={() => void handleOAuth()}
                disabled={submitting}
                className="w-full bg-white text-black rounded-[8px] px-[16px] py-[10px] text-[14px] font-semibold hover:bg-[var(--text-body)] transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
              >
                {waiting ? t('settingsSections.hosting.modal.oauthWaiting') : t('settingsSections.hosting.modal.oauth', { provider: provider.label })}
              </button>
              <p className="text-center text-[12px] text-[var(--text-dim)] my-[12px]">
                {t('settingsSections.hosting.modal.oauthOr')}
              </p>
            </>
          )}
          {provider.fields.map((f, i) => (
            <div key={f.name} className="mb-[16px]">
              <label className="block text-[13px] font-medium text-[var(--text-primary)] mb-[6px]">
                {f.label}{f.optional
                  ? <span className="text-[var(--text-dim)] font-normal text-[12px] ms-[6px]">{t('settingsSections.hosting.modal.optional')}</span>
                  : <span className="text-[var(--accent-red)] ms-[2px]">*</span>}
              </label>
              <input
                type={f.secret ? 'password' : 'text'}
                autoComplete="off"
                autoFocus={i === 0}
                spellCheck={false}
                data-1p-ignore
                data-lpignore="true"
                value={values[f.name] || ''}
                onChange={(e) => setValues((v) => ({ ...v, [f.name]: e.target.value }))}
                placeholder={f.label}
                className="w-full bg-[var(--bg-panel)] border border-[var(--border-input)] rounded-[8px] px-[12px] py-[10px] text-[14px] text-[var(--text-primary)] placeholder:text-[var(--text-dim)] font-mono"
              />
              {f.help && <p className="text-[12px] text-[var(--text-dim)] mt-[4px]">{f.help}</p>}
            </div>
          ))}

          {destructive > 0 && (
            <p className="text-[12px] text-[var(--text-dim)] mb-[12px]">
              {t('settingsSections.hosting.modal.destructive', { count: destructive, provider: provider.label })}
            </p>
          )}

          {error && (
            <div className="text-[13px] text-[var(--status-error-accent)] bg-[var(--status-error-bg)] border border-[var(--status-error-border)] rounded-[8px] p-[10px] mb-[12px]">
              {error}
            </div>
          )}

          <div className="flex items-center gap-[10px] mt-[20px]">
            <button
              type="submit"
              disabled={submitting}
              className="flex-1 bg-white text-black rounded-[8px] px-[16px] py-[10px] text-[14px] font-semibold hover:bg-[var(--text-body)] transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
            >
              {submitting ? t('settingsSections.hosting.modal.checking') : t('settingsSections.hosting.modal.submit')}
            </button>
            <button
              type="button"
              onClick={onClose}
              disabled={blocking}
              className="bg-transparent text-[var(--text-primary)] rounded-[8px] px-[16px] py-[10px] text-[14px] font-medium border border-[var(--border-input)] hover:bg-[var(--bg-panel)] transition-colors disabled:opacity-50"
            >
              {t('common.cancel')}
            </button>
          </div>
          <a
            href={provider.docsUrl}
            target="_blank"
            rel="noreferrer"
            className="inline-block mt-[14px] text-[12px] text-[var(--text-dim)] underline hover:text-[var(--text-primary)]"
          >
            {t('settingsSections.hosting.modal.docsLink')}
          </a>
        </form>
      </div>
    </div>
  );

  return ReactDOM.createPortal(modal, portalRoot());
}
