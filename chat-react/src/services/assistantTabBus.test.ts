/**
 * "+ New assistant" opens the setup wizard in its own right-panel tab. The Site Agents panel and the tab
 * strip talk through this bus: open (panel -> strip), close (wizard -> strip), created (wizard -> panel).
 */
import { describe, expect, it, vi } from 'vitest';
import { assistantTabBus } from './assistantTabBus';

describe('assistantTabBus', () => {
  it('delivers open, close and created to every subscriber, each on its own channel', () => {
    const open = vi.fn();
    const close = vi.fn();
    const created = vi.fn();
    const offs = [assistantTabBus.onOpen(open), assistantTabBus.onClose(close), assistantTabBus.onCreated(created)];
    assistantTabBus.open();
    expect([open.mock.calls.length, close.mock.calls.length, created.mock.calls.length]).toEqual([1, 0, 0]);
    assistantTabBus.created();
    assistantTabBus.close();
    expect([open.mock.calls.length, close.mock.calls.length, created.mock.calls.length]).toEqual([1, 1, 1]);
    offs.forEach((off) => off());
  });

  it('an unsubscribed listener hears nothing more, and two subscribers both hear it', () => {
    const a = vi.fn();
    const b = vi.fn();
    const offA = assistantTabBus.onOpen(a);
    const offB = assistantTabBus.onOpen(b);
    assistantTabBus.open();
    offA();
    assistantTabBus.open();
    expect(a).toHaveBeenCalledTimes(1);
    expect(b).toHaveBeenCalledTimes(2);
    offB();
  });
});
