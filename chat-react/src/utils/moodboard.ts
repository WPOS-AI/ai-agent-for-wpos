import type { Moodboard } from '../types';
import { t as translate } from '../i18n';

/* Readers for the moodboard entries the design-research tools write (see
   add_to_moodboard in the backend). The agent fills `data` freely, so every
   field is checked rather than trusted. */

export interface MoodboardColor { hex: string; name?: string }
export interface MoodboardFont { fontFamily: string; fontSize: string; fontWeight: string; label: string }
export interface MoodboardImage { id: string; src?: string; href?: string; caption?: string; kind: string }

const str = (v: unknown): string | undefined => (typeof v === 'string' && v.trim() ? v.trim() : undefined);
const isWebUrl = (v: unknown): v is string => typeof v === 'string' && /^https?:\/\//i.test(v);
const SERVE_PREFIX = '/api/upload/serve/';
/* A serve URL never contains a dot-segment, plain or percent-encoded. */
const isImageSrc = (v: unknown): v is string =>
  isWebUrl(v) || (typeof v === 'string' && v.startsWith(SERVE_PREFIX) && !/(\.|%2e)(\.|%2e)/i.test(v));

/* The backend signs workspace images as URLs relative to itself
   (/api/upload/serve/<site>/<path>?exp=&sig=). The chat runs on the WordPress
   host, so anchor them on the configured API base (which ends in /api). */
function resolveSrc(v: string): string | undefined {
  if (/^https?:\/\//i.test(v)) return v;
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const apiUrl: string | undefined = ((window as any).wposConfig ?? (window as any).wpchatNext)?.apiUrl;
  return apiUrl ? `${apiUrl.replace(/\/+$/, '')}${v.slice('/api'.length)}` : undefined;
}

/** Palette colours, in entry order, without repeats. */
export function moodboardColors(board: Moodboard | null): MoodboardColor[] {
  if (!board) return [];
  const seen = new Set<string>();
  const out: MoodboardColor[] = [];
  for (const e of board.entries) {
    if (e.type !== 'palette' && e.type !== 'color_palette') continue;
    const colors = (e.data as any)?.colors;
    if (!Array.isArray(colors)) continue;
    for (const c of colors) {
      const hex = typeof c === 'string' ? c : str(c?.hex) ?? str(c?.value);
      if (!hex || seen.has(hex.toLowerCase())) continue;
      seen.add(hex.toLowerCase());
      out.push({ hex, name: typeof c === 'object' ? str(c?.name) : undefined });
    }
  }
  return out;
}

/** One heading and one body sample per typography entry. */
export function moodboardFonts(board: Moodboard | null): MoodboardFont[] {
  if (!board) return [];
  const out: MoodboardFont[] = [];
  for (const e of board.entries) {
    if (e.type !== 'typography') continue;
    const d = (e.data ?? {}) as any;
    const heading = str(d.heading);
    const body = str(d.body);
    if (heading) out.push({ fontFamily: heading, fontSize: '28px', fontWeight: '600', label: translate('notify.moodboard.headingSample', { font: heading }) });
    if (body) out.push({ fontFamily: body, fontSize: '16px', fontWeight: 'normal', label: translate('notify.moodboard.bodySample', { font: body }) });
    // Older shape: one sample with explicit metrics.
    const family = str(d.fontFamily);
    if (!heading && !body && family) {
      out.push({ fontFamily: family, fontSize: str(d.fontSize) ?? '16px', fontWeight: str(d.fontWeight) ?? 'normal', label: str(d.label) ?? family });
    }
  }
  return out;
}

/** Reference screenshots, brand assets and generated media. */
export function moodboardImages(board: Moodboard | null): MoodboardImage[] {
  if (!board) return [];
  const out: MoodboardImage[] = [];
  for (const e of board.entries) {
    const d = (e.data ?? {}) as any;
    if (e.type === 'screenshot') {
      // `url` is the referenced site, unless the backend signed a local_path into it.
      // Only a serve URL is a signed image: an http(s) url is still the page.
      const signedLocal = d.local_path && typeof d.url === 'string' && d.url.startsWith(SERVE_PREFIX) ? d.url : undefined;
      const raw = [d.image_url, signedLocal].find(isImageSrc);
      out.push({ id: e.id, kind: e.type, src: raw && resolveSrc(raw), href: isWebUrl(d.url) && !signedLocal ? d.url : undefined, caption: str(d.notes) ?? str(d.section_type) });
    } else if (e.type === 'brand_asset' || e.type === 'generated_media' || e.type === 'image') {
      const raw = [d.image_url, d.url, d.wp_url].find(isImageSrc);
      out.push({ id: e.id, kind: e.type, src: raw && resolveSrc(raw), caption: str(d.notes) ?? str(d.usage) ?? str(d.caption) ?? str(d.asset_type) });
    }
  }
  return out;
}

/** Free-text design notes. */
export function moodboardNotes(board: Moodboard | null): { id: string; text: string; category?: string }[] {
  if (!board) return [];
  return board.entries.flatMap((e) => {
    if (e.type !== 'note') return [];
    const d = (e.data ?? {}) as any;
    const text = str(d.text) ?? str(d.notes);
    return text ? [{ id: e.id, text, category: str(d.category) }] : [];
  });
}
