/**
 * Tool-result image helpers.
 *
 * Screenshot tools (`mcp__playwright__browser_take_screenshot`, the
 * browser-runner's `tools.screenshot()`, …) answer with the picture itself —
 * an `image` content block next to the text summary. Everything downstream of
 * the WS boundary treats a tool result as a plain string, so the text block is
 * all that used to survive; the tool tag showed `[Screenshot of viewport](audit-home.jpeg)`
 * and nothing else. These helpers recover the image so ToolUseDisplay can show
 * it inline in the result pane.
 *
 * Two sources, in preference order:
 *   1. Image bytes carried by the result (base64 → data URL). Exact, and works
 *      for screenshots that never touch the workspace — @playwright/mcp writes
 *      them to its own temp output dir, not to ours.
 *   2. A workspace file the tool wrote, named by its input (`filename` / `path`)
 *      or linked from the result markdown. Served through /upload/serve.
 */

import { getArtifactServeUrl } from './workspacePath';

/** Extensions we are willing to render inline as an <img>. */
const INLINE_IMAGE_EXT_RE = /\.(png|jpe?g|webp|gif|avif|bmp)$/i;

/** Raw shapes an image can arrive in, across the CLI and backend paths. */
type RawImageBlock =
  | string
  | {
      type?: string;
      data?: string;
      media_type?: string;
      mediaType?: string;
      /** MCP servers spell it this way; the CLI usually normalises it away. */
      mimeType?: string;
      source?: { type?: string; data?: string; media_type?: string; mimeType?: string; url?: string };
    };

/** Build a `data:` URL from a base64 payload, defaulting to PNG. */
function toDataUrl(data: string, mediaType?: string): string {
  if (/^(data:|https?:)/i.test(data)) return data;
  return `data:${mediaType || 'image/png'};base64,${data}`;
}

/** Normalise ONE raw image block into a renderable URL, or '' if it isn't one. */
function normalizeImageBlock(block: RawImageBlock): string {
  if (!block) return '';
  if (typeof block === 'string') {
    return /^(data:image\/|https?:)/i.test(block) ? block : '';
  }
  // Anthropic content block: { type: 'image', source: { type: 'base64', media_type, data } }
  const src = block.source;
  if (src) {
    if (src.url) return src.url;
    if (src.data) return toDataUrl(src.data, src.media_type || src.mimeType);
  }
  if (block.data) return toDataUrl(block.data, block.media_type || block.mediaType || block.mimeType);
  return '';
}

/**
 * Pull renderable image URLs out of a tool-result payload. Accepts either the
 * raw `content` array from a CLI tool_result block or an `images` array the
 * backend forwarded alongside the text.
 */
export function extractResultImages(content: unknown): string[] {
  if (!Array.isArray(content)) return [];
  const out: string[] = [];
  for (const block of content as RawImageBlock[]) {
    // Skip the text half of a mixed content array.
    if (block && typeof block === 'object' && block.type && block.type !== 'image') continue;
    const url = normalizeImageBlock(block);
    if (url) out.push(url);
  }
  return out;
}

/**
 * Fallback for tools that SAVE an image into the workspace rather than
 * returning its bytes. Collects candidate paths from the tool input and from
 * markdown links in the result body, then maps them to serve URLs.
 *
 * Returns [] for non-image tools, so callers can use it unconditionally.
 */
export function findResultImagePaths(
  input: Record<string, unknown> | undefined,
  result: string | undefined,
): string[] {
  const candidates: string[] = [];

  for (const key of ['filename', 'path', 'file', 'output', 'outputPath', 'output_path']) {
    const value = input?.[key];
    if (typeof value === 'string' && INLINE_IMAGE_EXT_RE.test(value)) candidates.push(value);
  }

  // Markdown links in the result body: `[Screenshot of viewport](foo.jpeg)`.
  //
  // Plain links only. An EMBED (`![alt](url)`) is already rendered full size in
  // the chat body by Message.tsx, which scans every tool result for them, so
  // matching those here would show the same picture twice: once inline and
  // once as a thumbnail in the tool card. The leading-character capture does
  // the excluding, since lookbehind is the only alternative.
  if (result) {
    // The `!` that makes a link an embed sits before the OPENING bracket, so
    // the whole link has to be matched to tell the two apart.
    const linkRe = /(^|[^!])\[[^\]]*\]\(([^)\s]+?\.(?:png|jpe?g|webp|gif|avif|bmp))\)/gi;
    let m: RegExpExecArray | null;
    while ((m = linkRe.exec(result)) !== null) candidates.push(m[2]);
  }

  const seen = new Set<string>();
  const urls: string[] = [];
  for (const raw of candidates) {
    const key = raw.trim();
    if (!key || seen.has(key)) continue;
    seen.add(key);
    // Tool output can use the legacy bare `workspace/` mount prefix. Resolve
    // that raw spelling here; downstream file/viewer paths are relative and
    // must preserve a real folder named workspace.
    const url = getArtifactServeUrl(key.replace(/^workspace\/+/, ''));
    if (url) urls.push(url);
  }
  return urls;
}

/** True when the tool is one whose whole point is producing a picture. */
export function isScreenshotTool(name: string, displayName?: string): boolean {
  const s = `${name} ${displayName || ''}`.toLowerCase();
  return s.includes('screenshot') || s.includes('screen_shot');
}
