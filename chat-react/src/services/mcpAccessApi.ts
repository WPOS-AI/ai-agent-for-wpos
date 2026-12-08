/**
 * Typed client for /wpcursor/v1/mcp-access/* — the AI Agents tab.
 *
 * Mint, list and revoke the bearer tokens an owner hands to their own agents
 * (Claude Code, Cursor, ...) so those agents can drive this site over MCP.
 */

import { wpRestFetch } from './api';

export type McpScope = 'read' | 'write' | 'admin';

export interface McpTokenRow {
  id: string;
  name: string;
  scope: McpScope;
  prefix: string;
  created_at: number;
  created_by: number;
  last_used_at: number | null;
  last_used_ip: string | null;
  calls: number;
  revoked_at: number | null;
}

export interface McpClientSnippet {
  label: string;
  kind: 'shell' | 'json' | 'text';
  snippet: string;
}

export interface McpAccessSnapshot {
  enabled: boolean;
  /** Whether the WPOS account owner's account-wide agents may work here. */
  fleet_allowed: boolean;
  /** "Pause all agents" was pressed (as opposed to never switched on). */
  paused: boolean;
  licensed: boolean;
  endpoint: string;
  server: { name: string; version: string };
  tokens: McpTokenRow[];
  scopes: McpScope[];
  max_tokens: number;
  clients: Record<string, McpClientSnippet>;
}

export interface McpTokenCreated {
  token: string;
  row: McpTokenRow;
  endpoint: string;
  clients: Record<string, McpClientSnippet>;
  message: string;
}

export const mcpAccessApi = {
  get(): Promise<McpAccessSnapshot> {
    return wpRestFetch<McpAccessSnapshot>('/mcp-access');
  },

  setEnabled(enabled: boolean): Promise<McpAccessSnapshot> {
    return wpRestFetch<McpAccessSnapshot>('/mcp-access', {
      method: 'PATCH',
      body: JSON.stringify({ enabled }),
    });
  },

  setFleetAllowed(fleet_allowed: boolean): Promise<McpAccessSnapshot> {
    return wpRestFetch<McpAccessSnapshot>('/mcp-access', {
      method: 'PATCH',
      body: JSON.stringify({ fleet_allowed }),
    });
  },

  createToken(name: string, scope: McpScope): Promise<McpTokenCreated> {
    return wpRestFetch<McpTokenCreated>('/mcp-access/tokens', {
      method: 'POST',
      body: JSON.stringify({ name, scope }),
    });
  },

  revokeToken(id: string): Promise<McpAccessSnapshot> {
    return wpRestFetch<McpAccessSnapshot>(`/mcp-access/tokens/${encodeURIComponent(id)}`, {
      method: 'DELETE',
    });
  },

  revokeAll(): Promise<McpAccessSnapshot & { revoked: number }> {
    return wpRestFetch<McpAccessSnapshot & { revoked: number }>('/mcp-access/tokens', {
      method: 'DELETE',
    });
  },
};
