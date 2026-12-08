/**
 * Guard for the language files in ./locales. A translation may leave strings
 * out (they fall back to English), but it must never:
 *  - carry a key English doesn't have (a typo, or a string that was removed),
 *  - drop or rename a {placeholder} (the value would show "{name}" or lose data),
 *  - be an empty string (it would render blank instead of falling back),
 *  - smuggle in markup (catalog values are plain text).
 * Adding a language is just a new locales/<code>.json; this keeps it honest.
 */
import { describe, expect, it } from 'vitest';
import en from './locales/en.json';

const catalogs = import.meta.glob<Record<string, string>>('./locales/*.json', { eager: true, import: 'default' });
const english = en as Record<string, string>;
/* Real HTML only. A literal like `<TOKEN>` (shown to the user as text, and
   present in the English source) is not markup. */
const HTML_TAG = /<\/?(a|b|i|u|em|strong|span|div|p|br|img|script|style|iframe|svg|code)\b[^>]*>/i;
const placeholders = (s: string) => [...s.matchAll(/\{(\w+)\}/g)].map((m) => m[1]).sort();

describe('language catalogs', () => {
  it('English is the source catalog and is not empty', () => {
    expect(Object.keys(english).length).toBeGreaterThan(10);
    for (const [k, v] of Object.entries(english)) expect(v, k).not.toBe('');
  });

  for (const [path, catalog] of Object.entries(catalogs)) {
    if (path.endsWith('/en.json')) continue;
    describe(path, () => {
      it('only uses keys that exist in English', () => {
        const extra = Object.keys(catalog).filter((k) => !(k in english));
        expect(extra).toEqual([]);
      });

      it('keeps every {placeholder} of the English string', () => {
        const broken = Object.entries(catalog)
          .filter(([k, v]) => k in english && placeholders(v).join() !== placeholders(english[k]).join())
          .map(([k]) => k);
        expect(broken).toEqual([]);
      });

      it('has no empty values and no markup', () => {
        const bad = Object.entries(catalog).filter(([, v]) => typeof v !== 'string' || v.trim() === '' || HTML_TAG.test(v)).map(([k]) => k);
        expect(bad).toEqual([]);
      });
    });
  }
});
