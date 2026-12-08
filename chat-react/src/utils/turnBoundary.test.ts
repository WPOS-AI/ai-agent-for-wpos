/**
 * Pins what counts as the start of a turn (kanban #1290, part A).
 *
 * This is the rule that broke mid-run steering in the most confusing way
 * possible. The delivery worked — the instruction reached the running agent —
 * but three separate surfaces scope themselves to "after the last USER
 * message", and a steer is a user message. So the moment a second message was
 * typed, the Tasks panel emptied, the transcript split the live turn in two,
 * and the waiting indicator re-armed. Every visible sign said the first task
 * had been stopped and replaced, which is exactly what it was reported as.
 */
import { describe, expect, it } from 'vitest';
import { lastTurnStartIndex, orderRestoredMessages, startsNewTurn } from './turnBoundary';
import type { Message } from '../types';

const user = (steerState?: Message['steerState']): Message => ({
  id: `u-${steerState ?? 'plain'}-${Math.random()}`,
  role: 'user',
  content: 'x',
  timestamp: 0,
  steerState,
});
const assistant = (): Message => ({ id: 'a', role: 'assistant', content: 'y', timestamp: 0 });

describe('which messages open a turn', () => {
  it('counts an ordinary prompt', () => {
    expect(startsNewTurn(user()), 'a prompt with no run in flight starts one').toBe(true);
  });

  it('does not count a message steered into a running turn', () => {
    expect(
      startsNewTurn(user('queued')),
      'a steer is an extra instruction to work already underway, not a new request',
    ).toBe(false);
    expect(startsNewTurn(user('delivered')), 'still true once the backend has acked it').toBe(false);
  });

  it('never counts an assistant message', () => {
    expect(startsNewTurn(assistant())).toBe(false);
  });

  it('starts a turn for a stale steer delivered as a normal prompt', () => {
    expect(startsNewTurn(user('next_turn'))).toBe(true);
    expect(lastTurnStartIndex([user(), assistant(), user('next_turn')])).toBe(2);
    expect(startsNewTurn(user('unconfirmed'))).toBe(false);
  });
});

describe('finding the message that started the current turn', () => {
  it('returns -1 for a conversation with nothing in it', () => {
    expect(lastTurnStartIndex([])).toBe(-1);
  });

  it('returns -1 when only the agent has spoken', () => {
    expect(lastTurnStartIndex([assistant(), assistant()])).toBe(-1);
  });

  it('finds the most recent prompt', () => {
    expect(lastTurnStartIndex([user(), assistant(), user(), assistant()])).toBe(2);
  });

  it('looks straight past a steer to the prompt that opened the turn', () => {
    /* The whole bug in one assertion: index 3 is the steer, and returning it
       would scope the Tasks panel to "after index 3" — which discards every
       todo snapshot the running turn had produced. */
    const turn = [user(), assistant(), assistant(), user('queued'), assistant()];

    expect(
      lastTurnStartIndex(turn),
      'the turn still belongs to the prompt at index 0',
    ).toBe(0);
  });

  it('looks past a whole run of steers', () => {
    const turn = [user(), assistant(), user('queued'), user('queued'), user('delivered')];

    expect(lastTurnStartIndex(turn), 'three corrections in a row are still one turn').toBe(0);
  });

  it('moves on once the user genuinely starts a new turn', () => {
    const turn = [user(), assistant(), user('delivered'), assistant(), user()];

    expect(
      lastTurnStartIndex(turn),
      'a prompt sent after the run ended does open a new turn',
    ).toBe(4);
  });
});

/**
 * Reload ordering.
 *
 * The order we want is plain chronological: prompt, its reply, the correction
 * typed later, the reply to that. Live streaming already does it. The only job
 * here is the case a reload cannot reproduce.
 *
 * Reproduced from the real rows behind the bug report (conv_6ff27845): the
 * assistant row was written at 15:57:03 — its FIRST chunk — and upserted with
 * the finished 4.7k-character answer minutes later, while the two corrections
 * were written at 15:57:39 and 15:59:42. Sorted by write time the answer lands
 * above both, so the corrections sat at the very bottom of the thread with
 * nothing beneath them.
 */
describe('putting a reloaded conversation back in a readable order', () => {
  const label = (m: Message) => m.content;

  it('does not move an unconfirmed delivery above an earlier answer', () => {
    const restored = [user(), assistant(), user('unconfirmed')];
    expect(orderRestoredMessages(restored)).toEqual(restored);
  });

  it('keeps a stale steer sent as a new prompt in its own turn', () => {
    const restored = [user(), assistant(), user('next_turn')];
    expect(orderRestoredMessages(restored)).toEqual(restored);
  });

  it('leaves a correction that already has its reply below it', () => {
    /* The shape the backend should always produce, and what live streaming
       produces today: one assistant row per stretch of work, so the turn reads
       in the order it happened. Nothing here may move. */
    const restored: Message[] = [
      { ...user(), content: 'create a page for the pen sale' },
      { ...assistant(), content: 'ANSWER 1' },
      { ...user('delivered'), content: 'and please use the red text' },
      { ...assistant(), content: 'ANSWER 2' },
      { ...user('delivered'), content: 'after complete show me the pages' },
      { ...assistant(), content: 'ANSWER 3' },
    ];

    expect(
      orderRestoredMessages(restored).map(label),
      'chronological is the whole point — this function exists to protect it',
    ).toEqual([
      'create a page for the pen sale', 'ANSWER 1',
      'and please use the red text', 'ANSWER 2',
      'after complete show me the pages', 'ANSWER 3',
    ]);
  });

  it('rescues a correction stranded with nothing underneath it', () => {
    const restored: Message[] = [
      { ...user(), content: 'create a page for the pen sale' },
      { ...assistant(), content: 'ANSWER' },
      { ...user('delivered'), content: 'and please use the red text' },
      { ...user('delivered'), content: 'after complete show me the pages' },
    ];

    expect(orderRestoredMessages(restored).map(label)).toEqual([
      'create a page for the pen sale',
      'and please use the red text',
      'after complete show me the pages',
      'ANSWER',
    ]);
  });

  it('rescues only what is stranded, leaving the rest chronological', () => {
    /* Mixed history: the first correction got its own reply row, the second
       did not. Moving the first would undo the order the user asked for. */
    const restored: Message[] = [
      { ...user(), content: 'prompt' },
      { ...assistant(), content: 'ANSWER 1' },
      { ...user('delivered'), content: 'first' },
      { ...assistant(), content: 'ANSWER 2' },
      { ...user('delivered'), content: 'second' },
    ];

    expect(orderRestoredMessages(restored).map(label)).toEqual([
      'prompt', 'second', 'ANSWER 1', 'first', 'ANSWER 2',
    ]);
  });

  it('keeps stranded corrections in the order they were typed', () => {
    const restored: Message[] = [
      { ...user(), content: 'prompt' },
      { ...assistant(), content: 'ANSWER' },
      { ...user('delivered'), content: 'first' },
      { ...user('delivered'), content: 'second' },
      { ...user('delivered'), content: 'third' },
    ];

    expect(orderRestoredMessages(restored).map(label)).toEqual([
      'prompt', 'first', 'second', 'third', 'ANSWER',
    ]);
  });

  it('leaves a conversation with no steers exactly as it was', () => {
    const restored: Message[] = [
      { ...user(), content: 'a' },
      { ...assistant(), content: 'b' },
      { ...user(), content: 'c' },
      { ...assistant(), content: 'd' },
    ];

    expect(orderRestoredMessages(restored).map(label)).toEqual(['a', 'b', 'c', 'd']);
  });

  it('leaves a steer that was already written before its reply alone', () => {
    /* This happens when the correction lands before the agent's first chunk —
       already the right order, and the rule must not shuffle it. */
    const restored: Message[] = [
      { ...user(), content: 'get my page list' },
      { ...user('delivered'), content: 'please get the 3' },
      { ...assistant(), content: 'ANSWER' },
    ];

    expect(orderRestoredMessages(restored).map(label)).toEqual([
      'get my page list', 'please get the 3', 'ANSWER',
    ]);
  });

  it('keeps every rescued correction inside the turn it belongs to', () => {
    const restored: Message[] = [
      { ...user(), content: 'turn one' },
      { ...assistant(), content: 'ANSWER 1' },
      { ...user('delivered'), content: 'fix one' },
      { ...user(), content: 'turn two' },
      { ...assistant(), content: 'ANSWER 2' },
      { ...user('delivered'), content: 'fix two' },
    ];

    expect(orderRestoredMessages(restored).map(label)).toEqual([
      'turn one', 'fix one', 'ANSWER 1',
      'turn two', 'fix two', 'ANSWER 2',
    ]);
  });

  it('does not lose a steer that has no prompt before it', () => {
    /* A truncated history can start mid-turn. Dropping the message would be
       worse than placing it oddly. */
    const restored: Message[] = [
      { ...user('delivered'), content: 'orphan' },
      { ...assistant(), content: 'ANSWER' },
    ];

    expect(orderRestoredMessages(restored).map(label)).toEqual(['orphan', 'ANSWER']);
  });
});
