import type { DesignSystem } from '../../../utils/designSystem/designSystem';
import { primaryFamily } from '../../../utils/designSystem/designSystem';
import type { PageId } from './shared';

/* "Find anything on this site": a flat search over what the kit holds. Each hit
   names the page it lives on, so picking one opens that page. */

export interface SearchHit {
  id: string;
  page: PageId;
  label: string;
  /** What kind of thing it is, e.g. the page's name. */
  kind: string;
  swatch?: string;
}

const MAX_HITS = 8;

/** The words a layout value is found by, in the interface language. */
export interface LayoutLabels { grid: string; content: string; wide: string; gap: string; columns: (count: number) => string }

export function searchKit(kit: DesignSystem, query: string, pageLabels: Record<PageId, string>, layoutLabels?: LayoutLabels): SearchHit[] {
  const q = query.trim().toLowerCase();
  if (!q) return [];

  const hits: SearchHit[] = [];
  const add = (hit: SearchHit, ...haystack: (string | undefined)[]) => {
    if (haystack.some((h) => h && h.toLowerCase().includes(q))) hits.push(hit);
  };

  (Object.keys(pageLabels) as PageId[]).forEach((page) => add({ id: `page:${page}`, page, label: pageLabels[page], kind: pageLabels.overview }, pageLabels[page]));
  kit.colors.forEach((c) => add({ id: `color:${c.slug}:${c.color}`, page: 'colors', label: c.name, kind: pageLabels.colors, swatch: c.color }, c.name, c.color, c.roleLabel, c.role ?? undefined, c.note));
  kit.fonts.forEach((f) => add({ id: `font:${f.slug}:${f.family}`, page: 'typography', label: primaryFamily(f.family) || f.name, kind: pageLabels.typography }, f.name, f.family, f.note));
  kit.typography.forEach((s) => add({ id: `type:${s.role}`, page: 'typography', label: `${s.role.toUpperCase()} ${s.fontSize}`.trim(), kind: pageLabels.typography }, s.role, s.fontSize, s.fontFamily));
  kit.spacing.forEach((s) => add({ id: `space:${s.slug}:${s.size}`, page: 'spacing', label: s.name || s.size, kind: pageLabels.spacing }, s.name, s.size, s.slug));
  kit.radius.forEach((r) => add({ id: `radius:${r.slug}:${r.size}`, page: 'spacing', label: r.name || r.size, kind: pageLabels.spacing }, r.name, r.size));
  if (kit.layout && layoutLabels) {
    const { contentSize, wideSize, gap, columns } = kit.layout;
    const layout = (id: string, name: string, value: string) =>
      value && add({ id: `layout:${id}`, page: 'spacing', label: `${name} ${value}`, kind: pageLabels.spacing }, name, value, layoutLabels.grid);
    layout('content', layoutLabels.content, contentSize);
    layout('wide', layoutLabels.wide, wideSize);
    layout('gap', layoutLabels.gap, gap);
    if (columns) layout('columns', layoutLabels.columns(columns), String(columns));
  }
  kit.icons.forEach((i) => add({ id: `icon:${i.name}`, page: 'spacing', label: i.name, kind: pageLabels.spacing }, i.name));
  kit.logo.variations.forEach((v) => add({ id: `logo:${v.id}`, page: 'logo', label: v.label ?? kit.site.name, kind: pageLabels.logo }, v.label ?? undefined, v.note));
  kit.changes.forEach((c, i) => add({ id: `change:${i}`, page: 'overview', label: c.text, kind: pageLabels.overview }, c.text));

  return hits.slice(0, MAX_HITS);
}
