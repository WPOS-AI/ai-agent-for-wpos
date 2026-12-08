import type { DesignSystem } from './designSystem';
import { primaryFamily } from './designSystem';
import type { SiteFont } from '../../hooks/useSiteFonts';

/* Loads the site's brand fonts into the Design System, so the brand previews
   (type samples, the logo chip, the banner) draw in the real fonts. */

/** The families the kit names, once each, by their first font. */
export function kitFamilies(kit: DesignSystem): string[] {
  const seen = new Set<string>();
  const out: string[] = [];
  for (const family of [...kit.fonts.map((f) => f.family), ...kit.typography.map((s) => s.fontFamily)]) {
    const name = primaryFamily(family);
    if (name && !seen.has(name.toLowerCase())) {
      seen.add(name.toLowerCase());
      out.push(name);
    }
  }
  return out;
}

const SAFE_URL = /^(?:https?:\/\/|\/)[^\s"'()\\]+$/i;
const SAFE_WEIGHT = /^(?:[1-9]00(?:\s+[1-9]00)?|normal|bold)$/i;
const SAFE_STYLE = /^(?:normal|italic|oblique)$/i;
const SAFE_NAME = /^[\w .-]+$/;

/**
 * @font-face rules for the kit's families that live in the site's Fonts
 * Library. The admin page has not loaded the site's fonts, so without these a
 * brand font would silently render as the fallback. A family the library does
 * not hold is left alone (it may be a system or already-loaded font).
 */
export function brandFontFaces(kit: DesignSystem, library: SiteFont[]): string {
  const wanted = new Set(kitFamilies(kit).map((n) => n.toLowerCase()));
  const rules: string[] = [];
  for (const f of library) {
    if (!wanted.has(f.family.toLowerCase()) || !SAFE_NAME.test(f.family) || !SAFE_URL.test(f.url)) continue;
    const weight = SAFE_WEIGHT.test(f.weight) ? f.weight : '400';
    const style = SAFE_STYLE.test(f.style) ? f.style : 'normal';
    rules.push(`@font-face{font-family:"${f.family}";src:url("${f.url}");font-weight:${weight};font-style:${style};font-display:swap}`);
  }
  return rules.join('\n');
}
