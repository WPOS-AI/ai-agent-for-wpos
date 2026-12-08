import { describe, it, expect } from 'vitest';
import { zipExtractedAttachments, MAX_ZIP_CHIPS } from './zipAttachments';
import type { UploadedFileResponse } from '../services/api';

const base = { id: 'z1', name: 'pack.zip', storedName: 's', path: 'p', relativePath: 'uploads/pack.zip', size: 10, mimeType: 'application/zip', uploadedAt: '' };
const extracted = (over: object) => ({ extractedTo: 'uploads/pack-extracted', fileCount: 0, files: [], truncated: false, ...over });
const res = (over: object) => ({ ...base, ...over }) as UploadedFileResponse;

describe('zipExtractedAttachments', () => {
  it('turns an extracted zip into one chip per file', () => {
    const chips = zipExtractedAttachments(res({
      extracted: extracted({
        files: [
          { name: 'guide.pdf', relativePath: 'uploads/pack-extracted/guide.pdf', size: 5 },
          { name: 'notes.md', relativePath: 'uploads/pack-extracted/notes.md', size: 3 },
        ],
        wpMedia: [{ name: 'logo.png', size: 4, mimeType: 'image/png', wpMediaId: 7, wpUrl: 'https://x/logo.png' }],
      }),
    }))!;
    expect(chips.map((c) => [c.name, c.type])).toEqual([
      ['guide.pdf', 'application/pdf'], ['notes.md', 'text/markdown'], ['logo.png', 'image/png'],
    ]);
    expect(chips[0].path).toBe('uploads/pack-extracted/guide.pdf');
    expect(chips[2]).toMatchObject({ wpMediaId: 7, wpUrl: 'https://x/logo.png', previewUrl: 'https://x/logo.png' });
    expect(new Set(chips.map((c) => c.id)).size).toBe(3);
  });

  it('turns Windows backslash paths into slashes', () => {
    const chips = zipExtractedAttachments(res({
      extracted: extracted({ files: [{ name: 'a.md', relativePath: 'uploads\\pack-extracted\\a.md', size: 1 }] }),
    }))!;
    expect(chips[0].path).toBe('uploads/pack-extracted/a.md');
  });

  it('keeps the zip chip when there is nothing to show instead', () => {
    expect(zipExtractedAttachments(res({}))).toBeNull();
    expect(zipExtractedAttachments(res({ extractError: 'unsafe_path', extracted: extracted({}) }))).toBeNull();
    expect(zipExtractedAttachments(res({ extracted: extracted({}) }))).toBeNull();
    expect(zipExtractedAttachments(res({ extracted: extracted({ restored: true, files: [{ name: 'a.pdf', relativePath: 'a', size: 1 }] }) }))).toBeNull();
    const many = Array.from({ length: MAX_ZIP_CHIPS + 1 }, (_, i) => ({ name: `${i}.pdf`, relativePath: `${i}`, size: 1 }));
    expect(zipExtractedAttachments(res({ extracted: extracted({ files: many }) }))).toBeNull();
  });
});
