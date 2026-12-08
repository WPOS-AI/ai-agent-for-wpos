import { afterEach, beforeEach, describe, it, expect, vi } from 'vitest';
import { showOsNotification } from './osNotification';

/**
 * The OS notification helper. Before it, both of the app's notifications were
 * `new Notification(...)` with the result discarded: no click handler, no
 * payload, so clicking "Task completed" dismissed the toast and went nowhere.
 */
class FakeNotification {
  static permission: NotificationPermission = 'granted';
  onclick: ((e: { preventDefault: () => void }) => void) | null = null;
  close = vi.fn();
  constructor(public title: string, public options: NotificationOptions) {
    shown.push(this);
  }
}
let shown: FakeNotification[] = [];

beforeEach(() => {
  shown = [];
  FakeNotification.permission = 'granted';
  vi.stubGlobal('Notification', FakeNotification);
});
afterEach(() => { vi.unstubAllGlobals(); vi.restoreAllMocks(); });

const click = (n: FakeNotification) => {
  const preventDefault = vi.fn();
  n.onclick!({ preventDefault });
  return preventDefault;
};

describe('showOsNotification', () => {
  it('carries the conversation in the payload, alongside the options it was given', () => {
    showOsNotification('Task completed', { body: 'Done', tag: 't', silent: true }, { conversationId: 'c-1' });

    expect(shown).toHaveLength(1);
    expect(shown[0].title).toBe('Task completed');
    /* Everything the caller set is untouched, so existing behaviour holds. */
    expect(shown[0].options).toMatchObject({ body: 'Done', tag: 't', silent: true });
    expect(shown[0].options.data).toEqual({ conversationId: 'c-1' });
  });

  it('keeps data the caller already passed, rather than replacing it', () => {
    showOsNotification('x', { data: { source: 'run' } }, { conversationId: 'c-1' });
    expect(shown[0].options.data).toEqual({ source: 'run', conversationId: 'c-1' });
  });

  it('on click: focuses the window, closes the toast, and opens the conversation once', () => {
    const focus = vi.spyOn(window, 'focus').mockImplementation(() => {});
    const onOpen = vi.fn();
    showOsNotification('x', {}, { conversationId: 'c-1' }, onOpen);

    const preventDefault = click(shown[0]);

    expect(preventDefault).toHaveBeenCalled();
    expect(focus).toHaveBeenCalled();
    expect(shown[0].close).toHaveBeenCalled();
    expect(onOpen).toHaveBeenCalledTimes(1);
    expect(onOpen).toHaveBeenCalledWith({ conversationId: 'c-1' });
  });

  it('still focuses and closes when there is nowhere to navigate', () => {
    const focus = vi.spyOn(window, 'focus').mockImplementation(() => {});
    showOsNotification('x', {}, { conversationId: null });

    expect(() => click(shown[0])).not.toThrow();
    expect(focus).toHaveBeenCalled();
    expect(shown[0].close).toHaveBeenCalled();
  });

  it('shows nothing without permission, as before', () => {
    FakeNotification.permission = 'denied';
    expect(showOsNotification('x', {}, { conversationId: 'c-1' })).toBeNull();
    expect(shown).toHaveLength(0);
  });

  it('shows nothing, and does not throw, where the API does not exist', () => {
    vi.stubGlobal('Notification', undefined);
    expect(showOsNotification('x', {}, { conversationId: 'c-1' })).toBeNull();
  });

  it('swallows a constructor that refuses, as the old try/catch did', () => {
    vi.stubGlobal('Notification', Object.assign(
      function Refuses() { throw new TypeError('Illegal constructor'); },
      { permission: 'granted' },
    ));
    expect(showOsNotification('x', {}, { conversationId: 'c-1' })).toBeNull();
  });
});
