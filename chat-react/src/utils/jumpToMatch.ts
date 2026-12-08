/**
 * After opening a chat from a search result, bring the first rendered
 * occurrence of the query to the middle of the message list and flash it.
 *
 * The search endpoint returns no message id, so this matches on visible text.
 * Two things make a single scrollIntoView unreliable, so the position is
 * re-asserted for a short settle window:
 *  - messages render a moment after the chat is selected;
 *  - the list scrolls itself to the bottom on open and again once late content
 *    (markdown, images) has laid out, which would undo an early jump.
 * Any user scroll/click/key press stops it at once, so it never fights the
 * reader. If the match is in history that is not loaded, it does nothing.
 */
export function jumpToMatch(
  query: string,
  opts: { interval?: number; maxWait?: number; settleFor?: number } = {},
): () => void {
  const { interval = 120, maxWait = 3000, settleFor = 900 } = opts;
  const q = query.trim().toLowerCase();
  if (!q) return () => {};

  const startedAt = Date.now();
  let foundAt = 0;
  let flashed = false;
  let stop = () => {};

  const timer = window.setInterval(() => {
    const now = Date.now();
    const root = document.querySelector('.chat-messages-scroll');
    const el = root ? findMatch(root, q) : null;
    if (!el) {
      if (now - startedAt > maxWait) stop();
      return;
    }
    if (!foundAt) foundAt = now;
    if (!isCentered(root as Element, el)) el.scrollIntoView({ block: 'center', behavior: 'auto' });
    if (!flashed) {
      flashed = true;
      try {
        el.animate(
          [{ backgroundColor: 'rgba(250,204,21,0.35)' }, { backgroundColor: 'rgba(250,204,21,0)' }],
          { duration: 2000, easing: 'ease-out' },
        );
      } catch (_) { /* animate unsupported: the scroll alone is fine */ }
    }
    if (now - foundAt >= settleFor) stop();
  }, interval);

  const userEvents = ['wheel', 'touchstart', 'mousedown', 'keydown'] as const;
  const onUser = () => stop();
  stop = () => {
    window.clearInterval(timer);
    userEvents.forEach((e) => window.removeEventListener(e, onUser, true));
  };
  // The click that opened the result has already fired; only later input counts.
  window.setTimeout(() => userEvents.forEach((e) => window.addEventListener(e, onUser, true)), 0);
  return stop;
}

function isCentered(root: Element, el: HTMLElement): boolean {
  const r = root.getBoundingClientRect();
  const b = el.getBoundingClientRect();
  return Math.abs((b.top + b.height / 2) - (r.top + r.height / 2)) < 40;
}

function findMatch(root: Element, q: string): HTMLElement | null {
  const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
  let node: Node | null;
  while ((node = walker.nextNode())) {
    if ((node.nodeValue || '').toLowerCase().includes(q)) return node.parentElement;
  }
  return null;
}
