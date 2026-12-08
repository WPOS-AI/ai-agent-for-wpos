import * as React from 'react';
import { portalRoot } from '../../utils/direction';
import * as ReactDOM from 'react-dom';
import { X } from 'lucide-react';
import {
  composioApi,
  type ComposioAuthScheme,
  type ComposioToolkit,
} from '../../services/composioApi';
import { t } from '../../i18n';
import { useT } from '../../i18n/react';

/**
 * Modal that collects BYO credentials for a Composio toolkit that doesn't
 * have a managed OAuth config. Two-column layout:
 *
 *   ┌─ Credentials form ──┬─ Setup guide ──────────┐
 *   │ • Scope picker      │ numbered steps for     │
 *   │ • Label (optional)  │   this toolkit+scheme  │
 *   │ • Scheme-specific   │                        │
 *   │   fields            │ (setupSteps)           │
 *   └─────────────────────┴────────────────────────┘
 *
 * Phase B (this file) supports: API_KEY, BEARER_TOKEN, NO_AUTH.
 * Phase C adds BASIC_AUTH; Phase D adds OAUTH2; Phase E adds
 * GOOGLE_SERVICE_ACCOUNT. The form-renderer is shape-driven so adding
 * new schemes is dropping a case below + updating SUPPORTED_HERE.
 *
 * S2S_OAUTH2 added for PayPal — its only published scheme (no managed
 * auth, no other BYO option). Server-to-server client-credentials, not
 * the redirect-based user OAuth2 flow, so no `scopes` field like OAUTH2
 * has. Field shape confirmed against Composio's /toolkits/paypal
 * auth_config_details: client_id + client_secret required, region
 * ("live"/"sandbox", default "live") optional.
 */

const SUPPORTED_HERE: ComposioAuthScheme[] = [
  'API_KEY',
  'BEARER_TOKEN',
  'BASIC_AUTH',
  'NO_AUTH',
  'OAUTH2',
  'S2S_OAUTH2',
  'GOOGLE_SERVICE_ACCOUNT',
];

interface ComposioSetupModalProps {
  toolkit: ComposioToolkit;
  /** Default scope shown selected. Plugin passes 'site'; user-app 'account'. */
  defaultScope?: 'site' | 'account';
  /** Id of the credential this site already has for the toolkit. Set it and the
   *  modal PATCHes that config instead of POSTing a second one — creating a
   *  duplicate for the same (scope, toolkit) is a 409, so without this the
   *  connect flow could only ever show this form once per connector. */
  existingConfigId?: number;
  onClose: () => void;
  /** Called after a successful create. Caller refreshes its lists + can
   *  trigger the OAuth-style /connect flow next. */
  onCreated: (result: { id: number; toolkitSlug: string }) => void;
}

export function ComposioSetupModal({ toolkit, defaultScope = 'site', existingConfigId, onClose, onCreated }: ComposioSetupModalProps) {
  const { t } = useT();
  // Pick the first scheme that we both support AND the toolkit advertises.
  // If supported_schemes is missing (older backend), fall back to API_KEY —
  // user can still try, backend's POST will return scheme_mismatch if wrong.
  const supportedFromBackend = (toolkit.supported_schemes || []) as ComposioAuthScheme[];
  const candidates = supportedFromBackend.filter((s) => SUPPORTED_HERE.includes(s));
  const initialScheme: ComposioAuthScheme = candidates[0]
    || (SUPPORTED_HERE.includes(supportedFromBackend[0]) ? supportedFromBackend[0] : 'API_KEY');

  const [scheme, setScheme] = React.useState<ComposioAuthScheme>(initialScheme);
  const [scope, setScope] = React.useState<'site' | 'account'>(defaultScope);
  const [label, setLabel] = React.useState('');
  const [credentials, setCredentials] = React.useState<Record<string, string>>({});
  const [submitting, setSubmitting] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);
  const docsUrl = `https://docs.composio.dev/toolkits/${encodeURIComponent(toolkit.slug)}`;

  function setCred(key: string, val: string) {
    setCredentials((prev) => ({ ...prev, [key]: val }));
  }

  function validateLocal(): string | null {
    if (scheme === 'API_KEY' && !credentials.api_key?.trim()) return t('modals.composio.errors.apiKeyRequired');
    if (scheme === 'BEARER_TOKEN' && !credentials.token?.trim()) return t('modals.composio.errors.tokenRequired');
    if (scheme === 'BASIC_AUTH') {
      if (!credentials.username?.trim()) return t('modals.composio.errors.usernameRequired');
      if (!credentials.password?.trim()) return t('modals.composio.errors.passwordRequired');
    }
    if (scheme === 'OAUTH2' || scheme === 'S2S_OAUTH2') {
      if (!credentials.client_id?.trim()) return t('modals.composio.errors.clientIdRequired');
      if (!credentials.client_secret?.trim()) return t('modals.composio.errors.clientSecretRequired');
    }
    if (scheme === 'GOOGLE_SERVICE_ACCOUNT') {
      const json = credentials.service_account_json?.trim();
      if (!json) return t('modals.composio.errors.uploadServiceAccount');
      try {
        const parsed = JSON.parse(json);
        if (!parsed.client_email || !parsed.private_key) {
          return t('modals.composio.errors.serviceAccountMissingFields');
        }
      } catch {
        return t('modals.composio.errors.serviceAccountInvalidJson');
      }
    }
    return null;
  }

  // Parse + validate uploaded service-account JSON on the client. Stores
  // the raw JSON in credentials.service_account_json — backend re-validates
  // the same shape before forwarding to Composio. _service_account_email
  // is shown as a confirmation pill (prefixed _ so we strip it before POST).
  function handleServiceAccountUpload(file: File) {
    setError(null);
    const reader = new FileReader();
    reader.onerror = () => setError(t('modals.composio.errors.readFile'));
    reader.onload = () => {
      const text = String(reader.result || '');
      try {
        const parsed = JSON.parse(text);
        if (!parsed.client_email || !parsed.private_key) {
          setError(t('modals.composio.errors.notServiceAccount'));
          return;
        }
        setCredentials((prev) => ({
          ...prev,
          service_account_json: text,
          _service_account_email: String(parsed.client_email),
        }));
      } catch {
        setError(t('modals.composio.errors.fileInvalidJson'));
      }
    };
    reader.readAsText(file);
  }

  async function handleSubmit() {
    const localErr = validateLocal();
    if (localErr) { setError(localErr); return; }
    setSubmitting(true);
    setError(null);
    try {
      // Strip underscored UI-only fields (e.g. _service_account_email) — only
      // the actual credential keys go to the backend.
      const cleanCreds: Record<string, string> = {};
      for (const [k, v] of Object.entries(credentials)) {
        if (!k.startsWith('_')) cleanCreds[k] = v;
      }
      // S2S_OAUTH2 (PayPal): `region` templates the token-endpoint hostname
      // on Composio's side (api-m.<region>.paypal.com). It's optional in
      // their schema, but omitting it entirely — the default if the user
      // never touches the Environment dropdown — leaves the template
      // unfilled and Composio rejects the auth_config with "Token endpoint
      // hostname templates must preserve a fixed domain suffix". Always
      // send an explicit value.
      if (scheme === 'S2S_OAUTH2' && !cleanCreds.region) {
        cleanCreds.region = 'live';
      }
      // Re-entering the key for a connector this site already set up: update
      // the stored credential in place. The backend flips derived connections
      // INACTIVE on a credential change, and the caller re-fires /connect right
      // after, so the connector comes back on the new key.
      if (existingConfigId) {
        await composioApi.updateAuthConfig(existingConfigId, {
          credentials: scheme === 'NO_AUTH' ? {} : cleanCreds,
          label: label.trim() || undefined,
        });
        onCreated({ id: existingConfigId, toolkitSlug: toolkit.slug });
        return;
      }
      const result = await composioApi.createAuthConfig({
        scope,
        toolkitSlug: toolkit.slug,
        authScheme: scheme,
        credentials: scheme === 'NO_AUTH' ? {} : cleanCreds,
        label: label.trim() || undefined,
      });
      // NO_AUTH toolkits need no setup — the backend creates no auth config
      // and returns { noSetupRequired }. There's nothing to connect; just
      // close. (Re-firing connect here would 404 in a loop.)
      if ('noSetupRequired' in result) {
        onClose();
        return;
      }
      onCreated({ id: result.id, toolkitSlug: toolkit.slug });
    } catch (err: any) {
      setError(err?.message || t('modals.composio.errors.saveFailed'));
    } finally {
      setSubmitting(false);
    }
  }

  // Close on Escape.
  React.useEffect(() => {
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') onClose(); };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [onClose]);

  const modal = (
    <div
      className="ewb-composio-modal ph-no-capture fixed inset-0 z-[10000] flex items-center justify-center"
      style={{ background: 'rgba(5, 5, 5, 0.74)' }}
      onClick={onClose}
    >
      <div
        className="relative bg-[var(--bg-elevated)] border border-[var(--border-input)] rounded-[12px]"
        style={{ width: 900, maxWidth: '95vw', maxHeight: '90vh', overflow: 'hidden' }}
        onClick={(e) => e.stopPropagation()}
      >
        {/* Header */}
        <div className="flex items-start justify-between px-[30px] pt-[24px] pb-[16px] border-b border-[var(--border-input)]">
          <div className="flex items-center gap-[14px]">
            {toolkit.logo_url && (
              <img src={toolkit.logo_url} alt="" className="w-[36px] h-[36px] rounded-[6px]" />
            )}
            <div>
              <h2 className="text-[18px] font-semibold text-[var(--text-primary)] leading-tight">
                {t('modals.composio.title', { name: toolkit.name })}
              </h2>
              <p className="text-[13px] text-[var(--text-dim)] mt-[2px]">
                {t('modals.composio.subtitle')}
              </p>
            </div>
          </div>
          <button
            onClick={onClose}
            className="text-[var(--text-dim)] hover:text-[var(--text-primary)] transition-colors p-[4px]"
            aria-label={t('common.close')}
          >
            <X size={20} />
          </button>
        </div>

        {/* Body — 2 columns */}
        <div className="flex" style={{ height: 480 }}>
          {/* Left: form */}
          <div className="flex-1 px-[30px] py-[24px] overflow-y-auto" style={{ width: 440 }}>
            {/* Scope picker */}
            <Field label={t('modals.composio.availableOn')}>
              <ScopeRadio
                value={scope}
                onChange={setScope}
                siteLabel={t('modals.composio.scopeSite')}
                accountLabel={t('modals.composio.scopeAccount')}
              />
            </Field>

            {/* Scheme picker — only shown if toolkit accepts multiple */}
            {candidates.length > 1 && (
              <Field label={t('modals.composio.authMethod')}>
                <select
                  value={scheme}
                  onChange={(e) => { setScheme(e.target.value as ComposioAuthScheme); setCredentials({}); }}
                  className="w-full bg-[var(--bg-panel)] border border-[var(--border-input)] rounded-[8px] px-[12px] py-[10px] text-[14px] text-[var(--text-primary)]"
                >
                  {candidates.map((s) => (
                    <option key={s} value={s}>{schemeDisplayName(s)}</option>
                  ))}
                </select>
              </Field>
            )}

            {/* Label */}
            <Field label={t('modals.composio.labelField')} hint={t('modals.composio.labelHint')}>
              <input
                type="text"
                value={label}
                onChange={(e) => setLabel(e.target.value)}
                placeholder={scope === 'site' ? t('modals.composio.labelPlaceholderSite', { name: toolkit.name }) : t('modals.composio.labelPlaceholderAccount', { name: toolkit.name })}
                className="w-full bg-[var(--bg-panel)] border border-[var(--border-input)] rounded-[8px] px-[12px] py-[10px] text-[14px] text-[var(--text-primary)] placeholder:text-[var(--text-dim)]"
              />
            </Field>

            {/* Scheme-specific fields */}
            {scheme === 'API_KEY' && (
              <Field label={t('modals.composio.apiKey')} required>
                <input
                  type="password"
                  autoComplete="off"
                  value={credentials.api_key || ''}
                  onChange={(e) => setCred('api_key', e.target.value)}
                  placeholder={t('modals.composio.apiKeyPlaceholder', { name: toolkit.name })}
                  className="w-full bg-[var(--bg-panel)] border border-[var(--border-input)] rounded-[8px] px-[12px] py-[10px] text-[14px] text-[var(--text-primary)] placeholder:text-[var(--text-dim)] font-mono"
                />
              </Field>
            )}

            {scheme === 'BEARER_TOKEN' && (
              <Field label={t('modals.composio.bearerToken')} required>
                <input
                  type="password"
                  autoComplete="off"
                  value={credentials.token || ''}
                  onChange={(e) => setCred('token', e.target.value)}
                  placeholder={t('modals.composio.tokenPlaceholder')}
                  className="w-full bg-[var(--bg-panel)] border border-[var(--border-input)] rounded-[8px] px-[12px] py-[10px] text-[14px] text-[var(--text-primary)] placeholder:text-[var(--text-dim)] font-mono"
                />
              </Field>
            )}

            {scheme === 'BASIC_AUTH' && (
              <>
                <Field label={t('modals.composio.username')} required>
                  <input
                    type="text"
                    autoComplete="off"
                    value={credentials.username || ''}
                    onChange={(e) => setCred('username', e.target.value)}
                    placeholder={t('modals.composio.username')}
                    className="w-full bg-[var(--bg-panel)] border border-[var(--border-input)] rounded-[8px] px-[12px] py-[10px] text-[14px] text-[var(--text-primary)] placeholder:text-[var(--text-dim)] font-mono"
                  />
                </Field>
                <Field label={t('modals.composio.password')} required>
                  <input
                    type="password"
                    autoComplete="off"
                    value={credentials.password || ''}
                    onChange={(e) => setCred('password', e.target.value)}
                    placeholder={t('modals.composio.password')}
                    className="w-full bg-[var(--bg-panel)] border border-[var(--border-input)] rounded-[8px] px-[12px] py-[10px] text-[14px] text-[var(--text-primary)] placeholder:text-[var(--text-dim)] font-mono"
                  />
                </Field>
              </>
            )}

            {scheme === 'S2S_OAUTH2' && (
              <>
                <div className="text-[13px] text-[var(--text-dim)] bg-[var(--bg-panel)] border border-[var(--border-input)] rounded-[8px] p-[12px] mb-[16px]">
                  <strong className="text-[var(--text-primary)] block mb-1">{t('modals.composio.s2s.title')}</strong>
                  {t('modals.composio.s2s.body', { name: toolkit.name })}
                </div>
                <Field label={t('modals.composio.clientId')} required>
                  <input
                    type="text"
                    autoComplete="off"
                    value={credentials.client_id || ''}
                    onChange={(e) => setCred('client_id', e.target.value)}
                    placeholder={t('modals.composio.pasteClientId')}
                    className="w-full bg-[var(--bg-panel)] border border-[var(--border-input)] rounded-[8px] px-[12px] py-[10px] text-[14px] text-[var(--text-primary)] placeholder:text-[var(--text-dim)] font-mono"
                  />
                </Field>
                <Field label={t('modals.composio.clientSecret')} required>
                  <input
                    type="password"
                    autoComplete="off"
                    value={credentials.client_secret || ''}
                    onChange={(e) => setCred('client_secret', e.target.value)}
                    placeholder={t('modals.composio.pasteClientSecret')}
                    className="w-full bg-[var(--bg-panel)] border border-[var(--border-input)] rounded-[8px] px-[12px] py-[10px] text-[14px] text-[var(--text-primary)] placeholder:text-[var(--text-dim)] font-mono"
                  />
                </Field>
                <Field label={t('modals.composio.environment')} hint={t('modals.composio.environmentHint')}>
                  <select
                    value={credentials.region || 'live'}
                    onChange={(e) => setCred('region', e.target.value)}
                    className="w-full bg-[var(--bg-panel)] border border-[var(--border-input)] rounded-[8px] px-[12px] py-[10px] text-[14px] text-[var(--text-primary)]"
                  >
                    <option value="live">{t('modals.composio.live')}</option>
                    <option value="sandbox">{t('modals.composio.sandbox')}</option>
                  </select>
                </Field>
              </>
            )}

            {scheme === 'NO_AUTH' && (
              <div className="text-[13px] text-[var(--text-dim)] bg-[var(--bg-panel)] border border-[var(--border-input)] rounded-[8px] p-[12px] mb-[16px]">
                {t('modals.composio.noAuth')}
              </div>
            )}

            {scheme === 'GOOGLE_SERVICE_ACCOUNT' && (
              <Field
                label={t('modals.composio.serviceAccountJson')}
                required
                hint={t('modals.composio.serviceAccountHint')}
              >
                <input
                  type="file"
                  accept="application/json,.json"
                  onChange={(e) => {
                    const file = e.target.files?.[0];
                    if (file) handleServiceAccountUpload(file);
                  }}
                  className="w-full bg-[var(--bg-panel)] border border-[var(--border-input)] rounded-[8px] px-[12px] py-[10px] text-[13px] text-[var(--text-primary)] file:me-3 file:bg-[var(--border-input)] file:text-[var(--text-primary)] file:border-0 file:rounded-[6px] file:px-[12px] file:py-[6px] file:cursor-pointer hover:file:bg-[var(--border-input)]"
                />
                {credentials._service_account_email && (
                  <p className="text-[12px] text-[#6ec095] mt-[6px] font-mono break-all">
                    ✓ {credentials._service_account_email}
                  </p>
                )}
              </Field>
            )}

            {scheme === 'OAUTH2' && (
              <>
                <div className="text-[13px] text-[var(--text-dim)] bg-[var(--bg-panel)] border border-[var(--border-input)] rounded-[8px] p-[12px] mb-[16px]">
                  <strong className="text-[var(--text-primary)] block mb-1">{t('modals.composio.oauth.step1', { name: toolkit.name })}</strong>
                  {t('modals.composio.oauth.body')}
                </div>
                <Field label={t('modals.composio.oauthClientId')} required>
                  <input
                    type="text"
                    autoComplete="off"
                    value={credentials.client_id || ''}
                    onChange={(e) => setCred('client_id', e.target.value)}
                    placeholder={t('modals.composio.pasteClientId')}
                    className="w-full bg-[var(--bg-panel)] border border-[var(--border-input)] rounded-[8px] px-[12px] py-[10px] text-[14px] text-[var(--text-primary)] placeholder:text-[var(--text-dim)] font-mono"
                  />
                </Field>
                <Field label={t('modals.composio.oauthClientSecret')} required>
                  <input
                    type="password"
                    autoComplete="off"
                    value={credentials.client_secret || ''}
                    onChange={(e) => setCred('client_secret', e.target.value)}
                    placeholder={t('modals.composio.pasteClientSecret')}
                    className="w-full bg-[var(--bg-panel)] border border-[var(--border-input)] rounded-[8px] px-[12px] py-[10px] text-[14px] text-[var(--text-primary)] placeholder:text-[var(--text-dim)] font-mono"
                  />
                </Field>
                <Field
                  label={t('modals.composio.scopes')}
                  hint={t('modals.composio.scopesHint')}
                >
                  <input
                    type="text"
                    value={credentials.scopes || ''}
                    onChange={(e) => setCred('scopes', e.target.value)}
                    placeholder={t('modals.composio.scopesPlaceholder')}
                    className="w-full bg-[var(--bg-panel)] border border-[var(--border-input)] rounded-[8px] px-[12px] py-[10px] text-[14px] text-[var(--text-primary)] placeholder:text-[var(--text-dim)] font-mono"
                  />
                </Field>
              </>
            )}

            {error && (
              <div className="text-[13px] text-[var(--status-error-accent)] bg-[var(--status-error-bg)] border border-[var(--status-error-border)] rounded-[8px] p-[10px] mb-[12px]">
                {error}
              </div>
            )}

            {/* Submit */}
            <div className="flex items-center gap-[10px] mt-[20px]">
              <button
                onClick={handleSubmit}
                disabled={submitting}
                className="flex-1 bg-white text-black rounded-[8px] px-[16px] py-[10px] text-[14px] font-semibold hover:bg-[var(--text-body)] transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
              >
                {submitting ? t('common.saving') : t('modals.composio.saveAndConnect')}
              </button>
              <button
                onClick={onClose}
                disabled={submitting}
                className="bg-transparent text-[var(--text-primary)] rounded-[8px] px-[16px] py-[10px] text-[14px] font-medium border border-[var(--border-input)] hover:bg-[var(--bg-panel)] transition-colors disabled:opacity-50"
              >
                {t('common.cancel')}
              </button>
            </div>
          </div>

          {/* Right: setup guide */}
          <div className="w-px bg-[var(--border-input)]" />
          <div className="flex-1 bg-[var(--bg-base)] flex flex-col" style={{ width: 440 }}>
            <div className="flex items-center justify-between px-[20px] py-[10px] border-b border-[var(--border-input)]">
              <span className="text-[12px] text-[var(--text-dim)] uppercase tracking-wide">
                {t('modals.composio.setupGuide')}
              </span>
              {/* OAuth app registration needs Composio's redirect URL, which
                  only its docs publish; key-based schemes need nothing there. */}
              {(scheme === 'OAUTH2' || scheme === 'S2S_OAUTH2') && (
                <a
                  href={docsUrl}
                  target="_blank"
                  rel="noreferrer"
                  className="text-[12px] text-[var(--text-dim)] underline hover:text-[var(--text-primary)]"
                >
                  {t('modals.composio.redirectUrl')}
                </a>
              )}
            </div>
            <div className="flex-1 overflow-y-auto p-[20px]">
              <ol className="list-decimal ps-[18px] flex flex-col gap-[10px] text-[13px] leading-[19px] text-[var(--text-body)]">
                {setupSteps(toolkit, scheme).map((step) => <li key={step}>{step}</li>)}
              </ol>
            </div>
          </div>
        </div>
      </div>
    </div>
  );

  // Render to body so we sit above WP admin chrome.
  return ReactDOM.createPortal(modal, portalRoot());
}

// ────────────────────────────────────────────────────────────────
// Sub-components
// ────────────────────────────────────────────────────────────────

function Field({
  label, required, hint, children,
}: { label: string; required?: boolean; hint?: string; children: React.ReactNode }) {
  return (
    <div className="mb-[16px]">
      <label className="block text-[13px] font-medium text-[var(--text-primary)] mb-[6px]">
        {label}
        {required && <span className="text-[var(--accent-red)] ms-[2px]">*</span>}
      </label>
      {children}
      {hint && <p className="text-[12px] text-[var(--text-dim)] mt-[4px]">{hint}</p>}
    </div>
  );
}

function ScopeRadio({
  value, onChange, siteLabel, accountLabel,
}: {
  value: 'site' | 'account';
  onChange: (v: 'site' | 'account') => void;
  siteLabel: string;
  accountLabel: string;
}) {
  return (
    <div className="flex flex-col gap-[6px]">
      <RadioOption checked={value === 'site'} onClick={() => onChange('site')} label={siteLabel} />
      <RadioOption checked={value === 'account'} onClick={() => onChange('account')} label={accountLabel} />
    </div>
  );
}

function RadioOption({
  checked, onClick, label,
}: { checked: boolean; onClick: () => void; label: string }) {
  // Deliberately a <div role="radio">, not a <button> — WP admin injects
  // `#wpos-chat-root button { background-color: transparent !important }`
  // (ReactChatPage.php), which strips this row's bg-[var(--bg-panel)] and makes it
  // render as a bare native-looking control instead of the designed pill row.
  // A non-button element sidesteps that reset entirely.
  return (
    <div
      role="radio"
      aria-checked={checked}
      tabIndex={0}
      onClick={onClick}
      onKeyDown={(e) => {
        if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); onClick(); }
      }}
      className={`flex items-center gap-[10px] text-start px-[12px] py-[10px] rounded-[8px] border transition-colors cursor-pointer ${
        checked
          ? 'bg-[var(--bg-panel)] border-[var(--text-primary)]'
          : 'bg-[var(--bg-panel)] border-[var(--border-input)] hover:border-[var(--border-input)]'
      }`}
    >
      <span
        className={`w-[16px] h-[16px] rounded-full border-2 flex items-center justify-center shrink-0 ${
          checked ? 'border-[var(--text-primary)]' : 'border-[var(--border-input)]'
        }`}
      >
        {checked && <span className="w-[7px] h-[7px] rounded-full bg-white" />}
      </span>
      <span className="text-[14px] text-[var(--text-primary)]">{label}</span>
    </div>
  );
}

function schemeDisplayName(s: ComposioAuthScheme): string {
  switch (s) {
    case 'API_KEY': return t('modals.composio.scheme.apiKey');
    case 'BEARER_TOKEN': return t('modals.composio.scheme.bearerToken');
    case 'BASIC_AUTH': return t('modals.composio.scheme.basicAuth');
    case 'OAUTH2': return t('modals.composio.scheme.oauth2');
    case 'S2S_OAUTH2': return t('modals.composio.scheme.s2s');
    case 'NO_AUTH': return t('modals.composio.scheme.noAuth');
    case 'GOOGLE_SERVICE_ACCOUNT': return t('modals.composio.scheme.googleServiceAccount');
    default: return s;
  }
}

/* Where a toolkit's own key lives, for the ones the guide can name exactly.
   Anything not listed gets the generic steps — still the user's next move,
   not Composio's developer docs (QA ISS-1604). Values are i18n keys. */
const KEY_LOCATIONS: Record<string, string> = {
  jotform: 'modals.composio.steps.jotformKey',
};

/** The setup guide's steps for this toolkit and auth scheme. Exported for tests. */
export function setupSteps(toolkit: Pick<ComposioToolkit, 'slug' | 'name'>, scheme: ComposioAuthScheme): string[] {
  const name = toolkit.name;
  switch (scheme) {
    case 'API_KEY':
    case 'BEARER_TOKEN': {
      const isKey = scheme === 'API_KEY';
      const location = KEY_LOCATIONS[toolkit.slug.toLowerCase()];
      return [
        t('modals.composio.steps.signIn', { name }),
        location ? t(location) : t(isKey ? 'modals.composio.steps.createApiKey' : 'modals.composio.steps.createToken', { name }),
        t(isKey ? 'modals.composio.steps.pasteApiKey' : 'modals.composio.steps.pasteToken'),
        t('modals.composio.steps.chooseScope'),
      ];
    }
    case 'BASIC_AUTH':
      return [
        t('modals.composio.steps.basicCredentials', { name }),
        t('modals.composio.steps.basicEnter'),
      ];
    case 'OAUTH2':
    case 'S2S_OAUTH2':
      return [
        t('modals.composio.steps.oauthCreateApp', { name }),
        t('modals.composio.steps.oauthRedirect'),
        t('modals.composio.steps.oauthCopy'),
        t('modals.composio.steps.oauthApprove'),
      ];
    case 'GOOGLE_SERVICE_ACCOUNT':
      return [
        t('modals.composio.steps.googleCreate'),
        t('modals.composio.steps.googlePaste'),
      ];
    default:
      return [t('modals.composio.steps.noAuth', { name })];
  }
}
