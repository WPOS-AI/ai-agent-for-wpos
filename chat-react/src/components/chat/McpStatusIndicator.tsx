import * as React from 'react';
import { Plug, Loader2 } from 'lucide-react';
import { useChat } from '../../context/ChatContext';
import { cn } from '../../utils/cn';
import { useT } from '../../i18n/react';

export function McpStatusIndicator() {
  const { t } = useT();
  const { mcpStatus, connectionStatus } = useChat();
  const [showTooltip, setShowTooltip] = React.useState(false);

  const isConnecting = connectionStatus === 'connecting' || connectionStatus === 'reconnecting' || connectionStatus === 'restarting';
  const isConnected = connectionStatus === 'connected';
  const serverCount = mcpStatus?.configured?.length ?? 0;
  // Backend may not send mcp_status yet — treat connected + no status as healthy
  const hasServers = serverCount > 0 || (isConnected && !mcpStatus);

  const statusColor = isConnecting
    ? 'text-[var(--accent-orange)]'
    : hasServers
      ? 'text-emerald-400'
      : isConnected
        ? 'text-[var(--text-dim)]'
        : 'text-red-400';

  const dotColor = isConnecting
    ? 'bg-[var(--accent-orange)]'
    : hasServers
      ? 'bg-emerald-400'
      : isConnected
        ? 'bg-[var(--text-dim)]'
        : 'bg-red-400';

  return (
    <div
      className="relative"
      onMouseEnter={() => setShowTooltip(true)}
      onMouseLeave={() => setShowTooltip(false)}
    >
      <div className={cn('flex items-center gap-1.5 px-1.5 py-1 rounded cursor-default', statusColor)}>
        {isConnecting ? (
          <Loader2 size={12} className="animate-spin" />
        ) : (
          <Plug size={12} />
        )}
        <span className={cn('w-[5px] h-[5px] rounded-full', dotColor)} />
      </div>

      {/* Tooltip */}
      {showTooltip && (
        <div className="absolute top-full end-0 mt-1 w-[200px] bg-[var(--bg-panel)] border border-[var(--border)] rounded-lg z-50 p-3">
          <p className="text-[12px] font-medium text-[var(--text-primary)] mb-2">
            {t('chat.mcp.servers')} {serverCount > 0 ? `(${serverCount})` : ''}
          </p>
          {serverCount > 0 ? (
            <ul className="space-y-1">
              {mcpStatus!.configured.map((server) => (
                <li key={server} className="flex items-center gap-1.5 text-[11px] text-[var(--text-body)]">
                  <span className="w-[4px] h-[4px] rounded-full bg-emerald-400 shrink-0" />
                  {server}
                </li>
              ))}
            </ul>
          ) : isConnected && !mcpStatus ? (
            <p className="text-[11px] text-emerald-400">
              {t('chat.mcp.connectedActive')}
            </p>
          ) : (
            <p className="text-[11px] text-[var(--text-dim)]">
              {isConnecting ? t('chat.mcp.connecting') : t('chat.mcp.noServers')}
            </p>
          )}
        </div>
      )}
    </div>
  );
}
