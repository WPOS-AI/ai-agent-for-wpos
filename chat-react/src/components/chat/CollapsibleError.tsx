import * as React from 'react';
import { AlertTriangle, ChevronDown, RefreshCw } from 'lucide-react';
import { cn } from '../../utils/cn';
import { useT } from '../../i18n/react';

interface CollapsibleErrorProps {
  error: string;
  onRetry?: () => void;
}

/**
 * Amber error badge with collapsible detail and retry button.
 */
export function CollapsibleError({ error, onRetry }: CollapsibleErrorProps) {
  const { t } = useT();
  const [isExpanded, setIsExpanded] = React.useState(false);

  // Show first line as summary
  const lines = error.split('\n');
  const summary = lines[0].length > 80 ? lines[0].slice(0, 80) + '...' : lines[0];
  const hasDetail = error.length > summary.length;

  return (
    <div className="mb-3 bg-[var(--accent-orange)]/5 border border-[var(--accent-orange)]/20 rounded-[var(--radius-md)] overflow-hidden">
      <div className="flex items-center gap-2 px-3 py-2">
        <AlertTriangle size={14} className="text-[var(--accent-orange)] shrink-0" />
        <span className="flex-1 text-[13px] text-[var(--accent-orange)] font-medium truncate">
          {summary}
        </span>
        <div className="flex items-center gap-1 shrink-0">
          {onRetry && (
            <button
              onClick={onRetry}
              className="p-1 text-[var(--accent-orange)] hover:text-[var(--accent-orange)]/80 transition-colors"
              aria-label={t('common.retry')}
            >
              <RefreshCw size={14} />
            </button>
          )}
          {hasDetail && (
            <button
              onClick={() => setIsExpanded(!isExpanded)}
              className="p-1 text-[var(--accent-orange)] hover:text-[var(--accent-orange)]/80 transition-colors"
            >
              <ChevronDown
                size={14}
                className={cn('transition-transform', isExpanded && 'rotate-180')}
              />
            </button>
          )}
        </div>
      </div>

      {isExpanded && (
        <div className="px-3 pb-2 border-t border-[var(--accent-orange)]/10">
          <pre className="text-[12px] text-[var(--accent-orange)]/70 whitespace-pre-wrap mt-2 max-h-[200px] overflow-y-auto">
            {error}
          </pre>
        </div>
      )}
    </div>
  );
}
