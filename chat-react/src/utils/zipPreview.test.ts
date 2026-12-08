import { describe, it, expect } from 'vitest';
import { inspectZip, classifyZipEntry, isUnsafeZipPath, isZipUpload, zipEntryMime } from './zipPreview';

interface Spec { name: string; data?: string; size?: number; compressed?: number; link?: boolean; encrypted?: boolean }

/** Builds a zip's bytes: stored entries, real central directory + EOCD. Sizes can lie (for limit tests). */
function makeZip(specs: Spec[]): Blob {
  const enc = new TextEncoder();
  const locals: Uint8Array<ArrayBuffer>[] = [];
  const centrals: Uint8Array<ArrayBuffer>[] = [];
  let offset = 0;
  for (const s of specs) {
    const name = enc.encode(s.name);
    const data = enc.encode(s.data ?? '');
    const usize = s.size ?? data.length;
    const csize = s.compressed ?? data.length;
    const lh = new DataView(new ArrayBuffer(30));
    lh.setUint32(0, 0x04034b50, true);
    lh.setUint16(6, s.encrypted ? 1 : 0, true);
    lh.setUint32(18, csize, true);
    lh.setUint32(22, usize, true);
    lh.setUint16(26, name.length, true);
    const local = new Uint8Array(30 + name.length + data.length);
    local.set(new Uint8Array(lh.buffer), 0);
    local.set(name, 30);
    local.set(data, 30 + name.length);
    const ch = new DataView(new ArrayBuffer(46));
    ch.setUint32(0, 0x02014b50, true);
    ch.setUint16(4, (3 << 8) | 20, true);
    ch.setUint16(8, s.encrypted ? 1 : 0, true);
    ch.setUint32(20, csize, true);
    ch.setUint32(24, usize, true);
    ch.setUint16(28, name.length, true);
    ch.setUint32(38, ((s.link ? 0o120777 : 0o100644) << 16) >>> 0, true);
    ch.setUint32(42, offset, true);
    const central = new Uint8Array(46 + name.length);
    central.set(new Uint8Array(ch.buffer), 0);
    central.set(name, 46);
    locals.push(local);
    centrals.push(central);
    offset += local.length;
  }
  const cdSize = centrals.reduce((n, c) => n + c.length, 0);
  const eocd = new DataView(new ArrayBuffer(22));
  eocd.setUint32(0, 0x06054b50, true);
  eocd.setUint16(8, specs.length, true);
  eocd.setUint16(10, specs.length, true);
  eocd.setUint32(12, cdSize, true);
  eocd.setUint32(16, offset, true);
  return new Blob([...locals, ...centrals, new Uint8Array(eocd.buffer)]);
}

describe('inspectZip', () => {
  it('lists kept and skipped files, without folders or OS clutter', async () => {
    const p = await inspectZip(makeZip([
      { name: 'docs/' },
      { name: 'docs/guide.pdf', data: '%PDF' },
      { name: 'docs/notes.md', data: '# hi' },
      { name: 'logo.png', data: 'x' },
      { name: 'tool.exe', data: 'MZ' },
      { name: 'inner.zip', data: 'PK' },
      { name: 'style.css', data: 'a{}' },
      { name: '__MACOSX/._logo.png' },
    ]));
    expect(p.refusal).toBeUndefined();
    expect(p.entries.filter((e) => e.keep).map((e) => e.name)).toEqual(['docs/guide.pdf', 'docs/notes.md', 'logo.png']);
    expect(p.entries.filter((e) => !e.keep).map((e) => [e.name, e.reason])).toEqual([
      ['tool.exe', 'denied_type'], ['inner.zip', 'nested_archive'], ['style.css', 'not_allowed'],
    ]);
  });

  const refusals: Array<[string, Spec[], string]> = [
    ['zip slip', [{ name: '../../evil.png', data: 'x' }], 'unsafe_path'],
    ['absolute path', [{ name: '/etc/x.png', data: 'x' }], 'unsafe_path'],
    ['symlink', [{ name: 'link.png', data: '/etc/passwd', link: true }], 'link_entry'],
    ['encrypted', [{ name: 'a.pdf', data: 'x', encrypted: true }], 'encrypted'],
    ['duplicate', [{ name: 'a.png', data: 'x' }, { name: 'a.png', data: 'y' }], 'duplicate_entry'],
    ['case collision', [{ name: 'A.png', data: 'x' }, { name: 'a.png', data: 'y' }], 'path_collision'],
    ['huge file', [{ name: 'big.mp4', size: 101 * 1024 * 1024, compressed: 100 * 1024 * 1024 }], 'file_too_large'],
    ['zip bomb', [{ name: 'bomb.txt', size: 50 * 1024 * 1024, compressed: 1000 }], 'ratio_too_high'],
  ];
  it.each(refusals)('refuses the archive: %s', async (_label, specs, code) => {
    expect((await inspectZip(makeZip(specs))).refusal).toBe(code);
  });

  it('refuses too many entries', async () => {
    const specs = Array.from({ length: 2001 }, (_, i) => ({ name: `f${i}.txt` }));
    expect((await inspectZip(makeZip(specs))).refusal).toBe('too_many_entries');
  });

  it('reports an unreadable file instead of throwing', async () => {
    expect(await inspectZip(new Blob(['not a zip at all']))).toEqual({ entries: [], unreadable: true });
  });
});

describe('zip rules', () => {
  it('classifies like the backend media profile', () => {
    expect(classifyZipEntry('a/b.docx')).toEqual({ keep: true });
    expect(classifyZipEntry('shell.php.png')).toEqual({ keep: false, reason: 'denied_type' });
    expect(classifyZipEntry('.htaccess')).toEqual({ keep: false, reason: 'denied_type' });
    expect(classifyZipEntry('README')).toEqual({ keep: false, reason: 'not_allowed' });
  });

  it('flags unsafe paths', () => {
    expect(isUnsafeZipPath('a\\b.png')).toBe(true);
    expect(isUnsafeZipPath('C:/x.png')).toBe(true);
    expect(isUnsafeZipPath('a/./b.png')).toBe(true);
    expect(isUnsafeZipPath('folder/')).toBe(false);
    expect(isUnsafeZipPath('folder/a.png')).toBe(false);
  });

  it('detects zips and guesses entry types', () => {
    expect(isZipUpload({ name: 'X.ZIP' })).toBe(true);
    expect(isZipUpload({ name: 'a', type: 'application/x-zip-compressed' })).toBe(true);
    expect(isZipUpload({ name: 'a.pdf', type: 'application/pdf' })).toBe(false);
    expect(zipEntryMime('dir/notes.md')).toBe('text/markdown');
    expect(zipEntryMime('x.unknown')).toBe('application/octet-stream');
  });
});
