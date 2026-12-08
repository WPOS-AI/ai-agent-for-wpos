import { EFFORT_LABELS, type EffortLevel } from '@/utils/runtimeSelection';
import * as React from 'react';
import {
  Wrench,
  XCircle,
  Loader2,
  ChevronDown,
  Shield,
  FileText,
  FilePlus2,
  FilePen,
  Search,
  FolderSearch,
  Terminal,
  Globe,
  Trash2,
  ListChecks,
  Boxes,
  Image as ImageIcon,
  Database,
  MousePointerClick,
  Plug,
  type LucideIcon,
} from 'lucide-react';
import { cn } from '../../utils/cn';
import { useT } from '../../i18n/react';
import { t as translate } from '../../i18n';
import type { ToolUse } from '../../types';
import { useChat } from '../../context/ChatContext';
import { DriveLoader, ShimmerFlipText } from './WaitingMessage';
import { findResultImagePaths } from '../../utils/toolResultImages';
import { basename } from '../../utils/workspacePath';
import { JsonTree } from './JsonTree';
import { parseJsonLoose } from '../../utils/toolResultSummary';
import { ToolResultPane, type ToolResultImage } from './ToolResultPane';

interface ToolUseDisplayProps {
  tool: ToolUse;
  count?: number;
  /** Every call folded into this "× N" badge, in order. Expanding the badge
   *  renders one card per call; defaults to just `tool`. */
  tools?: ToolUse[];
}

/**
 * Tools that fold into the merged working-status activity line. Excludes
 * subagent task widgets (own log widget), the interactive tools (AskUserQuestion
 * / revision selectors need their own UI), TodoWrite (drives the Tasks panel)
 * and ToolSearch (internal noise).
 */
export function isMergeableTool(t: ToolUse): boolean {
  return (
    !t.subagentLogs?.length &&
    t.name !== 'AskUserQuestion' &&
    t.name !== 'select_widget_revision' &&
    t.name !== 'TodoWrite' &&
    t.name !== 'ToolSearch'
  );
}

/**
 * Merged "working-status" line for a whole response's tools. Mirrors
 * WaitingMessage: the WPOS cursor chip + a label that shimmers (same sweep)
 * and swaps to the current tool as each one runs ("Init Theme" → "Reading
 * file" → "Verifying the built…"). When the turn finishes it settles to
 * "N steps" with a chevron that expands the full MCP tool list.
 */
/** Show the agent's live narration as the "what I'm doing" status — the full
 *  latest narration line, with NO trailing dot/ellipsis. Falls back to the
 *  tool name when there's no narration text yet. */
function currentActionLabel(narration: string | undefined, fallback: string): string {
  const clean = (narration || '').replace(/\s+/g, ' ').trim();
  if (!clean) return fallback;
  const out = clean.replace(/[.…]+$/, '');
  return out || fallback;
}

/** Human "Worked for 11s" / "Worked for 2m 5s" from a millisecond duration. */
export function formatWorkedFor(ms: number): string {
  const total = Math.max(0, Math.round(ms / 1000));
  if (total < 60) return translate('chat.duration.seconds', { s: total });
  const m = Math.floor(total / 60);
  const s = total % 60;
  return s ? translate('chat.duration.minutesSeconds', { m, s }) : translate('chat.duration.minutes', { m });
}

export function ToolActivityGroup({
  tools,
  isStreaming,
  narration,
  todosActive,
  durationMs,
  fallbackDurationMs,
  creditsUsed,
  effort,
  stopped,
  trailing,
}: {
  tools: ToolUse[];
  isStreaming?: boolean;
  /** Agent's latest text output — shown (truncated) as the live status. */
  narration?: string;
  /** True while any TodoWrite item is still in_progress. Keeps the row from
   *  settling to "Task completed" while a task is genuinely running (#578). */
  todosActive?: boolean;
  /** Per-turn wall-clock duration (ms) — drives "Worked for 11s". */
  durationMs?: number;
  /** Timestamp-derived fallback duration, used only when `durationMs` is
   *  missing so the settled row never reads a bare "Task completed" (#777). */
  fallbackDurationMs?: number;
  /** Credits the turn consumed — shown on the right of the settled row. */
  creditsUsed?: number;
  /** Thinking effort the turn ran at, shown before the credits (ISS-1644). */
  effort?: string;
  /** The user stopped this turn: say so instead of "Worked for" (ISS-1642). */
  stopped?: boolean;
  /** The turn's "···" actions menu. It sits at the end of whichever row carries the "Worked for" label (the header while closed, the
   *  closing toggle once the list is open), level with the credits, instead of staying up at the top while the label is far below. */
  trailing?: React.ReactNode;
}) {
  const { t: tr } = useT();
  const [expanded, setExpanded] = React.useState(false);
  if (tools.length === 0) return null;

  // Shimmer for the WHOLE working phase (while the turn is streaming), like the
  // working-status video — not just the instants a tool's status is 'running'
  // (tools often finish too fast to catch, which made the animation look gone).
  //
  // Drive it off the whole-turn flag (`isStreaming` = isLatest && isProcessing)
  // OR an actively-running tool. The OR is the missing condition: there are
  // windows where the whole-turn flag is briefly false while a tool is still
  // executing — session_resume (isProcessing is restored a tick late), the slot
  // momentarily not being the "latest" one during a hand-off, or isProcessing
  // toggling between agentic sub-steps. Without `|| running` the label snapped
  // to static mid-run in those windows (the "shimmer not working" report). The
  // OR only ADDS shimmer while a tool is running, so a finished run (no running
  // tool, isStreaming false) still settles to static exactly once — no flicker.
  const running = [...tools].reverse().find((t) => t.status === 'running');
  // `todosActive` is the missing signal behind #578: isProcessing can flip
  // false between agentic sub-steps while a TodoWrite item is still
  // in_progress, which let the row settle to "Task completed" mid-task. Treat
  // an in_progress todo as activity so the label stays in-progress until the
  // work is actually done.
  const active = !!isStreaming || !!running || !!todosActive;
  const current = running ?? tools[tools.length - 1];
  const currentName = current.displayName || current.name.replace(/_/g, ' ');
  // While the turn is live, show the agent's current narration ("I'm doing
  // this…", first 6 words) instead of the raw MCP tool name — falls back to the
  // tool name if no narration yet. Settle to the completion label ONLY once
  // everything has finished (#155); never "completed" while a tool runs.
  // Settled duration: prefer the stamped per-turn durationMs; fall back to a
  // timestamp-derived value passed by the caller so the line NEVER settles to a
  // bare "Task completed" (the user wants "Worked for Xs" always, #777).
  const effDuration = durationMs ?? fallbackDurationMs;
  const settledText = stopped
    ? tr('chat.activity.stoppedByYou')
    : effDuration != null
    ? tr('chat.activity.workedFor', { duration: formatWorkedFor(effDuration) })
    // Last-resort (no duration at all, e.g. a turn with no timing): show a step
    // count, never the literal "Task completed".
    : tr('chat.activity.steps', { count: tools.length });
  const label = active
    ? currentActionLabel(narration, currentName)
    : settledText;

  // Group consecutive same-name tools for the expanded list ("Reading file × 3").
  const grouped: { tool: ToolUse; count: number; tools: ToolUse[] }[] = [];
  for (const tool of tools) {
    const name = tool.displayName || tool.name;
    const last = grouped[grouped.length - 1];
    if (last && (last.tool.displayName || last.tool.name) === name
      && !['running', 'pending'].includes(last.tool.status)
      && !['running', 'pending'].includes(tool.status)) {
      last.count++;
      last.tools.push(tool);
    } else {
      grouped.push({ tool, count: 1, tools: [tool] });
    }
  }

  // Settled label = settledText ("Worked for Xs", with the timestamp fallback,
  // else a step count) — never the literal "Task completed". While the turn is
  // live we keep the shimmering narration label instead.
  const settledLabel = settledText;
  const showCredits = !active && typeof creditsUsed === 'number' && creditsUsed > 0;
  // Credits and the actions menu, drawn once, on the row that carries the "Worked for" label.
  const meta = (showCredits || trailing) ? (
    <span className="ms-auto flex shrink-0 items-center gap-2">
      {showCredits && (
        <span className="text-[13px] leading-[18px] text-[var(--text-dim)]">
          {effort && EFFORT_LABELS[effort as EffortLevel] ? tr('chat.activity.effortPrefix', { effort: EFFORT_LABELS[effort as EffortLevel] }) : ''}{tr('chat.activity.creditsUsed', { count: creditsUsed! })}
        </span>
      )}
      {trailing}
    </span>
  ) : null;

  return (
    <div className="mt-2">
      {/* Settled row: "Worked for …" label on the left (text-only, no leading
          icon, no time / 3-dot menu) and the credits used on the right.
          Clicking the label toggles the MCP tool list. */}
      <div className="flex items-center justify-between gap-3">
        {/* Once expanded and settled, the toggle moves to the end of the list
            (below) — show only one "Worked for" row, never two. */}
        <button
          hidden={expanded && !active}
          onClick={() => setExpanded((e) => !e)}
          className={cn(
            'group/toolrow flex items-center gap-[12px] bg-transparent transition-colors min-w-0',
            expanded && !active && 'hidden',
          )}
        >
          {active ? (
            <span className="flex items-center gap-2 min-w-0" style={{ color: 'var(--text-body)' }}>
              <DriveLoader />
              <ShimmerFlipText
                text={label}
                flipKey={current?.id ?? current?.name ?? label}
                size={15}
                weight={400}
                truncate
              />
            </span>
          ) : (
            <span className="truncate text-[15px] font-normal leading-[20px] text-[var(--text-muted)] hover:text-[var(--text-body)]">
              {settledLabel}
            </span>
          )}
          {/* Chevron is hover-only: hidden by default, fades in on row hover (and
              stays visible while expanded). Kept IN FLOW via opacity (not display)
              so toggling it never shifts the layout. */}
          <ChevronDown
            size={15}
            className={cn(
              'shrink-0 -ms-[6px] text-[var(--text-dim)] transition-all',
              /* Hover-gated to the row button ONLY (group/toolrow) — not the
                 whole message slot, which has its own outer `.group` (#211). */
              expanded ? 'rotate-180 opacity-100' : 'opacity-0 group-hover/toolrow:opacity-100',
            )}
          />
        </button>

        {/* Right-side: credits used this turn and the actions menu (only once settled). Once the list is open and settled they move down to
            the closing toggle, so they stay level with the "Worked for" label. */}
        {!(expanded && !active) && meta}
      </div>

      {expanded && (
        // Flush-left under the "Task completed" label. The old ms-[46px]
        // indent aligned under the WPOS avatar, which has since been removed
        // (#574), so it left the tool list orphaned to the right — drop it.
        <>
          <div className="mt-2 flex flex-wrap items-start gap-1.5">
            {grouped.map(({ tool, count, tools: calls }) => (
              <ToolUseDisplay key={tool.id} tool={tool} count={count} tools={calls} />
            ))}
          </div>
          {/* A long list scrolls the header out of view — repeat the collapsible
              toggle at the end (chevron up) instead of a bare "Close". It carries the
              header's own label: "Worked for …" once settled, the live narration
              while the turn is still running. */}
          {/* While the turn is live the header above is still showing and
              collapses the list, so nothing is repeated here (it used to show
              the same name twice). Settled, the header hides, so this toggle
              carries "Worked for …". */}
          {!active && (
            <div className="mt-2 flex items-center justify-between gap-3">
              <button
                type="button"
                onClick={() => setExpanded(false)}
                className="flex items-center gap-[12px] bg-transparent min-w-0"
              >
                <span className="truncate text-[15px] font-normal leading-[20px] text-[var(--text-muted)] hover:text-[var(--text-body)]">
                  {label}
                </span>
                <ChevronDown size={15} className="shrink-0 -ms-[6px] rotate-180 text-[var(--text-dim)]" />
              </button>
              {meta}
            </div>
          )}
        </>
      )}
    </div>
  );
}

/**
 * Split a text body into React nodes, wrapping any /workspace/foo.ext
 * mentions in clickable spans that open the ArtifactPanel. Used for tool
 * Input / Result panes (which render JSON via <pre>, not markdown, so
 * the markdown.ts linkifier doesn't reach them).
 *
 * We don't bother with the URL-vs-text-context distinction the markdown
 * version does — tool input/result panes never contain hyperlinks, so
 * any /workspace/X.ext substring is safe to wrap.
 */
const TOOL_WS_PATH_RE = /(\/?workspace\/[A-Za-z0-9_./-]+\.[A-Za-z0-9]{1,8})/g;

function WorkspaceLinkified({ text, onOpen }: { text: string; onOpen: (path: string) => void }) {
  const { t } = useT();
  const parts = React.useMemo(() => {
    if (!text || !text.includes('workspace/')) return [{ kind: 'text' as const, value: text }];
    const out: Array<{ kind: 'text' | 'link'; value: string; path?: string }> = [];
    let lastIdx = 0;
    let m: RegExpExecArray | null;
    const re = new RegExp(TOOL_WS_PATH_RE.source, 'g');
    while ((m = re.exec(text)) !== null) {
      if (m.index > lastIdx) out.push({ kind: 'text', value: text.slice(lastIdx, m.index) });
      const stripped = m[1].replace(/^\/?workspace\//, '');
      out.push({ kind: 'link', value: m[1], path: stripped });
      lastIdx = m.index + m[1].length;
    }
    if (lastIdx < text.length) out.push({ kind: 'text', value: text.slice(lastIdx) });
    return out;
  }, [text]);
  return (
    <>
      {parts.map((p, i) => p.kind === 'link' && p.path ? (
        <span
          key={i}
          role="button"
          tabIndex={0}
          onClick={(e) => { e.stopPropagation(); onOpen(p.path!); }}
          onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); e.stopPropagation(); onOpen(p.path!); } }}
          style={{
            color: 'var(--link-workspace)',
            background: 'var(--link-chip-bg)',
            padding: '0 3px',
            borderRadius: 3,
            cursor: 'pointer',
            textDecoration: 'underline',
            textUnderlineOffset: 2,
          }}
          onMouseEnter={(e) => { (e.currentTarget as HTMLSpanElement).style.background = 'var(--link-chip-bg-hover)'; }}
          onMouseLeave={(e) => { (e.currentTarget as HTMLSpanElement).style.background = 'var(--link-chip-bg)'; }}
          title={t('chat.tool.openInArtifactViewer')}
        >
          {p.value}
        </span>
      ) : (
        <React.Fragment key={i}>{p.value}</React.Fragment>
      ))}
    </>
  );
}

/**
 * Map a tool to a RELEVANT lucide icon based on what it does, so each tool
 * badge shows a meaningful glyph (file, search, terminal, …) instead of a
 * generic wrench. Matched on the raw tool name + friendly displayName, so both
 * built-ins (Read/Grep/Bash) and MCP tools (`mcp__server__action`) resolve.
 * First match wins — order is specific (domain) → generic (file verbs) → fallback.
 */
function getToolIcon(tool: ToolUse): LucideIcon {
  const s = `${tool.name} ${tool.displayName || ''}`.toLowerCase();
  const has = (...keys: string[]) => keys.some((k) => s.includes(k));
  if (has('todo')) return ListChecks;
  if (has('widget', 'component', 'elementor', 'block')) return Boxes;
  if (has('sql', 'database', 'mysql', 'query', ' db')) return Database;
  if (has('screenshot', 'image', '.png', '.jpg', 'photo')) return ImageIcon;
  if (has('click', 'mouse', 'playwright', 'hover', 'press')) return MousePointerClick;
  if (has('websearch', 'web search')) return Globe;
  if (has('grep', 'search', 'find')) return Search;
  if (has('glob', 'list', 'dir', 'ls ')) return FolderSearch;
  if (has('fetch', 'http', 'url', 'browse', 'navigate', 'crawl')) return Globe;
  if (has('delete', 'remove', 'trash', ' rm')) return Trash2;
  // Before the generic file verbs: a PDF reads as one document glyph whether
  // it is being made, read or listed, instead of three unrelated icons.
  if (has('pdf')) return FileText;
  if (has('write', 'create', 'new file')) return FilePlus2;
  if (has('edit', 'patch', 'replace', 'modify', 'update file')) return FilePen;
  if (has('read', 'view', 'cat ', 'open file', 'get file')) return FileText;
  if (has('bash', 'shell', 'command', 'terminal', 'run', 'exec')) return Terminal;
  if (s.trimStart().startsWith('mcp__') || has('mcp')) return Plug;
  return Wrench;
}

/**
 * Tool arguments while they are still arriving.
 *
 * A half-written call is still JSON, so it renders as the same tree the
 * settled Input pane uses rather than the wall of escaped text it used to be
 * ("{\"file_path\": \"D:\\\\app\\\\…\", \"old_string\": \"{\\n \\\"name\\\"…").
 * Fields that have not arrived yet are simply absent from the tree, and each
 * one becomes readable the moment it lands.
 *
 * Falls back to the raw text only for the first instant, before even one
 * complete field has been sent.
 */
function StreamingInput({
  text,
  renderText,
}: {
  text: string;
  renderText: (t: string) => React.ReactNode;
}) {
  const { t: tr } = useT();
  const parsed = React.useMemo(() => parseJsonLoose(text), [text]);

  if (parsed.value !== undefined) {
    return (
      <div className="mt-1 space-y-1">
        <JsonTree data={parsed.value} maxHeight={180} />
        <div className="text-[10.5px] leading-[15px] text-[var(--text-dim)]">
          {tr('chat.tool.stillArriving')}
        </div>
      </div>
    );
  }

  return (
    <pre className="mt-1 max-h-[180px] overflow-y-auto whitespace-pre-wrap break-all font-mono text-[12px] leading-[18px] text-[var(--text-muted)]">
      {renderText(text)}
    </pre>
  );
}

/**
 * Compact tool badge that expands to show input/result.
 */
export function ToolUseDisplay({ tool, count = 1, tools }: ToolUseDisplayProps) {
  const { t } = useT();
  const [isExpanded, setIsExpanded] = React.useState(false);
  const calls = tools?.length ? tools : [tool];

  // Lead with a RELEVANT tool-type icon in the neutral UI tone (--text-muted)
  // so the tag reads as one cohesive dark pill. Running keeps the spinner and
  // error keeps red since those are status-critical; permission keeps its shield.
  const ToolIcon = getToolIcon(tool);
  const leadingIcon = () => {
    if (tool.status === 'running')
      return <Loader2 size={12} className="animate-spin text-[var(--fill_QH65CO)]" />;
    if (tool.status === 'permission_required')
      return <Shield size={12} className="text-[var(--fill_QH65CO)]" />;
    if (tool.status === 'error')
      return <XCircle size={12} style={{ color: 'oklch(63.7% 0.237 25.331)' }} />;
    return <ToolIcon size={12} className="text-[#797979]" />;
  };

  const displayName = tool.displayName || tool.name.replace(/_/g, ' ');

  return (
    <div className={cn(isExpanded && 'w-full')}>
      <button
        data-styled
        onClick={() => setIsExpanded(!isExpanded)}
        className="ewb-tool-tag inline-flex items-center gap-1.5 px-2.5 py-1 rounded-[8px] text-[12px] font-medium text-[#797979] transition-colors"
      >
        {leadingIcon()}
        <span className="truncate max-w-[200px] text-[#797979]">
          {displayName}
          {count > 1 && <span className="text-[var(--text-dim)]"> × {count}</span>}
        </span>
        {(tool.status === 'running' || isExpanded) && (
          <ChevronDown
            size={12}
            className={cn('transition-transform', isExpanded && 'rotate-180')}
          />
        )}
      </button>

      {isExpanded && (
        <div className="mt-2 w-full space-y-2">
          {calls.map((call, i) => (
            <ToolCallCard
              key={call.id || i}
              tool={call}
              position={calls.length > 1 ? t('chat.tool.position', { index: i + 1, total: calls.length }) : undefined}
            />
          ))}
        </div>
      )}
    </div>
  );
}

/** One call's expanded card: Input / Streaming / Result. */
function ToolCallCard({ tool, position }: { tool: ToolUse; position?: string }) {
  const { t } = useT();
  const { openArtifactPreview } = useChat();

  // Images to show inline above the result text. Prefer the bytes the tool
  // actually returned (screenshots come back as image blocks → data URLs); fall
  // back to serving an image file the tool wrote into the workspace.
  const resultImages = React.useMemo<ToolResultImage[]>(() => {
    // Label the thumbnail with whatever the tool called the file. Images
    // returned as bytes carry no name of their own, so fall back to the input.
    const named = (v: unknown) => (typeof v === 'string' && v ? basename(v) : '');
    const fromInput = named(tool.input?.filename) || named(tool.input?.path) || t('chat.tool.screenshot');
    if (tool.resultImages?.length) {
      const many = tool.resultImages.length > 1;
      return tool.resultImages.map((url, i) => ({ url, name: many ? `${fromInput} (${i + 1})` : fromInput }));
    }
    return findResultImagePaths(tool.input, tool.result).map((url) => {
      const last = decodeURIComponent(basename(url.split('?')[0]));
      return { url, name: last || fromInput };
    });
  }, [tool.resultImages, tool.input, tool.result, t]);

  // Clip the raw body for display. The cap is generous because it now renders
  // inside a collapsed Details section rather than always-on in the card.
  const truncatedResult = tool.result
    ? tool.result.length > 4000
      ? tool.result.slice(0, 4000) + '…'
      : tool.result
    : null;

  // Shared by the summary line and the Details text: workspace paths stay
  // clickable wherever they appear.
  const renderText = React.useCallback(
    (text: string) => <WorkspaceLinkified text={text} onOpen={openArtifactPreview} />,
    [openArtifactPreview],
  );

  return (
        <div data-testid="tool-call-card" className="w-full rounded-[10px] border border-[var(--border-input)] bg-[var(--bg-panel)] p-3 space-y-3">
          {position && (
            <div className="text-[10px] font-medium text-[var(--text-dim)]">{position}</div>
          )}
          {/* Input */}
          {Object.keys(tool.input || {}).length > 0 && (
            <div>
              <div className="text-[10px] font-semibold uppercase tracking-[0.08em] text-[var(--text-dim)]">{t('chat.tool.input')}</div>
              <div className="mt-1">
                <JsonTree data={tool.input} maxHeight={180} />
              </div>
            </div>
          )}

          {/* Streaming input — same tree as the settled Input pane, built from
              whatever has arrived so far. */}
          {tool.isStreaming && tool.streamingInput && (
            <div>
              <div className="text-[10px] font-semibold uppercase tracking-[0.08em] text-[var(--text-dim)]">{t('chat.tool.streaming')}</div>
              <StreamingInput text={tool.streamingInput} renderText={renderText} />
            </div>
          )}

          {/* Result — status, the file it touched, a human summary, then the
              full body folded away under Details. */}
          {(truncatedResult || resultImages.length > 0 || tool.status === 'running') && (
            <div>
              <div className="text-[10px] font-semibold uppercase tracking-[0.08em] text-[var(--text-dim)]">{t('chat.tool.result')}</div>
              <div className="mt-1.5">
                <ToolResultPane
                  tool={tool}
                  displayText={truncatedResult}
                  images={resultImages}
                  renderText={renderText}
                />
              </div>
            </div>
          )}
        </div>
  );
}
