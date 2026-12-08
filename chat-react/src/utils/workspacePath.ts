/**
 * Workspace path / artifact-type helpers.
 *
 * Used by ArtifactPanel + chat message renderer to:
 *   - Decide which renderer (markdown / html / image / code / pdf / csv / text / unknown)
 *     to use for a given workspace file.
 *   - Build the backend serve URL.
 *   - Detect `/workspace/...` mentions inside chat text so we can surface
 *     them as clickable links that open the artifact viewer.
 */

export type ArtifactKind =
  | 'markdown'
  | 'html'
  | 'image'
  | 'code'
  | 'pdf'
  | 'csv'
  | 'text'
  | 'unknown';

export interface ArtifactFile {
  /** Workspace-relative path, e.g. `site-assessment.md` or `widgets/foo/template.html`. */
  path: string;
  /** Display name (defaults to basename of path). */
  name?: string;
  /** Optional mime hint from the backend tree response. */
  mimeType?: string;
  /** Bump to force a re-fetch / re-render without mutating path. */
  reloadKey?: number;
}

const CODE_LANG_BY_EXT: Record<string, string> = {
  js: 'javascript',
  mjs: 'javascript',
  cjs: 'javascript',
  jsx: 'javascript',
  ts: 'typescript',
  tsx: 'typescript',
  json: 'json',
  css: 'css',
  scss: 'scss',
  sass: 'scss',
  less: 'less',
  html: 'html',
  htm: 'html',
  xml: 'xml',
  svg: 'xml',
  yaml: 'yaml',
  yml: 'yaml',
  toml: 'toml',
  ini: 'ini',
  php: 'php',
  py: 'python',
  rb: 'ruby',
  go: 'go',
  rs: 'rust',
  sh: 'bash',
  bash: 'bash',
  zsh: 'bash',
  sql: 'sql',
  twig: 'twig',
  vue: 'xml',
};

const IMAGE_EXTS = new Set(['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'ico', 'bmp', 'avif']);
const TEXT_EXTS = new Set(['txt', 'log', 'env', 'gitignore', 'license', 'readme']);

export function getExtension(path: string): string {
  const dot = path.lastIndexOf('.');
  const slash = Math.max(path.lastIndexOf('/'), path.lastIndexOf('\\'));
  if (dot <= slash) return '';
  return path.slice(dot + 1).toLowerCase();
}

export function basename(path: string): string {
  const slash = Math.max(path.lastIndexOf('/'), path.lastIndexOf('\\'));
  return slash >= 0 ? path.slice(slash + 1) : path;
}

export function classifyArtifact(path: string, mimeType?: string): { kind: ArtifactKind; language?: string } {
  const ext = getExtension(path);

  if (ext === 'md' || ext === 'markdown' || mimeType === 'text/markdown') {
    return { kind: 'markdown' };
  }
  if (ext === 'html' || ext === 'htm') {
    return { kind: 'html' };
  }
  if (ext === 'pdf' || mimeType === 'application/pdf') {
    return { kind: 'pdf' };
  }
  if (ext === 'csv' || mimeType === 'text/csv') {
    return { kind: 'csv' };
  }
  if (IMAGE_EXTS.has(ext) || (mimeType && mimeType.startsWith('image/'))) {
    return { kind: 'image' };
  }
  if (CODE_LANG_BY_EXT[ext]) {
    return { kind: 'code', language: CODE_LANG_BY_EXT[ext] };
  }
  if (TEXT_EXTS.has(ext) || (mimeType && mimeType.startsWith('text/'))) {
    return { kind: 'text' };
  }
  return { kind: 'unknown' };
}

/**
 * Normalize a filesystem path once at the viewer boundary. Relative paths are
 * already canonical: `workspace/report.md` names a real folder. Only an
 * absolute `/workspace/` prefix denotes the executor's mount point. The result
 * can safely pass through another viewer/URL helper without losing a folder.
 * Markdown's optional bare `workspace/` prefix is handled by parseWorkspaceHref.
 */
export function normalizeWorkspaceFilePath(path: string): string {
  return path.replace(/^\/+workspace(?:\/+|$)/, '').replace(/^\/+/, '');
}

/**
 * Build the backend serve URL for a workspace-relative file or absolute
 * /workspace path. Returns '' if config missing.
 *
 * `siteId` overrides the current session's site — required when serving a file
 * that belongs to a DIFFERENT site on the same account (e.g. a bug recording on
 * a support ticket filed from another site). The serve endpoint is strictly
 * site-scoped, so using the viewer's site_id for a cross-site file 404s.
 */
export function getArtifactServeUrl(path: string, siteId?: string): string {
  // Pass-through for absolute URLs — used when the artifact lives
  // outside the workspace tree (e.g. WP Media Library uploads served
  // from `/wp-content/uploads/...` on the local WP host).
  if (/^https?:\/\//i.test(path)) return path;
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const config = (window as any).wposConfig ?? (window as any).wpchatNext;
  const serveSiteId = siteId || config?.siteId;
  if (!config?.apiUrl || !serveSiteId) return '';
  const cleaned = normalizeWorkspaceFilePath(path);
  if (!cleaned) return '';
  // Encode each path segment but preserve slashes for nested files.
  const safe = cleaned.split('/').map(encodeURIComponent).join('/');
  return `${config.apiUrl}/upload/serve/${serveSiteId}/${safe}`;
}

/* Folders and files the backend's serve endpoint always refuses (mirror of
   PROTECTED_NAMES in backend src/utils/workspaceFileAccess.js). Skills
   live in .claude/skills/, so a reply linking a SKILL.md opened a tab that
   could only say "Failed to load this file". Such a path is shown as text. */
const PROTECTED_NAMES = [
  /^\.wpos/i, /^\.claude$/i, /^\.codex$/i, /^\.git/i, /^\.ssh$/i, /^\.google-workspace-mcp/i,
  /^\.mcp(\..+)?\.json$/i, /^\.env/i, /^\.npmrc$/i, /^\.netrc$/i, /^\.yarnrc/i, /^\.pypirc$/i,
  /^\.pgpass$/i, /^\.htpasswd$/i, /^\.aws$/i, /^\.azure$/i, /^\.config$/i, /^\.docker$/i,
  /^\.kube$/i, /^\.gnupg$/i, /^id_(rsa|dsa|ecdsa|ed25519)/i,
];

/** True when the backend will refuse to serve this workspace path. */
export function isProtectedWorkspacePath(path: string): boolean {
  return normalizeWorkspaceFilePath(path).split('/').some((seg) => PROTECTED_NAMES.some((re) => re.test(seg)));
}

/** Validate an already-decoded relative path carried by rendered HTML. */
export function validateWorkspaceFilePath(path: string | null): string | null {
  if (!path || /[\\\u0000-\u001f\u007f]/.test(path)) return null;
  const segments = path.split('/');
  if (segments.some((segment) => !segment || segment === '.' || segment === '..')) return null;
  if (isProtectedWorkspacePath(path)) return null;
  return path;
}

/**
 * Resolve the href of an explicit Markdown link (`[report](/workspace/foo.md)`)
 * to a workspace-relative path, or null if it is not a usable workspace link.
 *
 * Only a leading `/workspace/` or `workspace/` qualifies — never an absolute or
 * protocol-relative URL. Query/fragment are dropped, and each segment is
 * percent-decoded exactly once (`site%20audit.md` → `site audit.md`); the serve
 * URL re-encodes it. Traversal (`.`/`..`), empty segments, encoded separators
 * and control characters are rejected rather than guessed at.
 */
export function parseWorkspaceHref(href: string): string | null {
  if (typeof href !== 'string') return null;
  const m = /^\/?workspace\/([^?#]*)/.exec(href);
  if (!m) return null;
  const segments: string[] = [];
  for (const raw of m[1].split('/')) {
    let seg: string;
    try {
      seg = decodeURIComponent(raw);
    } catch {
      return null;
    }
    if (!seg || seg === '.' || seg === '..' || /[\\/\u0000-\u001f\u007f]/.test(seg)) return null;
    segments.push(seg);
  }
  const path = segments.join('/');
  return isProtectedWorkspacePath(path) ? null : path;
}

/**
 * Match `/workspace/foo/bar.ext`, `workspace/foo/bar.ext`, or any
 * `<word>/<word>.<ext>` that looks like a relative artifact path.
 *
 * We prefer the explicit `/workspace/...` form because that's what
 * Claude's tool wrappers emit; bare relative paths are ambiguous.
 */
const WORKSPACE_PATH_RE = /(^|[\s(`"'])(\/?workspace\/[A-Za-z0-9_./-]+\.[A-Za-z0-9]{1,8})(?=[\s)`"',.;!?]|$)/g;

export interface WorkspaceMention {
  /** Index of the match in the source text. */
  start: number;
  end: number;
  /** Full match including any leading whitespace separator. */
  raw: string;
  /** Workspace-relative path with `/workspace/` prefix stripped. */
  path: string;
}

export function findWorkspaceMentions(text: string): WorkspaceMention[] {
  if (!text || typeof text !== 'string') return [];
  WORKSPACE_PATH_RE.lastIndex = 0;
  const out: WorkspaceMention[] = [];
  let m: RegExpExecArray | null;
  while ((m = WORKSPACE_PATH_RE.exec(text)) !== null) {
    const matched = m[2];
    const stripped = matched.replace(/^\/?workspace\//, '');
    if (!stripped) continue;
    out.push({
      start: m.index + (m[1] ? m[1].length : 0),
      end: m.index + (m[1] ? m[1].length : 0) + matched.length,
      raw: matched,
      path: stripped,
    });
  }
  return out;
}
