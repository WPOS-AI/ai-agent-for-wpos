/**
 * Reads a .zip's file list in the browser, before it is uploaded, so the
 * composer can show which files will be added and which will be skipped.
 *
 * Only the central directory is read (the zip's table of contents at the end
 * of the file); nothing is decompressed. The rules below mirror the backend's
 * secure extraction (backend utils/secureZip/policy.js + validate.js).
 * The backend stays the authority: it re-checks everything, and can still
 * skip a file this preview marked as kept (e.g. an image whose bytes are not
 * really an image).
 */

const MiB = 1024 * 1024;

export const ZIP_LIMITS = {
  maxEntries: 2000,
  maxTotalBytes: 500 * MiB,
  maxFileBytes: 100 * MiB,
  maxRatio: 100,
  ratioExemptBelowBytes: 1 * MiB,
  maxPathLength: 512,
  maxSegmentLength: 255,
  maxDepth: 32,
};

const KEPT = new Set([
  // images
  'jpg', 'jpeg', 'jfif', 'png', 'gif', 'webp', 'svg', 'bmp', 'tif', 'tiff', 'avif', 'heic',
  // video
  'mp4', 'webm', 'mov', 'avi', 'mkv', 'm4v', 'ogv',
  // audio
  'mp3', 'wav', 'ogg', 'm4a', 'flac', 'aac', 'wma',
  // fonts
  'woff', 'woff2', 'ttf', 'otf', 'eot',
  // documents
  'pdf', 'doc', 'docx', 'txt', 'rtf', 'odt', 'xls', 'xlsx', 'csv', 'ppt', 'pptx', 'md',
]);

const DENIED = new Set([
  'exe', 'dll', 'so', 'dylib', 'bin', 'msi', 'com', 'scr', 'app', 'apk', 'deb', 'rpm',
  'bat', 'cmd', 'ps1', 'psm1', 'vbs', 'vbe', 'wsf', 'hta', 'lnk', 'url', 'reg',
  'sh', 'bash', 'zsh', 'csh', 'ksh', 'fish', 'command',
  'py', 'pyc', 'pl', 'pm', 'rb', 'cgi', 'fcgi', 'jar', 'war', 'class',
  'phtml', 'phar', 'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'pht', 'phps', 'inc', 'shtml',
  'asp', 'aspx', 'jsp', 'jspx', 'htaccess', 'htpasswd', 'ini', 'cfg', 'conf',
]);

const NESTED = new Set(['zip', 'rar', '7z', 'tar', 'gz', 'tgz', 'bz2', 'xz', 'zst', 'cab', 'iso', 'dmg']);

const JUNK = new Set(['__MACOSX', '.DS_Store', 'Thumbs.db', 'desktop.ini']);

/** Short, user-facing list of what a zip may contain. */
export const ZIP_ACCEPTED_SUMMARY = 'Images, videos, audio, fonts and documents (PDF, Word, Excel, PowerPoint, TXT, MD, CSV)';

export type ZipSkipReason = 'denied_type' | 'nested_archive' | 'not_allowed';

/** Why the whole archive would be refused (nothing extracted). Same codes as the backend. */
export type ZipRefusal =
  | 'unsafe_path' | 'link_entry' | 'encrypted' | 'too_many_entries'
  | 'file_too_large' | 'ratio_too_high' | 'archive_too_large' | 'duplicate_entry' | 'path_collision';

export interface ZipPreviewEntry {
  name: string;
  size: number;
  keep: boolean;
  reason?: ZipSkipReason;
}

export interface ZipPreview {
  /** Files only (folders and OS clutter like __MACOSX are left out). */
  entries: ZipPreviewEntry[];
  /** Set when the backend would refuse the whole archive. */
  refusal?: ZipRefusal;
  /** Set when the file list could not be read in the browser; the backend still checks it. */
  unreadable?: boolean;
}

function extensionOf(base: string): string {
  const dot = base.lastIndexOf('.');
  return dot > 0 ? base.slice(dot + 1).toLowerCase() : '';
}

/** Keep or skip one file entry, by name (mirrors policy.classifyByName, media profile). */
export function classifyZipEntry(name: string): { keep: true } | { keep: false; reason: ZipSkipReason | 'junk' } {
  const segments = name.split('/');
  if (segments.some((s) => JUNK.has(s) || s.startsWith('._'))) return { keep: false, reason: 'junk' };
  const base = segments[segments.length - 1];
  const parts = base.toLowerCase().split('.').slice(1);
  if (base.startsWith('.') && parts.length <= 1) return { keep: false, reason: 'denied_type' };
  if (parts.some((p) => DENIED.has(p))) return { keep: false, reason: 'denied_type' };
  const ext = extensionOf(base);
  if (NESTED.has(ext)) return { keep: false, reason: 'nested_archive' };
  if (!ext || !KEPT.has(ext)) return { keep: false, reason: 'not_allowed' };
  return { keep: true };
}

// eslint-disable-next-line no-control-regex
const CONTROL_CHARS = /[\x00-\x1f\x7f]/;

/** True when an entry name could escape the extraction folder (mirrors validate.js). */
export function isUnsafeZipPath(raw: string): boolean {
  if (!raw || raw.length > ZIP_LIMITS.maxPathLength) return true;
  if (raw.includes('\\')) return true;
  if (raw.startsWith('/') || /^[a-zA-Z]:/.test(raw)) return true;
  const trimmed = raw.endsWith('/') ? raw.slice(0, -1) : raw;
  const segments = trimmed.split('/');
  if (segments.length > ZIP_LIMITS.maxDepth) return true;
  return segments.some((s) => s === '' || s === '.' || s === '..' || s.length > ZIP_LIMITS.maxSegmentLength || CONTROL_CHARS.test(s));
}

interface RawEntry {
  name: string;
  compressedSize: number;
  uncompressedSize: number;
  encrypted: boolean;
  isLink: boolean;
  isDir: boolean;
}

const EOCD_SIG = 0x06054b50;
const CD_SIG = 0x02014b50;
const ZIP64_LOCATOR_SIG = 0x07064b50;
const ZIP64_EOCD_SIG = 0x06064b50;
const U32_MAX = 0xffffffff;

const u64 = (v: DataView, o: number) => v.getUint32(o, true) + v.getUint32(o + 4, true) * 2 ** 32;

async function readRange(file: Blob, start: number, end: number): Promise<DataView> {
  return new DataView(await file.slice(start, end).arrayBuffer());
}

/** Parse the central directory. Throws when the file is not a readable zip. */
export async function readZipEntries(file: Blob): Promise<RawEntry[]> {
  // The end-of-central-directory record sits in the last 22 bytes plus an
  // optional comment of up to 64 KB.
  const tailStart = Math.max(0, file.size - (22 + 0xffff));
  const tail = await readRange(file, tailStart, file.size);
  let eocd = -1;
  for (let i = tail.byteLength - 22; i >= 0; i--) {
    if (tail.getUint32(i, true) === EOCD_SIG) { eocd = i; break; }
  }
  if (eocd < 0) throw new Error('no end of central directory');

  let count = tail.getUint16(eocd + 10, true);
  let cdSize = tail.getUint32(eocd + 12, true);
  let cdOffset = tail.getUint32(eocd + 16, true);

  if (count === 0xffff || cdSize === U32_MAX || cdOffset === U32_MAX) {
    const loc = eocd - 20;
    if (loc < 0 || tail.getUint32(loc, true) !== ZIP64_LOCATOR_SIG) throw new Error('zip64 locator missing');
    const z64Offset = u64(tail, loc + 8);
    const z64 = await readRange(file, z64Offset, z64Offset + 56);
    if (z64.getUint32(0, true) !== ZIP64_EOCD_SIG) throw new Error('zip64 record missing');
    count = u64(z64, 32);
    cdSize = u64(z64, 40);
    cdOffset = u64(z64, 48);
  }
  if (cdOffset + cdSize > file.size) throw new Error('central directory out of range');
  // Way past the entry cap: no need to read a huge directory to refuse it.
  if (count > ZIP_LIMITS.maxEntries * 4) {
    return Array.from({ length: count }, () => ({ name: 'x', compressedSize: 0, uncompressedSize: 0, encrypted: false, isLink: false, isDir: false }));
  }

  const cd = await readRange(file, cdOffset, cdOffset + cdSize);
  const utf8 = new TextDecoder('utf-8');
  const entries: RawEntry[] = [];
  let p = 0;
  while (p + 46 <= cd.byteLength && cd.getUint32(p, true) === CD_SIG) {
    const madeBy = cd.getUint16(p + 4, true) >> 8;
    const flags = cd.getUint16(p + 8, true);
    let compressedSize = cd.getUint32(p + 20, true);
    let uncompressedSize = cd.getUint32(p + 24, true);
    const nameLen = cd.getUint16(p + 28, true);
    const extraLen = cd.getUint16(p + 30, true);
    const commentLen = cd.getUint16(p + 32, true);
    const attrs = cd.getUint32(p + 38, true);
    const name = utf8.decode(new Uint8Array(cd.buffer, cd.byteOffset + p + 46, nameLen));

    // Zip64 sizes live in the 0x0001 extra field, in this order.
    let e = p + 46 + nameLen;
    const extraEnd = e + extraLen;
    while (e + 4 <= extraEnd) {
      const id = cd.getUint16(e, true);
      const len = cd.getUint16(e + 2, true);
      if (id === 0x0001) {
        let q = e + 4;
        if (uncompressedSize === U32_MAX && q + 8 <= e + 4 + len) { uncompressedSize = u64(cd, q); q += 8; }
        if (compressedSize === U32_MAX && q + 8 <= e + 4 + len) { compressedSize = u64(cd, q); }
      }
      e += 4 + len;
    }

    const mode = attrs >>> 16;
    entries.push({
      name,
      compressedSize,
      uncompressedSize,
      encrypted: (flags & 1) === 1,
      // Unix-made entries carry their file type in the high attribute bits.
      isLink: madeBy === 3 && (mode & 0xf000) === 0xa000,
      isDir: name.endsWith('/'),
    });
    p += 46 + nameLen + extraLen + commentLen;
  }
  return entries;
}

function ratioTooHigh(uncompressed: number, compressed: number): boolean {
  if (uncompressed < ZIP_LIMITS.ratioExemptBelowBytes) return false;
  if (compressed === 0) return true;
  return uncompressed / compressed > ZIP_LIMITS.maxRatio;
}

/** Turn raw entries into what the user sees: kept and skipped files, or a refusal. */
export function buildZipPreview(raw: RawEntry[]): ZipPreview {
  const fileCount = raw.filter((r) => !r.isDir).length;
  if (fileCount > ZIP_LIMITS.maxEntries) return { entries: [], refusal: 'too_many_entries' };

  const entries: ZipPreviewEntry[] = [];
  const seen = new Set<string>();
  const seenFolded = new Set<string>();
  let total = 0;
  let compressedTotal = 0;
  let refusal: ZipRefusal | undefined;

  for (const r of raw) {
    if (!refusal) {
      if (isUnsafeZipPath(r.name)) refusal = 'unsafe_path';
      else if (r.isLink) refusal = 'link_entry';
      else if (r.encrypted) refusal = 'encrypted';
      else if (seen.has(r.name)) refusal = 'duplicate_entry';
      else if (seenFolded.has(r.name.replace(/\/$/, '').normalize('NFC').toLowerCase())) refusal = 'path_collision';
    }
    seen.add(r.name);
    seenFolded.add(r.name.replace(/\/$/, '').normalize('NFC').toLowerCase());
    if (r.isDir) continue;

    const verdict = classifyZipEntry(r.name);
    if (!verdict.keep && verdict.reason === 'junk') continue;
    if (verdict.keep && !refusal) {
      if (r.uncompressedSize > ZIP_LIMITS.maxFileBytes) refusal = 'file_too_large';
      else if (ratioTooHigh(r.uncompressedSize, r.compressedSize)) refusal = 'ratio_too_high';
    }
    if (verdict.keep) {
      total += r.uncompressedSize;
      compressedTotal += r.compressedSize;
    }
    entries.push(verdict.keep
      ? { name: r.name, size: r.uncompressedSize, keep: true }
      : { name: r.name, size: r.uncompressedSize, keep: false, reason: verdict.reason as ZipSkipReason });
  }
  if (!refusal && total > ZIP_LIMITS.maxTotalBytes) refusal = 'archive_too_large';
  if (!refusal && ratioTooHigh(total, compressedTotal)) refusal = 'ratio_too_high';
  return refusal ? { entries, refusal } : { entries };
}

/** Read and classify a zip. Never throws: an unreadable list is reported, not fatal. */
export async function inspectZip(file: Blob): Promise<ZipPreview> {
  try {
    return buildZipPreview(await readZipEntries(file));
  } catch {
    return { entries: [], unreadable: true };
  }
}

export function zipSkipReasonLabel(reason: ZipSkipReason | undefined): string {
  if (reason === 'denied_type') return 'Blocked for safety';
  if (reason === 'nested_archive') return 'Zip inside a zip';
  return 'File type not supported';
}

export function isZipUpload(f: { name: string; type?: string }): boolean {
  return /\.zip$/i.test(f.name) || f.type === 'application/zip' || f.type === 'application/x-zip-compressed';
}

export function formatZipEntrySize(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < MiB) return `${Math.round(bytes / 1024)} KB`;
  return `${(bytes / MiB).toFixed(1)} MB`;
}

const MIME_BY_EXT: Record<string, string> = {
  jpg: 'image/jpeg', jpeg: 'image/jpeg', jfif: 'image/jpeg', png: 'image/png', gif: 'image/gif',
  webp: 'image/webp', svg: 'image/svg+xml', bmp: 'image/bmp', tif: 'image/tiff', tiff: 'image/tiff',
  avif: 'image/avif', heic: 'image/heic',
  mp4: 'video/mp4', webm: 'video/webm', mov: 'video/quicktime', avi: 'video/x-msvideo',
  mkv: 'video/x-matroska', m4v: 'video/x-m4v', ogv: 'video/ogg',
  mp3: 'audio/mpeg', wav: 'audio/wav', ogg: 'audio/ogg', m4a: 'audio/mp4', flac: 'audio/flac',
  aac: 'audio/aac', wma: 'audio/x-ms-wma',
  woff: 'font/woff', woff2: 'font/woff2', ttf: 'font/ttf', otf: 'font/otf', eot: 'application/vnd.ms-fontobject',
  pdf: 'application/pdf', txt: 'text/plain', md: 'text/markdown', csv: 'text/csv', rtf: 'application/rtf',
  doc: 'application/msword', docx: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
  xls: 'application/vnd.ms-excel', xlsx: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
  ppt: 'application/vnd.ms-powerpoint', pptx: 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
  odt: 'application/vnd.oasis.opendocument.text',
};

/** MIME type for a file pulled out of a zip (the backend reports names, not types). */
export function zipEntryMime(name: string): string {
  return MIME_BY_EXT[extensionOf(name.split('/').pop() || '')] ?? 'application/octet-stream';
}
