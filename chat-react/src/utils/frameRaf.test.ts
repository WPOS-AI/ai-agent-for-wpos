import { describe, it, expect, vi } from 'vitest';
import { frameRaf } from './frameRaf';

const iframeWith = (contentWindow: unknown) => ({ contentWindow }) as unknown as HTMLIFrameElement;

describe('frameRaf', () => {
  it("uses the iframe's own requestAnimationFrame when it is reachable", () => {
    const inner = vi.fn(() => 7);
    const win = { requestAnimationFrame: inner };
    const cb = vi.fn();
    expect(frameRaf(iframeWith(win))(cb)).toBe(7);
    expect(inner).toHaveBeenCalledWith(cb);
  });

  it('falls back to the outer window when the frame is cross-origin (property read throws SecurityError)', () => {
    const crossOrigin = new Proxy({}, {
      get() { throw new DOMException('Blocked a frame with origin from accessing a cross-origin frame.', 'SecurityError'); },
    });
    const outer = vi.spyOn(window, 'requestAnimationFrame').mockReturnValue(3);
    const cb = vi.fn();
    expect(() => frameRaf(iframeWith(crossOrigin))).not.toThrow();
    expect(frameRaf(iframeWith(crossOrigin))(cb)).toBe(3);
    expect(outer).toHaveBeenCalledWith(cb);
    outer.mockRestore();
  });

  it('falls back to the outer window with no iframe, no contentWindow, or no rAF on it', () => {
    const outer = vi.spyOn(window, 'requestAnimationFrame').mockReturnValue(5);
    for (const f of [null, undefined, iframeWith(null), iframeWith({})]) {
      expect(frameRaf(f as HTMLIFrameElement | null | undefined)(() => {})).toBe(5);
    }
    outer.mockRestore();
  });
});
