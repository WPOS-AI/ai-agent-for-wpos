import { afterEach, describe, it, expect, vi } from 'vitest';
import { cleanup, render, screen, fireEvent } from '@testing-library/react';

/**
 * Files → Code: a file's preview card opens on CLICK, the same as every other
 * list in Files.
 *
 * It used to open on hover, so moving the pointer down the list flashed a card
 * over each row it crossed, and a click on the row skipped the preview and
 * opened the file outright. Now the click previews and the card's Open file is
 * what opens it.
 */
const openCodeFile = vi.fn();

vi.mock('../../context/ChatContext', () => ({
  useChat: () => ({ openCodeFile }),
}));
vi.mock('../../hooks/usePageSource', () => ({
  usePageSource: () => ({ loading: false, error: null, css: 'a{}', js: 'x()' }),
}));
vi.mock('../../hooks/useSiteCodeFiles', async (importOriginal) => ({
  ...(await importOriginal<typeof import('../../hooks/useSiteCodeFiles')>()),
  loadCodeSource: () => Promise.resolve('<p>hello</p>'),
}));

import { SiteCodeList } from './SiteCodeList';
import type { CodeEntry } from '../../hooks/useSiteCodeFiles';

afterEach(() => { cleanup(); openCodeFile.mockClear(); });

const entry = {
  id: 'page-1',
  name: 'login.html',
  detail: '/login/',
  kind: 'Page',
  ref: { source: 'page', id: 1, url: 'http://site.test/login/' },
  language: 'html',
  ext: 'HTML',
} as unknown as CodeEntry;

function setup() {
  render(<SiteCodeList entries={[entry]} loading={false} query="" />);
  // A page lists its three files once it is expanded.
  fireEvent.click(screen.getByText('login.html'));
}

/* An open card repeats the file name as its title, and it renders inside its
   row, so the first match is always the row's own label. */
const row = (name: string) => screen.getAllByText(name)[0].closest('[role="button"]') as HTMLElement;
const openCards = () => screen.queryAllByText('Open file');

describe('SiteCodeList preview', () => {
  it('does not open on hover any more', () => {
    setup();
    fireEvent.mouseEnter(row('login.css'));
    expect(openCards()).toHaveLength(0);
  });

  it('opens on click, and a click previews rather than opening the file', () => {
    setup();
    fireEvent.click(row('login.css'));
    expect(openCards()).toHaveLength(1);
    expect(openCodeFile).not.toHaveBeenCalled();
  });

  it('closes when the same file is clicked again, and swaps to another file', () => {
    setup();
    fireEvent.click(row('login.css'));
    fireEvent.click(row('login.css'));
    expect(openCards()).toHaveLength(0);

    fireEvent.click(row('login.css'));
    fireEvent.click(row('login.js'));
    // Only ever one card up.
    expect(openCards()).toHaveLength(1);
  });

  it('closes on a click elsewhere, and on Escape', () => {
    setup();
    fireEvent.click(row('login.css'));
    fireEvent.click(document.body);
    expect(openCards()).toHaveLength(0);

    fireEvent.click(row('login.css'));
    fireEvent.keyDown(document, { key: 'Escape' });
    expect(openCards()).toHaveLength(0);
  });

  it('stays open when the card itself is clicked', () => {
    setup();
    fireEvent.click(row('login.css'));
    fireEvent.click(screen.getByText('Open file').parentElement!.parentElement!);
    expect(openCards()).toHaveLength(1);
  });

  it("opens the file from the card's Open file", () => {
    setup();
    fireEvent.click(row('login.js'));
    fireEvent.click(screen.getByText('Open file'));
    expect(openCodeFile).toHaveBeenCalledWith(expect.objectContaining({ name: 'login.html', lang: 'js' }));
  });

  it('opens from the keyboard too', () => {
    setup();
    fireEvent.keyDown(row('login.css'), { key: 'Enter' });
    expect(openCards()).toHaveLength(1);
  });
});

describe('Files → Code count follows the search', () => {
  it('filterCodeEntries is the filter the list renders, so the nav count matches the rows', async () => {
    const { filterCodeEntries } = await import('./SiteCodeList');
    const sample = { ...entry, id: 'page-2', name: 'sample-page.html', detail: '/sample-page/' } as CodeEntry;
    const all = [entry, sample];
    expect(filterCodeEntries(all, '').length).toBe(2);
    expect(filterCodeEntries(all, 'sample').map((e) => e.name)).toEqual(['sample-page.html']);
    render(<SiteCodeList entries={all} loading={false} query="sample" />);
    expect(screen.queryByText('login.html')).toBeNull();
    expect(screen.getAllByText(/sample-page/).length).toBeGreaterThan(0);
  });
});
