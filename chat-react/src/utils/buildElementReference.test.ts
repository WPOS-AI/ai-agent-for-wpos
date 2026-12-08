import { describe, it, expect } from 'vitest';
import type { ElementInfo } from '../types';
import { buildElementReferenceBlock } from './buildElementReference';
import { parseElementReference } from './parseElementReference';

const el = (over: Partial<ElementInfo> = {}): ElementInfo => ({
  cssSelector: 'a.wp-block-button__link',
  tagName: 'A',
  id: '',
  classes: ['wp-block-button__link'],
  textContent: 'Learn More',
  computedStyles: {},
  ...over,
} as ElementInfo);

describe('buildElementReferenceBlock', () => {
  it('carries the pick\'s own note so earlier annotations survive a send', () => {
    const block = buildElementReferenceBlock(el({ comment: 'make this "green"' }));
    expect(block).toContain('comment: "make this \\"green\\""');
  });

  it('omits the comment line when the pick has no note', () => {
    expect(buildElementReferenceBlock(el())).not.toContain('comment:');
  });

  it('round-trips every pick\'s note through the parser', () => {
    const prompt = ['first', 'second', 'third']
      .map((c, i) => `[Element Reference ${i + 1} of 3]\n${buildElementReferenceBlock(el({ comment: c }))}`)
      .join('\n\n');
    expect(parseElementReference(prompt).elements.map((e) => e.comment)).toEqual(['first', 'second', 'third']);
  });
});
