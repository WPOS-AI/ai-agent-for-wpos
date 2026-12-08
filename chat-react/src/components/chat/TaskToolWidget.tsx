import * as React from 'react';
import { AlertTriangle, Check, ChevronDown, Loader2, Users, XCircle } from 'lucide-react';
import { cn } from '../../utils/cn';
import { useT } from '../../i18n/react';
import { t as translate } from '../../i18n';
import type { SubagentLogEntry } from '../../types';

/**
 * A subagent's live log.
 *
 * Kept as its own surface because it is not a tool RESULT: it is a running
 * transcript of another agent's steps, which arrives a line at a time and has
 * no single body to summarise. What it does share with the result pane is the
 * vocabulary, so a subagent reads as part of the same system: the same four
 * status states in the same colours, an action glyph, a one-line summary of
 * what happened, and the same card, spacing and disclosure.
 */

/* Same semantic colours the result pane uses, so state reads as state. */
const STATE = {
  success: { color: 'oklch(72.3% 0.219 149.579)', labelKey: 'chat.status.success', Icon: Check },
  warning: { color: 'oklch(79.5% 0.184 86.047)', labelKey: 'chat.status.warning', Icon: AlertTriangle },
  error: { color: 'oklch(63.7% 0.237 25.331)', labelKey: 'common.error', Icon: XCircle },
  running: { color: 'oklch(70.7% 0.165 254.624)', labelKey: 'chat.status.running', Icon: Loader2 },
} as const;

type TaskStatus = keyof typeof STATE;

interface TaskToolWidgetProps {
  toolName: string;
  logs: SubagentLogEntry[];
  isStreaming?: boolean;
}

/**
 * What the run amounts to. A subagent reports per-step outcomes rather than a
 * final verdict, so the state is derived: any error fails the run, an error
 * that the agent carried on past is a warning, otherwise it succeeded.
 */
function resolveStatus(logs: SubagentLogEntry[], isStreaming?: boolean): TaskStatus {
  if (isStreaming) return 'running';
  const errors = logs.filter((l) => l.level === 'error' || l.toolStatus === 'error').length;
  if (errors === 0) return 'success';
  const lastMeaningful = [...logs].reverse().find((l) => l.level !== 'text');
  const endedBadly = lastMeaningful?.level === 'error' || lastMeaningful?.toolStatus === 'error';
  return endedBadly ? 'error' : 'warning';
}

/** "1 step, no errors" / "7 steps, 2 errors" — the run in one line. */
function summarize(logs: SubagentLogEntry[], status: TaskStatus): string {
  const steps = logs.filter((l) => l.level !== 'text').length;
  const errors = logs.filter((l) => l.level === 'error' || l.toolStatus === 'error').length;
  if (status === 'running') {
    return steps === 0 ? translate('chat.subagent.startingUp') : translate('chat.subagent.stepsSoFar', { count: steps });
  }
  if (steps === 0) return translate('chat.subagent.nothingToReport');
  const stepText = translate('chat.subagent.steps', { count: steps });
  return errors > 0
    ? translate('chat.subagent.stepsWithErrors', { steps: stepText, errors: translate('chat.subagent.errors', { count: errors }) })
    : translate('chat.subagent.stepsNoErrors', { steps: stepText });
}

export function TaskToolWidget({ toolName, logs, isStreaming }: TaskToolWidgetProps) {
  const { t } = useT();
  const [isExpanded, setIsExpanded] = React.useState(true);
  const logsEndRef = React.useRef<HTMLDivElement>(null);

  // Auto-scroll logs
  React.useEffect(() => {
    if (isExpanded && isStreaming) {
      logsEndRef.current?.scrollIntoView({ behavior: 'smooth' });
    }
  }, [logs.length, isExpanded, isStreaming]);

  const displayName = toolName.replace(/_/g, ' ');
  const status = resolveStatus(logs, isStreaming);
  const { color, labelKey, Icon } = STATE[status];
  const label = t(labelKey);

  // Aggregate text logs
  const textContent = logs
    .filter((l) => l.level === 'text')
    .map((l) => l.message)
    .join('');

  const toolLogs = logs.filter((l) => l.level !== 'text');

  return (
    <div className="mb-2 w-full overflow-hidden rounded-[10px] border border-[#2b2b2b] bg-[var(--bg-panel)]">
      <button
        onClick={() => setIsExpanded(!isExpanded)}
        aria-expanded={isExpanded}
        className="flex w-full items-center gap-2 bg-transparent px-3 py-2.5 text-start transition-colors"
      >
        <span
          className="inline-flex shrink-0 items-center gap-1 rounded-[5px] px-1.5 py-[2px] text-[10px] font-semibold uppercase tracking-[0.06em]"
          style={{ color, background: `color-mix(in oklch, ${color} 15%, transparent)` }}
        >
          <Icon
            size={10}
            strokeWidth={status === 'success' ? 3 : 2.25}
            className={status === 'running' ? 'animate-spin' : undefined}
          />
          {label}
        </span>
        <Users size={13} className="shrink-0 text-[var(--text-dim)]" aria-hidden="true" />
        <span className="min-w-0 flex-1 truncate text-[13px] font-semibold leading-[18px] text-[var(--text-body)]">
          {displayName}
        </span>
        <ChevronDown
          size={13}
          className={cn('shrink-0 text-[var(--text-dim)] transition-transform', isExpanded && 'rotate-180')}
        />
      </button>

      <div className="px-3 pb-2.5">
        <p className="m-0 text-[11.5px] leading-[17px] text-[var(--text-muted)]">
          {summarize(logs, status)}
        </p>
      </div>

      {isExpanded && (toolLogs.length > 0 || textContent) && (
        <div className="max-h-[250px] overflow-y-auto border-t border-[#242424]">
          {/* Per-step activity */}
          {toolLogs.length > 0 && (
            <div className="space-y-1 px-3 py-2">
              {toolLogs.map((log, i) => (
                <div key={i} className="flex items-center gap-2 text-[12px] leading-[18px]">
                  <LogIcon level={log.level} status={log.toolStatus} />
                  <span
                    className="min-w-0 flex-1 truncate"
                    style={{
                      color: log.level === 'error' || log.toolStatus === 'error'
                        ? STATE.error.color
                        : 'var(--text-dim)',
                    }}
                  >
                    {log.message}
                  </span>
                </div>
              ))}
            </div>
          )}

          {/* Streamed narration */}
          {textContent && (
            <div className="border-t border-[#242424] px-3 py-2">
              <pre className="m-0 whitespace-pre-wrap font-[var(--font-content)] text-[12px] leading-[18px] text-[var(--text-muted)]">
                {textContent}
              </pre>
            </div>
          )}

          <div ref={logsEndRef} />
        </div>
      )}
    </div>
  );
}

function LogIcon({ level, status }: { level: string; status?: string }) {
  if (level === 'error' || status === 'error') {
    return <XCircle size={12} className="shrink-0" style={{ color: STATE.error.color }} />;
  }
  if (level === 'success' || status === 'success') {
    return <Check size={12} strokeWidth={3} className="shrink-0" style={{ color: STATE.success.color }} />;
  }
  if (level === 'tool' && status === 'running') {
    return <Loader2 size={12} className="shrink-0 animate-spin" style={{ color: STATE.running.color }} />;
  }
  return <div className="h-3 w-3 shrink-0" />;
}
