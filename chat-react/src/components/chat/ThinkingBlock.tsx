import * as React from 'react';
import { Brain, ChevronDown } from 'lucide-react';
import { cn } from '../../utils/cn';
import { useT } from '../../i18n/react';

interface ThinkingBlockProps {
  content: string;
  duration?: number;
  isStreaming?: boolean;
}

/**
 * Collapsible thinking/reasoning display with live elapsed timer,
 * smooth expand/collapse animation, and a blinking cursor while streaming.
 */
export function ThinkingBlock({ content, duration, isStreaming }: ThinkingBlockProps) {
  const { t } = useT();
  const [isOpen, setIsOpen] = React.useState(false);

  // ---------------------------------------------------------------------------
  // Live elapsed-time counter while streaming
  // ---------------------------------------------------------------------------
  const [elapsed, setElapsed] = React.useState(0);
  const startRef = React.useRef<number | null>(null);

  React.useEffect(() => {
    if (!isStreaming) {
      // Reset when streaming stops so we don't show stale values
      startRef.current = null;
      return;
    }

    if (startRef.current === null) {
      startRef.current = Date.now();
    }

    const tick = () => {
      if (startRef.current !== null) {
        setElapsed(Date.now() - startRef.current);
      }
    };

    const id = window.setInterval(tick, 100);
    return () => window.clearInterval(id);
  }, [isStreaming]);

  // Format time string: only show if >= 1 second (sub-second durations are noise)
  const timeStr = React.useMemo(() => {
    if (isStreaming && elapsed >= 1000) {
      return `${(elapsed / 1000).toFixed(1)}s`;
    }
    if (!isStreaming && duration && duration >= 1000) {
      return `${(duration / 1000).toFixed(1)}s`;
    }
    return null;
  }, [isStreaming, elapsed, duration]);

  return (
    <div className="mb-3">
      <button
        onClick={() => setIsOpen(!isOpen)}
        className="flex items-center gap-2 text-[13px] text-[var(--text-dim)] hover:text-[var(--text-muted)] transition-colors"
      >
        <Brain
          size={14}
          className={isStreaming ? 'animate-pulse text-[var(--text-muted)]' : ''}
        />
        <span className="font-medium">
          {t('chat.thinking.label')}
        </span>
        {timeStr && (
          <span className="text-[var(--text-dim)] opacity-70 tabular-nums">{timeStr}</span>
        )}
        <ChevronDown
          size={14}
          className={cn('transition-transform duration-200', isOpen && 'rotate-180')}
        />
      </button>

      {/* Smooth expand / collapse via max-height + opacity transition */}
      <div
        className={cn(
          'overflow-hidden transition-all duration-300 ease-in-out',
          isOpen ? 'max-h-[350px] opacity-100 mt-2' : 'max-h-0 opacity-0 mt-0',
        )}
      >
        <div className="ps-[22px] border-s-2 border-[var(--border)]">
          <pre className="text-[13px] text-[var(--text-dim)] whitespace-pre-wrap font-[var(--font-content)] leading-relaxed max-h-[300px] overflow-y-auto">
            {content}
            {isStreaming && (
              <span className="inline-block w-[2px] h-[14px] ms-0.5 bg-[var(--text-muted)] align-middle animate-blink" />
            )}
          </pre>
        </div>
      </div>
    </div>
  );
}
