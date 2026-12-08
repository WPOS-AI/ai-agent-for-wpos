import { describe, it, expect } from 'vitest';
import { tabNeighbour } from './tabNeighbour';

/**
 * Closing the active right-panel tab lands on its neighbour, the way Chrome
 * does: the tab to the right, or the one to the left when it was the last.
 * It used to fall back to the FIRST tab whatever was closed.
 */
const bar = (...ids: string[]) => ids.map((id) => ({ id }));

describe('tabNeighbour', () => {
  it('closing the last of four lands on the third, not the first', () => {
    // The case reported: 1, 2, 3, 4 — close 4 — land on 3.
    expect(tabNeighbour(bar('preview', 'library', 'skills', 'connectors'), 'connectors')).toBe('skills');
  });

  it('closing one in the middle lands on the tab to its right', () => {
    expect(tabNeighbour(bar('preview', 'library', 'skills', 'connectors'), 'library')).toBe('skills');
  });

  it('closing the first lands on the second', () => {
    expect(tabNeighbour(bar('preview', 'library', 'skills'), 'preview')).toBe('library');
  });

  it('works across kinds of pill, in the order the bar shows them', () => {
    // Fixed tabs, then docs, skills and code files, then the launcher.
    const shown = bar('library', 'doc:1', 'skill:seo', 'code:about', 'new-tab-3');
    expect(tabNeighbour(shown, 'skill:seo')).toBe('code:about');
    expect(tabNeighbour(shown, 'new-tab-3')).toBe('code:about');
  });

  it('steps over a pill the handover has made inert', () => {
    const shown = [{ id: 'preview' }, { id: 'library' }, { id: 'settings', disabled: true }];
    // Right of library is inert, so it goes left instead.
    expect(tabNeighbour(shown, 'library')).toBe('preview');
  });

  it('has nowhere to go when the closed tab was the only one', () => {
    expect(tabNeighbour(bar('preview'), 'preview')).toBeUndefined();
  });

  it('knows nothing about a tab that is not on the bar', () => {
    expect(tabNeighbour(bar('preview', 'library'), 'connectors')).toBeUndefined();
  });
});
