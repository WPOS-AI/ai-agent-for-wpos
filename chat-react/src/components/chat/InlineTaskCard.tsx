import * as React from 'react';
import type { TodoItem } from '../../types';
import type { TodoSubStep } from '../../hooks/useTodosWithSubSteps';
import { TaskActivityIcon } from '../icons/TaskActivityIcon';
import { useT } from '../../i18n/react';

interface InlineTaskCardProps {
  tasks: TodoItem[];
  /** Show "Tasks · N active · N running" header above the list. */
  showHeader?: boolean;
  /** Sub-steps keyed by `task.content`. When present, the card becomes
   *  expandable via a chevron — Figma node 161:887 (tasks opened). */
  subStepsByTodo?: Record<string, TodoSubStep[]>;
  /** Pin the in_progress task AND the header to the top of the nearest
   *  scrolling ancestor while completed/pending tasks scroll behind. */
  stickyRunning?: boolean;
  /** Pin ONLY the header ("Tasks · N active · N running") to the top while
   *  EVERY task — running included — scrolls underneath it (kanban #530).
   *  Distinct from `stickyRunning`, which also pins the running task row. */
  stickyHeader?: boolean;
  /** Background color of the surrounding scroll container — used so the
   *  sticky header hides tasks scrolling behind it. */
  stickyBg?: string;
  /** Controlled collapsed state (header-only, cards hidden — Figma 256:1131).
   *  When provided, the parent decides; pair with onCollapsedChange so the
   *  parent can shrink the wrapper and let the iframe expand. */
  collapsed?: boolean;
  onCollapsedChange?: (next: boolean) => void;
}

/* Figma 5775:2128 (Tasks panel v2) — muted ring stroke colors per status.
   Replaced the earlier saturated palette (257:1436) so the panel matches
   the new dark-on-dark task list:
     completed:   #36864A  (muted green)   — was #4ADA6E
     in_progress: #936344  (orange/brown)  — was #EB9860
     pending:     var(--text-placeholder)  (G0-DM)         — was #666666
   The orange/brown ring is the SOLE running-row visual signal — row bg
   is identical to other rows per Figma. */
const STATUS_RING: Record<TodoItem['status'], string> = {
  completed: '#36864A',
  in_progress: '#936344',
  pending: 'var(--text-placeholder)',
};

/* Catalog keys, translated where the pill renders. */
const STATUS_SUBTITLE: Record<TodoItem['status'], string> = {
  completed: 'chat.task.status.completed',
  in_progress: 'chat.task.status.inProgress',
  pending: 'chat.task.status.pending',
};

const FONT_GEIST = 'Geist, Inter Tight, ui-sans-serif, system-ui';
const FONT_MONO = 'JetBrains Mono, ui-monospace, monospace';

/* ── Icons ── */

function ChevronDown({ rotated }: { rotated: boolean }) {
  return (
    <svg
      width="14"
      height="14"
      viewBox="0 0 16 16"
      fill="none"
      aria-hidden
      style={{
        transform: rotated ? 'rotate(180deg)' : undefined,
        transition: 'transform 150ms ease',
      }}
    >
      <path d="M4 6L8 10L12 6" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function CheckIcon() {
  return (
    <svg width="10" height="7" viewBox="0 0 10 7" fill="none" aria-hidden>
      <path d="M1 3.5L3.8 6L9 1" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

/* Empty-state inbox icon — Figma 5203:17248 ("inbox-01"), 56.27×56.27,
   stroke #797979 width 2.5. Rendered centered inside the empty Tasks
   panel (Figma 5203:17241) above the "No activity" caption. */
function InboxEmptyIcon() {
  return (
    <svg
      width="56.27"
      height="56.27"
      viewBox="0 0 24 24"
      fill="none"
      xmlns="http://www.w3.org/2000/svg"
      aria-hidden
    >
      <path
        d="M2 13H6.59C6.85 13 7.07 13.07 7.27 13.21L9.34 14.69C9.55 14.83 9.77 14.9 10.03 14.9H13.97C14.23 14.9 14.45 14.83 14.65 14.69L16.72 13.21C16.93 13.07 17.15 13 17.41 13H22M2 13V18.2C2 19.88 2 20.72 2.33 21.36C2.61 21.93 3.07 22.39 3.64 22.67C4.28 23 5.12 23 6.8 23H17.2C18.88 23 19.72 23 20.36 22.67C20.93 22.39 21.39 21.93 21.67 21.36C22 20.72 22 19.88 22 18.2V13M2 13L3.94 5.21C4.1 4.59 4.18 4.28 4.35 4.05C4.5 3.85 4.69 3.68 4.92 3.57C5.17 3.44 5.49 3.44 6.13 3.44H17.87C18.51 3.44 18.83 3.44 19.08 3.57C19.31 3.68 19.5 3.85 19.65 4.05C19.82 4.28 19.9 4.59 20.06 5.21L22 13"
        stroke="#797979"
        strokeWidth="1.07"
        strokeLinecap="round"
        strokeLinejoin="round"
      />
    </svg>
  );
}

/* ── Sub-step row (Figma 161:887) ── */

const SUBSTEP_RING: Record<TodoSubStep['status'], string> = {
  completed: '#179336',
  running: '#A9663A',
  queued: '#5E5E5E',
};

function SubStepRow({
  step,
  isLast,
  showConnector,
}: {
  step: TodoSubStep;
  isLast: boolean;
  showConnector: boolean;
}) {
  const isRunning = step.status === 'running';
  const isCompleted = step.status === 'completed';
  const textColor = isRunning ? 'var(--text-body)' : isCompleted ? '#8C8C8C' : '#5E5E5E';

  return (
    <div
      style={{
        position: 'relative',
        display: 'flex',
        alignItems: 'center',
        height: 30,
        gap: 10,
        paddingInlineStart: 24,
        paddingInlineEnd: 16,
      }}
    >
      {showConnector && (
        <span
          aria-hidden
          style={{
            position: 'absolute',
            insetInlineStart: 24 + 5,
            top: 0,
            bottom: isLast ? '50%' : 0,
            width: 1,
            backgroundColor: 'var(--surface-hover)',
          }}
        />
      )}
      <span
        aria-hidden
        style={{
          position: 'relative',
          width: 10,
          height: 10,
          flexShrink: 0,
          display: 'inline-flex',
          alignItems: 'center',
          justifyContent: 'center',
          color: SUBSTEP_RING[step.status],
          borderRadius: '50%',
          zIndex: 1,
        }}
      >
        {isCompleted ? (
          <CheckIcon />
        ) : (
          <>
            <span
              style={{
                width: 10,
                height: 10,
                borderRadius: '50%',
                border: `1.5px solid ${SUBSTEP_RING[step.status]}`,
                backgroundColor: isRunning ? SUBSTEP_RING[step.status] : 'transparent',
              }}
            />
            {isRunning && (
              <span
                style={{
                  position: 'absolute',
                  inset: -3,
                  borderRadius: '50%',
                  border: `1.5px solid ${SUBSTEP_RING[step.status]}`,
                  opacity: 0.5,
                  animation: 'ewb-substep-pulse 1.4s ease-out infinite',
                }}
              />
            )}
          </>
        )}
      </span>
      <span
        style={{
          flex: 1,
          minWidth: 0,
          fontFamily: FONT_GEIST,
          fontSize: 12,
          fontWeight: 500,
          color: textColor,
          whiteSpace: 'nowrap',
          overflow: 'hidden',
          textOverflow: 'ellipsis',
        }}
      >
        {step.content}
      </span>
      {/* Always reserve the duration column so times right-align across
          rows, even when the running tool has no duration yet. */}
      <span
        style={{
          fontFamily: FONT_MONO,
          fontSize: 12,
          fontWeight: 500,
          color: isRunning ? '#A9663A' : '#797979',
          textAlign: 'end',
          flexShrink: 0,
          minWidth: 44,
        }}
      >
        {step.durationLabel || ''}
      </span>
    </div>
  );
}

/* ── Status pill (Figma 4708:1414 / 4708:1362 / 4708:1290) ──
 * Right-aligned badge that appears on hover.
 *   • running   — orange #936344 on rgba(147, 99, 68, 0.07)
 *   • completed — green  #36864A on rgba(54, 134, 74, 0.07)
 *   • pending   — gray   #797979 on solid var(--surface-hover)  (no chevron)
 * Running and completed include a chevron-down that rotates when the parent
 * task card is expanded. Pending pills are read-only — no chevron, just text.
 */
const STATUS_PILL_FG: Record<TodoItem['status'], string> = {
  in_progress: 'var(--fill_IBCZ5K)',
  completed:   'var(--fill_D3Q1CJ)',
  pending:     'var(--G1-DM)',
};
const STATUS_PILL_BG: Record<TodoItem['status'], string> = {
  in_progress: 'rgba(147, 99, 68, 0.07)',
  completed:   'rgba(54, 134, 74, 0.07)',
  pending:     'var(--surface-hover)',
};

function StatusPill({
  status,
  text,
  expanded,
  showChevron,
  visible,
}: {
  status: TodoItem['status'];
  text: string;
  expanded: boolean;
  showChevron: boolean;
  /** Drives the fade. Pill stays mounted so the transition runs in both
   *  directions; pointer-events is gated so the hidden pill doesn't catch
   *  clicks meant for the row underneath. */
  visible: boolean;
}) {
  const fg = STATUS_PILL_FG[status];
  const bg = STATUS_PILL_BG[status];
  return (
    <div
      style={{
        flexShrink: 0,
        display: 'inline-flex',
        alignItems: 'center',
        gap: 4,
        padding: '2px 8px',
        borderRadius: 4,
        backgroundColor: bg,
        color: fg,
        fontFamily: FONT_GEIST,
        fontSize: 13,
        lineHeight: '20px',
        fontWeight: 500,
        whiteSpace: 'nowrap',
        // Pure opacity crossfade — no translate, no asymmetric in/out
        // timing. Same 200ms ease curve as the card bg + title color so all
        // three transitions land on the same beat instead of cascading.
        opacity: visible ? 1 : 0,
        pointerEvents: visible ? 'auto' : 'none',
        transition: 'opacity 200ms ease',
      }}
      aria-hidden={!visible}
    >
      <span>{text}</span>
      {showChevron && (
        <span style={{ display: 'inline-flex' }}>
          <ChevronDown rotated={expanded} />
        </span>
      )}
    </div>
  );
}

/* ── Task card ── */

function TaskRow({
  task,
  subSteps,
  expanded,
  onToggle,
}: {
  task: TodoItem;
  subSteps?: TodoSubStep[];
  expanded: boolean;
  onToggle: () => void;
}) {
  const { t } = useT();
  // `content` is the row's title. `activeForm` is a computed progress
  // subtitle (useTodosWithSubSteps always overwrites it — "3 of 5 steps ·
  // started 2m ago", "Finished in 4m" — never the agent's own phrasing), so
  // it's still informative even though it isn't a title. A block/TodoWrite
  // update that retitles a task mid-turn and leaves `content` blank for that
  // snapshot used to render the row as a bare spinner with no text at all
  // (kanban #1976): falling back to activeForm, then a plain status word,
  // means the row always carries SOME text. The hover pill then skips
  // repeating activeForm as the subtitle once it's been promoted to the title.
  const statusLabel = t(STATUS_SUBTITLE[task.status]);
  const title = task.content || task.activeForm || statusLabel;
  const subtitle = (task.content ? task.activeForm : undefined) || statusLabel;
  // Figma 161:357 — in_progress title var(--text-body), completed/pending rest #797979,
  // completed/pending hover var(--text-muted) (node 290:649).
  const isRunning = task.status === 'in_progress';
  const hasSubSteps = !!subSteps && subSteps.length > 0;
  const [hovered, setHovered] = React.useState(false);
  const titleColor = isRunning ? 'var(--text-body)' : hovered || expanded ? 'var(--text-muted)' : '#797979';
  // Status pill (Figma 4708:1414 / 4708:1362 / 4708:1290) — right-side
  // cluster shown on hover/expand for every status. Running + completed
  // pills carry step/time text and a chevron; pending pills carry just
  // "In queue" with no chevron.
  const showStatusPill = hovered || expanded;
  const subStepsRef = React.useRef<HTMLDivElement>(null);

  // When the card opens (or a new sub-step lands while open), pin the
  // inner scroll to the bottom so the latest tool is visible — the user
  // sees the freshest activity, not the start of the list.
  React.useEffect(() => {
    if (!expanded || !subStepsRef.current) return;
    const el = subStepsRef.current;
    const id = requestAnimationFrame(() => {
      el.scrollTop = el.scrollHeight;
    });
    return () => cancelAnimationFrame(id);
  }, [expanded, subSteps?.length]);

  const expandedPanel = hasSubSteps ? (
    <div
      // 4 full sub-step rows + half of the 5th visible (4.5×30 + 14/16
      // padding = 165) — the half-visible 5th row is the affordance
      // telling the user "there's more, scroll inside".
      style={{
        maxHeight: expanded ? 165 : 0,
        opacity: expanded ? 1 : 0,
        overflow: 'hidden',
        transition: expanded
          ? 'max-height 380ms cubic-bezier(0.16, 1, 0.3, 1), opacity 220ms ease 80ms'
          : 'max-height 280ms cubic-bezier(0.4, 0, 0.2, 1), opacity 140ms ease',
        pointerEvents: expanded ? 'auto' : 'none',
      }}
      aria-hidden={!expanded}
    >
      <div
        ref={subStepsRef}
        style={{
          maxHeight: 165,
          overflowY: 'auto',
          padding: '14px 0 16px',
          scrollbarWidth: 'thin',
          scrollbarColor: 'var(--border-composer) transparent',
        }}
      >
        {subSteps!.map((step, i) => (
          <SubStepRow
            key={i}
            step={step}
            isLast={i === subSteps!.length - 1}
            showConnector={false}
          />
        ))}
      </div>
    </div>
  ) : null;

  return (
    <div
      onMouseEnter={() => setHovered(true)}
      onMouseLeave={() => setHovered(false)}
      onFocus={() => setHovered(true)}
      onBlur={() => setHovered(false)}
      className="ewb-inline-task-card"
      style={{
        // bg var(--surface-composer) (B5-DM) per Atif; border 1px B5-DM var(--surface-composer), radius 6px
        // (was bg B4-DM var(--bg-elevated); older 161:357 frame was var(--surface-hover) / var(--surface-canvas) / 12px).
        // Light mode overrides this fill to a subtle grey (see globals.css) so
        // the card separates from the near-white canvas the way #1C1C1C does
        // on the dark canvas; dark keeps --surface-composer.
        backgroundColor: 'var(--surface-composer)',
        border: '1px solid var(--border-composer)',
        borderRadius: 6,
        fontFamily: FONT_GEIST,
        overflow: 'hidden',
        transition: 'background-color 120ms ease',
      }}
    >
      <div
        role={hasSubSteps ? 'button' : undefined}
        tabIndex={hasSubSteps ? 0 : undefined}
        onClick={hasSubSteps ? onToggle : undefined}
        onKeyDown={
          hasSubSteps
            ? (e) => {
                if (e.key === 'Enter' || e.key === ' ') {
                  e.preventDefault();
                  onToggle();
                }
              }
            : undefined
        }
        aria-expanded={hasSubSteps ? expanded : undefined}
        style={{
          display: 'flex',
          // Figma 4708:1420 / 4708:1368 — single-row layout, 50px tall.
          // Title and pill share the row; height stays constant on hover.
          alignItems: 'center',
          padding: '0 16px',
          gap: 14,
          cursor: hasSubSteps ? 'pointer' : 'default',
          height: 50,
          boxSizing: 'border-box',
        }}
      >
        {isRunning ? (
          /* SVG spinner — dim base ring + bright rotating arc. The arc
             is a stroked circle with a dasharray that exposes only ~25%
             of its perimeter; the surrounding <g> rotates 360° on a
             loop, so the bright segment sweeps around the ring. The
             dim background ring keeps the orange/brown #936344 status
             color readable even when the bright arc is on the far side. */
          <svg
            aria-hidden
            width={14}
            height={14}
            viewBox="0 0 14 14"
            style={{ flexShrink: 0, overflow: 'visible' }}
          >
            <circle
              cx={7}
              cy={7}
              r={5.75}
              fill="none"
              stroke={STATUS_RING[task.status]}
              strokeOpacity={0.28}
              strokeWidth={1.5}
            />
            <g className="ewb-task-arc">
              <circle
                cx={7}
                cy={7}
                r={5.75}
                fill="none"
                stroke={STATUS_RING[task.status]}
                strokeWidth={1.5}
                strokeLinecap="round"
                strokeDasharray="9 27"
              />
            </g>
          </svg>
        ) : (
          <span
            aria-hidden
            style={{
              width: 14,
              height: 14,
              flexShrink: 0,
              borderRadius: '50%',
              border: `1.5px solid ${STATUS_RING[task.status]}`,
              boxSizing: 'border-box',
            }}
          />
        )}
        <p
          style={{
            flex: 1,
            minWidth: 0,
            margin: 0,
            fontSize: 14,
            lineHeight: '18px',
            // Figma 5775:2128 (style_6HGZIC) — Geist Regular 14 (weight 400).
            // Was 500 from the older 257:1436 panel.
            fontWeight: 400,
            color: titleColor,
            whiteSpace: 'nowrap',
            overflow: 'hidden',
            textOverflow: 'ellipsis',
            transition: 'color 160ms ease',
          }}
        >
          {title}
        </p>
        <StatusPill
          status={task.status}
          text={subtitle}
          expanded={expanded}
          // Pending rows have no sub-steps to expand into, so the chevron
          // never makes sense there even if subSteps were attached upstream.
          showChevron={hasSubSteps && task.status !== 'pending'}
          visible={showStatusPill}
        />
      </div>

      {expandedPanel}
    </div>
  );
}

// One-time keyframes for the running sub-step pulse + a utility class that
// hides scrollbars on the outer Tasks panel (consumers add the class to
// their scroll container so internal scrolling still works).
function PulseKeyframes() {
  return (
    <style>{`
      @keyframes ewb-substep-pulse {
        0%   { transform: scale(1);   opacity: 0.55; }
        70%  { transform: scale(1.6); opacity: 0;    }
        100% { transform: scale(1.6); opacity: 0;    }
      }
      @keyframes ewb-task-spin {
        to { transform: rotate(360deg); }
      }
      .ewb-task-arc {
        transform-origin: 7px 7px;
        animation: ewb-task-spin 0.95s linear infinite;
      }
      .ewb-tasks-scroll { scrollbar-width: none; -ms-overflow-style: none; }
      .ewb-tasks-scroll::-webkit-scrollbar { width: 0; height: 0; display: none; }
    `}</style>
  );
}

/**
 * Tasks list — Figma 257:1436 right-panel. Sort puts in_progress first,
 * pinning it at the top of the scroll container while completed/pending
 * tasks scroll behind. Pass `subStepsByTodo` to enable expand-to-show
 * sub-steps via the chevron.
 */
export function InlineTaskCard({
  tasks,
  showHeader = false,
  subStepsByTodo,
  stickyRunning = false,
  stickyHeader = false,
  stickyBg = 'var(--bg-base)',
  collapsed: collapsedProp,
  onCollapsedChange,
}: InlineTaskCardProps) {
  const { t: tr } = useT();
  // in_progress → pending → completed.
  const sorted = React.useMemo(() => {
    const rank = (s: TodoItem['status']) =>
      s === 'in_progress' ? 0 : s === 'pending' ? 1 : 2;
    return [...tasks].sort((a, b) => rank(a.status) - rank(b.status));
  }, [tasks]);

  // Only one card can be expanded at a time. Clicking a second card
  // collapses the first.
  const [expandedKey, setExpandedKey] = React.useState<string | null>(null);
  // Figma 256:1131 — Tasks-collapsed state: cards hidden, only the header
  // bar is shown. Supports both controlled (parent passes `collapsed` +
  // `onCollapsedChange`) and uncontrolled (internal) usage.
  const [internalCollapsed, setInternalCollapsed] = React.useState(false);
  const collapsed = collapsedProp ?? internalCollapsed;
  const setCollapsed = React.useCallback(
    (next: boolean | ((c: boolean) => boolean)) => {
      const resolved = typeof next === 'function' ? next(collapsed) : next;
      if (collapsedProp === undefined) setInternalCollapsed(resolved);
      onCollapsedChange?.(resolved);
    },
    [collapsed, collapsedProp, onCollapsedChange],
  );

  // NOTE: the collapse/expand height animation is owned by the Tasks REGION in
  // RightPanel (a single measured px height: header-height ↔ 35%), which clips
  // this body with overflow:hidden. So this component renders the body at its
  // full natural height in BOTH states and just marks it with data-tasks-body
  // so the region can measure where the body starts (= the always-visible
  // header height = the region's collapsed height). One animation, one owner —
  // symmetric by construction, no grid-fr / percentage dead-zone jank.

  // Empty state:
  //   • Inline (in-chat, showHeader=false) → render nothing; the message
  //     stream has no slot for an empty Tasks card.
  //   • Panel (showHeader=true) → Figma 5203:17241: "Tasks" header on top
  //     (right side shows just "0 active" — no "· N running" counterpart),
  //     plus a vertically-centred body with the inbox-01 icon (56.27 px,
  //     stroke #797979) + "No activity" caption (Geist Medium 12/16
  //     #797979) 8.73 px below it.
  if (!tasks || tasks.length === 0) {
    if (!showHeader) return null;
    return (
      <div
        style={{
          fontFamily: FONT_GEIST,
          height: '100%',
          display: 'flex',
          flexDirection: 'column',
        }}
      >
        <div
          data-tasks-header
          className="flex items-center justify-between"
          onClick={collapsed ? () => setCollapsed(false) : undefined}
          role={collapsed ? 'button' : undefined}
          tabIndex={collapsed ? 0 : undefined}
          aria-label={collapsed ? tr('chat.task.expandTasks') : undefined}
          onKeyDown={
            collapsed
              ? (e) => {
                if (e.key === 'Enter' || e.key === ' ') {
                  e.preventDefault();
                  setCollapsed(false);
                }
              }
              : undefined
          }
          style={{ cursor: collapsed ? 'pointer' : 'default' }}
        >
          <div className="flex items-center" style={{ gap: 6 }}>
            <span style={{ display: 'inline-flex' }}>
              <TaskActivityIcon />
            </span>
            {/* Figma 5203:17241 — "Tasks" text is Inter Medium 14 (NOT 15)
                var(--text-body) (G3-DM), left-aligned. */}
            <span
              style={{
                fontFamily: '"Inter", "Inter Tight", system-ui, sans-serif',
                fontSize: 14,
                fontWeight: 500,
                lineHeight: '20px',
                color: 'var(--text-body)',
                textAlign: 'start',
              }}
            >
              {tr('chat.task.tasks')}
            </span>
          </div>
          <div className="flex items-center">
            {/* Figma 5203:17241 — empty-state counter is just "0 active",
                no "· N running" half (there's nothing running). Geist
                Medium 12 #797979, right-aligned. */}
            <span
              onClick={(e) => {
                e.stopPropagation();
                setCollapsed((c) => !c);
              }}
              style={{
                fontFamily: '"Geist", "Inter Tight", system-ui, sans-serif',
                fontSize: 12,
                fontWeight: 500,
                lineHeight: '16px',
                color: '#797979',
                textAlign: 'end',
                cursor: 'pointer',
              }}
            >
              {tr('chat.task.zeroActive')}
            </span>
          </div>
        </div>
        {/* Empty-state body — Figma 5203:17241: inbox + caption centred
            in the remaining vertical space (flex:1 grows; collapses to 0
            naturally when the parent section is height-collapsed). */}
        {/* Always rendered (region clips it when collapsed) + tagged so the
            Tasks region can measure where the body starts = collapsed height. */}
        <div
          data-tasks-body
          style={{
            flex: 1,
            minHeight: 0,
            display: 'flex',
            flexDirection: 'column',
            alignItems: 'center',
            justifyContent: 'center',
            gap: '8.73px',
            opacity: collapsed ? 0 : 1,
            transition: 'opacity 200ms ease',
          }}
        >
            <InboxEmptyIcon />
            <span
              style={{
                fontFamily: 'Geist, Inter Tight, ui-sans-serif, system-ui',
                fontWeight: 500,
                fontSize: 12,
                lineHeight: '16px',
                color: '#797979',
                textAlign: 'center',
              }}
            >
              {tr('chat.task.noActivity')}
            </span>
        </div>
      </div>
    );
  }

  const activeCount = tasks.filter((t) => t.status !== 'completed').length;
  const runningCount = tasks.filter((t) => t.status === 'in_progress').length;

  const toggle = (key: string) => {
    setExpandedKey((prev) => (prev === key ? null : key));
  };

  // Figma 257:1436 — the "Tasks · counter" row sits 20px above the first
  // card. Sticky offset matches so the running card pins directly under it.
  const HEADER_GAP = 20;
  const HEADER_HEIGHT = 18; // ~Geist 15px line-height

  return (
    <div style={{ fontFamily: FONT_GEIST }}>
      <PulseKeyframes />
      {showHeader && (
        <div
          data-tasks-header
          className="flex items-center justify-between"
          // When collapsed, the whole header bar is the expand affordance —
          // clicking anywhere on it (label, counter, empty area) expands.
          onClick={collapsed ? () => setCollapsed(false) : undefined}
          role={collapsed ? 'button' : undefined}
          tabIndex={collapsed ? 0 : undefined}
          aria-label={collapsed ? tr('chat.task.expandTasks') : undefined}
          onKeyDown={
            collapsed
              ? (e) => {
                  if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    setCollapsed(false);
                  }
                }
              : undefined
          }
          style={
            stickyRunning || stickyHeader
              ? {
                  position: 'sticky',
                  top: 0,
                  zIndex: 2,
                  backgroundColor: stickyBg,
                  paddingBottom: collapsed ? 0 : HEADER_GAP,
                  transition: 'padding-bottom 200ms ease',
                  cursor: collapsed ? 'pointer' : 'default',
                }
              : {
                  marginBottom: collapsed ? 0 : HEADER_GAP,
                  transition: 'margin-bottom 200ms ease',
                  cursor: collapsed ? 'pointer' : 'default',
                }
          }
        >
          <div className="flex items-center" style={{ gap: 6 }}>
            {/* Activity icon turns green while any task is in_progress —
                replaces the blinking RunningStatusDot as the running signal.
                Falls back to the default light-grey when nothing's running. */}
            <span style={{ display: 'inline-flex' }}>
              <TaskActivityIcon color={runningCount > 0 ? 'var(--status-activity)' : undefined} />
            </span>
            {/* Figma 5132:15056 — "Tasks" text is Inter Medium 14 (NOT 15)
                var(--text-body) (G3-DM), left-aligned. */}
            <span
              style={{
                fontFamily: '"Inter", "Inter Tight", system-ui, sans-serif',
                fontSize: 14,
                fontWeight: 500,
                lineHeight: '20px',
                color: 'var(--text-body)',
                textAlign: 'start',
              }}
            >
              {tr('chat.task.tasks')}
            </span>
          </div>
          <div className="flex items-center">
            <span
              role="button"
              tabIndex={0}
              aria-label={collapsed ? tr('chat.task.expandTasks') : tr('chat.task.collapseTasks')}
              onClick={(e) => {
                e.stopPropagation();
                setCollapsed((c) => !c);
              }}
              onKeyDown={(e) => {
                if (e.key === 'Enter' || e.key === ' ') {
                  e.preventDefault();
                  e.stopPropagation();
                  setCollapsed((c) => !c);
                }
              }}
              style={{
                /* Figma 5132:15056 — counter is Geist Medium 12 #797979,
                   right-aligned. */
                fontFamily: '"Geist", "Inter Tight", system-ui, sans-serif',
                fontSize: 12,
                fontWeight: 500,
                lineHeight: '16px',
                color: '#797979',
                textAlign: 'end',
                cursor: 'pointer',
              }}
            >
              {tr('chat.task.activeRunning', { active: activeCount, running: runningCount })}
            </span>
          </div>
        </div>
      )}
      <div
        data-tasks-body
        // Full natural height in both states; the Tasks REGION (RightPanel)
        // owns the collapse via a single measured px-height animation and clips
        // this with overflow:hidden. data-tasks-body lets the region measure
        // where the body starts (= header height = collapsed region height).
        style={{
          opacity: collapsed ? 0 : 1,
          transition: 'opacity 200ms ease',
          pointerEvents: collapsed ? 'none' : 'auto',
        }}
      >
        <div style={{ display: 'flex', flexDirection: 'column', gap: 8 }}>
        {sorted.map((t, i) => {
          const subSteps = subStepsByTodo ? subStepsByTodo[t.content] : undefined;
          const key = `${i}-${t.content}`;
          const isRunning = t.status === 'in_progress';
          const stickyStyle: React.CSSProperties | undefined =
            stickyRunning && isRunning
              ? {
                  position: 'sticky',
                  top: showHeader ? HEADER_HEIGHT + HEADER_GAP : 0,
                  zIndex: 1,
                  // Drop-shadow on a transparent wrapper follows the inner
                  // card's rounded shape. Subtle lift so cards scrolling
                  // behind have a clear visual edge — without painting the
                  // panel bg around the card.
                  filter: 'drop-shadow(0 6px 10px rgba(0, 0, 0, 0.55))',
                }
              : undefined;
          return (
            <div key={key} style={stickyStyle}>
              <TaskRow
                task={t}
                subSteps={subSteps}
                expanded={expandedKey === key}
                onToggle={() => toggle(key)}
              />
            </div>
          );
        })}
        </div>
      </div>
    </div>
  );
}
