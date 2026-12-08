import { describe, it, expect } from 'vitest';
import { connectorMatches, connectorSearchRank } from './connectorSearch';
import { CONNECTORS } from './SettingsPanel';

/**
 * ISS-1604: the Connectors search matched only the start of a name, so
 * "analytics", "stitch" and "pal" found nothing, and the Jotform details
 * still described the removed mcp.jotform.com OAuth connector.
 */
describe('connector search', () => {
  it('matches anywhere in the name, not just the start', () => {
    expect(connectorMatches('analytics', 'Google Analytics')).toBe(true);
    expect(connectorMatches('stitch', 'Google Stitch')).toBe(true);
    expect(connectorMatches('pal', 'PayPal')).toBe(true);
    expect(connectorMatches('figma', 'Google Drive')).toBe(false);
  });

  it('matches everything on an empty query', () => {
    expect(connectorMatches('', 'Anything')).toBe(true);
    expect(connectorMatches('', undefined)).toBe(true);
  });

  it('ranks exact, then name-prefix, then mid-name, then slug, then description hits', () => {
    const q = 'drive';
    const exact = connectorSearchRank(q, 'Drive');
    const prefix = connectorSearchRank(q, 'Drive Pro');
    const mid = connectorSearchRank(q, 'Google Drive');
    const slug = connectorSearchRank(q, 'GDocs', 'google_drive');
    const desc = connectorSearchRank(q, 'Box', 'box', 'Like Drive, but Box');
    expect([exact, prefix, mid, slug, desc]).toEqual([0, 1, 2, 3, 4]);
  });

  it('ranks every row equal on an empty query, so the list stays A→Z', () => {
    expect(connectorSearchRank('', 'Zapier')).toBe(0);
    expect(connectorSearchRank('', 'Airtable')).toBe(0);
  });
});

describe('Jotform connector details', () => {
  const jotform = CONNECTORS.find((c) => c.mcpId === 'jotform')!;

  it('describes the Composio API-key setup, not the removed OAuth connector', () => {
    const copy = [jotform.description, ...(jotform.features ?? []), ...(jotform.notes ?? [])].join(' ');
    expect(copy).toMatch(/API key/);
    expect(copy).not.toMatch(/mcp\.jotform\.com|oauth2\.jotform\.com/);
  });

  it('no longer hard-codes the old 11-tool list', () => {
    expect(jotform.tools ?? []).toHaveLength(0);
  });
});
