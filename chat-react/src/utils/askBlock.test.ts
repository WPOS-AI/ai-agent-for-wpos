import { describe, it, expect } from 'vitest';
import { extractAskBlock, stripAskBlock, extractNumberedQuestion } from './askBlock';

/**
 * The ask block contract.
 *
 * This is the protocol that lets the agent ask a structured question when
 * AskUserQuestion is unavailable: it emits a fenced ```ask block and ends its
 * turn, and the UI turns that into the "Questions for you" panel.
 *
 * Two rules are easy to get backwards and are pinned explicitly:
 *   - the FIRST ask block wins (a question is a single prompt), which is the
 *     opposite of the todos block, where the LAST wins because it is a snapshot;
 *   - a still-streaming block must render as nothing at all — never as raw JSON.
 *
 * The numbered-question fallback is the noisiest surface in the panel: it
 * decides whether ordinary assistant prose gets hijacked into a choice UI. Its
 * tests are therefore mostly about what must NOT open a panel.
 */

/** A fenced ask block carrying the given JSON. */
function block(json: unknown): string {
  return '```ask\n' + JSON.stringify(json) + '\n```';
}

const oneQuestion = {
  questions: [
    {
      question: 'Which section should I edit?',
      header: 'Section',
      options: [{ label: 'Hero' }, { label: 'Features', description: 'The three-up grid' }],
    },
  ],
};

// --- extractAskBlock --------------------------------------------------------

describe('extractAskBlock', () => {
  it('parses the { questions: [...] } wrapper shape', () => {
    const parsed = extractAskBlock(block(oneQuestion));

    expect(parsed).toHaveLength(1);
    expect(parsed?.[0].question).toBe('Which section should I edit?');
    expect(parsed?.[0].header).toBe('Section');
    expect(parsed?.[0].options[1]).toEqual({ label: 'Features', description: 'The three-up grid' });
  });

  it('parses a bare array as well as the wrapper', () => {
    const parsed = extractAskBlock(block(oneQuestion.questions));

    expect(parsed).toHaveLength(1);
    expect(parsed?.[0].question).toBe('Which section should I edit?');
  });

  it('keeps multiSelect when the agent sets it', () => {
    const parsed = extractAskBlock(
      block({ questions: [{ question: 'Which features?', multiSelect: true, options: [{ label: 'A' }] }] }),
    );

    expect(parsed?.[0].multiSelect).toBe(true);
  });

  it('carries several questions through in order', () => {
    const parsed = extractAskBlock(
      block({
        questions: [
          { question: 'First?', options: [{ label: 'a' }] },
          { question: 'Second?', options: [{ label: 'b' }] },
        ],
      }),
    );

    expect(parsed?.map((q) => q.question)).toEqual(['First?', 'Second?']);
  });

  /**
   * The opposite of the todos rule, and the reason both are pinned: a question
   * is a single prompt, so a second block cannot supersede the first.
   */
  it('takes the FIRST block when a message carries several', () => {
    const content = [
      block({ questions: [{ question: 'First block?', options: [{ label: 'a' }] }] }),
      block({ questions: [{ question: 'Second block?', options: [{ label: 'b' }] }] }),
    ].join('\n\n');

    expect(extractAskBlock(content)?.[0].question).toBe('First block?');
  });

  it('drops entries that are missing a question string or an options array', () => {
    const parsed = extractAskBlock(
      block({
        questions: [
          { question: 'Valid?', options: [{ label: 'a' }] },
          { question: 'No options' },
          { options: [{ label: 'no question' }] },
          { question: 42, options: [] },
          null,
        ],
      }),
    );

    expect(parsed).toHaveLength(1);
    expect(parsed?.[0].question).toBe('Valid?');
  });

  it('accepts a question with an empty options array', () => {
    const parsed = extractAskBlock(block({ questions: [{ question: 'Open ended?', options: [] }] }));

    expect(parsed).toHaveLength(1);
    expect(parsed?.[0].options).toEqual([]);
  });

  it('returns null for a block that has not finished streaming', () => {
    expect(extractAskBlock('```ask\n{"questions":[{"question":"Half arri')).toBeNull();
  });

  it.each([
    ['no block at all', 'Just a normal reply.'],
    ['empty input', ''],
    ['undefined input', undefined],
    ['malformed JSON', '```ask\n{not json}\n```'],
    ['an empty question list', block({ questions: [] })],
    ['a list with no valid entries', block({ questions: [{ question: 'No options' }] })],
  ])('returns null for %s', (_label, content) => {
    expect(extractAskBlock(content as string | undefined)).toBeNull();
  });
});

// --- stripAskBlock ----------------------------------------------------------

describe('stripAskBlock', () => {
  it('removes a closed block and trims what is left', () => {
    const content = `Before.\n\n${block(oneQuestion)}\n\nAfter.`;

    const stripped = stripAskBlock(content);

    expect(stripped).not.toContain('```ask');
    expect(stripped).toContain('Before.');
    expect(stripped).toContain('After.');
  });

  /** The streaming case: no closing fence yet, and raw JSON must not appear. */
  it('removes a still-open block so raw JSON never reaches the user', () => {
    const content = 'Let me check.\n\n```ask\n{"questions":[{"question":"Half a quest';

    const stripped = stripAskBlock(content);

    expect(stripped).toBe('Let me check.');
    expect(stripped).not.toContain('{');
  });

  it('leaves ordinary content untouched', () => {
    expect(stripAskBlock('Nothing to strip.')).toBe('Nothing to strip.');
  });

  it('does not touch a fenced block of another language', () => {
    const content = '```json\n{"questions":[]}\n```';

    expect(stripAskBlock(content)).toBe(content);
  });

  it.each([
    ['empty string', ''],
    ['undefined', undefined],
  ])('returns an empty string for %s', (_label, input) => {
    expect(stripAskBlock(input as string | undefined)).toBe('');
  });
});

// --- extractNumberedQuestion ------------------------------------------------

describe('extractNumberedQuestion', () => {
  it('recognises a question followed by a numbered list', () => {
    const parsed = extractNumberedQuestion('Which section should I edit?\n1. Hero\n2. Features\n3. Footer');

    expect(parsed?.question).toBe('Which section should I edit?');
    expect(parsed?.options.map((o) => o.label)).toEqual(['Hero', 'Features', 'Footer']);
  });

  it.each([
    ['dots', '1. Hero\n2. Features'],
    ['parens', '1) Hero\n2) Features'],
    ['dashes', '1 - Hero\n2 - Features'],
    ['colons', '1: Hero\n2: Features'],
  ])('accepts %s as list markers', (_label, list) => {
    const parsed = extractNumberedQuestion(`Which one?\n${list}`);

    expect(parsed?.options).toHaveLength(2);
  });

  it('strips markdown emphasis from option labels', () => {
    const parsed = extractNumberedQuestion('Which one?\n1. **Hero**\n2. _Features_');

    expect(parsed?.options.map((o) => o.label)).toEqual(['Hero', 'Features']);
  });

  it('finds the question when it comes after the list', () => {
    const parsed = extractNumberedQuestion('1. Hero\n2. Features\n\nWhich should I edit?');

    expect(parsed?.question).toBe('Which should I edit?');
  });

  /**
   * The guard that matters most. Before it existed, every conversational
   * question opened a panel that just duplicated the composer.
   */
  it('does not hijack an open-ended question with no choices', () => {
    expect(extractNumberedQuestion('Want me to fix the broken image or make other changes?')).toBeNull();
    expect(extractNumberedQuestion('How can I help?')).toBeNull();
  });

  it('needs at least two options', () => {
    expect(extractNumberedQuestion('Which one?\n1. Only choice')).toBeNull();
  });

  it('needs an actual question, not just a numbered list', () => {
    expect(extractNumberedQuestion('Here is what I did.\n1. Edited the hero\n2. Fixed the footer')).toBeNull();
  });

  /** Digits inside code must never be read as choices. */
  it('ignores numbered lines inside a fenced code block', () => {
    const content = 'Which one?\n```\n1. not a choice\n2. also not\n```';

    expect(extractNumberedQuestion(content)).toBeNull();
  });

  it('ignores numbered content inside inline code', () => {
    const content = 'Which one?\nRun `1. npm install` and `2. npm test`';

    expect(extractNumberedQuestion(content)).toBeNull();
  });

  it.each([
    ['empty string', ''],
    ['undefined', undefined],
    ['whitespace only', '   \n  \n'],
  ])('returns null for %s', (_label, input) => {
    expect(extractNumberedQuestion(input as string | undefined)).toBeNull();
  });

  it('takes the closest preceding question when several are present', () => {
    const parsed = extractNumberedQuestion('Is that ok?\n\nWhich section should I edit?\n1. Hero\n2. Footer');

    expect(parsed?.question).toBe('Which section should I edit?');
  });
});

// --- the two block contracts together ---------------------------------------

describe('ask and todos blocks side by side', () => {
  it('strips only its own block, leaving the other for its own parser', async () => {
    const { stripTodosBlock } = await import('./todosBlock');
    const content = [
      'Plan and question:',
      '```todos\n{"todos":[{"content":"Do it"}]}\n```',
      '```ask\n{"questions":[{"question":"Ready?","options":[{"label":"Yes"}]}]}\n```',
    ].join('\n\n');

    // Each parser still sees its own block in the raw content...
    expect(extractAskBlock(content)?.[0].question).toBe('Ready?');

    // ...and the display text is what survives BOTH strips, as Message.tsx does it.
    expect(stripTodosBlock(stripAskBlock(content))).toBe('Plan and question:');
  });
});
