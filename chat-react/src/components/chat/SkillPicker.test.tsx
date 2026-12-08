import { afterEach, beforeEach, describe, it, expect, vi } from 'vitest';
import { cleanup, render, screen, fireEvent } from '@testing-library/react';
import { SkillPicker } from './SkillPicker';
import type { SkillListEntry } from '../../services/skillsApi';

/**
 * The skills strip above the composer, the library picker's twin.
 *
 * What is pinned: your own skills come first (a skill you wrote is the one you
 * are looking for; the built-ins are a long tail), picking is a toggle against
 * the `skill:<name>` pill id ChatContext mints, and an origin with nothing in
 * it shows no heading.
 */
const skill = (over: Partial<SkillListEntry> & { name: string }): SkillListEntry => ({
  description: 'does a thing', origin: 'user', mtime: '', size: 0, ...over,
});

const state = {
  skills: [
    skill({ name: 'seo-audit', origin: 'user' }),
    skill({ name: 'pdf', origin: 'builtin' }),
    skill({ name: 'xlsx', origin: 'builtin' }),
  ] as SkillListEntry[] | null,
  loading: false,
};

/* Stable across renders, like the real hook's useCallback. */
const refresh = vi.fn(() => Promise.resolve());

vi.mock('../../hooks/useSkills', () => ({
  useSkills: () => ({ ...state, error: null, refresh }),
}));

afterEach(cleanup);
beforeEach(() => {
  state.skills = [
    skill({ name: 'seo-audit', origin: 'user' }),
    skill({ name: 'pdf', origin: 'builtin' }),
    skill({ name: 'xlsx', origin: 'builtin' }),
  ];
  state.loading = false;
  refresh.mockClear();
});

function setup(attached: { id: string }[] = []) {
  const onAttach = vi.fn<(k: SkillListEntry) => void>();
  const onDetach = vi.fn();
  const onClose = vi.fn();
  render(<SkillPicker open onClose={onClose} onAttach={onAttach} onDetach={onDetach} attached={attached} />);
  return { onAttach, onDetach, onClose };
}

const names = () => screen.getAllByTestId('skill-name').map((el) => el.textContent);

describe('SkillPicker', () => {
  it('lists your own skills before the built-ins', () => {
    setup();
    const headings = Array.from(document.querySelectorAll('[data-testid^="skill-section-"]'))
      .map((el) => el.firstElementChild?.textContent);
    expect(headings).toEqual(['Your skills', 'Built in']);
    expect(names()).toEqual(['seo-audit', 'pdf', 'xlsx']);
  });

  it('skips an origin that has nothing in it', () => {
    state.skills = [skill({ name: 'pdf', origin: 'builtin' })];
    setup();
    const headings = Array.from(document.querySelectorAll('[data-testid^="skill-section-"]'))
      .map((el) => el.firstElementChild?.textContent);
    expect(headings).toEqual(['Built in']);
  });

  it('hands the whole skill over, so the pill carries its description', () => {
    const { onAttach } = setup();
    fireEvent.click(screen.getByText('seo-audit'));
    expect(onAttach).toHaveBeenCalledWith(expect.objectContaining({ name: 'seo-audit', description: 'does a thing' }));
  });

  it('marks what is already attached, matching the skill: pill id', () => {
    setup([{ id: 'skill:pdf' }]);
    const tiles = screen.getAllByTestId('skill-item');
    expect(tiles[1].getAttribute('aria-selected')).toBe('true');
    expect(tiles[0].getAttribute('aria-selected')).toBe('false');
  });

  it('takes an attached skill back off on a second click', () => {
    const { onDetach, onAttach } = setup([{ id: 'skill:pdf' }]);
    fireEvent.click(screen.getByText('pdf'));
    expect(onDetach).toHaveBeenCalledWith('skill:pdf');
    expect(onAttach).not.toHaveBeenCalled();
  });

  it('has no close button; a press outside the prompt box closes it, a press inside does not', () => {
    const onClose = vi.fn();
    const boundary = { current: null as HTMLDivElement | null };
    render(
      <div>
        <div ref={(el) => { boundary.current = el; }} data-testid="prompt-box">
          <SkillPicker open onClose={onClose} onAttach={vi.fn()} onDetach={vi.fn()} attached={[]} boundary={boundary} />
        </div>
        <button type="button">elsewhere</button>
      </div>,
    );
    expect(screen.queryByRole('button', { name: /^Close/ })).toBeNull();
    fireEvent.pointerDown(screen.getByTestId('prompt-box'));
    expect(onClose).not.toHaveBeenCalled();
    fireEvent.pointerDown(screen.getByText('elsewhere'));
    expect(onClose).toHaveBeenCalledTimes(1);
    fireEvent.keyDown(document, { key: 'Escape' });
    expect(onClose).toHaveBeenCalledTimes(2);
  });

  it('says so when there are no skills', async () => {
    state.skills = [];
    setup();
    /* Only once the on-open revalidation has come back empty too. */
    expect(await screen.findByText('No skills yet.')).toBeTruthy();
  });

  it('refetches the list each time it opens, not only on mount', () => {
    const props = { onClose: vi.fn(), onAttach: vi.fn(), onDetach: vi.fn(), attached: [] };
    const { rerender } = render(<SkillPicker open={false} {...props} />);
    expect(refresh).not.toHaveBeenCalled();
    rerender(<SkillPicker open {...props} />);
    expect(refresh).toHaveBeenCalledTimes(1);
    rerender(<SkillPicker open={false} {...props} />);
    rerender(<SkillPicker open {...props} />);
    expect(refresh).toHaveBeenCalledTimes(2);
  });

  it('shows loading, not "No skills yet.", while the on-open refetch is out', () => {
    state.skills = [];
    refresh.mockImplementationOnce(() => new Promise<void>(() => {}));
    setup();
    expect(screen.getByText('Loading your skills')).toBeTruthy();
    expect(screen.queryByText('No skills yet.')).toBeNull();
  });

  /* The list is a ScrollFadeList, the design system's scroll fades; the fade
     behaviour itself is covered in ScrollFadeList.test. */
  it('fades the list edge while there is more to scroll', () => {
    setup();
    const list = document.querySelector('.ewb-lib-scroll-y') as HTMLElement;
    Object.defineProperty(list, 'scrollHeight', { configurable: true, value: 900 });
    Object.defineProperty(list, 'clientHeight', { configurable: true, value: 320 });
    Object.defineProperty(list, 'scrollTop', { configurable: true, writable: true, value: 0 });
    fireEvent.scroll(list);
    expect(screen.getByTestId('scroll-fade-bottom')).toBeTruthy();
  });

  it('collapses its track when closed, rather than unmounting', () => {
    const { container } = render(
      <SkillPicker open={false} onClose={vi.fn()} onAttach={vi.fn()} onDetach={vi.fn()} attached={[]} />,
    );
    expect(container.querySelector<HTMLElement>('.grid')?.style.gridTemplateRows).toBe('0fr');
  });
});
