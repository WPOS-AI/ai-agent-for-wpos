import * as React from 'react';
import { Eye, ExternalLink } from 'lucide-react';
import { useChat } from '../../context/ChatContext';
import { useLayout } from '../../context/LayoutContext';
import { useT } from '../../i18n/react';

interface WidgetPreviewInlineProps {
  widgetId: number;
  widgetName?: string;
}

export function WidgetPreviewInline({ widgetId, widgetName }: WidgetPreviewInlineProps) {
  const { t } = useT();
  const { widgetPreview } = useChat();
  const { setActiveRightPanel, setRightPanelOpen } = useLayout();

  const config = window.wposConfig ?? window.wpchatNext;
  const siteUrl = config?.siteUrl || '';
  const previewUrl = `${siteUrl}/wp-admin/admin-ajax.php?action=ewb_chat_widget_preview&widget_id=${widgetId}&compact=1`;

  const handleOpenPreview = () => {
    setActiveRightPanel('widget-preview');
    setRightPanelOpen(true);
  };

  const isActive = widgetPreview?.widgetId === widgetId;

  return (
    <div className="mt-2 rounded-lg border border-[var(--border)] overflow-hidden bg-[var(--bg-surface)] max-w-[280px]">
      {/* Compact iframe preview */}
      <div className="relative bg-white" style={{ height: '140px' }}>
        <iframe
          src={previewUrl}
          title={t('chat.widgetPreview.iframeTitle', { name: widgetName || t('chat.widgetPreview.widget') })}
          className="w-full h-full border-0"
          sandbox="allow-same-origin allow-scripts"
          style={{ pointerEvents: 'none' }}
        />
        {/* Overlay to prevent interaction */}
        <div className="absolute inset-0" />
      </div>

      {/* Footer */}
      <div className="flex items-center justify-between px-3 py-2 border-t border-[var(--border)]">
        <span className="text-[11px] text-[var(--text-muted)] truncate font-mono me-2">
          {widgetName || t('chat.widgetPreview.widgetNumber', { id: widgetId })}
        </span>
        <button
          onClick={handleOpenPreview}
          className="flex items-center gap-1 text-[11px] text-[var(--widget-link)] hover:text-[var(--widget-link-hover)] transition-colors shrink-0"
        >
          <Eye size={12} />
          {isActive ? t('chat.widgetPreview.viewing') : t('chat.widgetPreview.preview')}
        </button>
      </div>
    </div>
  );
}
