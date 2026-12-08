import { describe, it, expect } from 'vitest';

/**
 * The libraries below must never be reachable from main.tsx by a static
 * import — only through `import()` / React.lazy, so Vite puts them in their
 * own chunk instead of chat.js.
 *
 * "Build with AI" was slow to open the Command Center because chat.js was one
 * 8 MB file (2.3 MB gzipped) that had to download and parse before the
 * composer could be used. ~63% of it was cherry-markdown, statically imported
 * by the skill viewer's editor; jsPDF (one "download table" button) and the
 * MCP-UI widget stack added another ~1.4 MB. None of them is needed to type
 * the first message. One `import X from 'cherry-markdown'` anywhere in the
 * startup graph puts it all back, and nothing else would notice.
 *
 * A source scan of the static import graph, because a build in a unit test is
 * too slow and the thing that regresses is a single import line.
 */
const sources = import.meta.glob('./**/*.{ts,tsx}', {
  query: '?raw',
  import: 'default',
  eager: true,
}) as Record<string, string>;

const LAZY_ONLY = [
  'cherry-markdown',
  'jspdf',
  'jspdf-autotable',
  '@mcp-ui/client',
  '@modelcontextprotocol/sdk',
  'pdfjs-dist',
];

/** Specifiers this file imports statically: `import x from`, `import 'x'`,
 *  `export … from`. Type-only imports are erased by esbuild; `import()` is
 *  the lazy path and is deliberately not matched. Nor are `?url` / `?raw`:
 *  those put a file's URL or text in the bundle, not the library's code. */
function staticImports(src: string): string[] {
  const code = src.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
  const out: string[] = [];
  const re = /^\s*(?:import|export)\s+(?!type\s)(?:[\s\S]*?\sfrom\s+)?['"]([^'"]+)['"]/gm;
  for (let m = re.exec(code); m; m = re.exec(code)) {
    if (!/\?(url|raw)$/.test(m[1])) out.push(m[1]);
  }
  return out;
}

function resolveLocal(from: string, spec: string): string | null {
  let base: string;
  if (spec.startsWith('@/')) base = './' + spec.slice(2);
  else if (spec.startsWith('.')) {
    const parts = from.split('/').slice(0, -1);
    for (const seg of spec.split('/')) {
      if (seg === '..') parts.pop();
      else if (seg !== '.') parts.push(seg);
    }
    base = parts.join('/');
  } else return null;
  base = base.replace(/\?.*$/, '');
  for (const c of [base, `${base}.ts`, `${base}.tsx`, `${base}/index.ts`, `${base}/index.tsx`]) {
    if (c in sources) return c;
  }
  return null;
}

function packageOf(spec: string): string {
  const parts = spec.split('/');
  return spec.startsWith('@') ? parts.slice(0, 2).join('/') : parts[0];
}

/** Every bare package reachable from main.tsx, with the file that pulls it in. */
function startupPackages(): Map<string, string> {
  const seen = new Set<string>();
  const pkgs = new Map<string, string>();
  const queue = ['./main.tsx'];
  while (queue.length) {
    const file = queue.pop()!;
    if (seen.has(file)) continue;
    seen.add(file);
    for (const spec of staticImports(sources[file])) {
      if (spec.startsWith('.') || spec.startsWith('@/')) {
        const next = resolveLocal(file, spec);
        if (next) queue.push(next);
      } else if (!pkgs.has(packageOf(spec))) {
        pkgs.set(packageOf(spec), file);
      }
    }
  }
  return pkgs;
}

describe('startup bundle (chat.js)', () => {
  it('walks the real app graph', () => {
    const pkgs = startupPackages();
    // Positive control: if the walker broke, these would vanish and the
    // guard below would pass on an empty set.
    expect(pkgs.has('react'), 'react should be reachable from main.tsx').toBe(true);
    expect(pkgs.has('marked'), 'marked should be reachable from main.tsx').toBe(true);
  });

  it('keeps heavy, rarely-used libraries out of the startup graph', () => {
    const pkgs = startupPackages();
    const offenders = LAZY_ONLY.filter((p) => pkgs.has(p)).map(
      (p) => `${p} (statically imported by ${pkgs.get(p)})`,
    );
    expect(offenders, 'load these with import() or React.lazy so they ship as their own chunk').toEqual([]);
  });

  it('matches the import forms it has to see', () => {
    expect(staticImports("import Cherry from 'cherry-markdown';")).toEqual(['cherry-markdown']);
    expect(staticImports("import {\n  a,\n  b,\n} from 'jspdf';")).toEqual(['jspdf']);
    expect(staticImports("import 'jspdf';")).toEqual(['jspdf']);
    expect(staticImports("export { x } from './y';")).toEqual(['./y']);
    expect(staticImports("import type { T } from 'jspdf';")).toEqual([]);
    expect(staticImports("const m = await import('jspdf');")).toEqual([]);
    expect(staticImports("import u from 'cherry-markdown/dist/x.min.css?url';")).toEqual([]);
  });
});
