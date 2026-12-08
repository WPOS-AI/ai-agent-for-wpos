import { describe, expect, it } from 'vitest';
import { readRuntimeSelection } from './runtimeSelection';

const frame = { conversationId: 'chat-a', supported: true, choices: ['codex', 'sonnet', 'opus'],
  model: 'opus', currentModel: 'codex', pending: true };

describe('chat provider acknowledgement', () => {
  it('keeps the pending choice separate from the active provider', () => {
    expect(readRuntimeSelection(frame, 'chat-a')).toEqual({ ...frame, effort: null, efforts: [] });
    expect(readRuntimeSelection({ ...frame, currentModel: 'opus', pending: false }, 'chat-a')?.pending).toBe(false);
  });
  it('ignores acknowledgements for a chat the user has left', () => {
    expect(readRuntimeSelection(frame, 'chat-b')).toBeNull();
    expect(readRuntimeSelection(frame, null)).toBeNull();
    expect(readRuntimeSelection({ ...frame, conversationId: null }, null)).not.toBeNull();
  });
  it('does not invent capabilities for an old backend or malformed frame', () => {
    for (const value of [null, {}, { ...frame, supported: false }, { ...frame, model: 3 },
      { ...frame, choices: 'codex' }, { ...frame, pending: 'yes' }, { ...frame, currentModel: undefined }]) {
      expect(readRuntimeSelection(value, 'chat-a')).toBeNull();
    }
  });
  it('drops choices from a newer catalog instead of rejecting the whole frame', () => {
    const read = readRuntimeSelection({ ...frame, choices: ['gpt-7-nova', 'codex', 'sonnet', '__proto__', 'sonnet'] }, 'chat-a');
    expect(read?.choices).toEqual(['codex', 'sonnet']);
    expect(read?.model).toBe('opus');
  });
  it('reports an unknown selected or running model as null, never as a supported one', () => {
    const read = readRuntimeSelection({ ...frame, model: 'gpt-7-nova', currentModel: '__proto__' }, 'chat-a');
    expect(read).not.toBeNull();
    expect(read?.model).toBeNull();
    expect(read?.currentModel).toBeNull();
    expect(readRuntimeSelection({ ...frame, choices: ['gpt-7-nova'] }, 'chat-a')?.choices).toEqual([]);
  });
  it('still lets the user leave Codex when their eligibility changes', () => {
    expect(readRuntimeSelection({ ...frame, choices: ['sonnet', 'opus'], model: 'codex' }, 'chat-a')?.choices)
      .toEqual(['sonnet', 'opus']);
  });
});


it('accepts each supported Codex model without treating it as a Claude tier', () => {
  for(const model of ['gpt-6-astra','gpt-6.1-sol','gpt-6-luna']) {
    const frame={conversationId:'chat',supported:true,choices:['gpt-6-astra','gpt-6.1-sol','gpt-6-luna','sonnet','opus'],model,currentModel:'gpt-6-astra',pending:true};
    expect(readRuntimeSelection(frame,'chat')?.model).toBe(model);
  }
});

describe('thinking effort (#1629)', () => {
  it('reads the chat effort and the levels its model accepts', () => {
    const read = readRuntimeSelection({ ...frame, effort: 'high', efforts: ['low', 'medium', 'high', 'max'] }, 'chat-a');
    expect(read?.effort).toBe('high');
    expect(read?.efforts).toEqual(['low', 'medium', 'high', 'max']);
  });
  it('an older backend that sends no effort hides the control instead of rejecting the frame', () => {
    const read = readRuntimeSelection(frame, 'chat-a');
    expect(read).not.toBeNull();
    expect(read?.effort).toBeNull();
    expect(read?.efforts).toEqual([]);
  });
  it('drops levels this build cannot show and never reports an unknown level', () => {
    const read = readRuntimeSelection({ ...frame, effort: 'ultra', efforts: ['low', 'ultra', '__proto__', 'low', 7, 'max'] }, 'chat-a');
    expect(read?.efforts).toEqual(['low', 'max']);
    expect(read?.effort).toBeNull();
    expect(readRuntimeSelection({ ...frame, efforts: 'high' }, 'chat-a')?.efforts).toEqual([]);
  });
});
