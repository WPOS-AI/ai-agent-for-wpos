import * as React from 'react';
import hljs from 'highlight.js/lib/core';
import { stripLineNumbers } from '../../utils/toolResultSummary';

/**
 * Syntax-highlighted file content for a tool result.
 *
 * A read of template.html used to arrive as 79 lines of undifferentiated
 * monospace with the line numbers baked into the text, so it read as a log
 * dump next to the JSON tree's structured view. This gives code the same care:
 * real highlighting, a gutter that is presentation rather than content (so a
 * copy or a selection yields code you can paste), and its own horizontal
 * scroll so long lines never widen the card.
 *
 * Languages come from the singleton `highlight.js/lib/core` that markdown.ts
 * already registers, so no extra grammars ship for this. An unregistered
 * language degrades to plain, escaped text rather than throwing.
 */

function escapeHtml(s: string): string {
  return s
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;');
}

export interface CodeBlockProps {
  text: string;
  /** hljs language id, usually derived from the file extension. */
  language?: string;
  maxHeight?: number;
}

export function CodeBlock({ text, language, maxHeight = 260 }: CodeBlockProps) {
  const { html, lineCount } = React.useMemo(() => {
    // The gutter is drawn separately, so highlight the code without it.
    const clean = stripLineNumbers(text) ?? text;
    let out: string;
    try {
      out = language && hljs.getLanguage(language)
        ? hljs.highlight(clean, { language, ignoreIllegals: true }).value
        : escapeHtml(clean);
    } catch {
      out = escapeHtml(clean);
    }
    return { html: out, lineCount: clean.split('\n').length };
  }, [text, language]);

  const gutter = React.useMemo(
    () => Array.from({ length: lineCount }, (_, i) => i + 1).join('\n'),
    [lineCount],
  );

  return (
    <div
      dir="ltr"
      className="ewb-code flex overflow-auto rounded-[6px] border border-[#242424] bg-[var(--bg-base,#141414)]"
      style={{ maxHeight }}
    >
      <pre
        aria-hidden="true"
        className="m-0 shrink-0 select-none px-2.5 py-2 text-end font-mono text-[12px] leading-[19px] text-[var(--text-dim)]"
        style={{ borderInlineEnd: '1px solid #242424' }}
      >
        {gutter}
      </pre>
      <pre className="m-0 min-w-0 flex-1 px-3 py-2 font-mono text-[12px] leading-[19px]">
        <code
          className={`hljs${language ? ` language-${language}` : ''}`}
          style={{ background: 'none', padding: 0, color: '#d4d4d4' }}
          dangerouslySetInnerHTML={{ __html: html }}
        />
      </pre>
    </div>
  );
}

/** Clean code for the copy button: the file without the gutter. */
export function codeForCopy(text: string): string {
  return stripLineNumbers(text) ?? text;
}

/**
 * hljs language for a file path.
 *
 * Deliberately not `classifyArtifact`, which answers a different question: it
 * returns a `language` only for its "code" kind, so .html and .md (its own
 * kinds) come back without one and would render unhighlighted. The ids below
 * are exactly those markdown.ts registers on the shared hljs instance.
 */
const LANG_BY_EXT: Record<string, string> = {
  js: 'javascript', mjs: 'javascript', cjs: 'javascript', jsx: 'javascript',
  ts: 'typescript', tsx: 'typescript',
  html: 'html', htm: 'html', twig: 'html', vue: 'html', svelte: 'html',
  xml: 'xml', svg: 'xml',
  css: 'css', scss: 'scss', sass: 'scss', less: 'css',
  json: 'json',
  php: 'php',
  py: 'python',
  sh: 'bash', bash: 'bash', zsh: 'bash',
};

export function languageForPath(path?: string): string | undefined {
  if (!path) return undefined;
  const dot = path.lastIndexOf('.');
  if (dot < 0) return undefined;
  return LANG_BY_EXT[path.slice(dot + 1).toLowerCase()];
}
