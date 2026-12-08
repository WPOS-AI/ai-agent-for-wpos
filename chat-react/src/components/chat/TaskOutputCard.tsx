import * as React from 'react';
import { FileText, ArrowUpRight } from 'lucide-react';
import type { ToolUse } from '../../types';
import { useT } from '../../i18n/react';

/*
 * What a turn produced, shown at the end of the reply.
 *
 * The agent used to close a page build with inline prose links ("Edit in
 * Elementor · Screenshot") that were easy to miss and named nothing. This card
 * lists each page or post the turn created or changed — its title, its type
 * and an Open button — read from the tool results themselves, so it does not
 * depend on how the agent chose to word its summary.
 */

/* Tools that write a page or post and answer with its public url. Same list
   the preview panel follows (ChatContext's PAGE_PREVIEW_TRIGGERS), minus the
   element-level edits, which answer with no url of their own. */
const OUTPUT_TOOLS = new Set([
  'create_page', 'update_page', 'duplicate_page', 'convert_to_elementor',
  'wp_create_page', 'wp_update_page', 'wp_duplicate_page', 'wp_convert_page_to_elementor',
  'wp_create_post', 'wp_update_post', 'wp_duplicate_post',
  'elementor_publish_document',
]);
const ELEMENTOR_TOOL = /elementor|(^|_)(add|remove)_element$|clear_page_elements$/;

const suffix = (name: string) => name.split('__').pop() || name;
const str = (v: unknown) => (typeof v === 'string' ? v.trim() : '');
const num = (v: unknown) => (typeof v === 'number' || (typeof v === 'string' && /^\d+$/.test(v)) ? String(v) : '');

function parse(result?: string): Record<string, unknown> | null {
  if (!result || result.length > 200000) return null;
  try {
    const data = JSON.parse(result);
    return data && typeof data === 'object' ? data : null;
  } catch {
    return null;
  }
}

export type TaskOutput = {
  key: string;
  postId: string;
  title: string;
  url: string;
  kind: 'Page' | 'Post';
  elementor: boolean;
};

/** Pages and posts the turn wrote, oldest first, one per post id (or url). A
 *  later call on the same post updates its title and url; a failed or still
 *  running call contributes nothing. */
export function taskOutputs(tools: ToolUse[]): TaskOutput[] {
  const byKey = new Map<string, TaskOutput>();
  const elementorIds = new Set<string>();

  for (const t of tools) {
    if (t.status !== 'success' || t.isError) continue;
    const name = suffix(t.name);
    const input = t.input || {};
    const data = parse(t.result);
    const inputId = num(input.page_id) || num(input.post_id) || num(input.id) || num(input.document_id);

    if (ELEMENTOR_TOOL.test(name) && inputId) elementorIds.add(inputId);
    if (!OUTPUT_TOOLS.has(name) || !data) continue;

    const url = str(data.url) || str(data.link) || str(data.permalink) || str(data.preview_url);
    if (!/^https?:\/\//.test(url)) continue;
    const postId = num(data.new_page_id) || num(data.new_post_id) || num(data.page_id)
      || num(data.post_id) || num(data.id) || inputId;
    const cleanUrl = url.replace(/[?&]_t=\d+/, '').replace(/#_wpc_t=\d+$/, '');
    const key = postId || cleanUrl;
    const postType = str(data.post_type) || str(data.type);
    const kind: TaskOutput['kind'] = postType === 'post' || (/_post$/.test(name) && postType !== 'page') ? 'Post' : 'Page';
    const editUrl = str(data.edit_url) || str(data.elementor_edit_url);
    if (ELEMENTOR_TOOL.test(name) || /action=elementor/.test(editUrl) || data.builder === 'elementor') {
      if (postId) elementorIds.add(postId);
    }

    const prev = byKey.get(key);
    byKey.set(key, {
      key,
      postId,
      title: str(data.title) || str(input.title) || prev?.title || '',
      url: cleanUrl,
      kind,
      elementor: prev?.elementor || false,
    });
  }

  return [...byKey.values()].map((o) => ({ ...o, elementor: o.elementor || (!!o.postId && elementorIds.has(o.postId)) }));
}

function elementorEditUrl(postId: string): string | null {
  const config = window.wposConfig ?? window.wpchatNext;
  if (!config?.adminUrl || !postId) return null;
  return `${config.adminUrl}post.php?post=${encodeURIComponent(postId)}&action=elementor`;
}

const hostPath = (url: string) => url.replace(/^https?:\/\//, '').replace(/\/$/, '');

/**
 * A mouse click on a link that opens a new tab leaves focus on it, and when the
 * person comes back to this tab the browser shows it as keyboard focus: a blue
 * ring around "Edit in Elementor" / "Open" that nobody asked for. Let go of
 * focus after a POINTER click only (`detail` is 0 for Enter/Space), so keyboard
 * users keep their place and their focus cue.
 */
export function releaseAfterPointerClick(e: React.MouseEvent<HTMLElement>): void {
  if (e.detail > 0) e.currentTarget.blur();
}

/** Up to this many pages stay a list; more become a grid. */
const GRID_AFTER = 3;

export function TaskOutputCard({ tools }: { tools: ToolUse[] }) {
  const { t } = useT();
  const outputs = React.useMemo(() => taskOutputs(tools), [tools]);
  if (!outputs.length) return null;
  // More than three pages: a grid, three to a row, so a big build does not run down the screen.
  const grid = outputs.length > GRID_AFTER;

  return (
    <section aria-label={t('chat.taskOutput.presentedOutput')} data-layout={grid ? 'grid' : 'list'}
      className={grid ? 'mt-3 grid grid-cols-3 gap-2' : 'mt-3 flex flex-col gap-2'} style={{ fontFamily: 'var(--font-geist)' }}>
      {outputs.map((o) => {
        const editUrl = o.elementor ? elementorEditUrl(o.postId) : null;
        return (
          <div key={o.key}
            className={grid
              ? 'flex min-w-0 flex-col gap-2.5 rounded-[12px] border border-[var(--border-composer)] p-3'
              : 'flex items-center gap-3 rounded-[12px] border border-[var(--border-composer)] px-3.5 py-3'}>
            <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-[8px] bg-[var(--surface-hover)] text-[var(--text-muted)]">
              <FileText size={15} />
            </span>
            <div className="min-w-0 flex-1">
              <div className="truncate text-[13.5px] font-medium leading-[1.4] text-[var(--text-body)]" title={o.title || o.url}>
                {o.title || hostPath(o.url)}
              </div>
              <div className="truncate text-[12px] leading-[1.5] text-[var(--text-dim)]">
                {o.kind === 'Post' ? t('chat.taskOutput.wordpressPost') : t('chat.taskOutput.wordpressPage')}
              </div>
            </div>
            <div className={grid ? 'flex flex-wrap items-center gap-1.5' : 'flex shrink-0 items-center gap-1.5'}>
              {editUrl && (
                <a href={editUrl} target="_blank" rel="noreferrer" data-styled onClick={releaseAfterPointerClick}
                  className="ewb-task-link transition-colors rounded-[8px] px-2.5 py-1.5 text-[12px] font-medium text-[var(--text-muted)]"
                  style={{ textDecoration: 'none' }}>
                  {t('chat.taskOutput.editInElementor')}
                </a>
              )}
              <a href={o.url} target="_blank" rel="noreferrer" data-styled onClick={releaseAfterPointerClick}
                aria-label={t('chat.taskOutput.openInNewTab', { title: o.title || t('chat.taskOutput.page') })}
                className="ewb-task-link pb-chat-review transition-colors inline-flex items-center gap-1 rounded-[8px] px-3 py-1.5 text-[12px] font-medium"
                style={{ color: 'var(--text-body)', textDecoration: 'none' }}>
                {t('chat.taskOutput.open')} <ArrowUpRight size={13} />
              </a>
            </div>
          </div>
        );
      })}
    </section>
  );
}
