/**
 * No built chunk may import chat.js. WordPress loads it as chat.js?ver=<hash>,
 * so a chunk importing `../chat.js` gets a second copy of the app: a second
 * React, a second root (PR #456 review). scripts/check-entry-imports.js runs
 * this over the real build output and fails `npm run build`; this pins the
 * matcher it uses.
 */
import { describe, expect, it } from 'vitest';
// @ts-expect-error plain-JS build script, no types
import { findEntryImports } from '../scripts/check-entry-imports.js';

describe('findEntryImports', () => {
  it('flags every form a chunk can import the entry by', () => {
    const chunks = [
      { name: 'static.js', code: 'import{r as e}from"../chat.js";' },
      { name: 'spaced.js', code: "import { r } from '../chat.js';" },
      { name: 'dynamic.js', code: 'const m=import("../chat.js");' },
      { name: 'sibling.js', code: 'import"./chat.js";' },
    ];
    expect(findEntryImports(chunks)).toEqual(['static.js', 'spaced.js', 'dynamic.js', 'sibling.js']);
  });

  it('passes chunks that import the hashed app chunk or other files', () => {
    const chunks = [
      { name: 'ok.js', code: 'import{r as e}from"./app-Ab12.js";' },
      { name: 'json.js', code: 'fetch("../chat.json")' },
      { name: 'css.js', code: 'new URL("../chat.css",import.meta.url)' },
    ];
    expect(findEntryImports(chunks)).toEqual([]);
  });
});
