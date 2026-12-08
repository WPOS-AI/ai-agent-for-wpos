/**
 * The chat card listing what a turn sent to the Playbook.
 *
 * A site read makes dozens of playbook_propose calls, all folded into the
 * collapsed "Worked for" row, so the reply showed only one-line status
 * updates. The card lists what is still waiting for the owner, grouped by
 * chapter, drops what they already confirmed or dismissed (and disappears when
 * nothing is left), and opens the Playbook.
 */

import * as React from 'react';
import { act, cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { ToolUse } from '../../types';
import type { PlaybookData, PlaybookEntry } from '../../types/playbook';

const layout = vi.hoisted(() => ({ setActiveRightPanel: vi.fn(), setRightPanelOpen: vi.fn(), setRightPanelCollapsed: vi.fn() }));
vi.mock('../../context/LayoutContext', () => ({ useLayout: () => layout }));
const api = vi.hoisted(() => ({ get: vi.fn() }));
vi.mock('../../services/api', async (importOriginal) => {
  const real = await importOriginal<typeof import('../../services/api')>();
  return { ...real, playbookApi: { ...real.playbookApi, get: api.get } };
});

import { PlaybookActivityCard, playbookActivity } from './PlaybookActivityCard';
import { playbookStore } from '../../services/playbookStore';

let n = 0;
const tool = (name: string, input: Record<string, unknown>, over: Partial<ToolUse> = {}): ToolUse => ({
  id: `t${++n}`, name, displayName: name, input, status: 'success', ...over,
});
const propose = (input: Record<string, unknown>, over?: Partial<ToolUse>) => tool('mcp__workspace-tools__playbook_propose', input, over);
const discover = (chapter: string, fact: string, over?: Partial<ToolUse>) => propose({ type: 'discover', chapter, fact }, over);

/** A Playbook as the server has it: `waiting` discoveries unconfirmed, `inbox` items pending. */
const playbook = ({ waiting = [] as string[], confirmed = [] as string[], inbox = [] as PlaybookData['inbox'] } = {}): PlaybookData => ({
  site: 'S', identity: '', owner: '', state: 'active', chapters: [], branches: [], journal: [], recentlyLearned: [], lastChange: null,
  entries: [
    ...waiting.map((text, i): PlaybookEntry => ({ id: `w${i}`, ch: 'brand', text, source: 'agent', conf: 'low', kind: 'observation', status: 'active', provisional: true })),
    ...confirmed.map((text, i): PlaybookEntry => ({ id: `c${i}`, ch: 'brand', text, source: 'user', conf: 'high', kind: 'default', status: 'active' })),
  ],
  inbox,
});
const serve = (pb: PlaybookData) => api.get.mockResolvedValue({ playbook: pb });
const card = () => screen.queryByRole('region', { name: 'Sent to your Playbook' });

beforeEach(() => { playbookStore.reset(); api.get.mockReset(); });
afterEach(() => { cleanup(); Object.values(layout).forEach(fn => fn.mockReset()); });

describe('PlaybookActivityCard', () => {
  it('renders nothing for a turn that sent nothing to review', () => {
    const { container } = render(<PlaybookActivityCard tools={[
      tool('mcp__wp-mcp__get_pages', {}),
      tool('mcp__workspace-tools__playbook_note_session', { summary: 'Rebuilt the hero.' }),
    ]} />);
    expect(container.innerHTML).toBe('');
    expect(api.get).not.toHaveBeenCalled();
  });

  it('lists everything live while the agent is still working', () => {
    render(<PlaybookActivityCard tools={[
      discover('brand', 'Primary color is #10B981.'),
      discover('sitemap', 'Main menu: Home, Shop, About.', { status: 'running' }),
    ]} />);
    expect(within(card()!).getByText('2 facts found on your site')).toBeTruthy();
    expect(api.get).not.toHaveBeenCalled();
  });

  it('when the turn ends it refreshes the Playbook and lists only what still waits, grouped by chapter', async () => {
    serve(playbook({
      waiting: ['Primary color is #10B981.', 'Headings use Inter.', 'Main menu: Home, Shop, About.'],
      confirmed: ['Body text is 16px.'],
    }));
    render(<PlaybookActivityCard tools={[
      tool('mcp__wp-mcp__get_pages', {}),
      discover('brand', 'Primary color is #10B981.'),
      discover('sitemap', 'Main menu: Home, Shop, About.'),
      discover('brand', 'Headings use Inter.'),
      discover('brand', 'Body text is 16px.'), // already confirmed
    ]} />);
    expect(card()).toBeNull(); // not before the fresh copy arrives
    expect(await screen.findByText('3 facts found on your site')).toBeTruthy();
    expect(screen.queryByText('Body text is 16px.')).toBeNull();
    const text = card()!.textContent || '';
    expect(text.indexOf('Brand')).toBeLessThan(text.indexOf('Site map'));
    expect(text.indexOf('Headings use Inter.')).toBeLessThan(text.indexOf('Site map'));
    expect(api.get).toHaveBeenCalledTimes(1);
  });

  it('disappears once the owner has handled everything, and updates as they do', async () => {
    serve(playbook({ waiting: ['Primary color is #10B981.'], inbox: [
      { id: 'p1', type: 'add', target: 'lessons', text: 'Save it?', fact: 'Stage imports first.', source: 'agent' },
    ] }));
    render(<PlaybookActivityCard tools={[
      discover('brand', 'Primary color is #10B981.'),
      propose({ chapter: 'lessons', fact: 'Stage imports first.' }),
    ]} />);
    expect(await screen.findByText('1 fact found on your site, 1 suggestion')).toBeTruthy();
    // The owner confirms the discovery in the panel (a save answers with the new Playbook).
    act(() => playbookStore.set(playbook({ confirmed: ['Primary color is #10B981.'], inbox: [
      { id: 'p1', type: 'add', target: 'lessons', text: 'Save it?', fact: 'Stage imports first.', source: 'agent' },
    ] })));
    expect(screen.getByText('1 suggestion')).toBeTruthy();
    // …and accepts the suggestion: nothing left, no card.
    act(() => playbookStore.set(playbook({ confirmed: ['Primary color is #10B981.', 'Stage imports first.'] })));
    expect(card()).toBeNull();
  });

  it('many cards of a reopened conversation share one request', async () => {
    serve(playbook({ waiting: ['A.', 'B.', 'C.'] }));
    render(<>
      <PlaybookActivityCard tools={[discover('brand', 'A.')]} />
      <PlaybookActivityCard tools={[discover('brand', 'B.')]} />
      <PlaybookActivityCard tools={[discover('brand', 'C.')]} />
    </>);
    expect(await screen.findAllByText('1 fact found on your site')).toHaveLength(3);
    expect(api.get).toHaveBeenCalledTimes(1);
  });

  it('if the Playbook cannot be read, it lists everything rather than nothing', async () => {
    api.get.mockRejectedValue(new Error('offline'));
    render(<PlaybookActivityCard tools={[discover('brand', 'Primary color is #10B981.')]} />);
    expect(await screen.findByText('1 fact found on your site')).toBeTruthy();
  });

  it('leaves out calls the tool refused, and counts suggestions and challenges apart', () => {
    const { items } = playbookActivity([
      propose({ chapter: 'lessons', fact: 'Stage imports first.' }),
      propose({ chapter: '../x', fact: 'refused' }, { status: 'error', isError: true }),
      propose({ type: 'challenge', targetId: 'no-carousel', question: 'Allow a logo strip on wholesale pages?' }),
    ]);
    expect(items.map(i => [i.kind, i.text])).toEqual([
      ['add', 'Stage imports first.'],
      ['challenge', 'Allow a logo strip on wholesale pages?'],
    ]);
  });

  it('shows the first few and expands to all', () => {
    const tools = Array.from({ length: 30 }, (_, i) => discover(i < 20 ? 'brand' : 'audience', `Fact number ${i}.`, i === 29 ? { status: 'running' } : undefined));
    render(<PlaybookActivityCard tools={tools} />);
    expect(screen.getByText('30 facts found on your site')).toBeTruthy();
    expect(screen.getAllByRole('listitem')).toHaveLength(6);
    fireEvent.click(screen.getByText('Show all 30'));
    expect(screen.getAllByRole('listitem')).toHaveLength(30);
    // And back again.
    fireEvent.click(screen.getByText('Show less'));
    expect(screen.getAllByRole('listitem')).toHaveLength(6);
    expect(screen.getByText('Show all 30')).toBeTruthy();
  });

  it('Review in Playbook opens the right panel on the Playbook, even when it was closed', () => {
    render(<PlaybookActivityCard tools={[discover('brand', 'Primary color is #10B981.', { status: 'running' })]} />);
    fireEvent.click(screen.getByText('Review in Playbook'));
    expect(layout.setActiveRightPanel).toHaveBeenCalledWith('playbook');
    expect(layout.setRightPanelOpen).toHaveBeenCalledWith(true);
    expect(layout.setRightPanelCollapsed).toHaveBeenCalledWith(false);
  });
});
