/* ── AI clients (MCP) tab: free edition ──────────────────────────
   Connect Claude, ChatGPT, Cursor or any MCP client to this site
   through the hosted WPOS MCP server (spec/wporg-free/FREE-MCP.md).

   Nothing is minted here: the client signs in itself (email + 6-digit
   code) on the WPOS sign-in page and chooses the sites and access. So
   the tab is the URL, a copy button and short per-client steps. The URL
   comes from wposConfig.mcpConnect, which only the free edition sets. */

import * as React from 'react';
import { Copy, Check } from 'lucide-react';
import { copyToClipboard } from '../../utils/clipboard';
import { useT } from '../../i18n/react';
import { SettingsCard, SettingsRowTitle } from './primitives';

type WposWindow = {
  wposConfig?: { mcpConnect?: { url?: string } | string | null; licenseValid?: string };
};

/** The hosted MCP URL, or null when this build does not offer the tab (full edition). */
export function mcpConnectUrl(): string | null {
  const cfg = (window as unknown as WposWindow).wposConfig?.mcpConnect;
  if (!cfg || typeof cfg !== 'object') return null;
  const url = typeof cfg.url === 'string' ? cfg.url.trim() : '';
  return /^https?:\/\//.test(url) ? url : null;
}

/* Product names: the same in every language. */
const CLIENT_NAMES = { claude: 'Claude', chatgpt: 'ChatGPT', cursor: 'Cursor', claudeCode: 'Claude Code' } as const;

const text13: React.CSSProperties = {
  fontFamily: 'var(--font-content)',
  fontSize: 13,
  lineHeight: '18px',
  color: 'var(--G1-DM)',
};

const dim: React.CSSProperties = { ...text13, color: 'var(--G2-DM)' };

const mono: React.CSSProperties = {
  fontFamily: 'ui-monospace, SFMono-Regular, Menlo, monospace',
  fontSize: 12,
  lineHeight: '17px',
  color: 'var(--G2-DM)',
  whiteSpace: 'pre-wrap',
  wordBreak: 'break-all',
};

function CopyButton({ value }: { value: string }) {
  const { t } = useT();
  const [done, setDone] = React.useState(false);
  return (
    <button
      type="button"
      data-styled
      className="connector-action-btn inline-flex items-center shrink-0"
      style={{ height: 27, padding: '5px 12px', borderRadius: 8, gap: 6, fontFamily: 'var(--font-content)', fontSize: 13, fontWeight: 500, cursor: 'pointer' }}
      onClick={async () => {
        try {
          await copyToClipboard(value);
          setDone(true);
          window.setTimeout(() => setDone(false), 1600);
        } catch {
          /* clipboard refused: the value is visible to select by hand */
        }
      }}
    >
      {done ? <Check size={13} /> : <Copy size={13} />}
      {done ? t('common.copied') : t('common.copy')}
    </button>
  );
}

function CodeBox({ value }: { value: string }) {
  return (
    <div className="flex items-start justify-between" style={{ gap: 10 }}>
      <div
        style={{
          flex: 1,
          minWidth: 0,
          padding: '9px 12px',
          borderRadius: 8,
          backgroundColor: 'var(--B3-DM)',
          border: '1px solid var(--B6-DM)',
          userSelect: 'text',
        }}
      >
        <code style={mono}>{value}</code>
      </div>
      <CopyButton value={value} />
    </div>
  );
}

function ClientSteps({ title, steps, snippet }: { title: string; steps: string; snippet?: string }) {
  return (
    <div className="flex flex-col" style={{ gap: 6, paddingTop: 12, borderTop: '1px solid var(--B6-DM)' }}>
      <span style={{ ...text13, fontWeight: 600 }}>{title}</span>
      <span style={dim}>{steps}</span>
      {snippet ? <CodeBox value={snippet} /> : null}
    </div>
  );
}

export function McpConnectContent() {
  const { t } = useT();
  const url = mcpConnectUrl();
  if (!url) return null;
  const connected = (window as unknown as WposWindow).wposConfig?.licenseValid === '1';

  const cursorJson = JSON.stringify({ mcpServers: { wpos: { url } } }, null, 2);
  const claudeCode = `claude mcp add --transport http wpos ${url}`;

  return (
    <div className="flex flex-col" style={{ gap: 10 }}>
      <SettingsCard>
        <SettingsRowTitle
          title={t('settingsSections.mcpConnect.title')}
          subtitle={t('settingsSections.mcpConnect.subtitle')}
        />
        <div className="flex flex-col" style={{ gap: 8, marginTop: 12 }}>
          <span style={dim}>{t('settingsSections.mcpConnect.urlLabel')}</span>
          <CodeBox value={url} />
          {!connected ? (
            <span role="status" style={{ ...text13, color: 'var(--warning, #f5a623)' }}>
              {t('settingsSections.mcpConnect.notConnected')}
            </span>
          ) : null}
        </div>
      </SettingsCard>

      <SettingsCard>
        <SettingsRowTitle
          title={t('settingsSections.mcpConnect.howTitle')}
          subtitle={t('settingsSections.mcpConnect.howSubtitle')}
        />
        <div className="flex flex-col" style={{ gap: 12, marginTop: 12 }}>
          <ClientSteps title={CLIENT_NAMES.claude} steps={t('settingsSections.mcpConnect.claude')} />
          <ClientSteps title={CLIENT_NAMES.chatgpt} steps={t('settingsSections.mcpConnect.chatgpt')} />
          <ClientSteps title={CLIENT_NAMES.cursor} steps={t('settingsSections.mcpConnect.cursor')} snippet={cursorJson} />
          <ClientSteps title={CLIENT_NAMES.claudeCode} steps={t('settingsSections.mcpConnect.claudeCode')} snippet={claudeCode} />
          <ClientSteps title={t('settingsSections.mcpConnect.otherTitle')} steps={t('settingsSections.mcpConnect.other')} />
        </div>
      </SettingsCard>

      <SettingsCard>
        <SettingsRowTitle title={t('settingsSections.mcpConnect.signInTitle')} subtitle={t('settingsSections.mcpConnect.signIn')} />
        <div className="flex flex-col" style={{ gap: 8, marginTop: 12 }}>
          <span style={dim}>{t('settingsSections.mcpConnect.credits')}</span>
          <span style={dim}>{t('settingsSections.mcpConnect.disconnect')}</span>
        </div>
      </SettingsCard>
    </div>
  );
}
