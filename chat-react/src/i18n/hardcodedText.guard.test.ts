/**
 * Guard: the UI has no hard-coded English.
 *
 * Settings → Language translates the whole plugin through one catalog
 * (./locales). A component that writes English straight into JSX — a text
 * node, or a title / placeholder / aria-label / alt attribute — stays English
 * in every language, which is exactly the bug where the left sidebar kept
 * English while the right panel translated. This scans every component so a
 * new literal fails CI; use t('…') with a key in locales/en.json instead.
 *
 * Brand / product names and code-like placeholders are allowed below.
 */
import { describe, expect, it } from 'vitest';

const sources = import.meta.glob('../**/*.tsx', { query: '?raw', import: 'default', eager: true }) as Record<string, string>;

/* Literal text that is the same in every language. */
const ALLOWED = new Set([
  'Codex',
  'WPOS Plugin',
  'HTML / Twig',
  'JavaScript',
  'Elementor → Settings → Features',
  'wpos.ai',
  'LinkedIn',
  'https://api.wpcursor.com',
  'my-skill',
  'notes.md',
]);

const TEXT_NODE = />\s*([A-Za-z][^<>{}\n]*?[a-z]{2,}[^<>{}\n]*?)\s*</g;
const TEXT_ATTR = /\b(?:title|placeholder|aria-label|alt)="([A-Za-z][^"]*[a-z][^"]*)"/g;
/* The text-node regex also catches TypeScript generics and JSX expressions
   (`Promise<void>`, `a ? (<b/>)`); anything that reads as code is not copy. */
const LOOKS_LIKE_CODE = /[()=;&|[\]]|\bPromise\b|\bReact\.|\bnew\b|^null$|\bvoid\b/;

function findLiterals(src: string): string[] {
  const code = src.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
  const out: string[] = [];
  for (const m of code.matchAll(TEXT_NODE)) {
    const text = m[1].trim();
    if (!LOOKS_LIKE_CODE.test(text) && !ALLOWED.has(text)) out.push(text);
  }
  for (const m of code.matchAll(TEXT_ATTR)) {
    if (!ALLOWED.has(m[1])) out.push(m[1]);
  }
  return out;
}

describe('no hard-coded English in the UI', () => {
  it('finds the components it is guarding', () => {
    expect(Object.keys(sources).some((p) => p.endsWith('ConversationsPanel.tsx'))).toBe(true);
    expect(Object.keys(sources).some((p) => p.endsWith('ChatInput.tsx'))).toBe(true);
  });

  it('every visible string in a component comes from the catalog', () => {
    const hits: string[] = [];
    for (const [path, src] of Object.entries(sources)) {
      if (/\.test\.tsx$/.test(path)) continue;
      for (const text of findLiterals(src)) hits.push(`${path}: "${text}"`);
    }
    expect(hits, `Move these into locales/en.json and render them with t('…'):\n${hits.join('\n')}`).toEqual([]);
  });

  it('catches a hard-coded label and attribute (positive control)', () => {
    expect(findLiterals('<button title="Close panel">New task</button>')).toEqual(['New task', 'Close panel']);
    expect(findLiterals("<span>{t('shell.sidebar.newTask')}</span>")).toEqual([]);
  });
});
