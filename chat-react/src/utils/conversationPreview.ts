import type { Message, ToolUse, WidgetPreviewState, WSMessage, ToolUseMessage, ToolResultMessage } from '../types';
import { resolveCompletionPage, splitToolName, type CompletionPage } from './visualEdits';
import { validateToolResult } from './mcpValidation';

export type ConversationPreviewTarget =
  | { kind: 'page'; page: CompletionPage }
  | { kind: 'widget'; widget: WidgetPreviewState };

const PAGE_WRITES = new Set([
  'create_page', 'update_page', 'duplicate_page', 'convert_to_elementor',
  'add_element', 'remove_element', 'clear_page_elements', 'gb_set_page_content',
  'gb_add_block', 'gb_remove_block', 'gb_add_widget_to_page', 'wp_create_post', 'wp_update_post',
]);
const WIDGET_CREATES = new Set(['create_widget', 'duplicate_widget', 'clone_widget', 'import_widget', 'import_bundle']);

/** Recover only this chat's successful deliverable, never a site-wide last page. */
export function conversationPreviewTarget(
  messages: readonly Message[], siteUrl: string,
): ConversationPreviewTarget | null {
  messages = messages.map((message) => ({
    ...message,
    tools: message.tools?.filter((tool) => tool.status === 'success' && !tool.isError
      && validateToolResult(tool.name, tool.result ?? '', tool.isError).ok),
  }));
  for (let i = messages.length - 1; i >= 0; i--) {
    const message = messages[i];
    if (message.role !== 'assistant') continue;
    for (const tool of [...(message.tools ?? [])].reverse()) {
      if (tool.status !== 'success' || tool.isError) continue;
      const { server, suffix } = splitToolName(tool.name);
      let data: Record<string, any> = {};
      try { data = JSON.parse(tool.result || '{}') ?? {}; } catch { /* Some writes return plain text. */ }
      if (server === 'wp-mcp' && PAGE_WRITES.has(suffix)) {
        const id = Number(data.page_id ?? data.id ?? data.new_page_id ?? data.post_id ?? data.new_post_id ?? tool.input?.page_id ?? tool.input?.post_id);
        const rawUrl = data.url ?? data.preview_url;
        const url = typeof rawUrl === 'string' && rawUrl.trim()
          ? rawUrl.replace(/[?&]_t=\d+/, '').replace(/#_wpc_t=\d+$/, '')
          : Number.isFinite(id) && id > 0 && siteUrl ? `${siteUrl.replace(/\/+$/, '')}/?page_id=${id}` : null;
        if (url && !/\/wp-json\/|[?&]rest_route=/i.test(url)) {
          return { kind: 'page', page: { url, pageId: id > 0 ? id : undefined, title: typeof data.title === 'string' ? data.title : undefined } };
        }
      }
      if (server === 'ewb-widgets' && WIDGET_CREATES.has(suffix)) {
        const id = Number(data.widget_id ?? data.id ?? data.widget?.id);
        if (Number.isFinite(id) && id > 0 && siteUrl) {
          return { kind: 'widget', widget: {
            widgetId: id, widgetName: data.name ?? data.widget?.name,
            previewUrl: `${siteUrl.replace(/\/+$/, '')}/wp-admin/admin-ajax.php?action=ewb_chat_widget_preview&widget_id=${id}`,
          } };
        }
      }
    }
    // Infer page-less edits using this message's user context only. Older
    // assistant tools must not jump ahead of newer widget results in this scan.
    const userContext = messages.slice(0, i).filter((entry) => entry.role === 'user').slice(-1);
    const page = resolveCompletionPage({
      messages: [...userContext, message], siteUrl, shown: null, parked: null, pages: [], previewVisible: false,
    });
    if (page) return { kind: 'page', page };
  }
  return null;
}

/** The same tool events are emitted by Claude and Codex; keep them off other chats' UI. */
export function recordPreviewEvent(messages: Message[], event: WSMessage): Message[] {
  if (event.type !== 'tool_use' && event.type !== 'tool_result') return messages;
  const use = event as ToolUseMessage;
  const result = event as ToolResultMessage;
  if (event.type === 'tool_result' && result.partial) return messages;
  const id = event.type === 'tool_use' ? use.tool?.id : result.toolId;
  if (!id) return messages;
  const existing = messages.flatMap((m) => m.tools ?? []).find((t) => t.id === id);
  const tool: ToolUse = event.type === 'tool_use' ? { ...use.tool }
    : { ...existing, id, name: existing?.name ?? result.tool_name ?? '', displayName: existing?.displayName ?? '',
      input: existing?.input ?? {}, status: result.isError ? 'error' : 'success', result: result.result, isError: result.isError };
  const without = messages.map((m) => ({ ...m, tools: m.tools?.filter((t) => t.id !== id) }));
  return [...without, { id: `preview:${id}`, role: 'assistant', content: '', timestamp: Date.now(), tools: [tool] }];
}
