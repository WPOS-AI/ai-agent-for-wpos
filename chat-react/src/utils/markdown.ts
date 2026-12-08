import { marked } from 'marked';
import DOMPurify from 'dompurify';
import hljs from 'highlight.js/lib/core';
import { getArtifactServeUrl, isProtectedWorkspacePath, parseWorkspaceHref } from './workspacePath';
import { t as translate } from '../i18n';

// Register common languages (tree-shakeable — only these ship in the bundle)
import javascript from 'highlight.js/lib/languages/javascript';
import typescript from 'highlight.js/lib/languages/typescript';
import xml from 'highlight.js/lib/languages/xml';
import css from 'highlight.js/lib/languages/css';
import php from 'highlight.js/lib/languages/php';
import json from 'highlight.js/lib/languages/json';
import bash from 'highlight.js/lib/languages/bash';
import python from 'highlight.js/lib/languages/python';
import sql from 'highlight.js/lib/languages/sql';
import markdown from 'highlight.js/lib/languages/markdown';
import yaml from 'highlight.js/lib/languages/yaml';
import diff from 'highlight.js/lib/languages/diff';

hljs.registerLanguage('javascript', javascript);
hljs.registerLanguage('js', javascript);
hljs.registerLanguage('jsx', javascript);
hljs.registerLanguage('typescript', typescript);
hljs.registerLanguage('ts', typescript);
hljs.registerLanguage('tsx', typescript);
hljs.registerLanguage('html', xml);
hljs.registerLanguage('xml', xml);
hljs.registerLanguage('svg', xml);
hljs.registerLanguage('vue', xml);
hljs.registerLanguage('svelte', xml);
hljs.registerLanguage('css', css);
hljs.registerLanguage('scss', css);
hljs.registerLanguage('php', php);
hljs.registerLanguage('json', json);
hljs.registerLanguage('bash', bash);
hljs.registerLanguage('sh', bash);
hljs.registerLanguage('shell', bash);
hljs.registerLanguage('zsh', bash);
hljs.registerLanguage('python', python);
hljs.registerLanguage('py', python);
hljs.registerLanguage('sql', sql);
hljs.registerLanguage('markdown', markdown);
hljs.registerLanguage('md', markdown);
hljs.registerLanguage('yaml', yaml);
hljs.registerLanguage('yml', yaml);
hljs.registerLanguage('diff', diff);

// Configure marked
marked.setOptions({
  breaks: true,
  gfm: true,
});

// Custom renderer
const renderer = new marked.Renderer();

const escapeAttr = (s: string): string =>
  s.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

renderer.link = function (href: string, title: string | null | undefined, text: string): string {
  const titleAttr = title ? ` title="${title}"` : '';
  // Explicit workspace artifact link, e.g. `[Full audit report](/workspace/report.md)`.
  // It is root-relative, so as an ordinary link it would resolve against the WP
  // site (404). Tag it with data-workspace-path so Message.tsx opens the
  // artifact viewer; the href is the backend serve URL so a modified click or
  // "open in new tab" still reaches the real file. A workspace href that fails
  // validation (traversal, bad encoding) renders as its label only.
  if (/^\/?workspace\//.test(href)) {
    const path = parseWorkspaceHref(href);
    if (!path) return text;
    const serveUrl = getArtifactServeUrl(path);
    const hrefAttr = serveUrl ? ` href="${escapeAttr(serveUrl)}" target="_blank" rel="noopener noreferrer"` : '';
    return `<a${hrefAttr} class="markdown-link" data-workspace-path="${escapeAttr(path)}"${titleAttr}>${text}</a>`;
  }
  return `<a href="${href}" class="markdown-link" target="_blank" rel="noopener noreferrer"${titleAttr}>${text}</a>`;
};

renderer.code = function (code: string, infostring: string | undefined): string {
  const language = (infostring || '').toLowerCase();
  // Empty/whitespace-only fenced blocks render as a bare black box with just a
  // "Copy" button (seen mid-stream, or from a stray unterminated ``` fence).
  // Suppress the wrapper entirely when there's nothing to show.
  if (!code || !code.trim()) return '';
  let highlighted: string;
  try {
    if (language && hljs.getLanguage(language)) {
      highlighted = hljs.highlight(code, { language }).value;
    } else if (language) {
      // Unknown language — try auto-detect, fall back to escaped
      const result = hljs.highlightAuto(code);
      highlighted = result.value;
    } else {
      highlighted = hljs.highlightAuto(code).value;
    }
  } catch {
    // Fallback: manual escape
    highlighted = code
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;');
  }
  return `<div class="code-block" data-language="${language}"><div class="code-header"><span class="code-lang">${language}</span><button type="button" class="code-copy-btn" aria-label="${translate('notify.markdown.copyCode')}">${translate('common.copy')}</button></div><code class="hljs">${highlighted}</code></div>`;
};

renderer.codespan = function (text: string): string {
  return `<code class="inline-code">${text}</code>`;
};

renderer.table = function (header: string, body: string): string {
  // Copy + download (Save-as-PDF) actions, revealed on hover over the table.
  // Wrapped in .table-block (position:relative) so the toolbar floats over the
  // scrolling .table-wrapper without being clipped by its overflow. Clicks are
  // handled via event delegation in Message.tsx (.table-copy-btn / .table-download-btn).
  const downloadIcon = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>';
  const actions =
    '<div class="table-actions">' +
    `<button type="button" class="table-action-btn table-download-btn" title="${translate('notify.markdown.downloadPdf')}" aria-label="${translate('notify.markdown.downloadPdf')}">${downloadIcon}</button>` +
    '</div>';
  return `<div class="table-block">${actions}<div class="table-wrapper"><table class="markdown-table"><thead>${header}</thead><tbody>${body}</tbody></table></div></div>`;
};

renderer.image = function (href: string, title: string | null, text: string): string {
  const titleAttr = title ? ` title="${title}"` : '';
  // Workspace screenshot, e.g. `![shot](/workspace/audit-desktop.png)`. As a
  // root-relative src it would load from the WP site (404); load it from the
  // backend serve URL instead. An invalid path, or no config to build the serve
  // URL from, renders the alt text only — never a WP /workspace request or an
  // empty src (which would request the page itself).
  if (/^\/?workspace\//.test(href)) {
    const path = parseWorkspaceHref(href);
    const serveUrl = path ? getArtifactServeUrl(path) : '';
    if (!serveUrl) return text;
    href = escapeAttr(serveUrl);
  }
  return `<img src="${href}" alt="${text}"${titleAttr} loading="lazy" draggable="false" />`;
};

marked.use({ renderer });

/**
 * Render markdown to sanitized HTML.
 */
export function renderMarkdown(content: string): string {
  if (!content) return '';

  const html = marked.parse(content, { async: false }) as string;

  return sanitizeHtml(html);
}

const SANITIZE_CONFIG = {
  ALLOWED_TAGS: [
    'p', 'br', 'strong', 'em', 'b', 'i', 'u', 's', 'del',
    'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
    'ul', 'ol', 'li',
    'blockquote', 'hr',
    'a', 'code', 'pre',
    'table', 'thead', 'tbody', 'tr', 'th', 'td',
    'img', 'div', 'span', 'button',
    // table action-button icons
    'svg', 'path', 'rect', 'polyline', 'line', 'polygon', 'circle', 'g',
  ],
  ALLOWED_ATTR: [
    'href', 'target', 'rel', 'class', 'data-language',
    'data-workspace-path',
    'src', 'alt', 'title', 'loading', 'width', 'height',
    'type', 'aria-label', 'aria-hidden',
    // svg icon attributes
    'viewBox', 'fill', 'stroke', 'stroke-width', 'stroke-linecap',
    'stroke-linejoin', 'd', 'points', 'x', 'y', 'x1', 'y1', 'x2', 'y2',
    'rx', 'ry', 'cx', 'cy', 'r',
  ],
};

function sanitizeHtml(html: string): string {
  return linkifyWorkspacePaths(DOMPurify.sanitize(html, SANITIZE_CONFIG));
}

export interface MarkdownBlock {
  /** The block's markdown source (marked's token.raw); the identity of the block. */
  raw: string;
  /** Sanitized HTML for this block alone. */
  html: string;
}

// Finished blocks, keyed by source and artifact-serving configuration. A streaming reply re-parses only its last,
// open block per frame; every earlier block is a cache hit. Bounded so a long
// session cannot grow it without limit (insertion order = oldest first).
const BLOCK_CACHE_MAX = 3000;
const blockCache = new Map<string, string>();

/**
 * Render markdown as a list of top-level blocks (paragraph, heading, list,
 * code, table...), each with its source and its sanitized HTML. Same renderer
 * and sanitizer as renderMarkdown, applied per block, so the output DOM is the
 * same; the point is that a consumer can leave the DOM of unchanged blocks
 * alone (StableMarkdown in Message.tsx) instead of rebuilding the whole reply
 * on every streamed frame. The last block is never cached: while streaming its
 * source changes every frame and would only churn the cache.
 */
export function renderMarkdownBlocks(content: string): MarkdownBlock[] {
  if (!content) return [];
  const tokens = marked.lexer(content);
  const artifactScope = getArtifactServeUrl('__markdown_cache_scope__');
  const out: MarkdownBlock[] = [];
  const lastIdx = tokens.length - 1;
  tokens.forEach((token, i) => {
    if (token.type === 'space') return;
    const raw = token.raw;
    const isLast = i === lastIdx;
    const cacheKey = JSON.stringify([artifactScope, raw]);
    if (!isLast) {
      const hit = blockCache.get(cacheKey);
      if (hit !== undefined) { out.push({ raw, html: hit }); return; }
    }
    let html = '';
    try {
      html = sanitizeHtml(marked.parser([token]) as string);
    } catch {
      html = '';
    }
    if (!isLast) {
      blockCache.set(cacheKey, html);
      if (blockCache.size > BLOCK_CACHE_MAX) {
        const oldest = blockCache.keys().next().value;
        if (oldest !== undefined) blockCache.delete(oldest);
      }
    }
    out.push({ raw, html });
  });
  return out;
}

/**
 * Replace `/workspace/foo/bar.ext` mentions inside rendered HTML text nodes
 * with `<a class="ewb-workspace-link" data-workspace-path="foo/bar.ext">…</a>`.
 *
 * Walks the DOM so we never modify text inside `<a>`, `<code>`, or `<pre>` —
 * code blocks render the literal path and we don't want to break URL anchors
 * that happen to contain `/workspace/` in their text. The `<a>` produced here
 * has no `href` (we'd rather the chat-side click handler open the artifact
 * panel than navigate the browser).
 */
const WORKSPACE_PATH_TEXT_RE = /(\/?workspace\/[A-Za-z0-9_./-]+\.[A-Za-z0-9]{1,8})/g;

function linkifyWorkspacePaths(html: string): string {
  if (!html || typeof document === 'undefined') return html;
  if (!html.includes('workspace/')) return html;
  const wrap = document.createElement('div');
  wrap.innerHTML = html;
  const SKIP = new Set(['A', 'CODE', 'PRE']);
  const walker = document.createTreeWalker(wrap, NodeFilter.SHOW_TEXT, {
    acceptNode(node) {
      let p: Node | null = node.parentNode;
      while (p && p !== wrap) {
        if (p.nodeType === 1 && SKIP.has((p as Element).tagName)) return NodeFilter.FILTER_REJECT;
        p = p.parentNode;
      }
      return WORKSPACE_PATH_TEXT_RE.test(node.nodeValue || '') ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_REJECT;
    },
  });
  const targets: Text[] = [];
  let n: Node | null;
  while ((n = walker.nextNode())) targets.push(n as Text);
  for (const tn of targets) {
    const text = tn.nodeValue || '';
    WORKSPACE_PATH_TEXT_RE.lastIndex = 0;
    const frag = document.createDocumentFragment();
    let lastIdx = 0;
    let match: RegExpExecArray | null;
    const re = new RegExp(WORKSPACE_PATH_TEXT_RE.source, 'g');
    while ((match = re.exec(text)) !== null) {
      const matched = match[1];
      const stripped = matched.replace(/^\/?workspace\//, '');
      if (!stripped || isProtectedWorkspacePath(stripped)) continue;
      if (match.index > lastIdx) frag.appendChild(document.createTextNode(text.slice(lastIdx, match.index)));
      const a = document.createElement('a');
      a.className = 'ewb-workspace-link';
      a.setAttribute('data-workspace-path', stripped);
      a.textContent = matched;
      frag.appendChild(a);
      lastIdx = match.index + matched.length;
    }
    if (lastIdx < text.length) frag.appendChild(document.createTextNode(text.slice(lastIdx)));
    tn.parentNode?.replaceChild(frag, tn);
  }
  return wrap.innerHTML;
}
