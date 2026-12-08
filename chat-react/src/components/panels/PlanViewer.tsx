import * as React from 'react';
import { FileText, Check, X, ChevronDown, Clock } from 'lucide-react';
import { useChat } from '../../context/ChatContext';
import { cn } from '../../utils/cn';
import { useT } from '../../i18n/react';

export function PlanViewer() {
  const { plans, sendPreviewAction } = useChat();
  const { t } = useT();
  const [expandedId, setExpandedId] = React.useState<string | null>(null);

  if (plans.length === 0) {
    return (
      <div className="flex flex-col items-center justify-center py-12 px-4 text-center">
        <FileText size={32} className="text-[var(--text-dim)] mb-3" />
        <p className="text-[14px] text-[var(--text-muted)]">{t('docs.plans.empty')}</p>
        <p className="text-[12px] text-[var(--text-dim)] mt-1">
          {t('docs.plans.emptyHint')}
        </p>
      </div>
    );
  }

  return (
    <div className="flex flex-col gap-2 p-4">
      <h3 className="text-[14px] font-medium text-[var(--text-primary)] mb-1">
        {t('docs.plans.heading', { n: plans.length })}
      </h3>
      {plans.map((plan) => {
        const isExpanded = expandedId === plan.id;
        const date = new Date(plan.createdAt);
        const timeStr = date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

        return (
          <div
            key={plan.id}
            className="bg-[var(--bg-surface)] rounded-[8px] border border-[var(--border)] overflow-hidden"
          >
            {/* Header */}
            <button
              onClick={() => setExpandedId(isExpanded ? null : plan.id)}
              className="w-full flex items-center justify-between px-3 py-2.5 text-start"
            >
              <div className="flex items-center gap-2 min-w-0">
                <FileText size={14} className="text-[var(--accent-primary)] shrink-0" />
                <span className="text-[13px] font-medium text-[var(--text-body)] truncate">
                  {plan.path || t('docs.plans.fallbackName', { id: plan.id.slice(0, 8) })}
                </span>
              </div>
              <div className="flex items-center gap-2 shrink-0">
                <span className="flex items-center gap-1 text-[11px] text-[var(--text-dim)]">
                  <Clock size={10} />
                  {timeStr}
                </span>
                <ChevronDown
                  size={14}
                  className={cn(
                    'text-[var(--text-muted)] transition-transform',
                    isExpanded && 'rotate-180',
                  )}
                />
              </div>
            </button>

            {/* Content */}
            {isExpanded && (
              <div className="border-t border-[var(--border)]">
                <div className="px-3 py-3 max-h-[300px] overflow-y-auto">
                  <pre className="text-[12px] text-[var(--text-body)] whitespace-pre-wrap font-mono leading-relaxed">
                    {plan.content || t('docs.plans.noPreview')}
                  </pre>
                </div>

                {/* Action buttons */}
                <div className="flex items-center gap-2 px-3 py-2 border-t border-[var(--border)] bg-[var(--bg-elevated)]">
                  <button
                    onClick={() => {
                      sendPreviewAction('plan_approval', { planId: plan.id, approved: true });
                    }}
                    className="flex items-center gap-1 px-3 py-1.5 text-[12px] font-medium text-white bg-emerald-600 hover:bg-emerald-500 rounded-md transition-colors"
                  >
                    <Check size={12} /> {t('docs.plans.approve')}
                  </button>
                  <button
                    onClick={() => {
                      sendPreviewAction('plan_approval', { planId: plan.id, approved: false });
                    }}
                    className="flex items-center gap-1 px-3 py-1.5 text-[12px] font-medium text-[var(--text-muted)] hover:text-[var(--text-primary)] border border-[var(--border)] rounded-md transition-colors"
                  >
                    <X size={12} /> {t('docs.plans.reject')}
                  </button>
                </div>
              </div>
            )}
          </div>
        );
      })}
    </div>
  );
}
