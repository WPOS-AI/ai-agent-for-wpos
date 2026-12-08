import { afterEach, describe, expect, it } from 'vitest';
import { _resetConsoleLogs, getConsoleLogs, installConsoleCapture, recordConsoleEntry, takeEarlyErrors } from './consoleCapture';

afterEach(() => _resetConsoleLogs());

describe('consoleCapture', () => {
  it('records errors with their stack and keeps only the last 50', () => {
    recordConsoleEntry('error', [new Error('boom')]);
    expect(getConsoleLogs()[0].message).toContain('boom');
    for (let i = 0; i < 60; i++) recordConsoleEntry('warn', [`w${i}`]);
    const logs = getConsoleLogs();
    expect(logs).toHaveLength(50);
    expect(logs[49].message).toBe('w59');
  });
});

describe('early uncaught errors (before the PostHog SDK loads)', () => {
  afterEach(() => { delete (window as any).posthog; });

  it('holds uncaught errors and rejections until taken, then clears them', () => {
    installConsoleCapture();
    const err = new Error('early boom');
    window.dispatchEvent(new ErrorEvent('error', { error: err, message: 'early boom' }));
    const rejection = new Event('unhandledrejection') as any;
    rejection.reason = 'early rejection';
    window.dispatchEvent(rejection);
    expect(takeEarlyErrors()).toEqual([err, 'early rejection']);
    expect(takeEarlyErrors()).toEqual([]);
  });

  it('holds nothing once the SDK is loaded (its own autocapture has it)', () => {
    installConsoleCapture();
    (window as any).posthog = { __loaded: true };
    window.dispatchEvent(new ErrorEvent('error', { error: new Error('late'), message: 'late' }));
    expect(takeEarlyErrors()).toEqual([]);
    expect(getConsoleLogs().some((l) => l.message.includes('late'))).toBe(true);
  });

  it('keeps at most 20', () => {
    installConsoleCapture();
    for (let i = 0; i < 30; i++) window.dispatchEvent(new ErrorEvent('error', { error: new Error(`e${i}`) }));
    expect(takeEarlyErrors()).toHaveLength(20);
  });
});
