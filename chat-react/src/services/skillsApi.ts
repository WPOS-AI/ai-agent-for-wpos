/**
 * Typed client for /wpcursor/v1/skills/* routes.
 *
 * The plugin forwards to backend /api/skills/* with a JWT minted via
 * /api/license/token (server-side, cached). Browser auth is the standard
 * X-WP-Nonce that every wpcursor/v1 route uses.
 *
 * On-disk model:
 *   <workspace>/.claude/skills/<name>/SKILL.md          (canonical entry point)
 *   <workspace>/.claude/skills/<name>/<other files…>    (scripts, references, JSON)
 *
 * Names are kebab-case (matches the on-disk folder name AND the URL slug):
 *   /^[a-z0-9][a-z0-9-]{0,63}$/
 *
 * Built-in skills (those that ship in backend/src/skills/) are read-only.
 * The backend returns 403 on any write/create/delete; use `duplicate` to
 * make an editable copy.
 */

import { wpRestFetch, ApiError } from './api';

export const SKILL_NAME_RE = /^[a-z0-9][a-z0-9-]{0,63}$/;

/**
 * Retry transient failures with capped exponential backoff. Opening the skill
 * viewer fires three reads at once (detail + file list + SKILL.md), which can
 * trip the backend rate limiter and surface a bare "Request failed" (429) even
 * though the content is fine. Retrying the burst lets it recover silently.
 * Only retries 429 / 503 / network-timeout — never 4xx like 403/404/409.
 */
async function withRetry<T>(fn: () => Promise<T>, retries = 3): Promise<T> {
  for (let attempt = 0; ; attempt++) {
    try {
      return await fn();
    } catch (e) {
      const status = e instanceof ApiError ? e.status : 0; // 0 = network/timeout
      const transient = status === 429 || status === 503 || status === 0;
      if (!transient || attempt >= retries) throw e;
      // 300ms, 600ms, 1200ms (+ jitter) — spaced enough to clear a rate-limit window.
      const delay = 300 * 2 ** attempt + Math.floor(Math.random() * 200);
      await new Promise((r) => setTimeout(r, delay));
    }
  }
}

/**
 * Filename rule for files inside a skill folder. Letters/digits/dot/dash/
 * underscore, must not start with a dot, no slashes (v1: flat creation only).
 * Backend re-validates with the same regex.
 */
export const FILE_NAME_RE = /^[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}$/;

export const SKILL_FILE = 'SKILL.md';

export type SkillOrigin = 'builtin' | 'user' | 'workspace';

export interface SkillListEntry {
  name: string;
  description: string;
  /** SKILL.md `category:` frontmatter; empty/absent when the skill has none. */
  category?: string;
  origin: SkillOrigin;
  /** ISO-8601 UTC string */
  mtime: string;
  size: number;
}

export interface SkillDetail {
  name: string;
  /** Full SKILL.md including the frontmatter block. */
  body: string;
  /** Parsed top-level frontmatter keys (pass-through, may contain unknowns). */
  frontmatter: Record<string, string>;
  /** Body with frontmatter stripped — for display only. */
  markdown: string;
  origin: SkillOrigin;
  mtime: string;
  /** Total files in the skill folder (recursive). */
  fileCount?: number;
}

export interface SkillFileEntry {
  /** Forward-slash path relative to the skill folder, e.g. "references/style.md". */
  path: string;
  size: number;
  mtime: string;
}

export type SkillFileDetail =
  | {
      path: string;
      encoding: 'utf-8';
      body: string;
      size: number;
      mtime: string;
    }
  | {
      path: string;
      encoding: 'binary';
      size: number;
      mtime: string;
    };

export const skillsApi = {
  list(): Promise<{ skills: SkillListEntry[] }> {
    return withRetry(() => wpRestFetch<{ skills: SkillListEntry[] }>('/skills'));
  },

  get(name: string): Promise<SkillDetail> {
    if (!SKILL_NAME_RE.test(name)) {
      return Promise.reject(new Error('Invalid skill name'));
    }
    return withRetry(() => wpRestFetch<SkillDetail>(`/skills/${encodeURIComponent(name)}`));
  },

  /** Create a new skill. Throws on 409 if already exists. */
  create(name: string, body: string): Promise<{ name: string; origin: SkillOrigin; mtime: string }> {
    return wpRestFetch('/skills', {
      method: 'POST',
      body: JSON.stringify({ name, body }),
    });
  },

  /** Overwrite SKILL.md. 403 for builtins. POST → plugin proxy → backend PUT. */
  update(name: string, body: string): Promise<{ name: string; origin: SkillOrigin; mtime: string }> {
    return wpRestFetch('/skills-update', {
      method: 'POST',
      body: JSON.stringify({ name, body }),
    });
  },

  /** Delete a user-origin skill. 403 for builtins. */
  delete(name: string): Promise<{ success: true }> {
    return wpRestFetch('/skills-delete', {
      method: 'POST',
      body: JSON.stringify({ name }),
    });
  },

  /**
   * Duplicate any skill (builtin or user) into a fresh "<base>-copy[-N]"
   * folder. The new skill is always user-origin. Server picks the final
   * name to avoid collisions — read it from the response.
   */
  duplicate(name: string): Promise<{ name: string; origin: SkillOrigin; mtime: string }> {
    if (!SKILL_NAME_RE.test(name)) {
      return Promise.reject(new Error('Invalid skill name'));
    }
    return wpRestFetch(`/skills/${encodeURIComponent(name)}/duplicate`, {
      method: 'POST',
      body: JSON.stringify({}),
    });
  },

  // ---- File-level ----

  /** List every file in a skill folder (SKILL.md first). */
  listFiles(name: string): Promise<{ files: SkillFileEntry[] }> {
    if (!SKILL_NAME_RE.test(name)) {
      return Promise.reject(new Error('Invalid skill name'));
    }
    return withRetry(() => wpRestFetch<{ files: SkillFileEntry[] }>(
      `/skills/${encodeURIComponent(name)}/files`,
    ));
  },

  /**
   * Read one file from a skill folder. Binary files return without `body`
   * and with `encoding: 'binary'` — the caller should render a stub.
   */
  getFile(name: string, relPath: string): Promise<SkillFileDetail> {
    if (!SKILL_NAME_RE.test(name)) {
      return Promise.reject(new Error('Invalid skill name'));
    }
    if (!relPath) {
      return Promise.reject(new Error('path required'));
    }
    return withRetry(() => wpRestFetch<SkillFileDetail>(
      `/skills/${encodeURIComponent(name)}/file?path=${encodeURIComponent(relPath)}`,
    ));
  },

  /** Overwrite a file. 403 on builtins. 404 if missing — use createFile. */
  writeFile(
    name: string,
    relPath: string,
    body: string,
  ): Promise<{ path: string; mtime: string; size: number }> {
    return wpRestFetch(`/skills/${encodeURIComponent(name)}/file-write`, {
      method: 'POST',
      body: JSON.stringify({ path: relPath, body }),
    });
  },

  /** Create a new file at the skill root (no subdirs in v1). 409 if exists. */
  createFile(
    name: string,
    relPath: string,
    body: string,
  ): Promise<{ path: string; mtime: string; size: number }> {
    return wpRestFetch(`/skills/${encodeURIComponent(name)}/file-create`, {
      method: 'POST',
      body: JSON.stringify({ path: relPath, body }),
    });
  },

  /** Delete a file (not SKILL.md). 403 on builtins. */
  deleteFile(name: string, relPath: string): Promise<{ success: true }> {
    return wpRestFetch(`/skills/${encodeURIComponent(name)}/file-delete`, {
      method: 'POST',
      body: JSON.stringify({ path: relPath }),
    });
  },
};

/**
 * Minimal SKILL.md template for the "+ New skill" form. The agent reads
 * the `name` + `description` frontmatter keys to decide when to invoke
 * a skill; the markdown body becomes the skill's instructions.
 */
export function buildSkillTemplate(name: string): string {
  return [
    '---',
    `name: ${name}`,
    'description: |',
    `  Short, one-paragraph summary of when the agent should use this skill.`,
    `  Mention concrete trigger phrases the user will type.`,
    '---',
    '',
    `# ${name}`,
    '',
    'Instructions for the agent go here. Write what you want Claude to do',
    'whenever a user message matches the description above.',
    '',
    '## Steps',
    '',
    '1. First step',
    '2. Second step',
    '',
  ].join('\n');
}

/** Empty starter for a new sibling file. */
export function buildFileTemplate(filename: string): string {
  return `# ${filename}\n\nNotes / instructions for ${filename}.\n`;
}
