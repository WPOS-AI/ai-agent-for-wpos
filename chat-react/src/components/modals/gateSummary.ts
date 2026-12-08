/**
 * Plain-English summary of a human-approval-gated tool call.
 *
 * Derived ONLY from the tool name and the real arguments / code. The assistant's
 * own "reason" text is never consulted: it is unverified and must not be able to
 * change what the approval dialog claims the call does.
 */
import type { GatePrompt } from '../../types/messages';

export interface GateSummary {
  /**
   * The top line of the dialog. Always the backend headline (computed from the
   * real arguments) or, for a code tool with no headline, "Runs PHP code on your
   * site". Never derived from the code text.
   */
  text: string;
  /** What kind of call this is, for styling and tests. */
  kind: 'php' | 'generic';
  /**
   * Secondary, clearly labelled hint: what a heuristic scan of the code appears
   * to do ("Detected in the code: ..."). Assistant-written code can mislead the
   * scan, so this never replaces the top line. Null when nothing was detected.
   */
  detected: string | null;
  /** Plugin slug(s) the scan saw in the code (for the hint only). */
  plugins: string[];
}

/**
 * Lines of the gate that carry the assistant's free text (never trusted).
 * Classified by LABEL only: a value that merely ends in "(assistant-provided)"
 * on some other line (a real action arg, or one the model suffixed on purpose)
 * stays visible as a normal row.
 */
const REASON_LABEL_RE = /^(reason|why|justification|rationale)$/i;
/** The backend's code-exec gate labels the (clipped) PHP exactly `Code`; `Snippet` is only the assistant-written name. */
const CODE_LABEL_RE = /^code$/i;

export function isReasonLine(l: { label: string; value: string }): boolean {
  return REASON_LABEL_RE.test(l.label.trim());
}

export function isCodeLine(l: { label: string; value: string }): boolean {
  return CODE_LABEL_RE.test(l.label.trim());
}

const PLUGIN_INSTALL_RE = /\b(plugins_api|Plugin_Upgrader|Plugin_Installer_Skin|install_plugin_install_status|unzip_file)\b/;
const PLUGIN_ACTIVATE_RE = /\b(activate_plugins?|activate_plugin)\s*\(/;
const PLUGIN_REMOVE_RE = /\b(delete_plugins|deactivate_plugins)\s*\(/;

/**
 * Read a snippet out of the real tool input. Only meaningful for code tools:
 * `content` and other generic fields are NOT code (a post body is not "Code to run").
 */
export function codeFromInput(input: Record<string, unknown> | undefined): string {
  if (!input) return '';
  // Same keys, same order as the backend's codeOf(): code, new, replace.
  return ['code', 'new', 'replace']
    .map((k) => input[k])
    .filter((v): v is string => typeof v === 'string' && v.trim() !== '')
    .join('\n/* ---- replacement ---- */\n');
}

// Mirrors the backend's approvalGate clipCode (src/services/approvalGate/index.js):
// bidi/format/invisible characters become visible <U+XXXX>, control characters are dropped.
const INVISIBLE_FMT = /[\p{Cf}\p{Zl}\p{Zp}\u034f\u115f\u1160\u17b4\u17b5\u180b-\u180f\u3164\uffa0]/gu;
const CONTROL_CHARS = /[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f-\u009f]/g;
const visibleHex = (ch: string) => `<U+${ch.codePointAt(0)!.toString(16).toUpperCase().padStart(4, '0')}>`;

/** Code as shown and copied: nothing can render differently from what runs (Trojan Source). */
export function neutraliseCode(code: string): string {
  return code.replace(/\r/g, '').replace(INVISIBLE_FMT, visibleHex).replace(CONTROL_CHARS, '');
}

/** How many characters neutraliseCode shows as <U+XXXX> or drops (not counting CR), for the dialog's note. */
export function neutralisedCount(code: string): number {
  const noCr = code.replace(/\r/g, '');
  return (noCr.match(INVISIBLE_FMT) ?? []).length + (noCr.match(CONTROL_CHARS) ?? []).length;
}

/** Hosts that serve plugins/themes the WordPress.org directory vets. */
const WP_ORG_HOST_RE = /(^|\.)wordpress\.org$/i;

/**
 * Hosts of absolute and protocol-relative URLs in the code that are not wordpress.org
 * (a download from there is not vetted). Parsed with URL(), so userinfo
 * (`https://downloads.wordpress.org:x@evil.com/p.zip` is evil.com), ports and
 * `//evil.com/x.zip` are read as the browser would. An unparseable candidate is flagged.
 */
export function externalHosts(code: string): string[] {
  const hosts = new Set<string>();
  // The candidate runs to whitespace or a quote, so `\`, `<`, `>` and invisible characters
  // (which PHP parse_url / browsers treat differently from this regex) cannot end it early.
  for (const m of code.matchAll(/(?:\bhttps?:)?(?<![:\w/])\/\/[^\s'"]+|\bhttps?:\/\/[^\s'"]+/gi)) {
    // Punctuation may sit before the `@` (`https://a.org)@evil.com/x`), so it is kept in the
    // match and only trailing sentence/call punctuation is dropped.
    const raw = m[0].replace(/[).,;:!?\]}]+$/, '');
    const body = raw.replace(/^(?:https?:)?\/\//i, '');
    const authority = body.split(/[/?#]/, 1)[0];
    let host: string;
    if (authority.includes('@')) {
      // Anything before an `@` in the authority is userinfo to PHP parse_url, whatever precedes it
      // (`\`, `<`, bidi, zero-width): the host is what follows the last `@`.
      host = authority.slice(authority.lastIndexOf('@') + 1).split(/[\\<>:\s]/, 1)[0].toLowerCase();
      if (!host) host = authority.slice(0, 60).toLowerCase();
    } else {
      const abs = (raw.startsWith('//') ? `https:${raw}` : raw).split(/[<>\\]/, 1)[0];
      try {
        host = new URL(abs).hostname.toLowerCase();
      } catch {
        host = raw.slice(0, 60).toLowerCase();
      }
    }
    // A bare `//word` (a comment) is not a host; protocol-relative needs a dotted host.
    if (raw.startsWith('//') && !host.includes('.')) continue;
    if (!WP_ORG_HOST_RE.test(host)) hosts.add(host);
  }
  return [...hosts];
}

export function detectPlugins(code: string): { install: boolean; activate: boolean; remove: boolean; slugs: string[] } {
  const slugs = new Set<string>();
  const add = (s?: string) => {
    if (!s) return;
    const slug = s.split('/')[0].replace(/\.php$/i, '').trim();
    if (/^[a-z0-9][a-z0-9._-]*$/i.test(slug)) slugs.add(slug);
  };
  for (const m of code.matchAll(/['"]slug['"]\s*=>\s*['"]([^'"]+)['"]/g)) add(m[1]);
  for (const m of code.matchAll(/activate_plugins?\s*\(\s*['"]([^'"]+)['"]/g)) add(m[1]);
  for (const m of code.matchAll(/\$file\s*=\s*['"]([^'"]+\.php)['"]/g)) add(m[1]);
  for (const m of code.matchAll(/downloads\.wordpress\.org\/plugin\/([a-z0-9._-]+?)(?:\.\d[^/'"]*)?\.zip/gi)) add(m[1]);
  return {
    install: PLUGIN_INSTALL_RE.test(code),
    activate: PLUGIN_ACTIVATE_RE.test(code),
    remove: PLUGIN_REMOVE_RE.test(code),
    slugs: [...slugs],
  };
}

function humanTool(tool: string): string {
  return tool.replace(/^mcp__(gate__)?/, '').replace(/__/g, ' · ').replace(/_/g, ' ');
}

/** A code-exec gate (the backend's own classification), never a client-side tool-name list. */
export function isCodeGate(gate: GatePrompt | undefined): boolean {
  return gate?.category === 'code-exec';
}

/**
 * Gates whose Code line / code input may be shown as code to run: the backend's own
 * code-exec category, or an older backend that sends no category at all. Any other
 * category keeps `Code` as a normal fact (woo.coupon.discount sends the coupon code
 * in a line labelled `Code`).
 */
export function isCodeSurface(gate: GatePrompt | undefined): boolean {
  return isCodeGate(gate) || !gate?.category;
}

/** The gate's own `Code` line, only for gates where that line is code. */
export function gateCodeLine(gate: GatePrompt | undefined): { label: string; value: string } | undefined {
  return isCodeSurface(gate) ? gate?.lines.find(isCodeLine) : undefined;
}

/**
 * The code to show. For a code-exec gate: the real input (code/new/replace, as the
 * backend reads them) wins over the clipped echo; else the gate line labelled exactly
 * `Code` (code-exec gates, or gates with no category). Never `content`, never `Snippet`,
 * never the `Code` line of a money/other gate.
 */
export function gateCodeRaw(
  input: Record<string, unknown> | undefined,
  gate: GatePrompt | undefined,
): string {
  const codeLine = gateCodeLine(gate)?.value ?? '';
  return (isCodeGate(gate) ? codeFromInput(input) : '') || codeLine;
}

/** The code as displayed and copied (neutralised). Detection must scan gateCodeRaw instead. */
export function gateCode(
  input: Record<string, unknown> | undefined,
  gate: GatePrompt | undefined,
): string {
  return neutraliseCode(gateCodeRaw(input, gate));
}

/**
 * True when the code shown is only the changed part of a snippet: the call carries
 * `new`/`replace` but no `code` (replace_in_snippet_code and similar). The search text
 * and the rest of the snippet are not shown.
 */
export function codeIsFragment(
  input: Record<string, unknown> | undefined,
  gate: GatePrompt | undefined,
): boolean {
  if (!isCodeGate(gate) || !input) return false;
  const has = (k: string) => typeof input[k] === 'string' && (input[k] as string).trim() !== '';
  return !has('code') && (has('new') || has('replace'));
}

function detectedNote(code: string): { text: string | null; plugins: string[] } {
  const p = detectPlugins(code);
  const slugs = p.slugs.length ? p.slugs.join(', ') : 'unknown slug';
  const ext = externalHosts(code);
  const extNote = ext.length ? `; fetches from a non-wordpress.org host: ${ext.slice(0, 3).join(', ')}` : '';
  if (p.install || p.activate) {
    const verb = p.install && p.activate ? 'installs and activates' : p.install ? 'installs' : 'activates';
    return { text: `Detected in the code (automatic scan, may be wrong): ${verb} a plugin: ${slugs}${extNote}`, plugins: p.slugs };
  }
  if (p.remove) {
    return { text: `Detected in the code (automatic scan, may be wrong): deactivates or deletes a plugin${extNote}`, plugins: [] };
  }
  if (ext.length) {
    return { text: `Detected in the code (automatic scan, may be wrong): contacts a non-wordpress.org host: ${ext.slice(0, 3).join(', ')}`, plugins: [] };
  }
  return { text: null, plugins: [] };
}

export function deriveGateSummary(
  tool: string,
  input: Record<string, unknown> | undefined,
  gate: GatePrompt | undefined,
): GateSummary {
  const codeLabelled = !!gateCodeLine(gate);
  if (isCodeGate(gate) || codeLabelled) {
    // Scan the raw text: neutralising first would put `<U+202E>` in front of an `@` and hide the host.
    const code = gateCodeRaw(input, gate);
    const d = code ? detectedNote(code) : { text: null, plugins: [] as string[] };
    return { text: gate?.headline || 'Runs PHP code on your site', kind: 'php', detected: d.text, plugins: d.plugins };
  }
  return { text: gate?.headline || humanTool(tool), kind: 'generic', detected: null, plugins: [] };
}
