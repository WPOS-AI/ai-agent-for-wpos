import * as React from 'react';

/**
 * Auto-scroll hook that keeps chat scrolled to the bottom during streaming.
 *
 * Uses a MutationObserver to catch every DOM change (new tokens, tool blocks,
 * new messages) and a pixel-based "near bottom" check instead of
 * IntersectionObserver, which can miss rapid streaming updates.
 *
 * The sentinel element should be given generous min-height (e.g. 40vh)
 * so the latest message sits in the middle of the viewport, not crammed
 * at the very bottom.
 */
export function useAutoScroll(deps: unknown[] = []) {
  const containerRef = React.useRef<HTMLDivElement>(null);
  const sentinelRef = React.useRef<HTMLDivElement>(null);
  const isNearBottomRef = React.useRef(true);
  const isAutoScrollingRef = React.useRef(false);

  const NEAR_BOTTOM_PX = 150;

  const checkNearBottom = React.useCallback(() => {
    const el = containerRef.current;
    if (!el) return true;
    return el.scrollHeight - el.scrollTop - el.clientHeight < NEAR_BOTTOM_PX;
  }, []);

  /* Smooth by default — ChatGPT-style animated scroll on message
     append and explicit button clicks. The MutationObserver path
     opts into `{ instant: true }` because smooth scrolls queue
     during fast streaming and produce visible lag/jitter.
     The auto-scroll lock is held longer (~450ms) during smooth
     scrolls so the browser-driven `scroll` events the animation
     emits don't get mis-attributed to user intent and flip
     isNearBottomRef mid-animation. */
  const scrollToBottom = React.useCallback((opts?: { instant?: boolean }) => {
    const el = containerRef.current;
    if (!el) return;
    isAutoScrollingRef.current = true;
    if (opts?.instant) {
      el.scrollTop = el.scrollHeight;
      requestAnimationFrame(() => {
        requestAnimationFrame(() => {
          isAutoScrollingRef.current = false;
        });
      });
    } else {
      el.scrollTo({ top: el.scrollHeight, behavior: 'smooth' });
      window.setTimeout(() => {
        isAutoScrollingRef.current = false;
      }, 450);
    }
  }, []);

  // Track user scroll — only when the user scrolls, not our programmatic scrolls
  React.useEffect(() => {
    const el = containerRef.current;
    if (!el) return;

    const onScroll = () => {
      if (isAutoScrollingRef.current) return;
      isNearBottomRef.current = checkNearBottom();
    };

    el.addEventListener('scroll', onScroll, { passive: true });
    return () => el.removeEventListener('scroll', onScroll);
  }, [checkNearBottom]);

  // H6: the caller's `deps` array was spread directly as the effect's
  // dependency list. React requires the deps array to keep a CONSTANT length
  // between renders — a variable-length caller array (e.g. messages.length
  // changing the spread size) throws "the final argument changed size". We
  // instead hash deps into a single stable-length signature string, and include
  // scrollToBottom (previously omitted) so the effect always sees the current
  // callback.
  // Computed every render (cheap join) — NOT via useMemo, since useMemo's own
  // dependency array would reintroduce the variable-length problem.
  const depsSignature = deps
    .map((d) => (typeof d === 'object' && d !== null ? JSON.stringify(d) : String(d)))
    .join('|');

  // Scroll on explicit dep changes (new message added, streaming toggled).
  // Effect deps are now a fixed length: the hashed signature + scrollToBottom.
  React.useEffect(() => {
    if (isNearBottomRef.current) {
      scrollToBottom();
    }
  }, [depsSignature, scrollToBottom]);

  // MutationObserver — catches every DOM change during streaming
  // (new text nodes, new tool blocks, image loads, etc.)
  React.useEffect(() => {
    const el = containerRef.current;
    if (!el) return;

    const observer = new MutationObserver(() => {
      if (isNearBottomRef.current) {
        /* Instant during streaming — smooth would queue an animation
           per token and the scroll would lag behind the content. */
        scrollToBottom({ instant: true });
      }
    });

    observer.observe(el, {
      childList: true,
      subtree: true,
      characterData: true,
    });

    return () => observer.disconnect();
  }, [scrollToBottom]);

  return { containerRef, sentinelRef, scrollToBottom, isNearBottomRef };
}
