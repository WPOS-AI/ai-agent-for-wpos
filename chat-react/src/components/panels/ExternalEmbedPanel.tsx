import * as React from 'react';
import { ExternalLink, RotateCw, X } from 'lucide-react';
import { useLayout } from '../../context/LayoutContext';
import { useT } from '../../i18n/react';

/**
 * Generic external-URL preview panel.
 *
 * Renders a sandboxed iframe of whatever URL the current `externalEmbed`
 * payload carries. The payload is populated by ChatContext's tool_result
 * handler when an MCP tool with a `URL_PREVIEW_TOOLS` registry entry fires.
 * Today the only consumer is mcp__jotform__display_form, but the registry
 * is keyed by tool name so adding a Notion / Linear / etc. consumer is a
 * one-line change in ChatContext.
 *
 * Security: iframe is sandboxed to scripts + same-origin (the embedded form
 * needs to talk to its own host) + forms (submission) + popups (hCaptcha
 * and similar). Top-navigation is withheld so the iframe can't yank the
 * user out of WPOS.
 */
export function ExternalEmbedPanel() {
  const { externalEmbed, setExternalEmbed, setActiveRightPanel } = useLayout();
  const { t } = useT();

  /* Local nonce that mirrors openedAt — bumping it forces the iframe to
   * remount, which is the cleanest way to refresh without relying on
   * iframe.contentWindow.location which violates same-origin. */
  const [reloadNonce, setReloadNonce] = React.useState(0);

  if (!externalEmbed) {
    return (
      <div className="flex items-center justify-center w-full h-full" style={{ color: '#6e6e73' }}>
        <span style={{ fontFamily: 'var(--font-content)' }}>{t('panels.embed.noPreview')}</span>
      </div>
    );
  }

  const { url, title, source, openedAt } = externalEmbed;
  /* Combine the payload's openedAt with our local nonce so both
   * external setExternalEmbed({...openedAt: Date.now()}) AND the local
   * refresh button force a remount. */
  const iframeKey = `${openedAt}-${reloadNonce}`;

  const handleClose = () => {
    setExternalEmbed(null);
    /* Default back to the activity view so the Preview tab isn't left
     * showing the empty state. */
    setActiveRightPanel('activity');
  };

  return (
    <div className="flex flex-col w-full h-full" style={{ backgroundColor: 'var(--bg-panel)' }}>
      {/* Header — 44px tall, matches PreviewPanelHeader proportions */}
      <div
        className="flex items-center shrink-0"
        style={{
          height: 44,
          padding: '0 12px',
          borderBottom: '1px solid var(--border)',
          gap: 10,
        }}
      >
        {/* Source chip — short capitalised tag */}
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
          {source}
        </span>
        <span
          className="flex-1 truncate"
          style={{
            fontFamily: 'var(--font-content)',
            fontSize: 14,
            fontWeight: 500,
            color: 'var(--text-primary)',
          }}
          title={title}
        >
          {title}
        </span>
        <button
          type="button"
          onClick={() => setReloadNonce((n) => n + 1)}
          className="flex items-center justify-center rounded-[6px] hover:bg-[var(--bg-elevated)]"
          style={{ width: 28, height: 28, color: 'var(--text-body)' }}
          aria-label={t('panels.embed.reload')}
          title={t('panels.embed.reload')}
        >
          <RotateCw size={14} />
        </button>
        <a
          href={url}
          target="_blank"
          rel="noopener noreferrer"
          className="flex items-center justify-center rounded-[6px] hover:bg-[var(--bg-elevated)]"
          style={{ width: 28, height: 28, color: 'var(--text-body)' }}
          aria-label={t('panels.embed.openInNewTab')}
          title={t('panels.embed.openInNewTab')}
        >
          <ExternalLink size={14} />
        </a>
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

      {/* Iframe */}
      <iframe
        key={iframeKey}
        src={url}
        title={title}
        /* allow-scripts: form needs JS. allow-same-origin: form talks to its own host.
           allow-forms: submission. allow-popups: hCaptcha / OAuth flows.
           withheld: allow-top-navigation (so the iframe can't yank us out),
           allow-modals (would let the iframe alert() block the host). */
        sandbox="allow-scripts allow-same-origin allow-forms allow-popups allow-popups-to-escape-sandbox"
        referrerPolicy="no-referrer-when-downgrade"
        style={{
          flex: 1,
          width: '100%',
          border: 'none',
          backgroundColor: '#ffffff',
        }}
      />
    </div>
  );
}
