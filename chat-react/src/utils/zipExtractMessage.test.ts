/**
 * Zip uploads are back in the composer (the backend extracts them through the
 * hardened, sandboxed path). Pins that the file picker offers .zip again and
 * that every refusal the backend can send has a clear message.
 */
import { describe, expect, it } from 'vitest';
import { zipExtractErrorMessage, zipSkippedMessage } from './zipExtractMessage';
import { FILE_ACCEPT_ATTR } from './fileAccept';

/* Every code backend/src/utils/secureZip can put on `extractError`. */
const BACKEND_CODES = [
  'unsafe_path', 'link_entry', 'special_file', 'duplicate_entry', 'path_collision', 'tampered_output',
  'unsafe_staging', 'outside_workspace', 'archive_too_large', 'too_many_entries', 'file_too_large',
  'ratio_too_high', 'size_mismatch', 'type_mismatch', 'malware_detected', 'invalid_archive',
  'unsupported_compression', 'encrypted', 'timeout', 'memory_limit', 'rate_limited',
  'extraction_in_progress', 'scan_failed', 'isolation_unavailable', 'extract_failed', 'not_found', 'target_exists',
];

describe('zip uploads in the composer', () => {
  it('the file picker offers .zip again', () => {
    expect(FILE_ACCEPT_ATTR.split(',')).toContain('.zip');
  });
});

describe('zipExtractErrorMessage', () => {
  it('gives every backend refusal a sentence that names the archive', () => {
    for (const code of BACKEND_CODES) {
      const msg = zipExtractErrorMessage('assets.zip', code);
      expect(msg.length, code).toBeGreaterThan(10);
      if (!['rate_limited', 'extraction_in_progress'].includes(code)) expect(msg, code).toContain('"assets.zip"');
    }
  });

  it('never leaks the raw code to the user', () => {
    for (const code of BACKEND_CODES) expect(zipExtractErrorMessage('a.zip', code), code).not.toContain(code);
  });

  it('uses no dashes between clauses (UI copy rule)', () => {
    for (const code of BACKEND_CODES) expect(zipExtractErrorMessage('a.zip', code), code).not.toMatch(/ [—–-] /);
  });

  it('distinguishes the main causes', () => {
    expect(zipExtractErrorMessage('a.zip', 'unsafe_path')).toMatch(/unsafe/);
    expect(zipExtractErrorMessage('a.zip', 'ratio_too_high')).toMatch(/too large/);
    expect(zipExtractErrorMessage('a.zip', 'malware_detected')).toMatch(/malware/);
    expect(zipExtractErrorMessage('a.zip', 'encrypted')).toMatch(/password/);
    expect(zipExtractErrorMessage('a.zip', 'rate_limited')).toMatch(/Try again/);
  });
});

describe('zipSkippedMessage', () => {
  it('counts the skipped files, singular and plural', () => {
    expect(zipSkippedMessage('a.zip', 1)).toMatch(/^1 file in "a.zip" was skipped/);
    expect(zipSkippedMessage('a.zip', 3)).toMatch(/^3 files in "a.zip" were skipped/);
  });
});
