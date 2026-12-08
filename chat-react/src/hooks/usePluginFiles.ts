import * as React from 'react';
import { isHandoffLocked } from '../utils/handoff';
import { t as translate } from '../i18n';
import { REST_NS_EWB_V2 } from '../constants/legacyProtocol';

/**
 * The plugin's own editable source files, flattened from the file tree
 * FileEditorEndpoints serves (src/Rest/FileEditorEndpoints.php). That REST
 * surface requires edit_plugins and refuses outright in handoff mode — no
 * MCP/API-key path either — so this hook would 401/403 for a handed-off or
 * lower-privilege chat user regardless. It skips the fetch entirely while
 * `isHandoffLocked()`, returning an empty list, so SiteTreePanel can hide the
 * "Plugin Files" group rather than exposing that the feature exists to a
 * client who is never allowed to use it.
 */

export interface PluginFileEntry {
  /** Plugin-relative path, e.g. "src/Admin/AdminMenu.php" — doubles as the id. */
  path: string;
  name: string;
}

interface TreeNode {
  name: string;
  path: string;
  type: 'file' | 'dir';
  children?: TreeNode[];
}

function flatten(nodes: TreeNode[], out: PluginFileEntry[]): void {
  for (const node of nodes) {
    if (node.type === 'dir') {
      flatten(node.children || [], out);
    } else {
      out.push({ path: node.path, name: node.name });
    }
  }
}

/**
 * Whether this build ships the plugin file editor. The free (WordPress.org)
 * edition does not (feature `file_editor`). W6 adds `wposConfig.features`;
 * a missing map or key means the full edition, so the editor is on.
 */
export function fileEditorEnabled(): boolean {
  const cfg = (window.wposConfig ?? window.wpchatNext) as { features?: Record<string, boolean> } | undefined;
  return cfg?.features?.file_editor !== false;
}

function restRoot(): string {
  const cfg = window.wposConfig ?? window.wpchatNext;
  const rest = cfg?.restUrl || '';
  return rest.replace(/\/wp-json\/.*$/, '/wp-json');
}

export function usePluginFiles(): { files: PluginFileEntry[]; loading: boolean; error: string | null } {
  const [files, setFiles] = React.useState<PluginFileEntry[]>([]);
  const [loading, setLoading] = React.useState(true);
  const [error, setError] = React.useState<string | null>(null);

  React.useEffect(() => {
    if (isHandoffLocked() || !fileEditorEnabled()) {
      setLoading(false);
      return;
    }
    let cancelled = false;
    const root = restRoot();
    const cfg = window.wposConfig ?? window.wpchatNext;
    if (!root) {
      setError(translate('errors.restEndpointUnavailable'));
      setLoading(false);
      return;
    }
    fetch(`${root}/${REST_NS_EWB_V2}/file-editor/tree`, {
      headers: { 'X-WP-Nonce': cfg?.nonce || '' },
      credentials: 'same-origin',
    })
      .then(async (r) => {
        if (r.status === 401 || r.status === 403) {
          /* A host with DISALLOW_FILE_EDIT refuses administrators too —
             tell them that, not that they lack a role they have. */
          const body: { code?: string } = await r.json().catch(() => ({}));
          throw new Error(body.code === 'file_edit_disabled'
            ? translate('errors.pluginFiles.editingDisabled')
            : translate('errors.pluginFiles.adminOnly'));
        }
        return r.ok ? r.json() : Promise.reject(new Error(`HTTP ${r.status}`));
      })
      .then((data: { tree?: TreeNode[] }) => {
        if (cancelled) return;
        const out: PluginFileEntry[] = [];
        flatten(data.tree || [], out);
        out.sort((a, b) => a.path.localeCompare(b.path));
        setFiles(out);
      })
      .catch((e) => { if (!cancelled) setError(String(e?.message || e)); })
      .finally(() => { if (!cancelled) setLoading(false); });
    return () => { cancelled = true; };
  }, []);

  return { files, loading, error };
}
