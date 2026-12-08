import { describe, it, expect } from 'vitest';
import { parseElementReference } from './parseElementReference';

const single = `make this blue

[Element Reference]
selector: .hero > h1
tag: h1#title
comment: "too small"
classes: hero-title big
text: "Welcome home"
size: 420×48px at (12, 200)
computed:
  color: rgb(0, 0, 0)
  font-size: 32px
markup: <h1 class="hero-title">Welcome home</h1>`;

describe('parseElementReference', () => {
  it('parses a single unnumbered block', () => {
    const { userText, elements } = parseElementReference(single);
    expect(userText).toBe('make this blue');
    expect(elements).toHaveLength(1);
    expect(elements[0].selector).toBe('.hero > h1');
    expect(elements[0].tag).toBe('h1#title');
    expect(elements[0].comment).toBe('too small');
    expect(elements[0].classes).toEqual(['hero-title', 'big']);
    expect(elements[0].text).toBe('Welcome home');
    expect(elements[0].size).toEqual({ width: 420, height: 48, x: 12, y: 200 });
    expect(elements[0].computed).toEqual({ color: 'rgb(0, 0, 0)', 'font-size': '32px' });
    expect(elements[0].markup).toBe('<h1 class="hero-title">Welcome home</h1>');
    expect(elements[0].index).toBeUndefined();
  });

  it('parses every numbered block of a multi-select message', () => {
    const content = `align these

[Element Reference 1 of 3]
selector: .a
tag: div
comment: "first note"

[Element Reference 2 of 3]
selector: .b
tag: span

[Element Reference 3 of 3]
selector: .c
tag: p
comment: "third note"`;

    const { userText, elements } = parseElementReference(content);
    expect(userText).toBe('align these');
    expect(elements).toHaveLength(3);
    expect(elements.map((e) => e.selector)).toEqual(['.a', '.b', '.c']);
    expect(elements.map((e) => e.comment)).toEqual(['first note', undefined, 'third note']);
    expect(elements.map((e) => e.index)).toEqual([1, 2, 3]);
    expect(elements.every((e) => e.total === 3)).toBe(true);
  });

  it('keeps each block’s fields separate', () => {
    const content = `x

[Element Reference 1 of 2]
selector: .a
tag: div
size: 10×20px at (0, 0)

[Element Reference 2 of 2]
selector: .b
tag: span`;
    const { elements } = parseElementReference(content);
    expect(elements[0].size).toEqual({ width: 10, height: 20, x: 0, y: 0 });
    expect(elements[1].size).toBeUndefined();
  });

  it('takes multi-line markup verbatim instead of parsing it as fields', () => {
    const content = `x

[Element Reference]
selector: .a
tag: div
markup: <div class="a">
  <span style="color: red">hi</span>
</div>`;
    const { elements } = parseElementReference(content);
    expect(elements[0].markup).toBe('<div class="a">\n  <span style="color: red">hi</span>\n</div>');
  });

  it('returns the raw text when there is no reference block', () => {
    const { userText, elements } = parseElementReference('just a prompt');
    expect(userText).toBe('just a prompt');
    expect(elements).toEqual([]);
  });

  it('sends an element-only message through with empty user text', () => {
    const { userText, elements } = parseElementReference('[Element Reference]\nselector: .a\ntag: div');
    expect(userText).toBe('');
    expect(elements).toHaveLength(1);
  });
});
