import { describe, expect, it } from 'vitest';
import {
  assignRoles, buildDesignSystem, colorByRole, contrastHealth, contrastPairs, familyNames, fontStack, lengthToPx, primaryFamily,
  type BuildInput, type WpDesignSystem,
} from './designSystem';
import { parseBrandKitMd } from './brandKitMd';

const wp = (over: Partial<WpDesignSystem> = {}): WpDesignSystem => ({
  site: { name: 'Acme Home', tagline: 'Warm homes', url: 'https://acme.test', host: 'acme.test', logo: null, icon: null },
  colors: [], fonts: [], fontSizes: [], typography: [], spacing: [], radius: [], layout: null,
  sources: {},
  ...over,
});

const build = (over: Partial<BuildInput> = {}) =>
  buildDesignSystem({ wp: null, md: null, resolveAsset: (p) => `/served/${p}`, ...over });

describe('lengthToPx', () => {
  it('converts what can be measured and refuses what depends on context', () => {
    expect(lengthToPx('16px')).toBe(16);
    expect(lengthToPx('1.5rem')).toBe(24);
    expect(lengthToPx('8')).toBe(8);
    expect(lengthToPx('clamp(1rem, 5vw, 4rem)')).toBeNull();
    expect(lengthToPx('50%')).toBeNull();
  });
});

describe('fonts', () => {
  it('names the first family of a stack', () => {
    expect(primaryFamily('"Playfair Display", Georgia, serif')).toBe('Playfair Display');
    expect(primaryFamily("'Poppins'")).toBe('Poppins');
  });

  it('quotes a bare family name, passes a stack through', () => {
    expect(fontStack('Playfair Display')).toBe('"Playfair Display", system-ui, sans-serif');
    expect(fontStack('Georgia, serif')).toBe('Georgia, serif');
    expect(fontStack('')).toBe('inherit');
  });
});

describe('familyNames', () => {
  it('counts a font used for headings and body once, in either spelling', () => {
    expect(familyNames([
      { name: 'Headings', family: 'Manrope' },
      { name: 'Body', family: '"manrope", sans-serif' },
    ])).toEqual(['Manrope']);
    expect(familyNames([
      { name: 'Headings', family: 'Playfair Display, serif' },
      { name: 'Body', family: 'Lato' },
    ])).toEqual(['Playfair Display', 'Lato']);
  });
});

describe('font stacks', () => {
  it("uses the live site's font list as written, never a guide's", () => {
    const kit = build({
      md: parseBrandKitMd('## Typography\n- Headings: Comic Sans'),
      wp: wp({ fonts: [{ slug: 'heading', name: 'Heading', family: 'Playfair Display, Georgia, serif' }] }),
    });
    expect(kit.fonts).toEqual([{ slug: 'heading', name: 'Heading', family: 'Playfair Display, Georgia, serif' }]);
  });
});

describe('assignRoles', () => {
  it('reads roles from slugs, names and explicit hints', () => {
    const roles = assignRoles(
      [
        { slug: 'primary', name: 'Forest', color: '#2f4c3c' },
        { slug: 'x', name: 'Clay', color: '#b8643f' },
        { slug: 'bg', name: 'Page', color: '#f4efe6' },
      ],
      [undefined, 'accent', undefined],
    );
    expect(roles.map((c) => c.role)).toEqual(['primary', 'accent', 'background']);
  });

  it('fills a missing role from the palette: darkest is text, lightest is background; the leftover vivid one is the accent, never a guessed primary', () => {
    const roles = assignRoles([
      { slug: 'one', name: 'One', color: '#101010' },
      { slug: 'two', name: 'Two', color: '#fafafa' },
      { slug: 'three', name: 'Three', color: '#cc3366' },
    ]);
    expect(roles.map((c) => c.role)).toEqual(['text', 'background', 'accent']);
  });

  it('gives a role read off a name to one colour: the one called by the role, not a variant', () => {
    const roles = assignRoles([
      { slug: 'secondary', name: 'Secondary', color: '#8a8a8a' },
      { slug: 'accent', name: 'Accent', color: '#d4af37' },
      { slug: 'accent-hover', name: 'Accent Hover', color: '#f0c94a' },
      { slug: 'text', name: 'Text', color: '#f5f0e6' },
      { slug: 'text-muted', name: 'Text Muted', color: '#a89f8c' },
    ]);
    // the variants do not claim a role they only resemble
    expect(roles.map((c, i) => (c.role === 'accent' ? i : -1)).filter((i) => i >= 0)).toEqual([1]);
    expect(roles.map((c, i) => (c.role === 'text' ? i : -1)).filter((i) => i >= 0)).toEqual([3]);
  });

  it('keeps every role a brand-kit.md writes, even when two colours share it', () => {
    const roles = assignRoles([
      { slug: 'a', name: 'Forest', color: '#2f4c3c', role: 'primary' },
      { slug: 'b', name: 'Moss', color: '#4c6c3c', role: 'primary' },
      { slug: 'primary', name: 'Primary', color: '#111111' },
    ]);
    expect(roles[0].role).toBe('primary');
    expect(roles[1].role).toBe('primary');
    expect(roles[2].role).not.toBe('primary');
  });

  it('does not invent a text role when no colour is dark enough', () => {
    const roles = assignRoles([{ slug: 'a', name: 'A', color: '#aaaaaa' }, { slug: 'b', name: 'B', color: '#bbbbbb' }]);
    expect(roles.some((c) => c.role === 'text')).toBe(false);
  });
});

describe('buildDesignSystem: live data only', () => {
  const live = wp({
    colors: [{ slug: 'primary', name: 'Primary', color: '#c9a227' }, { slug: 'text', name: 'Text', color: '#f5f0e6' }],
    fonts: [{ slug: 'heading', name: 'Heading', family: 'Playfair Display, Georgia, serif' }],
    spacing: [{ slug: 'sm', name: 'Sm', size: '0.5rem' }],
    radius: [{ slug: 'md', name: 'Md', size: '4px' }],
    layout: { contentSize: '645px', wideSize: '1340px', gap: '1.2rem' },
    sources: { colors: 'theme.json', fonts: 'theme.json', spacing: 'theme.json', radius: 'tokens', layout: 'theme.json' },
  });
  const guide = parseBrandKitMd('---\nname: Other Brand\nversion: 2\n---\n## Colors\n- One (primary): #FF0000\n## Typography\n- Headings: Georgia\n## Layout\n- 12 columns');

  it('takes colours, fonts, spacing, radius, layout and the site name from WordPress, whatever the guide says', () => {
    const kit = build({ wp: live, md: guide });
    expect(kit.colors.map((c) => c.color)).toEqual(['#c9a227', '#f5f0e6']);
    expect(kit.fonts[0].family).toBe('Playfair Display, Georgia, serif');
    expect(kit.spacing.map((s) => s.size)).toEqual(['0.5rem']);
    expect(kit.radius.map((s) => s.size)).toEqual(['4px']);
    expect(kit.layout).toEqual({ contentSize: '645px', wideSize: '1340px', gap: '1.2rem', columns: null });
    expect(kit.site.name).toBe('Acme Home');
    expect(kit.sources.colors).toBe('theme.json');
    expect(kit.sources.radius).toBe('tokens');
  });

  it('shows nothing for a section WordPress did not answer, even when the guide lists it', () => {
    const kit = build({ wp: wp(), md: guide });
    expect(kit.colors).toEqual([]);
    expect(kit.fonts).toEqual([]);
    expect(kit.layout).toBeNull();
    expect(kit.sources.colors).toBeNull();
    expect(kit.hasLive).toBe(false);
    expect(kit.hasData).toBe(false);
    expect(kit.site.name).toBe('Acme Home');
  });

  it('is empty, not broken, when even the WordPress call failed', () => {
    const kit = build({ md: guide });
    expect(kit.hasLive).toBe(false);
    expect(kit.hasData).toBe(false);
    expect(kit.site.name).toBe('');
  });

  it('is live only when WordPress reported design data', () => {
    expect(build({ wp: live }).hasLive).toBe(true);
    expect(build({ wp: wp({ site: { name: 'A', logo: { id: 1, url: 'https://a.test/l.png', width: 1, height: 1 } } }) }).hasLive).toBe(true);
  });

  it('shows the type scale from the font sizes when WordPress has no per-role type', () => {
    const kit = build({
      wp: wp({ fontSizes: [{ slug: 'm', name: 'Medium', size: '1rem' }], fonts: [{ slug: 'body', name: 'Body', family: 'Poppins' }], sources: { fontSizes: 'theme.json' } }),
    });
    expect(kit.typography.map((s) => s.role)).toEqual(['Medium']);
    expect(kit.typography[0].fontFamily).toBe('Poppins');
  });

  it('gives a heading role the heading font and body the body font when a source leaves them implicit', () => {
    const kit = build({
      wp: wp({
        fonts: [{ slug: 'heading', name: 'Heading', family: 'Playfair' }, { slug: 'body', name: 'Body', family: 'Poppins' }],
        typography: [
          { role: 'h1', fontFamily: '', fontSize: '2rem', fontWeight: '', lineHeight: '', letterSpacing: '', textTransform: '' },
          { role: 'body', fontFamily: '', fontSize: '1rem', fontWeight: '', lineHeight: '', letterSpacing: '', textTransform: '' },
        ],
      }),
    });
    expect(kit.typography.map((s) => s.fontFamily)).toEqual(['Playfair', 'Poppins']);
  });

  it('sorts a fully measurable spacing scale ascending and leaves a mixed one alone', () => {
    const sorted = build({ wp: wp({ spacing: [{ slug: 'b', name: 'B', size: '2rem' }, { slug: 'a', name: 'A', size: '8px' }] }) });
    expect(sorted.spacing.map((s) => s.size)).toEqual(['8px', '2rem']);
    const mixed = build({ wp: wp({ spacing: [{ slug: 'b', name: 'B', size: 'clamp(1rem,2vw,3rem)' }, { slug: 'a', name: 'A', size: '8px' }] }) });
    expect(mixed.spacing.map((s) => s.size)).toEqual(['clamp(1rem,2vw,3rem)', '8px']);
  });

  it('ignores the roles a guide writes: roles come from the live colours', () => {
    const kit = build({
      wp: wp({ colors: [{ slug: 'brand', name: 'Brand', color: '#2f4c3c' }, { slug: 'paper', name: 'Paper', color: '#f4efe6' }, { slug: 'ink', name: 'Ink', color: '#101010' }] }),
      md: parseBrandKitMd('## Colors\n- Brand (accent): #2F4C3C'),
    });
    expect(kit.colors.find((c) => c.slug === 'brand')?.role).not.toBe('accent');
  });
});

describe('what only the guide can hold', () => {
  it("lists logo files, rules and icons from the guide, marked as the guide's", () => {
    const md = parseBrandKitMd('## Logo\n- Primary: logo/p.svg (on light)\nClear space: Half the mark\n## Icons\n- Home\n## Recent changes\n- Forest applied | 2h ago');
    const kit = build({ wp: wp(), md });
    expect(kit.logo.variations.map((v) => v.src)).toEqual(['/served/logo/p.svg']);
    expect(kit.logo.source).toBe('guide');
    expect(kit.logo.rulesFromGuide).toBe(true);
    expect(kit.icons.map((i) => i.name)).toEqual(['Home']);
    expect(kit.changes).toHaveLength(1);
    // guide content shows, but never makes the kit live
    expect(kit.hasData).toBe(true);
    expect(kit.hasLive).toBe(false);
  });

  it('puts a logo on the live background colour when the guide says "on light"', () => {
    const kit = build({
      wp: wp({ colors: [{ slug: 'background', name: 'Background', color: '#f4efe6' }, { slug: 'text', name: 'Text', color: '#111111' }] }),
      md: parseBrandKitMd('## Logo\n- Primary: logo/p.svg (on light)\n- Reversed: logo/r.svg (on dark)'),
    });
    expect(kit.logo.variations[0].surface).toBe('#f4efe6');
  });

  it('drops a file the resolver refuses', () => {
    const md = parseBrandKitMd('## Logo\n- Evil: javascript.svg');
    expect(build({ md, resolveAsset: () => null }).logo.variations).toEqual([]);
  });

  it("uses the WordPress site logo when the guide lists none, and calls it the site's", () => {
    const kit = build({ wp: wp({ site: { name: 'A', logo: { id: 3, url: 'https://acme.test/logo.png', width: 10, height: 10 } } }) });
    expect(kit.logo.variations).toHaveLength(1);
    expect(kit.logo.variations[0].label).toBeNull();
    expect(kit.logo.source).toBe('site');
    expect(kit.logo.rulesFromGuide).toBe(false);
  });

  it('has no logo source when there is no logo at all', () => {
    expect(build({ wp: wp() }).logo.source).toBeNull();
  });
});

describe('contrast', () => {
  const kit = build({
    wp: wp({ colors: [
      { slug: 'text', name: 'Ink', color: '#1a1a1a' }, { slug: 'background', name: 'Cream', color: '#f4efe6' },
      { slug: 'primary', name: 'Forest', color: '#2f4c3c' }, { slug: 'accent', name: 'Clay', color: '#b8643f' },
    ] }),
  });

  it('measures text, brand and accent against the background', () => {
    const pairs = contrastPairs(kit);
    expect(pairs.map((p) => `${p.fg.role}/${p.bg.role}`)).toEqual(['text/background', 'primary/background', 'background/primary', 'accent/background']);
    expect(pairs[0].level).toBe('AAA');
  });

  it('counts how many pairs reach AA', () => {
    const health = contrastHealth(contrastPairs(kit));
    expect(health.total).toBe(4);
    expect(health.pass).toBeGreaterThanOrEqual(3);
  });

  it('has no pairs without a background and a text colour', () => {
    expect(contrastPairs(build({ wp: wp({ colors: [{ slug: 'primary', name: 'Forest', color: '#2f4c3c' }] }) }))).toEqual([]);
    expect(colorByRole(kit, 'text')?.name).toBe('Ink');
  });
});

describe('heading font when the theme names no heading slot', () => {
  it('uses the family that is not the body font, even if headings inherited the body font', () => {
    const kit = buildDesignSystem({
      wp: {
        site: { name: 'S', tagline: '', icon: null, logo: null },
        sources: { colors: null, fonts: 'theme.json', typography: 'theme.json', fontSizes: null, spacing: null, radius: null, layout: null },
        fonts: [
          { slug: 'manrope', name: 'Manrope', family: 'Manrope, sans-serif' },
          { slug: 'cormorant', name: 'Cormorant Garamond', family: 'Cormorant Garamond, serif' },
        ],
        typography: [
          { role: 'body', fontFamily: 'Manrope, sans-serif', fontSize: '16px', fontWeight: '', lineHeight: '', letterSpacing: '', textTransform: '' },
          { role: 'h1', fontFamily: 'Manrope, sans-serif', fontSize: '40px', fontWeight: '', lineHeight: '', letterSpacing: '', textTransform: '' },
        ],
      } as never,
      md: null,
      resolveAsset: (s: string) => s,
    } as never);
    expect(kit.typography.find((s) => s.role === 'h1')?.fontFamily).toMatch(/Cormorant/);
    expect(kit.typography.find((s) => s.role === 'body')?.fontFamily).toMatch(/Manrope/);
  });
});

describe('heading font on a one-font site with a code font', () => {
  it('keeps headings in the body font instead of the monospace family', () => {
    const row = (role: string) => ({ role, fontFamily: 'Manrope, sans-serif', fontSize: '16px', fontWeight: '', lineHeight: '', letterSpacing: '', textTransform: '' });
    const kit = buildDesignSystem({
      wp: {
        site: { name: 'S', tagline: '', icon: null, logo: null },
        sources: { colors: null, fonts: 'theme.json', typography: 'theme.json', fontSizes: null, spacing: null, radius: null, layout: null },
        fonts: [
          { slug: 'manrope', name: 'Manrope', family: 'Manrope, sans-serif' },
          { slug: 'fira-code', name: 'Fira Code', family: '"Fira Code", monospace' },
        ],
        typography: [row('body'), row('h1')],
      } as never,
      md: null,
      resolveAsset: (s: string) => s,
    } as never);
    expect(kit.typography.find((s) => s.role === 'h1')?.fontFamily).toMatch(/Manrope/);
  });
});
