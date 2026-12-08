import * as React from 'react';
import { useChat } from '../../context/ChatContext';
import { workspaceApi, type WorkspaceFileNode } from '../../services/api';
import { getArtifactServeUrl } from '../../utils/workspacePath';
import { useSiteMedia, type SiteMedia } from '../../hooks/useSiteMedia';
import { useSiteFonts } from '../../hooks/useSiteFonts';
import { useWorkspaceFiles } from '../../hooks/useWorkspaceFiles';
import { SelectedFilePreviewCard } from './SelectedFilePreviewCard';
import { prefetchDocPreview } from './DocPreviewCard';
import { mediaFocusBus, type MediaFocusTarget } from '../../services/mediaFocusBus';
import { useSiteCodeFiles } from '../../hooks/useSiteCodeFiles';
import { SiteCodeList, filterCodeEntries } from './SiteCodeList';
import { useSubPermission } from '../../hooks/useSubPermission';
import { ConfirmDialog } from '../modals/ConfirmDialog';
import { t as translate } from '../../i18n';
import { useT } from '../../i18n/react';

/**
 * Files panel — Figma 5364:27162 ("Files > Images"), pixel-perfect.
 *
 * Layout (verbatim from Figma at the 960-wide right panel):
 *  - Search bar (936×32) pinned at the top, bg B6-DM (#222), radius 6,
 *    search-md icon at left, "Search files" placeholder.
 *  - Two-pane body underneath:
 *      • LEFT (290px wide): Category nav — Images / Videos / Documents.
 *        Each row is 78px tall (50×50 icon box + label, 14px top/bottom
 *        pad). Active row is highlighted with B3.5-DM (var(--surface-canvas)) bg.
 *      • RIGHT (flex-1): File list — each row 78px tall (38×38 thumb +
 *        filename + status pill ("Generated" / "Upload") + ⋯ menu).
 *        Rows separated by 1px B5-DM (var(--surface-composer)) lines.
 *  - ⋯ menu opens a popover (162×107, B6-DM bg, 1px B7-DM stroke, radius
 *    8) with three actions: Download / Locate to task / Delete (red).
 *
 * Icons are verbatim Figma exports (see chat-react/src/icons/files-panel/).
 */

const FONT_GEIST = 'Geist, Inter Tight, ui-sans-serif, system-ui';

const COLOR = {
  panelBg: 'var(--surface-canvas)', // B3-DM
  rowBg: 'var(--row-hover)', // B5-DM — matches NewTabLauncher's row hover exactly
  thumbBg: 'var(--bg-elevated)', // B4-DM
  thumbStroke: 'var(--border-composer)', // B6-DM
  searchBg: 'var(--surface-hover)', // B5-DM — match the Connectors/Skills search bar (#631)
  active: 'var(--row-active)', // B3.5-DM
  divider: 'var(--border)', // B5-DM
  iconDim: '#797979', // G1-DM
  iconBright: 'var(--text-muted)', // G2-DM
  textBright: 'var(--text-muted)', // G2-DM (filename + section labels)
  textDim: 'var(--text-placeholder)', // G0-DM (status, placeholder)
  menuBg: 'var(--surface-menu)', // B6-DM
  menuStroke: 'var(--border-composer)', // B7-DM
  menuText: 'var(--text-muted)', // G2-DM
  menuDanger: 'var(--accent-red)',
} as const;

/* 'code' is the odd one out: its rows aren't uploaded files at all but the
   site's own source (pages, globals, components, snippets), listed by
   useSiteCodeFiles and rendered by SiteCodeList. It shares the nav, the
   search box and the row design with the upload categories and nothing
   else — no thumbs, no delete, no attach-to-chat. */
export type Category = 'images' | 'videos' | 'audio' | 'fonts' | 'docs' | 'code';

export type FileItem = {
  id: string;
  name: string;
  category: Category;
  /** Source label — past tense per the new design:
   *    'Generated' = chat / AI-produced asset
   *    'Uploaded'  = user upload (WP Media Library or workspace tree) */
  source: 'Generated' | 'Uploaded';
  /** Optional thumbnail URL (real preview image). */
  thumbUrl?: string;
  /** Full-resolution source URL — distinct from thumbUrl for WP media
   *  images (thumbUrl there prefers the smaller thumbnailUrl rendition).
   *  Used by the "open in new tab" preview action (kanban #119) so it
   *  opens the actual full-size file, not a downscaled thumbnail. Every
   *  other category's thumbUrl is already the raw source URL, so this
   *  only ever differs from thumbUrl for images. */
  fullUrl?: string;
  /** Pre-formatted display size for the row's second-line caption — e.g.
   *  "1.5mb" / "256kb". Undefined when the upstream source didn't carry a
   *  byte count (chat-generated assets, ancient WP attachments). */
  size?: string;
  /** UNIX ms, when known — drives newest-first ordering. Undefined for
   *  chat-generated assets (mediaGallery.assets carries no timestamp);
   *  those keep whatever order the backend returned them in. */
  uploadedAt?: number;
  /** Original archive name this item was extracted from (e.g. "assets.zip"),
   *  for WP-media items the backend pulled out of a zip. Drives folder grouping
   *  in the Files panel (see extractedFolderKey) — the WP-media equivalent of a
   *  workspace file's `-extracted/` path. */
  sourceZip?: string;
  /** Old-logic workspace disk copies (paths) that share this item's basename
   *  and were hidden from the list because a WP Media entry of the same name
   *  is shown instead (see the wpNames dedupe in allFiles). Deleting this row
   *  must also unlink these so the orphaned workspace file doesn't linger
   *  until the 24h cleanup sweep. Only set on `wp:` rows. */
  workspacePaths?: string[];
};

/* Every uploaded file gets renamed by the backend to
   `<basename>-<Date.now()>-<12-hex-char id><ext>` (backend
   upload.js `filename:`) — extract that embedded timestamp so workspace
   uploads can sort newest-first without a dedicated "uploaded at" field
   the workspace-tree API doesn't return. Not fonts-specific (unlike the
   near-identical UPLOAD_SUFFIX_RE below) — applies to every upload. */
export function extractUploadTimestamp(filename: string): number | undefined {
  const m = filename.match(/-(\d{10,})-[0-9a-f]{6,}(?:\.[^.]+)?$/i);
  return m ? parseInt(m[1], 10) : undefined;
}

/* Bytes → "1.5mb" style label matching the reference design. Falls back
   to "b" for sub-KB files; uses 1024 base. */
export function formatFileSize(bytes: number): string {
  if (!bytes || bytes <= 0) return '';
  if (bytes < 1024) return `${bytes}b`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)}kb`;
  if (bytes < 1024 * 1024 * 1024) return `${(bytes / (1024 * 1024)).toFixed(1)}mb`;
  return `${(bytes / (1024 * 1024 * 1024)).toFixed(1)}gb`;
}

/* The single-file delete confirmation's message, with the file name
   middle-truncated to the dialog's width: start and the last 12 characters
   (so the extension) stay, the middle collapses to "…" — the same shape as
   the file list's names. A long upload name is one unbroken token, so as
   plain text it ran straight out of the modal. The quote marks the locale
   wraps the name in travel with it, so they never wrap away from it.
   ph-no-capture: the dialog is portalled out of the Files panel, so the
   panel's own exclusion does not reach the name here. */
const NAME_SLOT = '\u0001';
const NAME_TAIL_CHARS = 12;

export function DeleteFileMessage({ name }: { name: string }) {
  const { t } = useT();
  const full = t('media.delete.oneMessage', { name: NAME_SLOT });
  const at = full.indexOf(NAME_SLOT);
  if (at < 0) return <>{t('media.delete.oneMessage', { name })}</>;
  let before = full.slice(0, at);
  let after = full.slice(at + NAME_SLOT.length);
  let open = '';
  let close = '';
  if (before && !/\s/.test(before.slice(-1))) { open = before.slice(-1); before = before.slice(0, -1); }
  if (after && !/\s/.test(after[0])) { close = after[0]; after = after.slice(1); }
  const short = name.length <= NAME_TAIL_CHARS + 4;
  return (
    <>
      {before}
      <span
        data-testid="delete-file-name"
        className="ph-no-capture"
        title={name}
        style={{ display: 'inline-flex', maxWidth: '100%', verticalAlign: 'bottom', whiteSpace: 'nowrap', overflow: 'hidden' }}
      >
        {open}
        {short ? name : (
          <>
            <span style={{ overflow: 'hidden', textOverflow: 'ellipsis', minWidth: 0, flexShrink: 1 }}>
              {name.slice(0, -NAME_TAIL_CHARS)}
            </span>
            <span style={{ flexShrink: 0 }}>{name.slice(-NAME_TAIL_CHARS)}</span>
          </>
        )}
        {close}
      </span>
      {after}
    </>
  );
}

/* ── Icon glyphs — verbatim Figma exports retargeted to currentColor so
   the parent text/icon color drives the stroke. */

function IconImage({ size = 20 }: { size?: number }) {
  return (
    <svg width={size} height={size} viewBox="0 0 20 20" fill="none" aria-hidden>
      <path d="M13.5 17.5H5.77614C5.2713 17.5 5.01887 17.5 4.90199 17.4002C4.80056 17.3135 4.74674 17.1836 4.75721 17.0506C4.76927 16.8974 4.94776 16.7189 5.30474 16.3619L12.3905 9.27614C12.7205 8.94613 12.8855 8.78112 13.0758 8.7193C13.2432 8.66492 13.4235 8.66492 13.5908 8.7193C13.7811 8.78112 13.9461 8.94613 14.2761 9.27614L17.5 12.5V13.5M13.5 17.5C14.9001 17.5 15.6002 17.5 16.135 17.2275C16.6054 16.9878 16.9878 16.6054 17.2275 16.135C17.5 15.6002 17.5 14.9001 17.5 13.5M13.5 17.5H6.5C5.09987 17.5 4.3998 17.5 3.86502 17.2275C3.39462 16.9878 3.01217 16.6054 2.77248 16.135C2.5 15.6002 2.5 14.9001 2.5 13.5V6.5C2.5 5.09987 2.5 4.3998 2.77248 3.86502C3.01217 3.39462 3.39462 3.01217 3.86502 2.77248C4.3998 2.5 5.09987 2.5 6.5 2.5H13.5C14.9001 2.5 15.6002 2.5 16.135 2.77248C16.6054 3.01217 16.9878 3.39462 17.2275 3.86502C17.5 4.3998 17.5 5.09987 17.5 6.5V13.5M8.75 7.08333C8.75 8.00381 8.00381 8.75 7.08333 8.75C6.16286 8.75 5.41667 8.00381 5.41667 7.08333C5.41667 6.16286 6.16286 5.41667 7.08333 5.41667C8.00381 5.41667 8.75 6.16286 8.75 7.08333Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconPlaySquare({ size = 20 }: { size?: number }) {
  return (
    <svg width={size} height={size} viewBox="0 0 20 20" fill="none" aria-hidden>
      <path d="M7.91667 7.47111C7.91667 7.07337 7.91667 6.8745 7.99978 6.76348C8.07222 6.66673 8.18309 6.6062 8.30365 6.59759C8.44199 6.58771 8.60927 6.69524 8.94384 6.91032L12.8777 9.43921C13.168 9.62585 13.3131 9.71917 13.3633 9.83783C13.4071 9.9415 13.4071 10.0585 13.3633 10.1622C13.3131 10.2808 13.168 10.3742 12.8777 10.5608L8.94384 13.0897C8.60927 13.3048 8.44199 13.4123 8.30365 13.4024C8.18309 13.3938 8.07222 13.3333 7.99978 13.2365C7.91667 13.1255 7.91667 12.9266 7.91667 12.5289V7.47111Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M2.5 6.5C2.5 5.09987 2.5 4.3998 2.77248 3.86502C3.01217 3.39462 3.39462 3.01217 3.86502 2.77248C4.3998 2.5 5.09987 2.5 6.5 2.5H13.5C14.9001 2.5 15.6002 2.5 16.135 2.77248C16.6054 3.01217 16.9878 3.39462 17.2275 3.86502C17.5 4.3998 17.5 5.09987 17.5 6.5V13.5C17.5 14.9001 17.5 15.6002 17.2275 16.135C16.9878 16.6054 16.6054 16.9878 16.135 17.2275C15.6002 17.5 14.9001 17.5 13.5 17.5H6.5C5.09987 17.5 4.3998 17.5 3.86502 17.2275C3.39462 16.9878 3.01217 16.6054 2.77248 16.135C2.5 15.6002 2.5 14.9001 2.5 13.5V6.5Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconFolder({ size = 20 }: { size?: number }) {
  /* Figma 5418:27868 folder — verbatim path data (Untitled-UI). */
  return (
    <svg width={size} height={size} viewBox="0 0 20 20" fill="none" aria-hidden>
      <path d="M10.8337 5.83333L9.90404 3.9741C9.63649 3.439 9.50271 3.17144 9.30313 2.97597C9.12664 2.80311 8.91393 2.67164 8.68039 2.59109C8.41629 2.5 8.11716 2.5 7.5189 2.5H4.33366C3.40024 2.5 2.93353 2.5 2.57701 2.68166C2.2634 2.84144 2.00844 3.09641 1.84865 3.41002C1.66699 3.76654 1.66699 4.23325 1.66699 5.16667V5.83333M1.66699 5.83333H14.3337C15.7338 5.83333 16.4339 5.83333 16.9686 6.10582C17.439 6.3455 17.8215 6.72795 18.0612 7.19836C18.3337 7.73314 18.3337 8.4332 18.3337 9.83333V13.5C18.3337 14.9001 18.3337 15.6002 18.0612 16.135C17.8215 16.6054 17.439 16.9878 16.9686 17.2275C16.4339 17.5 15.7338 17.5 14.3337 17.5H5.66699C4.26686 17.5 3.5668 17.5 3.03202 17.2275C2.56161 16.9878 2.17916 16.6054 1.93948 16.135C1.66699 15.6002 1.66699 14.9001 1.66699 13.5V5.83333Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconFile({ size = 20 }: { size?: number }) {
  /* Untitled-UI "file-02" — verbatim path data, retargeted to currentColor. */
  return (
    <svg width={size} height={size} viewBox="0 0 20 20" fill="none" aria-hidden>
      <path d="M11.6663 9.16675H6.66634M8.33301 12.5001H6.66634M13.333 5.83341H6.66634M16.6663 5.66675V14.3334C16.6663 15.7335 16.6663 16.4336 16.3939 16.9684C16.1542 17.4388 15.7717 17.8212 15.3013 18.0609C14.7665 18.3334 14.0665 18.3334 12.6663 18.3334H7.33301C5.93288 18.3334 5.23281 18.3334 4.69803 18.0609C4.22763 17.8212 3.84517 17.4388 3.60549 16.9684C3.33301 16.4336 3.33301 15.7335 3.33301 14.3334V5.66675C3.33301 4.26662 3.33301 3.56655 3.60549 3.03177C3.84517 2.56137 4.22763 2.17892 4.69803 1.93923C5.23281 1.66675 5.93288 1.66675 7.33301 1.66675H12.6663C14.0665 1.66675 14.7665 1.66675 15.3013 1.93923C15.7717 2.17892 16.1542 2.56137 16.3939 3.03177C16.6663 3.56655 16.6663 4.26662 16.6663 5.66675Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconMusicNote({ size = 20 }: { size?: number }) {
  /* Figma 5418:27876 music-note-01 — verbatim path data. */
  return (
    <svg width={size} height={size} viewBox="0 0 20 20" fill="none" aria-hidden>
      <path d="M7.5 15V5.29622C7.5 4.89494 7.5 4.6943 7.573 4.53157C7.63735 4.38812 7.74097 4.2658 7.87189 4.17875C8.0204 4.07998 8.21831 4.047 8.61413 3.98103L15.9475 2.75881C16.4816 2.66978 16.7487 2.62527 16.9568 2.70258C17.1395 2.77042 17.2926 2.90012 17.3895 3.06913C17.5 3.26173 17.5 3.53249 17.5 4.074V13.3334M7.5 15C7.5 16.3808 6.38071 17.5 5 17.5C3.61929 17.5 2.5 16.3808 2.5 15C2.5 13.6193 3.61929 12.5 5 12.5C6.38071 12.5 7.5 13.6193 7.5 15ZM17.5 13.3334C17.5 14.7141 16.3807 15.8334 15 15.8334C13.6193 15.8334 12.5 14.7141 12.5 13.3334C12.5 11.9527 13.6193 10.8334 15 10.8334C16.3807 10.8334 17.5 11.9527 17.5 13.3334Z" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconFontType({ size = 20 }: { size?: number }) {
  /* No Figma export for Fonts existed yet (kanban #859 introduces the
     category) — "Aa" glyph rendered in the same currentColor/stroke-style
     spirit as the other hand-drawn icons in this file. */
  return (
    <svg width={size} height={size} viewBox="0 0 20 20" fill="none" aria-hidden>
      <text x="1.5" y="14.5" fontSize="12.5" fontWeight="700" fill="currentColor" fontFamily="Georgia, 'Times New Roman', serif">Aa</text>
    </svg>
  );
}

function IconPlayCircle({ size = 20 }: { size?: number }) {
  /* Figma "music-note-02" — 20×20 single eighth-note glyph. Used as the
     idle audio-thumb state (click to play). Path data verbatim from the
     Figma export. */
  return (
    <svg width={size} height={size} viewBox="0 0 20 20" fill="none" aria-hidden>
      <path d="M10 14.9999V4.65732C10 3.94297 10 3.5858 10.1505 3.37069C10.2818 3.18285 10.4848 3.05742 10.7115 3.02392C10.9712 2.98555 11.2907 3.14528 11.9296 3.46475L15 4.99994M10 14.9999C10 16.3807 8.88071 17.4999 7.5 17.4999C6.11929 17.4999 5 16.3807 5 14.9999C5 13.6192 6.11929 12.4999 7.5 12.4999C8.88071 12.4999 10 13.6192 10 14.9999Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconPauseCircle({ size = 20 }: { size?: number }) {
  /* Figma 5474:28439 "pause-circle" — 20×20 ring with two vertical bars.
     Path data verbatim from the Figma export; rendered when the audio is
     actively playing. */
  return (
    <svg width={size} height={size} viewBox="0 0 20 20" fill="none" aria-hidden>
      <path d="M7.91699 12.5V7.49996M12.0837 12.5V7.49996M18.3337 9.99996C18.3337 14.6023 14.6027 18.3333 10.0003 18.3333C5.39795 18.3333 1.66699 14.6023 1.66699 9.99996C1.66699 5.39759 5.39795 1.66663 10.0003 1.66663C14.6027 1.66663 18.3337 5.39759 18.3337 9.99996Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconSearch() {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
      <path d="M12.25 12.25L9.7125 9.7125M11.0833 6.41667C11.0833 8.994 8.994 11.0833 6.41667 11.0833C3.83934 11.0833 1.75 8.994 1.75 6.41667C1.75 3.83934 3.83934 1.75 6.41667 1.75C8.994 1.75 11.0833 3.83934 11.0833 6.41667Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconDots() {
  /* Figma 5386:27467 dots-horizontal — 20×20 with three filled dots
     (not stroked rings). Each dot is r=1.25 at y=10, x=4.17 / 10 / 15.83
     to match the Untitled-UI dots-horizontal glyph. */
  return (
    <svg width="20" height="20" viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg">
      <path d="M9.99967 10.8334C10.4599 10.8334 10.833 10.4603 10.833 10.0001C10.833 9.53984 10.4599 9.16675 9.99967 9.16675C9.53944 9.16675 9.16634 9.53984 9.16634 10.0001C9.16634 10.4603 9.53944 10.8334 9.99967 10.8334Z" stroke="var(--text-placeholder)" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M15.833 10.8334C16.2932 10.8334 16.6663 10.4603 16.6663 10.0001C16.6663 9.53984 16.2932 9.16675 15.833 9.16675C15.3728 9.16675 14.9997 9.53984 14.9997 10.0001C14.9997 10.4603 15.3728 10.8334 15.833 10.8334Z" stroke="var(--text-placeholder)" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M4.16634 10.8334C4.62658 10.8334 4.99967 10.4603 4.99967 10.0001C4.99967 9.53984 4.62658 9.16675 4.16634 9.16675C3.7061 9.16675 3.33301 9.53984 3.33301 10.0001C3.33301 10.4603 3.7061 10.8334 4.16634 10.8334Z" stroke="var(--text-placeholder)" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>

  );
}

function IconDownload() {
  return (
    <svg width="15" height="15" viewBox="0 0 15 15" fill="none" aria-hidden>
      <path d="M13.125 9.375V10.125C13.125 11.1751 13.125 11.7001 12.9206 12.1012C12.7409 12.454 12.454 12.7409 12.1012 12.9206C11.7001 13.125 11.1751 13.125 10.125 13.125H4.875C3.8249 13.125 3.29985 13.125 2.89877 12.9206C2.54596 12.7409 2.25913 12.454 2.07936 12.1012C1.875 11.7001 1.875 11.1751 1.875 10.125V9.375M4.375 6.25L7.5 9.375L10.625 6.25M7.5 9.375V1.875" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconUseInChat() {
  /* Figma 5481:28496 message-square-01 — rounded square chat bubble with
     a tail in the bottom-left. */
  return (
    <svg width="15" height="15" viewBox="0 0 15 15" fill="none" aria-hidden>
      <path d="M3.75 1.875H11.25C12.2855 1.875 13.125 2.7145 13.125 3.75V8.75C13.125 9.7855 12.2855 10.625 11.25 10.625H5.625L2.5 13.125V3.75C2.5 2.7145 3.3395 1.875 3.75 1.875Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

/* Inline 14×14 spinning ring — paints over the kebab while "Use in chat"
   is fetching + uploading a file. CSS-only animation via the global
   .ewb-spin keyframes shipped in globals.css (matches the existing
   Loader2 spin used in the chat input's uploading pills). */
function RowSpinner() {
  return (
    <svg
      width="14"
      height="14"
      viewBox="0 0 14 14"
      fill="none"
      aria-hidden
      style={{ animation: 'update-spin 0.9s linear infinite' }}
    >
      <circle cx="7" cy="7" r="5.5" stroke="currentColor" strokeOpacity="0.25" strokeWidth="1.4" />
      <path
        d="M12.5 7A5.5 5.5 0 0 0 7 1.5"
        stroke="currentColor"
        strokeWidth="1.4"
        strokeLinecap="round"
      />
    </svg>
  );
}

function IconCheckSquare({ checked, size = 18 }: { checked: boolean; size?: number }) {
  /* Multi-select toggle (bulk delete) — unchecked is an empty rounded
     square outline; checked fills it and draws a checkmark, matching the
     stroke weight of the other Untitled-UI-style icons in this file. */
  return (
    <svg width={size} height={size} viewBox="0 0 20 20" fill="none" aria-hidden>
      {checked ? (
        <>
          <rect x="2.5" y="2.5" width="15" height="15" rx="4" fill="currentColor" />
          <path d="M6.5 10.5L8.75 12.75L13.5 8" stroke="var(--B3-DM, var(--surface-canvas))" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round" />
        </>
      ) : (
        <rect x="2.5" y="2.5" width="15" height="15" rx="4" stroke="currentColor" strokeWidth="1.3" />
      )}
    </svg>
  );
}

function IconTrash() {
  return (
    <svg width="15" height="15" viewBox="0 0 15 15" fill="none" aria-hidden>
      <path d="M5.625 1.875H9.375M1.875 3.75H13.125M11.875 3.75L11.4367 10.3246C11.3709 11.311 11.3381 11.8042 11.125 12.1781C10.9374 12.5074 10.6545 12.7721 10.3135 12.9373C9.92623 13.125 9.43193 13.125 8.44334 13.125H6.55666C5.56807 13.125 5.07377 13.125 4.68646 12.9373C4.34547 12.7721 4.06256 12.5074 3.87499 12.1781C3.66194 11.8042 3.62906 11.311 3.5633 10.3246L3.125 3.75M6.25 6.5625V9.6875M8.75 6.5625V9.6875" stroke="currentColor" strokeWidth="1.1" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconCodeCategory({ size = 20 }: { size?: number }) {
  /* code-02 — the same `</>` glyph the right-panel Code pill carries, so the
     category row and anything else labelled "code" share one mark. */
  return (
    <svg width={size} height={size} viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M11.333 11.3333L14.6663 8L11.333 4.66667M4.66634 4.66667L1.33301 8L4.66634 11.3333M9.33301 2L6.66634 14" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconChevronRight({ size = 16, style }: { size?: number; style?: React.CSSProperties }) {
  return (
    <svg width={size} height={size} viewBox="0 0 20 20" fill="none" aria-hidden style={style}>
      <path d="M7.5 15L12.5 10L7.5 5" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

/* Figma 5364:27162 — four categories, in this order: Images, Videos,
   Audio, Docs (NOT "Documents"). Audio uses music-note-01, Docs uses
   the small folder glyph. */
/* Exported so the composer's library picker shows the same categories with
   the same glyphs; two lists would drift the moment one gained a type. */
export const CATEGORY_DEFS: { key: Category; label: string; labelKey: string; icon: React.ReactNode }[] = [
  { key: 'images', label: 'Images', labelKey: 'media.category.images', icon: <IconImage /> },
  { key: 'audio', label: 'Audio', labelKey: 'media.category.audio', icon: <IconMusicNote /> },
  { key: 'videos', label: 'Videos', labelKey: 'media.category.videos', icon: <IconPlaySquare /> },
  { key: 'fonts', label: 'Fonts', labelKey: 'media.category.fonts', icon: <IconFontType /> },
  { key: 'docs', label: 'Docs', labelKey: 'media.category.docs', icon: <IconFolder /> },
  /* Code sits last: it's the only category that isn't an upload, so it
     follows the four that are. Same code-02 glyph the chat uses for code. */
  { key: 'code', label: 'Code', labelKey: 'media.category.code', icon: <IconCodeCategory /> },
];

/* ── Kebab popover — Figma 5396:27486 (162×107). Lives inside its row's
   relative wrapper so its position tracks the row even when the list
   scrolls. */
interface KebabMenuProps {
  onClose: () => void;
  onDownload: () => void;
  onUseInChat: () => void;
  onDelete: () => void;
}

function KebabMenu({ onClose, onDownload, onUseInChat, onDelete }: KebabMenuProps) {
  const { t } = useT();
  /* Handoff sub-permission: without it the Delete row is not drawn and the
     menu shrinks by one 31px row. */
  const canDelete = useSubPermission('library.delete');
  const ref = React.useRef<HTMLDivElement>(null);
  React.useEffect(() => {
    const onDocClick = (e: MouseEvent) => {
      if (ref.current && !ref.current.contains(e.target as Node)) onClose();
    };
    const onEsc = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onClose();
    };
    document.addEventListener('mousedown', onDocClick);
    document.addEventListener('keydown', onEsc);
    return () => {
      document.removeEventListener('mousedown', onDocClick);
      document.removeEventListener('keydown', onEsc);
    };
  }, [onClose]);

  return (
    <div
      ref={ref}
      role="menu"
      // The menu renders inside the row; keep any click within it from bubbling
      // to the row's select-toggle onClick.
      onClick={(e) => e.stopPropagation()}
      style={{
        position: 'absolute',
        /* Popover anchors to the right of the dots icon. The dots icon
           sits at the right edge of the row, so the menu opens to its
           LEFT (right: 0 + below) — keeps it inside the panel.
           6px gap below the dots per Figma (dots end y=149, menu top
           y=155). 4px right offset positions the menu's right edge
           flush with the dots-icon right edge inside the 28px button
           (icon is 20px centered → 4px inset). */
        top: '',
        insetInlineEnd: 24,
        zIndex: 50,
        /* Figma 5396:27486 — 139×107, B6-DM bg, 1px B7-DM stroke, radius 8.
           Rows are absolutely positioned at 31px-stride y coords so the
           layout is pixel-identical to the design instead of relying on
           flex rounding. Bulk-select is now entered by clicking any row
           directly, not via a "Select" entry here (removed). */
        width: 139,
        height: canDelete ? 107 : 76,
        boxSizing: 'border-box',
        backgroundColor: COLOR.menuBg,
        border: `1px solid ${COLOR.menuStroke}`,
        borderRadius: 8,
        fontFamily: FONT_GEIST,
        fontSize: 13,
        fontWeight: 500,
        lineHeight: '16px',
      }}
    >
      <MenuRow top={14}  icon={<IconDownload />}  label={t('media.action.download')}   onClick={onDownload} />
      <MenuRow top={45}  icon={<IconUseInChat />} label={t('media.action.useInChat')} onClick={onUseInChat} />
      {canDelete && <MenuRow top={76}  icon={<IconTrash />}     label={t('common.delete')} danger onClick={onDelete} />}
    </div>
  );
}

/* Font-folder kebab — same popover language as KebabMenu above (same
   dimensions/positioning logic, just 2 rows instead of 3: a font family
   folder has no "Use in chat" — there's no single file to attach). Height
   scales down accordingly (76 = 14 top pad + one 31px row stride + 16 row
   height + 15 bottom pad, same proportions as the 3-row version's 107). */
interface FontFolderKebabMenuProps {
  onClose: () => void;
  onDownload: () => void;
  onDelete: () => void;
}

function FontFolderKebabMenu({ onClose, onDownload, onDelete }: FontFolderKebabMenuProps) {
  const { t } = useT();
  const canDelete = useSubPermission('library.delete');
  const ref = React.useRef<HTMLDivElement>(null);
  React.useEffect(() => {
    const onDocClick = (e: MouseEvent) => {
      if (ref.current && !ref.current.contains(e.target as Node)) onClose();
    };
    const onEsc = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onClose();
    };
    document.addEventListener('mousedown', onDocClick);
    document.addEventListener('keydown', onEsc);
    return () => {
      document.removeEventListener('mousedown', onDocClick);
      document.removeEventListener('keydown', onEsc);
    };
  }, [onClose]);

  return (
    <div
      ref={ref}
      role="menu"
      onClick={(e) => e.stopPropagation()}
      style={{
        position: 'absolute',
        insetInlineEnd: 24,
        zIndex: 50,
        width: 139,
        height: canDelete ? 76 : 45,
        boxSizing: 'border-box',
        backgroundColor: COLOR.menuBg,
        border: `1px solid ${COLOR.menuStroke}`,
        borderRadius: 8,
        fontFamily: FONT_GEIST,
        fontSize: 13,
        fontWeight: 500,
        lineHeight: '16px',
      }}
    >
      <MenuRow top={14} icon={<IconDownload />} label={t('media.action.download')} onClick={onDownload} />
      {canDelete && <MenuRow top={45} icon={<IconTrash />}    label={t('common.delete')} danger onClick={onDelete} />}
    </div>
  );
}

function MenuRow({
  top, icon, label, danger, onClick,
}: { top: number; icon: React.ReactNode; label: string; danger?: boolean; onClick: () => void }) {
  /* Color is driven from CSS (globals.css `.ewb-menu-row` / `--danger`)
     because WP admin's button reset (`button[data-styled] { color: inherit }`)
     overrides inline `color`, so React state for hover never paints. The
     CSS rule uses `!important` and `:hover` so the red lights up reliably. */
  return (
    <button
      type="button"
      role="menuitem"
      data-styled
      className={`ewb-menu-row${danger ? ' ewb-menu-row--danger' : ''}`}
      // Stop the click bubbling to the row's onClick (which toggles selection) —
      // otherwise picking "Use in chat"/"Download"/"Delete" also checks the row.
      onClick={(e) => { e.stopPropagation(); onClick(); }}
      style={{
        /* Figma 5396:27524/27525/27526 — row is row-flex with 8px gap
           between icon and label, anchored at x=16 (menu inset) and the
           exact Figma y coord. Each row is 16px tall (text line-height)
           with the icon vertically centered. */
        position: 'absolute',
        top,
        left: 16,
        right: 16,
        height: 16,
        display: 'flex',
        alignItems: 'center',
        gap: 8,
        padding: 0,
        background: 'transparent',
        border: 'none',
        cursor: 'pointer',
        textAlign: 'start',
      }}
    >
      <span style={{ display: 'inline-flex', width: 15, height: 15, alignItems: 'center', justifyContent: 'center', flexShrink: 0 }}>
        {icon}
      </span>
      <span style={{ whiteSpace: 'nowrap' }}>{label}</span>
    </button>
  );
}

function IconFilterLines() {
  /* Same glyph as the Skills tab's "Categories" chip (SkillsCatalogPanel
     IconFilterLines) — kept as a local copy since that one isn't exported. */
  return (
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M4 8H12M2 4H14M6 12H10" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

/* Source filter chip — All / Uploaded / Generated, next to the search box.
   Same chip + dropdown pattern as the Skills tab's "Categories" filter
   (filter-lines icon, dim-grey label, vertical menu) rather than a bespoke
   control — see SkillsCatalogPanel for the reference. "All" is a permanent
   option here (not a conditional clear-row like Skills') and the default
   selection. */
function SourceFilterDropdown({
  value,
  onChange,
}: {
  value: 'Uploaded' | 'Generated' | null;
  onChange: (v: 'Uploaded' | 'Generated' | null) => void;
}) {
  const { t } = useT();
  const [open, setOpen] = React.useState(false);
  const OPTIONS: { key: 'Uploaded' | 'Generated' | null; label: string }[] = [
    { key: null, label: t('media.source.all') },
    { key: 'Uploaded', label: t('media.source.uploaded') },
    { key: 'Generated', label: t('media.source.generated') },
  ];
  const current = OPTIONS.find((o) => o.key === value) ?? OPTIONS[0];

  return (
    <div style={{ flexShrink: 0, position: 'relative' }}>
      <button
        type="button"
        data-styled
        className="ewb-skills-categories"
        onClick={() => setOpen((o) => !o)}
        aria-expanded={open}
        aria-haspopup="menu"
        style={{
          display: 'inline-flex',
          alignItems: 'center',
          gap: 8,
          height: 32,
          padding: '0 10px',
          backgroundColor: COLOR.searchBg,
          borderRadius: 6,
          border: 'none',
          color: COLOR.textDim,
          fontFamily: FONT_GEIST,
          fontWeight: 500,
          fontSize: 13,
          lineHeight: '16px',
          cursor: 'pointer',
          whiteSpace: 'nowrap',
        }}
      >
        <IconFilterLines />
        {current.label}
      </button>

      {open && (
        <>
          <div onClick={() => setOpen(false)} style={{ position: 'fixed', inset: 0, zIndex: 30 }} />
          <div
            role="menu"
            style={{
              position: 'absolute',
              top: 'calc(100% + 6px)',
              insetInlineEnd: 0,
              width: '100%',
              minWidth: 115,
              backgroundColor: COLOR.menuBg,
              border: `1px solid ${COLOR.menuStroke}`,
              borderRadius: 6,
              padding: '14px 0',
              display: 'flex',
              flexDirection: 'column',
              gap: 14,
              zIndex: 31,
              boxSizing: 'border-box',
            }}
          >
            {OPTIONS.map((opt) => (
              <button
                key={opt.key ?? 'all'}
                type="button"
                data-styled
                className="ewb-skills-category-row"
                role="menuitem"
                aria-current={opt.key === value ? 'true' : undefined}
                onClick={() => { onChange(opt.key); setOpen(false); }}
                style={{
                  textAlign: 'start',
                  padding: '0 10px',
                  background: 'transparent',
                  border: 'none',
                  fontFamily: FONT_GEIST,
                  fontWeight: 500,
                  fontSize: 13,
                  lineHeight: '17px',
                  cursor: 'pointer',
                }}
              >
                {opt.label}
              </button>
            ))}
          </div>
        </>
      )}
    </div>
  );
}

/* ── File row — 78px total height, 38×38 thumb at the left, filename in
   the middle, status pill on the right, ⋯ menu at the far right. */
interface FileRowProps {
  file: FileItem;
  isFirst: boolean;
  isHovered: boolean;
  /** Thumb click — the parent toggles the card for this file. */
  onPreviewOpen: (file: FileItem) => void;
  onAction: (action: 'download' | 'use-in-chat' | 'delete', file: FileItem) => void;
  /** Audio category only — true when this file is the currently-playing
   *  audio track in the shared <audio> player. */
  isAudioPlaying?: boolean;
  /** Audio category only — toggle play/pause for this file. */
  onAudioToggle?: (file: FileItem) => void;
  /** Invoked when the preview card's "Open file" button is clicked (docs)
   *  or the thumbnail itself is clicked (images/videos). Opens the file
   *  in its own right-panel tab (with the filename as the tab name). */
  onOpenFile?: (file: FileItem) => void;
  /** True while a "Use in chat" fetch+upload is in flight for this row.
   *  Surfaces as a spinner on the kebab and blocks re-clicks. */
  isUseInChatBusy?: boolean;
  /** Fonts folder grouping (kanban #859 follow-up) — true when this row is
   *  a variant nested under an expanded family folder, nudging it in from
   *  the folder header above it. */
  indented?: boolean;
  /** Bulk-delete select mode — true once ANY row has been clicked (see
   *  onToggleSelect). Once on, every row shows a checkbox. */
  selectMode?: boolean;
  isSelected?: boolean;
  /** Clicking any row calls this — it both enters select mode (if not
   *  already on) and toggles this file's selection. There's no separate
   *  "enter select mode" step; the first click on any file starts it. */
  onToggleSelect?: (file: FileItem) => void;
}

/**
 * One file row in the Files panel.
 *
 * Layout (CSS Grid, three columns, fixed-position source label):
 *
 *   ┌─── 1fr ───┐ ┌─ auto ─┐ ┌─── 1fr ───┐
 *   │ thumb  name│ │ source  │ │         ⋯│
 *   └────────────┘ └─────────┘ └──────────┘
 *
 *  - Col 1 (1fr): thumb + filename, left-aligned. Filename ellipsizes.
 *  - Col 2 (auto): source label, dead-centred — equal 1fr columns on
 *    both sides guarantee the same x-position on every row regardless
 *    of how long the filename is.
 *  - Col 3 (1fr): kebab menu, right-aligned.
 *
 * Inline grid styles (not Tailwind arbitrary classes) so the CSS is
 * always emitted in the bundle. ⋯ click opens the KebabMenu popover.
 */
export function FileRow({ file, isFirst, isHovered, onPreviewOpen, onAction, isAudioPlaying, onAudioToggle, onOpenFile, isUseInChatBusy, indented, selectMode, isSelected, onToggleSelect }: FileRowProps) {
  const { t } = useT();
  const [menuOpen, setMenuOpen] = React.useState(false);
  /* Row-level hover state — drives this row's bg highlight only. Set/cleared
     immediately on enter/leave (no timer) so it can't race between rows.
     The preview card visibility (`isHovered`) is owned by the parent and
     debounced there with a SINGLE shared close-timer — that's what kills the
     row→row blink. */
  const [rowHover, setRowHover] = React.useState(false);

  const closeMenu = () => setMenuOpen(false);
  const handle = (action: 'download' | 'use-in-chat' | 'delete') => {
    closeMenu();
    onAction(action, file);
  };

  // Pick the right placeholder icon when no thumbnail URL is set.
  const placeholderIcon =
    file.category === 'images' ? <IconImage /> :
      file.category === 'videos' ? <IconPlaySquare /> :
        file.category === 'audio' ? <IconMusicNote /> :
          file.category === 'fonts' ? <IconFontType /> :
            <IconFile />;

  /* Clicking the thumbnail toggles the preview card (it used to open on
     HOVER, which popped the card while merely moving across the list —
     kanban: "file preview on hover disrupts the file list"). Only the
     categories that have a card. Applies even while selectMode is active —
     clicking the thumbnail never selects; the checkbox (or clicking
     elsewhere on the row) is still how you select it for bulk actions.
     Opening the file in its own tab lives on the card's "Open file". */
  const hasPreview = file.category === 'images' || file.category === 'videos'
    || file.category === 'docs' || file.category === 'audio';

  return (
    <div
      role="button"
      tabIndex={0}
      /* Every file row is draggable out of the panel (to the desktop, another
         app, or any drop zone) — including files grouped inside a zip folder.
         A drag doesn't fire onClick, so this doesn't interfere with row-select.
         Some rows (e.g. a font with no served URL) carry no URL; they still
         drag, just with the filename as the payload. */
      draggable
      onDragStart={(e) => {
        e.dataTransfer.effectAllowed = 'copy';
        const abs = file.thumbUrl || '';
        // Internal payload: dropping onto the chat composer attaches the
        // EXISTING file (by reference) — no re-upload, no duplicate.
        e.dataTransfer.setData('application/x-wpos-file', JSON.stringify({
          id: file.id,
          name: file.name,
          url: abs,
          type: guessMimeFromName(file.name),
          category: file.category,
        }));
        if (abs) {
          // For OS file managers / other apps (drag out to desktop, etc.).
          e.dataTransfer.setData('text/uri-list', abs);
          e.dataTransfer.setData('DownloadURL', `application/octet-stream:${file.name}:${abs}`);
        }
      }}
      /* Clicking ANY row selects it — there's no separate "enter select
         mode" step. The first click on any file turns select mode on
         (parent's onToggleSelect handles both) and every row grows a
         checkbox from then on. */
      onClick={() => onToggleSelect?.(file)}
      onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); onToggleSelect?.(file); } }}
      /* Hover now tints the WHOLE row (thumb, filename, source label,
         kebab area, empty space) — matches the Files-panel category rows'
         and NewTabLauncher's full-row hover, not just a sub-cluster. The
         preview card still only opens from the thumb+filename cluster
         (see below) since hovering the kebab/source label has nothing
         useful to preview. */
      onMouseEnter={() => setRowHover(true)}
      onMouseLeave={() => setRowHover(false)}
      style={{
        position: 'relative',
        borderTop: isFirst ? 'none' : `1px solid ${COLOR.divider}`,
        /* Fixed 78px row height — matches CategoryRow (left pane) so
           the horizontal dividers line up exactly between the two panes.
           `height` (not minHeight) keeps the row from growing if a
           child's intrinsic height changes. Content centers vertically
           via `items-center` on the inner flex. */
        padding: indented ? '0 20px 0 44px' : '0 20px',
        height: 78,
        boxSizing: 'border-box',
        backgroundColor: isSelected ? COLOR.active : (rowHover ? COLOR.rowBg : (indented ? 'var(--row-recess)' : 'transparent')),
        cursor: 'pointer',
      }}
    >
      <div className="flex justify-between items-center" style={{ height: '100%' }}>
        {/* Checkbox + thumb/filename share ONE flex group (not separate
            justify-between children) so the checkbox sits right next to
            the thumb — putting it as its own top-level child let
            justify-between spread it away from the thumb group across the
            row's full width. */}
        <div className="flex gap-3 items-center" style={{ minWidth: 0, flex: '1 1 auto', overflow: 'hidden' }}>
          {/* Bulk-select checkbox — replaces the normal hover-preview thumb
              interaction while select mode is on (kanban: multi-image
              delete). */}
          {selectMode && (
            <div
              className="shrink-0 flex items-center justify-center"
              style={{ width: 18, color: isSelected ? COLOR.textBright : COLOR.iconDim }}
            >
              <IconCheckSquare checked={!!isSelected} />
            </div>
          )}
          {/* 01 + 02 — thumb + filename. Videos use a wider landscape thumb
              (68×38) per Figma 5414:27685-93; everything else is 38×38. */}
          <div className="flex gap-4 items-center" style={{ minWidth: 0, flex: '1 1 auto' }}>
          <div
            /* Thumb click toggles the preview card. stopPropagation so the
               outer row's onClick (select) never fires for this click;
               categories without a card keep the plain select-on-click
               behavior via the row div. */
            onClick={hasPreview ? (e) => {
              e.stopPropagation();
              onPreviewOpen(file);
            } : undefined}
            style={{
              flexShrink: 0,
              width: file.category === 'videos' ? 68 : 38,
              height: 38,
              borderRadius: file.category === 'videos' ? 6 : 8,
              backgroundColor: COLOR.thumbBg,
              border: `1px solid ${COLOR.thumbStroke}`,
              display: 'inline-flex',
              alignItems: 'center',
              justifyContent: 'center',
              color: COLOR.iconBright,
              overflow: 'hidden',
              cursor: hasPreview ? 'pointer' : undefined,
              backgroundImage:
                file.category === 'images' && file.thumbUrl
                  ? `url("${file.thumbUrl}")`
                  : undefined,
              backgroundSize: 'cover',
              backgroundPosition: 'center',
            }}
          >
            {/* Thumb content per category:
                - images: CSS background-image (above) — nothing in here
                - videos: metadata-only <video> poster (first frame, ~KBs)
                - audio: play/pause toggle button (icon swaps with state)
                - everything else: placeholder icon */}
            {file.category === 'videos' && file.thumbUrl ? (
              <video
                src={file.thumbUrl}
                preload="metadata"
                muted
                playsInline
                onLoadedMetadata={(e) => {
                  /* The `#t=` URL fragment alone isn't reliably honored by
                     all browsers, so explicitly seek to 0.1s once metadata
                     is ready. That paints a real frame instead of leaving
                     the element black. Requires the server to support
                     HTTP Range — both WP (/wp-content/uploads/...) and the
                     WPOS API workspace endpoint return 200 with
                     the full file for ranged requests, so seek still works
                     once metadata is buffered. */
                  try { e.currentTarget.currentTime = 0.1; } catch { /* noop */ }
                }}
                style={{
                  width: '100%',
                  height: '100%',
                  objectFit: 'cover',
                  display: 'block',
                  pointerEvents: 'none',
                }}
              />
            ) : file.category === 'audio' ? (
              <button
                type="button"
                onClick={(e) => {
                  e.stopPropagation();
                  if (file.thumbUrl) onAudioToggle?.(file);
                }}
                aria-label={isAudioPlaying ? t('media.audio.pause') : t('media.audio.play')}
                aria-pressed={isAudioPlaying}
                disabled={!file.thumbUrl}
                style={{
                  width: 38,
                  height: 38,
                  padding: 0,
                  background: 'transparent',
                  border: 'none',
                  display: 'inline-flex',
                  alignItems: 'center',
                  justifyContent: 'center',
                  cursor: file.thumbUrl ? 'pointer' : 'default',
                  color: isAudioPlaying ? COLOR.textBright : COLOR.iconBright,
                }}
              >
                {isAudioPlaying ? <IconPauseCircle /> : <IconPlayCircle />}
              </button>
            ) : (file.category !== 'images' || !file.thumbUrl) ? placeholderIcon : null}
          </div>
          {/* Filename + size — two-line label per Figma (image copy 2.png):
              filename on top (Geist Medium 16 / 22), pre-formatted file size
              beneath in dim grey (Geist Regular 14 / 20). The size line
              renders only when the upstream source carried byte info. */}
          <div style={{ display: 'flex', flexDirection: 'column', gap: 2, minWidth: 0, flex: '1 1 auto' }}>
            {/* Middle-truncated filename — keeps start AND end (with
                extension) visible inside the 160px box; only the middle
                collapses to "…". Two children:
                  • prefix span: `overflow: hidden, text-overflow: ellipsis`
                    → this is the part that shrinks and gets the "…".
                  • suffix span: `flexShrink: 0` so the last 8 chars
                    (including `.ext`) always stay put.
                No `title` attribute: the native browser tooltip fired at
                the same time as the hover preview card, so the full name
                showed twice (once as an OS tooltip drawn OVER the card).
                The card owns the full name now — see the title row in
                SelectedFilePreviewCard. */}
            <div
              style={{
                /* 160px at most, but shrinks with the row so the name never
                   runs into the source label (Page / Post / Uploaded). */
                width: '100%',
                /* Images drop the "Uploaded" label, so their name gets the room. */
                maxWidth: file.category === 'images' ? 280 : 160,
                minWidth: 96,
                display: 'flex',
                overflow: 'hidden',
                whiteSpace: 'nowrap',
                fontFamily: FONT_GEIST,
                fontWeight: 500,
                fontSize: 16,
                lineHeight: '22px',
                color: COLOR.textBright,
              }}
            >
              {file.name.length <= 12 ? (
                file.name
              ) : (
                <>
                  <span
                    style={{
                      overflow: 'hidden',
                      textOverflow: 'ellipsis',
                      minWidth: 0,
                      flexShrink: 1,
                    }}
                  >
                    {file.name.slice(0, -8)}
                  </span>
                  <span style={{ flexShrink: 0 }}>
                    {file.name.slice(-8)}
                  </span>
                </>
              )}
            </div>
            {(() => {
              // Fonts (kanban #859, #921): font rows show weight/style/
              // variable-axes only, e.g. "700 Bold · Variable (wght)" — no
              // file size, it's noise once weight/style are shown. Falls
              // back to a filename-based guess when parsed metadata isn't
              // available (WOFF/WOFF2, or still fetching). Non-font rows
              // keep showing file size as before.
              const isFont = file.category === 'fonts';
              const fontLabel = isFont ? getFontVariantLabel(file) : '';
              const caption = isFont
                ? fontLabel
                : [file.size, fontLabel].filter(Boolean).join(' · ');
              return caption ? (
                <div
                  style={{
                    fontFamily: FONT_GEIST,
                    fontWeight: 400,
                    fontSize: 14,
                    lineHeight: '20px',
                    color: COLOR.textDim,
                    whiteSpace: 'nowrap',
                  }}
                >
                  {caption}
                </div>
              ) : null;
            })()}
          </div>
        </div>
        </div>

        {/* 03 — source. Image rows skip it: every image is "Uploaded" or
            "Generated", which the name needs the room more than. */}
        {file.category !== 'images' && (
        <div
          style={{
            fontFamily: FONT_GEIST,
            fontWeight: 400,
            fontSize: 15,
            lineHeight: '22px',
            color: COLOR.textDim,
            whiteSpace: 'nowrap',
            /* Gives way before the file name does: in a narrow pane the label
               ellipsizes ("Upl…") instead of squeezing the name to its tail. */
            flex: '0 4 auto',
            minWidth: 0,
            overflow: 'hidden',
            textOverflow: 'ellipsis',
            marginInline: '12px 8px',
          }}
        >
          {file.source}
        </div>
        )}

        {/* 04 — kebab (or spinner while "Use in chat" is in flight). The
            spinner replaces the dots in the same 28×28 hit area so the
            row layout doesn't shift on click. While busy we also leave
            the button disabled so a second click can't fire another
            fetch/upload — the handler short-circuits too (defence in
            depth). */}
        <div>
          <button
            type="button"
            aria-label={isUseInChatBusy ? t('media.action.attaching') : t('media.action.fileActions')}
            aria-haspopup={isUseInChatBusy ? undefined : 'menu'}
            aria-expanded={isUseInChatBusy ? undefined : menuOpen}
            aria-busy={isUseInChatBusy || undefined}
            disabled={isUseInChatBusy}
            onClick={(e) => { e.stopPropagation(); if (!isUseInChatBusy) setMenuOpen((v) => !v); }}
            style={{
              width: 28,
              height: 28,
              border: 'none',
              background: 'transparent',
              display: 'flex',
              alignItems: 'center',
              justifyContent: 'center',
              color: COLOR.textDim,
              cursor: isUseInChatBusy ? 'progress' : 'pointer',
              borderRadius: 6,
            }}
          >
            {isUseInChatBusy ? <RowSpinner /> : <IconDots />}
          </button>
        </div>
      </div>

      {menuOpen && (
        <KebabMenu
          onClose={closeMenu}
          onDownload={() => handle('download')}
          onUseInChat={() => handle('use-in-chat')}
          onDelete={() => handle('delete')}
        />
      )}

      {isHovered && hasPreview && (
        <div
          /* The card is a CHILD of the row, so without this any click on it
             ("Open file", or just the image body) bubbles to the row's
             onClick/onKeyDown and toggles bulk-select — clicking the hover
             preview must never add the file to the selection. Same guard
             KebabMenu uses for the same reason. */
          onClick={(e) => e.stopPropagation()}
          onKeyDown={(e) => e.stopPropagation()}
          style={{
            position: 'absolute',
            /* Hangs just below the row's content (top 58 of a 78px row),
               left edge flush with the thumb. It used to sit at
               top:18/left:16, i.e. directly over the hovered row's own
               checkbox + thumb + filename — so in select mode the
               checkbox was unreachable without leaving the row (kanban:
               "hover state obscures the selection checkbox"). Dropping it
               below the row keeps the hovered row fully visible. */
            top: 58,
            /* Left edge flush with the thumb: row padding-left (20, or 44
               when indented inside a zip) plus the 18px checkbox + 12px
               gap while select mode is on. */
            insetInlineStart: (indented ? 44 : 20) + (selectMode ? 30 : 0),
            /* Card width is variant-controlled (compact sizes now — see
               SelectedFilePreviewCard). Wrapper just hosts the card; don't
               pin its width here or the image variant can't scale by
               aspect. zIndex above row siblings so the card overlays the
               rows below. The card itself receives hover events so the
               cursor can travel from the row onto the card (and back)
               without the preview unmounting — the parent close is
               debounced so the brief gap between row-leave and card-enter
               doesn't close the preview. */
            width: 'auto',
            display: 'inline-block',
            zIndex: 5,
          }}
        >
          <SelectedFilePreviewCard
            imageUrl={file.thumbUrl}
            alt={file.name}
            variant={
              file.category === 'videos' ? 'video'
                : file.category === 'docs' ? 'doc'
                  : file.category === 'audio' ? 'audio'
                    : 'image'
            }
            onOpenFile={onOpenFile ? () => onOpenFile(file) : undefined}
          />
        </div>
      )}
    </div>
  );
}

/* ── Category nav row — left column. 78px tall, 50×50 icon box + label.
   Active row has B3.5-DM bg highlight that spans the full row. */
interface CategoryRowProps {
  cat: typeof CATEGORY_DEFS[number];
  active: boolean;
  isFirst: boolean;
  onClick: () => void;
  /** File count for this category, right-aligned. Always rendered
   *  (defaults to 0 when undefined) — e.g. filtering Images to
   *  "Generated" with none uploaded should show 0, not hide the badge. */
  count?: number;
}

function CategoryRow({ cat, active, isFirst, onClick, count }: CategoryRowProps) {
  const { t } = useT();
  /* `.ewb-files-btn` strips WP admin's :focus / :active white background
     and blue outline (both applied with !important by core admin CSS).
     The active class toggles the B3.5-DM highlight via the same rule. */
  return (
    <button
      type="button"
      data-styled
      onClick={onClick}
      className={`ewb-files-btn${active ? ' ewb-files-btn--active' : ''}`}
      style={{
        display: 'flex',
        alignItems: 'center',
        gap: 12,
        width: '100%',
        /* Fixed 78px row height — matches FileRow (right pane) so the
           horizontal dividers line up exactly between the two panes.
           Using `height` (not minHeight) prevents the row from growing
           if a child has subtle intrinsic height (e.g. a 22px line of
           text). Padding centers the 50×50 icon in the row vertically. */
        padding: '0 20px',
        height: 78,
        boxSizing: 'border-box',
        border: 'none',
        borderTop: isFirst ? 'none' : `1px solid ${COLOR.thumbStroke}`,
        color: COLOR.textBright,
        cursor: 'pointer',
        textAlign: 'start',
        transition: 'background-color 120ms',
      }}
    >
      <span
        style={{
          flexShrink: 0,
          width: 50,
          height: 50,
          borderRadius: 6,
          backgroundColor: COLOR.thumbBg,
          border: `1px solid ${COLOR.thumbStroke}`,
          display: 'inline-flex',
          alignItems: 'center',
          justifyContent: 'center',
          color: COLOR.iconBright,
          boxSizing: 'border-box',
        }}
      >
        {cat.icon}
      </span>
      <span
        style={{
          fontFamily: FONT_GEIST,
          fontWeight: 500,
          fontSize: 15,
          lineHeight: '20px',
          color: COLOR.textBright,
          flex: 1,
          minWidth: 0,
        }}
      >
        {t(cat.labelKey)}
      </span>
      <span
        style={{
          flexShrink: 0,
          fontFamily: FONT_GEIST,
          fontWeight: 400,
          fontSize: 13,
          lineHeight: '18px',
          color: COLOR.textDim,
        }}
      >
        {count ?? 0}
      </span>
    </button>
  );
}

/* Categorize a workspace file by mime/extension so it lands in the
   right Files-panel section (Images / Videos / Audio / Docs). Returns
   null if the file isn't a media/doc type the panel surfaces — code
   and source files are excluded so the Docs tab stays a document list
   (pdf/md/office/etc.) rather than a dumping ground for `text/*` MIMEs. */
const IMAGE_RE = /\.(jpe?g|jfif|png|gif|webp|svg|bmp|tiff?|avif|heic)$/i;
const VIDEO_RE = /\.(mp4|webm|mov|avi|mkv|m4v|ogv)$/i;
const AUDIO_RE = /\.(mp3|wav|ogg|m4a|flac|aac|wma)$/i;
const FONT_RE = /\.(woff2?|ttf|otf|eot)$/i;
// Docs tab surfaces PDF/Markdown plus the common office/text document
// formats the backend extracts and keeps from a zip (ZIP_KEEP_RE) and
// accepts on direct upload (ALLOWED_MIMES). Without doc/docx/txt/rtf/odt/
// xls/xlsx/csv/ppt/pptx here, those files were extracted to disk but hidden
// from every tab in the Files panel. Rich hover-preview still only works
// for text-readable types (pdf/md/txt) — binary office files render as a
// plain file row (name + size + download), which is the intended fallback.
const DOC_RE = /\.(pdf|md|docx?|txt|rtf|odt|xlsx?|csv|pptx?)$/i;
const CODE_RE = /\.(js|jsx|ts|tsx|mjs|cjs|css|scss|sass|less|html?|xml|ya?ml|json|toml|ini|conf|env|sh|bash|zsh|fish|py|rb|go|rs|java|c|cpp|cc|cxx|h|hpp|php|sql|graphql|gql|vue|svelte|astro|swift|kt|kts|dart|lua|pl|r|jl|ex|exs|erl|hs|clj|cljs|elm|fs|fsx|nim|zig|sol|map|lock|gitignore|gitattributes|editorconfig|dockerfile|makefile)$/i;

// Font MIME types vary by server/browser: `font/woff2` is the modern
// registered type, but plenty of setups still report the legacy
// `application/font-*` / `application/x-font-*` / `application/vnd.ms-fontobject`
// (.eot) forms — check both the modern prefix and the legacy ones before
// falling back to the extension regex.
function isFontMime(mime: string): boolean {
  return mime.startsWith('font/')
    || mime.startsWith('application/font-')
    || mime.startsWith('application/x-font-')
    || mime === 'application/vnd.ms-fontobject';
}

// OS/2 usWeightClass → the CSS-familiar name shown alongside the number.
const WEIGHT_NAMES: Record<number, string> = {
  100: 'Thin', 200: 'Extra Light', 300: 'Light', 400: 'Regular',
  500: 'Medium', 600: 'Semi Bold', 700: 'Bold', 800: 'Extra Bold', 900: 'Black',
};

// Weight keywords → CSS-familiar numeric weight, for filename-based guessing.
const WEIGHT_NAME_TO_NUM: Record<string, number> = {
  thin: 100, hairline: 100,
  extralight: 200, ultralight: 200,
  light: 300,
  regular: 400, normal: 400, book: 400,
  medium: 500,
  semibold: 600, demibold: 600,
  bold: 700,
  extrabold: 800, ultrabold: 800,
  black: 900, heavy: 900,
};

// Shared weight-word alternation. Google Fonts' canonical naming glues the
// weight directly onto "Italic" with no separator (e.g. "BlackItalic",
// "ExtraBoldItalic", "SemiBoldItalic") — every regex/token check below that
// deals with weight or style must account for that compound form, not just
// the weight word or "Italic" alone.
const WEIGHT_WORDS = 'thin|hairline|extralight|ultralight|light|regular|normal|book|medium|semibold|demibold|bold|extrabold|ultrabold|black|heavy';

/* Font family from filename — chosen over reading the font binary's `name`
   table because that would mean fetching every font file's full contents
   just to group them (extra network requests, and WOFF2's Brotli
   compression makes the table unreadable without a decompression
   dependency anyway). Filename-only also means grouping is instant — no
   waiting on N fetches to resolve before the Fonts tab settles.
   Strips trailing weight/style tokens repeatedly so "Poppins-BoldItalic"
   and "Poppins-Regular" both resolve to "Poppins". */
const STYLE_TOKEN_RE = new RegExp(
  `[-_](?:(?:${WEIGHT_WORDS})(?:italic|oblique)?|italic|oblique|condensed|expanded|narrow|wide|variable|vf|\\d{3})$`,
  'i',
);
// Google Fonts variable-font downloads name the file after its variation
// axes instead of a weight word — `Poppins[wght].ttf`,
// `Poppins-Italic[wght].ttf`, or `Poppins-VariableFont_wght.ttf` (axis tags
// comma-separated for multi-axis fonts, e.g. `_opsz,wght`). None of those
// match STYLE_TOKEN_RE's weight-word/3-digit alternatives, so without this
// the variable font instance became its own one-file "family" — distinct
// from the static "Poppins" folder every other weight groups into — and
// rendered as a standalone row outside the real family folder (kanban
// #910). Stripped BEFORE the STYLE_TOKEN_RE loop so what's left (e.g.
// "Poppins-Italic" -> "Poppins") still resolves through it normally.
const VARIABLE_FONT_SUFFIX_RE = /(?:-variablefont_[a-z]+(?:,[a-z]+)*|\[[a-z]+(?:,[a-z]+)*\])$/i;
// The upload backend renames every file to `<basename>-<Date.now()>-<12-hex-
// char id><ext>` (see backend upload.js `filename:`). Without
// stripping this first, every re-upload of the "same" font gets a unique
// random suffix that the style-token loop below can't recognize, so it
// bails immediately and each upload becomes its own one-file "family".
const UPLOAD_SUFFIX_RE = /-\d{10,}-[0-9a-f]{6,}$/i;

// Zip auto-extraction (kanban #8, backend upload.js extractZip) always
// creates a sibling dir named `<storedZipName>-extracted`. Detecting that
// suffix is how the Files panel recognizes "these files came from the
// same zip" without the backend needing to flag it explicitly.
const EXTRACTED_FOLDER_RE = /-extracted$/;

// A key produced by extractedFolderKey is either the bare "-extracted"
// folder name, or (when the zip bundles multiple items in subfolders —
// e.g. a Google Fonts bulk download with several families selected at
// once) `<extractedFolder>::<subfolder>`. This separator can't appear in
// a real path segment, so splitting on it is unambiguous.
const NESTED_GROUP_SEP = '::';

function cleanExtractedFolderName(key: string): string {
  // WP-media items pulled from a zip key on the original archive name
  // ("zip:assets.zip") — strip the prefix and the .zip extension.
  if (key.startsWith('zip:')) {
    return (key.slice(4).replace(/\.zip$/i, '') || key).replace(/_/g, ' ').trim();
  }
  const sepIdx = key.indexOf(NESTED_GROUP_SEP);
  const raw = sepIdx === -1
    ? key.replace(EXTRACTED_FOLDER_RE, '').replace(UPLOAD_SUFFIX_RE, '')
    : key.slice(sepIdx + NESTED_GROUP_SEP.length);
  // "Geist_Pixel" -> "Geist Pixel" — the zip-derived name is otherwise a
  // raw filename fragment, not something meant to be read as-is (kanban
  // follow-up to #910).
  return (raw || key).replace(/_/g, ' ').trim();
}

/* Given a file's id, returns a grouping key for its "-extracted" ancestor
   folder, or null if this file isn't inside one — a plain upload, a WP
   Media Library item, or a chat-generated asset, none of which have this
   grouping concept. Only `ws:<relPath>` (workspace tree) ids carry a real
   directory path to inspect.

   A zip that bundles several distinct items in their own subfolders (a
   Google Fonts bulk download with multiple families selected produces
   `<zip>-extracted/Geist_Pixel/...`, `<zip>-extracted/Roboto/...`, etc.)
   groups by that immediate subfolder instead of the whole extracted
   folder — otherwise every item across every subfolder collapsed into
   ONE folder named after the concatenated zip filename (e.g.
   "Geist_Pixel_Give_You_Glory_Roboto"), which reads as garbled text
   instead of the 3 separate, cleanly-named items the user actually
   uploaded. A zip with files sitting directly in the extracted folder
   (no subfolder — the common single-item case) still groups by the
   whole folder as before. */
function extractedFolderKey(file: FileItem): string | null {
  // WP-media items extracted from a zip carry the archive name explicitly
  // (they have no workspace path to parse). Group them by it so a zip's
  // WP-media contents fold under one folder — the same as disk-extracted files.
  if (file.sourceZip) return `zip:${file.sourceZip}`;
  if (!file.id.startsWith('ws:')) return null;
  const relPath = file.id.slice(3);
  const segments = relPath.split('/');
  const idx = segments.findIndex((s) => EXTRACTED_FOLDER_RE.test(s));
  if (idx === -1) return null;
  // Segments between the extracted-folder and the filename itself.
  const between = segments.slice(idx + 1, -1);
  if (between.length > 0) {
    // First subfolder level only — a variant like Roboto/static/Roboto-
    // Black.ttf still resolves to "Roboto", not "static".
    return `${segments[idx]}${NESTED_GROUP_SEP}${between[0]}`;
  }
  return segments[idx];
}

export function guessFontFamilyFromFilename(name: string): string {
  let base = name.replace(/\.[^.]+$/, '');
  base = base.replace(UPLOAD_SUFFIX_RE, '');
  base = base.replace(VARIABLE_FONT_SUFFIX_RE, '');
  let family = base;
  let prev: string;
  do {
    prev = family;
    family = family.replace(STYLE_TOKEN_RE, '');
  } while (family !== prev && family.length > 0);
  family = family.replace(/[-_]+$/, '').trim();
  return family || base;
}

// Matches a single filename token that's entirely weight-word / "Italic" /
// both compounded ("BlackItalic") / neither (empty → no match). Anchored
// full-token (^...$) since this runs per already-split token, not the tail
// of the whole filename.
const TOKEN_STYLE_RE = new RegExp(`^(${WEIGHT_WORDS})?(italic|oblique)?$`, 'i');
function parseStyleToken(tok: string): { weight?: number; style?: string } | null {
  if (/^\d{3}$/.test(tok)) return { weight: parseInt(tok, 10) };
  const m = tok.match(TOKEN_STYLE_RE);
  if (!m || (!m[1] && !m[2])) return null;
  return {
    weight: m[1] ? WEIGHT_NAME_TO_NUM[m[1].toLowerCase()] : undefined,
    style: m[2] ? 'Italic' : undefined,
  };
}

/* Weight/style guessed from filename tokens — same rationale as the family
   guess above: no network fetch, works uniformly across every font format. */
function guessFontVariantFromFilename(name: string): { weight?: number; style?: string } {
  const base = name.replace(/\.[^.]+$/, '').replace(UPLOAD_SUFFIX_RE, '');
  const tokens = base.split(/[-_\s]+/);
  let weight: number | undefined;
  let style: string | undefined;
  for (const tok of tokens) {
    const parsed = parseStyleToken(tok);
    if (!parsed) continue;
    if (parsed.weight !== undefined) weight = parsed.weight;
    if (parsed.style) style = parsed.style;
  }
  return { weight, style };
}

/* Weight/style label for a font file's caption, e.g. "700 Bold" or
   "200 Extra Light · Italic". Filename-based (see guessFontVariantFromFilename). */
function getFontVariantLabel(file: FileItem): string {
  const { weight, style } = guessFontVariantFromFilename(file.name);
  const parts: string[] = [];
  if (weight) {
    const known = WEIGHT_NAMES[weight];
    parts.push(known ? `${weight} ${translate(`media.fontWeight.w${weight}`)}` : String(weight));
  }
  if (style && !parts.some((p) => p.includes(style))) parts.push(style === 'Italic' ? translate('media.fontStyle.italic') : style);
  return parts.join(' · ');
}

/* Display name for a font row — strips the upload backend's random
   `-<timestamp>-<hash>` suffix (kanban #859 follow-up) so the row shows
   "ExtraLight.ttf" instead of "Poppins-ExtraLight-1783174980415-8f5869c3.ttf".
   Inside a multi-file family folder, also drops the repeated family prefix
   (every row down there is already known to be a Poppins variant) — for a
   single-file "family" (no folder, flat row) the family name is the only
   thing distinguishing it from other rows, so it's kept. */
function cleanFontFileName(name: string, family: string | null): string {
  const dot = name.lastIndexOf('.');
  const ext = dot >= 0 ? name.slice(dot) : '';
  let base = (dot >= 0 ? name.slice(0, dot) : name).replace(UPLOAD_SUFFIX_RE, '');
  if (family && base.toLowerCase().startsWith(family.toLowerCase())) {
    const rest = base.slice(family.length).replace(/^[-_]+/, '');
    if (rest) base = rest;
  }
  return base + ext;
}

// Site backups (full WP export zips) get extracted straight into
// uploads/<name>-extracted/ so their contents can be inspected, but
// everything under a plugin/theme's OWN bundled assets in there — icon
// fonts, vendor JS, editor chrome — is implementation detail, not user
// content. Without this, restoring/inspecting a backup flooded the Files
// tab with e.g. WooCommerce's internal star-rating icon font next to the
// user's own uploaded fonts, with no way to tell them apart.
const VENDOR_PATH_RE = /\/(?:wp-content\/)?plugins\/|\/(?:wp-content\/)?themes\/[^/]+\/(?:vendor|node_modules)\//i;
// Google Fonts (and most font foundries') zip downloads always bundle a
// license/readme alongside the actual font files (OFL.txt, LICENSE.txt,
// README.txt, DESCRIPTION.en_us.html, ...). These aren't something the
// user asked to upload — they're packaging boilerplate that came along
// for the ride — so they're hidden entirely rather than cluttering Docs
// with a folder full of license text next to the fonts the user actually
// wanted (kanban #910 follow-up: "only get the font file, not txt/
// readme").
const FONT_PACKAGE_BOILERPLATE_RE = /^(OFL|LICENSE|README|NOTICE|COPYING)(\.[a-z0-9_.]+)?$|^DESCRIPTION\.[a-z_]+\.html$/i;
export function categorize(node: WorkspaceFileNode): Category | null {
  if (node.type !== 'file') return null;
  if (VENDOR_PATH_RE.test(node.path)) return null;
  if (FONT_PACKAGE_BOILERPLATE_RE.test(node.name)) return null;
  // Code/source files belong in the Code Files panel, not Docs — filter
  // them out before any MIME check so a `text/javascript` JS file doesn't
  // slip through to Docs below. Docs is scoped to PDF/Markdown only, so
  // there's no `text/*` MIME fallback here either — a broad text/* match
  // would let .txt/.csv/etc. back in through the side door.
  if (CODE_RE.test(node.name)) return null;
  const mime = node.mimeType || '';
  if (mime.startsWith('image/') || IMAGE_RE.test(node.name)) return 'images';
  if (mime.startsWith('video/') || VIDEO_RE.test(node.name)) return 'videos';
  if (mime.startsWith('audio/') || AUDIO_RE.test(node.name)) return 'audio';
  if (isFontMime(mime) || FONT_RE.test(node.name)) return 'fonts';
  if (mime === 'application/pdf' || DOC_RE.test(node.name)) return 'docs';
  return null;
}

export function flattenWorkspaceFiles(nodes: WorkspaceFileNode[]): WorkspaceFileNode[] {
  const out: WorkspaceFileNode[] = [];
  for (const n of nodes) {
    if (n.type === 'file') out.push(n);
    if (n.children) out.push(...flattenWorkspaceFiles(n.children));
  }
  return out;
}

/* Mime/ext → category for a WP Media Library item. */
export function categorizeSiteMedia(m: SiteMedia): Category {
  const mime = m.mimeType || '';
  if (mime.startsWith('image/') || IMAGE_RE.test(m.filename)) return 'images';
  if (mime.startsWith('video/') || VIDEO_RE.test(m.filename)) return 'videos';
  if (mime.startsWith('audio/') || AUDIO_RE.test(m.filename)) return 'audio';
  if (isFontMime(mime) || FONT_RE.test(m.filename)) return 'fonts';
  return 'docs';
}

/* Extension-only category guess for a bare filename — no mime/path
   available (e.g. an already-open doc tab, which only carries a name).
   Used by the doc-file switcher (kanban #119 follow-up) to group an
   already-open image/video/audio tab the same way as one not yet opened. */
export function categorizeByName(name: string): Category | null {
  if (CODE_RE.test(name)) return null;
  if (IMAGE_RE.test(name)) return 'images';
  if (VIDEO_RE.test(name)) return 'videos';
  if (AUDIO_RE.test(name)) return 'audio';
  if (FONT_RE.test(name)) return 'fonts';
  if (DOC_RE.test(name)) return 'docs';
  return null;
}

/* Best-effort MIME from a filename when the fetched blob's `type` is
   empty (some WP / CDN responses omit Content-Type). Used by the
   "Use in chat" action so the chat-input pill can pick the right icon
   based on the wrapped File's `.type`. */
export function guessMimeFromName(name: string): string {
  const ext = (name.split('.').pop() || '').toLowerCase();
  switch (ext) {
    case 'png':  return 'image/png';
    case 'jpg':
    case 'jpeg': return 'image/jpeg';
    case 'gif':  return 'image/gif';
    case 'webp': return 'image/webp';
    case 'svg':  return 'image/svg+xml';
    case 'mp4':  return 'video/mp4';
    case 'mov':  return 'video/quicktime';
    case 'webm': return 'video/webm';
    case 'mp3':  return 'audio/mpeg';
    case 'wav':  return 'audio/wav';
    case 'ogg':  return 'audio/ogg';
    case 'pdf':  return 'application/pdf';
    default:     return 'application/octet-stream';
  }
}

/* ── Main panel ── */
export function MediaGalleryPanel() {
  const { mediaGallery, addAttachedFiles, attachExistingFile, attachedFiles, openDocFile, openedDocs, workspaceFilesVersion } = useChat();
  /* Handoff sub-permission — gates every delete path (row menus, bulk). */
  const canDeleteFiles = useSubPermission('library.delete');
  const { t: tr } = useT();
  /* Persisted across mount/unmount so closing the doc artifact and
     re-opening the Files tab restores whatever category the user was
     last browsing (Docs, Audio, etc.) instead of snapping back to
     Images every time. */
  /* Always open the Files tab on the Images category by default — per
     product, Images is the most-used surface and persisting the last
     pick (the previous behaviour) made the panel "stick" on a less-used
     category if the user happened to leave it there. */
  const [activeCategory, setActiveCategory] = React.useState<Category>('images');
  const [query, setQuery] = React.useState('');
  /* The site's own source — pages, globals, components, snippets — behind the
     Code category. Fetched here rather than inside SiteCodeList because the
     nav row's count needs the list before the pane is ever opened. The four
     underlying listings are module-cached and shared with Site tree and the
     page picker, so mounting the Files panel doesn't re-fetch them. */
  const { entries: codeEntries, loading: codeLoading } = useSiteCodeFiles();
  // Top scroll fade (file list pane) shows only once scrolled down, same
  // convention as SkillsCatalogPanel — never overlays the first row.
  const [fileListScrolled, setFileListScrolled] = React.useState(false);
  // Bottom scroll fade shows only when there's actually more content BELOW
  // the current view — a short list (e.g. 3 font families) that already
  // fits the pane shouldn't have its last row permanently dimmed by a fade
  // with nothing to scroll to. Recomputed on every scroll AND whenever the
  // list's ref callback fires (mount / content-size change), since adding
  // or removing rows can create or remove overflow without a scroll event.
  const [fileListHasMoreBelow, setFileListHasMoreBelow] = React.useState(false);
  const fileListScrollRef = React.useRef<HTMLDivElement>(null);
  const updateFileListBottomFade = React.useCallback((el: HTMLDivElement | null) => {
    if (!el) return;
    // 2px slack — fonts/rounding can leave scrollHeight a hair taller than
    // clientHeight even when visually "at the bottom".
    setFileListHasMoreBelow(el.scrollHeight - el.scrollTop - el.clientHeight > 2);
  }, []);
  // Fonts (kanban #859 follow-up): files sharing a family (e.g. every
  // Poppins weight/style) are grouped into a folder row instead of listing
  // each variant flat. Collapsed by default; tracks which families the
  // user has opened. Keyed by family name — stable across re-fetches since
  // grouping is filename-based, not by id.
  const [expandedFontFamilies, setExpandedFontFamilies] = React.useState<Set<string>>(new Set());
  const toggleFontFamily = React.useCallback((family: string) => {
    setExpandedFontFamilies((prev) => {
      const next = new Set(prev);
      if (next.has(family)) next.delete(family); else next.add(family);
      return next;
    });
  }, []);
  // Zip uploads (kanban #8) auto-extract into a `<zipname>-extracted/`
  // sibling folder — a 10-20 file zip used to dump every extracted file
  // as its own flat row in whichever tab it landed in. Every OTHER
  // category (Images/Videos/Audio/Docs — Fonts already groups by family
  // instead) now groups files that share the same extracted folder into
  // one collapsible row, same collapsed-by-default UX as font families.
  const [expandedFileFolders, setExpandedFileFolders] = React.useState<Set<string>>(new Set());
  const toggleFileFolder = React.useCallback((key: string) => {
    setExpandedFileFolders((prev) => {
      const next = new Set(prev);
      if (next.has(key)) next.delete(key); else next.add(key);
      return next;
    });
  }, []);
  // Source filter — Uploaded / Generated, next to the search box (Images
  // and Docs only). Matches the per-row source pill already shown on the
  // right of every FileRow, so a user can isolate one without reading
  // every label. null = no filter ("All"), same convention as Skills'
  // selectedCategory.
  // Keyed per-category (not a single shared value) — Images and Docs each
  // get their own independent selection, so picking "Uploaded" on the
  // Images tab doesn't silently change what the Docs tab's dropdown/count
  // shows too. Categories without a dropdown (Videos/Audio/Fonts) never
  // get an entry here and are never filtered.
  const [sourceFilters, setSourceFilters] = React.useState<Partial<Record<Category, 'Uploaded' | 'Generated' | null>>>({});
  const sourceFilter = sourceFilters[activeCategory] ?? null;
  const setSourceFilter = React.useCallback((value: 'Uploaded' | 'Generated' | null) => {
    setSourceFilters((prev) => ({ ...prev, [activeCategory]: value }));
  }, [activeCategory]);
  // Bulk-delete select mode — there's no separate "enter select mode" step;
  // clicking ANY row (selectFile below) turns it on and selects that file
  // in one action, and every row grows a checkbox from then on. Selection
  // is cleared whenever select mode turns off (Cancel or after a
  // successful bulk delete).
  const [selectMode, setSelectMode] = React.useState(false);
  const [selectedIds, setSelectedIds] = React.useState<Set<string>>(new Set());
  const exitSelectMode = React.useCallback(() => {
    setSelectMode(false);
    setSelectedIds(new Set());
  }, []);
  const selectFile = React.useCallback((file: FileItem) => {
    setSelectMode(true);
    setSelectedIds((prev) => {
      const next = new Set(prev);
      if (next.has(file.id)) next.delete(file.id); else next.add(file.id);
      return next;
    });
  }, []);
  // Selections reference ids from the PREVIOUS category's list — switching
  // tabs would otherwise carry over ids that mean nothing (or the wrong
  // thing) in the new list.
  React.useEffect(() => { setSelectedIds(new Set()); }, [activeCategory]);
  const [hoveredFileId, setHoveredFileId] = React.useState<string | null>(null);
  /* SINGLE shared preview close-timer for the whole list. Because every row
     calls the same cancel/schedule, entering a new row cancels the close that
     leaving the previous row scheduled — so the preview swaps cleanly row→row
     with no blink (the old per-row timers raced and nulled the new preview).
     The 120ms debounce still lets the cursor cross the gap from the row onto
     the floating preview card without it closing. */
  const previewCloseTimer = React.useRef<number | null>(null);
  const cancelPreviewClose = React.useCallback(() => {
    if (previewCloseTimer.current !== null) {
      window.clearTimeout(previewCloseTimer.current);
      previewCloseTimer.current = null;
    }
  }, []);
  /* Thumb click TOGGLES the card (open → same thumb again closes it;
     another thumb swaps it). The card is click-driven now, not hover. */
  const openPreview = React.useCallback((file: FileItem) => {
    cancelPreviewClose();
    setHoveredFileId((cur) => (cur === file.id ? null : file.id));
  }, [cancelPreviewClose]);
  /* Click anywhere else, or Escape, closes the open card. The thumb and
     the card both stopPropagation on click, so a document-level click
     listener only ever sees clicks OUTSIDE them (React ≥17 stops the
     native event at the root when a handler calls stopPropagation). */
  React.useEffect(() => {
    if (hoveredFileId === null) return;
    const onDocClick = () => setHoveredFileId(null);
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') setHoveredFileId(null); };
    document.addEventListener('click', onDocClick);
    document.addEventListener('keydown', onKey);
    return () => {
      document.removeEventListener('click', onDocClick);
      document.removeEventListener('keydown', onKey);
    };
  }, [hoveredFileId]);
  const schedulePreviewClose = React.useCallback(() => {
    cancelPreviewClose();
    previewCloseTimer.current = window.setTimeout(() => {
      setHoveredFileId(null);
      previewCloseTimer.current = null;
      /* 300ms (was 120): the card now hangs off the row's right edge, so
         the cursor has to cross the row's source/kebab column to reach
         it — enough travel that 120ms closed the card mid-way. */
    }, 300);
  }, [cancelPreviewClose]);
  React.useEffect(() => () => cancelPreviewClose(), [cancelPreviewClose]);

  /* Universal-search "open this file" handoff.
     NewTabLauncher publishes a focus target on the mediaFocusBus the
     moment the user clicks a Files hit; this panel consumes the pending
     target on mount and live-subscribes for the already-open case. Maps
     the target's MIME to our 4-way category bucket (images / videos /
     audio / docs), then pins `query` to the filename so the visible
     list reduces to the chosen file. Fixes the bug where clicking a
     search suggestion opened the generic Files page instead of focusing
     the picked item. */
  React.useEffect(() => {
    const categoryFromTarget = (t: MediaFocusTarget): Category => {
      const mime = t.mimeType || '';
      if (mime.startsWith('image/') || IMAGE_RE.test(t.filename)) return 'images';
      if (mime.startsWith('video/') || VIDEO_RE.test(t.filename)) return 'videos';
      if (mime.startsWith('audio/') || AUDIO_RE.test(t.filename)) return 'audio';
      if (isFontMime(mime) || FONT_RE.test(t.filename)) return 'fonts';
      return 'docs';
    };
    const apply = (t: MediaFocusTarget) => {
      setActiveCategory(categoryFromTarget(t));
      setQuery(t.filename);
    };
    const pending = mediaFocusBus.consume();
    if (pending) apply(pending);
    return mediaFocusBus.subscribe(apply);
  }, []);
  /* Single shared <audio> element + currently-playing audio file id.
     Only one audio plays at a time — clicking a different audio row
     pauses the current one and starts the new one. Resets to null on
     end / error so the icon flips back to play. */
  /* Locally-deleted file ids (any `gen:` / `ws:` / `wp:` prefix). All three
     now issue a real backend DELETE (wp: via the WP REST API, gen:/ws: via
     DELETE /upload/workspace-files) — this hidden-ids set is the immediate
     UI feedback layer, and the safety net for the rare case the backend
     delete fails (network blip, file already gone, etc.). Persisted in
     localStorage so a failed-delete row doesn't reappear on page reload
     until the user retries. */
  const HIDDEN_IDS_KEY = 'wpos:files-panel:hidden-ids';
  const [hiddenIds, setHiddenIds] = React.useState<Set<string>>(() => {
    if (typeof window === 'undefined') return new Set();
    try {
      const raw = window.localStorage.getItem(HIDDEN_IDS_KEY);
      if (!raw) return new Set();
      const arr = JSON.parse(raw);
      return Array.isArray(arr) ? new Set<string>(arr) : new Set();
    } catch {
      return new Set();
    }
  });
  /* Ids the user deleted in THIS browser session. The reconcile effect below
     un-hides any persisted hidden id the server still returns — but a file
     just deleted this session is still on the server for the brief window
     before the backend DELETE + refetch lands, and must NOT flicker back in
     that gap. Session-scoped (a ref, not persisted): on the next page load it
     starts empty, so a file that's STILL on the server then (a prior failed
     delete, or one that never really went through) is correctly shown again
     instead of staying invisible forever. */
  const sessionDeletedIds = React.useRef<Set<string>>(new Set());
  const hideId = React.useCallback((id: string) => {
    sessionDeletedIds.current.add(id);
    setHiddenIds((prev) => {
      const next = new Set(prev);
      next.add(id);
      try {
        window.localStorage.setItem(HIDDEN_IDS_KEY, JSON.stringify([...next]));
      } catch { /* quota / private-mode — best effort, no-op fallback */ }
      return next;
    });
  }, []);

  /* Auto-unhide on re-creation.
     If the user previously deleted a file via the kebab menu, its
     `ws:<path>` id was persisted to localStorage so subsequent
     refreshes keep it hidden ("delete stays deleted"). But when the
     agent later re-creates the same path (a streamed write opens a
     doc tab via openDocFile), the file should reappear — otherwise
     it's silently invisible forever, even though the workspace API
     returns it. Treat any path that re-enters openedDocs as an
     intentional re-creation and scrub its hidden id. */
  React.useEffect(() => {
    if (openedDocs.length === 0) return;
    setHiddenIds((prev) => {
      if (prev.size === 0) return prev;
      const next = new Set(prev);
      let changed = false;
      for (const doc of openedDocs) {
        const id = `ws:${doc.path}`;
        if (next.delete(id)) changed = true;
      }
      if (!changed) return prev;
      try {
        window.localStorage.setItem(HIDDEN_IDS_KEY, JSON.stringify([...next]));
      } catch { /* quota / private-mode — best effort */ }
      return next;
    });
  }, [openedDocs]);

  const audioElRef = React.useRef<HTMLAudioElement | null>(null);
  if (typeof window !== 'undefined' && !audioElRef.current) {
    audioElRef.current = new Audio();
  }
  const [playingAudioId, setPlayingAudioId] = React.useState<string | null>(null);
  /* Set of file ids currently being attached to the chat composer via the
     "Use in chat" kebab action. Videos (and big images) can take seconds
     to fetch + upload; without this the user gets no feedback and starts
     spam-clicking. We block re-entrant clicks on the same id and the row
     renders a spinner over the kebab area while this is non-empty. */
  const [useInChatBusyIds, setUseInChatBusyIds] = React.useState<Set<string>>(() => new Set());
  React.useEffect(() => {
    const a = audioElRef.current;
    if (!a) return;
    const onEnded = () => setPlayingAudioId(null);
    const onPause = () => {
      // If the audio element pauses for any reason while we still think
      // something is playing, sync the UI so the pause icon flips back
      // to play.
      if (!a.ended) setPlayingAudioId((cur) => (a.paused ? null : cur));
    };
    a.addEventListener('ended', onEnded);
    a.addEventListener('pause', onPause);
    return () => {
      a.removeEventListener('ended', onEnded);
      a.removeEventListener('pause', onPause);
    };
  }, []);
  const handleAudioToggle = React.useCallback((file: FileItem) => {
    const a = audioElRef.current;
    if (!a || !file.thumbUrl) return;
    if (playingAudioId === file.id) {
      a.pause();
      setPlayingAudioId(null);
      return;
    }
    // Switching tracks: load new src + start from 0.
    a.src = file.thumbUrl;
    a.currentTime = 0;
    a.play()
      .then(() => setPlayingAudioId(file.id))
      .catch(() => setPlayingAudioId(null));
  }, [playingAudioId]);

  /* Workspace file list — agent-saved files in the /workspace/ tree.
     Served from a module-level cache (useWorkspaceFiles) warmed at app
     boot, so opening the Files tab — and switching categories within it —
     reads from memory instead of firing a fresh `workspace-files` request
     each time. Category is a pure client-side filter; the tree is identical
     regardless of it, so it must NOT drive a refetch (that redundant
     traffic was part of the 429 burst, #197).

     The refetch signal is `workspaceFilesVersion` bumping — ChatContext
     increments it on EVERY workspace-file-producing artifact event,
     whether or not the doc viewer auto-opens for it (kanban #909 follow-
     up: `openedDocs` growing used to be the only signal, but that only
     happens for user-CLICKED opens — an agent silently creating a file
     via a tool call never touched openedDocs, so Files → Docs never
     refreshed until something unrelated forced a refetch, or a full page
     reload). A failed / rate-limited refresh keeps the prior list (keep-
     on-failure in the hook) so files don't disappear on a transient 429. */
  const { files: workspaceFiles, refresh: refreshWorkspaceFiles } = useWorkspaceFiles();
  /* Skip the initial mount: the cache is already warmed at boot (and the
     hook self-loads if not), so the first effect run would be a redundant
     fetch. Only refresh when workspaceFilesVersion actually CHANGES
     afterwards. Debounced because a streamed turn can bump the count
     several times in quick succession (one per artifact) — coalesce into
     one trailing fetch. */
  const didMountRef = React.useRef(false);
  React.useEffect(() => {
    if (!didMountRef.current) { didMountRef.current = true; return; }
    const timer = window.setTimeout(() => { void refreshWorkspaceFiles(); }, 300);
    return () => { window.clearTimeout(timer); };
  }, [workspaceFilesVersion, refreshWorkspaceFiles]);

  /* WP Media Library — the user's actual uploaded files via the
     core /wp-json/wp/v2/media endpoint. Module-level cache (warmed once at
     app boot via preloadSiteMedia) shared with any other consumer (e.g.
     page pickers). We deliberately do NOT refresh on mount or category
     switch: the hook self-loads if the cache is empty, so media is fetched
     exactly ONCE per session — no duplicate `media?per_page=100` call on
     panel open (#197). `refreshSiteMedia` is still wired to the delete
     actions below, which re-sync after a real mutation. */
  const { media: siteMedia, refresh: refreshSiteMedia, remove: removeSiteMedia, removeMultiple: removeSiteMediaMultiple } = useSiteMedia();
  /* An upload made OUTSIDE this panel — WordPress's own Media page, in
     another tab — never reaches the once-per-session cache above until the
     whole Command Center reloads. Refetching on window focus (switching BACK
     to this already-open tab) catches that without reopening #197: a focus
     event is rare compared to a category switch or a re-render, and the
     5s floor keeps a flurry of alt-tabbing from refiring it. */
  const lastMediaFocusRefreshRef = React.useRef(0);
  React.useEffect(() => {
    const onFocus = () => {
      const now = Date.now();
      if (now - lastMediaFocusRefreshRef.current < 5000) return;
      lastMediaFocusRefreshRef.current = now;
      void refreshSiteMedia();
    };
    window.addEventListener('focus', onFocus);
    return () => window.removeEventListener('focus', onFocus);
  }, [refreshSiteMedia]);
  // Fonts live in the WP Fonts Library (not the Media Library), so they come
  // from a separate source and feed the Fonts tab (id prefix `font:`).
  const { fonts: siteFonts, remove: removeSiteFont } = useSiteFonts();

  /* Merge data sources:
       1. Chat-generated assets (mediaGallery.assets) → "Generation"
          rows in Images.
       2. WP Media Library (useSiteMedia) → "Upload" rows — these are
          the actual user-uploaded files visible in /wp-admin/upload.php.
       3. Workspace files (workspaceApi.listFiles) → "Upload" rows for
          agent-saved files in /workspace/ that aren't in WP yet. */
  const allFiles = React.useMemo<FileItem[]>(() => {
    const out: FileItem[] = [];
    /* Old-logic images (and other categorized files) can live on the
       workspace disk AND have a same-named twin in WP Media (the newer
       pipeline pushes chat images straight to WP). The dedupe further down
       hides the workspace copy in favour of the WP row — but that means
       deleting the visible WP row never unlinked the workspace file, so it
       lingered until the 24h cleanup sweep. Collect those hidden workspace
       paths keyed by basename here so the WP row can carry + delete them. */
    const wpNames = new Set(siteMedia.map((m) => m.filename));
    const collidedWsPaths = new Map<string, string[]>();
    for (const f of flattenWorkspaceFiles(workspaceFiles)) {
      if (!categorize(f)) continue;
      if (!wpNames.has(f.name)) continue;
      const arr = collidedWsPaths.get(f.name);
      if (arr) arr.push(f.path);
      else collidedWsPaths.set(f.name, [f.path]);
    }
    if (mediaGallery?.assets) {
      for (const a of mediaGallery.assets) {
        out.push({
          id: `gen:${a.id}`,
          name: a.prompt
            ? a.prompt.slice(0, 60) + (a.prompt.length > 60 ? '...' : '')
            : a.usage || a.id,
          category: 'images',
          source: 'Generated',
          thumbUrl: a.wp_url || a.local_path,
          fullUrl: a.wp_url || a.local_path,
        });
      }
    }
    for (const m of siteMedia) {
      const cat = categorizeSiteMedia(m);
      out.push({
        id: `wp:${m.id}`,
        /* Prefer the actual filename (with extension) over the WP
           attachment title — titles are often hand-edited human strings
           like "Runway bath download" while users want to see the real
           file they uploaded (`foo.mp4`). Fallback to title only if WP
           didn't return a filename. */
        name: m.filename || m.title || `Media ${m.id}`,
        category: cat,
        source: 'Uploaded',
        /* Videos use the raw `url` so the preview card can <video src=...>
           autoplay on hover. Images prefer the thumbnail when available
           (smaller, faster). Audio uses the raw url so the shared
           <audio> element can play it on click. Docs use the raw url so
           the preview card can `fetch()` the text content. */
        thumbUrl: cat === 'images'
          ? (m.thumbnailUrl || m.url)
          : m.url,
        // Always the real attachment URL — never the smaller thumbnail
        // rendition — so "open in new tab" (kanban #119) shows a proper
        // full-size preview instead of whatever thumbUrl picked for speed.
        fullUrl: m.url,
        size: formatFileSize(m.filesize),
        uploadedAt: m.modified || undefined,
        sourceZip: m.sourceZip || undefined,
        workspacePaths: collidedWsPaths.get(m.filename) || undefined,
      });
    }
    // Fonts from the WP Fonts Library → the Fonts tab (id prefix `font:`).
    // `sourceZip` still drives folder grouping when a font came from a zip.
    for (const f of siteFonts) {
      out.push({
        id: `font:${f.id}`,
        name: f.filename || `${f.family} ${f.weight}` || `Font ${f.id}`,
        category: 'fonts',
        source: 'Uploaded',
        // Fonts render via a placeholder icon (not the thumb), so this URL is
        // used only for Download / preview — never as an image background.
        thumbUrl: f.url || undefined,
        size: formatFileSize(f.size || 0),
        sourceZip: f.sourceZip || undefined,
      });
    }
    /* Dedupe: if a workspace file's basename also exists in WP Media
       Library, hide the workspace copy. WP versions are served from the
       local WP host (fast, range-request capable) while workspace copies
       come from the WPOS API (no Range support → big videos can't
       stream). Prefer the WP copy automatically. (`wpNames` + the collided
       paths were computed at the top of this memo.) */
    for (const f of flattenWorkspaceFiles(workspaceFiles)) {
      const cat = categorize(f);
      if (!cat) continue;
      if (wpNames.has(f.name)) continue; // already shown as Uploaded via WP
      /* `uploads/<file>` paths come from the ChatInput user-upload flow
         (fileApi.upload writes there on the backend), so they're
         "Uploaded". Everything else under the workspace tree is
         AI/agent-produced → "Generated". */
      const isUserUpload = f.path.startsWith('uploads/');
      out.push({
        id: `ws:${f.path}`,
        name: f.name,
        category: cat,
        source: isUserUpload ? 'Uploaded' : 'Generated',
        /* Serve URL for all categories — images render via background,
           videos / audio via the media elements, docs via fetched text
           preview in the hover card. */
        thumbUrl: getArtifactServeUrl(f.path),
        size: formatFileSize(f.size ?? 0),
        uploadedAt: extractUploadTimestamp(f.name),
      });
    }
    // Newest upload first. Items with no known timestamp (generated assets,
    // ancient WP attachments missing `modified`) sort to the back, keeping
    // their original relative order there (stable sort) rather than being
    // scattered — this is specifically "put fresh uploads at the top", not
    // a full chronological re-sort of everything.
    out.sort((a, b) => (b.uploadedAt ?? 0) - (a.uploadedAt ?? 0));
    /* Collapse duplicates by category + filename. The wpNames check above
       only removes a workspace copy that collides with a WP Media entry of
       the SAME name — it misses WP↔WP repeats, the same basename living in
       two workspace folders, and a doc that's both Generated (workspace) and
       Uploaded (WP) under a near-identical name. Those otherwise render the
       file two or three times, most visibly in Docs. The list is already
       newest-first, so keeping the first occurrence keeps the freshest copy.
       Category is part of the key so a same-named image and doc never merge. */
    // Prefer the copy that lives INSIDE a zip's extracted folder over a
    // standalone upload of the same file, so uploading an image and then a zip
    // that also contains it shows the file once — inside the zip folder — not
    // twice (kanban: "if the image is in the zip, show it only inside the zip,
    // no duplication"). Among same-kind copies the newest-first sort above
    // already placed the freshest first; Map.set on an existing key preserves
    // that position, so replacing a standalone with its zip twin doesn't
    // disturb ordering.
    const byKey = new Map<string, FileItem>();
    for (const f of out) {
      const key = `${f.category}:${f.name.trim().toLowerCase()}`;
      const existing = byKey.get(key);
      if (!existing) { byKey.set(key, f); continue; }
      if (extractedFolderKey(f) != null && extractedFolderKey(existing) == null) {
        byKey.set(key, f);
      }
    }
    return [...byKey.values()];
  }, [mediaGallery, siteMedia, siteFonts, workspaceFiles]);

  /* Reconcile persisted hides against the server (kanban follow-up: "I have
     files in the workspace but the Docs/Audio tab shows nothing").
     `hiddenIds` is persisted to localStorage so a delete survives a reload —
     but that also meant a file the user deleted in a PAST session stayed
     hidden forever even though it's still on the server (a backend delete that
     silently failed, or one that was later re-created). Here, whenever the
     server list changes, we un-hide any hidden id the server STILL returns and
     that wasn't deleted in THIS session (sessionDeletedIds) — trusting the
     server as the source of truth. Optimistic same-session deletes are exempt,
     so a freshly-deleted row doesn't flicker back before its backend DELETE +
     refetch completes. `allFiles` carries every id (hiding is applied later),
     so it's the right present-on-server set; it doesn't depend on hiddenIds,
     so pruning here can't loop. */
  React.useEffect(() => {
    const present = new Set(allFiles.map((f) => f.id));
    // Delete confirmed: once the server no longer returns a session-deleted id,
    // that delete truly landed — forget it. Then if the SAME path is later
    // restored/re-created (e.g. re-uploading a zip to restore a file you'd
    // deleted from it), it's no longer treated as "just deleted", so the
    // reconcile below un-hides it and it shows IMMEDIATELY — no page reload
    // needed (kanban: "restored file only shows after page load").
    for (const id of sessionDeletedIds.current) {
      if (!present.has(id)) sessionDeletedIds.current.delete(id);
    }
    setHiddenIds((prev) => {
      if (prev.size === 0) return prev;
      const next = new Set(prev);
      let changed = false;
      for (const id of prev) {
        if (present.has(id) && !sessionDeletedIds.current.has(id)) {
          next.delete(id);
          changed = true;
        }
      }
      if (!changed) return prev;
      try {
        window.localStorage.setItem(HIDDEN_IDS_KEY, JSON.stringify([...next]));
      } catch { /* quota / private-mode — best effort */ }
      return next;
    });
  }, [allFiles]);

  /* Every category is always rendered in the left-nav, empty or not — the
     panel promises images, audios, videos, docs and fonts, and a group that
     only appears once it has a file reads as unsupported (QA ISS-1602). */
  const availableCategories = React.useMemo(() => {
    /* Code is always available — it lists the site itself, which exists
       whether or not anyone has uploaded a file. */
    const set = new Set<Category>(['images', 'audio', 'videos', 'fonts', 'docs', 'code']);
    for (const f of allFiles) {
      if (hiddenIds.has(f.id)) continue;
      set.add(f.category);
    }
    return set;
  }, [allFiles, hiddenIds]);

  const visibleCategoryDefs = React.useMemo(
    () => CATEGORY_DEFS.filter((c) => availableCategories.has(c.key)),
    [availableCategories],
  );

  // Per-category file count shown on each row — same hiddenIds-aware
  // counting as availableCategories (so a just-deleted file's count
  // updates immediately) PLUS each category's OWN sourceFilters entry
  // (Images/Docs only have one), so picking "Uploaded"/"Generated" on one
  // tab updates only that tab's count — Videos/Audio/Fonts (no entry in
  // sourceFilters) and the OTHER of Images/Docs are never affected.
  //
  // Also applies the search text, the same per-file name match `filtered`
  // uses below — without this the counts stood still while searching, so a
  // search for "sample" left "Images 4" on screen next to two matching rows.
  // Code's count runs SiteCodeList's own filter, so it matches the rows listed.
  const categoryCounts = React.useMemo(() => {
    const counts = new Map<Category, number>();
    const q = query.trim().toLowerCase();
    // Fonts are grouped into family folders (kanban #859/#910) — the
    // sidebar count should read as "N families", not "N variation files"
    // (a family with 8 weights would otherwise show "8" next to a single
    // folder, which reads as a bug). Track distinct family names instead
    // of incrementing per file.
    const fontFamilies = new Set<string>();
    // Every other category groups zip-extracted items into folders too
    // (kanban #910 follow-up) — same fix applies: count distinct groups
    // (extracted-folder key, or the file's own id if it isn't part of
    // one) instead of raw file count, so a Docs folder of 5 license/
    // readme files shows "1", not "5".
    const groupedUnits = new Map<Category, Set<string>>();
    for (const f of allFiles) {
      if (hiddenIds.has(f.id)) continue;
      const filterForFileCategory = sourceFilters[f.category];
      if (filterForFileCategory && f.source !== filterForFileCategory) continue;
      if (q && !f.name.toLowerCase().includes(q)) continue;
      if (f.category === 'fonts') {
        // Zip-extracted fonts count as one unit per zip folder; fonts uploaded
        // directly count per family — mirrors fontGroups' grouping so the
        // sidebar number matches the folder/rows actually rendered.
        const zipKey = extractedFolderKey(f);
        fontFamilies.add(zipKey ? `zip:${zipKey}` : `family:${guessFontFamilyFromFilename(f.name)}`);
        continue;
      }
      const key = extractedFolderKey(f) ?? `single:${f.id}`;
      if (!groupedUnits.has(f.category)) groupedUnits.set(f.category, new Set());
      groupedUnits.get(f.category)!.add(key);
    }
    for (const [cat, units] of groupedUnits) counts.set(cat, units.size);
    if (fontFamilies.size > 0) counts.set('fonts', fontFamilies.size);
    /* Code isn't in allFiles — it comes from the site listing, not the
       upload tree — so its count is set from that list directly. */
    counts.set('code', filterCodeEntries(codeEntries, query).length);
    return counts;
  }, [allFiles, hiddenIds, sourceFilters, codeEntries, query]);

  /* If the active category has no files (e.g. the user was on "Audio"
     and a refresh dropped all audio entries), fall back to "images". */
  React.useEffect(() => {
    if (!availableCategories.has(activeCategory)) setActiveCategory('images');
  }, [availableCategories, activeCategory]);

  /* Prefetch every Docs preview the moment the Docs section is opened, so
     hovering a row shows the preview straight from cache with NO network
     request — the user wants the data fetched on open, not on hover. Each
     prefetch runs through the serveFetch / runServeTask concurrency gate
     (max 4 in flight, retry-on-429), so warming a whole folder can't trip
     the rate limit (#197). Re-runs are cheap: prefetchDocPreview no-ops on
     anything already cached or in flight. We warm ALL docs (not just the
     query-filtered subset) so searching within Docs is instant too. */
  React.useEffect(() => {
    if (activeCategory !== 'docs') return;
    for (const f of allFiles) {
      if (f.category === 'docs' && !hiddenIds.has(f.id)) {
        prefetchDocPreview(f.name, f.thumbUrl);
      }
    }
  }, [activeCategory, allFiles, hiddenIds]);

  const filtered = React.useMemo(() => {
    const q = query.trim().toLowerCase();
    return allFiles.filter((f) => {
      if (hiddenIds.has(f.id)) return false;
      if (f.category !== activeCategory) return false;
      // Source filter dropdown only renders for Images/Docs — ignore it
      // elsewhere so a filter picked there doesn't silently apply to
      // Videos/Audio/Fonts where there's no control showing it's on.
      if ((activeCategory === 'images' || activeCategory === 'docs') && sourceFilter && f.source !== sourceFilter) return false;
      if (!q) return true;
      return f.name.toLowerCase().includes(q);
    });
  }, [allFiles, activeCategory, query, hiddenIds, sourceFilter]);

  // "Select all" — selects every file currently visible in this tab
  // (respects the active category + search/source filter, same set
  // `filtered` already drives for rendering and for the bulk-delete
  // handler below). Also flips select mode on if it wasn't already,
  // same one-step affordance as clicking an individual row. A second
  // click with everything already selected deselects all instead of
  // being a no-op, so the same control works as a toggle.
  const allFilteredSelected = filtered.length > 0 && filtered.every((f) => selectedIds.has(f.id));
  const toggleSelectAll = React.useCallback(() => {
    setSelectMode(true);
    setSelectedIds((prev) => {
      const allSelected = filtered.length > 0 && filtered.every((f) => prev.has(f.id));
      return allSelected ? new Set() : new Set(filtered.map((f) => f.id));
    });
  }, [filtered]);

  /* Group the Fonts category by family (kanban #859 follow-up) — a family
     with only one file renders as a normal row (a folder for one item is
     just noise); 2+ files become a collapsible folder. Order preserved:
     groups appear in the order their first file appears in `filtered`. */
  type RawFontGroup =
    | { key: string; kind: 'zip'; zipKey: string; label: string; files: FileItem[] }
    | { key: string; kind: 'family'; family: string; label: string; files: FileItem[] };
  const fontGroups = React.useMemo(() => {
    if (activeCategory !== 'fonts') return null;
    const order: string[] = [];
    const map = new Map<string, RawFontGroup>();
    for (const f of filtered) {
      // Fonts extracted from a zip group under the zip-named folder — same as
      // every other tab (kanban: "make one folder with the zip name in all
      // tabs, fonts included") — NOT by font family. Fonts uploaded directly
      // still group by family (Poppins, Inter, ...), the established behaviour.
      const zipKey = extractedFolderKey(f);
      if (zipKey) {
        const key = `zip:${zipKey}`;
        if (!map.has(key)) { map.set(key, { key, kind: 'zip', zipKey, label: cleanExtractedFolderName(zipKey), files: [] }); order.push(key); }
        map.get(key)!.files.push(f);
      } else {
        const family = guessFontFamilyFromFilename(f.name);
        const key = `family:${family}`;
        if (!map.has(key)) { map.set(key, { key, kind: 'family', family, label: family, files: [] }); order.push(key); }
        map.get(key)!.files.push(f);
      }
    }
    // Heaviest weight first (900 → 100), matching how font pickers list
    // variants; italic sorts after its non-italic counterpart at the same
    // weight rather than scattering italics to the end. Files the weight
    // guess can't read anything from (undefined) sort last.
    const byWeightDesc = (a: FileItem, b: FileItem) => {
      const av = guessFontVariantFromFilename(a.name);
      const bv = guessFontVariantFromFilename(b.name);
      const aw = av.weight ?? -1;
      const bw = bv.weight ?? -1;
      if (aw !== bw) return bw - aw;
      return (av.style ? 1 : 0) - (bv.style ? 1 : 0);
    };
    const groups = order.map((key) => {
      const g = map.get(key)!;
      const files = [...g.files].sort(byWeightDesc);
      // A zip group is ALWAYS a folder (even a single font); a family needs
      // 2+ variants to be worth folding (a lone font stays a flat row).
      const isFolder = g.kind === 'zip' ? true : files.length > 1;
      return { ...g, files, isFolder };
    });
    // Folders first (zip folders + multi-variant families), then loose
    // single-file family rows. Stable within each partition, so
    // first-occurrence order is preserved.
    return [...groups.filter((g) => g.isFolder), ...groups.filter((g) => !g.isFolder)];
  }, [filtered, activeCategory]);

  /* Group every OTHER category (Images/Videos/Audio/Docs) by shared
     "-extracted" zip folder — a file not inside one gets a unique key of
     its own so it always renders as a normal flat row, same "singleton
     stays flat, 2+ becomes a folder" rule as fontGroups, and the same
     order-preserving mechanics (first occurrence in `filtered` decides
     position). Returns null when nothing in this tab came from a zip, so
     the plain flat-list render path is untouched for the common case. */
  const folderGroups = React.useMemo(() => {
    if (activeCategory === 'fonts') return null;
    const order: string[] = [];
    const map = new Map<string, { key: string; isFolder: boolean; files: FileItem[] }>();
    for (const f of filtered) {
      const zipKey = extractedFolderKey(f);
      const key = zipKey ?? `single:${f.id}`;
      if (!map.has(key)) { map.set(key, { key, isFolder: zipKey !== null, files: [] }); order.push(key); }
      map.get(key)!.files.push(f);
    }
    const groups = order.map((key) => map.get(key)!);
    // A zip-derived group is ALWAYS a folder — even a single extracted file
    // renders inside its zip-named folder (product: "make one folder with the
    // zip name" in every tab, regardless of how many files it holds). Files not
    // from a zip keep the flat single-row treatment. If nothing in this tab
    // came from a zip, return null so the plain flat-list path is untouched.
    if (!groups.some((g) => g.isFolder)) return null;
    // Folders first, then loose single files. Stable within each partition, so
    // first-occurrence order is kept.
    return [...groups.filter((g) => g.isFolder), ...groups.filter((g) => !g.isFolder)];
  }, [filtered, activeCategory]);

  // Recompute the bottom-fade visibility whenever the rendered content
  // changes size (category switch, search filter, expand/collapse a
  // folder, delete a row, ...) — a scroll event alone wouldn't fire for
  // any of these, so a short list that just became short enough to fit
  // entirely would otherwise keep showing a fade with nothing left below.
  React.useEffect(() => {
    updateFileListBottomFade(fileListScrollRef.current);
  }, [filtered, fontGroups, folderGroups, expandedFontFamilies, expandedFileFolders, updateFileListBottomFade]);

  /* The actual single-file action, once anything that needed confirming has
     been confirmed (see handleAction below). A folder, a font family and the
     multi-select Delete button all go through performBulkDelete instead,
     for the SAME confirmation and the same batched network calls. */
  const performFileAction = async (action: 'download' | 'use-in-chat' | 'delete', file: FileItem, opts?: { skipMediaRefresh?: boolean; skipWorkspaceRefresh?: boolean }) => {
    // Every delete path funnels through here — the backstop for the hidden rows.
    if (action === 'delete' && !canDeleteFiles) return;
    if (action === 'download' && file.thumbUrl) {
      const a = document.createElement('a');
      a.href = file.thumbUrl;
      a.download = file.name;
      a.target = '_blank';
      a.rel = 'noopener noreferrer';
      document.body.appendChild(a);
      a.click();
      a.remove();
      return;
    }

    if (action === 'delete') {
      /* If the file is currently playing as audio, stop it first so the
         icon state doesn't get stuck on "pause" after the row disappears. */
      if (playingAudioId === file.id) {
        audioElRef.current?.pause();
        setPlayingAudioId(null);
      }

      if (file.id.startsWith('font:')) {
        /* Fonts Library — DELETE /wpcursor-ewb/v2/fonts/{id} (removes the
           face, its family if empty, and the underlying file). `removeSiteFont`
           optimistically drops it from the shared cache + notifies. */
        const faceId = Number(file.id.slice(5));
        if (Number.isFinite(faceId)) {
          await removeSiteFont(faceId);
        }
        return;
      }

      if (file.id.startsWith('wp:')) {
        /* WP Media Library — real DELETE via REST. `removeSiteMedia`
           already optimistically filters the deleted id out of the
           shared cache and notifies listeners, so the extra full
           `media?per_page=100` refetch is normally just a defensive
           re-sync — skipped during bulk delete (see the multi-select
           handler below) so N selected files don't fire N identical
           refetches; the caller does ONE refresh after the whole batch. */
        const wpId = Number(file.id.slice(3));
        if (Number.isFinite(wpId)) {
          await removeSiteMedia(wpId);
          /* Also unlink any old-logic workspace copy hidden behind this WP
             row (same basename) so it's gone now instead of surviving until
             the 24h cleanup sweep. */
          if (file.workspacePaths?.length) {
            await Promise.all(
              file.workspacePaths.map((p) => workspaceApi.deleteFile(p).catch(() => {})),
            );
            if (!opts?.skipWorkspaceRefresh) await refreshWorkspaceFiles();
          }
          if (!opts?.skipMediaRefresh) await refreshSiteMedia();
        }
        return;
      }

      if (file.id.startsWith('ws:')) {
        /* Workspace file — DELETE /upload/workspace-files?path=... on the
           remote API. The backend supports this; we still hide locally
           on success (or failure) so the row disappears immediately. */
        const path = file.id.slice(3); // strip `ws:` prefix
        hideId(file.id);
        try {
          await workspaceApi.deleteFile(path);
          // Re-sync the shared cache so the tree reflects the server state.
          // Skipped during bulk delete (see the multi-select handler below)
          // so N selected files don't fire N identical full-tree refetches
          // on top of N DELETE calls — the caller does ONE refresh after
          // the whole batch instead.
          if (!opts?.skipWorkspaceRefresh) await refreshWorkspaceFiles();
        } catch {
          /* Backend rejected the delete (auth, missing path, etc.) — the
             local hide still keeps the row off-screen so the user sees
             immediate feedback. The hidden-id will reappear on hard
             reload, at which point the user can try again. */
        }
        return;
      }

      /* Chat-generated (`gen:`) assets — if the asset was promoted into
         WP Media Library (wp_attachment_id present), DELETE it there so
         the actual file is removed from the WP database. Otherwise the
         asset is still just a file under the user's backend workspace
         (asset.local_path) — same storage the `ws:` branch above deletes
         from, so route it through the same real DELETE instead of only
         hiding locally. */
      if (file.id.startsWith('gen:')) {
        const genId = file.id.slice(4);
        const asset = mediaGallery?.assets?.find((a) => a.id === genId);
        hideId(file.id);
        /* A generated image mirrored to WP keeps BOTH a wp_attachment_id and
           its original local_path, so delete BOTH (independent ifs, not
           else-if) — the old else-if only removed the WP attachment and
           orphaned the workspace copy until the 24h cleanup sweep. */
        if (asset?.wp_attachment_id) {
          try {
            await removeSiteMedia(asset.wp_attachment_id);
            if (!opts?.skipMediaRefresh) await refreshSiteMedia();
          } catch { /* swallow: row is already hidden via hideId */ }
        }
        if (asset?.local_path) {
          try {
            await workspaceApi.deleteFile(asset.local_path);
            if (!opts?.skipWorkspaceRefresh) await refreshWorkspaceFiles();
          } catch { /* backend rejected it; local hide keeps the row off-screen */ }
        }
        return;
      }

      /* Unknown id prefix — hide locally as a safe fallback. */
      hideId(file.id);
      return;
    }

    if (action === 'use-in-chat') {
      /* Fetch the asset from its public URL, wrap it in a File so the
         normal upload pipeline (fileApi.upload) ingests it, and let
         ChatInput render the standard "uploaded file" pill.

         Use the URL's last path segment as the filename (NOT file.name —
         that's the human-friendly title like "CYBER MOUSE HOODIE" without
         an extension, which would defeat MIME-by-extension detection and
         the chat would show a text pill instead of the image preview). */
      if (!file.thumbUrl) return;
      const filenameFromUrl =
        (file.thumbUrl.split('?')[0].split('#')[0].split('/').pop() || '').trim()
        || file.name
        || 'attachment';
      /* De-dup: if a chat pill with this filename is already attached,
         skip the re-upload. Clicking "Use in chat" twice on the same
         image was stacking two identical pills. */
      if (attachedFiles.some((af) => af.name === filenameFromUrl)) return;
      /* Already in-flight for this id — second click is a no-op so we
         don't kick off a parallel fetch/upload pair. */
      if (useInChatBusyIds.has(file.id)) return;

      /* FAST PATH: WP Media items (`wp:<id>`) and workspace files
         (`ws:<path>`) are ALREADY hosted at a public URL. Re-running
         fetch → blob → fileApi.upload here wrote a duplicate copy back
         to the WP Media Library every time — the user saw the same
         video / image / audio / doc appear twice in /wp-admin/upload.php
         after each "Use in chat" click. Instead, push a synthetic
         UploadedFile pointing at the existing URL so the chat pill
         renders without a second upload. The `path` field tells the
         backend to reference the existing asset rather than treat it as
         a new upload payload.
         The slow fetch+upload path is reserved for chat-generated
         (`gen:`) assets that don't yet have a hosted URL. */
      const isAlreadyHosted = file.id.startsWith('wp:') || file.id.startsWith('ws:');
      if (isAlreadyHosted) {
        const mime = guessMimeFromName(filenameFromUrl);
        const isImage = (mime || '').startsWith('image/');
        // WP Media items carry their attachment ID in the id (`wp:<id>`) — pass
        // it (and the media URL) through so the agent can place THIS attachment
        // on a page ("use this as the header") by ID rather than re-uploading.
        const wpId = file.id.startsWith('wp:') ? Number(file.id.slice(3)) : undefined;
        attachExistingFile({
          id: file.id,
          name: filenameFromUrl,
          type: mime,
          size: 0,
          path: file.thumbUrl,
          previewUrl: isImage ? file.thumbUrl : undefined,
          ...(wpId && Number.isFinite(wpId) ? { wpMediaId: wpId, wpUrl: file.thumbUrl } : {}),
        });
        return;
      }

      setUseInChatBusyIds((prev) => {
        const next = new Set(prev);
        next.add(file.id);
        return next;
      });
      try {
        const res = await fetch(file.thumbUrl, { credentials: 'same-origin' });
        if (!res.ok) return;
        const blob = await res.blob();
        const mime = blob.type || guessMimeFromName(filenameFromUrl);
        const fileObj = new File([blob], filenameFromUrl, { type: mime });
        await addAttachedFiles([fileObj]);
      } catch {
        /* swallow — chat pill simply doesn't appear if the fetch fails */
      } finally {
        setUseInChatBusyIds((prev) => {
          if (!prev.has(file.id)) return prev;
          const next = new Set(prev);
          next.delete(file.id);
          return next;
        });
      }
      return;
    }
  };

  /* A single row's Delete (the kebab menu) is one misclick away from "Use in
     chat" and permanently removes a file with no undo (WP media is deleted
     with force=true — see useSiteMedia.ts — so there is no trash to recover
     it from). Gate it behind a confirmation; `performFileAction` above still
     does the real work once confirmed. Folder/font-family delete and the
     multi-select bulk Delete button are their own explicit "delete N files"
     click and are confirmed there instead (see pendingBulkDelete below). */
  const [pendingDelete, setPendingDelete] = React.useState<FileItem | null>(null);
  const handleAction = (action: 'download' | 'use-in-chat' | 'delete', file: FileItem) => {
    if (action === 'delete') {
      if (!canDeleteFiles) return;
      setPendingDelete(file);
      return;
    }
    void performFileAction(action, file);
  };

  /* The multi-select Delete button's own confirmation: the actual batch
     delete, extracted so the button's onClick only has to capture the
     selection and the dialog's onConfirm runs this. */
  const [pendingBulkDelete, setPendingBulkDelete] = React.useState<FileItem[] | null>(null);
  const performBulkDelete = async (toDelete: FileItem[]) => {
    if (toDelete.some((f) => f.id === playingAudioId)) {
      audioElRef.current?.pause();
      setPlayingAudioId(null);
    }
    /* Every selected file collapses into AT MOST TWO network calls total,
       regardless of how many are selected:
         - every wp: file, plus every gen: file already promoted into WP
           Media (wp_attachment_id) -> ONE /media/bulk-delete
           (removeSiteMediaMultiple).
         - every ws: file, plus every gen: file still living only in the
           workspace (asset.local_path) -> ONE /upload/workspace-files/bulk-delete.
       Previously ws:/gen: files each fired their own DELETE request (plus a
       full workspace-tree refetch per file) — at 100+ selected files that's
       100+ concurrent requests, which blew past the tunnel's per-IP rate
       limit and surfaced as 429s. hideId() is still called per-file (pure
       local state, no network) so every row disappears immediately
       regardless of which batch it lands in. */
    const wpIds: number[] = [];
    const workspacePaths: string[] = [];
    const fontIds: number[] = [];
    for (const f of toDelete) {
      if (f.id.startsWith('font:')) {
        hideId(f.id);
        const id = Number(f.id.slice(5));
        if (Number.isFinite(id)) fontIds.push(id);
      } else if (f.id.startsWith('wp:')) {
        const id = Number(f.id.slice(3));
        if (Number.isFinite(id)) wpIds.push(id);
        // Also sweep any old-logic workspace copy hidden behind this WP row
        // (same basename) — see workspacePaths above.
        if (f.workspacePaths?.length) workspacePaths.push(...f.workspacePaths);
      } else if (f.id.startsWith('ws:')) {
        hideId(f.id);
        workspacePaths.push(f.id.slice(3));
      } else if (f.id.startsWith('gen:')) {
        hideId(f.id);
        const asset = mediaGallery?.assets?.find((a) => a.id === f.id.slice(4));
        // Delete BOTH the WP attachment and the workspace copy (independent
        // ifs) — a mirrored asset has both.
        if (asset?.wp_attachment_id) wpIds.push(asset.wp_attachment_id);
        if (asset?.local_path) workspacePaths.push(asset.local_path);
      } else {
        hideId(f.id);
      }
    }
    await Promise.all([
      wpIds.length > 0 ? removeSiteMediaMultiple(wpIds) : Promise.resolve(),
      workspacePaths.length > 0 ? workspaceApi.bulkDeleteFiles(workspacePaths).catch(() => {}) : Promise.resolve(),
      // Fonts have no bulk endpoint — delete individually (typically few).
      ...fontIds.map((id) => removeSiteFont(id).catch(() => false)),
    ]);
    if (workspacePaths.length > 0) await refreshWorkspaceFiles();
    exitSelectMode();
  };

  // Downloading a font family folder — no zip endpoint on the backend, so
  // this just fires the same per-file download as a single row for every
  // variant in the group. Sequential with a small stagger: firing N
  // simultaneous `a.click()` downloads makes some browsers silently drop
  // all but the first (treated like a popup burst).
  const handleDownloadFolder = async (files: FileItem[]) => {
    for (const f of files) {
      await handleAction('download', f);
      await new Promise((resolve) => setTimeout(resolve, 200));
    }
  };

  // Shared between the flat list and the fonts folder groups (kanban #859
  // follow-up) so a font row inside an expanded folder behaves identically
  // to any other file row — same hover preview, kebab menu, actions.
  // `indented` nudges font-variant rows in from the folder header above them.
  const renderFileRow = (file: FileItem, isFirst: boolean, indented = false) => (
    <FileRow
      key={file.id}
      file={file}
      isFirst={isFirst}
      isHovered={file.id === hoveredFileId}
      indented={indented}
      onPreviewOpen={openPreview}
      onAction={handleAction}
      isAudioPlaying={file.id === playingAudioId}
      isUseInChatBusy={useInChatBusyIds.has(file.id)}
      onAudioToggle={handleAudioToggle}
      selectMode={selectMode}
      isSelected={selectedIds.has(file.id)}
      onToggleSelect={selectFile}
      onOpenFile={(f) => {
        /* Open the doc in its OWN tab via the dedicated doc tabs system —
           independent from artifactPreview which the Code tab uses, so
           opening a doc never replaces or otherwise disturbs an open code
           artifact. Opens ONLY the clicked file; re-opening an already-open
           file just re-selects its existing tab (a prior follow-up also
           auto-opened every sibling doc as its own tab, which read as
           "clicking one file opens all of them" — reverted). */
        const toPath = (item: FileItem) => (item.id.startsWith('ws:') ? item.id.slice(3) : (item.thumbUrl || item.id));
        openDocFile(toPath(f), f.name);
      }}
    />
  );

  return (
    <>
    {/* ph-no-capture: the customer's uploaded files (names, thumbnails, hover
        previews) stay out of PostHog session replay. */}
    <div
      className="ph-no-capture"
      style={{
        fontFamily: FONT_GEIST,
        display: 'flex',
        flexDirection: 'column',
        height: '100%',
        minHeight: 0,
        backgroundColor: COLOR.panelBg,
      }}
    >
      {/* ── Search bar — Figma 5377:27358 ──
          Pinned at top, full-bleed inside 12px L/R panel padding.
          32px tall, B6-DM bg, search-md icon (14×14) at left,
          "Search files" placeholder (Geist Medium 13/16 #797979).
          A 1px B6-DM horizontal divider runs underneath the search
          padding (Figma Line 26 at y=100, full panel width) so the
          search bar visually separates from the two-pane body. */}
      <div
        style={{
          flexShrink: 0,
          /* Figma 5377:27358 — 9px top, 12px L/R, 9px bottom puts the
             search bar at panel-y=9 and lands the divider (Line 26) at
             y=50 (9 + 32 + 9 = 50). */
          padding: '9px 12px 9px',
          backgroundColor: COLOR.panelBg,
          borderBottom: `1px solid ${COLOR.thumbStroke}`,
          position: 'relative',
          zIndex: 2,
        }}
      >
        {selectMode ? (
          /* Bulk-select bar — replaces the search row while active so
             "N selected" + Delete/Cancel get the same space the search box
             normally uses, instead of squeezing in as extra chrome. */
          <div style={{ display: 'flex', alignItems: 'center', gap: 8, height: 32 }}>
            <button
              type="button"
              data-styled
              onClick={exitSelectMode}
              className="ewb-skills-category-row"
              style={{
                height: 32,
                padding: '0 10px',
                backgroundColor: COLOR.searchBg,
                borderRadius: 6,
                border: 'none',
                fontFamily: FONT_GEIST,
                fontWeight: 500,
                fontSize: 13,
                cursor: 'pointer',
              }}
            >
              {tr('common.cancel')}
            </button>
            <button
              type="button"
              data-styled
              onClick={toggleSelectAll}
              className="ewb-skills-category-row"
              style={{
                height: 32,
                padding: '0 10px',
                backgroundColor: COLOR.searchBg,
                borderRadius: 6,
                border: 'none',
                fontFamily: FONT_GEIST,
                fontWeight: 500,
                fontSize: 13,
                cursor: 'pointer',
              }}
            >
              {allFilteredSelected ? tr('media.select.deselectAll') : tr('media.select.selectAll')}
            </button>
            <span style={{ flex: 1, minWidth: 0, color: COLOR.textDim, fontFamily: FONT_GEIST, fontWeight: 500, fontSize: 13 }}>
              {tr('media.select.count', { n: selectedIds.size })}
            </span>
            <button
              type="button"
              data-styled
              disabled={selectedIds.size === 0 || !canDeleteFiles}
              onClick={() => {
                const toDelete = filtered.filter((f) => selectedIds.has(f.id));
                if (toDelete.length > 0) setPendingBulkDelete(toDelete);
              }}
              className="ewb-menu-row--danger"
              style={{
                display: 'flex',
                alignItems: 'center',
                gap: 6,
                height: 32,
                padding: '0 10px',
                backgroundColor: COLOR.searchBg,
                borderRadius: 6,
                border: 'none',
                fontFamily: FONT_GEIST,
                fontWeight: 500,
                fontSize: 13,
                cursor: selectedIds.size === 0 ? 'default' : 'pointer',
                opacity: selectedIds.size === 0 ? 0.5 : 1,
              }}
            >
              <IconTrash />
              {tr('common.delete')}
            </button>
          </div>
        ) : (
          <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
            <div
              style={{
                display: 'flex',
                alignItems: 'center',
                gap: 6,
                height: 32,
                padding: '0 9px',
                backgroundColor: COLOR.searchBg,
                borderRadius: 6,
                color: COLOR.iconDim,
                flex: 1,
                minWidth: 0,
              }}
            >
              <IconSearch />
              <input
                type="text"
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                placeholder={tr('media.searchPlaceholder')}
                style={{
                  flex: 1,
                  background: 'transparent',
                  border: 'none',
                  outline: 'none',
                  color: COLOR.textBright,
                  fontFamily: FONT_GEIST,
                  fontWeight: 500,
                  fontSize: 13,
                  lineHeight: '16px',
                  padding: 0,
                }}
              />
            </div>
            {(activeCategory === 'images' || activeCategory === 'docs') && (
              <SourceFilterDropdown value={sourceFilter} onChange={setSourceFilter} />
            )}
          </div>
        )}
      </div>

      {/* ── Two-pane body ── */}
      <div
        style={{
          flex: 1,
          minHeight: 0,
          display: 'flex',
          /* 1px divider between the two panes — Figma node 5364:27187,
             stroke B6-DM (#222), 1px on the right edge of the left
             pane. Implemented as the LEFT pane's right border so the
             column widths stay clean (no extra divider element). */
        }}
      >
        {/* LEFT — category nav (~290px). Figma Line 33 places a 1px
            B6-DM divider AFTER the last category row (Documents) so the
            nav block reads as a closed unit; rendered as a bottom
            border on a sentinel after the last row. */}
        <nav
          style={{
            flexShrink: 0,
            width: 250,
            borderInlineEnd: `1px solid ${COLOR.thumbStroke}`,
            overflowY: 'auto',
            backgroundColor: COLOR.panelBg,
          }}
        >
          {visibleCategoryDefs.map((cat, i) => (
            <CategoryRow
              key={cat.key}
              cat={cat}
              active={cat.key === activeCategory}
              isFirst={i === 0}
              onClick={() => setActiveCategory(cat.key)}
              count={categoryCounts.get(cat.key)}
            />
          ))}
          <div
            aria-hidden
            style={{ height: 1, backgroundColor: COLOR.thumbStroke }}
          />
        </nav>

        {/* RIGHT — file list. Figma 5377:27364 fills this pane with
            B3.5-DM (var(--surface-canvas)) — slightly lighter than the left nav so
            the active nav row's var(--surface-canvas) highlight visually bleeds into
            the file list, signaling "this category's files are over
            here". */}
        <div
          ref={fileListScrollRef}
          className="scrollbar-none"
          onScroll={(e) => {
            setFileListScrolled(e.currentTarget.scrollTop > 0);
            updateFileListBottomFade(e.currentTarget);
          }}
          style={{
            flex: 1,
            minWidth: 0,
            overflowY: 'auto',
            backgroundColor: COLOR.panelBg,
            position: 'relative',
          }}
        >
          {/* Top scroll fade — same sticky-anchor + absolute-gradient
              pattern as SkillsCatalogPanel, shown only once scrolled so it
              never overlays the first row. */}
          {fileListScrolled && (
            <div aria-hidden style={{ position: 'sticky', top: 0, height: 0, zIndex: 2, pointerEvents: 'none' }}>
              <div
                style={{
                  position: 'absolute',
                  left: 0,
                  right: 0,
                  top: 0,
                  height: 24,
                  background: `linear-gradient(to bottom, ${COLOR.panelBg} 0%, rgba(25,25,25,0) 100%)`,
                  pointerEvents: 'none',
                }}
              />
            </div>
          )}
          {/* Code stands apart from the upload pipeline below: its rows are
              site source, not files in `allFiles`, so none of the folder
              grouping, select mode, delete or preview machinery applies.
              It renders its own list with the same row geometry. */}
          {activeCategory === 'code' ? (
            <SiteCodeList entries={codeEntries} loading={codeLoading} query={query} />
          ) : filtered.length === 0 ? (
            <FilesEmptyState category={activeCategory} hasQuery={!!query.trim()} />
          ) : fontGroups ? (
            fontGroups.map((group, gi) => {
              // A folder row always draws its own borderBottom now (see
              // FontFolderRow / ExtractedFolderRow), collapsed or expanded — so
              // whatever comes right after it must skip its own top border, or
              // the seam doubles up. Anything after a single-file row still uses
              // the normal top-border-per-row model (unaffected).
              const prevWasFolder = gi > 0 && fontGroups[gi - 1].isFolder;
              const isFirstRow = gi === 0 || prevWasFolder;
              if (!group.isFolder) {
                // Lone font (a family with a single variant, not from a zip).
                const f = group.files[0];
                return renderFileRow({ ...f, name: cleanFontFileName(f.name, null) }, isFirstRow);
              }
              if (group.kind === 'zip') {
                // Zip-extracted fonts render as a zip-named folder, identical to
                // the other tabs' ExtractedFolderRow. Nested file names drop the
                // upload suffix but keep their own name (a zip can mix families,
                // so there's no single family prefix to strip). The expand key is
                // namespaced with the active category (`fonts:<zipKey>`) so a zip
                // that also lands files in Images/Audio/etc. expands INDEPENDENTLY
                // per tab — opening the folder here must not open it in every
                // other tab the same zip appears in (they share the raw zipKey).
                const expandKey = `${activeCategory}:${group.zipKey}`;
                const expanded = expandedFileFolders.has(expandKey);
                return (
                  <React.Fragment key={group.key}>
                    <ExtractedFolderRow
                      folderName={group.label}
                      count={group.files.length}
                      expanded={expanded}
                      isFirst={isFirstRow}
                      onClick={() => toggleFileFolder(expandKey)}
                      onDownload={() => handleDownloadFolder(group.files)}
                      onDelete={() => setPendingBulkDelete(group.files)}
                    />
                    {expanded && group.files.map((f, fi) => renderFileRow(
                      { ...f, name: cleanFontFileName(f.name, null) },
                      fi === 0,
                      true,
                    ))}
                  </React.Fragment>
                );
              }
              // Family folder — the established Fonts-tab grouping.
              const expanded = expandedFontFamilies.has(group.family);
              const variants = Array.from(new Set(
                group.files.map((f) => getFontVariantLabel(f)).filter(Boolean),
              ));
              // Cap the summary to a few variants + "+N more" — the full
              // list (every weight × style) ran past the row width and
              // just got ellipsis-truncated mid-word anyway.
              const MAX_VARIANTS_SHOWN = 3;
              const variantSummary = variants.length > MAX_VARIANTS_SHOWN
                ? translate('media.fonts.variantsMore', { list: variants.slice(0, MAX_VARIANTS_SHOWN).join(', '), n: variants.length - MAX_VARIANTS_SHOWN })
                : variants.join(', ');
              return (
                <React.Fragment key={group.key}>
                  <FontFolderRow
                    family={group.family}
                    count={group.files.length}
                    variantSummary={variantSummary}
                    expanded={expanded}
                    isFirst={isFirstRow}
                    onClick={() => toggleFontFamily(group.family)}
                    onDownload={() => handleDownloadFolder(group.files)}
                    onDelete={() => setPendingBulkDelete(group.files)}
                  />
                  {expanded && group.files.map((f, fi) => renderFileRow(
                    { ...f, name: cleanFontFileName(f.name, group.family) },
                    // First nested row skips its own top border — the
                    // folder header's borderBottom above already draws
                    // that seam; doing both would double the line.
                    fi === 0,
                    true,
                  ))}
                </React.Fragment>
              );
            })
          ) : folderGroups ? (
            folderGroups.map((group, gi) => {
              // Same seam-doubling guard as the font-family folder render
              // above — a folder row always draws its own borderBottom.
              const prevWasFolder = gi > 0 && folderGroups[gi - 1].isFolder;
              const isFirstRow = gi === 0 || prevWasFolder;
              if (!group.isFolder) {
                return renderFileRow(group.files[0], isFirstRow);
              }
              // Namespace the expand key with the active category so the same
              // zip folder shown in more than one tab (e.g. a zip carrying both
              // images and audio appears in the Images tab AND the Audio tab)
              // opens/closes independently per tab instead of the raw zipKey
              // being toggled everywhere at once.
              const expandKey = `${activeCategory}:${group.key}`;
              const expanded = expandedFileFolders.has(expandKey);
              const folderName = cleanExtractedFolderName(group.key);
              return (
                <React.Fragment key={group.key}>
                  <ExtractedFolderRow
                    folderName={folderName}
                    count={group.files.length}
                    expanded={expanded}
                    isFirst={isFirstRow}
                    onClick={() => toggleFileFolder(expandKey)}
                    onDownload={() => handleDownloadFolder(group.files)}
                    onDelete={() => setPendingBulkDelete(group.files)}
                  />
                  {expanded && group.files.map((f, fi) => renderFileRow(f, fi === 0, true))}
                </React.Fragment>
              );
            })
          ) : (
            filtered.map((f, i) => renderFileRow(f, i === 0))
          )}

          {/* Bottom scroll fade — shown ONLY when there's more content
              below the current view (kanban #910 follow-up: a short list
              that already fits the pane, e.g. 3 font families, was
              permanently dimming its own last row with nothing left to
              scroll to). A sticky 0-height anchor pins it to the pane's
              visible bottom edge as the list scrolls, with the gradient
              overlaying upward over the last row(s). */}
          {fileListHasMoreBelow && (
            <div aria-hidden style={{ position: 'sticky', bottom: 0, height: 0, zIndex: 2, pointerEvents: 'none' }}>
              <div
                style={{
                  position: 'absolute',
                  left: 0,
                  right: 0,
                  bottom: 0,
                  height: 56,
                  background: `linear-gradient(to top, ${COLOR.panelBg} 0%, rgba(25,25,25,0) 100%)`,
                  pointerEvents: 'none',
                }}
              />
            </div>
          )}
        </div>
      </div>
    </div>

    {/* One file's Delete, from the kebab menu — see handleAction above. */}
    {pendingDelete && (
      <ConfirmDialog
        title={tr('media.delete.oneTitle')}
        message={<DeleteFileMessage name={pendingDelete.name} />}
        confirmLabel={tr('common.delete')}
        variant="danger"
        onCancel={() => setPendingDelete(null)}
        onConfirm={() => {
          const file = pendingDelete;
          setPendingDelete(null);
          void performFileAction('delete', file);
        }}
      />
    )}
    {/* Multi-select's Delete button — see performBulkDelete above. */}
    {pendingBulkDelete && (
      <ConfirmDialog
        title={tr('media.delete.bulkTitle', { count: pendingBulkDelete.length })}
        message={tr('media.delete.bulkMessage', { count: pendingBulkDelete.length })}
        confirmLabel={tr('common.delete')}
        variant="danger"
        onCancel={() => setPendingBulkDelete(null)}
        onConfirm={() => {
          const files = pendingBulkDelete;
          setPendingBulkDelete(null);
          void performBulkDelete(files);
        }}
      />
    )}
    </>
  );
}

/* Kanban #859 follow-up — one row per font family in the Fonts category,
   collapsed by default. Same 78px row height / divider language as FileRow
   so the list reads as one consistent list, folders included. */
function FontFolderRow({
  family,
  count,
  variantSummary,
  expanded,
  isFirst,
  onClick,
  onDownload,
  onDelete,
}: {
  family: string;
  count: number;
  variantSummary: string;
  expanded: boolean;
  isFirst: boolean;
  onClick: () => void;
  onDownload: () => void;
  onDelete: () => void;
}) {
  const { t } = useT();
  const [hover, setHover] = React.useState(false);
  const [menuOpen, setMenuOpen] = React.useState(false);
  return (
    <div
      role="button"
      tabIndex={0}
      onClick={onClick}
      onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); onClick(); } }}
      onMouseEnter={() => setHover(true)}
      onMouseLeave={() => setHover(false)}
      style={{
        position: 'relative',
        borderTop: isFirst ? 'none' : `1px solid ${COLOR.divider}`,
        // Always draws its own bottom border — collapsed, this is the only
        // separator between the folder and whatever comes after it (the
        // caller marks that next row/folder `isFirst` so it doesn't ALSO
        // draw a top border and double the line). Expanded, this is the
        // seam between the folder header and its first nested variant row
        // — brighter than the regular COLOR.divider row separator
        // (menuStroke, not divider) so it reads as a section break rather
        // than just another row boundary; the first nested row's own top
        // border is suppressed to avoid doubling up right on top of this.
        borderBottom: `1px solid ${expanded ? COLOR.menuStroke : COLOR.divider}`,
        padding: '0 20px',
        height: 78,
        boxSizing: 'border-box',
        backgroundColor: hover ? COLOR.rowBg : 'transparent',
        cursor: 'pointer',
      }}
    >
      <div className="flex gap-4 items-center" style={{ height: '100%' }}>
        <div
          className="shrink-0 flex items-center justify-center"
          style={{ width: 38, height: 38, borderRadius: 8, backgroundColor: COLOR.thumbBg, border: `1px solid ${COLOR.thumbStroke}`, color: COLOR.iconDim }}
        >
          <IconFolder size={18} />
        </div>
        <div className="flex flex-col gap-[1px] min-w-0">
          <span style={{ fontFamily: FONT_GEIST, fontWeight: 500, fontSize: 16, lineHeight: '22px', color: COLOR.textBright }}>
            {family}
          </span>
          <span style={{ fontFamily: FONT_GEIST, fontWeight: 400, fontSize: 14, lineHeight: '20px', color: COLOR.textDim, whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' }}>
            {t('media.fonts.count', { count })}{variantSummary ? ` · ${variantSummary}` : ''}
          </span>
        </div>
        {/* Same kebab → dropdown pattern as a regular file row's "File
            actions" menu (IconDots + KebabMenu above) — Download/Delete
            for the whole family instead of a single file. */}
        <div className="ms-auto shrink-0" style={{ position: 'relative' }}>
          <button
            type="button"
            aria-label={t('media.folder.actions', { name: family })}
            aria-haspopup="menu"
            aria-expanded={menuOpen}
            onClick={(e) => { e.stopPropagation(); setMenuOpen((v) => !v); }}
            style={{
              width: 28, height: 28, borderRadius: 8, background: 'transparent', border: 'none', cursor: 'pointer',
              display: 'flex', alignItems: 'center', justifyContent: 'center', color: COLOR.textDim,
            }}
          >
            <IconDots />
          </button>
          {menuOpen && (
            <FontFolderKebabMenu
              onClose={() => setMenuOpen(false)}
              onDownload={() => { setMenuOpen(false); onDownload(); }}
              onDelete={() => { setMenuOpen(false); onDelete(); }}
            />
          )}
        </div>
        <div className="shrink-0" style={{ color: COLOR.iconDim }}>
          {/* Closed folder points down (expand-downward affordance); open
              folder points up (collapse affordance) — standard accordion
              convention, and what the collapsed state should default to. */}
          <IconChevronRight style={{ transform: expanded ? 'rotate(-90deg)' : 'rotate(90deg)', transition: 'transform 0.15s ease' }} />
        </div>
      </div>
    </div>
  );
}

/* Zip-extraction folder row (Images/Videos/Audio/Docs) — same 78px-row /
   kebab-menu / collapse pattern as FontFolderRow above, just keyed by the
   shared "-extracted" folder name instead of a guessed font family, and
   with a plain "N files" subtitle instead of a variant summary. Reuses
   FontFolderKebabMenu (Download/Delete) since that menu's content isn't
   font-specific. */
function ExtractedFolderRow({
  folderName,
  count,
  expanded,
  isFirst,
  onClick,
  onDownload,
  onDelete,
}: {
  folderName: string;
  count: number;
  expanded: boolean;
  isFirst: boolean;
  onClick: () => void;
  onDownload: () => void;
  onDelete: () => void;
}) {
  const { t } = useT();
  const [hover, setHover] = React.useState(false);
  const [menuOpen, setMenuOpen] = React.useState(false);
  return (
    <div
      role="button"
      tabIndex={0}
      onClick={onClick}
      onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); onClick(); } }}
      onMouseEnter={() => setHover(true)}
      onMouseLeave={() => setHover(false)}
      style={{
        position: 'relative',
        borderTop: isFirst ? 'none' : `1px solid ${COLOR.divider}`,
        borderBottom: `1px solid ${expanded ? COLOR.menuStroke : COLOR.divider}`,
        padding: '0 20px',
        height: 78,
        boxSizing: 'border-box',
        backgroundColor: hover ? COLOR.rowBg : 'transparent',
        cursor: 'pointer',
      }}
    >
      <div className="flex gap-4 items-center" style={{ height: '100%' }}>
        <div
          className="shrink-0 flex items-center justify-center"
          style={{ width: 38, height: 38, borderRadius: 8, backgroundColor: COLOR.thumbBg, border: `1px solid ${COLOR.thumbStroke}`, color: COLOR.iconDim }}
        >
          <IconFolder size={18} />
        </div>
        <div className="flex flex-col gap-[1px] min-w-0">
          <span style={{ fontFamily: FONT_GEIST, fontWeight: 500, fontSize: 16, lineHeight: '22px', color: COLOR.textBright, whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' }}>
            {folderName}
          </span>
          <span style={{ fontFamily: FONT_GEIST, fontWeight: 400, fontSize: 14, lineHeight: '20px', color: COLOR.textDim }}>
            {t('media.folder.fileCount', { count })}
          </span>
        </div>
        <div className="ms-auto shrink-0" style={{ position: 'relative' }}>
          <button
            type="button"
            aria-label={t('media.folder.actions', { name: folderName })}
            aria-haspopup="menu"
            aria-expanded={menuOpen}
            onClick={(e) => { e.stopPropagation(); setMenuOpen((v) => !v); }}
            style={{
              width: 28, height: 28, borderRadius: 8, background: 'transparent', border: 'none', cursor: 'pointer',
              display: 'flex', alignItems: 'center', justifyContent: 'center', color: COLOR.textDim,
            }}
          >
            <IconDots />
          </button>
          {menuOpen && (
            <FontFolderKebabMenu
              onClose={() => setMenuOpen(false)}
              onDownload={() => { setMenuOpen(false); onDownload(); }}
              onDelete={() => { setMenuOpen(false); onDelete(); }}
            />
          )}
        </div>
        <div className="shrink-0" style={{ color: COLOR.iconDim }}>
          <IconChevronRight style={{ transform: expanded ? 'rotate(-90deg)' : 'rotate(90deg)', transition: 'transform 0.15s ease' }} />
        </div>
      </div>
    </div>
  );
}

function FilesEmptyState({ category, hasQuery }: { category: Category; hasQuery: boolean }) {
  const { t } = useT();
  const kind =
    category === 'images' ? 'images' :
      category === 'videos' ? 'videos' :
        category === 'audio' ? 'audio' :
          category === 'fonts' ? 'fonts' :
            'docs';
  const message = hasQuery
    ? t(`media.empty.noMatch.${kind}`)
    : t(`media.empty.none.${kind}`);
  return (
    <div
      style={{
        display: 'flex',
        flexDirection: 'column',
        alignItems: 'center',
        justifyContent: 'center',
        gap: 8,
        height: '100%',
        minHeight: 200,
        padding: '40px 24px',
        textAlign: 'center',
        color: COLOR.textDim,
        fontFamily: FONT_GEIST,
        fontWeight: 500,
        fontSize: 13,
        lineHeight: '16px',
      }}
    >
      <span style={{ color: COLOR.iconDim }}>
        {category === 'images' && <IconImage />}
        {category === 'videos' && <IconPlaySquare />}
        {category === 'audio' && <IconMusicNote />}
        {category === 'fonts' && <IconFontType />}
        {category === 'docs' && <IconFolder />}
      </span>
      <span>{message}</span>
    </div>
  );
}
