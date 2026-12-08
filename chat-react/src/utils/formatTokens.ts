import { t as translate } from '../i18n';

/**
 * Compact token count for tight UI: whole k below a million, at most one
 * decimal above it (950, 168k, 1M, 1.2M). Never long decimals like 168.452k,
 * so the figure fits without truncation.
 */
export function formatTokensCompact(n: number): string {
  const v = Math.max(0, Math.round(n));
  if (v < 1000) return String(v);
  const k = Math.round(v / 1000);
  if (k < 1000) return `${k}k`;
  const m = (v / 1_000_000).toFixed(1);
  return `${m.endsWith('.0') ? m.slice(0, -2) : m}M`;
}

/** Exact hover text: "168,452 / 1,000,000 tokens (16.8%) · 1,240 credits used". */
export function formatContextTooltip(used: number, limit: number, credits: number | null): string {
  const pct = limit > 0 ? ((used / limit) * 100).toFixed(1).replace(/\.0$/, '') : '0';
  const tokens = translate('format.contextTokens', { used: used.toLocaleString('en-US'), limit: limit.toLocaleString('en-US'), pct });
  if (credits == null) return tokens;
  const c = Math.max(0, Math.round(credits));
  return `${tokens} · ${translate('format.creditsUsed', { count: c, n: c.toLocaleString('en-US') })}`;
}
