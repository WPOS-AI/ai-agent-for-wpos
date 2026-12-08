import * as React from 'react';
import { portalRoot } from '../../utils/direction';
import * as ReactDOM from 'react-dom';
import { Loader2, WifiOff } from 'lucide-react';
import { useChat } from '../../context/ChatContext';
import { useT } from '../../i18n/react';

/**
 * Minimal connection-status modal shown when the WebSocket to the backend drops
 * — on a page reload while the server is down, a server restart, or a hard
 * disconnect. Deliberately quiet and monochrome to match the WPOS design system
 * (B5-DM card + B6-DM hairline, Geist, muted greys, frosted backdrop) rather
 * than the old bare "Reconnecting…" corner text.
 *
 * Self-contained: reads `connectionStatus` from ChatContext, only renders while
 * offline, auto-closes the moment the socket reconnects, and defers to the
 * credits-exhausted modal.
 *
 * It also stays out of the way when the server has said WHY it will not admit the
 * socket (workspace needs a storage upgrade, at capacity, busy). The socket then
 * closes, which looks like an outage, but retrying cannot fix an account-level
 * problem: the specific message is already on screen as a banner with its own
 * Retry, and a "Reconnecting…" card over it hid exactly the part that explains
 * what to do.
 */
export function ConnectionStatusModal() {
  const { connectionStatus, credits, workspaceBlocked } = useChat();
  const { t } = useT();
  const [dismissed, setDismissed] = React.useState(false);

  const creditsExhausted = !!credits && credits.credits <= 0;
  const isReconnecting = connectionStatus === 'reconnecting' || connectionStatus === 'restarting';
  const isDown = connectionStatus === 'disconnected' || connectionStatus === 'error';
  const offline = isReconnecting || isDown;

  // Re-arm the modal each time we drop back offline.
  React.useEffect(() => {
    if (!offline) setDismissed(false);
  }, [offline]);

  const open = offline && !creditsExhausted && !workspaceBlocked && !dismissed;

  // a11y: close on Escape.
  React.useEffect(() => {
    if (!open) return;
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') setDismissed(true); };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [open]);

  if (!open) return null;

  const title = isDown ? t('modals.connection.downTitle') : t('modals.connection.reconnectingTitle');
  const message = isDown
    ? t('modals.connection.downMessage')
    : t('modals.connection.reconnectingMessage');

  return ReactDOM.createPortal(
    <div
      className="fixed inset-0 flex items-center justify-center"
      style={{ fontFamily: 'var(--font-geist)', zIndex: 100000 }}
    >
      {/* Frosted backdrop — click to dismiss (auto-retry keeps running behind it). */}
      <div
        className="absolute inset-0"
        style={{ background: 'var(--fill_X6P9E9)', backdropFilter: 'blur(2px)' }}
        onClick={() => setDismissed(true)}
      />

      {/* Card — compact, centered, design-system surface. */}
      <div
        role="dialog"
        aria-modal="true"
        aria-labelledby="connection-status-title"
        className="relative w-full mx-4 text-center"
        style={{
          maxWidth: 340,
          background: 'var(--surface-composer)',
          border: '1px solid var(--border-composer)',
          borderRadius: 14,
          padding: '26px 24px',
        }}
      >
        {/* Status glyph — small + muted, no colored ring. */}
        <div className="flex items-center justify-center" style={{ marginBottom: 14 }}>
          {isDown ? (
            <WifiOff size={20} style={{ color: 'var(--text-muted)' }} />
          ) : (
            <Loader2 size={20} className="animate-spin" style={{ color: 'var(--text-muted)' }} />
          )}
        </div>

        {/* Title */}
        <h3
          id="connection-status-title"
          style={{ fontFamily: 'var(--font-geist)', fontSize: 16, fontWeight: 600, lineHeight: '22px', color: 'var(--text-body)', marginBottom: 6 }}
        >
          {title}
        </h3>

        {/* Message */}
        <p style={{ fontFamily: 'var(--font-geist)', fontSize: 13, lineHeight: '19px', color: 'var(--text-muted)', marginBottom: 18 }}>
          {message}
        </p>

        {/* Reload — subtle outlined (ghost) button, on-brand and quiet. */}
        <button
          type="button"
          data-styled
          onClick={() => window.location.reload()}
          className="w-full transition-colors"
          style={{
            height: 38,
            borderRadius: 10,
            fontFamily: 'var(--font-geist)',
            fontSize: 13,
            fontWeight: 500,
            cursor: 'pointer',
            background: 'transparent',
            border: '1px solid var(--border-input)',
            color: 'var(--text-body)',
          }}
        >
          {t('modals.connection.reload')}
        </button>
      </div>
    </div>,
    portalRoot(),
  );
}
