/* ── AI Agents Tab Content ───────────────────────────────────────
   Connect the owner's own AI agents (Claude Code, Cursor, Claude
   Desktop, anything speaking MCP over Streamable HTTP) to this site.

   The tab is three things: the endpoint and its master switch, the
   token list, and a mint form whose result is shown ONCE with
   ready-to-paste client configs. Tokens are stored hashed, so the
   plaintext exists only in that one response — the UI says so. */

import * as React from 'react';
import { Copy, Check, Trash2, KeyRound, Bot } from 'lucide-react';
import {
  mcpAccessApi,
  type McpAccessSnapshot,
  type McpScope,
  type McpTokenCreated,
  type McpTokenRow,
} from '../../services/mcpAccessApi';
import { copyToClipboard } from '../../utils/clipboard';
import { cn } from '../../utils/cn';
import { t as translate } from '../../i18n';
import { useT } from '../../i18n/react';
import {
  SettingsCard,
  SettingsRowTitle,
  SettingsSegmented,
  SettingsStatusBadge,
  SettingsInputBox,
} from './primitives';

const SCOPE_OPTIONS = [
  { id: 'read', labelKey: 'settingsSections.agents.scope.read' },
  { id: 'write', labelKey: 'settingsSections.agents.scope.write' },
  { id: 'admin', labelKey: 'settingsSections.agents.scope.admin' },
] as const;

const SCOPE_HELP: Record<McpScope, string> = {
  read: 'settingsSections.agents.scopeHelp.read',
  write: 'settingsSections.agents.scopeHelp.write',
  admin: 'settingsSections.agents.scopeHelp.admin',
};

const text13: React.CSSProperties = {
  fontFamily: 'var(--font-content)',
  fontSize: 13,
  lineHeight: '16px',
  color: 'var(--G1-DM)',
};

const mono: React.CSSProperties = {
  fontFamily: 'ui-monospace, SFMono-Regular, Menlo, monospace',
  fontSize: 12,
  lineHeight: '17px',
  color: 'var(--G2-DM)',
  whiteSpace: 'pre-wrap',
  wordBreak: 'break-all',
};

function actionBtnStyle(danger = false): React.CSSProperties {
  return {
    height: 27,
    padding: '5px 12px',
    borderRadius: 8,
    fontFamily: 'var(--font-content)',
    fontSize: 13,
    fontWeight: 500,
    lineHeight: 1.3,
    cursor: 'pointer',
    color: danger ? '#ff7262' : undefined,
  };
}

function relative(ts: number | null): string {
  if (!ts) return translate('settingsSections.agents.relative.never');
  const diff = Math.max(0, Math.floor(Date.now() / 1000) - ts);
  if (diff < 60) return translate('settingsSections.agents.relative.justNow');
  if (diff < 3600) return translate('settingsSections.agents.relative.minutesAgo', { n: Math.floor(diff / 60) });
  if (diff < 86400) return translate('settingsSections.agents.relative.hoursAgo', { n: Math.floor(diff / 3600) });
  return translate('settingsSections.agents.relative.daysAgo', { n: Math.floor(diff / 86400) });
}

function CopyButton({ value, label }: { value: string; label?: string }) {
  const { t } = useT();
  const [done, setDone] = React.useState(false);
  return (
    <button
      type="button"
      data-styled
      className="connector-action-btn inline-flex items-center shrink-0"
      style={{ ...actionBtnStyle(), gap: 6 }}
      onClick={async () => {
        try {
          await copyToClipboard(value);
          setDone(true);
          window.setTimeout(() => setDone(false), 1600);
        } catch {
          /* clipboard refused — the value is visible to select by hand */
        }
      }}
    >
      {done ? <Check size={13} /> : <Copy size={13} />}
      {done ? t('common.copied') : label ?? t('common.copy')}
    </button>
  );
}

function Snippet({ label, value }: { label: string; value: string }) {
  return (
    <div className="flex flex-col" style={{ gap: 6 }}>
      <div className="flex items-center justify-between">
        <span style={{ ...text13, color: 'var(--G2-DM)' }}>{label}</span>
        <CopyButton value={value} />
      </div>
      <div
        style={{
          padding: '10px 12px',
          borderRadius: 8,
          backgroundColor: 'var(--B3-DM)',
          border: '1px solid var(--B6-DM)',
          userSelect: 'text',
        }}
      >
        <code style={mono}>{value}</code>
      </div>
    </div>
  );
}

/* Connecting third-party MCP clients (site_mcp) is not part of the free
   (WordPress.org) edition: hide the tab content there. A wrapper, so the
   hooks below always run in the same order. */
export function AgentsContent() {
  const features = (window as unknown as { wposConfig?: { features?: Record<string, boolean> } })
    .wposConfig?.features;
  if (features?.site_mcp === false) return null;
  return <AgentsContentInner />;
}

function AgentsContentInner() {
  const { t } = useT();
  const [snap, setSnap] = React.useState<McpAccessSnapshot | null>(null);
  const [loading, setLoading] = React.useState(true);
  const [error, setError] = React.useState<string | null>(null);
  const [busy, setBusy] = React.useState(false);

  const [name, setName] = React.useState('');
  const [scope, setScope] = React.useState<McpScope>('write');
  const [minted, setMinted] = React.useState<McpTokenCreated | null>(null);

  const load = React.useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      setSnap(await mcpAccessApi.get());
    } catch (e) {
      setError(e instanceof Error ? e.message : translate('settingsSections.agents.error.load'));
    } finally {
      setLoading(false);
    }
  }, []);

  React.useEffect(() => { void load(); }, [load]);

  const run = async (fn: () => Promise<McpAccessSnapshot | McpTokenCreated>) => {
    setBusy(true);
    setError(null);
    try {
      const result = await fn();
      if ('token' in result) {
        setMinted(result);
        setName('');
        setSnap(await mcpAccessApi.get());
      } else {
        setSnap(result);
      }
    } catch (e) {
      setError(e instanceof Error ? e.message : t('settingsSections.agents.error.request'));
    } finally {
      setBusy(false);
    }
  };

  const live = (snap?.tokens ?? []).filter((tok) => !tok.revoked_at);
  const revoked = (snap?.tokens ?? []).filter((tok) => !!tok.revoked_at);
  const atCap = !!snap && live.length >= snap.max_tokens;

  return (
    <div className="flex flex-col" style={{ gap: 10 }}>
      {/* ── Endpoint + master switch ── */}
      <SettingsCard>
        <SettingsRowTitle
          title={t('settingsSections.agents.endpoint.title')}
          subtitle={
            snap
              ? snap.licensed
                ? t('settingsSections.agents.endpoint.subtitleLicensed')
                : t('settingsSections.agents.endpoint.subtitleUnlicensed')
              : t('common.loading')
          }
        />
        {snap && (
          <div className="flex items-center shrink-0" style={{ gap: 12, marginInlineStart: 16 }}>
            <SettingsStatusBadge on={snap.enabled && snap.licensed} label={snap.enabled ? t('settingsSections.agents.status.on') : snap.paused ? t('settingsSections.agents.status.paused') : t('settingsSections.agents.status.off')} />
            <button
              type="button"
              data-styled
              disabled={busy}
              className="connector-action-btn inline-flex items-center shrink-0"
              style={actionBtnStyle()}
              onClick={() => run(() => mcpAccessApi.setEnabled(!snap.enabled))}
            >
              {snap.enabled ? t('settingsSections.agents.endpoint.pauseAll') : snap.paused ? t('settingsSections.agents.endpoint.resume') : t('settingsSections.agents.endpoint.turnOn')}
            </button>
          </div>
        )}
      </SettingsCard>

      {snap && (
        <SettingsCard layout="stack">
          <Snippet label={t('settingsSections.agents.endpoint.url')} value={snap.endpoint} />
        </SettingsCard>
      )}

      {/* ── Account-wide agents: the WPOS account owner's fleet tokens ── */}
      {snap && (
        <SettingsCard>
          <SettingsRowTitle
            title={t('settingsSections.agents.fleet.title')}
            subtitle={t('settingsSections.agents.fleet.subtitle')}
          />
          <div className="flex items-center shrink-0" style={{ gap: 12, marginInlineStart: 16 }}>
            <SettingsStatusBadge
              on={snap.fleet_allowed && !snap.paused}
              label={!snap.fleet_allowed ? t('settingsSections.agents.fleet.blocked') : snap.paused ? t('settingsSections.agents.fleet.stoppedByPause') : t('settingsSections.agents.fleet.allowed')}
            />
            <button
              type="button"
              data-styled
              disabled={busy}
              className="connector-action-btn inline-flex items-center shrink-0"
              style={actionBtnStyle()}
              onClick={() => run(() => mcpAccessApi.setFleetAllowed(!snap.fleet_allowed))}
            >
              {snap.fleet_allowed ? t('settingsSections.agents.fleet.block') : t('settingsSections.agents.fleet.allow')}
            </button>
          </div>
        </SettingsCard>
      )}

      {error && (
        <SettingsCard layout="stack">
          <span style={{ ...text13, color: '#ff7262' }}>{error}</span>
        </SettingsCard>
      )}

      {/* ── The one-time reveal ── */}
      {minted && (
        /* data-ph-mask: the token and the configs below are plain text, not
           inputs, so maskAllInputs would not hide them in session replay. */
        <div data-ph-mask="">
        <SettingsCard layout="stack" style={{ borderColor: 'var(--accent-green)' }}>
          <div className="flex items-center justify-between">
            <SettingsRowTitle
              title={t('settingsSections.agents.minted.title', { name: minted.row.name })}
              subtitle={t('settingsSections.agents.minted.subtitle')}
            />
            <button
              type="button"
              data-styled
              className="connector-action-btn inline-flex items-center shrink-0"
              style={actionBtnStyle()}
              onClick={() => setMinted(null)}
            >
              {t('common.done')}
            </button>
          </div>
          <div className="flex flex-col" style={{ gap: 14, marginTop: 14 }}>
            <Snippet label={t('settingsSections.agents.minted.token')} value={minted.token} />
            {Object.values(minted.clients).map((c) => (
              <Snippet key={c.label} label={c.label} value={c.snippet} />
            ))}
          </div>
        </SettingsCard>
        </div>
      )}

      {/* ── Mint ── */}
      <SettingsCard layout="stack">
        <SettingsRowTitle
          title={t('settingsSections.agents.create.title')}
          subtitle={t('settingsSections.agents.create.subtitle')}
        />
        <div className="flex flex-col" style={{ gap: 12, marginTop: 14 }}>
          <div className="flex" style={{ gap: 10, flexWrap: 'wrap' }}>
            <div style={{ flex: 1, minWidth: 220 }}>
              <SettingsInputBox>
                <KeyRound size={14} style={{ color: 'var(--G1-DM)', marginInlineEnd: 8, flexShrink: 0 }} />
                <input
                  type="text"
                  value={name}
                  maxLength={60}
                  disabled={busy || !snap?.licensed}
                  placeholder={t('settingsSections.agents.create.namePlaceholder')}
                  onChange={(e) => setName(e.target.value)}
                  onKeyDown={(e) => {
                    if (e.key === 'Enter' && name.trim() && !busy && !atCap) {
                      void run(() => mcpAccessApi.createToken(name.trim(), scope));
                    }
                  }}
                  style={{
                    flex: 1,
                    background: 'transparent',
                    border: 'none',
                    outline: 'none',
                    boxShadow: 'none',
                    fontFamily: 'var(--font-content)',
                    fontSize: 13,
                    color: 'var(--G3-DM)',
                  }}
                />
              </SettingsInputBox>
            </div>
            <SettingsSegmented options={SCOPE_OPTIONS.map((o) => ({ id: o.id, label: t(o.labelKey) }))} value={scope} onChange={setScope} width={260} />
          </div>
          <span style={text13}>{t(SCOPE_HELP[scope])}</span>
          <div className="flex items-center" style={{ gap: 10 }}>
            <button
              type="button"
              data-styled
              disabled={busy || !name.trim() || atCap || !snap?.licensed}
              className={cn('connector-action-btn inline-flex items-center shrink-0', (busy || !name.trim() || atCap) && 'opacity-50')}
              style={{ ...actionBtnStyle(), gap: 6 }}
              onClick={() => run(() => mcpAccessApi.createToken(name.trim(), scope))}
            >
              <Bot size={13} />
              {t('settingsSections.agents.create.button')}
            </button>
            {atCap && (
              <span style={text13}>{t('settingsSections.agents.create.atCap', { max: snap?.max_tokens ?? '' })}</span>
            )}
          </div>
        </div>
      </SettingsCard>

      {/* ── Live tokens ── */}
      <SettingsCard layout="stack">
        <div className="flex items-center justify-between">
          <SettingsRowTitle
            title={t('settingsSections.agents.active.title')}
            subtitle={
              loading
                ? t('common.loading')
                : live.length === 0
                  ? t('settingsSections.agents.active.empty')
                  : t('settingsSections.agents.active.count', { count: live.length })
            }
          />
          {live.length > 1 && (
            <button
              type="button"
              data-styled
              disabled={busy}
              className="connector-action-btn inline-flex items-center shrink-0"
              style={actionBtnStyle(true)}
              onClick={() => run(() => mcpAccessApi.revokeAll())}
            >
              {t('settingsSections.agents.active.revokeAll')}
            </button>
          )}
        </div>
        {live.length > 0 && (
          <div className="flex flex-col" style={{ marginTop: 12 }}>
            {live.map((tok: McpTokenRow) => (
              <div
                key={tok.id}
                className="flex items-center justify-between"
                style={{ padding: '10px 0', borderTop: '1px solid var(--B6-DM)', gap: 12 }}
              >
                <div className="flex flex-col" style={{ minWidth: 0, gap: 3 }}>
                  <span style={{ ...text13, color: 'var(--G2-DM)', fontWeight: 500 }}>
                    {tok.name}{' '}
                    <span style={{ color: 'var(--G1-DM)', fontWeight: 400 }}>· {tok.scope}</span>
                  </span>
                  <span style={text13}>
                    <code style={{ ...mono, fontSize: 11 }}>{tok.prefix}…</code>
                    {' · '}{t('settingsSections.agents.active.lastUsed', { when: relative(tok.last_used_at) })}
                    {tok.calls > 0 ? ` · ${t('settingsSections.agents.active.calls', { calls: tok.calls.toLocaleString() })}` : ''}
                  </span>
                </div>
                <button
                  type="button"
                  data-styled
                  disabled={busy}
                  className="connector-action-btn inline-flex items-center shrink-0"
                  style={{ ...actionBtnStyle(true), gap: 6 }}
                  onClick={() => run(() => mcpAccessApi.revokeToken(tok.id))}
                >
                  <Trash2 size={13} />
                  {t('settingsSections.agents.active.revoke')}
                </button>
              </div>
            ))}
          </div>
        )}
      </SettingsCard>

      {revoked.length > 0 && (
        <SettingsCard layout="stack">
          <SettingsRowTitle title={t('settingsSections.agents.revoked.title')} subtitle={t('settingsSections.agents.revoked.subtitle')} />
          <div className="flex flex-col" style={{ marginTop: 8 }}>
            {revoked.map((tok) => (
              <span key={tok.id} style={{ ...text13, padding: '6px 0' }}>
                {tok.name} · {tok.scope} · {t('settingsSections.agents.revoked.when', { when: relative(tok.revoked_at) })}
              </span>
            ))}
          </div>
        </SettingsCard>
      )}

      {/* ── How to connect ── */}
      {snap && !minted && (
        <SettingsCard layout="stack">
          <SettingsRowTitle
            title={t('settingsSections.agents.connect.title')}
            subtitle={t('settingsSections.agents.connect.subtitle')}
          />
          <div className="flex flex-col" style={{ gap: 14, marginTop: 14 }}>
            {Object.values(snap.clients).map((c) => (
              <Snippet key={c.label} label={c.label} value={c.snippet} />
            ))}
          </div>
        </SettingsCard>
      )}
    </div>
  );
}
