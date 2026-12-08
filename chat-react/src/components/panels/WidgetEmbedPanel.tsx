import * as React from 'react';
import { ExternalLink, RotateCw, X, Loader2 } from 'lucide-react';
import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { AppRenderer } from '@mcp-ui/client';
import type { CallToolResult } from '@modelcontextprotocol/sdk/types.js';

import { useLayout } from '../../context/LayoutContext';
import { useChat } from '../../context/ChatContext';
import { getWebSocketService } from '../../services/websocket';
import { WsRelayTransport } from '../../utils/wsRelayTransport';
import { useT } from '../../i18n/react';
import { t as translate } from '../../i18n';

/**
 * MCP-UI widget renderer. Pairs the `widgetEmbed` LayoutContext slot with
 * @mcp-ui/client's `<AppRenderer>` to render server-shipped HTML widgets
 * (Jotform's display_form being the first consumer) inside a tamper-proof
 * sandboxed iframe served from /widget-sandbox on the backend.
 *
 * Lifecycle on every new widgetEmbed payload:
 *   1. Spin up an @modelcontextprotocol/sdk Client with a WsRelayTransport
 *      pointed at the right serverId. Connecting runs initialize on the
 *      upstream MCP via our relay, with the OAuth bearer staying server-side.
 *   2. Re-call the tool to get a fresh CallToolResult including
 *      `_meta.token` (the per-call render token the widget needs).
 *      The agent already called this tool — we re-call because the chat
 *      WS protocol only ships the tool's text content to the frontend,
 *      not the full structuredContent + _meta payload AppRenderer needs.
 *      Safe for display_form (readOnlyHint + idempotentHint).
 *   3. Hand client + toolName + toolResult to AppRenderer. The library
 *      fetches the `_meta.ui.resourceUri` HTML via client.readResource(),
 *      loads it into the sandbox iframe, and bridges window.openai.* +
 *      MCP-UI postMessage events between widget and host.
 *
 * On unmount or new widgetEmbed: client.close() tears down the relay.
 */

type WidgetCsp = Record<string, string[]>;

type LoadState =
  | { kind: 'idle' }
  | { kind: 'connecting' }
  | { kind: 'calling-tool' }
  | { kind: 'ready'; client: Client; toolResult: CallToolResult; csp: WidgetCsp | null }
  | { kind: 'error'; message: string };

/* Strip serializability hazards (Maps, undefineds, etc.) — the sandbox URL
 * builder JSON-stringifies the csp object into ?csp=. */
function pickCsp(meta: unknown): WidgetCsp | null {
  if (!meta || typeof meta !== 'object') return null;
  const ui = (meta as { ui?: unknown }).ui;
  if (!ui || typeof ui !== 'object') return null;
  const csp = (ui as { csp?: unknown }).csp;
  if (!csp || typeof csp !== 'object') return null;
  const out: WidgetCsp = {};
  for (const [k, v] of Object.entries(csp as Record<string, unknown>)) {
    if (Array.isArray(v)) {
      out[k] = v.filter((x): x is string => typeof x === 'string');
    }
  }
  return Object.keys(out).length > 0 ? out : null;
}

function resolveSandboxUrl(): URL | null {
  const config = (window as unknown as { wposConfig?: { apiUrl?: string }; wpchatNext?: { apiUrl?: string } });
  const apiUrl = config.wposConfig?.apiUrl || config.wpchatNext?.apiUrl;
  if (!apiUrl) return null;
  try {
    /* Mounted under /api/ on the backend so it survives the nginx
     * "location / { return 404 }" rule that protects the WPOS API host
     * from being a generic proxy. */
    return new URL('/api/widget-sandbox', apiUrl);
  } catch {
    return null;
  }
}

function pluginVersion(): string {
  const config = (window as unknown as { wposConfig?: { version?: string }; wpchatNext?: { version?: string } });
  return config.wposConfig?.version || config.wpchatNext?.version || '1.0.0';
}

export function WidgetEmbedPanel() {
  const { widgetEmbed, setWidgetEmbed, setActiveRightPanel } = useLayout();
  const { sendMessage } = useChat();
  const { t } = useT();
  const [state, setState] = React.useState<LoadState>({ kind: 'idle' });
  const [reloadNonce, setReloadNonce] = React.useState(0);

  /* Re-init on every new widgetEmbed (different form, different openedAt). */
  React.useEffect(() => {
    if (!widgetEmbed) {
      setState({ kind: 'idle' });
      return;
    }

    let cancelled = false;
    let client: Client | null = null;

    (async () => {
      try {
        setState({ kind: 'connecting' });
        const ws = getWebSocketService();
        const transport = new WsRelayTransport({ ws, serverId: widgetEmbed.serverId });
        client = new Client({ name: 'WPOS', version: pluginVersion() });
        await client.connect(transport);
        if (cancelled) return;

        setState({ kind: 'calling-tool' });
        /* Fetch CSP (from the tool definition's _meta.ui.csp) and the
         * tool result in parallel — both single round-trips through our
         * relay, no point sequencing them. The CSP determines what the
         * widget iframe can connect to; without it the sandbox proxy
         * defaults to "connect-src 'self'" and the widget can't reach
         * its own host (e.g. jotform.com). */
        const [toolsList, result] = await Promise.all([
          client.listTools(),
          client.callTool({
            name: widgetEmbed.toolName,
            arguments: widgetEmbed.toolInput,
          }) as Promise<CallToolResult>,
        ]);
        if (cancelled) return;

        if (result.isError) {
          setState({ kind: 'error', message: translate('panels.widget.toolError') });
          return;
        }

        const tool = toolsList.tools.find((t) => t.name === widgetEmbed.toolName);
        const csp = pickCsp(tool?._meta);

        setState({ kind: 'ready', client, toolResult: result, csp });
      } catch (err) {
        if (cancelled) return;
        const msg = err instanceof Error ? err.message : String(err);
        setState({ kind: 'error', message: msg });
      }
    })();

    return () => {
      cancelled = true;
      if (client) {
        client.close().catch(() => { /* swallow — already tearing down */ });
      }
    };
    /* reloadNonce drives explicit reload-button retries on the same widget;
     * openedAt drives "user opened a different form". */
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [widgetEmbed?.openedAt, reloadNonce]);

  const handleClose = React.useCallback(() => {
    setWidgetEmbed(null);
    setActiveRightPanel('activity');
  }, [setWidgetEmbed, setActiveRightPanel]);

  if (!widgetEmbed) {
    return (
      <div className="flex items-center justify-center w-full h-full" style={{ color: '#6e6e73' }}>
        <span style={{ fontFamily: 'var(--font-content)' }}>{t('panels.widget.noWidget')}</span>
      </div>
    );
  }

  const sandboxUrl = resolveSandboxUrl();

  return (
    <div className="flex flex-col w-full h-full" style={{ backgroundColor: 'var(--bg-panel)' }}>
      {/* Header — same chrome as ExternalEmbedPanel for consistency */}
      <div
        className="flex items-center shrink-0"
        style={{
          height: 44,
          padding: '0 12px',
          borderBottom: '1px solid var(--border)',
          gap: 10,
        }}
      >
        <span
          className="rounded-[4px]"
          style={{
            padding: '2px 8px',
            backgroundColor: 'rgba(255, 97, 0, 0.12)',
            color: '#ff6100',
            fontFamily: 'var(--font-content)',
            fontSize: 11,
            fontWeight: 600,
            textTransform: 'uppercase',
            letterSpacing: 0.4,
          }}
        >
          {widgetEmbed.source}
        </span>
        <span
          className="flex-1 truncate"
          style={{
            fontFamily: 'var(--font-content)',
            fontSize: 14,
            fontWeight: 500,
            color: 'var(--text-primary)',
          }}
          title={widgetEmbed.title}
        >
          {widgetEmbed.title}
        </span>
        <button
          type="button"
          onClick={() => setReloadNonce((n) => n + 1)}
          className="flex items-center justify-center rounded-[6px] hover:bg-[var(--bg-elevated)]"
          style={{ width: 28, height: 28, color: 'var(--text-body)' }}
          aria-label={t('panels.widget.reload')}
          title={t('panels.widget.reload')}
        >
          <RotateCw size={14} />
        </button>
        <button
          type="button"
          onClick={handleClose}
          className="flex items-center justify-center rounded-[6px] hover:bg-[var(--bg-elevated)]"
          style={{ width: 28, height: 28, color: 'var(--text-body)' }}
          aria-label={t('panels.embed.closePreview')}
          title={t('panels.embed.closePreview')}
        >
          <X size={14} />
        </button>
      </div>

      {/* Body */}
      {!sandboxUrl ? (
        <ErrorBody message={t('panels.widget.noBackend')} />
      ) : state.kind === 'idle' || state.kind === 'connecting' || state.kind === 'calling-tool' ? (
        <LoadingBody label={loadingLabel(state.kind)} />
      ) : state.kind === 'error' ? (
        <ErrorBody message={state.message} onRetry={() => setReloadNonce((n) => n + 1)} />
      ) : (
        /* AppFrame creates the iframe with inline `width:100%; height:600px`.
         * Without an explicit-sized parent the iframe collapses to its
         * content width (~192px observed in prod). Force fill via a
         * scoped style block on top of a flex-column wrapper. */
        <div
          className="wpc-widget-iframe-wrapper"
          style={{ flex: 1, minHeight: 0, minWidth: 0, position: 'relative', display: 'flex', flexDirection: 'column' }}
        >
          <style>{`.wpc-widget-iframe-wrapper > div, .wpc-widget-iframe-wrapper iframe { width: 100% !important; height: 100% !important; flex: 1 !important; min-height: 0 !important; }`}</style>
          <AppRenderer
            client={state.client}
            toolName={widgetEmbed.toolName}
            toolInput={widgetEmbed.toolInput}
            toolResult={state.toolResult}
            sandbox={{
              url: sandboxUrl,
              /* CSP was extracted from the tool's _meta.ui.csp during init.
               * @mcp-ui/client's AppFrame serialises this into ?csp=<json>
               * on the sandbox URL, and our /api/widget-sandbox route
               * splices each domain into the Content-Security-Policy
               * response header for tamper-proof enforcement. */
              csp: (state.csp ?? undefined) as never,
            }}
            hostInfo={{ name: 'WPOS', version: pluginVersion() }}
            onOpenLink={async ({ url }) => {
              /* Honor link-opens from inside the widget — e.g. "view full
               * submission". Open in a new tab so the host page survives. */
              try {
                window.open(url, '_blank', 'noopener,noreferrer');
                return { ok: true };
              } catch {
                return { ok: false };
              }
            }}
            onMessage={async ({ content }) => {
              /* Widget wants to send a follow-up message back to the chat
               * (e.g., user just submitted a form and the widget says
               * "I just submitted the contact form"). Flatten the
               * ContentBlock[] to text and inject as a regular user prompt
               * so the agent sees it. Non-text blocks (images etc.) are
               * dropped — v1 follow-ups are text-only. */
              const text = Array.isArray(content)
                ? content
                    .filter((b): b is { type: 'text'; text: string } =>
                      !!b && (b as { type?: unknown }).type === 'text' &&
                      typeof (b as { text?: unknown }).text === 'string',
                    )
                    .map((b) => b.text)
                    .join('\n')
                    .trim()
                : '';
              if (text.length > 0) {
                try {
                  await sendMessage(text);
                  return { isError: false };
                } catch {
                  return { isError: true };
                }
              }
              return { isError: true };
            }}
            onError={(err) => {
              const msg = err instanceof Error ? err.message : String(err);
              setState({ kind: 'error', message: msg });
            }}
            onLoggingMessage={(params) => {
              /* Widget-side logging surfaces in the host devtools so
               * support can ask "what does the console say" without
               * extra tooling. Capped at the widget's chosen level. */
              const level = (params as { level?: string }).level || 'info';
              const data = (params as { data?: unknown }).data;
              const logger = level === 'error' ? console.error
                : level === 'warn' ? console.warn
                : console.log;
              logger('[Jotform widget]', data);
            }}
            onSizeChanged={() => {
              /* The widget can request a height; we let it own its own
               * internal scroll instead so the Preview panel keeps a
               * stable footprint. If we wired this through we'd be
               * fighting the user's splitter drag. */
            }}
          />
        </div>
      )}
    </div>
  );
}

function loadingLabel(kind: 'idle' | 'connecting' | 'calling-tool'): string {
  if (kind === 'connecting') return translate('panels.widget.connecting');
  if (kind === 'calling-tool') return translate('panels.widget.loading');
  return translate('panels.widget.preparing');
}

function LoadingBody({ label }: { label: string }) {
  return (
    <div
      className="flex items-center justify-center"
      style={{ flex: 1, color: '#6e6e73', gap: 10, fontFamily: 'var(--font-content)' }}
    >
      <Loader2 size={16} className="animate-spin" />
      <span style={{ fontSize: 13 }}>{label}</span>
    </div>
  );
}

function ErrorBody({ message, onRetry }: { message: string; onRetry?: () => void }) {
  const { t } = useT();
  return (
    <div
      className="flex flex-col items-center justify-center"
      style={{ flex: 1, gap: 12, padding: 20, textAlign: 'center', fontFamily: 'var(--font-content)' }}
    >
      <span style={{ color: 'var(--danger-strong)', fontSize: 13 }}>{message}</span>
      {onRetry && (
        <button
          type="button"
          onClick={onRetry}
          className="rounded-[6px]"
          style={{ padding: '6px 14px', backgroundColor: 'var(--bg-elevated)', color: 'var(--text-body)', fontSize: 12 }}
        >
          {t('common.tryAgain')}
        </button>
      )}
    </div>
  );
}

/* Re-export so RightPanel can import a single symbol — keeps the panel
 * file colocated with the rest of the panels/ directory. */
export default WidgetEmbedPanel;
