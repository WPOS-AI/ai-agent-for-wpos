import * as React from 'react';
import { useWorkspaceFiles } from './useWorkspaceFiles';
import type { WorkspaceFileNode } from '../services/api';
import { getArtifactServeUrl } from '../utils/workspacePath';
import { buildDesignSystem, type DesignSystem, type WpDesignSystem } from '../utils/designSystem/designSystem';
import { parseBrandKitMd, type ParsedBrandKitMd } from '../utils/designSystem/brandKitMd';
import { REST_NS_EWB_V2 } from '../constants/legacyProtocol';

/**
 * The Design System's data, from everything that can describe the brand:
 *
 *  - the plugin's `wpcursor-ewb/v2/design-system` route (theme.json and Global
 *    Styles, the Elementor kit, the editor palette, the plugin's tokens, the
 *    site's logo and icon),
 *  - `brand-kit.md` in the agent's workspace, for the logo files, icons and
 *    change log only (tokens.css is not read).
 *
 * The three are independent: any can be missing or fail without hiding what
 * the others found. `error` is set only for the WordPress call, because a
 * workspace without those files is the normal state of a new site.
 *
 * A module-level copy of the last WordPress answer is shown straight away on a
 * re-mount (panel switch) and refreshed in the background.
 */

export type DesignSystemStatus = 'loading' | 'ready';

/** Why the WordPress read failed, in terms the panel can say plainly. */
export type DesignSystemErrorKind = 'forbidden' | 'timeout' | 'invalid' | 'network' | 'config' | 'http';
export interface DesignSystemError { kind: DesignSystemErrorKind; status?: number }

export class DesignSystemFetchError extends Error {
  constructor(readonly kind: DesignSystemErrorKind, readonly status?: number) {
    super(status ? `${kind} ${status}` : kind);
  }
}

export interface UseDesignSystem {
  kit: DesignSystem;
  status: DesignSystemStatus;
  /** Why the WordPress read failed, or null. */
  error: DesignSystemError | null;
  files: { brandKitMd: string | null };
  /** Workspace files left unread because they are too large to be a brand guide. */
  skipped: string[];
  reload: () => void;
}

const FILE_NAMES = { brandKitMd: 'brand-kit.md' } as const;

/* Neither read may hang the panel: a slow WordPress or backend ends as an error
   with a Retry, not an endless "Reading your brand…". WordPress gets a long
   allowance because on a cold or busy site the request queues behind the admin
   page's own calls (seen: 58 s). A brand guide is a short text file, so a
   bigger one is not read (it would only be parsed for nothing). */
const WP_TIMEOUT_MS = 45_000;
/** While the panel is open and visible, WordPress is asked again this often (and when the window regains focus). */
export const POLL_MS = 20_000;
const FILE_TIMEOUT_MS = 15_000;
const MAX_FILE_CHARS = 500_000;

/* Folders whose files are not the site's own: dependencies, user uploads (an
   extracted zip can hold any project's tokens.css) and hidden tool folders. */
const IGNORED_DIRS = new Set(['node_modules', 'uploads', 'vendor']);

let wpCache: WpDesignSystem | null = null;

/** Forget the remembered WordPress answer (tests; a site switch). */
export function clearDesignSystemCache(): void {
  wpCache = null;
}

function getRestBase(): string | null {
  const cfg = window.wposConfig ?? window.wpchatNext;
  if (!cfg?.restUrl) return null;
  return cfg.restUrl.replace(/\/wp-json\/.*$/, '/wp-json');
}

function getNonce(): string {
  const cfg = window.wposConfig ?? window.wpchatNext;
  return cfg?.nonce || '';
}

export async function fetchWpDesignSystem(timeoutMs = WP_TIMEOUT_MS): Promise<WpDesignSystem> {
  const base = getRestBase();
  if (!base) throw new DesignSystemFetchError('config');
  const ctl = new AbortController();
  const timer = setTimeout(() => ctl.abort(), timeoutMs);
  try {
    const res = await fetch(`${base}/${REST_NS_EWB_V2}/design-system`, {
      headers: { 'X-WP-Nonce': getNonce() },
      credentials: 'same-origin',
      signal: ctl.signal,
    });
    if (res.status === 401 || res.status === 403) throw new DesignSystemFetchError('forbidden', res.status);
    if (!res.ok) throw new DesignSystemFetchError('http', res.status);
    let data: unknown;
    try {
      data = await res.json();
    } catch (e) {
      if (ctl.signal.aborted) throw e;
      throw new DesignSystemFetchError('invalid');
    }
    if (!data || typeof data !== 'object' || !Array.isArray((data as { colors?: unknown }).colors)) throw new DesignSystemFetchError('invalid');
    return data as WpDesignSystem;
  } catch (e) {
    if (e instanceof DesignSystemFetchError) throw e;
    throw new DesignSystemFetchError(ctl.signal.aborted ? 'timeout' : 'network');
  } finally {
    clearTimeout(timer);
  }
}

/**
 * The shallowest file with this name, so a copy in a build folder never beats
 * the root one. Dependency, upload and hidden folders are not searched: a
 * tokens.css inside an extracted zip is somebody else's project, not this site's.
 */
export function findWorkspaceFile(tree: WorkspaceFileNode[], name: string): string | null {
  let best: { path: string; depth: number } | null = null;
  const walk = (nodes: WorkspaceFileNode[]) => {
    for (const n of nodes) {
      if (n.type === 'file' && n.name.toLowerCase() === name) {
        const depth = n.path.split('/').filter(Boolean).length;
        if (!best || depth < best.depth) best = { path: n.path, depth };
      }
      const skip = n.type === 'directory' && (IGNORED_DIRS.has(n.name.toLowerCase()) || n.name.startsWith('.'));
      if (n.children && !skip) walk(n.children);
    }
  };
  walk(tree);
  return (best as { path: string } | null)?.path ?? null;
}

/** A path written in brand-kit.md, made loadable. */
export function resolveAsset(mdPath: string, path: string): string | null {
  const p = path.trim();
  if (/^https?:\/\//i.test(p)) return p;
  if (/^(?:data|javascript|file):/i.test(p)) return null;
  if (p.startsWith('/')) return `${window.location.origin}${p}`;
  const dir = mdPath.includes('/') ? mdPath.slice(0, mdPath.lastIndexOf('/') + 1) : '';
  const segments: string[] = [];
  for (const seg of `${dir}${p}`.split('/')) {
    if (seg === '..') segments.pop();
    else if (seg && seg !== '.') segments.push(seg);
  }
  return getArtifactServeUrl(segments.join('/')) || null;
}

interface FileRead { text: string | null; tooLarge: boolean }

async function fetchText(path: string): Promise<FileRead> {
  const url = getArtifactServeUrl(path);
  if (!url) return { text: null, tooLarge: false };
  const ctl = new AbortController();
  const timer = setTimeout(() => ctl.abort(), FILE_TIMEOUT_MS);
  try {
    const res = await fetch(url, { signal: ctl.signal });
    if (!res.ok) return { text: null, tooLarge: false };
    const declared = Number(res.headers?.get?.('content-length'));
    if (declared > MAX_FILE_CHARS) return { text: null, tooLarge: true };
    const text = await res.text();
    return text.length > MAX_FILE_CHARS ? { text: null, tooLarge: true } : { text, tooLarge: false };
  } catch {
    return { text: null, tooLarge: false };
  } finally {
    clearTimeout(timer);
  }
}

/** A cheap fingerprint of a file's node, so a rewrite re-reads it. */
function fingerprint(tree: WorkspaceFileNode[], path: string | null): string {
  if (!path) return '';
  let found = '';
  const walk = (nodes: WorkspaceFileNode[]) => {
    for (const n of nodes) {
      if (n.path === path) found = `${n.path}:${n.size ?? 0}`;
      if (n.children) walk(n.children);
    }
  };
  walk(tree);
  return found || path;
}

export function useDesignSystem(): UseDesignSystem {
  /* The listing is not waited for: it comes from the agent backend, which can be
     slow or unreachable, and the WordPress data must not hang behind it. The kit
     simply gains the workspace files when the listing arrives. */
  const { files: tree } = useWorkspaceFiles();

  const [wp, setWp] = React.useState<WpDesignSystem | null>(wpCache);
  const [wpLoaded, setWpLoaded] = React.useState(wpCache !== null);
  const [error, setError] = React.useState<DesignSystemError | null>(null);
  const [skipped, setSkipped] = React.useState<string[]>([]);
  const [md, setMd] = React.useState<ParsedBrandKitMd | null>(null);
  const [filesLoaded, setFilesLoaded] = React.useState(false);
  const [nonce, setNonce] = React.useState(0);

  const mdPath = React.useMemo(() => findWorkspaceFile(tree, FILE_NAMES.brandKitMd), [tree]);
  const mdKey = fingerprint(tree, mdPath);

  React.useEffect(() => {
    let cancelled = false;
    setError(null);
    fetchWpDesignSystem()
      .then((data) => {
        if (cancelled) return;
        wpCache = data;
        setWp(data);
        setWpLoaded(true);
      })
      .catch((e: unknown) => {
        if (cancelled) return;
        setError(e instanceof DesignSystemFetchError ? { kind: e.kind, status: e.status } : { kind: 'network' });
        setWpLoaded(true);
      });
    return () => { cancelled = true; };
  }, [nonce]);

  React.useEffect(() => {
    let cancelled = false;
    (async () => {
      const guide = mdPath ? await fetchText(mdPath) : { text: null, tooLarge: false };
      if (cancelled) return;
      setMd(guide.text === null ? null : parseBrandKitMd(guide.text));
      setSkipped(guide.tooLarge ? [FILE_NAMES.brandKitMd] : []);
      setFilesLoaded(true);
    })();
    return () => { cancelled = true; };
    // The key, not the path: rewriting a file in place changes its size.
  }, [mdKey, mdPath, nonce]);

  const kit = React.useMemo(
    () => buildDesignSystem({ wp, md, resolveAsset: (p) => resolveAsset(mdPath ?? '', p) }),
    [wp, md, mdPath],
  );

  const reload = React.useCallback(() => setNonce((n) => n + 1), []);

  /* A quiet re-read, so a change made while the panel is open shows up without
     reopening it. It never flashes a loading or error state; a failed poll keeps
     what is shown, and a successful one clears an earlier error. */
  const refreshQuietly = React.useCallback(() => {
    fetchWpDesignSystem().then((data) => {
      wpCache = data;
      setWp((prev) => (JSON.stringify(prev) === JSON.stringify(data) ? prev : data));
      setError(null);
    }).catch(() => { /* keep what is shown */ });
  }, []);
  React.useEffect(() => {
    if (!wpLoaded) return;
    const tick = () => { if (document.visibilityState === 'visible') refreshQuietly(); };
    const id = window.setInterval(tick, POLL_MS);
    window.addEventListener('focus', tick);
    return () => { window.clearInterval(id); window.removeEventListener('focus', tick); };
  }, [wpLoaded, refreshQuietly]);

  return {
    kit,
    status: wpLoaded && filesLoaded ? 'ready' : 'loading',
    error,
    files: { brandKitMd: mdPath },
    skipped,
    reload,
  };
}
