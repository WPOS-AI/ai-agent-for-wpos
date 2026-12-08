import { EFFORT_LABELS, type EffortLevel } from '@/utils/runtimeSelection';
import * as React from 'react';
import { ArrowDown, Copy, Check, RefreshCw, ThumbsUp, ThumbsDown, MoreHorizontal, CornerUpLeft } from 'lucide-react';
import { useChat } from '../../context/ChatContext';
import { Message } from './Message';
import { WaitingMessage } from './WaitingMessage';
import { ToolActivityGroup, isMergeableTool, formatWorkedFor } from './ToolUseDisplay';
import { PlaybookActivityCard } from './PlaybookActivityCard';
import { TaskOutputCard, taskOutputs } from './TaskOutputCard';
import { useTodosWithSubSteps } from '../../hooks/useTodosWithSubSteps';
import { copyToClipboard } from '../../utils/clipboard';
import { stripTodosBlock } from '../../utils/todosBlock';
import { lastTurnStartIndex, startsNewTurn } from '../../utils/turnBoundary';
import { stripAskBlock } from '../../utils/askBlock';
import { revealBus } from '../../services/revealBus';
import { useT } from '../../i18n/react';

/** A message's raw `content` can be non-empty while carrying nothing to
 *  actually paint — a turn that's ONLY a fenced ```todos / ```ask block (no
 *  narration text) strips down to "". Anything gating "does this message have
 *  real output" must check the stripped text, not raw content, or it flashes
 *  an empty bubble the instant the fence text starts streaming in. */
function hasDisplayableText(content?: string): boolean {
  return !!stripTodosBlock(stripAskBlock(content)).trim();
}

/** Copy / Retry / Feedback for a completed response — rendered once at the END
 *  of the latest response (below the merged tool line). The actions are grouped
 *  under a single "···" (more-options) trigger rather than shown as standalone
 *  inline icons (kanban #777), opening a small dropdown menu on click. */
function ResponseActions({ content, onRetry, messageId, initialFeedback, revertRunId }: { content: string; onRetry?: () => void; messageId?: string; initialFeedback?: 'up' | 'down' | null; revertRunId?: string }) {
  const { t } = useT();
  const [copied, setCopied] = React.useState(false);
  const { sendMessageFeedback } = useChat();
  // Like / Dislike (thumbs up/down). The choice is persisted via the backend
  // (message metadata) so it survives reload, and reflected locally for instant
  // feedback. Seeded from the message's saved rating on mount/reload.
  const [feedback, setFeedback] = React.useState<'up' | 'down' | null>(initialFeedback ?? null);
  // Keep in sync if the restored value arrives/changes after mount.
  React.useEffect(() => { setFeedback(initialFeedback ?? null); }, [initialFeedback]);
  const [open, setOpen] = React.useState(false);
  const rootRef = React.useRef<HTMLDivElement>(null);

  // Close the menu on outside click or Escape (mirrors the other dropdowns).
  React.useEffect(() => {
    if (!open) return;
    const onMouseDown = (e: MouseEvent) => {
      if (rootRef.current && !rootRef.current.contains(e.target as Node)) setOpen(false);
    };
    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape') setOpen(false);
    };
    // Close on scroll — the menu is absolutely positioned to its trigger, so a
    // scroll of the message list would otherwise drag the open menu over the
    // pinned ChatInput below it (kanban). Capture phase catches the inner
    // scroll container, not just window.
    const onScroll = () => setOpen(false);
    document.addEventListener('mousedown', onMouseDown);
    document.addEventListener('keydown', onKeyDown);
    window.addEventListener('scroll', onScroll, true);
    return () => {
      document.removeEventListener('mousedown', onMouseDown);
      document.removeEventListener('keydown', onKeyDown);
      window.removeEventListener('scroll', onScroll, true);
    };
  }, [open]);

  const handleCopy = async () => {
    const ok = await copyToClipboard(content);
    if (ok) {
      setCopied(true);
      setTimeout(() => setCopied(false), 2000);
    }
    setOpen(false);
  };
  const handleRetryClick = () => {
    onRetry?.();
    setOpen(false);
  };
  const handleRevertClick = () => {
    if (revertRunId) window.dispatchEvent(new CustomEvent(REVERT_TURN_EVENT, { detail: { runId: revertRunId } }));
    setOpen(false);
  };
  const handleFeedback = (choice: 'up' | 'down') => {
    // Toggle: clicking the active choice clears it (null).
    const next = feedback === choice ? null : choice;
    setFeedback(next);
    if (messageId) sendMessageFeedback(messageId, next);
    setOpen(false);
  };

  // `inline-flex` keeps the trigger shrink-wrapped (flush-left under the text
  // column) rather than stretching the full message width. The menu is
  // absolutely positioned relative to this wrapper.
  return (
    <div ref={rootRef} className="relative inline-flex items-center gap-1">
      {revertRunId && (
        <button
          onClick={handleRevertClick}
          className="ewb-msg-action transition-colors"
          aria-label={t('chat.revert.menu')}
          title={t('chat.revert.menu')}
          data-testid="revert-turn-menu"
        >
          <CornerUpLeft size={16} />
        </button>
      )}
      <button
        onClick={() => setOpen((o) => !o)}
        className="ewb-msg-action transition-colors"
        aria-label={t('chat.message.moreOptions')}
        aria-haspopup="menu"
        aria-expanded={open}
        title={t('chat.message.moreOptions')}
      >
        <MoreHorizontal size={16} />
      </button>

      {open && (
        <div className="ewb-msg-menu" role="menu">
          {/* Copy only makes sense when there's text to copy (a tool-only turn
              has none) — hide it then, but keep retry/feedback. */}
          {content.trim() && (
            <button onClick={handleCopy} className="ewb-msg-menu-item" role="menuitem">
              {copied
                ? <Check size={14} className="text-[var(--accent-green)]" />
                : <Copy size={14} />}
              <span>{copied ? t('common.copied') : t('common.copy')}</span>
            </button>
          )}
          {onRetry && (
            <button onClick={handleRetryClick} className="ewb-msg-menu-item" role="menuitem">
              <RefreshCw size={14} />
              <span>{t('common.retry')}</span>
            </button>
          )}
          <button
            onClick={() => handleFeedback('up')}
            className={`ewb-msg-menu-item${feedback === 'up' ? ' is-active-up' : ''}`}
            role="menuitemradio"
            aria-checked={feedback === 'up'}
          >
            <ThumbsUp size={14} />
            <span>{feedback === 'up' ? t('chat.message.liked') : t('chat.message.like')}</span>
          </button>
          <button
            onClick={() => handleFeedback('down')}
            className={`ewb-msg-menu-item${feedback === 'down' ? ' is-active-down' : ''}`}
            role="menuitemradio"
            aria-checked={feedback === 'down'}
          >
            <ThumbsDown size={14} />
            <span>{feedback === 'down' ? t('chat.message.disliked') : t('chat.message.dislike')}</span>
          </button>
        </div>
      )}
    </div>
  );
}

/** Standalone "Worked for Xm Ys · N credits used" footer for a COMPLETED turn.
 *  The live UI shows this inside ToolActivityGroup, but that component returns
 *  null when there are no tools — and reloaded turns have no restored tools
 *  (the backend doesn't persist the tool timeline), so the footer vanished on
 *  reload (kanban #777). This renders the same settled summary from the
 *  persisted stats alone, with no tool-list expansion. Mirrors the styling of
 *  ToolActivityGroup's settled row. */
function WorkedForLine({ durationMs, creditsUsed, fallbackDurationMs, effort, stopped }: { durationMs?: number; creditsUsed?: number; fallbackDurationMs?: number; effort?: string; stopped?: boolean }) {
  // Prefer the stamped duration; fall back to a timestamp-derived value so the
  // line reads "Worked for Xs" and NEVER the bare "Task completed" the user
  // explicitly doesn't want (#777).
  const { t } = useT();
  const effDuration = durationMs ?? fallbackDurationMs;
  const showWorked = effDuration != null;
  const showCredits = typeof creditsUsed === 'number' && creditsUsed > 0;
  if (!showWorked && !showCredits && !stopped) return null;
  return (
    <div className="mt-2 flex items-center justify-between gap-3">
      <span className="truncate text-[15px] font-normal leading-[20px] text-[var(--text-muted)]">
        {stopped ? t('chat.activity.stoppedByYou') : showWorked ? t('chat.activity.workedFor', { duration: formatWorkedFor(effDuration!) }) : ''}
      </span>
      {showCredits && (
        <span className="shrink-0 text-[13px] leading-[18px] text-[var(--text-dim)]">
          {effort && EFFORT_LABELS[effort as EffortLevel] ? t('chat.activity.effortPrefix', { effort: EFFORT_LABELS[effort as EffortLevel] }) : ''}{t('chat.activity.creditsUsed', { count: creditsUsed! })}
        </span>
      )}
    </div>
  );
}
import { RevertTurn, REVERT_TURN_EVENT } from './RevertTurn';

/** A turn is worth offering "Revert task" for only when a tool that can change
 *  something ran successfully. Chat-only turns and read-only lookups have nothing
 *  to put back, so the action stays hidden for them. */
const READ_ONLY_TOOL = /(^|[_-])(get|list|read|search|find|fetch|view|show|check|describe|inspect|query|ping|guide|profile|screenshot|snapshot|todowrite|todo|ask|glob|grep|websearch|webfetch)([_-]|$)/i;
function turnMayHaveChanges(tools: Array<{ name: string; status: string }>): boolean {
  return tools.some((t) => t.status === 'success' && !READ_ONLY_TOOL.test(t.name.split('__').pop() || t.name));
}
import { cn } from '../../utils/cn';
import { ShareToCommunityCard } from './ShareToCommunityCard';

/**
 * Full-height slot chat layout.
 * Each user+assistant pair occupies one full-height viewport slot.
 * Only the latest slot is visible — previous slots scroll above.
 * Messages appear at the TOP of each slot.
 */

/** Custom eased scroll — much smoother than browser's native 'smooth'.
 *  Cancellable: each container holds a token; starting a new animation or
 *  calling cancelSmoothScroll bumps it, and in-flight frames stop writing.
 *  Without this, a wheel gesture during the 950ms ease was overwritten every
 *  frame — the scroller felt dead. */
const scrollAnimToken = new WeakMap<HTMLElement, number>();

function cancelSmoothScroll(container: HTMLElement) {
  scrollAnimToken.set(container, (scrollAnimToken.get(container) ?? 0) + 1);
}

/** How long the scroll-to-bottom click slides the chat down. */
const SCROLL_TO_BOTTOM_MS = 600;

function smoothScrollTo(container: HTMLElement, targetTop: number, duration = 680) {
  const start = container.scrollTop;
  const distance = targetTop - start;
  if (Math.abs(distance) < 2) return;
  const token = (scrollAnimToken.get(container) ?? 0) + 1;
  scrollAnimToken.set(container, token);
  const startTime = performance.now();

  // easeInOutQuart — slow start, fast middle, slow end
  const ease = (t: number) =>
    t < 0.5 ? 8 * t * t * t * t : 1 - Math.pow(-2 * t + 2, 4) / 2;

  const step = (now: number) => {
    if (scrollAnimToken.get(container) !== token) return; // cancelled / superseded
    const elapsed = now - startTime;
    const progress = Math.min(elapsed / duration, 1);
    container.scrollTop = start + distance * ease(progress);
    if (progress < 1) requestAnimationFrame(step);
  };

  requestAnimationFrame(step);
}

/** Presentation flag from PHP (admin + option wpos_undo_revert_ui); the route re-checks the capability. */
function undoRevertUiOn(): boolean {
  const v = (window.wposConfig ?? window.wpchatNext)?.undoRevertUi;
  return v === true || v === '1';
}

export function MessageList({ paddingBottom = 0, rightOffset = 0 }: { paddingBottom?: number; rightOffset?: number }) {
  const { t: tr } = useT();
  const {
    messages: allMessages,
    isStreaming,
    isProcessing,
    isRunActive,
    isThinking,
    thinkingDuration,
    processingStage,
    sendMessage,
    // CC4: re-attach already-uploaded files on retry (no re-upload). `sendMessage`
    // reads `attachedFiles` itself, so retry re-attaches then sends.
    attachExistingFile,
    attachedFiles,
  } = useChat();

  // True while the latest assistant message is still writing itself out (the
  // reveal runs a beat past isProcessing). The per-turn footer treats this as
  // "still working" so "Worked for Xs" and the actions menu wait for the text
  // to finish landing instead of appearing mid-stream.
  const revealing = React.useSyncExternalStore(revealBus.subscribe, revealBus.get);
  /* The auto-scan's synthetic prompt (ChatContext's AUTO_SCAN_PROMPT) is sent
     to the backend for real context but never shown — the user didn't type
     it, so echoing it back as a bubble would look like a stray glitch. Only
     the transcript is filtered; todo/retry logic below still sees it via
     allMessages where that matters. */
  const messages = React.useMemo(() => allMessages.filter((m) => !m.hidden), [allMessages]);
  /* Whether any TodoWrite item is still in_progress. The merged status row
     must not settle to "Task completed" while a task is genuinely running —
     the chat label and the Tasks panel were contradicting each other (#578). */
  const { hasActiveTodos } = useTodosWithSubSteps(messages, isRunActive);

  const containerRef = React.useRef<HTMLDivElement>(null);
  const lastSlotRef = React.useRef<HTMLDivElement>(null);
  const isNearBottomRef = React.useRef(true);
  const [showScrollButton, setShowScrollButton] = React.useState(false);
  // True while the scroll-to-bottom button plays its exit after a click.
  const [scrollBtnLeaving, setScrollBtnLeaving] = React.useState(false);
  const scrollBtnTimerRef = React.useRef<ReturnType<typeof setTimeout>>();
  React.useEffect(() => () => { if (scrollBtnTimerRef.current) clearTimeout(scrollBtnTimerRef.current); }, []);
  const [slotHeight, setSlotHeight] = React.useState(0);

  /* Entrance-animation gate. On a page reload, a restored conversation
     would otherwise run the 700ms fade/slide on its latest message — so the
     chat visibly animates in AFTER the right panel snaps in, reading as a
     cascade. We only enable the entrance animation once the user actually
     interacts this session (a send → isProcessing, or a live stream →
     isStreaming). Restored messages on first load render instantly, in sync
     with the right panel. */
  const animateEntranceRef = React.useRef(false);
  if (!animateEntranceRef.current && (isProcessing || isStreaming)) {
    animateEntranceRef.current = true;
  }
  const animateEntrance = animateEntranceRef.current;

  // Measure viewport height for slots
  React.useEffect(() => {
    const container = containerRef.current;
    if (!container) return;
    const update = () => setSlotHeight(container.clientHeight);
    update();
    const ro = new ResizeObserver(update);
    ro.observe(container);
    return () => ro.disconnect();
  }, []);

  /* Group messages into slots: each message that STARTS a turn opens a new one.
     A mid-run steer does not — it belongs to the run already on screen, and
     splitting there cut a live turn in two, so the first half read as finished
     work and the second as a fresh turn that had replaced it (turnBoundary). */
  const slots = React.useMemo(() => {
    const groups: typeof messages[] = [];
    let current: typeof messages = [];
    for (const msg of messages) {
      if (startsNewTurn(msg) && current.length > 0) {
        groups.push(current);
        current = [];
      }
      current.push(msg);
    }
    if (current.length > 0) groups.push(current);
    return groups;
  }, [messages]);

  const totalSlots = slots.length;

  // Smooth scroll to latest slot top on new message sent
  const prevSlotsLen = React.useRef(0);
  const isScrollingToSlotRef = React.useRef(false);
  /* Which conversation the list is showing. Opening another task (or the
     history arriving after a reload) is a fresh open even when the slot count
     happens to match, so it must land on the latest message (ISS-1642). */
  const conversationKey = allMessages[0]?.id ?? '';
  const prevConversationKey = React.useRef('');

  React.useEffect(() => {
    const container = containerRef.current;
    if (!container || slotHeight === 0) return;
    const switched = conversationKey !== prevConversationKey.current;
    if (totalSlots !== prevSlotsLen.current || switched) {
      const isInitial = prevSlotsLen.current === 0 || switched;
      prevSlotsLen.current = totalSlots;
      prevConversationKey.current = conversationKey;

      // Double rAF so new slot is painted and has a stable offsetTop
      requestAnimationFrame(() => {
        requestAnimationFrame(() => {
          const lastEl = lastSlotRef.current;
          if (!lastEl) return;

          if (isInitial) {
            /* Open at the newest message, like other chat apps. Pinned again
               once late content (markdown, images) has laid out. */
            const toBottom = () => {
              container.scrollTop = container.scrollHeight - container.clientHeight;
              isNearBottomRef.current = true;
              setShowScrollButton(false);
            };
            toBottom();
            setTimeout(toBottom, 150);
            return;
          }

          // 120ms pause — user sees their message land before previous slides up
          setTimeout(() => {
            isScrollingToSlotRef.current = true;
            smoothScrollTo(container, lastEl.offsetTop, 950);
            setTimeout(() => {
              isScrollingToSlotRef.current = false;
            }, 1000);
          }, 120);
        });
      });
    }
  }, [totalSlots, slotHeight, conversationKey]);

  // Track scroll position for button visibility
  const isAutoFollowingRef = React.useRef(false);

  React.useEffect(() => {
    const container = containerRef.current;
    if (!container) return;
    const handleScroll = () => {
      if (isAutoFollowingRef.current || isScrollingToSlotRef.current) return;
      const distFromBottom = container.scrollHeight - container.scrollTop - container.clientHeight;
      isNearBottomRef.current = distFromBottom < 80;
      setShowScrollButton(distFromBottom > 80);
    };
    container.addEventListener('scroll', handleScroll, { passive: true });
    return () => container.removeEventListener('scroll', handleScroll);
  }, []);

  // Streaming follow-scroll
  // CC1: read the latest slot node INSIDE the effect (not during render). The
  // old code did `const lastEl = lastSlotRef.current` at render time and used
  // that as an effect dep — but the ref is null on the render that mounts a new
  // slot, so the dep didn't change when a new slot appeared and the
  // MutationObserver could stay bound to the OLD slot (or nothing). Re-running
  // off `totalSlots` (which DOES change when a slot is added) re-reads the ref
  // after commit and re-subscribes the observers to the current last slot.
  React.useEffect(() => {
    const container = containerRef.current;
    if (!container) return;
    const lastEl = lastSlotRef.current;

    const pinToBottom = () => {
      if (!isNearBottomRef.current || isScrollingToSlotRef.current) return;
      const target = container.scrollHeight - container.clientHeight;
      if (Math.abs(container.scrollTop - target) < 1) return;
      isAutoFollowingRef.current = true;
      container.scrollTop = target;
      requestAnimationFrame(() => {
        requestAnimationFrame(() => {
          isAutoFollowingRef.current = false;
        });
      });
    };

    /* Coalesce the observer callbacks into ONE pinToBottom per animation
       frame. The MutationObserver below fires on every streamed token
       (characterData), and pinToBottom reads scrollHeight/clientHeight then
       writes scrollTop — so an un-throttled call per token forces a synchronous
       layout (reflow) on each token, which is what the "Forced reflow while
       executing JavaScript" console warnings flag during streaming. With the
       rAF gate, all the token mutations in a frame collapse into a single
       layout read + scroll write right before paint. */
    let pinRaf = 0;
    const schedulePin = () => {
      if (pinRaf) return;
      pinRaf = requestAnimationFrame(() => {
        pinRaf = 0;
        pinToBottom();
      });
    };

    const onUserScrollIntent = () => {
      if (isScrollingToSlotRef.current) return;
      requestAnimationFrame(() => {
        const distFromBottom = container.scrollHeight - container.scrollTop - container.clientHeight;
        if (distFromBottom > 80) {
          isNearBottomRef.current = false;
          setShowScrollButton(true);
        } else {
          // CC10: when the user scrolls back to within 80px of the bottom,
          // re-arm follow-scroll. Previously this only ever set the flag to
          // false, so once a user scrolled up, streaming never resumed
          // auto-following even after they scrolled back down to the bottom.
          isNearBottomRef.current = true;
          setShowScrollButton(false);
        }
      });
    };

    /* CC11: an UPWARD gesture releases follow-scroll by its DIRECTION, before
       any position check. The old post-hoc check needed the user to get more
       than 80px from the bottom in one frame — but a wheel tick moves ~40-60px,
       and during MCP/tool turns the Tasks card and tool widgets mutate the DOM
       continuously, so pinToBottom re-pinned every frame and the wheel felt
       completely dead (plain streaming has idle gaps between chunks, which is
       why it only showed on tool-heavy runs). Any user gesture also cancels an
       in-flight eased slot scroll so the user always wins instantly. */
    const releaseFollow = () => {
      cancelSmoothScroll(container);
      isScrollingToSlotRef.current = false;
      isNearBottomRef.current = false;
      // A gesture mid scroll-to-bottom slide: stop the button's exit too.
      if (scrollBtnTimerRef.current) {
        clearTimeout(scrollBtnTimerRef.current);
        scrollBtnTimerRef.current = undefined;
      }
      setScrollBtnLeaving(false);
      setShowScrollButton(true);
    };
    const onWheel = (e: WheelEvent) => {
      if (e.deltaY < 0) { releaseFollow(); return; }
      onUserScrollIntent();
    };
    /* Touch: direction = finger travel. Track the start Y per touch sequence;
       moving the finger DOWN scrolls the content up = release. */
    let touchStartY = 0;
    const onTouchStart = (e: TouchEvent) => { touchStartY = e.touches[0]?.clientY ?? 0; };
    const onTouchMove = (e: TouchEvent) => {
      const y = e.touches[0]?.clientY ?? 0;
      if (y > touchStartY + 4) { releaseFollow(); return; }
      onUserScrollIntent();
    };

    container.addEventListener('wheel', onWheel, { passive: true });
    container.addEventListener('touchstart', onTouchStart, { passive: true });
    container.addEventListener('touchmove', onTouchMove, { passive: true });
    const onKey = (e: KeyboardEvent) => {
      if (['ArrowUp', 'PageUp', 'Home'].includes(e.key)) { releaseFollow(); return; }
      if (['ArrowDown', 'PageDown', 'End', ' '].includes(e.key)) {
        onUserScrollIntent();
      }
    };
    container.addEventListener('keydown', onKey);

    const ro = new ResizeObserver(schedulePin);
    // Observe the viewport itself too: when its height changes (e.g. the Tasks
    // panel expanding/collapsing shrinks/grows `calc(100% - inputHeight)`), re-pin
    // to bottom so the latest messages follow up/down instead of being cut off.
    ro.observe(container);
    if (lastEl) ro.observe(lastEl);

    const mo = new MutationObserver(schedulePin);
    if (lastEl) {
      mo.observe(lastEl, { childList: true, subtree: true, characterData: true });
    }

    return () => {
      ro.disconnect();
      mo.disconnect();
      if (pinRaf) cancelAnimationFrame(pinRaf);
      container.removeEventListener('wheel', onWheel);
      container.removeEventListener('touchstart', onTouchStart);
      container.removeEventListener('touchmove', onTouchMove);
      container.removeEventListener('keydown', onKey);
      isAutoFollowingRef.current = false;
    };
    // CC1: drive re-subscription off the slot COUNT instead of the render-time
    // ref value. When a new slot mounts, totalSlots changes, the effect
    // re-runs, and the observers re-bind to the freshly-committed
    // lastSlotRef node.
  }, [totalSlots]);

  /* Live distance from the absolute scroll bottom, kept current by a dedicated
     listener (below) on EVERY scroll — user or programmatic. The input/Tasks
     panel changing height does NOT fire a scroll event, so at the moment the
     height changes this ref still holds the PRE-change distance, which is
     exactly what we re-anchor against. */
  const distFromBottomRef = React.useRef(0);
  React.useEffect(() => {
    const container = containerRef.current;
    if (!container) return;
    const track = () => {
      distFromBottomRef.current = Math.max(
        0,
        container.scrollHeight - container.scrollTop - container.clientHeight,
      );
    };
    track();
    container.addEventListener('scroll', track, { passive: true });
    return () => container.removeEventListener('scroll', track);
  }, []);

  /* Guard against a spurious reset to the top. When something outside the list
     (right-panel state, a layout pass) briefly unconstrains the scroll box, the
     browser clamps scrollTop to 0 and it never comes back — the chat "jumps to
     the oldest message" with no user input. A jump to exactly 0 from far down,
     with no wheel/touch/key/pointer input just before it and no scroll
     animation running, is never the user: put the view back at the same
     distance from the bottom once the layout has settled. */
  const lastUserInputRef = React.useRef(0);
  React.useEffect(() => {
    const container = containerRef.current;
    if (!container) return;
    const markInput = () => { lastUserInputRef.current = Date.now(); };
    let prevTop = container.scrollTop;
    let prevDist = Math.max(0, container.scrollHeight - container.scrollTop - container.clientHeight);
    const restore = () => {
      const target = container.scrollHeight - container.clientHeight - prevDist;
      if (container.scrollTop < 1 && target > 1) container.scrollTop = target;
    };
    const onScroll = () => {
      const top = container.scrollTop;
      const spurious = top === 0
        && prevTop > 200
        && Date.now() - lastUserInputRef.current > 800
        && !isScrollingToSlotRef.current;
      if (spurious) {
        requestAnimationFrame(() => requestAnimationFrame(restore));
        setTimeout(restore, 150);
        setTimeout(restore, 400);
        return; // keep prevTop / prevDist from before the jump
      }
      prevTop = top;
      prevDist = Math.max(0, container.scrollHeight - top - container.clientHeight);
    };
    container.addEventListener('scroll', onScroll, { passive: true });
    container.addEventListener('wheel', markInput, { passive: true });
    container.addEventListener('touchstart', markInput, { passive: true });
    container.addEventListener('touchmove', markInput, { passive: true });
    container.addEventListener('pointerdown', markInput, { passive: true });
    container.addEventListener('keydown', markInput);
    return () => {
      container.removeEventListener('scroll', onScroll);
      container.removeEventListener('wheel', markInput);
      container.removeEventListener('touchstart', markInput);
      container.removeEventListener('touchmove', markInput);
      container.removeEventListener('pointerdown', markInput);
      container.removeEventListener('keydown', markInput);
    };
  }, []);

  /* Re-anchor the view whenever the input's height changes — i.e. when the
     Tasks panel expands/collapses or the prompt grows multi-line. `paddingBottom`
     carries inputHeight + 30, so the latest slot's reserve grows/shrinks with it.
     We hold the SAME distance-from-bottom across the change (using the real,
     post-layout scrollHeight), so the message list rises by exactly the panel's
     growth and falls by exactly its shrink — the last message is never left
     behind the expanded panel, and it settles 30px above the bar at rest.
     Robust whether the slot is minHeight-bound or content-driven, pinned to the
     bottom or scrolled up. useLayoutEffect runs after the new padding is
     committed but before paint, so there's no flicker. */
  const prevPaddingRef = React.useRef(paddingBottom);
  React.useLayoutEffect(() => {
    const prev = prevPaddingRef.current;
    prevPaddingRef.current = paddingBottom;
    const container = containerRef.current;
    if (!container) return;
    // Skip the mount transition: inputHeight starts at 0 (paddingBottom = 30)
    // and jumps to its measured value on the first ResizeObserver pass. We only
    // re-anchor once we already had a REAL measurement to anchor from — the
    // initial scroll position is owned by the slot-scroll effect (isInitial).
    // A real input is always taller than this; 30 is the only sub-threshold case.
    if (prev <= 60) return;
    const target = container.scrollHeight - container.clientHeight - distFromBottomRef.current;
    container.scrollTop = Math.max(0, target);
  }, [paddingBottom]);

  /* Click → the chat slides down with the same eased scroll new messages use,
     while the button slides down and fades out. The slot-scroll guard keeps
     the scroll handlers from re-showing the button mid-slide; a wheel/touch
     gesture still cancels it (releaseFollow) and brings the button back. */
  const scrollToBottom = () => {
    const container = containerRef.current;
    if (!container) return;
    const target = container.scrollHeight - container.clientHeight;
    isNearBottomRef.current = true;
    const reduceMotion = typeof window !== 'undefined'
      && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    if (reduceMotion) {
      container.scrollTop = target;
      setShowScrollButton(false);
      return;
    }
    if (scrollBtnTimerRef.current) clearTimeout(scrollBtnTimerRef.current);
    isScrollingToSlotRef.current = true;
    setScrollBtnLeaving(true);
    smoothScrollTo(container, target, SCROLL_TO_BOTTOM_MS);
    scrollBtnTimerRef.current = setTimeout(() => {
      scrollBtnTimerRef.current = undefined;
      isScrollingToSlotRef.current = false;
      setShowScrollButton(false);
      setScrollBtnLeaving(false);
    }, SCROLL_TO_BOTTOM_MS + 40);
  };

  // Waiting orb logic. Anchored to the message that started the turn, so a
  // steer typed mid-run doesn't re-arm the indicator as if work had restarted.
  const lastUserIdx = lastTurnStartIndex(messages);
  const hasToolActivity = messages.some((m, i) =>
    i > lastUserIdx && m.role === 'assistant' && m.tools && m.tools.length > 0
  );
  // Real, rendered assistant text for this turn. We gate the waiting indicator
  // on this (not on hasThinkingContent) so the gap AFTER the thinking block
  // disappears but BEFORE the response streams isn't left blank — the swatcher
  // stays up until actual content/tools arrive, then is removed.
  const hasAssistantContent = messages.some((m, i) =>
    i > lastUserIdx && m.role === 'assistant' && hasDisplayableText(m.content)
  );
  // NOTE: deliberately NOT gating on `!isStreaming`. `message_start` flips
  // isStreaming true the instant the assistant message is created, but the
  // first thinking/text token lands a beat later — during that window the
  // bubble is empty and (if we hid the orb on isStreaming) nothing showed at
  // all: the "empty after Thinking" flash the user reported. Keeping the orb
  // gated only on real output (thinking / content / tools) means it stays up
  // through that gap and is replaced the moment actual output arrives.
  const rawShowWaiting = isProcessing && !isThinking && !hasAssistantContent && !hasToolActivity;
  // The assistant bubble has "taken over" the WPOS-icon column once it's
  // actively thinking, has streamed content, or has a tool running — at that
  // point it renders its OWN avatar. If the standalone "Thinking" indicator
  // lingered (the old 150ms hide-debounce did exactly that), BOTH avatars
  // paint at once for ~150ms — the icon looks like it duplicates / jumps as
  // the indicator hands off to the bubble. So we hide the indicator
  // IMMEDIATELY on takeover, and keep the short grace delay ONLY for the
  // genuine inter-token gap (e.g. message_start → first token, or the lull
  // between the thinking block ending and the response streaming) where the
  // bubble has nothing to show yet and the indicator must bridge it.
  const assistantTookOver = isThinking || hasAssistantContent || hasToolActivity;
  const [showWaiting, setShowWaiting] = React.useState(false);

  React.useEffect(() => {
    if (rawShowWaiting) {
      setShowWaiting(true);
    } else if (!isProcessing || assistantTookOver) {
      setShowWaiting(false);
    } else {
      const t = setTimeout(() => setShowWaiting(false), 150);
      return () => clearTimeout(t);
    }
  }, [rawShowWaiting, isProcessing, assistantTookOver]);

  const isFirstMessage = !messages.some((m) => m.role === 'assistant');

  /* CC4: preserve the original message's attachments on retry.
     The message stores already-uploaded `UploadedFile`s, but
     `sendMessage(content, files)` expects raw browser `File[]` (it runs them
     through fileApi.upload), so we can't hand the UploadedFiles straight to it.
     Instead we re-attach them via `attachExistingFile` (the designed no-reupload
     primitive) and defer the actual send until those files are present in
     `attachedFiles` — `sendMessage` reads attachedFiles itself. A small pending
     ref bridges the re-attach (async state) and the send. Previously retry
     resent only `content`, silently dropping the attachments. */
  const pendingRetryRef = React.useRef<{ content: string; fileIds: string[] } | null>(null);
  const handleRetry = React.useCallback(() => {
    const lastUser = [...messages].reverse().find((m) => m.role === 'user');
    if (!lastUser) return;
    const files = lastUser.files ?? [];
    if (files.length === 0) {
      sendMessage(lastUser.content);
      return;
    }
    pendingRetryRef.current = { content: lastUser.content, fileIds: files.map((f) => f.id) };
    for (const f of files) attachExistingFile(f);
  }, [messages, sendMessage, attachExistingFile]);

  // CC4: once the re-attached files have committed into `attachedFiles`, fire
  // the deferred retry send (so the attachments ride along) and clear the latch.
  React.useEffect(() => {
    const pending = pendingRetryRef.current;
    if (!pending) return;
    const ready = pending.fileIds.every((id) => attachedFiles.some((f) => f.id === id));
    if (!ready) return;
    pendingRetryRef.current = null;
    sendMessage(pending.content);
  }, [attachedFiles, sendMessage]);

  const lastTodoWriteMsgIdx = React.useMemo(() => {
    // Same turn scoping as the Tasks panel — a steer must not orphan the
    // running turn's task card by moving the boundary past it.
    const turnStart = lastTurnStartIndex(messages);
    let lastTodoIdx = -1;
    for (let i = messages.length - 1; i >= 0; i--) {
      if (messages[i].tools?.some((t) => t.name === 'TodoWrite')) { lastTodoIdx = i; break; }
    }
    if (lastTodoIdx > turnStart) return lastTodoIdx;
    return -1;
  }, [messages]);

  return (
    <div
      className="relative h-full overflow-hidden"
      /* data-ph-mask: messages carry site content, both what the user typed
         and what the agent read back, so replay shows their layout only. */
      data-ph-mask=""
    >
      <div
        ref={containerRef}
        className="overflow-y-auto overflow-x-hidden chat-messages-scroll"
        style={{
          // Full-height list, NO bottom padding — messagelist content renders
          // all the way down, BELOW/behind the (transparent) input so it shows
          // under the chatinput. The LAST slot reserves input clearance + 30px
          // gap via its own paddingBottom (see below) so a long response's tail
          // can always scroll above the input instead of hiding under it.
          height: '100%',
          ...(rightOffset ? { paddingInlineEnd: rightOffset } : {}),
        }}
      >
        {slots.map((slotMsgs, slotIdx) => {
          const isLatest = slotIdx === slots.length - 1;
          const globalMsgOffset = slots.slice(0, slotIdx).reduce((acc, s) => acc + s.length, 0);

          // ── Shared slot derivations (used by both the bubble list and the
          //    merged tool group below) ──
          const slotTools = slotMsgs
            .filter((m) => m.role === 'assistant')
            .flatMap((m) => (m.tools || []).filter(isMergeableTool));
          const slotWorking = isLatest && (isProcessing || revealing);
          // Reverted to pre-#93 behaviour: the agent's narration renders as
          // normal bubbles (full text), NOT suppressed into the merged tool
          // header. (The header still shows the merged tool activity.)

          return (
            <div
              key={slotIdx}
              ref={isLatest ? lastSlotRef : undefined}
              style={{
                minHeight: isLatest && slotHeight > 0 ? slotHeight : undefined,
                display: 'flex',
                flexDirection: 'column',
                justifyContent: 'flex-start',
                // Align the FIRST message with the 50px header/tabs-bar border
                // line. The LATEST (current) turn keeps its comfortable 50px top
                // gap — its spacing shouldn't change. Only the SCROLLED-BACK
                // history turns tighten to 20, so reading past turns isn't full
                // of dead space — otherwise 50 (top) + 40 (prev bottom) = 90px
                // between every turn (the gap Atif flagged).
                paddingTop: slotIdx === 0 || isLatest ? 50 : 20,
                // Gap between the last response and the prompt box. The LATEST
                // slot reserves the input's height + a 30px gap (passed in as
                // `paddingBottom` = inputHeight + 30) so the tail of a long
                // response scrolls fully ABOVE the overlapping input instead of
                // hiding under it. The slot's minHeight absorbs this for short
                // responses. Non-latest slots only need a small bottom pad so
                // the inter-turn gap stays tight (20 top + 16 bottom = 36px).
                paddingBottom: isLatest ? Math.max(40, paddingBottom) : 16,
                // 20px L/R so the message bubbles line up EXACTLY with the
                // chat input box edges (ChatArea pads the input by the same
                // --chat-pad-x/20px). Previously 30px, which inset the messages
                // 10px inside the input on each side — visible as the input
                // "overhanging" the text once the right panel collapsed and both
                // hit the shared --chat-content-max cap.
                paddingInlineStart: 'var(--chat-pad-x, 20px)',
                paddingInlineEnd: 'var(--chat-pad-x, 20px)',
                maxWidth: 'var(--chat-content-max)',
                marginInlineStart: 'auto',
                marginInlineEnd: 'auto',
                boxSizing: 'border-box',
              }}
            >
              <div className="group" style={{ display: 'flex', flexDirection: 'column' }}>
                {(() => {
                  // Keep only bubbles that have something to render in their own
                  // column. Regular tools are MERGED into the slot's single
                  // ToolActivityGroup, so a bubble whose only payload was tool
                  // calls (or that's empty mid-stream) would render a lone avatar
                  // with blank text — drop it here.
                  const lastMsg = messages[messages.length - 1];
                  const visible = slotMsgs.filter((m) => {
                    if (m.role !== 'assistant') return true;
                    const mtools = m.tools || [];
                    // Thinking is only PAINTED while actively thinking on the
                    // last bubble (AssistantMessage gates the ThinkingBlock on
                    // isActivelyThinking); completed thinking is intentionally
                    // hidden as noise. So thinking should keep a bubble alive
                    // ONLY when it's actually going to render — otherwise a
                    // message whose sole payload was now-finished thinking (e.g.
                    // it thought, then called a tool, emitting no text) passes
                    // this filter and paints as a blank avatar row: the "empty
                    // bubble" the user reported.
                    const showsThinking =
                      m.id === lastMsg?.id && isThinking && !!m.thinking?.some((b) => b.content?.trim());
                    // A fenced ```ask block (open or closed) must keep the bubble
                    // mounted even though it strips to no displayable text — its
                    // QuestionBlock panel is rendered BY this bubble once streaming
                    // completes (Message.tsx), so dropping the bubble here would
                    // mean the panel can never appear. A ```todos-only message has
                    // no such dependency (the side Tasks panel reads `messages`
                    // directly), so it's safe to drop and avoid a blank row.
                    const hasAskBlockMarker = /```ask\b/i.test(m.content || '');
                    const hasInteractive =
                      showsThinking ||
                      hasAskBlockMarker ||
                      mtools.some((t) => t.subagentLogs?.length) ||
                      mtools.some((t) => t.name === 'AskUserQuestion' || t.name === 'select_widget_revision') ||
                      !!m.error;
                    return hasDisplayableText(m.content) || hasInteractive;
                  });

                  // Merge consecutive PLAIN narration bubbles (assistant text
                  // only — no tools / thinking / errors) into ONE bubble so the
                  // agent's step-by-step narration reads as a single flowing
                  // paragraph instead of many separate spaced lines. The latest
                  // id / streaming flag is kept so retry + "last" styling still
                  // target the turn's end.
                  const merged: Array<(typeof visible)[number] & { _merged?: boolean }> = [];
                  for (const m of visible) {
                    const isPlain =
                      m.role === 'assistant' &&
                      !!m.content?.trim() &&
                      (m.tools || []).length === 0 &&
                      !m.error &&
                      !(m.id === lastMsg?.id && isThinking && m.thinking?.some((b) => b.content?.trim()));
                    const prevM = merged[merged.length - 1];
                    if (isPlain && prevM && prevM._merged) {
                      prevM.content = `${prevM.content || ''}\n${m.content}`;
                      prevM.id = m.id;
                      prevM.isStreaming = m.isStreaming;
                    } else {
                      merged.push(isPlain ? { ...m, _merged: true } : m);
                    }
                  }

                  let seenAssistant = false;

                  return merged.map((msg, i) => {
                    const isAssistant = msg.role === 'assistant';
                    const prev = merged[i - 1];
                    // First assistant bubble of the turn gets the avatar; the
                    // rest get a spacer (in AssistantMessage) so their text
                    // aligns under it = ONE agent response, paragraphs flowing.
                    const showAvatar = isAssistant && !seenAssistant;
                    if (isAssistant) seenAssistant = true;
                    // Consecutive assistant bubbles read as paragraphs of one
                    // response → tight gap; otherwise the normal turn gap.
                    const tight = isAssistant && prev?.role === 'assistant';
                    const marginTop = i === 0 ? 0 : tight ? 16 : 24;
                    const isLast = msg.id === lastMsg?.id;

                    // The FIRST assistant bubble carries the WPOS icon, which
                    // the "Thinking" WaitingMessage already painted in this
                    // exact spot. Animating it (aiFadeUp = 20px slide + fade)
                    // makes that icon visibly move and re-appear on the
                    // hand-off. So the icon-bearing bubble gets NO entrance
                    // animation — it materialises in place, icon unmoved, only
                    // the text changing. Later paragraph bubbles (no avatar,
                    // just a spacer) still fade up for polish.
                    const animStyle = isLatest && animateEntrance
                      ? msg.role === 'user'
                        ? { animation: 'userSlideUp 700ms cubic-bezier(0.22, 1, 0.36, 1) both', willChange: 'opacity, transform' }
                        : showAvatar
                          ? {}
                          : { animation: 'aiFadeUp 700ms cubic-bezier(0.16, 1, 0.3, 1) both', willChange: 'opacity, transform' }
                      : {};

                    return (
                      <div key={msg.id} style={{ ...animStyle, marginTop }}>
                        <Message
                          message={msg}
                          isActivelyThinking={isLast && isAssistant ? isThinking : false}
                          thinkingDuration={isLast && isAssistant ? thinkingDuration : undefined}
                          onRetry={isLast && isAssistant && !msg.isStreaming ? handleRetry : undefined}
                          showTaskCard={lastTodoWriteMsgIdx >= 0 && msg === messages[lastTodoWriteMsgIdx]}
                          showAvatar={showAvatar}
                          isLastAssistant={isLatest && isLast && isAssistant}
                          isLatestMessage={isLatest && isLast}
                        />
                      </div>
                    );
                  });
                })()}

                {/* Task-completed row + its Copy/Retry actions share ONE hover
                    target (`group/taskdone`) so the chevron + buttons reveal
                    only when hovering this row/actions area — not anywhere in
                    the message body (kanban #211). Mirrors the parent column
                    layout so wrapping introduces no visual shift. */}
                <div className="group/taskdone" style={{ display: 'flex', flexDirection: 'column' }}>
                {/* Per-turn footer row. Left: the merged tool-activity line
                    (live, shimmering → settles to "Worked for Xm Ys") or, once
                    reloaded (no tool timeline is persisted), the standalone
                    "Worked for Xm Ys" label. Right: "N credits used" followed by
                    the "···" actions menu (copy / retry / 👍 / 👎). Rendered for
                    EVERY completed turn so each message keeps its own stats +
                    actions after a page reload (kanban #777). */}
                {(() => {
                  // The turn's last assistant bubble carries the per-turn stats
                  // (handleResult stamps durationMs; restored from the DB on
                  // reload) → drives "Worked for Xm Ys · N credits used".
                  const lastA = [...slotMsgs].reverse().find((m) => m.role === 'assistant');
                  const stats = lastA?.metadata?.stats as
                    | { durationMs?: number; creditsUsed?: number; effort?: string; stopped?: boolean; runId?: string }
                    | undefined;
                  const hasStats =
                    stats?.durationMs != null || stats?.stopped ||
                    (typeof stats?.creditsUsed === 'number' && stats.creditsUsed > 0);
                  const assistantText = slotMsgs
                    .filter((m) => m.role === 'assistant')
                    .map((m) => m.content?.trim())
                    .filter(Boolean)
                    .join('\n\n');
                  // The "···" actions menu appears ONLY once the turn has fully
                  // settled — i.e. with the final "Worked for Xs · N credits
                  // used" footer, never mid-run. Gate strictly on "the latest
                  // slot is no longer processing": credits can be stamped while
                  // the agent is still working (a credits event mid-turn), which
                  // would flip hasStats true and let the menu leak in early — so
                  // hasStats alone is NOT a safe "done" signal for the live slot.
                  // Older (non-latest) slots are always done. Retry only makes
                  // sense for the latest turn.
                  const footerShown = hasStats || slotTools.length > 0;
                  const latestStillWorking = isLatest && (isProcessing || revealing);
                  const actionsMenu = !latestStillWorking && footerShown
                    ? <ResponseActions
                        content={assistantText}
                        onRetry={isLatest ? handleRetry : undefined}
                        messageId={lastA?.id}
                        initialFeedback={(lastA?.metadata?.feedback as 'up' | 'down' | undefined) ?? null}
                        revertRunId={!slotWorking && stats?.runId && undoRevertUiOn() && turnMayHaveChanges(slotTools) ? stats.runId : undefined}
                      />
                    : null;

                  // Timestamp-derived fallback so a settled turn whose durationMs
                  // never got stamped still reads "Worked for Xs" instead of a
                  // premature/empty "Task completed" (#777). Span of the slot's
                  // messages; only used when stats.durationMs is missing.
                  const slotTimes = slotMsgs.map((m) => m.timestamp).filter((t): t is number => typeof t === 'number');
                  const slotDerivedDuration = slotTimes.length >= 2
                    ? Math.max(0, Math.max(...slotTimes) - Math.min(...slotTimes)) || undefined
                    : undefined;

                  // While the LATEST slot is still working, never render a
                  // SETTLED footer (WorkedForLine "Task completed"/"Worked for").
                  // The live tool-activity line (ToolActivityGroup) handles its
                  // own shimmer. Guard on isProcessing — NOT on `turnInProgress`,
                  // which goes false the instant credits are stamped mid-run and
                  // let "Task completed" flash before the first MCP tool started.
                  if (slotTools.length === 0 && latestStillWorking) return null;
                  // Nothing to show for this turn → render nothing.
                  // Offered for EVERY finished turn that created a page or changed something on the site (not only the latest, so it does not
                  // vanish when the next message is sent), and never for a turn that only talked or read. When the turn produced a page,
                  // that page is what gets shared.
                  const madePages = actionsMenu ? taskOutputs(slotTools) : [];
                  const madePage = madePages[madePages.length - 1];
                  const shareCard = actionsMenu && (madePages.length > 0 || turnMayHaveChanges(slotTools))
                    ? <ShareToCommunityCard pageUrl={madePage?.url} title={madePage?.title} />
                    : null;
                  if (slotTools.length === 0 && !hasStats && !actionsMenu) return null;

                  return (
                    <>
                    {/* What the turn sent to the Playbook, above the "Worked for"
                        row: the proposals fold into that row, so list them first,
                        where they can be read. Outside the row so the ··· menu
                        stays level with "Worked for". */}
                    <PlaybookActivityCard tools={slotTools} />
                    {/* The pages/posts the turn produced, once it is done — a
                        card with an Open button, not the agent's inline links. */}
                    {!latestStillWorking && <TaskOutputCard tools={slotTools} />}
                    {/* Right under the page card, above "Worked for": the same kind of card, offering to share what the turn built. */}
                    {shareCard}
                    <div className="flex items-start justify-between gap-3" style={{ marginTop: 10 }}>
                      <div className="min-w-0 flex-1">
                        {slotTools.length > 0 ? (
                          <ToolActivityGroup
                            tools={slotTools}
                            isStreaming={slotWorking}
                            todosActive={isLatest && hasActiveTodos}
                            durationMs={stats?.durationMs}
                            fallbackDurationMs={slotDerivedDuration}
                            creditsUsed={stats?.creditsUsed}
                            effort={stats?.effort}
                            stopped={stats?.stopped}
                            trailing={actionsMenu}
                          />
                        ) : (
                          <WorkedForLine
                            durationMs={stats?.durationMs}
                            fallbackDurationMs={slotDerivedDuration}
                            creditsUsed={stats?.creditsUsed}
                            effort={stats?.effort}
                            stopped={stats?.stopped}
                          />
                        )}
                      </div>
                      {/* With tools, the menu is drawn by the activity group, level with its "Worked for" label. */}
                      {actionsMenu && slotTools.length === 0 && <div className="shrink-0 pt-[6px]">{actionsMenu}</div>}
                    </div>
                    {/* Undo ledger: put back what this turn wrote. Admin + flag only. */}
                    {!slotWorking && stats?.runId && undoRevertUiOn() && (
                      <div style={{ marginTop: 6 }}><RevertTurn runId={stats.runId} hideTrigger /></div>
                    )}
                    </>
                  );
                })()}

                {isLatest && showWaiting && (
                  <div style={{ marginTop: 26 }}>
                    <WaitingMessage isFirstMessage={isFirstMessage} label={processingStage ?? undefined} />
                  </div>
                )}

                {/* The per-turn actions menu ("···") now lives in the footer row
                    above, next to "N credits used". Keep a little breathing room
                    above the ChatInput on the latest slot. */}
                {isLatest && !showWaiting && <div style={{ paddingBottom: 20 }} />}
                </div>
                {/* Compaction is now shown as a notification strip wrapping the
                    prompt box (see ChatContext `isCompacting` → notifications),
                    not a separate in-chat bubble (#127). */}
              </div>
            </div>
          );
        })}

        {slots.length === 0 && (
          <div style={{ height: slotHeight > 0 ? slotHeight : '100vh' }} />
        )}
      </div>

      {/* No fade of its own behind the scroll-to-bottom button: the composer
          mask (ChatArea) already fades the text here, and a second fade on
          top of it stacked into a dark band that hid the last lines. */}
      {showScrollButton && (
        <button
          onClick={scrollToBottom}
          data-styled
          className={cn(
            'ewb-scroll-bottom-btn',
            scrollBtnLeaving && 'ewb-scroll-bottom-btn--leaving',
            'absolute left-1/2 -translate-x-1/2 z-10',
            'w-8 h-8 rounded-full',
            'flex items-center justify-center',
            'text-[var(--text-muted)] hover:text-[var(--text-primary)] transition-colors',
          )}
          // Glass from the design-system --glass-* tokens (fill, edge, blur,
          // shadow), per theme. They live in globals.css with
          // `!important` + id-scoped specificity because WP admin's own
          // `button { background: none !important }` reset overrides any inline
          // bg (the same reason QuestionBlock uses <div role="button">).
          // paddingBottom is the composer stack's height + 56 (ChatArea), so
          // this leaves a 24px gap between the button and the composer.
          style={{ bottom: `${paddingBottom - 32}px` }}
          aria-label={tr('chat.message.scrollToBottom')}
        >
          <ArrowDown size={16} />
        </button>
      )}

      <style>{`
        /* User message — launches up from near the input bar */
        @keyframes userSlideUp {
          from {
            opacity: 0;
            transform: translate3d(0, 80px, 0);
          }
          to {
            opacity: 1;
            transform: translate3d(0, 0, 0);
          }
        }

        /* AI message — gentle fade up from small offset */
        @keyframes aiFadeUp {
          from {
            opacity: 0;
            transform: translate3d(0, 20px, 0);
          }
          to {
            opacity: 1;
            transform: translate3d(0, 0, 0);
          }
        }

        @media (prefers-reduced-motion: reduce) {
          @keyframes userSlideUp {
            from { opacity: 0; }
            to   { opacity: 1; }
          }
          @keyframes aiFadeUp {
            from { opacity: 0; }
            to   { opacity: 1; }
          }
        }
      `}</style>
    </div>
  );
}