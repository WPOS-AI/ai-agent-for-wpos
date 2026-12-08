import type { UploadedFile } from '../types/messages';
import type { UploadedFileResponse } from '../services/api';
import { zipEntryMime } from './zipPreview';

/** More than this many extracted files and the composer keeps the single zip chip. */
export const MAX_ZIP_CHIPS = 30;

/**
 * The composer chips for an uploaded .zip once it has been extracted: one per
 * file that came out of it (documents on the workspace disk, media in the WP
 * library), so each opens in the preview like a file attached on its own.
 *
 * Returns null to keep the zip chip itself: not a zip, refused, a restore of
 * an earlier upload, nothing extracted, or more files than a message holds.
 */
export function zipExtractedAttachments(f: UploadedFileResponse): UploadedFile[] | null {
  const ex = f.extracted;
  if (!ex || f.extractError || ex.restored || ex.truncated) return null;
  const docs = ex.files ?? [];
  const media = ex.wpMedia ?? [];
  const total = docs.length + media.length;
  if (total === 0 || total > MAX_ZIP_CHIPS) return null;
  return [
    ...docs.map((d, i): UploadedFile => ({
      id: `${f.id}:x${i}`,
      name: d.name,
      type: zipEntryMime(d.name),
      size: d.size,
      // A backend running on Windows reports `uploads\x\y`; the file server wants slashes.
      path: d.relativePath.replace(/\\/g, '/'),
    })),
    ...media.map((m, i): UploadedFile => ({
      id: `${f.id}:m${i}`,
      name: m.name,
      type: m.mimeType || zipEntryMime(m.name),
      size: m.size,
      wpMediaId: m.wpMediaId,
      wpUrl: m.wpUrl,
      // Hosted images preview straight from their media URL.
      ...((m.mimeType || zipEntryMime(m.name)).startsWith('image/') ? { previewUrl: m.wpUrl } : {}),
    })),
  ];
}
