/* Colour maths for the Design System: parsing, WCAG contrast, tints.
   Tokens arrive as hex, rgb() or hsl(); anything else (a var(), a keyword, a
   color-mix()) cannot be measured and is reported as such rather than guessed. */

/** `a` is set only when the colour is translucent (below 1). */
export interface Rgb { r: number; g: number; b: number; a?: number }

const clamp = (n: number, lo = 0, hi = 255) => Math.min(hi, Math.max(lo, n));

export function parseColor(input: string): Rgb | null {
  const v = input.trim().toLowerCase();
  const hex = /^#([0-9a-f]{3,8})$/.exec(v);
  if (hex) {
    const h = hex[1];
    if (h.length === 3 || h.length === 4) {
      return withAlpha({ r: parseInt(h[0] + h[0], 16), g: parseInt(h[1] + h[1], 16), b: parseInt(h[2] + h[2], 16) }, h.length === 4 ? parseInt(h[3] + h[3], 16) / 255 : 1);
    }
    if (h.length === 6 || h.length === 8) {
      return withAlpha({ r: parseInt(h.slice(0, 2), 16), g: parseInt(h.slice(2, 4), 16), b: parseInt(h.slice(4, 6), 16) }, h.length === 8 ? parseInt(h.slice(6, 8), 16) / 255 : 1);
    }
    return null;
  }
  const rgb = /^rgba?\(\s*([\d.]+)(%?)[\s,]+([\d.]+)(%?)[\s,]+([\d.]+)(%?)(?:[\s,/]+([\d.]+)(%?))?/.exec(v);
  if (rgb) {
    const ch = (n: string, pct: string) => clamp(pct ? (parseFloat(n) / 100) * 255 : parseFloat(n));
    return withAlpha({ r: Math.round(ch(rgb[1], rgb[2])), g: Math.round(ch(rgb[3], rgb[4])), b: Math.round(ch(rgb[5], rgb[6])) }, alphaOf(rgb[7], rgb[8]));
  }
  const hsl = /^hsla?\(\s*([\d.]+)(?:deg)?[\s,]+([\d.]+)%[\s,]+([\d.]+)%(?:[\s,/]+([\d.]+)(%?))?/.exec(v);
  if (hsl) return withAlpha(hslToRgb(parseFloat(hsl[1]), parseFloat(hsl[2]) / 100, parseFloat(hsl[3]) / 100), alphaOf(hsl[4], hsl[5]));
  return null;
}

const alphaOf = (n: string | undefined, pct: string | undefined): number => (n === undefined ? 1 : clamp(pct ? parseFloat(n) / 100 : parseFloat(n), 0, 1));
const withAlpha = (c: Rgb, a: number): Rgb => (a < 1 ? { ...c, a } : c);

/** A CSS colour keyword (`tomato`): drawable, but with no numbers to measure. Needs a browser to know the names. */
export function isNamedColor(value: string): boolean {
  const v = value.trim();
  if (!/^[a-z]{3,24}$/i.test(v) || /^(?:inherit|initial|unset|revert|currentcolor|transparent|none|auto)$/i.test(v)) return false;
  return typeof CSS !== 'undefined' && typeof CSS.supports === 'function' && CSS.supports('color', v);
}

function hslToRgb(h: number, s: number, l: number): Rgb {
  const hh = ((h % 360) + 360) % 360;
  const c = (1 - Math.abs(2 * l - 1)) * s;
  const x = c * (1 - Math.abs(((hh / 60) % 2) - 1));
  const m = l - c / 2;
  const [r, g, b] = hh < 60 ? [c, x, 0] : hh < 120 ? [x, c, 0] : hh < 180 ? [0, c, x] : hh < 240 ? [0, x, c] : hh < 300 ? [x, 0, c] : [c, 0, x];
  return { r: Math.round((r + m) * 255), g: Math.round((g + m) * 255), b: Math.round((b + m) * 255) };
}

export function toHex({ r, g, b }: Rgb): string {
  return `#${[r, g, b].map((n) => clamp(Math.round(n)).toString(16).padStart(2, '0')).join('')}`.toUpperCase();
}

/** WCAG relative luminance, 0 (black) to 1 (white). */
export function luminance({ r, g, b }: Rgb): number {
  const lin = (n: number) => {
    const c = n / 255;
    return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
  };
  return 0.2126 * lin(r) + 0.7152 * lin(g) + 0.0722 * lin(b);
}

/** WCAG contrast ratio of two colours, 1 to 21. Null when either cannot be parsed. */
export function contrastRatio(a: string, b: string): number | null {
  const ca = parseColor(a);
  const cb = parseColor(b);
  if (!ca || !cb) return null;
  // A translucent colour has no contrast of its own: it depends on what is behind it.
  if (ca.a !== undefined || cb.a !== undefined) return null;
  const la = luminance(ca);
  const lb = luminance(cb);
  return (Math.max(la, lb) + 0.05) / (Math.min(la, lb) + 0.05);
}

export type WcagLevel = 'AAA' | 'AA' | 'AA large' | 'fail';

/** What a ratio earns for body text; `AA large` is the 3:1 bar for 18pt+ text. */
export function wcagLevel(ratio: number): WcagLevel {
  if (ratio >= 7) return 'AAA';
  if (ratio >= 4.5) return 'AA';
  if (ratio >= 3) return 'AA large';
  return 'fail';
}

/** The colour mixed toward white by `amount` (0 to 1). */
export function tint(color: string, amount: number): string | null {
  const c = parseColor(color);
  if (!c) return null;
  const mix = (n: number) => n + (255 - n) * amount;
  return toHex({ r: mix(c.r), g: mix(c.g), b: mix(c.b) });
}

/** The colour mixed toward black by `amount` (0 to 1). */
export function shade(color: string, amount: number): string | null {
  const c = parseColor(color);
  if (!c) return null;
  const mix = (n: number) => n * (1 - amount);
  return toHex({ r: mix(c.r), g: mix(c.g), b: mix(c.b) });
}

/** Whichever of two colours reads better on `bg`. */
export function readableOn(bg: string, light: string, dark: string): string {
  const a = contrastRatio(bg, light);
  const b = contrastRatio(bg, dark);
  if (a === null || b === null) return dark;
  return a >= b ? light : dark;
}

/** 0 (grey) to 1 (fully saturated), for picking the brand colour out of a palette. */
export function saturation(color: string): number {
  const c = parseColor(color);
  if (!c) return 0;
  const max = Math.max(c.r, c.g, c.b) / 255;
  const min = Math.min(c.r, c.g, c.b) / 255;
  return max === 0 ? 0 : (max - min) / max;
}

/** `a` blended toward `b` by `amount` (0 is all a, 1 is all b); null if either cannot be measured. */
export function mix(a: string, b: string, amount: number): string | null {
  const ca = parseColor(a);
  const cb = parseColor(b);
  if (!ca || !cb) return null;
  const m = (x: number, y: number) => x + (y - x) * amount;
  return toHex({ r: m(ca.r, cb.r), g: m(ca.g, cb.g), b: m(ca.b, cb.b) });
}
