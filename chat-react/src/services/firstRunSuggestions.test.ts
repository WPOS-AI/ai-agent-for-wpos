/**
 * First-run starter suggestions: the rules, with no React.
 *
 *   when the cards show    for everyone, unless the Settings switch is off or the
 *                          out-of-credits modal is up. No first-time detection.
 *   the three prompts      exactly the wording in docs/research/first-run-suggestions.md
 *   starter in the box     replaces an untouched starter, never a typed draft,
 *                          selects its [placeholder], and holds one send while
 *                          the placeholder is still there
 */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import en from '../i18n/locales/en.json';
import {
  FIRST_RUN_MODE_KEY,
  FIRST_RUN_SUGGESTIONS,
  findStarterPlaceholder,
  getFirstRunMode,
  placeholderHold,
  planStarterFill,
  readFirstRunMode,
  resetFirstRunModeForTests,
  setFirstRunMode,
  shouldShowFirstRunSuggestions,
  subscribeFirstRunMode,
} from './firstRunSuggestions';

const catalog = en as Record<string, string>;

/** The wording from the research report. A change here is a product decision. */
const REPORT_PROMPTS: Record<string, string> = {
  'build-page':
    'Build a new page for my site: [what the page is for, for example a services page or a landing page for an offer]. Match my current design and use sensible placeholder text where you need to.',
  redesign:
    'Give my site a cleaner, more modern look: better colors, fonts and spacing. Keep my content as it is. Start with [the homepage or a specific page].',
  'start-from-url':
    'Here is a site I like, or my current one: [paste a link]. Look at it and suggest what to build or change on my WordPress site. Show me the plan before you change anything.',
  'what-can-wpos-do':
    'What can you help me with on this site? Look around and suggest three quick wins I could start with.',
};

describe('the three suggestions', () => {
  it('are the three kept from the research, in order of evidence', () => {
    expect(FIRST_RUN_SUGGESTIONS.map((s) => s.id)).toEqual(['build-page', 'redesign', 'start-from-url']);
  });

  it('use the research report prompt wording, character for character', () => {
    for (const s of FIRST_RUN_SUGGESTIONS) {
      expect(catalog[s.promptKey], s.id).toBe(REPORT_PROMPTS[s.id]);
    }
  });

  it('have a title and a helper line in the English catalog', () => {
    for (const s of FIRST_RUN_SUGGESTIONS) {
      expect(catalog[s.titleKey], `${s.id} title`).toBeTruthy();
      expect(catalog[s.helperKey], `${s.id} helper`).toBeTruthy();
    }
    expect(catalog['firstRun.label']).toBeTruthy();
    expect(catalog['composer.fillStarterPlaceholder']).toBeTruthy();
  });

  it('has no capability card any more', () => {
    expect(catalog['firstRun.capabilities.title']).toBeUndefined();
    expect(FIRST_RUN_SUGGESTIONS.some((x) => x.id === ('what-can-wpos-do' as string))).toBe(false);
  });

  it('keep the copy rule: no em-dash joining clauses in anything a user reads', () => {
    for (const key of Object.keys(catalog).filter((k) => k.startsWith('firstRun.') || k === 'composer.fillStarterPlaceholder')) {
      expect(catalog[key], key).not.toMatch(/[—–]/);
    }
  });
});

describe('shouldShowFirstRunSuggestions', () => {
  it('shows by default, for everyone', () => {
    expect(shouldShowFirstRunSuggestions({ creditsExhausted: false })).toBe(true);
  });

  it('hides when out of credits, where a modal already blocks the screen', () => {
    expect(shouldShowFirstRunSuggestions({ creditsExhausted: true })).toBe(false);
  });
});

describe('findStarterPlaceholder', () => {
  it('finds the first [bracketed] part, with its position', () => {
    const text = 'Start with [the homepage] or [a page].';
    expect(findStarterPlaceholder(text)).toEqual({ start: 11, end: 25, text: '[the homepage]' });
  });

  it('is null when there is none', () => {
    expect(findStarterPlaceholder(REPORT_PROMPTS['what-can-wpos-do'])).toBeNull();
  });

  it('three of the four prompts have a placeholder and the capability one does not', () => {
    expect(Object.entries(REPORT_PROMPTS).filter(([, p]) => findStarterPlaceholder(p)).map(([id]) => id))
      .toEqual(['build-page', 'redesign', 'start-from-url']);
  });
});

describe('planStarterFill: putting a starter in the composer', () => {
  const build = REPORT_PROMPTS['build-page'];
  const redesign = REPORT_PROMPTS.redesign;

  it('fills an empty box and selects the placeholder', () => {
    const plan = planStarterFill('', null, build);
    expect(plan.value).toBe(build);
    expect(build.slice(plan.selection.start, plan.selection.end)).toBe(plan.placeholder);
    expect(plan.placeholder?.startsWith('[what the page is for')).toBe(true);
  });

  it('treats a box of only spaces as empty', () => {
    expect(planStarterFill('   ', null, build).value).toBe(build);
  });

  it('replaces a starter the person has not touched, so two cards never stack', () => {
    const first = planStarterFill('', null, build);
    const second = planStarterFill(first.value, first.value, redesign);
    expect(second.value).toBe(redesign);
    expect(redesign.slice(second.selection.start, second.selection.end)).toBe('[the homepage or a specific page]');
  });

  it('keeps what the person typed and adds the starter after it', () => {
    const plan = planStarterFill('I run a bakery.', null, build);
    expect(plan.value).toBe(`I run a bakery. ${build}`);
    expect(plan.value.slice(plan.selection.start, plan.selection.end)).toBe(plan.placeholder);
  });

  it('keeps a starter the person has edited, rather than overwriting their work', () => {
    const first = planStarterFill('', null, build);
    const edited = first.value.replace(first.placeholder as string, 'an About page');
    const plan = planStarterFill(edited, first.value, redesign);
    expect(plan.value.startsWith(edited)).toBe(true);
    expect(plan.value.endsWith(redesign)).toBe(true);
  });

  it('does not double the space after a draft that already ends in one', () => {
    expect(planStarterFill('Hello ', null, build).value).toBe(`Hello ${build}`);
  });

  it('puts the caret at the end when the starter has no placeholder', () => {
    const q = REPORT_PROMPTS['what-can-wpos-do'];
    const plan = planStarterFill('', null, q);
    expect(plan.placeholder).toBeNull();
    expect(plan.selection).toEqual({ start: q.length, end: q.length });
  });
});

describe('placeholderHold: do not send the brackets', () => {
  const ph = '[paste a link]';
  const text = `Here is a site: ${ph}. Look at it.`;

  it('holds the first send and points at the placeholder', () => {
    expect(placeholderHold(text, ph, false)).toEqual({ start: 16, end: 16 + ph.length });
  });

  it('lets the second send through, so nobody is stuck', () => {
    expect(placeholderHold(text, ph, true)).toBeNull();
  });

  it('sends at once when the placeholder was replaced', () => {
    expect(placeholderHold('Here is a site: https://example.com. Look at it.', ph, false)).toBeNull();
  });

  it('sends at once when the starter had no placeholder', () => {
    expect(placeholderHold('What can you help me with?', null, false)).toBeNull();
  });
});

describe("the person's own choice", () => {
  const base = { creditsExhausted: false };

  it('ON shows the cards', () => {
    expect(shouldShowFirstRunSuggestions({ ...base, mode: 'on' })).toBe(true);
  });

  it('OFF hides them', () => {
    expect(shouldShowFirstRunSuggestions({ ...base, mode: 'off' })).toBe(false);
  });

  it('no choice (null or left out) leaves the default in charge: shown', () => {
    expect(shouldShowFirstRunSuggestions({ ...base, mode: null })).toBe(true);
    expect(shouldShowFirstRunSuggestions({ ...base })).toBe(true);
  });

  it('out of credits wins over everything, because a modal blocks the screen', () => {
    expect(shouldShowFirstRunSuggestions({ creditsExhausted: true, mode: 'on' })).toBe(false);
  });
});

describe('the shared choice store', () => {
  beforeEach(() => { localStorage.clear(); resetFirstRunModeForTests(); });

  it('starts as no choice', () => {
    expect(getFirstRunMode()).toBeNull();
  });

  it('remembers a choice in storage and in memory', () => {
    setFirstRunMode('off');
    expect(getFirstRunMode()).toBe('off');
    expect(localStorage.getItem(FIRST_RUN_MODE_KEY)).toBe('off');
    expect(readFirstRunMode()).toBe('off');
  });

  it('reads a choice saved earlier, after a reload', () => {
    localStorage.setItem(FIRST_RUN_MODE_KEY, 'on');
    resetFirstRunModeForTests();
    expect(getFirstRunMode()).toBe('on');
  });

  it('ignores a value it did not write', () => {
    localStorage.setItem(FIRST_RUN_MODE_KEY, 'maybe');
    resetFirstRunModeForTests();
    expect(getFirstRunMode()).toBeNull();
  });

  it('tells every listener on a change, and stops after unsubscribe', () => {
    const a = vi.fn(); const b = vi.fn();
    const offA = subscribeFirstRunMode(a); const offB = subscribeFirstRunMode(b);
    setFirstRunMode('off');
    expect(a).toHaveBeenCalledTimes(1); expect(b).toHaveBeenCalledTimes(1);
    offA();
    setFirstRunMode('on');
    expect(a).toHaveBeenCalledTimes(1); expect(b).toHaveBeenCalledTimes(2);
    offB();
  });

  it('follows a change made in another tab', () => {
    const fn = vi.fn();
    const off = subscribeFirstRunMode(fn);
    localStorage.setItem(FIRST_RUN_MODE_KEY, 'on'); // what the other tab wrote
    window.dispatchEvent(new StorageEvent('storage', { key: FIRST_RUN_MODE_KEY, newValue: 'on' }));
    expect(fn).toHaveBeenCalledTimes(1);
    expect(getFirstRunMode()).toBe('on');
    off();
  });

  it('ignores storage events for other keys', () => {
    const fn = vi.fn();
    const off = subscribeFirstRunMode(fn);
    window.dispatchEvent(new StorageEvent('storage', { key: 'something_else', newValue: 'on' }));
    expect(fn).not.toHaveBeenCalled();
    off();
  });

  it('still works for this visit when storage throws (a private window)', () => {
    const broken = { setItem: () => { throw new Error('blocked'); } };
    expect(() => setFirstRunMode('off', broken)).not.toThrow();
    expect(getFirstRunMode()).toBe('off'); // kept in memory
  });

  it('reads no choice when storage throws or is missing', () => {
    expect(readFirstRunMode({ getItem: () => { throw new Error('blocked'); } })).toBeNull();
    expect(readFirstRunMode(undefined as never)).toBeNull();
  });
});
