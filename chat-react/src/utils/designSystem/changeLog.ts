import type { DesignSystem } from './designSystem';

/* The Design System's own change history. WordPress keeps no record of when a
   colour or a font changed, so the panel keeps one: it remembers the last live
   values it saw for a site (in this browser) and, when a later read differs,
   logs what changed and when. The first read for a site only sets the baseline,
   so nothing is invented, and nothing from the workspace guide goes in here.

   The time of a change is WordPress's own "last modified" time for the design
   when that falls after the previous read (so a change made while the panel was
   closed keeps its real time), and otherwise the moment the panel saw it. */

export type ChangeKind = 'changed' | 'added' | 'removed';
export type ChangeGroup = 'color' | 'font' | 'space' | 'radius' | 'layout';
export interface ChangeEntry { kind: ChangeKind; group: ChangeGroup; label: string; from?: string; to?: string; at: number }
export type Snapshot = Record<string, { group: ChangeGroup; label: string; value: string }>;

/** How the values that have no name of their own are labelled (translated by the caller). */
export interface SnapshotLabels {
  content: string;
  wide: string;
  gap: string;
  space: (name: string) => string;
  radius: (name: string) => string;
}

const MAX_ENTRIES = 20;
const MAX_PER_READ = 12;
const GROUPS: ChangeGroup[] = ['color', 'font', 'space', 'radius', 'layout'];

/** The live values the panel tracks, flattened to `key → { group, label, value }`. */
export function snapshotOf(kit: DesignSystem, l: SnapshotLabels): Snapshot {
  const out: Snapshot = {};
  for (const c of kit.colors) out[`color:${c.slug}:${c.name}`] = { group: 'color', label: c.name, value: c.color.toUpperCase() };
  for (const f of kit.fonts) out[`font:${f.slug}`] = { group: 'font', label: f.name, value: f.family };
  for (const s of kit.spacing) out[`space:${s.slug}`] = { group: 'space', label: l.space(s.name || s.slug), value: s.size };
  for (const r of kit.radius) out[`radius:${r.slug}`] = { group: 'radius', label: l.radius(r.name || r.slug), value: r.size };
  if (kit.layout?.contentSize) out['layout:content'] = { group: 'layout', label: l.content, value: kit.layout.contentSize };
  if (kit.layout?.wideSize) out['layout:wide'] = { group: 'layout', label: l.wide, value: kit.layout.wideSize };
  if (kit.layout?.gap) out['layout:gap'] = { group: 'layout', label: l.gap, value: kit.layout.gap };
  return out;
}

/** What differs between two snapshots, all stamped with `at`. */
export function diffSnapshots(prev: Snapshot, next: Snapshot, at: number): ChangeEntry[] {
  const out: ChangeEntry[] = [];
  for (const key of Object.keys(next)) {
    const n = next[key];
    const p = prev[key];
    if (!p) out.push({ kind: 'added', group: n.group, label: n.label, to: n.value, at });
    else if (p.value !== n.value) out.push({ kind: 'changed', group: n.group, label: n.label, from: p.value, to: n.value, at });
  }
  for (const key of Object.keys(prev)) {
    if (!next[key]) out.push({ kind: 'removed', group: prev[key].group, label: prev[key].label, from: prev[key].value, at });
  }
  return out.slice(0, MAX_PER_READ);
}

interface Stored { snapshot: Snapshot | null; entries: ChangeEntry[]; readAt?: number }

const keyFor = (host: string) => `wpos-design-system-history:${host || 'site'}`;

function load(host: string): Stored {
  try {
    const raw = window.localStorage.getItem(keyFor(host));
    if (!raw) return { snapshot: null, entries: [] };
    const data = JSON.parse(raw) as Partial<Stored>;
    return {
      snapshot: data.snapshot && typeof data.snapshot === 'object' ? data.snapshot : null,
      readAt: typeof data.readAt === 'number' ? data.readAt : undefined,
      entries: Array.isArray(data.entries)
        ? data.entries
            .filter((e) => e && typeof e.at === 'number' && typeof e.label === 'string')
            .map((e) => ({ ...e, group: GROUPS.includes(e.group) ? e.group : 'color' as ChangeGroup }))
            .slice(0, MAX_ENTRIES)
        : [],
    };
  } catch {
    return { snapshot: null, entries: [] };
  }
}

function save(host: string, data: Stored): void {
  try {
    window.localStorage.setItem(keyFor(host), JSON.stringify(data));
  } catch {
    // storage blocked or full: the log simply does not persist
  }
}

/** The stored history for a site, newest first. */
export function readHistory(host: string): ChangeEntry[] {
  return load(host).entries;
}

/**
 * When a change happened: WordPress's own last-modified time for the design when
 * it falls after the previous read and not in the future (the change was made
 * while the panel was not looking), else the moment it was seen.
 */
export function changeTime(previousReadAt: number | undefined, now: number, modifiedAt: number | null | undefined): number {
  if (modifiedAt && modifiedAt <= now && modifiedAt > (previousReadAt ?? 0)) return modifiedAt;
  return now;
}

/**
 * Record a live read: the first one for a site sets the baseline; a later one that
 * differs logs the differences, newest first. `modifiedAt` is WordPress's last
 * modified time of the design in milliseconds, when it reports one.
 */
export function recordLiveRead(host: string, next: Snapshot, now: number, modifiedAt?: number | null): ChangeEntry[] {
  if (!Object.keys(next).length) return readHistory(host);
  const stored = load(host);
  if (!stored.snapshot) {
    save(host, { snapshot: next, entries: stored.entries, readAt: now });
    return stored.entries;
  }
  const changes = diffSnapshots(stored.snapshot, next, changeTime(stored.readAt, now, modifiedAt));
  if (!changes.length) {
    save(host, { ...stored, readAt: now });
    return stored.entries;
  }
  const entries = [...changes, ...stored.entries].slice(0, MAX_ENTRIES);
  save(host, { snapshot: next, entries, readAt: now });
  return entries;
}

/** "just now", "5m ago", "2h ago", "3d ago", in the compact form the design uses. */
export function agoKey(at: number, now: number): { key: 'now' | 'minutes' | 'hours' | 'days'; n: number } {
  const s = Math.max(0, Math.round((now - at) / 1000));
  if (s < 60) return { key: 'now', n: 0 };
  if (s < 3600) return { key: 'minutes', n: Math.floor(s / 60) };
  if (s < 86400) return { key: 'hours', n: Math.floor(s / 3600) };
  return { key: 'days', n: Math.floor(s / 86400) };
}
