/**
 * The Model field of "My own AI key" suggests verified models from a list the app draws, attached to the field.
 *
 * It used to be a native datalist, whose popup the browser positioned itself and which could appear far from the field
 * (below "Go live", off to the right). This list is positioned from the input's own rectangle.
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import * as React from 'react';
import setupSource from './Setup.tsx?raw';
import panelSource from './ReceptionistPanel.tsx?raw';
import { ModelCombobox, filterModels } from './ModelCombobox';

afterEach(() => cleanup());

const MODELS = ['claude-haiku-5-5', 'claude-sonnet-5-5', 'claude-opus-5-5'];

function Harness({ initial = '', onChange = () => {} }: { initial?: string; onChange?: (v: string) => void }) {
  const [v, setV] = React.useState(initial);
  return <ModelCombobox value={v} options={MODELS} placeholder="claude-haiku-5-5" ariaLabel="Model" onChange={(x) => { setV(x); onChange(x); }} />;
}

const input = () => screen.getByRole('combobox') as HTMLInputElement;
const options = () => screen.queryAllByRole('option').map((o) => o.textContent);

function anchorAt(rect: Partial<DOMRect>) {
  const full = { x: 0, y: 0, left: 0, top: 0, right: 0, bottom: 0, width: 0, height: 0, toJSON: () => ({}), ...rect } as DOMRect;
  vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockReturnValue(full);
}

describe('ModelCombobox', () => {
  it('is a real combobox, not a native datalist', () => {
    render(<Harness />);
    expect(input().getAttribute('list')).toBeNull();
    expect(input().getAttribute('aria-autocomplete')).toBe('list');
    expect(setupSource).not.toMatch(/<datalist/);
    expect(panelSource).not.toMatch(/<datalist/);
    expect(setupSource).toContain('<ModelCombobox');
    expect(panelSource).toContain('<ModelCombobox');
  });

  it('opens the suggestions when the field is focused, and lists every verified model', () => {
    render(<Harness />);
    expect(screen.queryByRole('listbox')).toBeNull();
    fireEvent.focus(input());
    expect(options()).toEqual(MODELS);
    expect(input().getAttribute('aria-expanded')).toBe('true');
  });

  it('attaches the list under the field, from the field\'s own rectangle', () => {
    anchorAt({ left: 120, top: 200, bottom: 234, right: 420, width: 300, height: 34 });
    render(<Harness />);
    fireEvent.focus(input());
    const menu = screen.getByRole('listbox') as HTMLElement;
    expect(menu.style.position).toBe('fixed');
    expect(menu.style.left).toBe('120px');
    expect(menu.style.top).toBe('240px'); // bottom (234) + the 6px gap
    expect(menu.style.width).toBe('300px');
    vi.restoreAllMocks();
  });

  it('flips above the field when there is no room below', () => {
    Object.defineProperty(window, 'innerHeight', { configurable: true, value: 300 });
    anchorAt({ left: 40, top: 250, bottom: 284, right: 340, width: 300, height: 34 });
    render(<Harness />);
    fireEvent.focus(input());
    const menu = screen.getByRole('listbox') as HTMLElement;
    expect(menu.style.top).toBe('');
    expect(menu.style.bottom).toBe('56px'); // innerHeight (300) - top (250) + gap (6)
    vi.restoreAllMocks();
    Object.defineProperty(window, 'innerHeight', { configurable: true, value: 768 });
  });

  it('narrows the suggestions as you type, and lets you keep a model id that is not on the list', () => {
    const changes: string[] = [];
    render(<Harness onChange={(v) => changes.push(v)} />);
    fireEvent.focus(input());
    fireEvent.change(input(), { target: { value: 'son' } });
    expect(options()).toEqual(['claude-sonnet-5-5']);
    fireEvent.change(input(), { target: { value: 'my-private-model' } });
    expect(screen.queryByRole('listbox')).toBeNull(); // nothing matches: no empty box
    expect(input().value).toBe('my-private-model');
    expect(changes[changes.length - 1]).toBe('my-private-model');
  });

  it('picks a suggestion with the mouse', () => {
    const changes: string[] = [];
    render(<Harness onChange={(v) => changes.push(v)} />);
    fireEvent.focus(input());
    fireEvent.mouseDown(screen.getByText('claude-opus-5-5'));
    expect(changes).toEqual(['claude-opus-5-5']);
    expect(input().value).toBe('claude-opus-5-5');
    expect(screen.queryByRole('listbox')).toBeNull();
  });

  it('works from the keyboard: arrows move, Enter picks the highlighted one, Escape closes', () => {
    render(<Harness />);
    fireEvent.focus(input());
    expect(input().getAttribute('aria-activedescendant')).toBeNull(); // nothing highlighted until an arrow or the pointer says so
    fireEvent.keyDown(input(), { key: 'ArrowDown' });
    fireEvent.keyDown(input(), { key: 'ArrowDown' });
    expect(input().getAttribute('aria-activedescendant')).toMatch(/-opt-1$/);
    fireEvent.keyDown(input(), { key: 'Enter' });
    expect(input().value).toBe('claude-sonnet-5-5');

    fireEvent.change(input(), { target: { value: '' } });
    expect(screen.queryByRole('listbox')).not.toBeNull();
    fireEvent.keyDown(input(), { key: 'Escape' });
    expect(screen.queryByRole('listbox')).toBeNull();
  });

  it('ArrowUp from nothing highlighted goes to the last suggestion', () => {
    render(<Harness />);
    fireEvent.focus(input());
    fireEvent.keyDown(input(), { key: 'ArrowUp' });
    expect(input().getAttribute('aria-activedescendant')).toMatch(/-opt-2$/);
  });

  it('Enter never replaces what is already there: a field holding the second suggestion keeps it (review of #614)', () => {
    const changes: string[] = [];
    render(<Harness initial="claude-sonnet-5-5" onChange={(v) => changes.push(v)} />);
    fireEvent.focus(input());
    expect(screen.queryByRole('listbox')).not.toBeNull();
    fireEvent.keyDown(input(), { key: 'Enter' });
    expect(input().value).toBe('claude-sonnet-5-5');
    expect(changes).toEqual([]);
    expect(screen.queryByRole('listbox')).toBeNull(); // Enter just closes the list
  });

  it('Enter keeps a typed exact id and a typed prefix as they are', () => {
    render(<Harness />);
    fireEvent.focus(input());
    fireEvent.change(input(), { target: { value: 'claude-opus-5-5' } });
    fireEvent.keyDown(input(), { key: 'Enter' });
    expect(input().value).toBe('claude-opus-5-5');

    fireEvent.change(input(), { target: { value: 'claude-sonnet' } });
    fireEvent.keyDown(input(), { key: 'Enter' });
    expect(input().value).toBe('claude-sonnet'); // not resolved to a suggestion
  });

  it('hovering a suggestion highlights it, and Enter then picks it', () => {
    render(<Harness />);
    fireEvent.focus(input());
    fireEvent.mouseEnter(screen.getByText('claude-opus-5-5'));
    fireEvent.keyDown(input(), { key: 'Enter' });
    expect(input().value).toBe('claude-opus-5-5');
  });

  it('marks the chosen model, and closes on a press outside', () => {
    render(<Harness initial="claude-sonnet-5-5" />);
    fireEvent.focus(input());
    const chosen = screen.getAllByRole('option').find((o) => o.getAttribute('aria-selected') === 'true');
    expect(chosen?.textContent).toBe('claude-sonnet-5-5');
    expect(options()).toEqual(MODELS); // a value that is already a suggestion shows them all
    fireEvent.pointerDown(document.body);
    expect(screen.queryByRole('listbox')).toBeNull();
  });
});

describe('filterModels', () => {
  it('shows everything for an empty field or an exact match, and filters otherwise (case-insensitive)', () => {
    expect(filterModels(MODELS, '')).toEqual(MODELS);
    expect(filterModels(MODELS, 'claude-opus-5-5')).toEqual(MODELS);
    expect(filterModels(MODELS, 'HAIKU')).toEqual(['claude-haiku-5-5']);
    expect(filterModels(MODELS, 'gpt')).toEqual([]);
  });
});
