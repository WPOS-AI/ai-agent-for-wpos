/**
 * A page built without WPOS widgets (plain Gutenberg groups, Elementor
 * containers) still has sections. The Site tree lists them from the page's
 * preview, and clicking one must scroll to that same block.
 */
import { describe, expect, it } from 'vitest';
import { extractSectionsFromDoc, findSectionElement } from './SiteTreePanel';

function doc(body: string): Document {
  return new DOMParser().parseFromString(`<!doctype html><html><body>${body}</body></html>`, 'text/html');
}

const landing = `
  <header class="wp-block-template-part">Site</header>
  <main><h1>QA Landing Page</h1>
    <div class="entry-content wp-block-post-content">
      <div class="wp-block-group"><h2>Brew Haven: Coffee Worth Waking Up For</h2><p>x</p></div>
      <div class="wp-block-group"><h2>Why Brew Haven</h2></div>
      <div class="wp-block-group"><h2>What Our Guests Say</h2></div>
      <div class="wp-block-group"><h2>Come Say Hello</h2></div>
    </div>
  </main>
  <footer>Footer</footer>`;

describe('extractSectionsFromDoc', () => {
  it("lists a Gutenberg page's top-level groups by their headings", () => {
    expect(extractSectionsFromDoc(doc(landing)).map((s) => s.label)).toEqual([
      'Brew Haven: Coffee Worth Waking Up For',
      'Why Brew Haven',
      'What Our Guests Say',
      'Come Say Hello',
    ]);
  });

  it('looks through a single wrapper group to the sections inside it', () => {
    const d = doc(`<div class="entry-content"><div class="wp-block-group"><section><h2>A</h2></section><section><h2>B</h2></section></div></div>`);
    expect(extractSectionsFromDoc(d).map((s) => s.label)).toEqual(['A', 'B']);
  });

  it('names a block with no heading by its position', () => {
    const d = doc(`<div class="entry-content"><div><p>text</p></div><div><h3>Two</h3></div></div>`);
    expect(extractSectionsFromDoc(d).map((s) => s.label)).toEqual(['Section 1', 'Two']);
  });

  it('a section row scrolls to the block it was read from', () => {
    const d = doc(landing);
    const [, second] = extractSectionsFromDoc(d);
    expect(findSectionElement(d, second.id)?.textContent).toContain('Why Brew Haven');
  });
});
