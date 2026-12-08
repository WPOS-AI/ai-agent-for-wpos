import * as React from 'react';
import { Globe, ExternalLink, Search } from 'lucide-react';
import { useChat } from '../../context/ChatContext';
import { useT } from '../../i18n/react';

export function ScrapedPagesPanel() {
  const { scrapedPages } = useChat();
  const { t } = useT();
  const [filter, setFilter] = React.useState('');

  const filtered = React.useMemo(() => {
    if (!filter) return scrapedPages;
    const q = filter.toLowerCase();
    return scrapedPages.filter(
      (p) => p.title.toLowerCase().includes(q) || p.url.toLowerCase().includes(q),
    );
  }, [scrapedPages, filter]);

  if (scrapedPages.length === 0) {
    return (
      <div className="flex flex-col items-center justify-center py-12 px-4 text-center">
        <Globe size={32} className="text-[var(--text-dim)] mb-3" />
        <p className="text-[14px] text-[var(--text-muted)]">{t('panels.scraped.empty')}</p>
        <p className="text-[12px] text-[var(--text-dim)] mt-1">
          {t('panels.scraped.emptyHint')}
        </p>
      </div>
    );
  }

  return (
    <div className="flex flex-col h-full">
      {/* Search */}
      <div className="px-4 pt-4 pb-2">
        <div className="flex items-center gap-2 bg-[var(--bg-surface)] rounded-md px-2.5 py-1.5 border border-[var(--border)]">
          <Search size={13} className="text-[var(--text-dim)] shrink-0" />
          <input
            type="text"
            value={filter}
            onChange={(e) => setFilter(e.target.value)}
            placeholder={t('panels.scraped.filterPlaceholder')}
            className="bg-transparent text-[12px] text-[var(--text-body)] placeholder-[var(--text-dim)] w-full outline-none"
          />
        </div>
      </div>

      {/* Pages list */}
      <div className="flex-1 overflow-y-auto px-4 pb-4">
        <div className="flex flex-col gap-1.5">
          {filtered.map((page, i) => {
            let hostname = '';
            try {
              hostname = new URL(page.url).hostname;
            } catch {}

            return (
              <a
                key={i}
                href={page.url}
                target="_blank"
                rel="noopener noreferrer"
                className="flex items-start gap-2.5 px-3 py-2.5 rounded-[6px] bg-[var(--bg-surface)] border border-[var(--border)] hover:border-[var(--text-dim)] transition-colors group"
              >
                <Globe size={14} className="text-[var(--text-dim)] shrink-0 mt-0.5" />
                <div className="min-w-0 flex-1">
                  <p className="text-[13px] font-medium text-[var(--text-body)] truncate group-hover:text-[var(--text-primary)] transition-colors">
                    {page.title || hostname || t('panels.scraped.untitled')}
                  </p>
                  <p className="text-[11px] text-[var(--text-dim)] truncate mt-0.5">
                    {hostname}
                  </p>
                </div>
                <ExternalLink size={12} className="text-[var(--text-dim)] shrink-0 mt-1 opacity-0 group-hover:opacity-100 transition-opacity" />
              </a>
            );
          })}
        </div>
      </div>
    </div>
  );
}
