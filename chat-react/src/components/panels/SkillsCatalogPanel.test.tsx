import { afterEach, describe, it, expect, vi } from 'vitest';
import { cleanup, render, screen, fireEvent } from '@testing-library/react';

/**
 * Skills tab QA fixes: categories come from SKILL.md `category:` (not
 * keyword guesses on the description), search reads the whole description,
 * a card click toggles the skill in the chat box and shows that it is
 * attached, and a SKILL.md that would leave an unusable skill is refused.
 */
const chat = vi.hoisted(() => ({
  attachedFiles: [] as Array<{ id: string }>,
  attachSkill: vi.fn(),
  removeAttachedFile: vi.fn(),
  pushNotification: vi.fn(),
  openSkillTab: vi.fn(),
}));
vi.mock('../../context/ChatContext', () => ({ useChat: () => chat }));
vi.mock('../../hooks/useSkills', () => ({
  useSkills: () => ({ skills: [{ name: 'divi', description: 'd', origin: 'builtin', mtime: '', size: 1 }], loading: false, error: null }),
  createSkill: vi.fn(), deleteSkill: vi.fn(), duplicateSkill: vi.fn(), useSkillDetail: vi.fn(),
}));
vi.mock('../../hooks/useSubPermission', () => ({ useSubPermission: () => true }));
vi.mock('./CherryMarkdownEditor', () => ({ CherryMarkdownEditor: () => null, prefetchCherry: () => {} }));

import { toSkill, skillCategories, filterSkills, SkillCard, SkillsCatalogPanel, OTHER_CATEGORY } from './SkillsCatalogPanel';
import { skillMdProblem } from './SkillViewerPanel';
import type { SkillListEntry } from '../../services/skillsApi';

afterEach(() => { cleanup(); chat.attachedFiles = []; chat.attachSkill.mockClear(); chat.removeAttachedFile.mockClear(); chat.pushNotification.mockClear(); });

const entry = (name: string, description: string, category?: string): SkillListEntry => ({
  name, description, category, origin: 'builtin', mtime: '', size: 1,
});

const skills = [
  entry('composio-mcp', 'Use the platform-managed Composio Tool Router', 'Integrations'),
  entry('divi', 'Build Divi pages through the Divi Builder Bridge, a long description that is cut on the card', 'Page builders'),
  entry('site-build', 'Build a whole site', 'Site building'),
  entry('my-custom', 'A skill about forms'),
].map(toSkill);

describe('Skills categories', () => {
  it('lists only the categories skills carry, Other last, and filters by them exactly', () => {
    expect(skillCategories(skills)).toEqual(['Integrations', 'Page builders', 'Site building', OTHER_CATEGORY]);
    expect(filterSkills(skills, '', 'Integrations').map((s) => s.title)).toEqual(['composio-mcp']);
    // "platform" no longer lands composio-mcp under a Forms-style bucket.
    expect(filterSkills(skills, '', OTHER_CATEGORY).map((s) => s.title)).toEqual(['my-custom']);
  });

  it('search matches text past the truncated card description', () => {
    expect(filterSkills(skills, 'Builder Bridge', null).map((s) => s.title)).toEqual(['divi']);
    expect(filterSkills(skills, 'cut on the card', null).map((s) => s.title)).toEqual(['divi']);
  });
});

describe('Skill card click', () => {
  it('attaches by name, and a second click on an attached skill removes it', () => {
    const { rerender } = render(<SkillCard skill={skills[2]} onDetails={() => {}} toggleOnClick />);
    fireEvent.click(screen.getByRole('button', { name: /site-build/ }));
    expect(chat.attachSkill).toHaveBeenCalledWith('site-build', expect.any(String));

    chat.attachedFiles = [{ id: 'skill:site-build' }];
    rerender(<SkillCard skill={skills[2]} onDetails={() => {}} toggleOnClick />);
    const card = screen.getByRole('button', { pressed: true });
    expect(screen.getByText('✓ In chat')).toBeTruthy();
    fireEvent.click(card);
    expect(chat.removeAttachedFile).toHaveBeenCalledWith('skill:site-build');
  });
});

describe('SKILL.md save check', () => {
  const ok = '---\nname: qa-skill\ndescription: Does a thing\n---\n\n# qa-skill\n';
  it('accepts a valid SKILL.md', () => {
    expect(skillMdProblem(ok, 'qa-skill')).toBeNull();
    expect(skillMdProblem('---\nname: qa-skill\ndescription: |\n  multi\n---\n', 'qa-skill')).toBeNull();
  });
  it('rejects text above the frontmatter, a missing field, or a name that is not the folder', () => {
    expect(skillMdProblem('oops\n' + ok, 'qa-skill')).toMatch(/must start with/);
    expect(skillMdProblem('---\nname: qa-skill\n---\n', 'qa-skill')).toMatch(/description/);
    expect(skillMdProblem(ok, 'qa-skill-copy')).toMatch(/must be "qa-skill-copy"/);
  });
});

describe('New skill errors', () => {
  it('a taken slug is reported in the banner above the chat input, and the list stays', () => {
    render(<SkillsCatalogPanel />);
    fireEvent.click(screen.getByText('New skill'));
    fireEvent.change(screen.getByPlaceholderText('my-skill'), { target: { value: 'divi' } });
    fireEvent.click(screen.getByText('Create'));
    expect(chat.pushNotification).toHaveBeenCalledWith(expect.objectContaining({
      type: 'error', message: '"divi" already exists. Pick a different name.',
    }));
    expect(screen.getByRole('button', { name: /divi/ })).toBeTruthy();
  });
});
