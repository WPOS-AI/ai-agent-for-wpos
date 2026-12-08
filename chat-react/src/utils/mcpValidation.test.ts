/**
 * Pins the MCP-call validation + run-summary contract behind the terminal
 * "Task completed" banner (QA ticket, Ehsan: MCP-backed runs ended with no
 * confirmation, and a failed call was indistinguishable from a successful one).
 *
 * The two rules worth protecting here:
 *   1. A tool_result arriving is NOT success. An error envelope in a 200
 *      response ({"success":false}, {"error":"…"}, "Error: …") must validate
 *      as a failure even though `isError` is unset.
 *   2. A run produces exactly ONE outcome — completed / partial / failed —
 *      and the copy names what happened where the input allows it.
 */
import { describe, expect, it } from 'vitest';
import {
  isMcpTool,
  isMutatingTool,
  validateToolResult,
  summarizeMcpRun,
  type McpCallRecord,
} from '@/utils/mcpValidation';

const call = (over: Partial<McpCallRecord> = {}): McpCallRecord => ({
  id: 't1',
  name: 'mcp__wp-mcp__wp_update_page',
  outcome: 'ok',
  ...over,
});

describe('isMcpTool', () => {
  it('accepts mcp__ tools only — built-ins do not mint a terminal banner', () => {
    expect(isMcpTool('mcp__ewb-widgets__create_widget')).toBe(true);
    expect(isMcpTool('Read')).toBe(false);
    expect(isMcpTool('TodoWrite')).toBe(false);
    expect(isMcpTool(undefined)).toBe(false);
  });
});

describe('isMutatingTool', () => {
  it('classifies by verb, ignoring the server prefix and a wp_ prefix', () => {
    expect(isMutatingTool('mcp__wp-mcp__wp_create_page')).toBe(true);
    expect(isMutatingTool('mcp__ewb-widgets__update_widget_html')).toBe(true);
    expect(isMutatingTool('mcp__wp-mcp__wp_list_pages')).toBe(false);
    expect(isMutatingTool('mcp__wp-mcp__get_page')).toBe(false);
  });
});

describe('validateToolResult', () => {
  it('fails on the transport error flag', () => {
    const r = validateToolResult('mcp__wp-mcp__wp_update_page', 'Tool execution failed', true);
    expect(r.ok).toBe(false);
    expect(r.detail).toContain('Tool execution failed');
  });

  it('fails on a 200 response carrying success:false', () => {
    const r = validateToolResult(
      'mcp__wp-mcp__wp_update_page',
      JSON.stringify({ success: false, message: 'Page 42 is locked' }),
    );
    expect(r.ok).toBe(false);
    expect(r.detail).toBe('Page 42 is locked');
  });

  it('fails on a 200 response carrying an error field', () => {
    const r = validateToolResult(
      'mcp__ewb-widgets__create_widget',
      JSON.stringify({ error: 'insufficient permissions' }),
    );
    expect(r.ok).toBe(false);
    expect(r.detail).toBe('insufficient permissions');
  });

  it('fails on a plain "Error: …" string', () => {
    const r = validateToolResult('mcp__wp-mcp__wp_update_page', 'Error: post not found');
    expect(r.ok).toBe(false);
    expect(r.detail).toBe('Error: post not found');
  });

  it('passes a read that legitimately returns nothing', () => {
    expect(validateToolResult('mcp__wp-mcp__wp_list_pages', '').ok).toBe(true);
  });

  /* An empty body used to fail a mutating call, on the theory that nothing had
     confirmed the side effect. Servers answer a successful delete or toggle
     that way, and with one MCP call in the turn that guess is the difference
     between a green banner and a red one. */
  it('does not fail a mutating call just because the body is empty', () => {
    expect(validateToolResult('mcp__wp-mcp__wp_update_page', '   ').ok).toBe(true);
  });

  it('still fails an empty-bodied mutating call that sets the transport error flag', () => {
    expect(validateToolResult('mcp__wp-mcp__wp_update_page', '', true).ok).toBe(false);
  });

  it('passes a normal success envelope', () => {
    expect(validateToolResult(
      'mcp__wp-mcp__wp_update_page',
      JSON.stringify({ success: true, id: 42, error: null }),
    ).ok).toBe(true);
  });

  it('does not count "no such tool available" as failed work', () => {
    // The agent reached for a tool this deployment doesn't expose and then
    // used a different one — nothing on the site failed.
    const r = validateToolResult(
      'mcp__playwright__browser_navigate',
      '<tool_use_error>Error: No such tool available: mcp__playwright__browser_navigate</tool_use_error>',
      true,
    );
    expect(r.ok).toBe(true);
  });

  it('does not fail a payload that merely mentions an error further in', () => {
    const r = validateToolResult(
      'mcp__wp-mcp__wp_list_pages',
      'Pages:\n- Home\n- Error handling guide',
    );
    expect(r.ok).toBe(true);
  });
});

describe('summarizeMcpRun', () => {
  it('reports the plain green banner for a turn with no MCP work', () => {
    expect(summarizeMcpRun([])).toEqual({ status: 'completed', message: 'Task completed' });
  });

  it('reports one plain "Task completed" for a single successful call', () => {
    const out = summarizeMcpRun([call({ input: { title: 'Home' } })]);
    expect(out).toEqual({ status: 'completed', message: 'Task completed' });
  });

  it('collapses a multi-call task into ONE banner, never one per call', () => {
    const out = summarizeMcpRun([
      call({ id: 'a', name: 'mcp__wp-mcp__wp_create_page' }),
      call({ id: 'b', name: 'mcp__wp-mcp__wp_update_page' }),
      call({ id: 'c', name: 'mcp__ewb-widgets__update_widget' }),
    ]);
    expect(out).toEqual({ status: 'completed', message: 'Task completed' });
  });

  /* Atif, after the live run in kanban: a task that did 6 of 7 things HAS
     done the job. The one step that errored is already a red tool row in the
     transcript; an amber "partly completed" strip on top of it reads as a
     problem where there isn't one. */
  it('stays green when the task got its work done despite a failed step', () => {
    const out = summarizeMcpRun([
      call({ id: 'a', name: 'mcp__wp-mcp__wp_create_page' }),
      call({
        id: 'b',
        name: 'mcp__playwright__browser_navigate',
        outcome: 'failed',
        detail: 'No such tool available',
      }),
    ]);
    expect(out).toEqual({ status: 'completed', message: 'Task completed' });
  });

  it('never reports success when every call failed', () => {
    const out = summarizeMcpRun([
      call({ outcome: 'failed', detail: 'permission denied' }),
    ]);
    expect(out.status).toBe('failed');
    expect(out.message).toContain('permission denied');
  });

  it('summarises a wholly failed multi-call run in one line', () => {
    const out = summarizeMcpRun([
      call({ id: 'a', outcome: 'failed', detail: 'boom' }),
      call({ id: 'b', outcome: 'failed', detail: 'bang' }),
    ]);
    expect(out.status).toBe('failed');
    expect(out.message).toContain('All 2 steps failed');
  });
});

describe('a role restriction is not a failed call', () => {
  const DENIED = JSON.stringify({
    error: "PERMISSION DENIED BY WORDPRESS (not a system error): Sorry, I'm not able to view the user list. Your WordPress account (Editor) doesn't have permission for this.\nThe person's WordPress account lacks this permission.",
  }, null, 2);

  it('is not a failure, even though the transport flags it as an error, so no red "Failed" banner appears', () => {
    expect(validateToolResult('mcp__wp-mcp__list_users', DENIED, true)).toEqual({ ok: true });
  });

  it('a genuine error is still a failure, and a JSON error is described by its message, not by its first line "{"', () => {
    const real = JSON.stringify({ error: 'Could not reach the site (timeout)' }, null, 2);
    expect(validateToolResult('mcp__wp-mcp__list_users', real, true)).toEqual({ ok: false, detail: 'Could not reach the site (timeout)' });
    expect(validateToolResult('mcp__wp-mcp__list_users', 'Error: boom\nmore', true)).toEqual({ ok: false, detail: 'Error: boom' });
    expect(validateToolResult('mcp__wp-mcp__list_users', '{\n  "message": "bad things"\n}', true).detail).toBe('bad things');
    expect(validateToolResult('mcp__wp-mcp__list_users', '', true).detail).toBe('the tool returned an error');
  });
});
