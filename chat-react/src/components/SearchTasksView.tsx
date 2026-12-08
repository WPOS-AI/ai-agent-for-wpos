import * as React from 'react';
import { useLayout } from '../context/LayoutContext';
import { useChat } from '../context/ChatContext';
import type { Conversation } from '../types';
import { useT } from '../i18n/react';


/* Figma (2134:2265): search-md icon 19x19, stroke #808080, weight 1.4 */
function SearchIcon() {
  return (
    <svg width="19" height="19" viewBox="0 0 19 19" fill="none">
      <path
        d="M16.625 16.625L13.4389 13.4389M15.4167 8.70833C15.4167 12.4133 12.4133 15.4167 8.70833 15.4167C5.00335 15.4167 2 12.4133 2 8.70833C2 5.00335 5.00335 2 8.70833 2C12.4133 2 15.4167 5.00335 15.4167 8.70833Z"
        stroke="#808080"
        strokeWidth="1.4"
        strokeLinecap="round"
        strokeLinejoin="round"
      />
    </svg>
  );
}

/**
 * Search Tasks — center-area view (replaces chat content when search is open).
 * Figma node 2134:2119.
 *
 * Heading: "Search tasks" — Hedvig Letters Serif Regular 36px var(--text-primary)
 * Search bar: 600x49, bg var(--bg-panel), rounded 10px
 * Results: title Inter Tight Medium 15px var(--text-body), date Inter Tight Regular 15px #808080
 */
export function SearchTasksView() {
  const { t } = useT();
  const { setSearchOpen, openConversationTab } = useLayout();
  const { conversations } = useChat();
  const [query, setQuery] = React.useState('');
  const inputRef = React.useRef<HTMLInputElement>(null);
  const resultsRef = React.useRef<HTMLDivElement>(null);
  const [scrolled, setScrolled] = React.useState(false);

  const handleResultsScroll = React.useCallback(() => {
    const el = resultsRef.current;
    if (el) setScrolled(el.scrollTop > 0);
  }, []);

  // Auto-focus search input
  React.useEffect(() => {
    inputRef.current?.focus();
  }, []);

  // Filter conversations by query
  const filtered = React.useMemo(() => {
    if (!query.trim()) return conversations;
    const q = query.toLowerCase();
    return conversations.filter((c) => c.title.toLowerCase().includes(q));
  }, [query, conversations]);

  // Format date for display — "Today", "Yesterday", or "12 Feb"
  const formatDate = (ts: number | string): string => {
    // Handle string dates, unix seconds, and milliseconds
    let d: Date;
    if (typeof ts === 'string') {
      d = new Date(ts);
    } else if (ts < 1e12) {
      // Unix seconds
      d = new Date(ts * 1000);
    } else {
      d = new Date(ts);
    }
    if (isNaN(d.getTime())) return '';
    const now = new Date();
    const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
    const date = new Date(d.getFullYear(), d.getMonth(), d.getDate());
    const diff = today.getTime() - date.getTime();
    const days = Math.floor(diff / (1000 * 60 * 60 * 24));
    if (days === 0) return t('shell.search.today');
    if (days === 1) return t('shell.search.yesterday');
    const months = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];
    return t('shell.search.dayMonth', { day: d.getDate(), month: t(`shell.search.month.${months[d.getMonth()]}`) });
  };

  const handleSelect = (convo: Conversation) => {
    // Only open the tab — App.tsx sync effect handles selectConversation (Issue #2).
    openConversationTab(convo.id, convo.title || t('shell.search.chatFallback'));
    setSearchOpen(false);
  };

  // Close on Escape
  React.useEffect(() => {
    const handler = (e: KeyboardEvent) => {
      if (e.key === 'Escape') setSearchOpen(false);
    };
    window.addEventListener('keydown', handler);
    return () => window.removeEventListener('keydown', handler);
  }, [setSearchOpen]);

  return (
    <div className="h-full flex flex-col items-center pt-[100px] px-5">
      {/* Heading — Figma: Hedvig Letters Serif Regular 36px var(--text-primary) */}
      <h1
        className="leading-[normal] font-normal"
        style={{ fontFamily: 'var(--font-serif)', color: 'var(--text-primary)', fontSize: 36 }}
      >
        {t('shell.search.title')}
      </h1>

      {/* Search bar — Figma: 700x55, bg var(--bg-panel), rounded 14px */}
      <div
        className="flex items-center mt-[44px]"
        style={{
          width: 700,
          maxWidth: '100%',
          height: 55,
          minHeight: 55,
          background: 'var(--bg-panel)',
          borderRadius: 14,
          paddingInlineStart: 15,
          paddingInlineEnd: 15,
          gap: 8,
        }}
      >
        <span className="shrink-0 flex items-center justify-center" style={{ width: 19, height: 19 }}>
          <SearchIcon />
        </span>
        <input
          ref={inputRef}
          type="text"
          value={query}
          onChange={(e) => setQuery(e.target.value)}
          placeholder={t('shell.search.placeholder')}
          className="flex-1 bg-transparent outline-none text-[16px] font-normal placeholder:text-[#808080]"
          style={{
            fontFamily: '"Inter Tight", var(--font-content)',
            color: 'var(--text-primary)',
            border: 'none',
            padding: 0,
            margin: 0,
            lineHeight: 'normal',
          }}
        />
      </div>

      {/* Results — Figma: 700px wide, start 40px below search bar */}
      <div className="relative mt-[40px]" style={{ width: 700, maxWidth: '100%', maxHeight: 'calc(100vh - 340px)' }}>
        {/* Top fade — only visible when scrolled down */}
        <div className="absolute top-0 start-0 end-0 h-[24px] z-10 pointer-events-none transition-opacity duration-200" style={{ background: 'linear-gradient(to bottom, var(--bg-base), transparent)', opacity: scrolled ? 1 : 0 }} />
      <div
        ref={resultsRef}
        onScroll={handleResultsScroll}
        className="flex flex-col overflow-y-auto scrollbar-none h-full"
        style={{ maxHeight: 'calc(100vh - 340px)' }}
      >
        {filtered.map((convo) => (
          <div
            key={convo.id}
            onClick={() => handleSelect(convo)}
            className="flex items-center justify-between cursor-pointer rounded-[10px] transition-colors shrink-0 hover:bg-[var(--bg-panel)]"
            style={{ minHeight: 42, height: 42, paddingInlineStart: 12, paddingInlineEnd: 12, marginBottom: 6 }}
          >
            <span
              className="truncate text-[15px] font-medium leading-[18px]"
              style={{
                fontFamily: '"Inter Tight", var(--font-content)',
                color: 'var(--text-body)',
                maxWidth: '70%',
              }}
            >
              {convo.title}
            </span>
            <span
              className="shrink-0 text-[15px] font-normal leading-[18px]"
              style={{
                fontFamily: '"Inter Tight", var(--font-content)',
                color: '#808080',
              }}
            >
              {formatDate((convo as any).updated_at || (convo as any).created_at || convo.updatedAt || convo.createdAt)}
            </span>
          </div>
        ))}
        {filtered.length === 0 && query.trim() && (
          <p
            className="text-[15px] text-center mt-4"
            style={{ fontFamily: '"Inter Tight", var(--font-content)', color: '#808080' }}
          >
            {t('shell.search.noResults')}
          </p>
        )}
      </div>
      </div>
    </div>
  );
}
