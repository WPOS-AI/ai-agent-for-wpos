/**
 * WI-30 — pins the shipped ```todos fence contract in `src/utils/todosBlock.ts`.
 *
 * This is the cross-repo pin between the backend system prompt (which tells the
 * model exactly how to emit the task list) and this plugin (which parses it).
 * Every fixture below is copied VERBATIM out of the active v12 system prompt —
 * see the per-fixture citations — so that if either side of the contract is
 * edited without the other, this suite fails.
 *
 * What is pinned here:
 *   • the JSON payload the v12 prompt tells the agent to emit is parsed into the
 *     Tasks-panel shape (content / status / activeForm);
 *   • the LAST complete block in a turn wins (v12 tells the agent to re-emit an
 *     updated block on every status change);
 *   • the raw block is stripped from the text the chat renders;
 *   • malformed fences — unclosed (mid-stream), empty list, bad JSON, an info
 *     string after the tag, a non-`todos` fence — behave exactly as they do
 *     today. Several of those are lossy; they are PINNED, not fixed (§5.5).
 */
import { describe, expect, it } from 'vitest';
import {
  collectTodoSnapshots,
  extractTodosBlock,
  getMessageTodos,
  settleTodosAtRunEnd,
  stripTodosBlock,
} from '@/utils/todosBlock';
import type { Message, TodoItem, ToolUse } from '@/types';

/* ─────────────────────────── v12 prompt fixtures ───────────────────────────
 * Source of truth: backend/src/agents/prompts/general/v12.md — the
 * version selected by backend/src/agents/prompts/manifest.json:5
 * (`"general": { "active": "v12" }`). The Nest backend reaches the same file
 * through src/claude/legacy-agents.adapter.ts, so v12.md is the single source
 * of truth for both backends.
 * ------------------------------------------------------------------------- */

/** VERBATIM — backend/src/agents/prompts/general/v12.md:549
 *  (the first ```todos payload of the "build a pricing page with 3 tiers" example). */
const V12_TODOS_INITIAL =
  '{"todos":[{"content":"Create pricing widget","status":"in_progress"},{"content":"Add tier content and styling","status":"pending"},{"content":"Add to page","status":"pending"}]}';

/** VERBATIM — backend/src/agents/prompts/general/v12.md:553
 *  (the re-emitted payload after the first task completes). */
const V12_TODOS_UPDATED =
  '{"todos":[{"content":"Create pricing widget","status":"completed"},{"content":"Add tier content and styling","status":"in_progress"},{"content":"Add to page","status":"pending"}]}';

/** VERBATIM — backend/src/agents/prompts/general/v12.md:547 and :556
 *  (the narration the prompt shows the agent writing around the blocks). */
const V12_INTRO = "I'll build a pricing page with 3 tiers and a monthly/yearly toggle.";
const V12_OUTRO = 'All done! The pricing page is live at …';

/** Wraps a payload in the fence exactly as v12.md:548-550 lays it out. */
const todosFence = (payload: string): string => '```todos\n' + payload + '\n```';

const assistantMessage = (over: Partial<Message> = {}): Message => ({
  id: 'assistant-1',
  role: 'assistant',
  content: '',
  timestamp: 1,
  ...over,
});

const tool = (over: Partial<ToolUse> = {}): ToolUse => ({
  id: 'tool-1',
  name: 'TodoWrite',
  displayName: 'TodoWrite',
  input: {},
  status: 'success',
  ...over,
});

describe('the ```todos fence the v12 system prompt tells the agent to emit', () => {
  it('turns the verbatim v12 payload into the Tasks-panel task list', () => {
    const todos = extractTodosBlock(todosFence(V12_TODOS_INITIAL));

    expect(todos, 'the verbatim v12 ```todos payload must parse into a task list').not.toBeNull();
    expect(
      todos!.map((t) => t.content),
      'every task keeps the exact wording the agent emitted, in order',
    ).toEqual(['Create pricing widget', 'Add tier content and styling', 'Add to page']);
    expect(
      todos!.map((t) => t.status),
      'the statuses the v12 example emits survive parsing unchanged',
    ).toEqual(['in_progress', 'pending', 'pending']);
  });

  it('leaves activeForm undefined because the v12 prompt never asks the agent for one', () => {
    const todos = extractTodosBlock(todosFence(V12_TODOS_INITIAL))!;

    expect(
      todos.every((t) => t.activeForm === undefined),
      'v12 documents only `content` and `status`, so no task carries an activeForm subtitle',
    ).toBe(true);
  });

  it('keeps the last re-emitted snapshot when one turn carries several blocks', () => {
    // v12.md:551-555 — the agent re-emits an UPDATED block on each status change,
    // so the newest block is the current state of the Tasks panel.
    const turn = [
      V12_INTRO,
      todosFence(V12_TODOS_INITIAL),
      '- (call tools, brief narration is fine; when the widget is done:)',
      todosFence(V12_TODOS_UPDATED),
      V12_OUTRO,
    ].join('\n');

    const todos = extractTodosBlock(turn)!;

    expect(
      todos.map((t) => t.status),
      'the newest ```todos block wins, so the first task already reads as completed',
    ).toEqual(['completed', 'in_progress', 'pending']);
  });

  it('removes every block from the displayed text while keeping the narration around it', () => {
    const turn = [
      V12_INTRO,
      todosFence(V12_TODOS_INITIAL),
      todosFence(V12_TODOS_UPDATED),
      V12_OUTRO,
    ].join('\n\n');

    const shown = stripTodosBlock(turn);

    expect(shown, 'the raw task JSON must never reach the chat bubble').not.toContain('"todos"');
    expect(shown, "the agent's opening narration survives the strip").toContain(V12_INTRO);
    expect(shown, "the agent's closing narration survives the strip").toContain(V12_OUTRO);
  });

  it('accepts the bare-array payload shape as well as the documented {"todos":[…]} object', () => {
    const bare = '[{"content":"Create pricing widget","status":"in_progress"}]';

    expect(
      extractTodosBlock(todosFence(bare))?.map((t) => t.content),
      'a top-level array is accepted even though v12 documents the object form',
    ).toEqual(['Create pricing widget']);
  });

  it('coerces an unrecognised status to pending rather than dropping the task', () => {
    const payload = '{"todos":[{"content":"Add to page","status":"blocked"}]}';

    expect(
      extractTodosBlock(todosFence(payload))?.[0].status,
      'only in_progress and completed are honoured; anything else falls back to pending',
    ).toBe('pending');
  });

  it('drops entries with no textual content but keeps the rest of the list', () => {
    const payload =
      '{"todos":[{"status":"pending"},{"content":"Add to page","status":"pending"},{"content":42}]}';

    expect(
      extractTodosBlock(todosFence(payload))?.map((t) => t.content),
      'a task is only usable if its `content` is a string',
    ).toEqual(['Add to page']);
  });

  it('reads the same list on repeated calls despite the module-level global regexes', () => {
    const turn = V12_INTRO + '\n' + todosFence(V12_TODOS_INITIAL);

    const first = extractTodosBlock(turn);
    stripTodosBlock(turn);
    const second = extractTodosBlock(turn);

    expect(
      second,
      'the shared /g regexes must not carry lastIndex between calls',
    ).toEqual(first);
  });
});

describe('malformed ```todos fences', () => {
  it('reports no task list while the closing fence is still streaming in', () => {
    const midStream = V12_INTRO + '\n```todos\n' + V12_TODOS_INITIAL;

    expect(
      extractTodosBlock(midStream),
      'an unclosed block is not yet trustworthy, so the Tasks panel stays empty',
    ).toBeNull();
  });

  it('hides a still-open block from the chat so half-written JSON never flashes', () => {
    const midStream = V12_INTRO + '\n```todos\n' + V12_TODOS_INITIAL.slice(0, 40);

    const shown = stripTodosBlock(midStream);

    expect(shown, 'the partially streamed payload is hidden').not.toContain('"todos"');
    expect(shown, 'the narration that preceded the fence stays visible').toBe(V12_INTRO);
  });

  it('falls back to the previous complete block when the newest one is still open', () => {
    const midStream = [
      todosFence(V12_TODOS_INITIAL),
      '```todos',
      V12_TODOS_UPDATED.slice(0, 30),
    ].join('\n');

    expect(
      extractTodosBlock(midStream)?.map((t) => t.status),
      'the last COMPLETE block keeps driving the panel until the new one closes',
    ).toEqual(['in_progress', 'pending', 'pending']);
  });

  it('reports no task list for an empty todos array', () => {
    // pins current shipped behavior (WI-30) — see PR body: an agent that clears
    // its list with `{"todos":[]}` leaves the previous list on screen rather
    // than emptying the Tasks panel.
    expect(
      extractTodosBlock(todosFence('{"todos":[]}')),
      'an empty list is treated as "no task source", not as "zero tasks"',
    ).toBeNull();
  });

  it('still hides an empty-list block from the chat text', () => {
    expect(
      stripTodosBlock(V12_INTRO + '\n' + todosFence('{"todos":[]}')),
      'the empty payload is stripped even though it produced no tasks',
    ).toBe(V12_INTRO);
  });

  it('reports no task list when the payload is not valid JSON', () => {
    const broken = todosFence('{"todos":[{"content":"Create pricing widget",}]}');

    expect(
      extractTodosBlock(broken),
      'a JSON syntax error discards the whole block instead of throwing',
    ).toBeNull();
  });

  it('hides an unparseable block from the chat, so a JSON error loses the task list silently', () => {
    // pins current shipped behavior (WI-30) — see PR body: strip and parse
    // disagree, so a malformed payload is removed from the bubble AND produces
    // no Tasks panel. The user sees nothing at all.
    const broken = todosFence('{"todos":[{"content":"Create pricing widget",}]}');

    expect(
      stripTodosBlock(V12_INTRO + '\n' + broken),
      'the broken payload is stripped from the displayed text regardless',
    ).toBe(V12_INTRO);
  });

  it('ignores prose that merely mentions the fence tag without opening a fence', () => {
    const prose = 'I will emit a todos block with three tasks.';

    expect(extractTodosBlock(prose), 'no fence means no task list').toBeNull();
    expect(stripTodosBlock(prose), 'plain prose is returned untouched').toBe(prose);
  });

  it('leaves a fence tagged with any other language completely alone', () => {
    const js = '```js\nconst todos = [{ content: "Create pricing widget" }];\n```';

    expect(extractTodosBlock(js), 'a ```js fence is not a task list').toBeNull();
    expect(stripTodosBlock(js), 'a ```js fence stays in the rendered message').toBe(js);
  });

  it('discards the task list when the agent adds an info string after the todos tag', () => {
    // pins current shipped behavior (WI-30) — see PR body. `stripTodosBlock`
    // only requires the word boundary after `todos`, but `extractTodosBlock`
    // additionally requires a newline. So "```todos json" is REMOVED from the
    // chat and yields NO tasks — the whole list vanishes with no trace.
    const withInfoString = '```todos json\n' + V12_TODOS_INITIAL + '\n```';

    expect(
      extractTodosBlock(withInfoString),
      'an info string after the tag defeats the parser',
    ).toBeNull();
    expect(
      stripTodosBlock(V12_INTRO + '\n' + withInfoString),
      'yet the block is still stripped, so the task list is silently dropped',
    ).toBe(V12_INTRO);
  });

  it('leaves the raw JSON on screen when the tag is glued to another word', () => {
    // pins current shipped behavior (WI-30) — see PR body: the opposite failure
    // mode to the info-string case above. `\btodos` never matches "todosjson",
    // so neither the parser nor the stripper fires and the payload is rendered.
    const glued = '```todosjson\n' + V12_TODOS_INITIAL + '\n```';

    expect(extractTodosBlock(glued), 'the glued tag is not recognised as a task list').toBeNull();
    expect(
      stripTodosBlock(glued),
      'and it is not stripped either, so the raw JSON reaches the chat bubble',
    ).toBe(glued);
  });

  it('accepts an upper-case fence tag because both regexes are case-insensitive', () => {
    expect(
      extractTodosBlock('```TODOS\n' + V12_TODOS_INITIAL + '\n```')?.length,
      '```TODOS is parsed exactly like ```todos',
    ).toBe(3);
  });

  it('tolerates trailing spaces on the opening fence line', () => {
    expect(
      extractTodosBlock('```todos   \n' + V12_TODOS_INITIAL + '\n```')?.length,
      'whitespace between the tag and the newline does not break the parse',
    ).toBe(3);
  });

  it('tolerates a block delivered with CRLF line endings', () => {
    expect(
      extractTodosBlock('```todos\r\n' + V12_TODOS_INITIAL + '\r\n```')?.length,
      'Windows line endings do not break the parse',
    ).toBe(3);
  });

  it('returns nothing for absent or empty content', () => {
    expect(extractTodosBlock(undefined), 'no content means no task list').toBeNull();
    expect(extractTodosBlock(''), 'empty content means no task list').toBeNull();
    expect(stripTodosBlock(undefined), 'stripping absent content yields an empty string').toBe('');
  });
});

describe('choosing a message’s todo source', () => {
  it('prefers the ```todos block over a TodoWrite tool on the same message', () => {
    const msg = assistantMessage({
      content: todosFence(V12_TODOS_UPDATED),
      tools: [tool({ input: { todos: [{ content: 'From TodoWrite', status: 'pending' }] } })],
    });

    expect(
      getMessageTodos(msg)?.map((t) => t.content),
      'the fence is the cross-environment path and outranks the tool',
    ).toEqual(['Create pricing widget', 'Add tier content and styling', 'Add to page']);
  });

  it('falls back to the TodoWrite tool when the block is malformed', () => {
    const msg = assistantMessage({
      content: todosFence('{"todos":[]}'),
      tools: [tool({ input: { todos: [{ content: 'From TodoWrite', status: 'pending' }] } })],
    });

    expect(
      getMessageTodos(msg)?.map((t) => t.content),
      'an unusable block hands over to the production TodoWrite fallback',
    ).toEqual(['From TodoWrite']);
  });

  it('ignores tools other than TodoWrite when looking for a fallback list', () => {
    const msg = assistantMessage({
      content: V12_INTRO,
      tools: [tool({ name: 'Read', input: { todos: [{ content: 'Not a task list' }] } })],
    });

    expect(getMessageTodos(msg), 'only TodoWrite can stand in for the fence').toBeNull();
  });

  it('reports no todo source for an ordinary narration message', () => {
    expect(
      getMessageTodos(assistantMessage({ content: V12_OUTRO })),
      'a message with neither a fence nor a TodoWrite tool has no task list',
    ).toBeNull();
  });
});

/**
 * Settling the checklist when the run ends.
 *
 * The agent routinely stops without a final fence that ticks off what it left
 * behind — most visibly when the turn ends on a question to the user. Whatever
 * it left is frozen: nothing will advance those rows, but the Tasks panel keeps
 * counting them as active and parks itself above the composer for good.
 */
describe('settling the checklist once the run ends', () => {
  const list = (...statuses: TodoItem['status'][]): TodoItem[] =>
    statuses.map((status, i) => ({ content: `step ${i + 1}`, status }));

  it('leaves every status alone while the run is live', () => {
    const live = list('completed', 'in_progress', 'pending');

    expect(
      settleTodosAtRunEnd(live, true),
      'a running agent owns its own checklist — the UI must not rewrite it',
    ).toBe(live);
  });

  it('settles the step the agent stopped mid-way through', () => {
    expect(
      settleTodosAtRunEnd(list('completed', 'in_progress'), false).map((t) => t.status),
      'a todo left in_progress would spin its loader and hold "1 running" forever',
    ).toEqual(['completed', 'completed']);
  });

  it('settles a step the agent never started', () => {
    expect(
      settleTodosAtRunEnd(list('completed', 'completed', 'pending'), false).map((t) => t.status),
      'the dead "In Queue" row: nothing will pick it up once the turn is over',
    ).toEqual(['completed', 'completed', 'completed']);
  });

  it('settles both unfinished statuses in one pass', () => {
    expect(
      settleTodosAtRunEnd(list('completed', 'in_progress', 'pending', 'pending'), false)
        .every((t) => t.status === 'completed'),
      'settling only in_progress is what made this look random — one turn cleared, the next stuck',
    ).toBe(true);
  });

  it('keeps everything else about a todo it settles', () => {
    const [settled] = settleTodosAtRunEnd(
      [{ content: 'Sync to WordPress + publish pages', status: 'pending', activeForm: 'Syncing' }],
      false,
    );

    expect(settled, 'only the status is reconciled — title and activeForm survive').toEqual({
      content: 'Sync to WordPress + publish pages',
      status: 'completed',
      activeForm: 'Syncing',
    });
  });

  it('returns the same array when the plan is already finished', () => {
    const done = list('completed', 'completed');

    expect(
      settleTodosAtRunEnd(done, false),
      'an unchanged identity keeps the callers’ memoised todo lists stable',
    ).toBe(done);
  });

  it('handles an empty plan', () => {
    expect(settleTodosAtRunEnd([], false), 'no plan, nothing to settle').toEqual([]);
  });
});

describe('a task reported completed stays completed', () => {
  const msg = (ts: number, todos: Array<[string, TodoItem['status']]>): Message => ({
    id: `m${ts}`, role: 'assistant', timestamp: ts, content: '',
    tools: [{ name: 'TodoWrite', input: { todos: todos.map(([content, status]) => ({ content, status })) } }],
  } as unknown as Message);
  const user = { id: 'u', role: 'user', timestamp: 0, content: 'create a page' } as unknown as Message;

  it('a re-sent plan with reset statuses does not put finished tasks back in the queue', () => {
    const sorted = [
      user,
      msg(1, [['A', 'in_progress'], ['B', 'pending'], ['C', 'pending']]),
      msg(2, [['A', 'completed'], ['B', 'in_progress'], ['C', 'pending']]),
      msg(3, [['A', 'pending'], ['B', 'pending'], ['C', 'pending']]), // re-created from scratch
    ];
    const snaps = collectTodoSnapshots(sorted, 0, true);
    const last = snaps[snaps.length - 1].todos;
    expect(last.map((t) => t.status)).toEqual(['completed', 'pending', 'pending']);
    // done count never decreases across the run
    const done = snaps.map((s) => s.todos.filter((t) => t.status === 'completed').length);
    expect(done).toEqual([...done].sort((a, b) => a - b));
  });

  it('documents the rule: a task is matched by its text, so a re-opened task of the same text reads completed', () => {
    const sorted = [
      user,
      msg(1, [['Verify', 'completed'], ['B', 'in_progress']]),
      msg(2, [['Verify', 'in_progress'], ['B', 'pending']]), // re-opened on purpose
    ];
    const last = (s => s[s.length - 1].todos)(collectTodoSnapshots(sorted, 0, true));
    expect(last.map((t) => t.status)).toEqual(['completed', 'pending']);
  });

  it('a deliberate change of plan still updates the total once', () => {
    const sorted = [
      user,
      msg(1, [['A', 'completed'], ['B', 'in_progress']]),
      msg(2, [['A', 'completed'], ['B', 'in_progress'], ['C', 'pending']]),
    ];
    const last = (s => s[s.length - 1].todos)(collectTodoSnapshots(sorted, 0, true));
    expect(last).toHaveLength(3);
    expect(last.map((t) => t.status)).toEqual(['completed', 'in_progress', 'pending']);
  });
});
