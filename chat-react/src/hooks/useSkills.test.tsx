import { afterEach, beforeEach, describe, it, expect, vi } from 'vitest';
import { act, cleanup, render, screen } from '@testing-library/react';
import type { SkillListEntry } from '../services/skillsApi';

/**
 * Regression: the skill picker showed "No skills yet." on a fresh site even
 * though the built-ins exist.
 *
 * The backend lists the workspace's .claude/skills, and the built-ins are only
 * copied there when the first chat session is created. The picker mounts with
 * the composer, so its first fetch came back [] — and useSkills pinned that []
 * as "loaded" (module cache + sessionStorage) with nothing refetching it until
 * a skill create/delete. These tests drive the real hook + picker against a
 * mocked API whose first answer is that pre-session [].
 */
const entry = (name: string, origin: SkillListEntry['origin']): SkillListEntry => ({
  name, description: 'does a thing', origin, mtime: '', size: 0,
});
const BUILTINS = [entry('pdf', 'builtin'), entry('xlsx', 'builtin')];

const list = vi.fn<() => Promise<{ skills: SkillListEntry[] }>>();

vi.mock('../services/skillsApi', async (orig) => ({
  ...(await orig<typeof import('../services/skillsApi')>()),
  skillsApi: { list: () => list(), get: vi.fn() },
}));

/* Fresh module state per test: the list cache is module-level. */
async function loadPicker() {
  vi.resetModules();
  return (await import('../components/chat/SkillPicker')).SkillPicker;
}

const props = { onClose: vi.fn(), onAttach: vi.fn(), onDetach: vi.fn(), attached: [] };

beforeEach(() => {
  sessionStorage.clear();
  list.mockReset();
});
afterEach(cleanup);

describe('useSkills + SkillPicker: built-ins on first open', () => {
  it('shows the built-ins when opened after a pre-session empty fetch', async () => {
    const SkillPicker = await loadPicker();
    list.mockResolvedValueOnce({ skills: [] }).mockResolvedValue({ skills: BUILTINS });

    const { rerender } = render(<SkillPicker open={false} {...props} />);
    await act(async () => {}); // mount-time fetch resolves to []
    expect(list).toHaveBeenCalledTimes(1);

    rerender(<SkillPicker open {...props} />);
    expect(await screen.findByText('pdf')).toBeTruthy();
    expect(screen.getByText('xlsx')).toBeTruthy();
    expect(screen.queryByText('No skills yet.')).toBeNull();
  });

  it('does not seed from, or persist, an empty cached list', async () => {
    sessionStorage.setItem('ewb-skills:list', JSON.stringify({ v: [], t: Date.now() }));
    const SkillPicker = await loadPicker();
    list.mockResolvedValue({ skills: [] });

    render(<SkillPicker open={false} {...props} />);
    await act(async () => {});
    /* A cached [] is not a hit: the hook still went to the network. */
    expect(list).toHaveBeenCalledTimes(1);
    /* And the empty answer is not written back for the next reload. */
    expect(sessionStorage.getItem('ewb-skills:list')).toBeNull();
  });

  it('shows a cached list at once but re-reads it, so a fixed category replaces the stale one', async () => {
    const stale = { ...entry('verify-ui', 'builtin'), category: 'Research name: verify-ui QA' };
    sessionStorage.setItem('ewb-skills:list', JSON.stringify({ v: [stale], t: Date.now() }));
    const SkillPicker = await loadPicker();
    list.mockResolvedValue({ skills: [{ ...stale, category: 'QA' }] });

    render(<SkillPicker open {...props} />);
    expect(screen.getByText('verify-ui')).toBeTruthy(); // from cache, no spinner
    await act(async () => {});
    expect(list).toHaveBeenCalledTimes(1);
    expect(JSON.parse(sessionStorage.getItem('ewb-skills:list') || '{}').v[0].category).toBe('QA');
  });

  it('still says "No skills yet." when there really are none', async () => {
    const SkillPicker = await loadPicker();
    list.mockResolvedValue({ skills: [] });
    render(<SkillPicker open {...props} />);
    expect(await screen.findByText('No skills yet.')).toBeTruthy();
  });
});

describe('useSkills: fresh on open', () => {
  it('shows a skill added outside the panel after a remount, cached list first', async () => {
    const SkillPicker = await loadPicker();
    list.mockResolvedValueOnce({ skills: BUILTINS });
    const first = render(<SkillPicker open {...props} />);
    expect(await screen.findByText('pdf')).toBeTruthy();
    first.unmount();

    /* Added by the agent / another tab: no mutation ran through this UI. */
    list.mockResolvedValue({ skills: [...BUILTINS, entry('monday-report', 'user')] });
    render(<SkillPicker open {...props} />);
    expect(screen.getByText('pdf')).toBeTruthy(); // cached, instantly
    expect(await screen.findByText('monday-report')).toBeTruthy(); // then fresh
  });

  it('coalesces simultaneous mounts into one request', async () => {
    const SkillPicker = await loadPicker();
    list.mockResolvedValueOnce({ skills: BUILTINS });
    render(<SkillPicker open {...props} />);
    await screen.findByText('pdf');
    cleanup();

    let release!: (v: { skills: SkillListEntry[] }) => void;
    list.mockReset();
    list.mockReturnValue(new Promise((r) => { release = r; }));
    render(<><SkillPicker open {...props} /><SkillPicker open {...props} /></>);
    await act(async () => {});
    expect(list).toHaveBeenCalledTimes(1);
    await act(async () => { release({ skills: BUILTINS }); });
  });
});
