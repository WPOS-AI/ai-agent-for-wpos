/* Connectors panel search — shared by the static and Composio rows.

   Substring match on the connector NAME (and slug where callers pass it):
   "analytics" finds Google Analytics, "stitch" finds Google Stitch, "pal"
   finds PayPal (ISS-1604 — prefix-only missed all of these). Descriptions
   stay excluded so "drive" doesn't pull in rows that merely mention it in
   marketing copy. Every list (connected static, connected Composio, catalog)
   sorts by connectorSearchRank first, so name-prefix hits stay on top of the
   wider substring matches. Empty query → match all. `q` is the trimmed,
   lower-cased query. */
export const connectorMatches = (q: string, text?: string) =>
  !q || (text || '').toLowerCase().includes(q);

/* Relevance rank for the active query — lower is more relevant. Name
   matches must beat slug/description-only matches: "drive" appears in
   dozens of marketing blurbs, so a pure A→Z sort buried the real
   "Google Drive" name-match below earlier-alphabet description hits and
   off the first page. With `q` empty every row ranks 0 → falls back to
   plain A→Z. */
export const connectorSearchRank = (q: string, name = '', slug = '', description = '') => {
  if (!q) return 0;
  const n = name.toLowerCase();
  const s = (slug || '').toLowerCase();
  const d = (description || '').toLowerCase();
  if (n === q) return 0;
  if (n.startsWith(q)) return 1;
  if (n.includes(q)) return 2;
  if (s.includes(q)) return 3;
  if (d.includes(q)) return 4;
  return 5;
};
