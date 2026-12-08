import { afterEach, describe, it, expect } from 'vitest';
import { cleanup, render, screen, fireEvent, within } from '@testing-library/react';
import { ElementReferenceList } from './ElementReferenceCard';
import { parseElementReference } from '../../utils/parseElementReference';

const MULTI = `tighten these

[Element Reference 1 of 3]
selector: .hero .cta
tag: a
comment: "make this green"
classes: btn btn-primary
size: 180×44px at (40, 300)

[Element Reference 2 of 3]
selector: .hero h1
tag: h1
classes: title
size: 420×48px at (12, 200)

[Element Reference 3 of 3]
selector: footer .legal
tag: p
comment: "wrong year"
classes: legal`;

afterEach(cleanup);

describe('ElementReferenceList', () => {
  it('shows one card at a time, and pages to the others', () => {
    const { elements } = parseElementReference(MULTI);
    render(<ElementReferenceList elements={elements} />);

    // One card, not a stack of three — the whole selection used to be roughly
    // half the conversation's height before anything was expanded.
    expect(screen.getAllByRole('button', { expanded: false })).toHaveLength(1);
    expect(screen.getByText('<a.btn.btn-primary>')).toBeTruthy();
    expect(screen.queryByText('<h1.title>')).toBeNull();
    // The comment rides along with its own element, visible without expanding.
    expect(screen.getByText('make this green')).toBeTruthy();

    fireEvent.click(screen.getByLabelText('Next element'));
    expect(screen.getByText('<h1.title>')).toBeTruthy();
    expect(screen.queryByText('<a.btn.btn-primary>')).toBeNull();
  });

  it('wraps at both ends, so the far side is one click away', () => {
    const { elements } = parseElementReference(MULTI);
    render(<ElementReferenceList elements={elements} />);

    // Back from the first lands on the last, not on nothing.
    fireEvent.click(screen.getByLabelText('Previous element'));
    expect(screen.getByText('3 / 3')).toBeTruthy();
    expect(screen.getByText('<p.legal>')).toBeTruthy();

    fireEvent.click(screen.getByLabelText('Next element'));
    expect(screen.getByText('1 / 3')).toBeTruthy();
  });

  it('expands the card it is showing, and remembers it while paging', () => {
    const { elements } = parseElementReference(MULTI);
    render(<ElementReferenceList elements={elements} />);

    fireEvent.click(screen.getByLabelText('Next element'));
    fireEvent.click(screen.getByRole('button', { expanded: false }));

    expect(screen.getAllByRole('button', { expanded: true })).toHaveLength(1);
    // The opened card shows its own selector (the syntax highlighter splits it
    // across spans, so read the <code> element's text rather than one node).
    expect(screen.getAllByText('Selector')).toHaveLength(1);
    expect(document.querySelector('code')?.textContent).toBe('.hero h1');

    // Paging away and back keeps it open — the open set is per index, so the
    // pager is a view onto the stack rather than a reset of it.
    fireEvent.click(screen.getByLabelText('Next element'));
    expect(screen.getAllByRole('button', { expanded: false })).toHaveLength(1);
    fireEvent.click(screen.getByLabelText('Previous element'));
    expect(screen.getAllByRole('button', { expanded: true })).toHaveLength(1);
  });

  it('counts the picks, and numbers the one on screen', () => {
    const { elements } = parseElementReference(MULTI);
    render(<ElementReferenceList elements={elements} />);

    // The header still says how many there are without a row for each.
    expect(screen.getByText('3 elements, 2 commented')).toBeTruthy();
    expect(screen.getByText('1 / 3')).toBeTruthy();

    const header = screen.getByRole('button', { expanded: false });
    expect(within(header).getByText('1')).toBeTruthy();

    fireEvent.click(screen.getByLabelText('Next element'));
    expect(screen.getByText('2 / 3')).toBeTruthy();
    expect(within(screen.getByRole('button', { expanded: false })).getByText('2')).toBeTruthy();
  });

  it('keeps a lone element unnumbered', () => {
    const { elements } = parseElementReference('x\n\n[Element Reference]\nselector: .a\ntag: div');
    render(<ElementReferenceList elements={elements} />);

    // No pager for a single pick: "1 / 1" between two dead arrows answers a
    // question nobody asked.
    expect(screen.queryByLabelText('Next element')).toBeNull();
    expect(screen.getAllByRole('button', { expanded: false })).toHaveLength(1);
  });

  it('renders nothing when no element was attached', () => {
    const { container } = render(<ElementReferenceList elements={[]} />);
    expect(container.firstChild).toBeNull();
  });
  it('renders markup verbatim, without leaking highlighter tags', () => {
    const markup = '<a href="/signup" class="btn btn-primary" data-x=1>Get started free</a>';
    const { elements } = parseElementReference(
      `x

[Element Reference]
selector: .a
tag: a
markup: ${markup}`,
    );
    render(<ElementReferenceList elements={elements} />);
    fireEvent.click(screen.getByRole('button', { expanded: false }));

    const pre = document.querySelector('pre');
    expect(pre?.textContent).toBe(markup);
    expect(pre?.innerHTML).not.toContain('&lt;/span&gt;');
  });

  it('keeps multi-line markup intact', () => {
    const markup = `<div class="a">
  <span style="color: red">hi</span>
</div>`;
    const { elements } = parseElementReference(
      `x

[Element Reference]
selector: .a
tag: div
markup: ${markup}`,
    );
    render(<ElementReferenceList elements={elements} />);
    fireEvent.click(screen.getByRole('button', { expanded: false }));

    expect(document.querySelector('pre')?.textContent).toBe(markup);
  });
});
