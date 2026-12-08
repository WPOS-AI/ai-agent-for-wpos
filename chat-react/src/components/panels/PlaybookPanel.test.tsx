/**
 * The Playbook panel.
 *
 * Every button the owner presses must reach the right write route, and the
 * panel must then show what the server saved, not what was clicked. A refused
 * change says so and leaves the screen as it was; a change that raced with
 * another edit refreshes from the server. The design preview never writes.
 */

import * as React from 'react';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { PlaybookData } from '../../types/playbook';

const api = vi.hoisted(() => ({
  get: vi.fn(),
  addEntry: vi.fn(),
  updateEntry: vi.fn(),
  retireEntry: vi.fn(),
  confirmEntry: vi.fn(),
  dismissEntry: vi.fn(),
  replaceEntry: vi.fn(),
  acceptInbox: vi.fn(),
  dismissInbox: vi.fn(),
  resolveChallenge: vi.fn(),
  promoteBranch: vi.fn(),
}));

vi.mock('../../services/api', async (importOriginal) => {
  const real = await importOriginal<typeof import('../../services/api')>();
  return { ...real, playbookApi: api };
});

import { PlaybookPanel, RETIRE_ASK_MS } from './PlaybookPanel';
import globalsCss from '../../styles/globals.css?raw';
import { ApiError } from '../../services/api';
import { chatInputBus } from '../../services/chatInputBus';
import { playbookStore } from '../../services/playbookStore';

const base = (): PlaybookData => ({
  site: 'Harborline', identity: 'Coffee roaster', owner: 'Studio', state: 'active',
  chapters: [
    { id: 'brand', name: 'Brand', blurb: 'Colors, type, voice' },
    { id: 'components', name: 'Components', blurb: 'Reusable patterns' },
    { id: 'decisions', name: 'Decisions', blurb: 'Calls made' },
  ],
  entries: [
    { id: 'brand-type', ch: 'brand', text: 'Headings use Fraunces.', source: 'user', conf: 'high', kind: 'constraint', scope: ['global'], status: 'active' },
    { id: 'guess-font', ch: 'brand', text: 'Body looks like Inter.', source: 'agent', conf: 'low', kind: 'observation', scope: ['global'], status: 'active', provisional: true },
    { id: 'no-carousel', ch: 'components', text: 'No carousels.', source: 'user', conf: 'high', kind: 'constraint', scope: ['home'], status: 'active' },
  ],
  branches: [
    { id: 'wholesale', name: 'Wholesale', blurb: 'B2B line', entries: [
      { id: 'whl-goal', text: 'Land 10 cafes.', source: 'user', conf: 'high', kind: 'default', status: 'active' },
    ] },
  ],
  journal: [],
  inbox: [
    { id: 'prop-coldbrew', type: 'add', target: 'decisions', text: 'Lock the cold-brew launch into Decisions?', fact: 'Cold brew launches this fall.', source: 'agent', kind: 'default' },
    { id: 'chal-carousel', type: 'challenge', targetId: 'no-carousel', text: 'Allow a logo strip on wholesale pages?', source: 'agent' },
  ],
  recentlyLearned: [],
  lastChange: null,
});

/** What the server answers after a write: the base playbook, changed. */
const saved = (change: (d: PlaybookData) => void) => { const d = base(); change(d); return Promise.resolve({ playbook: d }); };
const entryCard = (id: string) => within(document.getElementById(`pb-ent-${id}`) as HTMLElement);
/** Retire asks once more before it happens: the trash, then "Retire". */
const retire = (id: string) => {
  fireEvent.click(entryCard(id).getByLabelText('Retire (kept in history)'));
  fireEvent.click(entryCard(id).getByRole('button', { name: /^Retire$/ }));
};

beforeEach(() => {
  playbookStore.reset();
  Object.values(api).forEach(fn => fn.mockReset());
  api.get.mockImplementation(() => Promise.resolve({ playbook: base() }));
});
afterEach(cleanup);

async function renderLoaded() {
  render(<PlaybookPanel />);
  await screen.findByText('Headings use Fraunces.');
}

describe('PlaybookPanel', () => {
  it('retiring an entry saves it and draws the retired entry the server returned', async () => {
    api.retireEntry.mockImplementation(() => saved(d => { d.entries[0].status = 'archived'; }));
    await renderLoaded();
    retire('brand-type');
    expect(api.retireEntry).toHaveBeenCalledWith('brand-type');
    expect(await screen.findByText(/1 retired or replaced/)).toBeTruthy();
  });

  it('pinning sends pinned: true and the entry shows as always remembered', async () => {
    api.updateEntry.mockImplementation(() => saved(d => { d.entries[0].pinned = true; }));
    await renderLoaded();
    fireEvent.click(entryCard('brand-type').getByLabelText('Always remember this'));
    expect(api.updateEntry).toHaveBeenCalledWith('brand-type', { pinned: true });
    await waitFor(() => expect(entryCard('brand-type').getByLabelText('Stop always remembering this')).toBeTruthy());
  });

  it('editing a settled entry updates its text; editing a guess confirms it', async () => {
    // Discovered guesses are only on screen while the site is being imported.
    api.get.mockImplementation(() => Promise.resolve({ playbook: { ...base(), state: 'import' } }));
    api.updateEntry.mockImplementation(() => saved(d => { d.state = 'import'; d.entries[0].text = 'Headings use Fraunces 600.'; }));
    await renderLoaded();

    fireEvent.click(entryCard('brand-type').getByLabelText('Edit memory'));
    fireEvent.change(screen.getByLabelText('Edit memory text'), { target: { value: 'Headings use Fraunces 600.' } });
    fireEvent.click(screen.getByText('Save'));
    expect(api.updateEntry).toHaveBeenCalledWith('brand-type', { text: 'Headings use Fraunces 600.' });
    expect(await screen.findByText('Headings use Fraunces 600.')).toBeTruthy();

    fireEvent.click(entryCard('guess-font').getByText('Edit'));
    fireEvent.change(screen.getByLabelText('Edit memory text'), { target: { value: 'Body is Inter.' } });
    fireEvent.click(screen.getByText('Save'));
    // One write: new text confirms a guess in place, and the strength rides along.
    await waitFor(() => expect(api.updateEntry).toHaveBeenCalledWith('guess-font', { text: 'Body is Inter.', kind: 'default' }));
    expect(api.confirmEntry).not.toHaveBeenCalled();
  });

  it('confirm and "Not right" on a discovered fact reach their routes', async () => {
    // A guess the agent suggested a strength for confirms through POST /confirm.
    api.get.mockImplementation(() => Promise.resolve({ playbook: { ...base(), state: 'import', entries: base().entries.map(e => e.id === 'guess-font' ? { ...e, suggestKind: 'default' as const } : e) } }));
    // The server leaves the guess unanswered here so both buttons stay on screen.
    api.confirmEntry.mockImplementation(() => saved(d => { d.state = 'import'; d.entries[1].suggestKind = 'default'; }));
    api.dismissEntry.mockImplementation(() => saved(d => { d.state = 'import'; }));
    await renderLoaded();
    fireEvent.click(entryCard('guess-font').getByText('Confirm'));
    expect(api.confirmEntry).toHaveBeenCalledWith('guess-font');
    expect(api.updateEntry).not.toHaveBeenCalled();
    await waitFor(() => expect(api.get).toHaveBeenCalledTimes(1));
    fireEvent.click(entryCard('guess-font').getByText('Not right'));
    await waitFor(() => expect(api.dismissEntry).toHaveBeenCalledWith('guess-font'));
  });

  it('inbox: accept, dismiss, allow an exception and keep a rule each reach their route', async () => {
    api.acceptInbox.mockImplementation(() => saved(d => {
      d.inbox = d.inbox.filter(x => x.id !== 'prop-coldbrew');
      d.entries.push({ id: 'dec-1', ch: 'decisions', text: 'Cold brew launches this fall.', source: 'agent', conf: 'med', kind: 'default', status: 'active' });
    }));
    await renderLoaded();
    fireEvent.click(screen.getByText('Add to Decisions'));
    expect(api.acceptInbox).toHaveBeenCalledWith('prop-coldbrew');
    expect(await screen.findByText('Cold brew launches this fall.')).toBeTruthy();

    for (const [label, call, args] of [
      ['Allow exception', api.resolveChallenge, ['chal-carousel', 'exception']],
      ['Keep the rule', api.resolveChallenge, ['chal-carousel', 'keep']],
      ['Dismiss', api.dismissInbox, ['prop-coldbrew']],
    ] as const) {
      cleanup();
      call.mockReset();
      call.mockImplementation(() => saved(() => {}));
      await renderLoaded();
      fireEvent.click(screen.getByText(label));
      expect(call).toHaveBeenCalledWith(...args);
    }
  });

  it('a proposal that replaces a rule says so, and accepting shows the old one retired', async () => {
    const replacing = () => {
      const d = base();
      d.inbox = [{ id: 'prop-type', type: 'add', target: 'brand', text: 'Switch headings to Inter?', fact: 'Headings use Inter.', source: 'agent', replaces: 'brand-type' }];
      return d;
    };
    api.get.mockImplementation(() => Promise.resolve({ playbook: replacing() }));
    api.acceptInbox.mockImplementation(() => {
      const d = replacing();
      d.inbox = [];
      d.entries[0].status = 'superseded';
      d.entries.push({ id: 'brand-inter', ch: 'brand', text: 'Headings use Inter.', source: 'agent', conf: 'med', kind: 'default', status: 'active', supersedes: 'brand-type' });
      return Promise.resolve({ playbook: d });
    });
    render(<PlaybookPanel />);
    await screen.findByText('Switch headings to Inter?');
    expect(screen.getByText(/Accepting retires it and keeps it in history/).textContent).toMatch(/Replaces Headings use Fraunces\./);
    fireEvent.click(screen.getByText('Add to Brand'));
    expect(api.acceptInbox).toHaveBeenCalledWith('prop-type');
    await waitFor(() => expect(entryCard('brand-inter').getByText('replaced an earlier rule')).toBeTruthy());
    expect(screen.getByText(/1 retired or replaced/)).toBeTruthy();
  });

  it('promoting a branch reaches its route', async () => {
    api.promoteBranch.mockImplementation(() => saved(() => {}));
    await renderLoaded();
    fireEvent.click(screen.getByText(/Make permanent/));
    expect(api.promoteBranch).toHaveBeenCalledWith('wholesale');
  });

  it('a refused change says so and leaves the screen as it was', async () => {
    api.retireEntry.mockRejectedValue(new ApiError('API request failed', 400));
    await renderLoaded();
    retire('brand-type');
    expect((await screen.findByRole('alert')).textContent).toMatch(/could not be saved/);
    expect(screen.queryByText(/retired or replaced/)).toBeNull();
    expect(api.get).toHaveBeenCalledTimes(1);
  });

  it('a failed edit keeps the editor open with the owner\'s text', async () => {
    api.updateEntry.mockRejectedValue(new ApiError('API request failed', 503));
    await renderLoaded();
    fireEvent.click(entryCard('brand-type').getByLabelText('Edit memory'));
    fireEvent.change(screen.getByLabelText('Edit memory text'), { target: { value: 'Keep me.' } });
    fireEvent.click(screen.getByText('Save'));
    expect((await screen.findByRole('alert')).textContent).toMatch(/workspace is unavailable/);
    expect((screen.getByLabelText('Edit memory text') as HTMLTextAreaElement).value).toBe('Keep me.');
  });

  it('a change that raced another edit refreshes from the server', async () => {
    api.retireEntry.mockRejectedValue(new ApiError('API request failed', 409));
    await renderLoaded();
    retire('brand-type');
    expect((await screen.findByRole('alert')).textContent).toMatch(/has been refreshed/);
    await waitFor(() => expect(api.get).toHaveBeenCalledTimes(2));
  });

  it('when the Playbook is switched off it says so plainly', async () => {
    api.get.mockRejectedValue(new ApiError('API request failed', 404));
    render(<PlaybookPanel />);
    expect(await screen.findByText('The Playbook is not switched on for this site yet.')).toBeTruthy();
  });

  it('an open panel shows what the agent proposes without being closed and reopened', async () => {
    await renderLoaded();
    expect(screen.queryByText('Buttons are pill-shaped.')).toBeNull();
    // An agent turn ends; its chat card refreshes the shared Playbook.
    api.get.mockImplementation(() => Promise.resolve({ playbook: { ...base(), inbox: [
      ...base().inbox,
      { id: 'prop-new', type: 'add', target: 'brand', text: 'Buttons are pill-shaped.', fact: 'Buttons are pill-shaped.', source: 'agent' },
    ] } }));
    await act(() => playbookStore.refresh());
    expect(await screen.findByText('Buttons are pill-shaped.')).toBeTruthy();
  });

  it('reopening the tab shows the last copy at once and refreshes it', async () => {
    const first = render(<PlaybookPanel />);
    await screen.findByText('Headings use Fraunces.');
    first.unmount();
    let answer!: (v: unknown) => void;
    api.get.mockReturnValue(new Promise(r => { answer = r; }));
    render(<PlaybookPanel />);
    expect(screen.getByText('Headings use Fraunces.')).toBeTruthy(); // no loading screen
    expect(api.get).toHaveBeenCalledTimes(2);
    await act(async () => { answer({ playbook: { ...base(), entries: [...base().entries, { id: 'n', ch: 'brand', text: 'Fresh fact.', source: 'user', conf: 'high', kind: 'default', status: 'active' }] } }); });
    fireEvent.click(screen.getByText('Brand'));
    expect(await screen.findByText('Fresh fact.')).toBeTruthy();
  });

  it('adding a fact by hand saves it with the chosen kind and shows the saved entry', async () => {
    api.addEntry.mockImplementation(() => saved(d => {
      d.entries.push({ id: 'brand-new', ch: 'brand', text: 'Buttons are pill-shaped.', source: 'user', conf: 'high', kind: 'constraint', status: 'active' });
    }));
    await renderLoaded();
    fireEvent.click(screen.getAllByText('Add a fact')[0]); // Brand is the first chapter
    fireEvent.change(screen.getByLabelText('New fact'), { target: { value: '  Buttons are pill-shaped. ' } });
    fireEvent.click(screen.getByRole('radio', { name: /Always/ }));
    fireEvent.click(screen.getByText('Save'));
    expect(api.addEntry).toHaveBeenCalledWith({ ch: 'brand', text: 'Buttons are pill-shaped.', kind: 'constraint' });
    expect(await screen.findByText('Buttons are pill-shaped.')).toBeTruthy();
    expect(screen.queryByLabelText('New fact')).toBeNull();
  });

  it('a fact that could not be added keeps the form and the text', async () => {
    api.addEntry.mockRejectedValue(new ApiError('API request failed', 400));
    await renderLoaded();
    fireEvent.click(screen.getAllByText('Add a fact')[0]);
    fireEvent.change(screen.getByLabelText('New fact'), { target: { value: 'Keep this.' } });
    fireEvent.click(screen.getByText('Save'));
    expect((await screen.findByRole('alert')).textContent).toMatch(/could not be saved/);
    expect((screen.getByLabelText('New fact') as HTMLTextAreaElement).value).toBe('Keep this.');
  });

  it('a new Playbook offers to read the site, sent as one short request', async () => {
    api.get.mockImplementation(() => Promise.resolve({ playbook: { ...base(), state: 'new', entries: [], inbox: [], branches: [] } }));
    const sent: { text: string; submit?: boolean }[] = [];
    const off = chatInputBus.subscribe((text, opts) => sent.push({ text, submit: opts?.submit }));
    try {
      render(<PlaybookPanel />);
      fireEvent.click(await screen.findByText(/Read my site/));
      expect(sent).toHaveLength(1);
      // Sent at once, not left in the box, and in the owner's words: it is
      // their message and the task title, so no internal tool names.
      expect(sent[0].submit).toBe(true);
      expect(sent[0].text).toMatch(/^Read my site and suggest facts for my Playbook/);
      expect(sent[0].text).not.toMatch(/playbook_propose|discover/);
      expect(sent[0].text.length).toBeLessThan(120);
    } finally { off(); }
  });

  it('discovered facts wait for the owner even on a site that is past its import', async () => {
    await renderLoaded(); // state 'active', with one unconfirmed guess
    expect(screen.getByText('Discovered on your site')).toBeTruthy();
    expect(entryCard('guess-font').getByText('Confirm')).toBeTruthy();
    expect(screen.queryByText(/Read my site/)).toBeNull();
  });

  it('the design preview (?pbpreview=, dev only) shows fixtures and never writes', async () => {
    window.history.replaceState(null, '', '/?pbpreview=active');
    try {
      render(<PlaybookPanel />);
      const retire = await screen.findAllByLabelText('Retire (kept in history)');
      expect(api.get).not.toHaveBeenCalled();
      fireEvent.click(retire[0]);
      fireEvent.click(screen.getAllByLabelText(/Always remember this|Stop always remembering this/)[0]);
      Object.values(api).forEach(fn => expect(fn).not.toHaveBeenCalled());
    } finally { window.history.replaceState(null, '', '/'); }
  });

  it('a confirmed guess is no longer a "Maybe": it is raised to Usually, in one write', async () => {
    api.get.mockImplementation(() => Promise.resolve({ playbook: { ...base(), state: 'import' } }));
    api.updateEntry.mockImplementation(() => saved(d => { d.state = 'import'; d.entries[1].provisional = false; d.entries[1].kind = 'default'; }));
    await renderLoaded();
    fireEvent.click(entryCard('guess-font').getByText('Confirm'));
    // POST /confirm would leave it at "Maybe"; PATCH {text, kind} confirms in
    // place and sets the strength in the same save.
    await waitFor(() => expect(api.updateEntry).toHaveBeenCalledWith('guess-font', { text: 'Body looks like Inter.', kind: 'default' }));
    expect(api.confirmEntry).not.toHaveBeenCalled();
    await waitFor(() => expect(entryCard('guess-font').getByText('Usually')).toBeTruthy());
    expect(entryCard('guess-font').queryByText('Maybe')).toBeNull();
  });

  it('a failed confirm changes nothing, and trying again confirms it as Usually', async () => {
    api.get.mockImplementation(() => Promise.resolve({ playbook: { ...base(), state: 'import' } }));
    api.updateEntry.mockRejectedValueOnce(new ApiError('API request failed', 500));
    await renderLoaded();
    fireEvent.click(entryCard('guess-font').getByText('Confirm'));
    expect(await screen.findByRole('alert')).toBeTruthy();
    // Nothing half-saved: no separate confirm went out, and the guess still asks.
    expect(api.confirmEntry).not.toHaveBeenCalled();
    expect(entryCard('guess-font').getByText('Confirm')).toBeTruthy();
    api.updateEntry.mockImplementation(() => saved(d => { d.state = 'import'; d.entries[1].provisional = false; d.entries[1].kind = 'default'; }));
    fireEvent.click(entryCard('guess-font').getByText('Confirm'));
    await waitFor(() => expect(entryCard('guess-font').getByText('Usually')).toBeTruthy());
    expect(api.updateEntry).toHaveBeenCalledTimes(2);
    expect(api.updateEntry).toHaveBeenLastCalledWith('guess-font', { text: 'Body looks like Inter.', kind: 'default' });
  });

  it('editing a guess starts its strength at what confirming gives it, never Maybe', async () => {
    api.get.mockImplementation(() => Promise.resolve({ playbook: { ...base(), state: 'import' } }));
    await renderLoaded();
    fireEvent.click(entryCard('guess-font').getByText('Edit'));
    expect(screen.getByRole('radio', { name: /Usually/ }).getAttribute('aria-checked')).toBe('true');
    expect(screen.getByRole('radio', { name: /Maybe/ }).getAttribute('aria-checked')).toBe('false');
  });

  it('a guess the agent suggested a strength for keeps it, with no second save', async () => {
    api.get.mockImplementation(() => Promise.resolve({ playbook: { ...base(), state: 'import', entries: base().entries.map(e => e.id === 'guess-font' ? { ...e, suggestKind: 'constraint' as const } : e) } }));
    api.confirmEntry.mockImplementation(() => saved(d => { d.state = 'import'; d.entries[1].provisional = false; d.entries[1].kind = 'constraint'; }));
    await renderLoaded();
    fireEvent.click(entryCard('guess-font').getByText('Confirm'));
    await waitFor(() => expect(api.confirmEntry).toHaveBeenCalled());
    expect(api.updateEntry).not.toHaveBeenCalled();
  });

  it('editing shows the strength chips, marks the chosen one, and saves a change', async () => {
    api.updateEntry.mockImplementation(() => saved(d => { d.entries[0].kind = 'default'; }));
    await renderLoaded();
    fireEvent.click(entryCard('brand-type').getByLabelText('Edit memory'));
    const chip = (name: string) => screen.getByRole('radio', { name: new RegExp(name) });
    expect(chip('Always').getAttribute('aria-checked')).toBe('true');
    expect(chip('Always').className).toContain('is-on');
    expect(chip('Usually').className).not.toContain('is-on');
    fireEvent.click(chip('Usually'));
    expect(chip('Usually').className).toContain('is-on');
    fireEvent.click(screen.getByText('Save'));
    expect(api.updateEntry).toHaveBeenCalledWith('brand-type', { text: 'Headings use Fraunces.', kind: 'default' });
  });

  it('retire asks first: one click alone retires nothing', async () => {
    await renderLoaded();
    fireEvent.click(entryCard('brand-type').getByLabelText('Retire (kept in history)'));
    expect(api.retireEntry).not.toHaveBeenCalled();
    fireEvent.click(entryCard('brand-type').getByLabelText('Keep it'));
    expect(entryCard('brand-type').queryByRole('button', { name: /^Retire$/ })).toBeNull();
    expect(api.retireEntry).not.toHaveBeenCalled();
  });

  it('retire keeps keyboard focus: on "Keep it" while asking, back on the trash after', async () => {
    await renderLoaded();
    const trash = entryCard('brand-type').getByLabelText('Retire (kept in history)');
    trash.focus();
    fireEvent.click(trash);
    expect(document.activeElement).toBe(entryCard('brand-type').getByLabelText('Keep it'));
    fireEvent.click(entryCard('brand-type').getByLabelText('Keep it'));
    expect(document.activeElement).toBe(entryCard('brand-type').getByLabelText('Retire (kept in history)'));
  });

  it('an unanswered retire question goes away after a while, and retires nothing', async () => {
    await renderLoaded();
    vi.useFakeTimers();
    try {
      fireEvent.click(entryCard('brand-type').getByLabelText('Retire (kept in history)'));
      expect(RETIRE_ASK_MS).toBeGreaterThanOrEqual(10_000); // long enough to read and answer
      act(() => { vi.advanceTimersByTime(RETIRE_ASK_MS - 100); });
      expect(entryCard('brand-type').getByRole('button', { name: /^Retire$/ })).toBeTruthy();
      act(() => { vi.advanceTimersByTime(100); });
      expect(entryCard('brand-type').queryByRole('button', { name: /^Retire$/ })).toBeNull();
      expect(entryCard('brand-type').getByLabelText('Retire (kept in history)')).toBeTruthy();
      expect(api.retireEntry).not.toHaveBeenCalled();
    } finally { vi.useRealTimers(); }
  });

  it('pinning a "Maybe" raises it to Usually in the same save, so it never reads Maybe and Pinned', async () => {
    api.get.mockImplementation(() => Promise.resolve({ playbook: { ...base(), entries: base().entries.map(e => e.id === 'no-carousel' ? { ...e, kind: 'observation' as const } : e) } }));
    api.updateEntry.mockImplementation(() => saved(d => { d.entries[2].pinned = true; d.entries[2].kind = 'default'; }));
    await renderLoaded();
    fireEvent.click(entryCard('no-carousel').getByLabelText('Always remember this'));
    expect(api.updateEntry).toHaveBeenCalledTimes(1);
    expect(api.updateEntry).toHaveBeenCalledWith('no-carousel', { pinned: true, kind: 'default' });
    await waitFor(() => expect(entryCard('no-carousel').getByText('Pinned')).toBeTruthy());
    expect(entryCard('no-carousel').queryByText('Maybe')).toBeNull();
  });

  it('the chosen strength chip is painted as chosen (WP admin resets plain button styles)', () => {
    expect(globalsCss).toMatch(/\.pb-strength\.is-on[^{]*\{[^}]*!important/);
  });

  it('a pinned fact says Pinned, and dates read as day, month and year', async () => {
    api.get.mockImplementation(() => Promise.resolve({ playbook: { ...base(), entries: base().entries.map(e => e.id === 'brand-type' ? { ...e, pinned: true, ts: '2026-10-01' } : e) } }));
    render(<PlaybookPanel />);
    await screen.findAllByText('Headings use Fraunces.'); // in its chapter and under Always remembered
    expect(entryCard('brand-type').getByText('Pinned')).toBeTruthy();
    expect(entryCard('brand-type').queryByText(/always$/)).toBeNull();
    expect(entryCard('brand-type').getByText(/1 Oct 2026/)).toBeTruthy();
  });

  it('the filter beside search narrows memory by kind or by who it came from', async () => {
    await renderLoaded();
    expect(screen.queryByText('Live')).toBeNull(); // the old sample-data switcher is gone
    const choose = (label: string) => {
      fireEvent.click(screen.getByLabelText('Filter memory', { selector: 'button' }));
      fireEvent.click(screen.getByRole('menuitemradio', { name: label }));
    };
    expect(screen.queryAllByRole('menuitemradio')).toHaveLength(0); // closed until clicked
    fireEvent.click(screen.getByLabelText('Filter memory', { selector: 'button' }));
    expect(screen.getAllByRole('menuitemradio').map(b => b.textContent))
      .toEqual(['All memory', 'Always', 'Usually', 'Maybe', 'Added by you', 'Learned by AI']);
    fireEvent.click(screen.getByRole('menuitemradio', { name: 'All memory' }));

    choose('Always');
    expect(screen.getByLabelText('Filter memory', { selector: 'button' }).textContent).toBe('Always');
    expect(screen.getByText('Headings use Fraunces.')).toBeTruthy();
    expect(screen.getByText('No carousels.')).toBeTruthy();
    choose('Usually');
    expect(screen.queryByText('Headings use Fraunces.')).toBeNull();
    expect(screen.getByText('Nothing in Brand matches this filter.')).toBeTruthy();
    expect(screen.getByText('Land 10 cafes.')).toBeTruthy(); // branch entries filter too
    choose('Added by you');
    expect(screen.getByText('Headings use Fraunces.')).toBeTruthy();
    choose('All memory');
    expect(screen.getByLabelText('Filter memory', { selector: 'button' }).textContent).toBe('Filter');
  });

  it('an entry can be marked as replacing an older one in its chapter', async () => {
    const twoRules = () => { const d = base(); d.entries.push({ id: 'brand-new', ch: 'brand', text: 'Headings use Inter.', source: 'user', conf: 'high', kind: 'constraint', scope: ['global'], status: 'active' }); return d; };
    api.get.mockImplementation(() => Promise.resolve({ playbook: twoRules() }));
    api.replaceEntry.mockImplementation(() => {
      const d = twoRules(); d.entries[0].status = 'superseded'; d.entries[3].supersedes = 'brand-type';
      return Promise.resolve({ playbook: d });
    });
    await renderLoaded();
    fireEvent.click(entryCard('brand-new').getByLabelText('This replaces an older entry'));
    // Only settled entries of the same chapter are offered, never a guess or another chapter's.
    const picker = within(screen.getByRole('group', { name: 'Pick the entry this replaces' }));
    expect(picker.queryByText('Body looks like Inter.')).toBeNull();
    expect(picker.queryByText('No carousels.')).toBeNull();
    fireEvent.click(picker.getByText('Headings use Fraunces.'));
    expect(api.replaceEntry).toHaveBeenCalledWith('brand-new', 'brand-type');
    await waitFor(() => expect(entryCard('brand-new').getByText('replaced an earlier rule')).toBeTruthy());
  });
});
