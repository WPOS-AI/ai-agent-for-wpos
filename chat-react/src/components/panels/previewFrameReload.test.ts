import { describe, it, expect, vi } from 'vitest';
import { reloadFrameInPlace, samePreviewPage } from './previewFrameReload';

function frameAt(href: string) {
  const location = { href, reload: vi.fn(), replace: vi.fn() };
  const frame = { contentWindow: { location } } as unknown as HTMLIFrameElement;
  return { frame, location };
}

describe('samePreviewPage', () => {
  it('ignores the fragment and a trailing slash', () => {
    expect(samePreviewPage('https://s.test/about/', 'https://s.test/about#x')).toBe(true);
    expect(samePreviewPage('https://s.test/?page_id=3', 'https://s.test/?page_id=3')).toBe(true);
    expect(samePreviewPage('https://s.test/?page_id=3', 'https://s.test/?page_id=4')).toBe(false);
  });
});

describe('reloadFrameInPlace', () => {
  it('reloads the existing frame when it already shows the page (post-edit refresh of a draft)', () => {
    const { frame, location } = frameAt('https://s.test/?page_id=3');
    expect(reloadFrameInPlace(frame, 'https://s.test/?page_id=3')).toBe(true);
    expect(location.reload).toHaveBeenCalledTimes(1);
    expect(location.replace).not.toHaveBeenCalled();
  });

  it('navigates the existing frame back to the page when the person browsed away inside it', () => {
    const { frame, location } = frameAt('https://s.test/shop/');
    expect(reloadFrameInPlace(frame, 'https://s.test/privacy-policy/')).toBe(true);
    expect(location.replace).toHaveBeenCalledWith('https://s.test/privacy-policy/');
    expect(location.reload).not.toHaveBeenCalled();
  });

  it('reports failure (caller remounts) with no frame, a blank frame, or a cross-origin frame', () => {
    expect(reloadFrameInPlace(null, 'https://s.test/')).toBe(false);
    expect(reloadFrameInPlace({ contentWindow: null } as unknown as HTMLIFrameElement, 'https://s.test/')).toBe(false);

    const blank = frameAt('about:blank');
    expect(reloadFrameInPlace(blank.frame, 'https://s.test/')).toBe(false);
    expect(blank.location.reload).not.toHaveBeenCalled();

    const crossOrigin = {
      contentWindow: { get location(): Location { throw new DOMException('Blocked', 'SecurityError'); } },
    } as unknown as HTMLIFrameElement;
    expect(reloadFrameInPlace(crossOrigin, 'https://s.test/')).toBe(false);
  });
});
