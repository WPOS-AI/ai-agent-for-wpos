import { describe, it, expect } from 'vitest';
import { isRunActiveForView, isRunOwnedByView } from './runScope';

/**
 * "The backend is working" is not "the backend is working on what you're
 * looking at".
 *
 * A run in conversation A keeps `isProcessing` and `isStreaming` true while the
 * user reads conversation B — switching conversations deliberately doesn't stop
 * the run. Every surface that describes the VIEWED conversation's run state has
 * to scope the globals by the processing conversation first; the Tasks panel is
 * the one that bit us, because B's messages are all `restored: true` and an
 * unscoped signal walked B's finished checklist straight back onto the screen
 * as "N active".
 */
describe('who owns the run in flight', () => {
  it('is not the conversation on screen when another one is processing', () => {
    expect(isRunOwnedByView('convo-A', 'convo-B')).toBe(false);
  });

  it('is the conversation on screen when the ids match', () => {
    expect(isRunOwnedByView('convo-A', 'convo-A')).toBe(true);
  });

  it('assumes ours when nothing is processing', () => {
    expect(
      isRunOwnedByView(null, 'convo-B'),
      'the processing id is cleared the moment a run ends — no run, nothing to disown',
    ).toBe(true);
  });

  it('assumes ours on a brand-new chat that has no id yet', () => {
    expect(
      isRunOwnedByView(null, null),
      'first send: the server has not assigned a conversation id to either side yet',
    ).toBe(true);
    expect(
      isRunOwnedByView('convo-A', null),
      'a chat with nothing selected is the one that just started the run',
    ).toBe(true);
  });
});

describe('the run-active signal a view should key off', () => {
  const running = { isProcessing: true, isStreaming: true };

  it('is false while the user reads a conversation that is not the one running', () => {
    expect(
      isRunActiveForView({ ...running, processingConversationId: 'convo-A', viewedConversationId: 'convo-B' }),
      'B is idle no matter how busy A is — this is the switch-conversations bug',
    ).toBe(false);
  });

  it('is true on the conversation that is actually running', () => {
    expect(
      isRunActiveForView({ ...running, processingConversationId: 'convo-A', viewedConversationId: 'convo-A' }),
    ).toBe(true);
  });

  it('follows a run that is only streaming, or only processing', () => {
    const base = { processingConversationId: 'convo-A', viewedConversationId: 'convo-A' };
    expect(isRunActiveForView({ ...base, isProcessing: false, isStreaming: true })).toBe(true);
    expect(isRunActiveForView({ ...base, isProcessing: true, isStreaming: false })).toBe(true);
  });

  it('is false when nothing is running at all', () => {
    expect(isRunActiveForView({
      isProcessing: false,
      isStreaming: false,
      processingConversationId: null,
      viewedConversationId: 'convo-A',
    })).toBe(false);
  });

  it('stays true through the id-less window of a first send', () => {
    expect(
      isRunActiveForView({
        ...running,
        processingConversationId: null,
        viewedConversationId: null,
      }),
      'the panel must not blink off for the frame before conversation_created lands',
    ).toBe(true);
  });
});
