/* Reads a `brand-kit.md`: the brand guide the agent writes into the workspace.
   It is the one source that carries what no WordPress setting does (a colour's
   role and usage, the logo files and their rules, the icon set, the change
   log), so the parser is forgiving about layout and strict about meaning: a
   line it cannot place is skipped, never guessed at.

   The shape it understands (every section and every part is optional):

     ---
     name: Acme Home
     version: 1.4
     ---
     ## Colors
     - Forest (primary): #2F4C3C | Buttons, nav, footer
     ## Typography
     - Headings: Playfair Display | Headlines, quotes
     ## Logo
     - Primary: logo/primary.svg (on light) | Light backgrounds
     Clear space: Space equal to the mark's height on every side.
     Minimum size: 120px
     ### Incorrect usage
     - Never recolor
     ## Icons
     - Home: icons/home.svg
     ## Recent changes
     - Primary applied to 14 pages | 2h ago
*/

export interface MdColor { name: string; role?: string; color: string; note?: string }
export interface MdFont { name: string; family: string; note?: string }
export interface MdLogoVariation { label: string; src: string; on?: string; note?: string }
export interface MdIcon { name: string; src?: string }
export interface MdChange { text: string; when?: string }

export interface ParsedBrandKitMd {
  name?: string;
  version?: string;
  colors: MdColor[];
  fonts: MdFont[];
  logo: {
    variations: MdLogoVariation[];
    clearSpace?: string;
    minSize?: string;
    favicon?: string;
    incorrect: string[];
  };
  icons: MdIcon[];
  columns?: number;
  changes: MdChange[];
}

type Section = 'colors' | 'fonts' | 'logo' | 'icons' | 'layout' | 'changes' | null;

// Only hex lengths CSS has (3, 4, 6, 8): `#12345` is a typo, not a colour.
const COLOR = /#(?:[0-9a-f]{8}|[0-9a-f]{6}|[0-9a-f]{3,4})\b|rgba?\([^)]{0,80}\)|hsla?\([^)]{0,80}\)/i;

/* The guide is a short document. A line past MAX_LINE is a pasted data URI or a
   minified blob, not a rule, and is skipped; the file is cut at MAX_LINES. Both
   keep the line patterns below (some are quadratic on a very long line) cheap. */
const MAX_LINE = 2000;
const MAX_LINES = 5000;
const IMAGE = /(?:https?:\/\/\S+|[\w./@%~-]+)\.(?:svg|png|jpe?g|webp|gif|avif)(?:\?\S*)?/i;
const SEPARATOR = /\s+(?:\||—|–|-)\s+/;

function sectionOf(heading: string): Section {
  const h = heading.toLowerCase();
  if (/colou?rs?|palette/.test(h)) return 'colors';
  if (/typograph|fonts?|typefaces?/.test(h)) return 'fonts';
  if (/logo|wordmark|marks?\b/.test(h)) return 'logo';
  if (/icons?/.test(h)) return 'icons';
  if (/layout|grid|spacing/.test(h)) return 'layout';
  if (/changes?|changelog|history/.test(h)) return 'changes';
  return null;
}

function frontmatter(src: string): { meta: Record<string, string>; body: string } {
  const m = /^﻿?---\r?\n([\s\S]*?)\r?\n---\r?\n?/.exec(src);
  if (!m) return { meta: {}, body: src };
  const meta: Record<string, string> = {};
  for (const line of m[1].split(/\r?\n/)) {
    const kv = /^([\w-]+)\s*:\s*(.*)$/.exec(line.trim());
    if (kv) meta[kv[1].toLowerCase()] = kv[2].replace(/^["']|["']$/g, '').trim();
  }
  return { meta, body: src.slice(m[0].length) };
}

/** "text | note" or "text, note" tail, trimmed of separators. */
function afterSeparator(text: string): string | undefined {
  const m = SEPARATOR.exec(text);
  const tail = m ? text.slice(m.index + m[0].length).trim() : '';
  return tail || undefined;
}

/** What follows a value, minus the separator that introduced it. */
function tailNote(text: string): string | undefined {
  return text.replace(/^[\s|—–:,-]+/, '').trim() || undefined;
}

function clean(text: string): string {
  return text.replace(/[*_`]/g, '').trim();
}

function parseColor(item: string): MdColor | null {
  const m = COLOR.exec(item);
  if (!m) return null;
  const before = item.slice(0, m.index);
  const role = /\(([^)]+)\)/.exec(before)?.[1].trim();
  const name = clean(before.replace(/\([^)]*\)/g, '').replace(/[:\-–—\s]+$/, ''));
  const note = tailNote(item.slice(m.index + m[0].length));
  return { name: name || m[0], role, color: m[0], note };
}

function parseFont(item: string): MdFont | null {
  const colon = item.indexOf(':');
  if (colon < 1) return null;
  const name = clean(item.slice(0, colon));
  const rest = item.slice(colon + 1).trim();
  const sep = SEPARATOR.exec(rest);
  const family = clean(sep ? rest.slice(0, sep.index) : rest).replace(/\s*\([^)]*\)\s*$/, '');
  if (!family) return null;
  return { name, family, note: sep ? rest.slice(sep.index + sep[0].length).trim() || undefined : undefined };
}

function parseVariation(item: string): MdLogoVariation | null {
  const md = /!?\[[^\]]*\]\(([^)\s]+)\)/.exec(item);
  const src = md?.[1] ?? IMAGE.exec(item)?.[0];
  if (!src) return null;
  const colon = item.indexOf(':');
  /* The file is what the line IS about: it follows the label ("Primary: logo/p.svg")
     or starts the line. A filename mentioned inside a sentence ("not yet supplied,
     the only file, logo-1.png, is corrupt") is prose, not a logo to draw. */
  const lead = (colon > 0 && item.indexOf(src) > colon ? item.slice(colon + 1) : item).trim().replace(/^[`'"]+/, '');
  if (!lead.startsWith(src) && !/^!?\[[^\]]*\]\(/.test(lead)) return null;
  const label = clean(colon > 0 && item.indexOf(src) > colon ? item.slice(0, colon) : item.replace(src, '').replace(/[:()\[\]!]/g, ' '));
  const on = /\(\s*on\s+([^)]+)\)/i.exec(item)?.[1].trim();
  const end = md ? md.index + md[0].length : item.indexOf(src) + src.length;
  const tail = item.slice(end).replace(/\([^)]*\)/g, '');
  return { label: label || src.split('/').pop() || src, src, on, note: tailNote(tail) };
}

function parseIcon(item: string): MdIcon | null {
  const colon = item.indexOf(':');
  const src = IMAGE.exec(item)?.[0];
  const name = clean(colon > 0 ? item.slice(0, colon) : item.replace(src ?? '', ''));
  return name ? { name, src } : null;
}

export function parseBrandKitMd(source: string): ParsedBrandKitMd {
  const { meta, body } = frontmatter(source);
  const out: ParsedBrandKitMd = {
    name: meta.name || undefined,
    version: meta.version || undefined,
    colors: [],
    fonts: [],
    logo: { variations: [], incorrect: [] },
    icons: [],
    changes: [],
  };

  let section: Section = null;
  let incorrect = false;
  const lines = body.split(/\r?\n/, MAX_LINES);
  for (const raw of lines) {
    if (raw.length > MAX_LINE) continue;
    const line = raw.trim();
    if (!line) continue;

    const heading = /^(#{1,6})\s+(.*)$/.exec(line);
    if (heading) {
      const next = sectionOf(heading[2]);
      if (heading[1].length <= 2 || next) {
        section = next;
        incorrect = false;
      }
      if (section === 'logo' && /incorrect|misuse|don'?ts?|never|avoid/i.test(heading[2])) incorrect = true;
      continue;
    }

    const bullet = /^(?:[-*+]|\d+\.)\s+(.*)$/.exec(line);
    const text = bullet ? bullet[1].trim() : line;

    // Key: value lines are rules wherever they sit in the logo section.
    if (section === 'logo') {
      const rule = /^(clear\s*space|minimum\s*size|min(?:imum)?\.?\s*width|favicon)\s*[:\-–—]\s*(.+)$/i.exec(clean(text));
      if (rule) {
        const key = rule[1].toLowerCase();
        if (key.startsWith('clear')) out.logo.clearSpace = rule[2].trim();
        else if (key.startsWith('fav')) out.logo.favicon = rule[2].trim();
        else out.logo.minSize = rule[2].trim();
        continue;
      }
      if (incorrect) {
        if (bullet) out.logo.incorrect.push(clean(text));
        continue;
      }
    }

    if (section === 'layout') {
      const cols = /(\d{1,2})\s*[- ]?col(?:umn)?s?\b/i.exec(text);
      if (cols && !out.columns) out.columns = Number(cols[1]);
      continue;
    }

    if (!bullet && section !== 'icons') continue;

    if (section === 'colors') {
      const c = parseColor(text);
      if (c) out.colors.push(c);
    } else if (section === 'fonts') {
      const f = parseFont(text);
      if (f) out.fonts.push(f);
    } else if (section === 'logo') {
      const v = parseVariation(text);
      if (v) out.logo.variations.push(v);
    } else if (section === 'icons') {
      // A bare line is a comma list of names; a bullet is one icon.
      if (bullet) {
        const icon = parseIcon(text);
        if (icon) out.icons.push(icon);
      } else if (!/^[\w ]+:\s*$/.test(text)) {
        for (const part of text.split(/[,;]/)) {
          const icon = parseIcon(part.trim());
          if (icon) out.icons.push(icon);
        }
      }
    } else if (section === 'changes') {
      const sep = SEPARATOR.exec(text);
      out.changes.push(sep ? { text: clean(text.slice(0, sep.index)), when: text.slice(sep.index + sep[0].length).trim() } : { text: clean(text) });
    }
  }
  return out;
}
