import { afterEach, beforeEach, describe, it, expect, vi } from 'vitest';
import { cleanup, render, screen, fireEvent } from '@testing-library/react';
import { LibraryPicker } from './LibraryPicker';
import type { SiteMedia } from '../../hooks/useSiteMedia';

/**
 * The library strip above the composer.
 *
 * Three things are pinned. Images preview and everything else falls back to a
 * glyph plus filename, because a font or a PDF has no useful picture. A pick
 * attaches under the LIBRARY's filename, because the composer de-dupes against
 * the media library by filename and size, so any other name makes an item that
 * is already there look new and upload a second copy. And picking is a toggle:
 * the strip stays open so several can be chosen, and a second click takes one
 * back off the message.
 */
function m(over: Partial<SiteMedia> & { id: number }): SiteMedia {
  return {
    title: 'Some title', url: '', thumbnailUrl: '', mimeType: '', filename: '',
    modified: 0, width: 0, height: 0, filesize: 0, sourceZip: '', ...over,
  };
}

const media: SiteMedia[] = [
  m({ id: 1, filename: 'hero.png', url: 'https://x.test/wp/hero.png', mimeType: 'image/png', thumbnailUrl: 'https://x.test/wp/hero-150.png', modified: 300 }),
  m({ id: 2, filename: 'terms.pdf', url: 'https://x.test/wp/terms.pdf', mimeType: 'application/pdf', modified: 200 }),
  m({ id: 3, filename: 'Inter.woff2', url: 'https://x.test/wp/Inter.woff2', mimeType: '', modified: 100 }),
];

const state = { media, loading: false };
vi.mock('../../hooks/useSiteMedia', () => ({
  useSiteMedia: () => ({ ...state, refresh: vi.fn(), remove: vi.fn(), removeMultiple: vi.fn() }),
}));

type Attached = { id: string; name: string; wpMediaId?: number };

function setup(over: { attached?: Attached[]; onAttach?: (item: SiteMedia) => void } = {}) {
  const onAttach = vi.fn<(item: SiteMedia) => void>(over.onAttach);
  const onDetach = vi.fn();
  const onClose = vi.fn();
  render(
    <LibraryPicker
      open
      onClose={onClose}
      onAttach={onAttach}
      onDetach={onDetach}
      attached={over.attached ?? []}
    />,
  );
  return { onAttach, onDetach, onClose };
}

const tiles = () => screen.getAllByTestId('library-item');

afterEach(() => { cleanup(); vi.unstubAllGlobals(); });
beforeEach(() => { state.media = media; state.loading = false; });

describe('LibraryPicker', () => {
  it('shows the library itself, not a list of categories', () => {
    setup();
    expect(tiles()).toHaveLength(3);
    expect(tiles()[0].querySelector('img')?.getAttribute('src')).toBe('https://x.test/wp/hero-150.png');
  });

  it('separates the files into sections, in order, and skips the empty ones', () => {
    setup();
    const headings = Array.from(document.querySelectorAll('[data-testid^="library-section-"]'))
      .map((el) => el.firstElementChild?.textContent);
    expect(headings).toEqual(['Library', 'Documents', 'Fonts']);
  });

  it('leaves out the media you play rather than hand over', () => {
    state.media = [
      ...media,
      m({ id: 4, filename: 'demo.mp4', mimeType: 'video/mp4', modified: 400 }),
      m({ id: 5, filename: 'take.mp3', mimeType: 'audio/mpeg', modified: 500 }),
    ];
    setup();
    const headings = Array.from(document.querySelectorAll('[data-testid^="library-section-"]'))
      .map((el) => el.firstElementChild?.textContent);
    expect(headings).toEqual(['Library', 'Documents', 'Fonts']);
    expect(document.body.textContent).not.toContain('demo.mp4');
    expect(document.body.textContent).not.toContain('take.mp3');
  });

  it('does not let a crowded kind bury a rare one', () => {
    /* The cap is per section. Shared, the newest 30 images would have taken
       the whole budget and the font below them would have lost its row, not
       just its place in one. */
    const many = Array.from({ length: 40 }, (_, i) => m({
      id: 100 + i, filename: `shot-${i}.png`, mimeType: 'image/png', modified: 1000 + i,
    }));
    state.media = [...many, ...media];
    setup();
    const headings = Array.from(document.querySelectorAll('[data-testid^="library-section-"]'))
      .map((el) => el.firstElementChild?.textContent);
    expect(headings).toEqual(['Library', 'Documents', 'Fonts']);
    expect(document.body.textContent).toContain('Inter.woff2');
  });

  it('lists one file per row and scrolls down, like Skills and Connectors', () => {
    setup();
    const list = document.querySelector('[data-testid="library-section-image"]')!.lastElementChild as HTMLElement;
    expect(list.style.flexDirection).toBe('column');
    expect(document.querySelector('.ewb-lib-scroll-x')).toBeNull();
    // Each row names its file and says what it is.
    const first = tiles()[0];
    expect(first.querySelector('[data-testid="library-name"]')!.textContent).toBe('hero.png');
    expect(first.textContent).toContain('PNG');
    const scroller = document.querySelector('.ewb-lib-scroll-y') as HTMLElement;
    expect(scroller.style.overflowY).toBe('auto');
  });

  it('previews images, and falls back to a glyph and filename for the rest', () => {
    setup();
    expect(tiles()[1].querySelector('img')).toBeNull();
    expect(tiles()[1].textContent).toContain('terms.pdf');
  });

  it('hands over the library item itself, so the hosted copy is attached', () => {
    const { onAttach } = setup();
    fireEvent.click(tiles()[1]);
    // The whole item, not a File: nothing is downloaded and re-uploaded, so
    // the pill lands on the click instead of after a round trip.
    expect(onAttach).toHaveBeenCalledWith(expect.objectContaining({ id: 2, filename: 'terms.pdf' }));
  });

  it('stays open after a pick, so several can be chosen', () => {
    const { onAttach, onClose } = setup();
    fireEvent.click(tiles()[0]);
    expect(onAttach).toHaveBeenCalled();
    expect(onClose).not.toHaveBeenCalled();
  });

  it('marks what is already on the message', () => {
    setup({ attached: [{ id: 'a1', name: 'hero.png', wpMediaId: 1 }] });
    expect(tiles()[0].getAttribute('aria-selected')).toBe('true');
    expect(tiles()[1].getAttribute('aria-selected')).toBe('false');
  });

  it('takes a picked file back off on a second click, without re-attaching', () => {
    const { onDetach, onAttach } = setup({ attached: [{ id: 'a1', name: 'hero.png', wpMediaId: 1 }] });

    fireEvent.click(tiles()[0]);
    expect(onDetach).toHaveBeenCalledWith('a1');
    expect(onAttach).not.toHaveBeenCalled();
  });

  it('recognises an attachment by filename when it carries no media id', () => {
    setup({ attached: [{ id: 'a2', name: 'terms.pdf' }] });
    expect(tiles()[1].getAttribute('aria-selected')).toBe('true');
  });

  it('says so when the library is empty', () => {
    state.media = [];
    setup();
    expect(screen.getByText('Nothing in the library yet.')).toBeTruthy();
    expect(screen.queryAllByTestId('library-item')).toHaveLength(0);
  });

  it('has no close button; a press outside the prompt box closes it, a press inside does not', () => {
    const onClose = vi.fn();
    const boundary = { current: null as HTMLDivElement | null };
    render(
      <div>
        <div ref={(el) => { boundary.current = el; }} data-testid="prompt-box">
          <LibraryPicker open onClose={onClose} onAttach={vi.fn()} onDetach={vi.fn()} attached={[]} boundary={boundary} />
        </div>
        <button type="button">elsewhere</button>
      </div>,
    );
    expect(screen.queryByRole('button', { name: /^Close/ })).toBeNull();
    fireEvent.pointerDown(screen.getByTestId('prompt-box'));
    expect(onClose).not.toHaveBeenCalled();
    fireEvent.pointerDown(screen.getByText('elsewhere'));
    expect(onClose).toHaveBeenCalledTimes(1);
    fireEvent.keyDown(document, { key: 'Escape' });
    expect(onClose).toHaveBeenCalledTimes(2);
  });

  it('drops back to the glyph when a thumbnail fails to load', () => {
    setup();
    const img = tiles()[0].querySelector('img')!;
    fireEvent.error(img);
    // WP hands back a thumbnail URL for files it never rendered a page image
    // for; without this the tile showed a broken-image glyph instead.
    expect(tiles()[0].querySelector('img')).toBeNull();
  });

  /* The list is a ScrollFadeList, the design system's scroll fades; the fade
     behaviour itself is covered in ScrollFadeList.test. */
  it('fades the list edge while there is more to scroll', () => {
    setup();
    const list = document.querySelector('.ewb-lib-scroll-y') as HTMLElement;
    Object.defineProperty(list, 'scrollHeight', { configurable: true, value: 900 });
    Object.defineProperty(list, 'clientHeight', { configurable: true, value: 320 });
    Object.defineProperty(list, 'scrollTop', { configurable: true, writable: true, value: 0 });
    fireEvent.scroll(list);
    expect(screen.getByTestId('scroll-fade-bottom')).toBeTruthy();
  });

  it('collapses its track when closed, rather than unmounting', () => {
    const { container } = render(
      <LibraryPicker open={false} onClose={vi.fn()} onAttach={vi.fn()} onDetach={vi.fn()} attached={[]} />,
    );
    expect(container.querySelector<HTMLElement>('.grid')?.style.gridTemplateRows).toBe('0fr');
  });

  it('keeps the library out of session replay: the list itself carries ph-no-capture', () => {
    setup();
    const list = screen.getByRole('listbox');
    expect(list.classList.contains('ph-no-capture')).toBe(true);
    // Thumbnails and file names are inside the blocked list.
    for (const tile of tiles()) expect(list.contains(tile)).toBe(true);
  });
});
