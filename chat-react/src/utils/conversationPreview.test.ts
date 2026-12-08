import { describe, expect, it } from 'vitest';
import type { Message, ToolUse, WSMessage } from '../types';
import { conversationPreviewTarget, recordPreviewEvent } from './conversationPreview';

const site = 'https://site.test';
const reply = (tool: Partial<ToolUse>): Message => ({
  id: 'reply', role: 'assistant', content: '', timestamp: 0,
  tools: [{ id: 'tool', name: 'mcp__wp-mcp__create_page', displayName: '', input: {}, status: 'success', ...tool }],
});

describe('conversation preview recovery', () => {
  it('uses only successful mutations, ignoring read-only reference pages and error envelopes', () => {
    const page = reply({ result: JSON.stringify({ page_id: 10, url: `${site}/landing/` }) });
    expect(conversationPreviewTarget([
      page,
      reply({ name: 'mcp__wp-mcp__get_page', result: JSON.stringify({ url: `${site}/reference/` }) }),
      reply({ input: { page_id: 99 }, result: '{"success":false,"error":"failed"}' }),
      reply({ input: { page_id: 100 }, status: 'error' }),
    ], site)).toEqual({ kind: 'page', page: { url: `${site}/landing/`, pageId: 10, title: undefined } });
  });

  it('recovers a split-server page write that returned only an ID', () => {
    expect(conversationPreviewTarget([reply({ name: 'mcp__wp-mcp-editor__gb_set_page_content', input: { page_id: 12 } })], site))
      .toMatchObject({ kind: 'page', page: { pageId: 12, url: `${site}/?page_id=12` } });
  });

  it('prefers a newly created widget over a page from an earlier turn', () => {
    const messages = [reply({ result: JSON.stringify({ url: `${site}/old/` }) }),
      reply({ name: 'mcp__ewb-widgets__create_widget', result: '{"widget_id":7,"name":"Hero"}' })];
    expect(conversationPreviewTarget(messages, site)).toMatchObject({ kind: 'widget', widget: { widgetId: 7, widgetName: 'Hero' } });
  });

  it('keeps the earlier deliverable when the latest reply is ordinary Q&A', () => {
    const messages = [reply({ result: JSON.stringify({ url: `${site}/landing/` }) }),
      { id: 'q', role: 'user' as const, content: 'Thanks', timestamp: 1 },
      { id: 'a', role: 'assistant' as const, content: 'You are welcome', timestamp: 2 }];
    expect(conversationPreviewTarget(messages, site)).toMatchObject({ kind: 'page', page: { url: `${site}/landing/` } });
  });

  it('keeps the newest widget when the final assistant reply follows an earlier page edit', () => {
    const messages = [
      reply({ name: 'mcp__wp-mcp__update_page', input: { page_id: 10, content: 'Updated' }, result: '{}' }),
      reply({ name: 'mcp__ewb-widgets__create_widget', result: '{"widget_id":7,"name":"Hero"}' }),
      { id: 'final', role: 'assistant' as const, content: 'Your Hero widget is ready.', timestamp: 2 },
    ];
    expect(conversationPreviewTarget(messages, site)).toMatchObject({ kind: 'widget', widget: { widgetId: 7 } });
  });

  it('retains the picked-page context for a page-less widget edit', () => {
    const messages = [
      { id: 'request', role: 'user' as const, content: `[Element Reference]\npage: ${site}/selected/\nselector: .hero`, timestamp: 0 },
      reply({ name: 'mcp__ewb-widgets__update_widget', input: { widget_id: 7 }, result: '{}' }),
    ];
    expect(conversationPreviewTarget(messages, site)).toMatchObject({ kind: 'page', page: { url: `${site}/selected/` } });
  });

  it('tracks tool results for a parked chat without mutating its original transcript', () => {
    const history: Message[] = [];
    const use = { type: 'tool_use', tool: { id: 'p', name: 'mcp__wp-mcp__update_page', input: { page_id: 9 }, displayName: '', status: 'running' } } as WSMessage;
    const started = recordPreviewEvent(history, use);
    expect(recordPreviewEvent(started, { type: 'tool_result', toolId: 'p', partial: true } as WSMessage)).toBe(started);
    const completed = recordPreviewEvent(started, { type: 'tool_result', toolId: 'p', result: '{}' } as WSMessage);
    expect(conversationPreviewTarget(completed, site)).toMatchObject({ kind: 'page', page: { pageId: 9 } });
    expect(history).toEqual([]);
    expect(started[0].tools?.[0].status).toBe('running');
  });
});
