import type { DesignSystem, KitTypeStyle } from './designSystem';
import { lengthToPx, primaryFamily } from './designSystem';

/* What the Typography page prints beside each style: "42 / 48", "14 / 20 · caps",
   "15 · SemiBold", and the scale's ratio. All of it is read off the real type
   styles; a figure that cannot be worked out is left off, not guessed. */

const WEIGHT_NAMES: Record<string, string> = {
  '100': 'Thin', '200': 'ExtraLight', '300': 'Light', '400': 'Regular', '500': 'Medium',
  '600': 'SemiBold', '700': 'Bold', '800': 'ExtraBold', '900': 'Black',
  normal: 'Regular', bold: 'Bold',
};

export function weightName(weight: string): string {
  return WEIGHT_NAMES[weight.trim().toLowerCase()] ?? weight;
}

/**
 * A CSS length in pixels as the browser renders it NOW. A plain px/rem/em is
 * read directly; a responsive value (clamp(), vw, calc) is resolved by the
 * browser itself with a throwaway probe element, so the figure matches the live
 * page at this viewport. Null when it cannot be worked out (no DOM, or the
 * engine leaves it unresolved).
 */
export function resolvedPx(value: string): number | null {
  const plain = lengthToPx(value);
  if (plain !== null) return plain;
  if (typeof document === 'undefined' || !document.body || !value.trim()) return null;
  const probe = document.createElement('span');
  probe.style.cssText = 'position:absolute;visibility:hidden;pointer-events:none;white-space:nowrap';
  // An invalid value would silently inherit the page's size: refuse it instead.
  if (typeof CSS !== 'undefined' && typeof CSS.supports === 'function' && !CSS.supports('font-size', value)) return null;
  probe.style.fontSize = value;
  document.body.appendChild(probe);
  try {
    const m = /^(-?\d*\.?\d+)px$/.exec(getComputedStyle(probe).fontSize.trim());
    return m ? parseFloat(m[1]) : null;
  } finally {
    probe.remove();
  }
}

/** A font size in whole pixels, or null when it cannot be worked out. */
export function sizePx(size: string): number | null {
  const px = resolvedPx(size);
  return px === null ? null : Math.round(px);
}

/** The line height in pixels: a unitless multiplier of the size, or a length. Null if unknown. */
export function lineHeightPx(style: KitTypeStyle): number | null {
  const size = resolvedPx(style.fontSize);
  const lh = style.lineHeight.trim();
  if (!lh || size === null) return null;
  if (/^\d*\.?\d+$/.test(lh)) return Math.round(size * parseFloat(lh));
  const em = /^(\d*\.?\d+)em$/.exec(lh);
  if (em) return Math.round(size * parseFloat(em[1]));
  const px = lengthToPx(lh);
  return px === null ? null : Math.round(px);
}

/** `42 / 48`, `14 / 20 · caps`, or `15 · SemiBold` when there is no line height to show. */
export function scaleMeta(style: KitTypeStyle): string {
  const size = sizePx(style.fontSize);
  const lh = lineHeightPx(style);
  const caps = style.textTransform === 'uppercase';
  const parts: string[] = [];
  if (size !== null && lh !== null) parts.push(`${size} / ${lh}`);
  else if (size !== null) parts.push(String(size));
  else parts.push(style.fontSize);
  if (lh === null && style.fontWeight) parts.push(weightName(style.fontWeight));
  if (caps) parts.push('caps');
  return parts.filter(Boolean).join(' · ');
}

/**
 * The steady ratio between neighbouring heading sizes (H1 over H2, H2 over H3,
 * ...), as the median, to two places. Null when fewer than two headings have a
 * measurable size.
 */
export function scaleRatio(styles: KitTypeStyle[]): number | null {
  const sizes = styles
    .filter((s) => /^h[1-6]$/.test(s.role))
    .sort((a, b) => a.role.localeCompare(b.role))
    .map((s) => resolvedPx(s.fontSize))
    .filter((n): n is number => n !== null && n > 0);
  const ratios: number[] = [];
  for (let i = 0; i < sizes.length - 1; i++) {
    if (sizes[i + 1] > 0 && sizes[i] >= sizes[i + 1]) ratios.push(sizes[i] / sizes[i + 1]);
  }
  if (ratios.length === 0) return null;
  ratios.sort((a, b) => a - b);
  const mid = ratios[Math.floor(ratios.length / 2)];
  return Math.round(mid * 100) / 100;
}

/** The weights the type styles use for a family, lightest first, as `Regular 400 · Bold 700`. */
export function familyWeights(kit: DesignSystem, family: string): string {
  const name = primaryFamily(family).toLowerCase();
  const weights = new Set<string>();
  for (const s of kit.typography) {
    if (primaryFamily(s.fontFamily).toLowerCase() === name) weights.add(/^\d+$/.test(s.fontWeight) ? s.fontWeight : s.fontWeight === 'bold' ? '700' : s.fontWeight === 'normal' ? '400' : '');
  }
  return [...weights]
    .filter(Boolean)
    .sort((a, b) => Number(a) - Number(b))
    .map((w) => `${weightName(w)} ${w}`)
    .join(' · ');
}
