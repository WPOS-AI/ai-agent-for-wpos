/**
 * WI-30 — pins the shipped ```ask fence path: `Message.tsx` parses the fence the
 * v12 system prompt tells the agent to emit and hands it to `QuestionBlock.tsx`,
 * which renders the "Questions for you" panel and builds the answer payload.
 *
 * This is the second half of the cross-repo pin. The ask fixtures below are
 * copied VERBATIM out of the active v12 system prompt (see the citation on each
 * one), so an edit on either side of the contract breaks this suite.
 *
 * What is pinned here:
 *   • the verbatim v12 ```ask payload renders as the question panel, and the raw
 *     JSON never reaches the chat bubble;
 *   • the gates Message.tsx puts on that panel (last assistant message, not
 *     streaming, no AskUserQuestion tool);
 *   • malformed fences — unclosed (mid-stream), empty question list, bad JSON,
 *     a second fence in one message — behave exactly as they do today. Several
 *     are lossy or inconsistent with the ```todos stripper; they are PINNED,
 *     not fixed (§5.5);
 *   • QuestionBlock's own answer mechanics: the auto-appended free-text option
 *     v12 promises, the submit gate, the payload shape, the answered recap and
 *     the question-presence registration.
 */
import '@testing-library/jest-dom/vitest';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { QuestionBlock, type Question } from '@/components/chat/QuestionBlock';
import { questionPresenceBus } from '@/services/questionPresenceBus';
import type { Message as MessageType } from '@/types';

/* This file renders the whole question panel 45 times over, and its heaviest
   cases sit at 2.5-4s against vitest's 5s default. That was survivable when
   the suite was smaller; as it grew, those two started tipping over under
   parallel load while passing every time in isolation. The tests are slow,
   not wrong, so they get room rather than a retry or a skip. */
vi.setConfig({ testTimeout: 20000 });

/* Message.tsx reads the chat context for `sendMessage` / `isProcessing`. The
 * context is a collaborator here, not the unit under test — the units are
 * Message's private ask-fence parser and QuestionBlock. */
const { sendMessage } = vi.hoisted(() => ({ sendMessage: vi.fn() }));

vi.mock('@/context/ChatContext', () => ({
  useChat: () => ({
    sendMessage,
    sendQuestionAnswer: vi.fn(),
    sendRevisionSelection: vi.fn(),
    openArtifactPreview: vi.fn(),
    openPagePreview: vi.fn(),
    isProcessing: false,
  }),
}));

/* ─────────────────────────── v12 prompt fixtures ───────────────────────────
 * Source of truth: backend/src/agents/prompts/general/v12.md — the
 * version selected by backend/src/agents/prompts/manifest.json:5.
 * ------------------------------------------------------------------------- */

/** VERBATIM — backend/src/agents/prompts/general/v12.md:576
 *  (the only ```ask payload the prompt shows the agent). */
const V12_ASK =
  '{"questions":[{"question":"What kind of page?","header":"Page type","multiSelect":false,"options":[{"label":"Landing","description":"One focused page"},{"label":"About"},{"label":"Contact"},{"label":"Pricing"}]},{"question":"What\'s it about?","header":"Topic","options":[{"label":"I\'ll describe it"}]}]}';

/** VERBATIM — backend/src/agents/prompts/general/v12.md:580
 *  ("optionally with ONE short intro line before it"). */
const V12_ASK_INTRO = 'A couple of quick questions:';

/** VERBATIM — backend/src/agents/prompts/general/v12.md:549. */
const V12_TODOS =
  '{"todos":[{"content":"Create pricing widget","status":"in_progress"},{"content":"Add tier content and styling","status":"pending"},{"content":"Add to page","status":"pending"}]}';

const askFence = (payload: string): string => '```ask\n' + payload + '\n```';
const todosFence = (payload: string): string => '```todos\n' + payload + '\n```';

async function renderAssistantMessage(
  content: string,
  over: Partial<MessageType> = {},
): Promise<void> {
  const { Message } = await import('@/components/chat/Message');
  render(
    <Message
      message={{ id: 'assistant-1', role: 'assistant', content, timestamp: 1, ...over }}
      isLastAssistant
    />,
  );
}

const questionPanel = () => screen.queryByText('Questions for you');
const optionRows = () => screen.queryAllByRole('radio').concat(screen.queryAllByRole('checkbox'));
const submitControl = () => screen.getByText('Submit');

beforeEach(() => {
  sendMessage.mockClear();
});

afterEach(() => {
  cleanup();
});

describe('the ```ask fence the v12 system prompt tells the agent to emit', () => {
  it('renders the question panel for the verbatim v12 payload', async () => {
    await renderAssistantMessage(V12_ASK_INTRO + '\n\n' + askFence(V12_ASK));

    expect(questionPanel(), 'the verbatim v12 ask payload opens the question panel').toBeInTheDocument();
    expect(
      screen.getByRole('heading', { level: 3 }).textContent,
      "the panel opens on the payload's first question",
    ).toBe('What kind of page?');
  });

  it('keeps the intro line but never shows the raw ask JSON in the bubble', async () => {
    await renderAssistantMessage(V12_ASK_INTRO + '\n\n' + askFence(V12_ASK));

    expect(screen.getByText(V12_ASK_INTRO), 'the one-line intro v12 allows stays visible').toBeInTheDocument();
    expect(
      document.body.textContent,
      'the raw questions JSON must never reach the chat bubble',
    ).not.toContain('"questions"');
  });

  it('pages through every question the payload carries', async () => {
    await renderAssistantMessage(askFence(V12_ASK));

    expect(
      screen.getByText('Question 1 of 2'),
      'the v12 example carries two questions, so the pager counts two steps',
    ).toBeInTheDocument();
  });

  it('adds the free-text option v12 promises the agent it does not have to include', async () => {
    await renderAssistantMessage(askFence(V12_ASK));

    // v12.md:572-573 — 'A free-text "Type your answer…" option is ADDED
    // automatically — you don't need to include one'.
    expect(
      optionRows(),
      'the four v12 options are joined by an auto-appended free-text row',
    ).toHaveLength(5);
    expect(
      screen.getByText('Something else'),
      'the auto-appended row is labelled "Something else"',
    ).toBeInTheDocument();
  });

  it('shows an option’s description instead of its label when the agent supplies both', async () => {
    // pins current shipped behavior (WI-30) — see PR body. v12 documents
    // `label` + optional `description`; the renderer prints `description ||
    // label`, so the "Landing" label is replaced by "One focused page" and the
    // short label the user is meant to scan never appears.
    await renderAssistantMessage(askFence(V12_ASK));

    expect(
      screen.getByText('One focused page'),
      'the description is what the option row displays',
    ).toBeInTheDocument();
    expect(
      screen.queryByText('Landing'),
      'and the label it belongs to is not rendered at all',
    ).not.toBeInTheDocument();
  });

  it('keeps a ```todos block and an ```ask block in one message out of the bubble', async () => {
    await renderAssistantMessage(
      [V12_ASK_INTRO, todosFence(V12_TODOS), askFence(V12_ASK)].join('\n\n'),
    );

    expect(questionPanel(), 'the ask panel still opens alongside a task list').toBeInTheDocument();
    expect(document.body.textContent, 'the task JSON is stripped').not.toContain('"todos"');
    expect(document.body.textContent, 'the questions JSON is stripped').not.toContain('"questions"');
  });

  it('leaves a fence tagged with any other language in the rendered message', async () => {
    await renderAssistantMessage('```js\nconst questions = [];\n```');

    expect(questionPanel(), 'a ```js fence never opens the question panel').not.toBeInTheDocument();
    expect(
      document.body.textContent,
      'and the code block is rendered as ordinary markdown',
    ).toContain('const questions = []');
  });
});

describe('malformed ```ask fences', () => {
  it('shows no question panel while the closing fence is still streaming in', async () => {
    await renderAssistantMessage(V12_ASK_INTRO + '\n```ask\n' + V12_ASK.slice(0, 60));

    expect(
      questionPanel(),
      'an unclosed block is not yet trustworthy, so no panel opens',
    ).not.toBeInTheDocument();
    expect(
      document.body.textContent,
      'the half-written JSON is hidden rather than flashed at the user',
    ).not.toContain('"questions"');
  });

  it('shows no question panel for an empty questions array', async () => {
    // pins current shipped behavior (WI-30) — see PR body: an ask fence that
    // parses cleanly but carries nothing is dropped in silence.
    await renderAssistantMessage(V12_ASK_INTRO + '\n\n' + askFence('{"questions":[]}'));

    expect(questionPanel(), 'an empty question list opens no panel').not.toBeInTheDocument();
    expect(
      screen.getByText(V12_ASK_INTRO),
      'only the intro line survives, so the turn ends with no way to answer',
    ).toBeInTheDocument();
  });

  it('shows no question panel when the payload is not valid JSON', async () => {
    // pins current shipped behavior (WI-30) — see PR body: the block is stripped
    // from the bubble AND yields no panel, so a JSON slip loses the questions.
    await renderAssistantMessage(
      V12_ASK_INTRO + '\n\n' + askFence('{"questions":[{"question":"What kind of page?",}]}'),
    );

    expect(questionPanel(), 'a JSON syntax error opens no panel').not.toBeInTheDocument();
    expect(
      document.body.textContent,
      'and the broken payload is stripped from the bubble regardless',
    ).not.toContain('"questions"');
  });

  it('drops entries that carry no options array but keeps the usable ones', async () => {
    await renderAssistantMessage(
      askFence('{"questions":[{"question":"No options here"},{"question":"Which page?","options":[{"label":"Home"}]}]}'),
    );

    expect(
      screen.getByRole('heading', { level: 3 }).textContent,
      'the shape guard skips the entry with no options',
    ).toBe('Which page?');
    expect(
      screen.getByText('Question 1 of 1'),
      'only the well-formed question is paged',
    ).toBeInTheDocument();
  });

  it('leaves a second ask fence in the same message visible as raw JSON', async () => {
    // pins current shipped behavior (WI-30) — see PR body. `stripAskBlock` uses
    // a NON-global regex (unlike `stripTodosBlock`), so only the first fence is
    // removed; a second one is rendered as a raw JSON code block in the chat.
    const second = '{"questions":[{"question":"Second batch?","options":[{"label":"Yes"}]}]}';
    await renderAssistantMessage(askFence(V12_ASK) + '\n\n' + askFence(second));

    expect(
      screen.getByRole('heading', { level: 3 }).textContent,
      'only the first fence drives the panel',
    ).toBe('What kind of page?');
    expect(
      document.body.textContent,
      'the second fence leaks into the bubble as raw JSON',
    ).toContain('Second batch?');
  });
});

describe('the gates Message.tsx puts on the question panel', () => {
  it('holds the panel back until the message has finished streaming', async () => {
    await renderAssistantMessage(askFence(V12_ASK), { isStreaming: true });

    expect(
      questionPanel(),
      'a complete fence mid-stream still waits for the message to settle',
    ).not.toBeInTheDocument();
  });

  it('opens the panel only on the final assistant message of the chat', async () => {
    const { Message } = await import('@/components/chat/Message');
    render(
      <Message
        message={{
          id: 'assistant-1',
          role: 'assistant',
          content: V12_ASK_INTRO + '\n\n' + askFence(V12_ASK),
          timestamp: 1,
        }}
        isLastAssistant={false}
      />,
    );

    expect(
      questionPanel(),
      'an older answered turn must not re-open its question panel',
    ).not.toBeInTheDocument();
    expect(
      document.body.textContent,
      'but the raw JSON stays stripped from the scrollback',
    ).not.toContain('"questions"');
  });
});

/* ─────────────────────── QuestionBlock's own mechanics ─────────────────────── */

const singleQuestion: Question[] = [
  {
    question: 'What kind of page?',
    header: 'Page type',
    multiSelect: false,
    options: [{ label: 'Landing' }, { label: 'About' }],
  },
];

/** Two questions — the shape "Auto answer" used to decide all at once. */
const twoQuestions: Question[] = [
  ...singleQuestion,
  {
    question: 'What is it about?',
    header: 'Topic',
    options: [{ label: 'My business' }, { label: 'A side project' }],
  },
];

function renderBlock(questions: Question[], props: Partial<React.ComponentProps<typeof QuestionBlock>> = {}) {
  const onSubmit = vi.fn();
  render(<QuestionBlock questions={questions} onSubmit={onSubmit} {...props} />);
  return { onSubmit };
}

describe('answering a question panel', () => {
  it('refuses to submit until the user has chosen something', async () => {
    const user = userEvent.setup();
    const { onSubmit } = renderBlock(singleQuestion);

    expect(
      submitControl(),
      'the submit control starts out disabled',
    ).toHaveAttribute('aria-disabled', 'true');

    await user.click(submitControl());
    expect(onSubmit, 'clicking it while disabled sends nothing').not.toHaveBeenCalled();

    await user.click(screen.getByText('Landing'));
    expect(
      submitControl(),
      'picking an option enables the submit control',
    ).toHaveAttribute('aria-disabled', 'false');
  });

  it('sends the chosen label keyed by the question header', async () => {
    const user = userEvent.setup();
    const { onSubmit } = renderBlock(singleQuestion);

    await user.click(screen.getByText('About'));
    await user.click(submitControl());

    expect(
      onSubmit,
      'a single-select answer is a plain string under the header key',
    ).toHaveBeenCalledWith({ 'Page type': 'About' });
  });

  it('keys the answer by position when the agent omitted a header', async () => {
    const user = userEvent.setup();
    const { onSubmit } = renderBlock([{ question: 'Which page?', options: [{ label: 'Home' }] }]);

    await user.click(screen.getByText('Home'));
    await user.click(submitControl());

    expect(
      onSubmit,
      'a headerless question falls back to a question_N key',
    ).toHaveBeenCalledWith({ question_0: 'Home' });
  });

  it('replaces the previous choice on a single-select question', async () => {
    const user = userEvent.setup();
    const { onSubmit } = renderBlock(singleQuestion);

    await user.click(screen.getByText('Landing'));
    await user.click(screen.getByText('About'));
    await user.click(submitControl());

    expect(
      onSubmit,
      'the second pick replaces the first rather than adding to it',
    ).toHaveBeenCalledWith({ 'Page type': 'About' });
  });

  it('lets a second click on a single-select option clear it', async () => {
    const user = userEvent.setup();
    const { onSubmit } = renderBlock(singleQuestion);

    await user.click(screen.getByText('Landing'));
    await user.click(screen.getByText('Landing'));

    expect(
      submitControl(),
      'clearing the only choice disables submit again',
    ).toHaveAttribute('aria-disabled', 'true');

    await user.click(submitControl());
    expect(onSubmit, 'a cleared selection does not submit').not.toHaveBeenCalled();
  });

  it('accumulates choices as a list on a multiSelect question', async () => {
    const user = userEvent.setup();
    const { onSubmit } = renderBlock([
      {
        question: 'Which sections?',
        header: 'Sections',
        multiSelect: true,
        options: [{ label: 'Hero' }, { label: 'Features' }, { label: 'Pricing' }],
      },
    ]);

    await user.click(screen.getByText('Hero'));
    await user.click(screen.getByText('Pricing'));
    await user.click(submitControl());

    expect(
      onSubmit,
      'a multiSelect answer is a list in the order the user picked',
    ).toHaveBeenCalledWith({ Sections: ['Hero', 'Pricing'] });
  });

  it('lets a second click on a multiSelect option take it back', async () => {
    const user = userEvent.setup();
    const { onSubmit } = renderBlock([
      {
        question: 'Which sections?',
        header: 'Sections',
        multiSelect: true,
        options: [{ label: 'Hero' }, { label: 'Features' }],
      },
    ]);

    await user.click(screen.getByText('Hero'));
    await user.click(screen.getByText('Features'));
    await user.click(screen.getByText('Hero'));
    await user.click(submitControl());

    expect(onSubmit, 'the de-selected option is left out of the answer').toHaveBeenCalledWith({
      Sections: ['Features'],
    });
  });
});

describe('the free-text "Something else" option', () => {
  it('is appended whenever the agent did not offer one', () => {
    renderBlock(singleQuestion);

    expect(
      optionRows(),
      "the agent's two options are joined by the free-text row",
    ).toHaveLength(3);
  });

  it('is not duplicated when the agent already offers an "Other" option', () => {
    renderBlock([
      {
        question: 'Which page?',
        options: [{ label: 'Home' }, { label: 'Other (specify)' }],
      },
    ]);

    expect(
      optionRows(),
      'a loose "Other…" match counts as the free-text row, so none is appended',
    ).toHaveLength(2);
  });

  it('recognises the free-text option from its description alone', () => {
    renderBlock([
      {
        question: 'Which page?',
        options: [{ label: 'Home' }, { label: 'Pick', description: 'Something else entirely' }],
      },
    ]);

    expect(
      optionRows(),
      'the "Other/Something else" match also looks at the description',
    ).toHaveLength(2);
  });

  it('holds the submit gate closed until the user actually types an answer', async () => {
    const user = userEvent.setup();
    renderBlock(singleQuestion);

    await user.click(screen.getByText('Something else'));
    expect(
      submitControl(),
      'selecting the free-text row alone is not an answer',
    ).toHaveAttribute('aria-disabled', 'true');

    await user.type(screen.getByPlaceholderText('Type your answer…'), 'A docs hub');
    expect(
      submitControl(),
      'typing into it opens the gate',
    ).toHaveAttribute('aria-disabled', 'false');
  });

  it('sends the typed text in place of the option label', async () => {
    const user = userEvent.setup();
    const { onSubmit } = renderBlock(singleQuestion);

    await user.click(screen.getByText('Something else'));
    await user.type(screen.getByPlaceholderText('Type your answer…'), 'A docs hub');
    await user.click(submitControl());

    expect(
      onSubmit,
      'the custom text replaces the literal "Something else" label',
    ).toHaveBeenCalledWith({ 'Page type': 'A docs hub' });
  });

  it('drops the typed answer the moment a listed option is picked instead', async () => {
    const user = userEvent.setup();
    const { onSubmit } = renderBlock([
      {
        question: 'Which sections?',
        header: 'Sections',
        multiSelect: true,
        options: [{ label: 'Hero' }, { label: 'Features' }],
      },
    ]);

    await user.click(screen.getByText('Something else'));
    await user.type(screen.getByPlaceholderText('Type your answer…'), 'A custom section');
    await user.click(screen.getByText('Hero'));
    await user.click(submitControl());

    expect(
      onSubmit,
      'the custom answer and the listed options are mutually exclusive',
    ).toHaveBeenCalledWith({ Sections: ['Hero'] });
  });
});

describe('options that ask the user to type something', () => {
  /** The reported shape: the agent's option tells the user to type below it. */
  const addressQuestion: Question[] = [
    {
      question: 'Which contact address should the privacy page use?',
      header: 'Contact',
      options: [
        { label: 'Address: privacy@ (type the full address below)' },
        { label: 'Use the admin email' },
      ],
    },
  ];
  const ADDRESS_LABEL = 'Address: privacy@ (type the full address below)';

  it('recognises typing-invites without catching ordinary options', async () => {
    const { optionInvitesTyping } = await import('@/components/chat/QuestionBlock');
    for (const label of [ADDRESS_LABEL, 'Enter your email', "I'll describe it", 'Custom (please specify)', 'Type it in']) {
      expect(optionInvitesTyping({ label }), `"${label}" invites typing`).toBe(true);
    }
    for (const label of ['Landing', 'Page type', 'Use the admin email', 'Hero', 'Post type archive']) {
      expect(optionInvitesTyping({ label }), `"${label}" is an ordinary option`).toBe(false);
    }
  });

  it('gives the option a field and sends the typed text with its label', async () => {
    const user = userEvent.setup();
    const { onSubmit } = renderBlock(addressQuestion);

    await user.click(screen.getByText(ADDRESS_LABEL));
    await user.type(screen.getByLabelText(`Details for ${ADDRESS_LABEL}`), 'privacy@example.com');
    await user.click(submitControl());

    expect(
      onSubmit,
      'the agent receives what the user typed, not just the option label',
    ).toHaveBeenCalledWith({ Contact: `${ADDRESS_LABEL} — privacy@example.com` });
  });

  it('carries text typed into "Something else" over when the typing option is then ticked', async () => {
    // The reported bug: user types the address into "Something else", then
    // ticks the option that told them to type it — the typed text vanished
    // and the agent got only the label.
    const user = userEvent.setup();
    const { onSubmit } = renderBlock(addressQuestion);

    await user.click(screen.getByText('Something else'));
    await user.type(screen.getByPlaceholderText('Type your answer…'), 'privacy@example.com');
    await user.click(screen.getByText(ADDRESS_LABEL));

    expect(
      screen.getByLabelText(`Details for ${ADDRESS_LABEL}`),
      'the typed text moves into the option’s own field',
    ).toHaveValue('privacy@example.com');

    await user.click(submitControl());
    expect(onSubmit).toHaveBeenCalledWith({ Contact: `${ADDRESS_LABEL} — privacy@example.com` });
  });

  it('keeps each question’s typed text when paging between questions', async () => {
    const user = userEvent.setup();
    const { onSubmit } = renderBlock([
      { question: 'Business name?', header: 'Name', options: [{ label: 'Keep current' }] },
      ...addressQuestion,
    ]);

    await user.click(screen.getByText('Something else'));
    await user.type(screen.getByPlaceholderText('Type your answer…'), 'Acme Ltd');
    await user.click(screen.getByText('Next'));

    await user.click(screen.getByText(ADDRESS_LABEL));
    await user.type(screen.getByLabelText(`Details for ${ADDRESS_LABEL}`), 'privacy@acme.test');

    await user.click(screen.getByLabelText('Previous question'));
    expect(
      screen.getByPlaceholderText('Type your answer…'),
      'question 1 still shows its typed answer after paging back',
    ).toHaveValue('Acme Ltd');

    await user.click(screen.getByText('Next'));
    expect(
      screen.getByLabelText(`Details for ${ADDRESS_LABEL}`),
      'question 2 still shows its typed details after paging forward again',
    ).toHaveValue('privacy@acme.test');

    await user.click(submitControl());
    expect(onSubmit).toHaveBeenCalledWith({
      Name: 'Acme Ltd',
      Contact: `${ADDRESS_LABEL} — privacy@acme.test`,
    });
  });

  it('sends the typed text in the chat reply for an ask fence', async () => {
    const user = userEvent.setup();
    await renderAssistantMessage(askFence(JSON.stringify({ questions: addressQuestion })));

    await user.click(screen.getByText(ADDRESS_LABEL));
    await user.type(screen.getByLabelText(`Details for ${ADDRESS_LABEL}`), 'privacy@example.com');
    await user.click(submitControl());

    expect(sendMessage).toHaveBeenCalledWith(`Contact: ${ADDRESS_LABEL} — privacy@example.com`);
  });
});

describe('handing the decision back to the agent', () => {
  it('submits an auto-answer marker naming the question when the user has picked nothing', async () => {
    const user = userEvent.setup();
    const { onSubmit } = renderBlock(singleQuestion);

    await user.click(screen.getByText('Auto answer'));

    expect(
      onSubmit,
      '"Auto answer" bypasses the submit gate and names the question it hands over',
    ).toHaveBeenCalledWith({ _auto: ['Page type'] });
  });

  it('hands over ONLY the auto-answered question, keeping the answers the user gave', async () => {
    // The bug this pins: "Auto answer" was a batch-wide flag, so one click on
    // one question auto-answered every question in the panel — including the
    // ones the user had already answered themselves.
    const user = userEvent.setup();
    const { onSubmit } = renderBlock(twoQuestions);

    await user.click(screen.getByText('About'));
    await user.click(screen.getByText('Next'));
    await user.click(screen.getByText('Auto answer'));

    expect(
      onSubmit,
      "the user's own answer survives and only the second question is left to the agent",
    ).toHaveBeenCalledWith({ 'Page type': 'About', _auto: ['Topic'] });
  });

  it('moves to the next question instead of submitting when it is not the last one', async () => {
    const user = userEvent.setup();
    const { onSubmit } = renderBlock(twoQuestions);

    await user.click(screen.getByText('Auto answer'));

    expect(onSubmit, 'auto-answering question 1 of 2 submits nothing yet').not.toHaveBeenCalled();
    expect(
      screen.getByText('Question 2 of 2'),
      'the panel advances so the remaining question is still the user’s to answer',
    ).toBeInTheDocument();
  });

  it('takes a question back from the agent when the user pages back and picks an option', async () => {
    const user = userEvent.setup();
    const { onSubmit } = renderBlock(twoQuestions);

    await user.click(screen.getByText('Auto answer'));
    await user.click(screen.getByLabelText('Previous question'));
    await user.click(screen.getByText('About'));
    await user.click(screen.getByText('Next'));
    await user.click(screen.getByText('Auto answer'));

    expect(
      onSubmit,
      'answering an auto-answered question overrides the hand-off',
    ).toHaveBeenCalledWith({ 'Page type': 'About', _auto: ['Topic'] });
  });

  it('marks every question auto when the user auto-answers each one', async () => {
    const user = userEvent.setup();
    const { onSubmit } = renderBlock(twoQuestions);

    await user.click(screen.getByText('Auto answer'));
    await user.click(screen.getByText('Auto answer'));

    expect(
      onSubmit,
      'auto-answering every question hands the whole batch over — one click per question',
    ).toHaveBeenCalledWith({ _auto: ['Page type', 'Topic'] });
  });

  it('replies to the chat on behalf of the user when the panel came from an ask fence', async () => {
    const user = userEvent.setup();
    await renderAssistantMessage(askFence(V12_ASK));

    await user.click(screen.getByText('One focused page'));
    await user.click(screen.getByText('Next'));
    await user.click(screen.getByText("I'll describe it"));
    await user.click(submitControl());

    expect(
      sendMessage,
      'the answers are sent back as a normal chat message, one "header: answer" line each',
    ).toHaveBeenCalledWith('Page type: Landing\nTopic: I\'ll describe it');
  });

  it('names every question it hands over when the user auto-answers them all', async () => {
    const user = userEvent.setup();
    await renderAssistantMessage(askFence(V12_ASK));

    // Once per question — the v12 payload carries two.
    await user.click(screen.getByText('Auto answer'));
    await user.click(screen.getByText('Auto answer'));

    expect(
      sendMessage,
      'each auto-answered question is its own line, so the sent message shows which ones the agent decides',
    ).toHaveBeenCalledWith(
      'Page type: Auto answer — use your best judgment\nTopic: Auto answer — use your best judgment',
    );
  });

  it('keeps the answered question in the reply and hands over only the auto-answered one', async () => {
    const user = userEvent.setup();
    await renderAssistantMessage(askFence(V12_ASK));

    await user.click(screen.getByText('One focused page'));
    await user.click(screen.getByText('Next'));
    await user.click(screen.getByText('Auto answer'));

    expect(
      sendMessage,
      "the user's answer stands, and the handed-over question is listed in the order it was asked",
    ).toHaveBeenCalledWith(
      'Page type: Landing\nTopic: Auto answer — use your best judgment',
    );
  });
});

describe('the answered recap', () => {
  it('replaces the live panel with a collapsed recap once the user submits', async () => {
    const user = userEvent.setup();
    renderBlock(singleQuestion);

    await user.click(screen.getByText('About'));
    await user.click(submitControl());

    expect(questionPanel(), 'the live question pill is gone after submitting').not.toBeInTheDocument();
    expect(screen.getByText('Your answers'), 'a recap card takes its place').toBeInTheDocument();
    expect(
      screen.queryByText('About'),
      'the recap starts collapsed, so the answer itself is hidden',
    ).not.toBeInTheDocument();
  });

  it('reveals the question and its answer when the recap is expanded', async () => {
    const user = userEvent.setup();
    renderBlock(singleQuestion);

    await user.click(screen.getByText('About'));
    await user.click(submitControl());
    await user.click(screen.getByRole('button', { expanded: false }));

    expect(
      screen.getByText('What kind of page?'),
      'expanding the recap shows the question that was asked',
    ).toBeInTheDocument();
    expect(
      screen.getByText('About'),
      'and the answer the user gave',
    ).toBeInTheDocument();
  });

  it('mounts straight into the recap for a question answered in an earlier turn', async () => {
    const user = userEvent.setup();
    renderBlock(singleQuestion, {
      answered: true,
      answeredResult: JSON.stringify({ 'Page type': 'About' }),
    });

    expect(
      questionPanel(),
      'a question that already has a tool result never re-opens',
    ).not.toBeInTheDocument();

    await user.click(screen.getByRole('button', { expanded: false }));
    expect(
      screen.getByText('About'),
      'the persisted tool result is replayed as the recorded answer',
    ).toBeInTheDocument();
  });

  it('falls back to a one-line note when the persisted result cannot be read', () => {
    renderBlock(singleQuestion, { answered: true, answeredResult: 'ok, done' });

    expect(
      screen.getByText('Answer submitted'),
      'a non-JSON tool result degrades to a neutral note instead of throwing',
    ).toBeInTheDocument();
  });
});

describe('telling the rest of the chat that a question is pending', () => {
  it('registers presence while the panel is waiting for an answer', () => {
    const before = questionPresenceBus.getSnapshot();
    renderBlock(singleQuestion);

    expect(
      questionPresenceBus.getSnapshot() - before,
      'a live question registers exactly one pending question',
    ).toBe(1);
  });

  it('releases presence as soon as the question is answered', async () => {
    const user = userEvent.setup();
    const before = questionPresenceBus.getSnapshot();
    renderBlock(singleQuestion);

    await user.click(screen.getByText('About'));
    await user.click(submitControl());

    expect(
      questionPresenceBus.getSnapshot(),
      'answering clears the pending-question flag',
    ).toBe(before);
  });

  it('releases presence when the panel unmounts unanswered', () => {
    const before = questionPresenceBus.getSnapshot();
    renderBlock(singleQuestion);
    cleanup();

    expect(
      questionPresenceBus.getSnapshot(),
      'navigating away from an unanswered question must not leak a pending count',
    ).toBe(before);
  });

  it('never registers presence for a question that mounts already answered', () => {
    const before = questionPresenceBus.getSnapshot();
    renderBlock(singleQuestion, { answered: true });

    expect(
      questionPresenceBus.getSnapshot(),
      'a replayed answered question is not pending',
    ).toBe(before);
  });

  it('announces a deliberate expand, so the pickers above the composer move aside', async () => {
    const user = userEvent.setup();
    renderBlock(singleQuestion);
    const pill = screen.getByText('Questions for you');

    /* It mounts expanded, so the first click is the collapse. Nothing is in
       anyone's way on the way DOWN, and announcing there would shut a picker
       the user had just opened. */
    const before = questionPresenceBus.getExpandTick();
    await user.click(pill);
    expect(questionPresenceBus.getExpandTick(), 'collapsing asks for nothing').toBe(before);

    await user.click(pill);
    expect(
      questionPresenceBus.getExpandTick() - before,
      'opening the question by hand asks the rest of the stack to fold away',
    ).toBe(1);
  });
});

describe('where the live panel is rendered', () => {
  it('floats into the chat input stack when that slot exists', async () => {
    const slot = document.createElement('div');
    slot.id = 'wpc-question-slot';
    document.body.appendChild(slot);

    try {
      await renderAssistantMessage(askFence(V12_ASK));
      expect(
        within(slot).getByText('Questions for you'),
        'the active question pill floats above the chat input, not inline in the scrollback',
      ).toBeInTheDocument();
    } finally {
      slot.remove();
    }
  });

  it('stays inline in the message when the input-stack slot is missing', async () => {
    await renderAssistantMessage(askFence(V12_ASK));

    expect(
      questionPanel(),
      'with no slot to portal into the panel still renders where the question was asked',
    ).toBeInTheDocument();
  });
});
