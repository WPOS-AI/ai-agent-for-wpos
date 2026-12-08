/**
 * chatInputBus: `emit` adds text to the composer, `submit` asks it to send the
 * text as the next message at once (one action, e.g. "Read my site").
 */
import { describe, expect, it } from 'vitest';
import { canSubmitAlone, chatInputBus } from './chatInputBus';

describe('chatInputBus', () => {
  it('emit hands over text to add; submit hands it over to send', () => {
    const got: Array<[string, { submit?: boolean } | undefined]> = [];
    const off = chatInputBus.subscribe((text, opts) => got.push([text, opts]));
    try {
      chatInputBus.emit('@skill ');
      chatInputBus.submit('Read my site');
      chatInputBus.submit('');
      expect(got).toEqual([['@skill ', undefined], ['Read my site', { submit: true }]]);
    } finally { off(); }
  });

  it('starter hands over a first-run starter prompt, flagged so the composer selects its placeholder', () => {
    const got: Array<[string, { submit?: boolean; starter?: boolean } | undefined]> = [];
    const off = chatInputBus.subscribe((text, opts) => got.push([text, opts]));
    try {
      chatInputBus.starter('Look at [paste a link]');
      chatInputBus.starter('');
      expect(got).toEqual([['Look at [paste a link]', { starter: true }]]);
    } finally { off(); }
  });

  it('one failing subscriber does not stop the others', () => {
    const got: string[] = [];
    const offA = chatInputBus.subscribe(() => { throw new Error('boom'); });
    const offB = chatInputBus.subscribe(t => got.push(t));
    try {
      chatInputBus.submit('hello');
      expect(got).toEqual(['hello']);
    } finally { offA(); offB(); }
  });

  it('a submit goes out alone only when nothing else would ride along or block it', () => {
    const idle = { busy: false, disconnected: false, uploading: false, trayItems: 0 };
    expect(canSubmitAlone(idle)).toBe(true);
    // Each of these sends it to the box instead.
    expect(canSubmitAlone({ ...idle, busy: true })).toBe(false);
    expect(canSubmitAlone({ ...idle, disconnected: true })).toBe(false);
    expect(canSubmitAlone({ ...idle, uploading: true })).toBe(false);
    expect(canSubmitAlone({ ...idle, trayItems: 1 })).toBe(false);
  });
});
