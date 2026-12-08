import * as React from 'react';
import { BookOpen, ArrowRight } from 'lucide-react';
import type { ToolUse } from '../../types';
import type { PlaybookData } from '../../types/playbook';
import { useLayout } from '../../context/LayoutContext';
import { playbookStore, usePlaybookStore } from '../../services/playbookStore';
import { cn } from '../../utils/cn';
import { useT } from '../../i18n/react';
import { t as translate } from '../../i18n';

/*
 * What a turn sent to the Playbook, shown in the reply.
 *
 * playbook_propose / playbook_note_session calls fold into the collapsed
 * "Worked for" row like every other tool, so a site read with 30 proposals
 * left the reply as a column of one-line status updates and no way to see
 * what was actually suggested. This card lists it, grouped by chapter, and
 * opens the Playbook, where nothing counts until the owner confirms it.
 */

const CHAPTER_NAMES: Record<string, string> = {
  brand: 'chat.playbook.chapter.brand', audience: 'chat.playbook.chapter.audience', decisions: 'chat.playbook.chapter.decisions', components: 'chat.playbook.chapter.components',
  sitemap: 'chat.playbook.chapter.sitemap', lessons: 'chat.playbook.chapter.lessons', preferences: 'chat.playbook.chapter.preferences',
};
const chapterName = (id: string) => (CHAPTER_NAMES[id] ? translate(CHAPTER_NAMES[id]) : '') || (id ? id.charAt(0).toUpperCase() + id.slice(1).replace(/[-_]/g, ' ') : translate('chat.playbook.chapter.other'));

// MCP tools arrive as mcp__workspace-tools__playbook_propose (or bare, in tests).
const isPropose = (t: ToolUse) => /(^|__)playbook_propose$/.test(t.name);
const isNote = (t: ToolUse) => /(^|__)playbook_note_session$/.test(t.name);
const str = (v: unknown) => (typeof v === 'string' ? v.trim() : '');

type Item = { id: string; chapter: string; text: string; kind: 'discover' | 'add' | 'challenge' };

/** What the turn sent, from the tool inputs. A call the tool refused (an
 *  error result) sent nothing, so it is left out; a running one is counted. */
export function playbookActivity(tools: ToolUse[]) {
  const items: Item[] = [];
  let note = '';
  for (const t of tools) {
    if (t.status === 'error' || t.isError) continue;
    const input = t.input || {};
    if (isPropose(t)) {
      const type = str(input.type) || 'add';
      if (type === 'challenge') {
        const text = str(input.question) || str(input.exception);
        if (text) items.push({ id: t.id, chapter: '', text, kind: 'challenge' });
      } else {
        const text = str(input.fact);
        if (text) items.push({ id: t.id, chapter: str(input.chapter), text, kind: type === 'discover' ? 'discover' : 'add' });
      }
    } else if (isNote(t)) {
      note = str(input.summary) || note;
    }
  }
  return { items, note };
}

function headline(items: Item[]) {
  const n = (k: Item['kind']) => items.filter(i => i.kind === k).length;
  const parts = [
    n('discover') && translate('chat.playbook.factsFound', { count: n('discover') }),
    n('add') && translate('chat.playbook.suggestions', { count: n('add') }),
    n('challenge') && translate('chat.playbook.rulesToReconsiderCount', { count: n('challenge') }),
  ].filter(Boolean) as string[];
  return parts.join(', ');
}

const COLLAPSED_LIMIT = 6;

const norm = (s: string) => s.replace(/\s+/g, ' ').trim().toLowerCase();

/** Still waiting for the owner? A discovery until it is confirmed or
 *  dismissed, a suggestion or challenge until it leaves the inbox. */
function isPending(item: Item, pb: PlaybookData): boolean {
  const t = norm(item.text);
  if (item.kind === 'discover') return pb.entries.some(e => e.provisional && e.status === 'active' && norm(e.text) === t);
  if (item.kind === 'challenge') return pb.inbox.some(x => x.type === 'challenge' && norm(x.text) === t);
  return pb.inbox.some(x => x.type !== 'challenge' && norm(x.fact || x.text) === t);
}

export function PlaybookActivityCard({ tools }: { tools: ToolUse[] }) {
  const { t: tr } = useT();
  const { setActiveRightPanel, setRightPanelOpen, setRightPanelCollapsed } = useLayout();
  const [showAll, setShowAll] = React.useState(false);
  const store = usePlaybookStore();
  const activity = React.useMemo(() => playbookActivity(tools), [tools]);
  // Only something for the owner to review earns a card; a journal note alone
  // is a log line, shown with the items when there are any.
  const sent = activity.items.length > 0;
  const running = tools.some(t => t.status === 'running' || t.status === 'pending');

  // Once the turn is done, fetch the Playbook: that takes the agent's drop box
  // in, redraws an open Playbook panel, and tells this card what is still
  // waiting.
  //
  // Only a copy fetched after the turn ended can judge it: the drop box is
  // taken in on that fetch. Starts at mount (an old conversation reopened),
  // moves when a live turn finishes. Set during render so the very first
  // settled render already compares against it.
  const settledAt = React.useRef(Date.now());
  const wasRunning = React.useRef(running);
  if (wasRunning.current && !running) settledAt.current = Date.now();
  wasRunning.current = running;
  React.useEffect(() => {
    if (!sent || running) return;
    // Every card of a reopened conversation asks at once; they share one request.
    if (playbookStore.get().updatedAt < settledAt.current) void playbookStore.refresh();
  }, [sent, running]);
  // Same as the composer's openRightPanel: choosing the view alone does nothing
  // visible while the right panel is closed or collapsed.
  const openPlaybook = () => {
    setActiveRightPanel('playbook');
    setRightPanelOpen(true);
    setRightPanelCollapsed(false);
  };
  if (!sent) return null;
  // While the agent works, list everything as it is sent. Once it is done, list
  // only what is still waiting, judged against a copy fetched after the turn
  // ended; nothing waiting (all confirmed, dismissed or accepted) hides the
  // card. Until that copy arrives, show nothing rather than items that may be
  // handled already; if the Playbook cannot be read at all, show everything.
  const fresh = store.data && store.updatedAt >= settledAt.current ? store.data : null;
  let items = activity.items;
  if (!running) {
    if (fresh) items = items.filter(i => isPending(i, fresh));
    else if (!store.error) return null;
    if (!items.length) return null;
  }
  const note = activity.note;

  // Group by chapter, keeping the order the agent went in; challenges last.
  const groups: { title: string; items: Item[] }[] = [];
  const challengeTitle = tr('chat.playbook.rulesToReconsider');
  for (const item of items) {
    const title = item.kind === 'challenge' ? challengeTitle : chapterName(item.chapter);
    const g = groups.find(x => x.title === title) || (groups.push({ title, items: [] }), groups[groups.length - 1]);
    g.items.push(item);
  }
  groups.sort((a, b) => Number(a.title === challengeTitle) - Number(b.title === challengeTitle));

  // Collapsed: the first few items across the groups, then "Show all".
  let budget = showAll ? Infinity : COLLAPSED_LIMIT;
  const shown = groups.map(g => {
    const take = g.items.slice(0, Math.max(0, budget));
    budget -= take.length;
    return { ...g, items: take };
  }).filter(g => g.items.length);
  const hidden = items.length - shown.reduce((s, g) => s + g.items.length, 0);

  return (
    <section aria-label={tr('chat.playbook.sentToPlaybook')}
      className="mt-3 rounded-[12px] border border-[var(--border-composer)] px-4 py-3.5"
      style={{ fontFamily: 'var(--font-geist)' }}>
      <div className="flex items-start gap-2.5">
        <span className="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-[7px] bg-[var(--surface-hover)] text-[var(--text-muted)]">
          <BookOpen size={13} />
        </span>
        <div className="min-w-0 flex-1">
          <div className="text-[13.5px] font-medium leading-[1.4] text-[var(--text-body)]">
            {headline(items)}
          </div>
          <div className="mt-0.5 text-[12px] leading-[1.5] text-[var(--text-dim)]">{tr('chat.playbook.nothingSaved')}</div>
        </div>
      </div>

      {shown.map(g => (
        <div key={g.title} className="mt-3">
          <div className="mb-1 text-[10.5px] font-medium uppercase tracking-[0.08em] text-[var(--text-placeholder)]">{g.title}</div>
          <ul className="flex flex-col gap-1">
            {g.items.map(i => (
              <li key={i.id} className="flex items-start gap-2 text-[13px] leading-[1.55] text-[var(--text-muted)]">
                <span className="mt-[8px] h-1 w-1 shrink-0 rounded-full bg-[var(--text-dim)]" />
                <span className="min-w-0 flex-1">{i.text}</span>
              </li>
            ))}
          </ul>
        </div>
      ))}

      {note && (
        <div className="mt-3 text-[12px] leading-[1.5] text-[var(--text-dim)]">{tr('chat.playbook.journal', { note })}</div>
      )}

      <div className="mt-3 flex flex-wrap items-center gap-2">
        <button type="button" data-styled onClick={openPlaybook}
          className={cn('pb-chat-review inline-flex items-center gap-1 rounded-[8px] px-3 py-1.5 text-[12px] font-medium')}
          style={{ color: 'var(--text-body)', border: 'none', cursor: 'pointer' }}>
          {tr('chat.playbook.review')} <ArrowRight size={12} />
        </button>
        {(hidden > 0 || (showAll && items.length > COLLAPSED_LIMIT)) && (
          <button type="button" data-styled onClick={() => setShowAll(v => !v)} aria-expanded={showAll}
            className="rounded-[8px] px-2 py-1.5 text-[12px]"
            style={{ color: 'var(--text-dim)', background: 'none', border: 'none', cursor: 'pointer' }}>
            {showAll ? tr('chat.playbook.showLess') : tr('chat.playbook.showAll', { n: items.length })}
          </button>
        )}
      </div>
    </section>
  );
}
