import * as React from 'react';
import { WposAvatar } from './WposAvatar';
import { useChat } from '../../context/ChatContext';
import { useT } from '../../i18n/react';
import type { TodoItem } from '../../types';

/* Shown immediately, before the agent's first real `\`\`\`todos` block
   lands — matches the exact steps AUTO_SCAN_PROMPT tells it to track, so
   there's no visible "jump" once the real list arrives and replaces this.
   Purely a placeholder: swapped out the instant currentTodos has anything. */
const placeholderTodos = (t: (key: string) => string): TodoItem[] => [
  { content: t('chat.siteScan.checkingPages'), status: 'in_progress' },
  { content: t('chat.siteScan.checkingWidgets'), status: 'pending' },
  { content: t('chat.siteScan.checkingSnippets'), status: 'pending' },
  { content: t('chat.siteScan.checkingPlugins'), status: 'pending' },
  { content: t('chat.siteScan.compilingStatus'), status: 'pending' },
];

const DOT_COLOR: Record<TodoItem['status'], string> = {
  in_progress: '#936344',
  completed: '#36864A',
  pending: '#575757',
};

function StepSpinner({ color }: { color: string }) {
  return (
    <svg aria-hidden width={12} height={12} viewBox="0 0 12 12" style={{ flexShrink: 0, overflow: 'visible' }}>
      <circle cx={6} cy={6} r={4.9} fill="none" stroke={color} strokeOpacity={0.28} strokeWidth={1.5} />
      <g className="site-scan-step-spinner" style={{ transformOrigin: '6px 6px', animation: 'site-scan-step-spin 0.95s linear infinite' }}>
        <circle cx={6} cy={6} r={4.9} fill="none" stroke={color} strokeWidth={1.5} strokeLinecap="round" strokeDasharray="7.7 23" />
      </g>
    </svg>
  );
}

/* Solid fill + white check — a thin outlined check at 12px read as barely
   different from the pending ring, so a done step didn't visibly register
   as "ticked". A filled circle is unambiguous at any size. */
function StepCheck({ color }: { color: string }) {
  return (
    <svg width={12} height={12} viewBox="0 0 12 12" fill="none" aria-hidden>
      <circle cx={6} cy={6} r={6} fill={color} />
      <path d="M3.4 6.2L5.1 7.9L8.6 4.2" stroke="#0F0F0F" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function StepDot({ status }: { status: TodoItem['status'] }) {
  const color = DOT_COLOR[status];
  if (status === 'in_progress') return <StepSpinner color={color} />;
  if (status === 'completed') return <StepCheck color={color} />;
  return <span aria-hidden style={{ width: 12, height: 12, borderRadius: '50%', border: `1.5px solid ${color}`, boxSizing: 'border-box', display: 'inline-block', flexShrink: 0 }} />;
}

/**
 * Full chat-area takeover shown while the auto-fired "scan my site" prompt
 * (see ChatContext's isAutoScanning) is running. Rendered as an overlay on
 * top of the normally-mounted MessageList/ChatInput (see ChatArea).
 *
 * Always shows a checklist below the WPOS mark — PLACEHOLDER_TODOS until the
 * agent's real `\`\`\`todos` block lands (the same one driving the Tasks
 * panel elsewhere), then the real thing, in place. The "Skip" button is
 * always visible — the user can bail out at any point, not just after a
 * wait.
 */
export function SiteScanningScreen() {
  const { t } = useT();
  const { currentTodos, dismissAutoScanning } = useChat();
  const todos = currentTodos.length > 0 ? currentTodos : placeholderTodos(t);

  /* The checklist box is sized to match the heading's own rendered width
     (not its own widest row) — measured off the real DOM node so it tracks
     whatever the heading actually renders at (font load, zoom, etc.) instead
     of a guessed pixel value. Row text that doesn't fit truncates with an
     ellipsis rather than forcing the box wider than the heading. */
  const headingRef = React.useRef<HTMLSpanElement>(null);
  const [boxWidth, setBoxWidth] = React.useState<number | null>(null);
  React.useLayoutEffect(() => {
    if (headingRef.current) setBoxWidth(headingRef.current.offsetWidth);
  }, []);

  /* The composer underneath keeps its `autoFocus` textarea while this
     overlay sits on top of it (MessageList/ChatInput stay mounted — see
     ChatArea). Without this, focus (and an in-flight keystroke, including
     Enter) lands in a composer the user can't see, and would deliver
     straight into the running scan. Moving focus to Skip on mount closes
     that (PR #353 review, non-blocking item 4). */
  const skipButtonRef = React.useRef<HTMLButtonElement>(null);
  React.useEffect(() => {
    skipButtonRef.current?.focus();
  }, []);

  return (
    <div className="h-full flex items-center justify-center px-5">
      <style>{
        '@keyframes site-scan-step-spin { to { transform: rotate(360deg); } }'
        + '@media (prefers-reduced-motion: reduce) { .site-scan-step-spinner { animation: none !important; } }'
      }</style>

      <div className="flex flex-col items-center text-center" style={{ width: '100%', maxWidth: 300 }}>
        <WposAvatar size={44} chip={false} />

        {/* Design-system H1 (same rule LicenseOnboarding/WelcomeScreen use
            for their heading: Hedvig Letters Serif, #D9D9D9) instead of a
            small Geist caption — this screen gets the same static heading
            treatment as the rest of the app (no shimmer here — the
            checklist below is what shows what's actually happening, so the
            heading doesn't need to animate too). */}
        <span
          ref={headingRef}
          style={{ fontFamily: 'var(--font-serif)', fontWeight: 400, fontSize: 32, lineHeight: 1.18, color: '#D9D9D9', marginTop: 20 }}
        >
          {t('chat.siteScan.heading')}
        </span>

        <div
          className="flex flex-col"
          style={{ width: boxWidth ?? undefined, gap: 4, marginTop: 26 }}
          role="status"
          aria-live="polite"
        >
          {todos.map((todo, i) => {
            const isActive = todo.status === 'in_progress';
            return (
              <div
                key={i}
                className="flex items-center"
                style={{
                  gap: 9,
                  padding: '6px 14px',
                  borderRadius: 8,
                  background: isActive ? 'rgba(147, 99, 68, 0.1)' : 'transparent',
                  transition: 'background-color 200ms ease',
                }}
              >
                <StepDot status={todo.status} />
                {/* Shimmer lives on the ACTIVE row now, not the heading —
                    it's the one thing genuinely happening right now, so it's
                    the one thing that animates. Inline `color` is omitted
                    when active: the shimmer class needs transparent text +
                    background-clip to show its gradient, and an inline color
                    (which always beats a class) would blank that out. */}
                <span
                  className={isActive ? 'swatcher-shimmer text-start truncate' : 'text-start truncate'}
                  style={{
                    flex: '1 1 0%',
                    minWidth: 0,
                    fontFamily: 'var(--font-geist)',
                    fontSize: 13.5,
                    lineHeight: '19px',
                    fontWeight: isActive ? 500 : 400,
                    letterSpacing: 0.1,
                    color: isActive ? undefined : todo.status === 'completed' ? '#797979' : '#4E4E4E',
                    transition: 'color 200ms ease',
                  }}
                >
                  {todo.content}
                </span>
              </div>
            );
          })}
        </div>

        <button
          ref={skipButtonRef}
          type="button"
          onClick={dismissAutoScanning}
          style={{
            marginTop: 22,
            background: 'transparent',
            color: '#9F9F9F',
            border: '1px solid #2E2E2E',
            borderRadius: 6,
            padding: '7px 16px',
            fontFamily: 'var(--font-geist)',
            fontSize: 13,
            fontWeight: 500,
            lineHeight: '20px',
            cursor: 'pointer',
          }}
        >
          {t('chat.siteScan.skip')}
        </button>
      </div>
    </div>
  );
}
