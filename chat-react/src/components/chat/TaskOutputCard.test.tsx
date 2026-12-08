/**
 * The card a finished turn shows for the pages and posts it produced.
 *
 * A page build used to end with inline prose links ("Edit in Elementor ·
 * Screenshot"), easy to miss and naming nothing. The card is read from the
 * tool results: each page or post gets its title, its type and an Open button
 * that opens a new tab, plus Edit in Elementor when the turn built it there.
 */

import * as React from 'react';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import type { ToolUse } from '../../types';
import { TaskOutputCard, taskOutputs } from './TaskOutputCard';

let n = 0;
const tool = (name: string, input: Record<string, unknown>, result: unknown, over: Partial<ToolUse> = {}): ToolUse => ({
  id: `t${++n}`, name: `mcp__wp-mcp__${name}`, displayName: name, input, status: 'success',
  result: typeof result === 'string' ? result : JSON.stringify(result), ...over,
});

beforeEach(() => {
  (window as unknown as { wposConfig: { adminUrl: string } }).wposConfig = { adminUrl: 'https://site.test/wp-admin/' };
});
afterEach(cleanup);

describe('taskOutputs', () => {
  it('lists a created page with its title, url and type', () => {
    const out = taskOutputs([tool('create_page', { title: 'Home' }, { page_id: 12, url: 'https://site.test/home/', title: 'WPKoi page' })]);
    expect(out).toEqual([{ key: '12', postId: '12', title: 'WPKoi page', url: 'https://site.test/home/', kind: 'Page', elementor: false }]);
  });

  it('lists a post as a post', () => {
    const out = taskOutputs([tool('wp_create_post', {}, { post_id: 5, url: 'https://site.test/news/', title: 'News' })]);
    expect(out[0].kind).toBe('Post');
  });

  it('merges repeated writes to one page and keeps the latest title', () => {
    const out = taskOutputs([
      tool('create_page', {}, { page_id: 12, url: 'https://site.test/draft/', title: 'Draft' }),
      tool('update_page', { page_id: 12 }, { id: 12, url: 'https://site.test/home/?_t=123', title: 'Final' }),
    ]);
    expect(out).toHaveLength(1);
    expect(out[0]).toMatchObject({ title: 'Final', url: 'https://site.test/home/' });
  });

  it('marks a page Elementor when the turn edited its elements', () => {
    const out = taskOutputs([
      tool('create_page', {}, { page_id: 12, url: 'https://site.test/home/', title: 'Home' }),
      tool('add_element', { page_id: 12 }, { ok: true }),
    ]);
    expect(out[0].elementor).toBe(true);
  });

  it('ignores failed, running and read-only calls, and results without a url', () => {
    const out = taskOutputs([
      tool('create_page', {}, { page_id: 1, url: 'https://site.test/a/' }, { status: 'error', isError: true }),
      tool('create_page', {}, { page_id: 2, url: 'https://site.test/b/' }, { status: 'running' }),
      tool('get_page', { page_id: 3 }, { id: 3, url: 'https://site.test/c/' }),
      tool('create_page', {}, 'not json'),
      tool('update_page', {}, { id: 4 }),
    ]);
    expect(out).toEqual([]);
  });
});

describe('TaskOutputCard', () => {
  it('renders nothing when the turn produced no page', () => {
    const { container } = render(<TaskOutputCard tools={[]} />);
    expect(container.firstChild).toBeNull();
  });

  it('shows the title, type and an Open link to a new tab, plus Edit in Elementor', () => {
    render(<TaskOutputCard tools={[
      tool('create_page', {}, { page_id: 12, url: 'https://site.test/home/', title: 'WPKoi page' }),
      tool('add_element', { page_id: 12 }, { ok: true }),
    ]} />);
    expect(screen.getByText('WPKoi page')).toBeTruthy();
    expect(screen.getByText('WordPress Page')).toBeTruthy();
    const open = screen.getByRole('link', { name: /open wpkoi page/i });
    expect(open.getAttribute('href')).toBe('https://site.test/home/');
    expect(open.getAttribute('target')).toBe('_blank');
    expect(screen.getByRole('link', { name: 'Edit in Elementor' }).getAttribute('href'))
      .toBe('https://site.test/wp-admin/post.php?post=12&action=elementor');
  });
});

describe('the card actions after a click', () => {
  const card = () => render(<TaskOutputCard tools={[
    tool('create_page', {}, { page_id: 12, url: 'https://site.test/home/', title: 'WPKoi page' }),
    tool('add_element', { page_id: 12 }, { ok: true }),
  ]} />);
  /** A click on a target=_blank link would navigate; swallow it, the focus behaviour is what is under test. */
  const inert = (el: HTMLElement) => el.addEventListener('click', (e) => e.preventDefault());

  it('both actions carry the scoped class that keeps the edge still on click', () => {
    card();
    expect(screen.getByRole('link', { name: 'Edit in Elementor' }).classList.contains('ewb-task-link')).toBe(true);
    expect(screen.getByRole('link', { name: /open wpkoi page/i }).classList.contains('ewb-task-link')).toBe(true);
  });

  for (const [label, name] of [['Edit in Elementor', 'Edit in Elementor'], ['Open', /open wpkoi page/i]] as const) {
    it(`${label}: a mouse click lets go of focus, so no ring is left when you come back from the new tab`, () => {
      card();
      const link = screen.getByRole('link', { name });
      inert(link);
      link.focus();
      expect(document.activeElement).toBe(link);
      fireEvent.click(link, { detail: 1 });
      expect(document.activeElement).not.toBe(link);
    });

    it(`${label}: keyboard activation keeps focus (and so its focus cue)`, () => {
      card();
      const link = screen.getByRole('link', { name });
      inert(link);
      link.focus();
      fireEvent.click(link, { detail: 0 });
      expect(document.activeElement).toBe(link);
    });
  }
});

describe('TaskOutputCard layout', () => {
  const pages = (n: number) => Array.from({ length: n }, (_, i) =>
    tool('create_page', {}, { page_id: 100 + i, url: `https://site.test/p${i}/`, title: `Page ${i}` }));

  it('keeps up to three pages as a list', () => {
    const { container } = render(<TaskOutputCard tools={pages(3)} />);
    expect(container.querySelector('section')?.getAttribute('data-layout')).toBe('list');
  });

  it('shows more than three pages as a grid of three columns', () => {
    const { container } = render(<TaskOutputCard tools={pages(4)} />);
    const section = container.querySelector('section')!;
    expect(section.getAttribute('data-layout')).toBe('grid');
    expect(section.classList.contains('grid-cols-3')).toBe(true);
    expect(screen.getAllByRole('link', { name: /^open /i })).toHaveLength(4);
  });
});
