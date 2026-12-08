/**
 * Guard: component styles use logical (direction-aware) properties.
 *
 * `marginLeft`, `paddingRight`, `text-left`, `ml-2`… are pinned to a physical
 * side, so in an RTL admin they put spacing, borders and alignment on the
 * wrong side. Their logical twins (`marginInlineStart`, `ps-2`, `text-start`)
 * render identically in LTR, so there is never a reason to reach for the
 * physical form. This scans the source so a new one fails CI instead of
 * shipping a mirrored-wrong layout.
 *
 * `left` / `right` positioning is not scanned: viewport maths from
 * getBoundingClientRect() and symmetric `left: 0; right: 0` are legitimately
 * physical. Use `insetInlineStart` / `insetInlineEnd` for anything anchored
 * to a side of the layout.
 */
import { describe, expect, it } from 'vitest';
/* Raw source of every component, style and util (CSS included), the same way
   the other source guards read it. */
const sources = import.meta.glob('./**/*.{ts,tsx,css}', {
  query: '?raw',
  import: 'default',
  eager: true,
}) as Record<string, string>;

const RULES: Array<{ name: string; re: RegExp; css?: boolean }> = [
  { name: 'physical inline-style key', re: /(?<=[{,\s])(margin|padding)(Left|Right)\s*:/ },
  { name: 'physical inline-style border', re: /(?<=[{,\s])border(Left|Right)(Color|Width|Style)?\s*:/ },
  { name: 'physical corner radius', re: /(?<=[{,\s])border(Top|Bottom)(Left|Right)Radius\s*:/ },
  { name: 'physical textAlign', re: /textAlign\s*:\s*['"](left|right)['"]/ },
  { name: 'physical Tailwind spacing/alignment class', re: /(?<=["'`\s:!])-?(ml|mr|pl|pr)-(\[[^\]\s]+\]|[0-9.]+|px|auto)(?=["'`\s])|(?<=["'`\s:!])text-(left|right)(?=["'`\s])/ },
  { name: 'physical CSS property', re: /(?<![\w-])(margin|padding|border)-(left|right)(-(color|width|style))?\s*:|text-align\s*:\s*(left|right)\b/, css: true },
];

/* Third-party editor internals laid out physically by the library itself,
   and lines marked `rtl-physical:` with a reason (values computed from
   viewport geometry, which is physical in every direction). */
const ALLOW = [/\.CodeMirror-(sizer|cursor)/, /rtl-physical:/];

describe('RTL: no physical direction properties in component styles', () => {
  it('every margin/padding/border/alignment is logical', () => {
    const hits: string[] = [];
    for (const [file, src] of Object.entries(sources)) {
      if (/\.test\.tsx?$/.test(file)) continue;
      const isCss = file.endsWith('.css');
      src.split(/\r?\n/).forEach((line, i) => {
        const trimmed = line.trim();
        if (trimmed.startsWith('//') || trimmed.startsWith('*') || trimmed.startsWith('/*')) return;
        if (ALLOW.some((re) => re.test(line))) return;
        for (const rule of RULES) {
          // CSS rules apply to .css files and to CSS embedded in TSX template strings.
          if (!isCss && rule.css && !/[;{]\s*$|^\s*[\w-]+\s*:.*;\s*$|\{[^}]*;/.test(line)) continue;
          if (isCss && !rule.css) continue;
          if (rule.re.test(line)) hits.push(`${file}:${i + 1} (${rule.name}): ${trimmed.slice(0, 120)}`);
        }
      });
    }
    expect(hits, `Use the logical form instead (marginInlineStart, ps-2, text-start, padding-inline-start…):\n${hits.join('\n')}`).toEqual([]);
  });

  it('finds the source it is guarding', () => {
    expect(Object.keys(sources).some((p) => p.endsWith('globals.css'))).toBe(true);
    expect(Object.keys(sources).some((p) => p.endsWith('SettingsPanel.tsx'))).toBe(true);
  });

  it('the guard itself catches a physical property (positive control)', () => {
    const sample = "<div style={{ marginLeft: 4 }} className=\"ml-2 text-left\" />";
    expect(RULES.some((r) => !r.css && r.re.test(sample))).toBe(true);
    expect(RULES.some((r) => r.css && r.re.test('a { padding-left: 4px; }'))).toBe(true);
  });
});
