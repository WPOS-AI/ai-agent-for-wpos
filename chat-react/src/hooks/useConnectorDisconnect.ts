import * as React from 'react';
import { useChat } from '../context/ChatContext';
import { useConnectorGrants, type ConnectorItem } from '../components/SettingsPanel';
import {
  getCachedComposioConnections,
  invalidateComposioConnections,
  refreshComposioConnections,
  refreshComposioAuthConfigs,
} from '../services/composioApi';
import { patchFirstPartyStatus } from './useConnectorStore';
import { t as translate } from '../i18n';

const normalizeConnectorKey = (s: string) => s.toLowerCase().replace(/[^a-z0-9]/g, '');

/**
 * Disconnecting a connector, in one place.
 *
 * It lived inside the Connectors tab, so the composer's Use connector strip
 * could show a connector as connected but offer no way out of it. Moved here,
 * as the connect flow was, rather than written twice: two copies of a revoke
 * flow drift, and a drifted one leaves a connector half-revoked.
 *
 * Unchanged from the tab:
 *   - the Disconnect grant is checked BEFORE the "Disconnecting X…" banner, so
 *     nobody is told about a disconnect that will not happen;
 *   - a Composio connection is revoked by SLUG at click time, not by the row id
 *     painted from cache: every reconnect writes a new row, and the backend
 *     answers a superseded id with a silent 204, so the click looked done
 *     while nothing changed;
 *   - first-party connectors clear their own credential, flip the status, and
 *     have the backend rewrite and cycle the agent's MCP config, so the agent
 *     loses the tools of a key the user just revoked.
 */
export function useConnectorDisconnect({ onError }: { onError: (message: string) => void }) {
  const grants = useConnectorGrants();
  const { triggerComposioMcpReload, notifyComposioDisconnect } = useChat();
  const [disconnectingId, setDisconnectingId] = React.useState<number | null>(null);

  /* Held in refs so callers passing inline callbacks do not rebuild these. */
  const onErrorRef = React.useRef(onError);
  onErrorRef.current = onError;
  const canDisconnectRef = React.useRef(grants.canDisconnect);
  canDisconnectRef.current = grants.canDisconnect;

  const refreshAfter = React.useCallback(async () => {
    try {
      // Both caches emit on success, repainting the tab and the strip.
      await Promise.all([refreshComposioConnections(), refreshComposioAuthConfigs()]);
    } catch (err: any) {
      if (err?.status !== 404) onErrorRef.current(err?.message || translate('errors.connector.loadIntegrationsFailed'));
    }
  }, []);

  const disconnectComposio = React.useCallback(async (id: number, displayName: string, slug: string) => {
    if (!canDisconnectRef.current) {
      onErrorRef.current(translate('errors.connector.noDisconnectPermission'));
      return;
    }
    setDisconnectingId(id);
    notifyComposioDisconnect({ displayName, phase: 'disconnecting' });
    try {
      const { composioApi } = await import('../services/composioApi');
      invalidateComposioConnections();
      const fresh = await refreshComposioConnections().catch(() => null);
      const live = (fresh || [])
        .filter((c) => c.status === 'ACTIVE' && c.toolkitSlug.toLowerCase() === slug.toLowerCase())
        .map((c) => c.id);
      for (const target of (live.length ? live : [id])) {
        await composioApi.disconnect(target);
      }
      invalidateComposioConnections();
      await refreshAfter();
      notifyComposioDisconnect({ displayName, phase: 'done' });
    } catch (err: any) {
      notifyComposioDisconnect(null);
      onErrorRef.current(err?.message || translate('errors.connector.disconnectFailed'));
    } finally {
      setDisconnectingId(null);
    }
  }, [notifyComposioDisconnect, refreshAfter]);

  /** Figma, Google Stitch, WooCommerce, Google, Jotform. Throws on failure,
   *  as before: the detail card that calls it shows the error itself. */
  const disconnectFirstParty = React.useCallback(async (connector: ConnectorItem) => {
    if (!canDisconnectRef.current) {
      onErrorRef.current(translate('errors.connector.noDisconnectPermission'));
      return;
    }
    // Connectors that moved to Composio (Jotform) disconnect through the
    // Composio path, not the legacy first-party branches below.
    const live = (getCachedComposioConnections() || []).find(
      (c) => c.status === 'ACTIVE'
        && normalizeConnectorKey(c.toolkitSlug) === normalizeConnectorKey(connector.mcpId),
    );
    if (live) {
      await disconnectComposio(live.id, connector.name, live.toolkitSlug);
      return;
    }
    notifyComposioDisconnect({ displayName: connector.name, phase: 'disconnecting' });
    try {
      const { settingsApi } = await import('../services/settingsApi');
      const keyMap: Record<string, 'figma' | 'woo' | 'license' | 'stitch' | 'figma_official' | 'monday' | 'shutterstock'> = {
        Figma: 'figma_official',
        WooCommerce: 'woo',
        'Google Stitch': 'stitch',
        'monday.com': 'monday',
        Shutterstock: 'shutterstock',
      };
      const key = keyMap[connector.name];
      if (connector.name === 'WooCommerce') {
        // Also removes the wc_api_keys row the one-click connect created.
        await settingsApi.connectors.woo.disconnect();
      } else if (key) {
        await settingsApi.clearSecret(key);
      } else if (
        connector.name === 'Google Workspace'
        || connector.name === 'Google Analytics'
        || connector.name === 'Search Console'
      ) {
        // One shared OAuth grant: revoking it flips all three cards.
        const config = (window.wposConfig ?? window.wpchatNext) as any;
        if (!config?.restUrl || !config?.nonce) throw new Error(translate('errors.restConfigMissing'));
        const base = config.restUrl.replace(/\/+$/, '');
        const res = await fetch(`${base}/google-disconnect`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce },
        });
        if (!res.ok) {
          const body = await res.json().catch(() => null);
          throw new Error(body?.error || translate('errors.connector.disconnectFailedStatus', { status: res.status }));
        }
        patchFirstPartyStatus('Google Workspace', 'configure');
        patchFirstPartyStatus('Google Analytics', 'configure');
        patchFirstPartyStatus('Search Console', 'configure');
      } else if (connector.name === 'Jotform') {
        const config = (window.wposConfig ?? window.wpchatNext) as any;
        if (!config?.restUrl || !config?.nonce) throw new Error(translate('errors.restConfigMissing'));
        const base = config.restUrl.replace(/\/+$/, '');
        const res = await fetch(`${base}/jotform-disconnect`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce },
        });
        if (!res.ok) {
          const body = await res.json().catch(() => null);
          throw new Error(body?.error || translate('errors.connector.disconnectFailedStatus', { status: res.status }));
        }
      }
      patchFirstPartyStatus(connector.name, 'configure');
      window.dispatchEvent(new Event('wpos:settings-updated'));

      // Have the backend rewrite .mcp.json and cycle the agent, or it keeps
      // the tools of the key just revoked until the page reloads.
      if (connector.name === 'WooCommerce') {
        triggerComposioMcpReload('woocommerce', 'WooCommerce');
      } else if (connector.name === 'Figma') {
        triggerComposioMcpReload('figma_official', 'Figma');
      } else if (connector.name === 'Google Stitch') {
        triggerComposioMcpReload('stitch', 'Google Stitch');
      } else if (connector.name === 'monday.com') {
        triggerComposioMcpReload('monday', 'monday.com');
      }

      notifyComposioDisconnect({ displayName: connector.name, phase: 'done' });
    } catch (err: any) {
      notifyComposioDisconnect(null);
      throw err;
    }
  }, [disconnectComposio, notifyComposioDisconnect, triggerComposioMcpReload]);

  return { disconnectComposio, disconnectFirstParty, disconnectingId, canDisconnect: grants.canDisconnect };
}
