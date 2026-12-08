/**
 * requestAnimationFrame for a preview iframe: the iframe's own, which fires
 * only after the frame itself has painted (the best first-paint signal), or
 * the outer window's when that isn't reachable.
 *
 * A cross-origin frame (the site redirected the preview to another host, or
 * the page was loaded sandboxed) throws a SecurityError on ANY property read of
 * its Window — including `typeof win.requestAnimationFrame` — so the read
 * itself has to be inside the try, not only the call.
 */
export function frameRaf(iframe: HTMLIFrameElement | null | undefined): (cb: FrameRequestCallback) => number {
  try {
    const win = iframe?.contentWindow;
    if (win && typeof win.requestAnimationFrame === 'function') {
      return win.requestAnimationFrame.bind(win);
    }
  } catch { /* cross-origin frame: use the outer window's */ }
  return (cb) => requestAnimationFrame(cb);
}
