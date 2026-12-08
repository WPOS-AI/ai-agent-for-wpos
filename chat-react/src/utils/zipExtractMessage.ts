/**
 * What to tell the user when the backend refuses to extract an uploaded .zip.
 *
 * The backend (utils/secureZip) answers each refusal with a reason code on the
 * file's `extractError`. These map the codes to one plain sentence; the
 * archive is never partly extracted, so every message means "nothing from it
 * was added".
 */

const UNSAFE = new Set(['unsafe_path', 'link_entry', 'special_file', 'duplicate_entry', 'path_collision', 'tampered_output', 'unsafe_staging', 'outside_workspace']);
const TOO_BIG = new Set(['archive_too_large', 'too_many_entries', 'file_too_large', 'ratio_too_high', 'size_mismatch']);
const INVALID = new Set(['invalid_archive', 'unsupported_compression', 'encrypted']);
const SLOW = new Set(['timeout', 'memory_limit']);
const BUSY = new Set(['rate_limited', 'extraction_in_progress']);

export function zipExtractErrorMessage(archive: string, code: string): string {
  const name = `"${archive}"`;
  if (UNSAFE.has(code)) return `${name} was not extracted: it contains unsafe paths or links.`;
  if (TOO_BIG.has(code)) return `${name} is too large to extract. The limit is 500 MB in total, 100 MB per file and 2,000 files.`;
  if (code === 'type_mismatch') return `${name} was not extracted: a file inside does not match its type.`;
  if (code === 'malware_detected') return `${name} was blocked by the malware scan.`;
  if (INVALID.has(code)) return `${name} is not a valid zip, or it is password-protected.`;
  if (SLOW.has(code)) return `${name} took too long to extract.`;
  if (BUSY.has(code)) return 'Too many zip uploads at once. Try again in a few minutes.';
  return `${name} could not be extracted. Try again, or contact support if it keeps happening.`;
}

/** Notice for files inside an extracted archive that were left out. */
export function zipSkippedMessage(archive: string, skipped: number): string {
  return skipped === 1
    ? `1 file in "${archive}" was skipped. Only images, videos, audio, documents and fonts are kept.`
    : `${skipped} files in "${archive}" were skipped. Only images, videos, audio, documents and fonts are kept.`;
}
