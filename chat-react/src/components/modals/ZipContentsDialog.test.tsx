/**
 * A .zip is shown before it uploads: which files will be added, which are
 * skipped and why. A refused archive cannot be extracted from here. A
 * document pulled out of a zip into the WP media library (no workspace
 * path) still previews from its media URL.
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { ZipContentsDialog } from './ZipContentsDialog';
import { ImageLightbox } from './ImageLightbox';

afterEach(() => { cleanup(); vi.unstubAllGlobals(); });

const zip = (name: string) => new File(['PK'], name, { type: 'application/zip' });

describe('ZipContentsDialog', () => {
  it('lists kept and skipped files and extracts on confirm', () => {
    const onExtract = vi.fn();
    const file = zip('Downloads.zip');
    render(
      <ZipContentsDialog
        items={[{ file, preview: { entries: [
          { name: 'guide.pdf', size: 2048, keep: true },
          { name: 'notes.md', size: 10, keep: true },
          { name: 'setup.exe', size: 5, keep: false, reason: 'denied_type' },
        ] } }]}
        onExtract={onExtract}
        onCancel={() => {}}
      />,
    );
    expect(screen.getByText('2 will be added, 1 skipped')).toBeInTheDocument();
    expect(screen.getByText('guide.pdf')).toBeInTheDocument();
    expect(screen.getByText('Blocked for safety')).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Extract' }));
    expect(onExtract).toHaveBeenCalledWith([file]);
  });

  it('shows why a refused zip will not be extracted, with no Extract button', () => {
    const onCancel = vi.fn();
    render(
      <ZipContentsDialog
        items={[{ file: zip('evil.zip'), preview: { entries: [], refusal: 'unsafe_path' } }]}
        onExtract={() => {}}
        onCancel={onCancel}
      />,
    );
    expect(screen.getByRole('alert')).toHaveTextContent('"evil.zip" was not extracted: it contains unsafe paths or links.');
    expect(screen.queryByRole('button', { name: 'Extract' })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    expect(onCancel).toHaveBeenCalled();
  });
});

describe('ImageLightbox, documents from the media library', () => {
  it('previews a markdown file from its media URL', async () => {
    const fetchMock = vi.fn().mockResolvedValue({ ok: true, text: () => Promise.resolve('# Project notes') });
    vi.stubGlobal('fetch', fetchMock);
    render(
      <ImageLightbox
        images={[{ id: 'a', name: 'notes.md', type: 'text/markdown', size: 15, wpMediaId: 9, wpUrl: 'http://site/wp-content/uploads/notes.md' }]}
        index={0}
        onIndexChange={() => {}}
        onClose={() => {}}
      />,
    );
    expect(await screen.findByRole('heading', { name: 'Project notes' })).toBeInTheDocument();
    expect(fetchMock).toHaveBeenCalledWith('http://site/wp-content/uploads/notes.md');
    expect(screen.queryByText('Preview not available')).toBeNull();
  });
});
