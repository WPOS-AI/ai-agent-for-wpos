import * as React from 'react';
import { WifiOff, Loader2 } from 'lucide-react';
import { useLayout } from '../context/LayoutContext';
import { useChat } from '../context/ChatContext';
import { MessageList } from './chat/MessageList';
import { ChatInput } from './chat/ChatInput';
import { ChatDisclaimer } from './chat/ChatDisclaimer';
import { WelcomeScreen } from './chat/WelcomeScreen';
import { useFirstRunSuggestions } from '../hooks/useFirstRunSuggestions';
import { WhatsNew } from './announcements/WhatsNew';
import { FeedbackCard } from './chat/FeedbackCard';
import { DragContextDemo } from './chat/DragContextDemo';
import { SiteScanningScreen } from './chat/SiteScanningScreen';
import { BrowserPreviewPanel } from './panels/BrowserPreviewPanel';
import { useT } from '../i18n/react';


/* Reload-flicker guard — when the user refreshes the tab in the middle
   of an active conversation, ChatContext persists the conversation id
   to sessionStorage so the chat restores. During the brief window
   between mount and the messages loading, `messages.length === 0` and
   the welcome screen would flash (centered chat input). Reading the
   persistence key synchronously at module init lets us suppress the
   welcome state for the first render pass so the input mounts at the
   bottom from the start, in lockstep with the message list. */
const RESTORE_KEY = 'wpchat_active_conversation';
function hasPendingRestore(): boolean {
  try {
    return !!sessionStorage.getItem(RESTORE_KEY);
  } catch {
    return false;
  }
}

/**
 * Center chat area — welcome screen (no messages) or chat message list +
 * input. All other views (search, settings, library, support, etc.) moved
 * to the right-panel tabs bar after the sidebar removal — this file no
 * longer routes by tabType.
 */
export function ChatArea() {
  const { t } = useT();
  const firstRun = useFirstRunSuggestions();
  const { previewMode, browserExpanded, setBrowserExpanded } = useLayout();
  const {
    connectionStatus,
    workspaceBlocked,
    messages,
    isProcessing,
    isStreaming,
    browserPreview,
    currentConversation,
    isLoadingMessages,
    credits,
    isAutoScanning,
    autoScanEligible,
  } = useChat();

  // When the account is out of credits the backend won't complete the
  // connection, so the chat sits on "Connecting…" forever. Suppress the
  // connection indicator in that case — the blocking <CreditsExhaustedModal>
  // takes over the screen with a "Buy credits" CTA, so a spinning
  // "Connecting…" underneath it is just noise.
  const creditsExhausted = !!credits && credits.credits <= 0;
  const inputWrapperRef = React.useRef<HTMLDivElement>(null);
  const [inputHeight, setInputHeight] = React.useState(0);

  /* Sticky "we're restoring a session" flag — captured once at mount.
     Once a conversation is hydrated (or we know there's nothing to
     restore), we let the predicate fall back to the runtime signals
     below so a deliberate new-chat after restore can still hit the
     welcome state. */
  const pendingRestoreRef = React.useRef<boolean>(hasPendingRestore());
  // Clear the sticky restore flag once EITHER the session has hydrated
  // (conversation/messages arrived) OR there's no longer anything to restore
  // in sessionStorage. The latter is the key fix: `startNewChat` (New task /
  // go-home) clears the active-conversation key, but this in-memory ref used to
  // stay true — so the welcome screen never showed after New task until a
  // reload (which re-read the now-empty key). Re-checking hasPendingRestore()
  // drops the flag the same render, so New task lands on the welcome state. A
  // genuine cold reload still keeps the key during restore, so the anti-flicker
  // suppression is preserved.
  if (pendingRestoreRef.current && (currentConversation || messages.length > 0 || !hasPendingRestore())) {
    pendingRestoreRef.current = false;
  }

  /* On a site that will almost certainly auto-scan (never scanned, not a
     dev/staging/trial-sandbox domain — see `autoScanEligible`), the fire
     effect can only act once the WS is fully connected + authenticated,
     which takes real time (seconds on a cold sandbox container). Until then
     `isWelcome` below would already be true, painting the full interactive
     welcome screen + composer — which the user then watches get replaced by
     the scanning takeover moments later. Render nothing instead for that
     narrow, bounded window (exactly `connectionStatus === 'connecting'`, the
     initial state — any other status, including 'error', falls through to
     the normal screen) rather than a composer that's about to be yanked
     away. */
  const scanPending =
    autoScanEligible &&
    !isAutoScanning &&
    connectionStatus === 'connecting' &&
    !currentConversation &&
    messages.length === 0 &&
    !pendingRestoreRef.current;

  const showWaiting = isProcessing && !isStreaming;
  /* Welcome only when truly fresh: no messages, nothing processing, no
     conversation hydrated yet, no in-flight message load, and no
     pending restore from sessionStorage. Otherwise we render the
     normal chat layout (bottom-pinned input) so the input doesn't
     animate from center to bottom on reload. */
  const isWelcome =
    !scanPending &&
    messages.length === 0 &&
    !showWaiting &&
    !currentConversation &&
    !isLoadingMessages &&
    !pendingRestoreRef.current;

  /* On reload we render the bottom-pinned layout immediately (so the input
     doesn't animate up from center — see isWelcome), but the restored
     conversation's messages are still being fetched. That left the input
     painted ALONE for a beat, then the message list popped in underneath it.
     `contentReady` gates a shared fade so the list + input appear together:
     it's false only during the INITIAL restore/load while the list is still
     empty, and flips true the moment messages land (or we know there's
     nothing to load). A runtime conversation switch keeps the current
     messages on screen (length > 0), so it never blanks — only the cold
     reload does. */
  const restoringMessages = pendingRestoreRef.current || isLoadingMessages;
  // When out of credits the WS never connects, so a pending session-restore
  // never resolves and `contentReady` would stay false — leaving a blank screen
  // behind the credits-exhausted modal. Force it true so the chat input (and
  // any messages) render and show, softly blurred, beneath the modal.
  const contentReady = creditsExhausted || (!isWelcome && (messages.length > 0 || !restoringMessages));

  // Collapsed browser thumbnail: visible when browser is active but not expanded
  const showCollapsedPreview = previewMode === 'browser' && !!browserPreview && !browserExpanded;

  // Measure ChatInput height dynamically so MessageList can pad its content.
  React.useEffect(() => {
    const el = inputWrapperRef.current;
    if (!el) return;
    const ro = new ResizeObserver(([entry]) => {
      setInputHeight(entry.borderBoxSize?.[0]?.blockSize ?? entry.contentRect.height);
    });
    ro.observe(el);
    return () => ro.disconnect();
  }, [isWelcome]);

  /* Figma (2031:4870): when browser expanded, chat input narrows from 846px to 724px.
     --chat-input-height is consumed by QuestionBlock's modal so it pops up
     directly above the chat input. Only set after the ResizeObserver has
     a real measurement (>0); otherwise the CSS fallback in consumers wins. */
  const chatStyle = {
    ...(browserExpanded ? { '--chat-content-max': '724px', '--chat-pad-x': '20px' } : {}),
    ...(inputHeight > 0 ? { '--chat-input-height': `${inputHeight}px` } : {}),
  } as React.CSSProperties;

  return (
    <div id="wpos-chat-area" className="relative h-full overflow-hidden" style={chatStyle}>
      {/* Connection status — the initial "Connecting…" state is intentionally
          NOT shown (it was noisy on every load and lingered when the backend
          was slow/blocked). Only genuine post-connect issues surface:
          Reconnecting, Server restarting, or Disconnected. Also hidden when out
          of credits (the credits-exhausted modal owns the screen then) and when
          the server named a workspace-level block (its banner owns the screen). */}
      {connectionStatus !== 'connected' && connectionStatus !== 'connecting' && !creditsExhausted && !workspaceBlocked && (
        <div className="absolute top-[25px] start-[20px] z-10 flex items-center gap-1.5 text-[12px] font-medium">
          {connectionStatus === 'restarting' ? (
            <>
              <Loader2 size={12} className="animate-spin" style={{ color: 'var(--icon-muted)' }} />
              <span style={{ color: 'var(--icon-muted)' }}>{t('shell.chat.serverRestarting')}</span>
            </>
          ) : connectionStatus === 'reconnecting' ? (
            <>
              <Loader2 size={12} className="animate-spin" style={{ color: 'var(--icon-muted)' }} />
              <span style={{ color: 'var(--icon-muted)' }}>{t('shell.chat.reconnecting')}</span>
            </>
          ) : (
            <>
              <WifiOff size={12} className="text-red-400" />
              <span className="text-red-400">{t('shell.chat.disconnected')}</span>
            </>
          )}
        </div>
      )}

      {scanPending ? (
        /* Blank on purpose — see the `scanPending` docstring above. */
        <div className="h-full" />
      ) : isWelcome ? (
        /* Welcome mode: centered content with inline ChatInput */
        <div className="relative h-full flex items-center justify-center px-5">
          <div className={`flex flex-col items-center w-full${firstRun.show ? ' h-full' : ''}`}>
            <WelcomeScreen suggestions={{ show: firstRun.show, onSelect: firstRun.select }}>
              <ChatInput welcomeMode />
            </WelcomeScreen>
          </div>
          <DragContextDemo />
          {/* "What's new" banner (and its modal), floating at the bottom of the
              empty screen so the composer stays alone under the heading.
              560px here; above the composer in a chat it takes the
              composer's full width. */}
          {!firstRun.show && (
            <div className="pointer-events-none absolute inset-x-0 bottom-6 flex justify-center px-5">
              <div className="pointer-events-auto w-full" style={{ maxWidth: 560 }}>
                <WhatsNew floating />
              </div>
            </div>
          )}
        </div>
      ) : (
        /* Normal mode: message list with bottom-pinned input */
        <>
          {/* Shared fade — list + input reveal together once messages are
              ready, so the input never paints alone on a cold reload. The
              wrapper keeps MessageList's full-height layout (h-full) intact. */}
          <div
            className="h-full"
            style={{
              opacity: contentReady ? 1 : 0,
              transition: 'opacity 180ms ease',
            }}
          >
            <MessageList paddingBottom={inputHeight + 56} rightOffset={0} />
          </div>
          {showCollapsedPreview && (
            <div className="absolute z-10 pointer-events-none start-0 end-0" style={{ bottom: inputHeight + 16, paddingInlineStart: 'var(--chat-pad-x, 20px)', paddingInlineEnd: 'var(--chat-pad-x, 20px)' }}>
              <div className="mx-auto flex justify-end" style={{ maxWidth: 'var(--chat-content-max)' }}>
                <div className="pointer-events-auto" style={{ width: 172 }}>
                  <BrowserPreviewPanel
                    expanded={false}
                    onExpand={() => setBrowserExpanded(true)}
                    onCollapse={() => setBrowserExpanded(false)}
                  />
                </div>
              </div>
            </div>
          )}
          {/* 20px breathing room on every side of the prompt bubble so it
              floats above the panel bg instead of being flush with the
              chat column edges. Wrapper is anchored at bottom:0 (not
              bottom:20) with paddingBottom:20 absorbing the breathing
              room — that way the wrapper bg fully MASKS any messages
              scrolling through the bottom 20px strip. Bg is var(--surface-canvas) to
              match the chat column (NOT --bg-base / var(--bg-base), which is
              the surrounding outer-shell color and would paint a visibly
              darker strip below the bubble). */}
          <div
            ref={inputWrapperRef}
            className="absolute z-10"
            style={{
              left: 0,
              right: 0,
              bottom: 0,
              paddingBottom: 20,
              // Fades in together with the message list (same contentReady
              // gate) so the input never appears before the messages on a
              // cold reload. Opacity-only — the box still lays out + is
              // measured by the ResizeObserver while hidden, so MessageList
              // gets its correct paddingBottom from frame one.
              opacity: contentReady ? 1 : 0,
              transition: 'opacity 180ms ease',
            }}
          >
            {/* Masks messages scrolling behind the composer. Covers the ENTIRE
                composer footprint so scrolled chat text can't peek through the
                transparent 6px gaps between the stacked notification/Tasks
                cards. The TOP is a gradient fade (transparent → var(--surface-canvas) over
                40px) instead of a hard edge — otherwise a message wider than the
                narrower cards gets sharply sliced in the L/R side zones and
                reads as cut-off text at the top corners. Below the fade it's
                solid var(--surface-canvas), so the inter-card gaps stay opaque. */}
            <div
              aria-hidden
              style={{
                position: 'absolute',
                left: 0,
                right: 0,
                // Extend ABOVE the composer (negative top) so the fade lives in
                // the message area — messages fade out as they scroll DOWN toward
                // the input, not just inside the composer (where the bubble's own
                // bg hid it). pointer-events:none so clicks pass through to the
                // messages underneath.
                top: -40,
                bottom: 0,
                pointerEvents: 'none',
                background: 'linear-gradient(to bottom, transparent 0, color-mix(in srgb, var(--surface-canvas) 55%, transparent) 44px, var(--surface-canvas) 84px)',
              }}
            />
            {/* Mirror MessageList's slot geometry EXACTLY — maxWidth
                --chat-content-max, centered, padded by the same --chat-pad-x
                (20px default, also 20 when the browser preview is expanded) — so
                the prompt bubble's left/right edges line up with the message
                bubbles in BOTH panel states. Without this, ChatInput would fill
                the whole content-max and, once the panel collapsed (content-max
                pinned below the column width), overhang the message slot.
                ChatInput's own internal mx-auto/maxWidth becomes a no-op here
                since this padded box is already narrower. */}
            <div
              style={{
                maxWidth: 'var(--chat-content-max)',
                marginInlineStart: 'auto',
                marginInlineEnd: 'auto',
                // 20px L/R — the message slot now uses the SAME 20px (see
                // MessageList), so the input bubble's edges line up exactly with
                // the message bubbles in every panel state, centered on the
                // shared --chat-content-max. Falls back to --chat-pad-x (20px)
                // when the browser preview is expanded, matching the messages.
                paddingInlineStart: 'var(--chat-pad-x, 20px)',
                paddingInlineEnd: 'var(--chat-pad-x, 20px)',
                boxSizing: 'border-box',
                position: 'relative',
              }}
            >
              <FeedbackCard />
              <WhatsNew />
              <ChatInput />
              <ChatDisclaimer />
            </div>
          </div>
          {isAutoScanning && (
            /* Overlay, NOT a swap-out: MessageList stays mounted underneath
               and keeps receiving the real stream (text, tool calls, auto-
               scroll) exactly like any other turn. Swapping it out for this
               screen and back used to hand MessageList a huge finished
               response on its very first mount — skipping the incremental
               auto-scroll a streamed reply normally gets — so the tail end
               (including the follow-up "ask" block) could land below the
               fold. Keeping it mounted means it's already scrolled to the
               right place by the time this overlay lifts. */
            <div
              className="absolute inset-0 z-20"
              style={{ background: '#171717' }}
            >
              <SiteScanningScreen />
            </div>
          )}
        </>
      )}
    </div>
  );
}
