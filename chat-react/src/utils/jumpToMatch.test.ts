import { afterEach, describe, expect, it, vi } from 'vitest';
import { jumpToMatch } from './jumpToMatch';

afterEach(() => { document.body.innerHTML = ''; vi.useRealTimers(); });

describe('jumpToMatch', () => {
  it('scrolls to the first element containing the query once messages render', () => {
    vi.useFakeTimers();
    const scroll = vi.fn();
    (Element.prototype as unknown as { scrollIntoView: unknown }).scrollIntoView = scroll;
    document.body.innerHTML = '<div class="chat-messages-scroll"></div>';
    jumpToMatch('Shutterstock');
    vi.advanceTimersByTime(300); // nothing rendered yet
    expect(scroll).not.toHaveBeenCalled();
    document.querySelector('.chat-messages-scroll')!.innerHTML = '<p id="a">hello</p><p id="b">Use SHUTTERSTOCK here</p>';
    document.getElementById('b')!.getBoundingClientRect = () => ({ top: 900, height: 20, bottom: 920, left: 0, right: 0, width: 0, x: 0, y: 900, toJSON() {} }) as DOMRect;
    vi.advanceTimersByTime(300);
    expect(scroll).toHaveBeenCalled();
    expect((scroll.mock.contexts[0] as HTMLElement).id).toBe('b');
    vi.advanceTimersByTime(2000); // settles and stops
    const calls = scroll.mock.calls.length;
    vi.advanceTimersByTime(2000);
    expect(scroll.mock.calls.length).toBe(calls);
  });

  it('gives up quietly when there is no match', () => {
    vi.useFakeTimers();
    document.body.innerHTML = '<div class="chat-messages-scroll"><p>nothing</p></div>';
    expect(() => { jumpToMatch('zzz', { maxWait: 30, interval: 10 }); vi.advanceTimersByTime(100); }).not.toThrow();
  });
});
