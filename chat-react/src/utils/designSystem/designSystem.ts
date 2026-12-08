import { contrastRatio, parseColor, luminance, saturation, wcagLevel, type WcagLevel } from './color';
import type { ParsedBrandKitMd } from './brandKitMd';

/* The Design System's data model.

   Every design value (colours, fonts, type scale, spacing, radius, layout, the
   site name) comes from the LIVE site: WordPress through
   /wpcursor-ewb/v2/design-system (theme.json and Global Styles, the Elementor
   kit, the editor palette, the plugin's tokens). `sources` records which one
   answered each section, and a section nothing answered stays empty: nothing is
   filled in, and nothing from the workspace stands in for it.

   brand-kit.md in the agent workspace only adds what WordPress cannot hold: logo
   files and their rules, an icon set and a change log. Those are guide data and
   the panel labels them so. tokens.css is not read at all. */

export type SourceName = 'theme.json' | 'elementor' | 'theme-support' | 'tokens';
export type ColorRole = 'primary' | 'accent' | 'text' | 'background' | 'surface';

/** The WordPress side: DesignSystemCollector::build()'s response. */
export interface WpDesignSystem {
  site: {
    name?: string;
    tagline?: string;
    url?: string;
    host?: string;
    logo?: { id: number; url: string; width: number; height: number } | null;
    icon?: { url: string } | null;
  };
  themeName?: string;
  builder?: { blockTheme: boolean; elementor: boolean };
  colors: { slug: string; name: string; color: string }[];
  fonts: { slug: string; name: string; family: string }[];
  fontSizes: { slug: string; name: string; size: string }[];
  typography: {
    role: string;
    fontFamily: string;
    fontSize: string;
    fontWeight: string;
    lineHeight: string;
    letterSpacing: string;
    textTransform: string;
  }[];
  spacing: { slug: string; name: string; size: string }[];
  radius: { slug: string; name: string; size: string }[];
  layout: { contentSize: string; wideSize: string; gap: string } | null;
  sources: Record<string, SourceName | null>;
  /** When WordPress last changed the design, in unix seconds; 0 or absent when unknown. */
  modifiedAt?: number;
}

export interface KitColor { slug: string; name: string; color: string; role: ColorRole | null; roleLabel?: string; note?: string }
export interface KitFont { slug: string; name: string; family: string; note?: string }
export interface KitTypeStyle {
  role: string;
  fontFamily: string;
  fontSize: string;
  fontWeight: string;
  lineHeight: string;
  letterSpacing: string;
  textTransform: string;
}
export interface KitLength { slug: string; name: string; size: string; px: number | null }
export interface KitLogoVariation { id: string; label: string | null; src: string; surface: string | null; note?: string }
export interface KitIcon { name: string; src?: string }
export interface ContrastPair { fg: KitColor; bg: KitColor; ratio: number; level: WcagLevel }

export interface DesignSystem {
  site: { name: string; host: string; tagline: string; icon: string | null };
  colors: KitColor[];
  fonts: KitFont[];
  fontSizes: KitLength[];
  typography: KitTypeStyle[];
  spacing: KitLength[];
  radius: KitLength[];
  layout: { contentSize: string; wideSize: string; gap: string; columns: number | null } | null;
  logo: {
    variations: KitLogoVariation[];
    /** Where the variations came from: the site's own logo, or files listed in brand-kit.md. */
    source: 'site' | 'guide' | null;
    /** The clear space, minimum size, favicon and incorrect-usage rules are all from brand-kit.md. */
    rulesFromGuide: boolean;
    clearSpace: string | null;
    minSize: string | null;
    favicon: string | null;
    incorrect: string[];
  };
  icons: KitIcon[];
  changes: { text: string; when?: string }[];
  version: string | null;
  sources: Record<'colors' | 'fonts' | 'typography' | 'fontSizes' | 'spacing' | 'radius' | 'layout', SourceName | null>;
  /** When WordPress last changed the design, in milliseconds; null when it did not say. */
  modifiedAt: number | null;
  /** True when WordPress reported live design data (colours, fonts, type, spacing, radius, layout or a site logo). */
  hasLive: boolean;
  /** True when there is anything to show: live data, or a logo, rules or icons from the guide. */
  hasData: boolean;
}

export interface BuildInput {
  wp: WpDesignSystem | null;
  md: ParsedBrandKitMd | null;
  /** Turns a path from brand-kit.md into something an <img> can load. */
  resolveAsset: (path: string) => string | null;
}

// ---- helpers ---------------------------------------------------------------

/** A CSS length in pixels, or null when it depends on context (var, calc, %, vw). */
export function lengthToPx(value: string): number | null {
  const m = /^(-?(?:\d+\.?\d*|\.\d+))(px|rem|em)?$/.exec(value.trim());
  if (!m) return null;
  const n = parseFloat(m[1]);
  return m[2] === 'rem' || m[2] === 'em' ? n * 16 : n;
}

/** `"Playfair Display", Georgia, serif` to `Playfair Display`. */
export function primaryFamily(family: string): string {
  return (family.split(',')[0] ?? '').replace(/^['"\s]+|['"\s]+$/g, '');
}

/** The distinct families a kit uses: headings and body in one font are one family. */
export function familyNames(fonts: { family: string; name: string }[]): string[] {
  const seen = new Set<string>();
  const out: string[] = [];
  for (const f of fonts) {
    const name = primaryFamily(f.family) || f.name;
    if (name && !seen.has(name.toLowerCase())) { seen.add(name.toLowerCase()); out.push(name); }
  }
  return out;
}

/** WP returns bloginfo HTML-escaped ("Sandbox&#039;s WordPress"); the panel renders plain text. */
function decodeEntities(s: string): string {
  if (!s || typeof document === 'undefined') return s;
  const ta = document.createElement('textarea');
  ta.innerHTML = s;
  return ta.value;
}

/** A bare family name is quoted and given a generic fallback; a full stack passes through. */
export function fontStack(family: string): string {
  if (!family) return 'inherit';
  if (family.includes(',') || /^var\(/.test(family) || /^(serif|sans-serif|monospace|system-ui|inherit)$/i.test(family)) return family;
  return `"${family.replace(/^['"]|['"]$/g, '')}", system-ui, sans-serif`;
}

const ROLE_PATTERNS: [ColorRole, RegExp][] = [
  ['primary', /primary|brand|main/],
  ['accent', /accent|secondary|highlight|cta/],
  ['text', /\btext\b|^text|ink|foreground|body|contrast|heading/],
  ['background', /background|^bg\b|^bg-|base|canvas|page/],
  ['surface', /surface|panel|muted|subtle|tertiary/],
];

function roleFrom(...hints: (string | undefined)[]): ColorRole | null {
  for (const hint of hints) {
    if (!hint) continue;
    const h = hint.toLowerCase();
    for (const [role, pattern] of ROLE_PATTERNS) if (pattern.test(h)) return role;
  }
  return null;
}

/**
 * Give every colour a role. Explicit hints (a role written in brand-kit.md, a
 * slug or name that says "primary") come first; a role still missing is then
 * read off the palette itself: the darkest colour is the text, the lightest the
 * background, the most saturated of what is left the brand colour.
 */
export function assignRoles<T extends { slug: string; name: string; color: string; role?: ColorRole | null }>(colors: T[], hints: (string | undefined)[] = []): (T & { role: ColorRole | null })[] {
  /* A role that was WRITTEN (a `role` on the colour, or a hint such as the
     "(primary)" of a brand-kit.md line) is explicit and never touched: two
     colours may both say "primary". */
  const explicit = colors.map((c, i) => c.role ?? (hints[i] ? roleFrom(hints[i]) : null));
  const out = colors.map((c, i) => ({ ...c, role: explicit[i] ?? roleFrom(c.slug, c.name) }));
  /* A role only READ off a name belongs to one colour. "Secondary" and "Accent"
     both read as accent, "Primary Hover" as primary: a written role holds it
     first, else the colour called by the role itself (else the first), and the
     others stay unplaced rather than be mislabelled. */
  const isDerived = (i: number) => explicit[i] === null && out[i].role !== null;
  const called = (c: { slug: string; name: string }, role: ColorRole) => c.slug.toLowerCase() === role || c.name.trim().toLowerCase() === role;
  const owner = new Map<ColorRole, number>();
  explicit.forEach((role, i) => { if (role && !owner.has(role)) owner.set(role, i); });
  out.forEach((c, i) => {
    if (!isDerived(i)) return;
    const role = c.role as ColorRole;
    const held = owner.get(role);
    if (held === undefined || (isDerived(held) && !called(out[held], role) && called(c, role))) owner.set(role, i);
  });
  out.forEach((c, i) => { if (isDerived(i) && owner.get(c.role as ColorRole) !== i) c.role = null; });
  const taken = new Set(out.map((c) => c.role).filter(Boolean));
  const free = out.filter((c) => !c.role && parseColor(c.color));
  const pick = (role: ColorRole, score: (c: (typeof out)[number]) => number, ok: (s: number) => boolean) => {
    if (taken.has(role)) return;
    const best = free.filter((c) => !c.role).sort((a, b) => score(b) - score(a))[0];
    if (best && ok(score(best))) {
      best.role = role;
      taken.add(role);
    }
  };
  const lum = (c: { color: string }) => luminance(parseColor(c.color)!);
  pick('text', (c) => -lum(c), (s) => -s < 0.2);
  pick('background', (c) => lum(c), (s) => s > 0.6);
  pick('accent', (c) => saturation(c.color), (s) => s > 0.15);
  return out;
}

function sortedByPx(list: KitLength[]): KitLength[] {
  if (list.some((l) => l.px === null)) return list;
  return [...list].sort((a, b) => (a.px as number) - (b.px as number));
}

const toLengths = (list: { slug: string; name: string; size: string }[]): KitLength[] =>
  list.map((l) => ({ slug: l.slug, name: l.name, size: l.size, px: lengthToPx(l.size) }));

/** Where a logo variation sits: the colour its brand-kit.md hint names. */
function resolveSurface(on: string | undefined, colors: KitColor[]): string | null {
  const byRole = (role: ColorRole) => colors.find((c) => c.role === role)?.color ?? null;
  if (!on) return byRole('background');
  if (parseColor(on)) return on;
  const h = on.toLowerCase();
  if (/dark|revers|brand|primary/.test(h)) return byRole('primary') ?? byRole('text');
  if (/accent/.test(h)) return byRole('accent');
  if (/surface|sand|muted/.test(h)) return byRole('surface');
  if (/photo|image/.test(h)) return byRole('text');
  return byRole('background');
}

/** The type roles' families when a source leaves them implicit. */
function inheritFamilies(styles: KitTypeStyle[], fonts: KitFont[]): KitTypeStyle[] {
  const named = (re: RegExp) => fonts.find((f) => re.test(`${f.slug} ${f.name}`.toLowerCase()))?.family;
  const first = (family: string) => family.split(',')[0].trim().replace(/^["']|["']$/g, '').toLowerCase();
  // The body row, when the theme sets it, names the body font; a heading font is then any other listed family.
  const bodyRow = styles.find((s) => s.role === 'body' && s.fontFamily)?.fontFamily;
  const body = named(/body|text|base|copy/) ?? bodyRow ?? fonts[1]?.family ?? fonts[0]?.family ?? '';
  const mono = (f: KitFont) => /mono|code|courier|consolas/i.test(`${f.name} ${f.family}`);
  const other = fonts.find((f) => !mono(f) && first(f.family) !== first(body))?.family;
  const heading = named(/head|display|title/) ?? other ?? body;
  return styles.map((s) => {
    const isHeading = /^h[1-6]$/.test(s.role);
    if (s.fontFamily && !(isHeading && heading && first(s.fontFamily) === first(body) && first(heading) !== first(body))) return s;
    return { ...s, fontFamily: isHeading ? heading : body };
  });
}

// ---- the merge ---------------------------------------------------------------

/** The theme's stock palette slots (Twenty Twenty-Five: base, contrast, accent-1..6), not a brand's own colours. */
export const isThemeDefaultColor = (slug: string): boolean => /^(base|contrast|accent-?[1-6])$/i.test(slug);

export function buildDesignSystem({ wp, md, resolveAsset }: BuildInput): DesignSystem {
  const wpColors = wp?.colors ?? [];
  /* When the site has colours of its own, the theme's stock slots take no role: they are
     placeholders the page never uses, and must not become the text, accent or primary. */
  const hasOwn = wpColors.some((c) => !isThemeDefaultColor(c.slug));
  const inRoles = hasOwn ? wpColors.filter((c) => !isThemeDefaultColor(c.slug)) : wpColors;
  const assigned = new Map(assignRoles(inRoles.map((c) => ({ slug: c.slug, name: c.name, color: c.color, role: null as ColorRole | null }))).map((c) => [c.slug, c.role]));
  const colors: KitColor[] = wpColors.map((c) => ({ slug: c.slug, name: c.name, color: c.color, role: assigned.get(c.slug) ?? null }));

  const fonts: KitFont[] = (wp?.fonts ?? []).map((f) => ({ ...f }));
  const fontSizes = toLengths(wp?.fontSizes ?? []);
  const spacing = sortedByPx(toLengths(wp?.spacing ?? []));
  const radius = toLengths(wp?.radius ?? []);

  // Type scale: per-role type from Global Styles; without it, the font-size scale (real sizes) in the body font.
  const wpScale: KitTypeStyle[] = (wp?.typography ?? []).map((s) => ({ ...s }));
  const scaleFromSizes: KitTypeStyle[] = fontSizes.map((s) => ({
    role: s.name, fontFamily: '', fontSize: s.size, fontWeight: '', lineHeight: '', letterSpacing: '', textTransform: '',
  }));
  const typography = inheritFamilies(wpScale.length ? wpScale : scaleFromSizes, fonts);
  const typographySource: SourceName | null = wpScale.length ? ((wp?.sources.typography ?? 'theme.json') as SourceName) : scaleFromSizes.length ? ((wp?.sources.fontSizes ?? 'theme.json') as SourceName) : null;

  const layout = wp?.layout ? { ...wp.layout, columns: null } : null;

  // Logo: the guide's files (labelled as the guide's), else the site's own logo from WordPress.
  const variations: KitLogoVariation[] = [];
  (md?.logo.variations ?? []).forEach((v, i) => {
    const src = resolveAsset(v.src);
    if (src) variations.push({ id: `md-${i}`, label: v.label, src, surface: resolveSurface(v.on, colors), note: v.note });
  });
  const guideLogo = variations.length > 0;
  if (!guideLogo && wp?.site.logo?.url) {
    variations.push({ id: 'site-logo', label: null, src: wp.site.logo.url, surface: resolveSurface(undefined, colors) });
  }
  const guideRules = Boolean(md?.logo.clearSpace || md?.logo.minSize || md?.logo.favicon || md?.logo.incorrect.length);

  const icons: KitIcon[] = (md?.icons ?? []).map((i) => ({ name: i.name, src: i.src ? resolveAsset(i.src) ?? undefined : undefined }));

  const kit: DesignSystem = {
    site: {
      name: decodeEntities(wp?.site.name || ''),
      host: wp?.site.host || '',
      tagline: decodeEntities(wp?.site.tagline || ''),
      icon: wp?.site.icon?.url ?? null,
    },
    colors,
    fonts,
    fontSizes,
    typography,
    spacing,
    radius,
    layout,
    logo: {
      variations,
      source: variations.length ? (guideLogo ? 'guide' : 'site') : null,
      clearSpace: md?.logo.clearSpace ?? null,
      minSize: md?.logo.minSize ?? null,
      favicon: md?.logo.favicon ?? null,
      incorrect: md?.logo.incorrect ?? [],
      rulesFromGuide: guideRules,
    },
    icons,
    changes: md?.changes ?? [],
    version: md?.version ?? null,
    modifiedAt: wp?.modifiedAt && wp.modifiedAt > 0 ? wp.modifiedAt * 1000 : null,
    sources: {
      colors: colors.length ? ((wp?.sources.colors ?? 'theme.json') as SourceName) : null,
      fonts: fonts.length ? ((wp?.sources.fonts ?? 'theme.json') as SourceName) : null,
      typography: typographySource,
      fontSizes: fontSizes.length ? ((wp?.sources.fontSizes ?? 'theme.json') as SourceName) : null,
      spacing: spacing.length ? ((wp?.sources.spacing ?? 'theme.json') as SourceName) : null,
      radius: radius.length ? ((wp?.sources.radius ?? 'theme.json') as SourceName) : null,
      layout: layout ? ((wp?.sources.layout ?? 'theme.json') as SourceName) : null,
    },
    hasLive: false,
    hasData: false,
  };
  /* "Live" is design data WordPress itself reported (a site logo counts). Guide
     logos, rules and icons are shown, but never make the kit "live". */
  kit.hasLive = Boolean(colors.length || fonts.length || typography.length || spacing.length || radius.length || layout || wp?.site.logo?.url);
  kit.hasData = kit.hasLive || guideLogo || guideRules || icons.length > 0;
  return kit;
}

// ---- derived views -------------------------------------------------------------

export function colorByRole(kit: DesignSystem, role: ColorRole): KitColor | null {
  return kit.colors.find((c) => c.role === role) ?? null;
}

/**
 * The text-on-background pairs the palette implies, measured. Only pairs where
 * both colours are known and measurable are returned.
 */
export function contrastPairs(kit: DesignSystem): ContrastPair[] {
  const text = colorByRole(kit, 'text');
  const bg = colorByRole(kit, 'background');
  const primary = colorByRole(kit, 'primary');
  const accent = colorByRole(kit, 'accent');
  const surface = colorByRole(kit, 'surface');
  const wanted: [KitColor | null, KitColor | null][] = [
    [text, bg],
    [primary, bg],
    [bg, primary],
    [accent, bg],
    [text, surface],
  ];
  const out: ContrastPair[] = [];
  for (const [fg, back] of wanted) {
    if (!fg || !back) continue;
    const ratio = contrastRatio(fg.color, back.color);
    if (ratio !== null) out.push({ fg, bg: back, ratio, level: wcagLevel(ratio) });
  }
  return out;
}

/** How many of the measured pairs reach WCAG AA for normal text. */
export function contrastHealth(pairs: ContrastPair[]): { pass: number; total: number } {
  return { pass: pairs.filter((p) => p.ratio >= 4.5).length, total: pairs.length };
}
