import React from 'react';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { ModelPicker } from './ChatInput';

afterEach(() => { cleanup(); vi.restoreAllMocks(); });

describe('provider picker', () => {
  it('offers both providers using server capabilities and sends the chosen model', () => {
    const setModel = vi.fn();
    render(<ModelPicker model="codex" choices={['codex','sonnet','opus']} setModel={setModel} isOpen setIsOpen={vi.fn()} />);
    expect(screen.getByText('Claude Balanced')).toBeTruthy();
    fireEvent.click(screen.getByText('Claude Expert'));
    expect(setModel).toHaveBeenCalledWith('opus');
  });
  it('supports keyboard selection and explains a queued change', () => {
    const setModel = vi.fn();
    render(<ModelPicker model="sonnet" pending choices={['codex','sonnet','opus']} setModel={setModel} isOpen setIsOpen={vi.fn()} />);
    expect(screen.getByText('Next reply')).toBeTruthy();
    const row=screen.getAllByText('Codex')[0].closest('[role="button"]');
    fireEvent.keyDown(row!,{key:'Enter'});
    expect(setModel).toHaveBeenCalledWith('codex');
  });
  it('retains a read-only Codex label on backends without switching support', () => {
    render(<ModelPicker model="codex" setModel={vi.fn()} isOpen setIsOpen={vi.fn()} />);
    expect(screen.queryByText('Claude Balanced')).toBeNull();
    expect(screen.queryByRole('button')).toBeNull();
  });
  it('does not offer Codex when the server only allows Claude', () => {
    render(<ModelPicker model="sonnet" choices={['sonnet','opus']} setModel={vi.fn()} isOpen setIsOpen={vi.fn()} />);
    expect(screen.queryByText('Codex')).toBeNull();
  });
});


it('lists supported Codex models and queues a model change for the next reply', () => {
  const setModel=vi.fn();
  render(<ModelPicker model="gpt-6-astra" pending choices={['gpt-6-astra','gpt-6.1-sol','gpt-6-luna','sonnet','opus']} setModel={setModel} isOpen setIsOpen={vi.fn()} />);
  expect(screen.getByText('Codex 6.1 Sol')).toBeTruthy();
  expect(screen.getByText('Next reply')).toBeTruthy();
  fireEvent.click(screen.getByText('Codex Luna'));
  expect(setModel).toHaveBeenCalledWith('gpt-6-luna');
});

it('does not offer a model absent from the account catalog', () => {
  render(<ModelPicker model="gpt-6-astra" choices={['gpt-6-astra','gpt-6-luna','sonnet','opus']} setModel={vi.fn()} isOpen setIsOpen={vi.fn()} />);
  expect(screen.queryByText('Codex 6.1 Sol')).toBeNull();
});

it('shows an unknown server model as unavailable without marking a known row current', () => {
  const setModel = vi.fn();
  render(<ModelPicker model="sonnet" unavailable choices={['sonnet','opus']} setModel={setModel} isOpen setIsOpen={vi.fn()} />);
  expect(screen.getByText('Model unavailable')).toBeTruthy();
  // No row carries the "current" check mark for a model we can't name.
  expect(document.querySelector('.lucide-check')).toBeNull();
  fireEvent.click(screen.getByText('Claude Expert'));
  expect(setModel).toHaveBeenCalledWith('opus');
});

it('is read-only when none of the server choices are known to this build', () => {
  render(<ModelPicker model="sonnet" unavailable choices={[]} setModel={vi.fn()} isOpen setIsOpen={vi.fn()} />);
  expect(screen.getByText('Model unavailable')).toBeTruthy();
  expect(screen.queryByRole('button')).toBeNull();
});


describe('model picker layout regressions', () => {
  const choices = ['gpt-6-astra', 'gpt-6.1-sol', 'gpt-6-luna', 'sonnet', 'opus'] as const;
  function open(width: number, right: number) {
    vi.spyOn(window, 'innerWidth', 'get').mockReturnValue(width);
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockReturnValue({ top: 500, right } as DOMRect);
    render(<ModelPicker model="gpt-6.1-sol" choices={[...choices]} setModel={vi.fn()} isOpen setIsOpen={vi.fn()} />);
    return screen.getByRole('group', { name: 'AI models' });
  }
  it.each([[240, 230, 224, 8], [1024, 20, 236, 8], [1024, 1100, 236, 780]])(
    'keeps the menu inside a %ipx viewport with trigger at %i', (viewport, right, width, left) => {
      const menu = open(viewport, right);
      expect(menu.style.width).toBe(`${width}px`);
      expect(menu.style.left).toBe(`${left}px`);
      expect(left + width).toBeLessThanOrEqual(viewport - 8);
    },
  );
  it('opens downward under the selector when it fits, like the + menu (centred new-task composer)', () => {
    vi.spyOn(window, 'innerWidth', 'get').mockReturnValue(1024);
    vi.spyOn(window, 'innerHeight', 'get').mockReturnValue(900);
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockReturnValue({ top: 400, bottom: 430, right: 900 } as DOMRect);
    render(<ModelPicker model="sonnet" choices={['sonnet', 'opus']} setModel={vi.fn()} isOpen setIsOpen={vi.fn()} />);
    const menu = screen.getByRole('group', { name: 'AI models' });
    expect(menu.style.top).toBe('438px');
    expect(menu.style.bottom).toBe('');
  });
  it('still opens downward on a short new-task screen, scrolling inside the space below', () => {
    vi.spyOn(window, 'innerWidth', 'get').mockReturnValue(1500);
    vi.spyOn(window, 'innerHeight', 'get').mockReturnValue(702);
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockReturnValue({ top: 475, bottom: 515, right: 1130 } as DOMRect);
    render(<ModelPicker model="opus" choices={['sonnet', 'opus']} setModel={vi.fn()} isOpen setIsOpen={vi.fn()} />);
    const menu = screen.getByRole('group', { name: 'AI models' });
    expect(menu.style.top).toBe('523px');
    expect(menu.style.maxHeight).toBe('171px');
  });
  it('opens upward when the composer is pinned to the bottom of the panel', () => {
    vi.spyOn(window, 'innerWidth', 'get').mockReturnValue(1024);
    vi.spyOn(window, 'innerHeight', 'get').mockReturnValue(900);
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockReturnValue({ top: 840, bottom: 870, right: 900 } as DOMRect);
    render(<ModelPicker model="sonnet" choices={['sonnet', 'opus']} setModel={vi.fn()} isOpen setIsOpen={vi.fn()} />);
    const menu = screen.getByRole('group', { name: 'AI models' });
    expect(menu.style.bottom).toBe('68px');
    expect(menu.style.top).toBe('');
  });
  it('repositions when the viewport shrinks while open', () => {
    const menu = open(1024, 900);
    vi.spyOn(window, 'innerWidth', 'get').mockReturnValue(220);
    fireEvent(window, new Event('resize'));
    expect(menu.style.width).toBe('204px');
    expect(menu.style.left).toBe('8px');
  });
  it('has no footer hint and preserves wrapping and checkmark space', () => {
    const menu = open(240, 230);
    // The footer ("Next reply · same chat history" / "Credit usage varies…") was removed on request.
    expect(screen.queryByText(/Credit usage varies/)).toBeNull();
    expect(screen.queryByText(/same chat history/)).toBeNull();
    const rows = menu.querySelectorAll('[role="button"]');
    expect(rows).toHaveLength(5);
    for (const row of rows) {
      expect(row.classList.contains('shrink-0')).toBe(true);
      const description = row.querySelector('div > span:last-child')!;
      expect(description.classList.contains('whitespace-nowrap')).toBe(false);
      const checkColumn = row.querySelector(':scope > span[aria-hidden="true"]');
      expect(checkColumn?.classList.contains('w-[16px]')).toBe(true);
      expect(checkColumn?.classList.contains('shrink-0')).toBe(true);
    }
    expect(menu.querySelectorAll('.lucide-check')).toHaveLength(1);
  });
  it('retains the divider in the legacy Expert/Balanced menu', () => {
    render(<ModelPicker model="sonnet" setModel={vi.fn()} isOpen setIsOpen={vi.fn()} />);
    expect(screen.getByRole('group', { name: 'AI models' }).querySelectorAll('.h-px')).toHaveLength(1);
  });
  it('uses the same compact size for read-only states', () => {
    const { rerender } = render(<ModelPicker model="codex" setModel={vi.fn()} isOpen={false} setIsOpen={vi.fn()} />);
    expect(screen.getByText('Codex').classList.contains('text-[14px]')).toBe(true);
    rerender(<ModelPicker model="sonnet" unavailable choices={[]} setModel={vi.fn()} isOpen={false} setIsOpen={vi.fn()} />);
    expect(screen.getByText('Model unavailable').classList.contains('text-[14px]')).toBe(true);
  });
});

it('shows a neutral loading label, never Claude, before the backend names the agent', () => {
  render(<ModelPicker model="sonnet" ready={false} setModel={vi.fn()} isOpen setIsOpen={vi.fn()} />);
  expect(screen.getByText('Loading…')).toBeTruthy();
  expect(screen.queryByText(/Balanced|Expert|Claude/)).toBeNull();
  expect(screen.queryByRole('button')).toBeNull();
});

describe('thinking effort next to the model (#1629)', () => {
  const levels = ['low', 'medium', 'high', 'max'] as const;
  it('shows the effort with the model, e.g. "Claude Expert · High"', () => {
    render(<ModelPicker model="opus" choices={['sonnet','opus']} effort="high" effortLevels={[...levels]} setEffort={vi.fn()} setModel={vi.fn()} isOpen={false} setIsOpen={vi.fn()} />);
    expect(screen.getByText('Claude Expert · High')).toBeTruthy();
  });
  it('offers each level with a speed and credit hint, and sends the pick', () => {
    const setEffort = vi.fn(), setIsOpen = vi.fn();
    render(<ModelPicker model="sonnet" choices={['sonnet','opus']} effort="medium" effortLevels={[...levels]} setEffort={setEffort} setModel={vi.fn()} isOpen setIsOpen={setIsOpen} />);
    expect(screen.getByRole('group', { name: 'Thinking effort' })).toBeTruthy();
    // The selected level's hint shows under the row; every level carries its own as a tooltip.
    expect(screen.getByText('Balanced speed and credits')).toBeTruthy();
    expect(screen.getByText('Max').closest('[role="button"]')!.getAttribute('title')).toBe('Deepest thinking, slowest, most credits');
    expect(screen.getByText('Medium').closest('[role="button"]')!.getAttribute('aria-pressed')).toBe('true');
    fireEvent.click(screen.getByText('Max'));
    expect(setEffort).toHaveBeenCalledWith('max');
    expect(setIsOpen).toHaveBeenCalledWith(false);
    fireEvent.keyDown(screen.getByText('Low').closest('[role="button"]')!, { key: 'Enter' });
    expect(setEffort).toHaveBeenCalledWith('low');
  });
  it('only offers the levels the model accepts', () => {
    render(<ModelPicker model="sonnet" choices={['sonnet','opus']} effort="low" effortLevels={['low','medium','high']} setEffort={vi.fn()} setModel={vi.fn()} isOpen setIsOpen={vi.fn()} />);
    expect(screen.queryByText('Max')).toBeNull();
    expect(screen.getByText('High')).toBeTruthy();
  });
  it('keeps the effort control, disabled with a note, for a model without effort such as Codex', () => {
    const setEffort = vi.fn();
    render(<ModelPicker model="gpt-6-astra" choices={['gpt-6-astra','sonnet','opus']} effort={null} effortLevels={[]} setEffort={setEffort} setModel={vi.fn()} isOpen setIsOpen={vi.fn()} />);
    expect(screen.getByRole('group', { name: 'Thinking effort' }).getAttribute('aria-disabled')).toBe('true');
    expect(screen.getByText("Thinking effort isn't available for Codex models")).toBeTruthy();
    fireEvent.click(screen.getByText('High'));
    expect(setEffort).not.toHaveBeenCalled();
    expect(screen.getAllByText('Codex Astra')[0].textContent).toBe('Codex Astra');
  });
  it('never labels an unavailable model with an effort', () => {
    render(<ModelPicker model="sonnet" unavailable choices={['sonnet','opus']} effort="high" effortLevels={[...levels]} setEffort={vi.fn()} setModel={vi.fn()} isOpen setIsOpen={vi.fn()} />);
    expect(screen.getByText('Model unavailable')).toBeTruthy();
    expect(screen.queryByRole('group', { name: 'Thinking effort' })).toBeNull();
  });
});
