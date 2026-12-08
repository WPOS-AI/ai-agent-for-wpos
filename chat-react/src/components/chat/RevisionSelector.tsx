import * as React from 'react';
import { Check, History, RotateCcw, Clock } from 'lucide-react';
import { cn } from '../../utils/cn';
import { useT } from '../../i18n/react';
import { t as translate } from '../../i18n';
import type { WidgetRevision } from '../../types/messages';

interface RevisionSelectorProps {
  widgetName: string;
  widgetTitle: string;
  revisions: WidgetRevision[];
  onSelect: (revisionId: number) => void;
}

function formatRelativeTime(dateString: string): string {
  const date = new Date(dateString);
  const now = new Date();
  const diffMs = now.getTime() - date.getTime();
  const diffSeconds = Math.floor(diffMs / 1000);
  const diffMinutes = Math.floor(diffSeconds / 60);
  const diffHours = Math.floor(diffMinutes / 60);
  const diffDays = Math.floor(diffHours / 24);

  if (diffSeconds < 60) return translate('chat.revision.justNow');
  if (diffMinutes < 60) return translate('chat.revision.minutesAgo', { count: diffMinutes });
  if (diffHours < 24) return translate('chat.revision.hoursAgo', { count: diffHours });
  if (diffDays < 7) return translate('chat.revision.daysAgo', { count: diffDays });

  return date.toLocaleDateString(undefined, {
    month: 'short',
    day: 'numeric',
    year: date.getFullYear() !== now.getFullYear() ? 'numeric' : undefined,
  });
}

function formatAbsoluteTime(dateString: string): string {
  const date = new Date(dateString);
  return date.toLocaleString(undefined, {
    month: 'short',
    day: 'numeric',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
}

/**
 * Inline revision selector rendered inside assistant messages when Claude uses select_widget_revision.
 * Adapted to the dark theme (var-based).
 */
export function RevisionSelector({ widgetName, widgetTitle, revisions, onSelect }: RevisionSelectorProps) {
  const { t } = useT();
  const [selectedRevision, setSelectedRevision] = React.useState<number | null>(null);
  const [isSubmitted, setIsSubmitted] = React.useState(false);

  const handleRestore = () => {
    if (selectedRevision !== null) {
      setIsSubmitted(true);
      onSelect(selectedRevision);
    }
  };

  if (isSubmitted) {
    const selectedRev = revisions.find((r) => r.id === selectedRevision);
    return (
      <div className="my-3 p-4 bg-[var(--accent-green)]/10 border border-[var(--accent-green)]/30 rounded-[10px]">
        <div className="flex items-start gap-3">
          <div className="shrink-0 w-7 h-7 rounded-full bg-[var(--accent-green)]/20 flex items-center justify-center">
            <Check size={14} className="text-[var(--accent-green)]" />
          </div>
          <div className="flex-1 min-w-0">
            <p className="text-[14px] font-medium text-[var(--accent-green)]">{t('chat.revision.restoring')}</p>
            <p className="text-[13px] text-[var(--text-muted)] mt-0.5">
              {t('chat.revision.rollingBack', { title: widgetTitle, when: selectedRev ? formatRelativeTime(selectedRev.created_at) : t('chat.revision.selectedVersion') })}
            </p>
          </div>
        </div>
      </div>
    );
  }

  if (revisions.length === 0) {
    return (
      <div className="my-3 p-4 bg-[var(--accent-orange)]/10 border border-[var(--accent-orange)]/30 rounded-[10px]">
        <div className="flex items-start gap-3">
          <div className="shrink-0 w-7 h-7 rounded-full bg-[var(--accent-orange)]/20 flex items-center justify-center">
            <History size={14} className="text-[var(--accent-orange)]" />
          </div>
          <div className="flex-1 min-w-0">
            <p className="text-[14px] font-medium text-[var(--accent-orange)]">{t('chat.revision.noRevisions')}</p>
            <p className="text-[13px] text-[var(--text-muted)] mt-0.5">
              {t('chat.revision.noSavedRevisions', { title: widgetTitle })}
            </p>
          </div>
        </div>
      </div>
    );
  }

  return (
    <div className="my-3 p-5 bg-[var(--bg-elevated)] border border-[var(--border)] rounded-[10px]">
      {/* Header */}
      <div className="flex items-center gap-3 mb-3">
        <div className="shrink-0 w-7 h-7 rounded-full bg-[color:color-mix(in_srgb,var(--revision-accent)_20%,transparent)] flex items-center justify-center">
          <History size={14} className="text-[var(--revision-icon)]" />
        </div>
        <div>
          <h3 className="text-[15px] font-semibold text-[var(--text-primary)]">
            {t('chat.revision.selectTitle')}
          </h3>
          <p className="text-[12px] text-[var(--text-dim)] mt-0.5">
            {t('chat.revision.widgetLabel', { title: widgetTitle })} <span className="opacity-60">({widgetName})</span>
          </p>
        </div>
      </div>

      {/* Revisions */}
      <div className="space-y-2 mb-3 max-h-[300px] overflow-y-auto">
        {revisions.map((revision, index) => {
          const isSelected = selectedRevision === revision.id;
          return (
            <button
              key={revision.id}
              onClick={() => setSelectedRevision(revision.id)}
              title={formatAbsoluteTime(revision.created_at)}
              className={cn(
                'w-full text-start p-3 rounded-[8px] border-2 transition-all',
                isSelected
                  ? 'border-[var(--revision-accent)] bg-[color:color-mix(in_srgb,var(--revision-accent)_10%,transparent)]'
                  : 'border-[var(--border)] hover:border-[var(--text-dim)]',
              )}
            >
              <div className="flex items-start gap-3">
                <div
                  className={cn(
                    'shrink-0 w-[18px] h-[18px] mt-0.5 rounded-full border-2 flex items-center justify-center',
                    isSelected ? 'border-[var(--revision-accent)] bg-[var(--revision-accent)]' : 'border-[var(--text-dim)]',
                  )}
                >
                  {isSelected && <div className="w-2 h-2 bg-white rounded-full" />}
                </div>
                <div className="flex-1 min-w-0">
                  <div className="flex items-center gap-2">
                    <Clock size={12} className="text-[var(--text-dim)]" />
                    <span className="text-[14px] font-medium text-[var(--text-body)]">
                      {formatRelativeTime(revision.created_at)}
                    </span>
                    {index === 0 && (
                      <span className="px-1.5 py-0.5 text-[10px] font-medium bg-[var(--bg-surface)] text-[var(--text-dim)] rounded">
                        {t('chat.revision.latest')}
                      </span>
                    )}
                  </div>
                  <p className="text-[11px] text-[var(--text-dim)] mt-0.5">
                    {formatAbsoluteTime(revision.created_at)}
                  </p>
                  {revision.summary && (
                    <p className="text-[12px] text-[var(--text-muted)] mt-0.5 truncate">
                      {revision.summary}
                    </p>
                  )}
                </div>
              </div>
            </button>
          );
        })}
      </div>

      {/* Restore button */}
      <div className="flex justify-end">
        <button
          onClick={handleRestore}
          disabled={selectedRevision === null}
          className={cn(
            'flex items-center gap-1.5 px-4 py-1.5 text-[13px] font-medium rounded-[6px] transition-colors',
            selectedRevision !== null
              ? 'bg-[var(--revision-accent)] text-white hover:bg-[var(--revision-accent-hover)]'
              : 'bg-[var(--bg-surface)] text-[var(--text-dim)] cursor-not-allowed',
          )}
        >
          <RotateCcw size={13} />
          {t('chat.revision.restoreSelected')}
        </button>
      </div>
    </div>
  );
}
