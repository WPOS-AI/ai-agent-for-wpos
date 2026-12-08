/* ── Abilities panel ──────────────────────────────────────────────
   What this site's plugins let agents do, through the WordPress
   Abilities API — grouped by the plugin that registered them
   (Elementor, WooCommerce, …), each ability with what it is, what it
   needs, whether the owner allows it, and whether it has been used.

   Same page pattern as Connectors and the Skills catalog: a sticky
   header with search, cards below, 40px side padding in the right
   panel. Every switch here is enforced server-side in the abilities
   bridge, so the site MCP, the WPOS agent and the "try it" box all obey
   the same decisions. */

import * as React from 'react';
import {
  abilitiesApi,
  callerLabel,
  decodeEntities,
  filterGroups,
  formatTook,
  isUsable,
  plainRunError,
  researchPrompt,
  usableCounts,
  withExposed,
  type AbilitiesSnapshot,
  type AbilityGates,
  type AbilityGroup,
  type AbilityRow,
  type AbilityRun,
} from '../../services/abilitiesApi';
import { ApiError } from '../../services/api';
import { chatInputBus } from '../../services/chatInputBus';
import { copyToClipboard } from '../../utils/clipboard';
import { useSubPermission } from '../../hooks/useSubPermission';
import { useT } from '../../i18n/react';
import { t as translate } from '../../i18n';

const FONT = 'Geist, Inter Tight, ui-sans-serif, system-ui';
const MONO = 'ui-monospace, SFMono-Regular, Menlo, monospace';

/* Theme tokens, not hexes. This palette was written as the dark values
   themselves, so in light mode the whole panel stayed a black slab on a
   white app. Every token's dark value is the hex that stood here, so dark
   renders exactly as before. */
const COLOR = {
  cardStroke: 'var(--border-composer)',  // #222222
  cardBg: 'var(--surface-card)',         // #191919
  rowStroke: 'var(--hairline-soft)',     // #1F1F1F
  searchBg: 'var(--field-bg)',           // #1C1C1C
  textHeading: 'var(--G3-DM)',           // #D9D9D9
  textBright: 'var(--G2-DM)',            // #9F9F9F
  textDim: 'var(--G1-DM)',               // #797979
  textDimmest: 'var(--G0-DM)',           // #575757
  pillBg: 'var(--B6-DM)',                // #222222
  pillStroke: 'var(--B7-DM)',            // #252525
  ok: 'var(--status-ok)',                // #5F8068
  warn: 'var(--status-warn)',            // #C9A24B
  danger: 'var(--status-danger)',        // #DB6868
  accent: 'var(--status-info)',          // #6C8DA8
} as const;

const text12: React.CSSProperties = { fontFamily: FONT, fontSize: 12, lineHeight: '16px', color: COLOR.textDim };
const text13: React.CSSProperties = { fontFamily: FONT, fontSize: 13, lineHeight: '18px', color: COLOR.textBright };
const mono11: React.CSSProperties = { fontFamily: MONO, fontSize: 11, lineHeight: '15px', color: COLOR.textDim, wordBreak: 'break-all' };

/* ── Small pieces ─────────────────────────────────────────────── */

function Pill({ children, tone = 'neutral', title }: { children: React.ReactNode; tone?: 'neutral' | 'ok' | 'warn' | 'danger' | 'accent'; title?: string }) {
  const color = tone === 'ok' ? COLOR.ok : tone === 'warn' ? COLOR.warn : tone === 'danger' ? COLOR.danger : tone === 'accent' ? COLOR.accent : COLOR.textDim;
  return (
    <span
      title={title}
      style={{
        display: 'inline-flex',
        alignItems: 'center',
        height: 18,
        padding: '0 7px',
        borderRadius: 4,
        background: COLOR.pillBg,
        border: `1px solid ${COLOR.pillStroke}`,
        fontFamily: FONT,
        fontSize: 11,
        lineHeight: '14px',
        color,
        whiteSpace: 'nowrap',
      }}
    >
      {children}
    </span>
  );
}

function Switch({ on, onChange, disabled, label }: { on: boolean; onChange: (next: boolean) => void; disabled?: boolean; label: string }) {
  return (
    <div
      role="switch"
      aria-checked={on}
      aria-label={label}
      aria-disabled={disabled}
      tabIndex={disabled ? -1 : 0}
      onClick={(e) => { e.stopPropagation(); if (!disabled) onChange(!on); }}
      onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); e.stopPropagation(); if (!disabled) onChange(!on); } }}
      style={{
        width: 34,
        height: 20,
        borderRadius: 10,
        /* Same chrome as the Settings toggles (settings/primitives SettingsToggle):
           solid accent-green track when ON, filled neutral track when OFF, white
           knob in both. A <div>, not a <button>: the page resets every button to
           background:none !important, which blanked the track in both states. */
        background: on ? 'var(--accent-green)' : 'var(--border-composer)',
        position: 'relative',
        cursor: disabled ? 'not-allowed' : 'pointer',
        opacity: disabled ? 0.5 : 1,
        padding: 0,
        flexShrink: 0,
        transition: 'background 140ms ease, border-color 140ms ease',
      }}
    >
      <span
        style={{
          position: 'absolute',
          top: 2,
          insetInlineStart: on ? 16 : 2,
          width: 14,
          height: 14,
          borderRadius: 7,
          background: '#FFFFFF',
          boxShadow: '0 1px 2px rgba(0, 0, 0, 0.45)',
          transition: 'inset-inline-start 140ms ease',
        }}
      />
    </div>
  );
}

function Chevron({ open }: { open: boolean }) {
  return (
    <svg width="12" height="12" viewBox="0 0 12 12" fill="none" aria-hidden style={{ transform: open ? 'rotate(90deg)' : 'none', transition: 'transform 120ms ease' }}>
      <path d="M4.5 2.5L8 6l-3.5 3.5" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function actionBtn(danger = false): React.CSSProperties {
  return {
    height: 26,
    padding: '0 10px',
    borderRadius: 6,
    border: `1px solid ${danger ? 'rgba(219,104,104,0.4)' : COLOR.pillStroke}`,
    background: COLOR.pillBg,
    color: danger ? COLOR.danger : COLOR.textBright,
    fontFamily: FONT,
    fontSize: 12,
    cursor: 'pointer',
  };
}

function timeAgo(unix: number): string {
  if (!unix) return '';
  const s = Math.max(0, Math.floor(Date.now() / 1000 - unix));
  if (s < 60) return translate('abilities.ago.seconds', { n: s });
  if (s < 3600) return translate('abilities.ago.minutes', { n: Math.floor(s / 60) });
  if (s < 86400) return translate('abilities.ago.hours', { n: Math.floor(s / 3600) });
  return translate('abilities.ago.days', { n: Math.floor(s / 86400) });
}

function errorMessage(err: unknown): string {
  if (err instanceof ApiError) {
    const plain = plainRunError(err.code);
    return plain && plain !== err.message ? `${plain}\n\n${err.message}` : err.message;
  }
  if (err instanceof Error) return err.message;
  return String(err);
}

/* ── One ability row ───────────────────────────────────────────── */

function AbilityItem({
  ability,
  groupEnabled,
  busy,
  exposedByOwner,
  onToggle,
  onExpose,
}: {
  ability: AbilityRow;
  groupEnabled: boolean;
  busy: boolean;
  exposedByOwner: boolean;
  onToggle: (name: string, enabled: boolean) => void;
  onExpose: (name: string, exposed: boolean) => void;
}) {
  const [open, setOpen] = React.useState(false);
  const [detail, setDetail] = React.useState<AbilityRow | null>(null);
  const [detailError, setDetailError] = React.useState<string | null>(null);
  const [input, setInput] = React.useState('{}');
  const [running, setRunning] = React.useState(false);
  const [output, setOutput] = React.useState<string | null>(null);
  const [outputOk, setOutputOk] = React.useState<boolean>(true);
  const [copied, setCopied] = React.useState(false);
  // Handoff sub-permission: the agency can grant the catalog without try-it.
  const canRun = useSubPermission('abilities.run');
  const { t } = useT();

  React.useEffect(() => {
    if (!open || detail || detailError) return;
    let cancelled = false;
    abilitiesApi.getOne(ability.name).then(
      (row) => {
        if (cancelled) return;
        setDetail(row);
        const props = (row.input_schema?.properties ?? {}) as Record<string, { default?: unknown; type?: string }>;
        const required = (row.input_schema?.required ?? []) as string[];
        const sample: Record<string, unknown> = {};
        for (const key of required) {
          const p = props[key] ?? {};
          sample[key] = p.default ?? (p.type === 'integer' || p.type === 'number' ? 0 : p.type === 'boolean' ? false : p.type === 'array' ? [] : p.type === 'object' ? {} : '');
        }
        setInput(JSON.stringify(sample, null, 2));
      },
      (err) => { if (!cancelled) setDetailError(errorMessage(err)); },
    );
    return () => { cancelled = true; };
  }, [open, detail, detailError, ability.name]);

  const run = async () => {
    let parsed: unknown;
    try {
      parsed = input.trim() === '' ? {} : JSON.parse(input);
    } catch (e) {
      setOutputOk(false);
      setOutput(t('abilities.ability.invalidJson', { message: (e as Error).message }));
      return;
    }
    setRunning(true);
    setOutput(null);
    try {
      const res = await abilitiesApi.run(ability.name, parsed);
      setOutputOk(true);
      setOutput(decodeEntities(JSON.stringify(res.result, null, 2)) + `\n\n— ${formatTook(res.took_ms)}`);
    } catch (err) {
      setOutputOk(false);
      setOutput(errorMessage(err));
    } finally {
      setRunning(false);
    }
  };

  const effectiveOn = ability.enabled && groupEnabled;
  const stats = ability.stats;

  return (
    <div style={{ borderTop: `1px solid ${COLOR.rowStroke}` }}>
      <div
        role="button"
        tabIndex={0}
        onClick={() => setOpen((v) => !v)}
        onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); setOpen((v) => !v); } }}
        style={{ display: 'flex', alignItems: 'flex-start', gap: 12, padding: '12px 16px', cursor: 'pointer', opacity: effectiveOn ? 1 : 0.6 }}
      >
        <span style={{ color: COLOR.textDimmest, marginTop: 3 }}><Chevron open={open} /></span>
        <div style={{ flex: 1, minWidth: 0 }}>
          <div style={{ display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
            <span style={{ ...text13, color: COLOR.textHeading }}>{ability.label || ability.name}</span>
            <span style={mono11}>{ability.name}</span>
            {ability.mutating
              ? <Pill tone={ability.annotations.destructive ? 'danger' : 'warn'} title={ability.annotations.destructive ? t('abilities.ability.writeDestructiveTitle') : t('abilities.ability.writeTitle')}>{t('abilities.ability.write')}</Pill>
              : <Pill tone="ok" title={t('abilities.ability.readOnlyTitle')}>{t('abilities.ability.readOnly')}</Pill>}
            <Pill title={t('abilities.ability.scopeTitle')}>{t('abilities.ability.scope', { scope: ability.scope })}</Pill>
            {!ability.exposed && <Pill tone="danger" title={t('abilities.ability.notExposedTitle')}>{t('abilities.ability.notExposed')}</Pill>}
            {stats && stats.runs > 0 && (
              <Pill tone={stats.failures ? 'warn' : 'neutral'} title={t('abilities.ability.runsTitle')}>
                {t('abilities.ability.runs', { count: stats.runs })}{stats.failures ? t('abilities.ability.runsFailed', { n: stats.failures }) : ''} · {timeAgo(stats.last_at)}
              </Pill>
            )}
          </div>
          {ability.summary && <div style={{ ...text12, marginTop: 4 }}>{ability.summary}</div>}
        </div>
        <Switch on={ability.enabled} disabled={busy || !groupEnabled} label={t('abilities.ability.allow', { name: ability.name })} onChange={(next) => onToggle(ability.name, next)} />
      </div>

      {open && (
        <div style={{ paddingBlock: '0 16px', paddingInline: '40px 16px', display: 'flex', flexDirection: 'column', gap: 12 }}>
          <div style={{ display: 'flex', gap: 16, flexWrap: 'wrap' }}>
            <div style={text12}>{t('abilities.ability.toolName')} <span style={{ ...mono11, color: COLOR.textBright }}>{ability.tool_name}</span></div>
            <div style={text12}>{t('abilities.ability.category')} <span style={{ color: COLOR.textBright }}>{ability.category_label}</span></div>
            {stats && stats.runs > 0 && (
              <div style={text12}>{stats.last_ok ? t('abilities.ability.lastRunSucceeded', { ago: timeAgo(stats.last_at) }) : t('abilities.ability.lastRunFailed', { ago: timeAgo(stats.last_at) })}</div>
            )}
          </div>

          {detailError && <div style={{ ...text12, color: COLOR.danger }}>{detailError}</div>}
          {!detail && !detailError && <div style={text12}>{t('common.loading')}</div>}

          {detail && (
            <>
              {detail.description && detail.description !== ability.summary && (
                <div style={{ ...text12, whiteSpace: 'pre-wrap', maxHeight: 260, overflow: 'auto', padding: 10, borderRadius: 6, background: COLOR.searchBg, border: `1px solid ${COLOR.rowStroke}` }}>
                  {detail.description}
                </div>
              )}

              <div>
                <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', marginBottom: 6 }}>
                  <span style={{ ...text12, color: COLOR.textBright }}>{t('abilities.ability.inputSchema')}</span>
                  {detail.input_schema && <button
                    type="button"
                    data-styled
                    style={actionBtn()}
                    onClick={async () => {
                      const ok = await copyToClipboard(JSON.stringify(detail.input_schema ?? {}, null, 2));
                      setCopied(ok);
                      window.setTimeout(() => setCopied(false), 1500);
                    }}
                  >
                    {copied ? t('common.copied') : t('common.copy')}
                  </button>}
                </div>
                <pre style={{ ...mono11, margin: 0, maxHeight: 220, overflow: 'auto', padding: 10, borderRadius: 6, background: COLOR.searchBg, border: `1px solid ${COLOR.rowStroke}`, whiteSpace: 'pre' }}>
                  {detail.input_schema ? JSON.stringify(detail.input_schema, null, 2) : t('abilities.ability.noInput')}
                </pre>
              </div>

              {!ability.mutating && ability.exposed && canRun && (
                <div>
                  <div style={{ ...text12, color: COLOR.textBright, marginBottom: 6 }}>{t('abilities.ability.tryIt')}</div>
                  <textarea
                    value={input}
                    onChange={(e) => setInput(e.target.value)}
                    spellCheck={false}
                    rows={Math.min(10, Math.max(3, input.split('\n').length))}
                    style={{ ...mono11, color: COLOR.textBright, width: '100%', boxSizing: 'border-box', padding: 10, borderRadius: 6, background: COLOR.searchBg, border: `1px solid ${COLOR.rowStroke}`, resize: 'vertical' }}
                  />
                  <div style={{ display: 'flex', gap: 8, marginTop: 8, alignItems: 'center' }}>
                    <button type="button" data-styled className="ewb-ab-btn" style={actionBtn()} disabled={running || !effectiveOn} onClick={run}>
                      {running ? t('abilities.ability.running') : t('abilities.ability.run')}
                    </button>
                    {!effectiveOn && <span style={text12}>{t('abilities.ability.switchedOff')}</span>}
                  </div>
                  {output !== null && (
                    <pre style={{ ...mono11, color: outputOk ? COLOR.textBright : COLOR.danger, margin: '8px 0 0', maxHeight: 320, overflow: 'auto', padding: 10, borderRadius: 6, background: COLOR.searchBg, border: `1px solid ${outputOk ? COLOR.rowStroke : 'rgba(219,104,104,0.4)'}`, whiteSpace: 'pre-wrap' }}>
                      {output}
                    </pre>
                  )}
                </div>
              )}
              {ability.mutating && (
                <div style={text12}>{t('abilities.ability.mutatingNote', { scope: ability.scope })}</div>
              )}
              {(!ability.exposed || exposedByOwner) && (
                <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
                  <Switch on={exposedByOwner} disabled={busy} label={t('abilities.ability.expose', { name: ability.name })} onChange={(next) => onExpose(ability.name, next)} />
                  <span style={text12}>
                    {exposedByOwner
                      ? t('abilities.ability.exposedByYou')
                      : t('abilities.ability.hiddenByPlugin')}
                  </span>
                </div>
              )}
            </>
          )}
        </div>
      )}
    </div>
  );
}

/* ── One group card ────────────────────────────────────────────── */

function GroupCard({
  group,
  busy,
  defaultOpen,
  exposed,
  onToggleGroup,
  onToggleAbility,
  onExpose,
}: {
  group: AbilityGroup;
  busy: boolean;
  defaultOpen: boolean;
  exposed: string[];
  onToggleGroup: (namespace: string, enabled: boolean) => void;
  onToggleAbility: (name: string, enabled: boolean) => void;
  onExpose: (name: string, exposed: boolean) => void;
}) {
  const [open, setOpen] = React.useState(defaultOpen);
  const { t } = useT();
  React.useEffect(() => { if (defaultOpen) setOpen(true); }, [defaultOpen]);

  return (
    <div style={{ borderRadius: 8, border: `1px solid ${COLOR.cardStroke}`, background: COLOR.cardBg, overflow: 'hidden' }}>
      <div
        role="button"
        tabIndex={0}
        onClick={() => setOpen((v) => !v)}
        onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); setOpen((v) => !v); } }}
        style={{ display: 'flex', alignItems: 'center', gap: 12, padding: '14px 16px', cursor: 'pointer' }}
      >
        <span style={{ color: COLOR.textDimmest }}><Chevron open={open} /></span>
        <div style={{ flex: 1, minWidth: 0 }}>
          <div style={{ display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
            <span style={{ fontFamily: FONT, fontSize: 14, lineHeight: '18px', color: COLOR.textHeading }}>{group.label.replace(/^Wpos\b/, 'WPOS')}</span>
            <span style={mono11}>{group.namespace}/*</span>
            <Pill title={t('abilities.group.onTitle')}>{t('abilities.group.on', { on: group.abilities.filter((a) => isUsable(a, group)).length, total: group.abilities.length })}</Pill>
            {group.mutating_count > 0 && <Pill tone="warn">{t('abilities.group.write', { n: group.mutating_count })}</Pill>}
            {group.categories.map((c) => <Pill key={c} tone="accent">{c}</Pill>)}
          </div>
        </div>
        <Switch on={group.enabled} disabled={busy} label={t('abilities.group.allowEvery', { label: group.label })} onChange={(next) => onToggleGroup(group.namespace, next)} />
      </div>
      {open && group.abilities.map((a) => (
        <AbilityItem key={a.name} ability={a} groupEnabled={group.enabled} busy={busy} exposedByOwner={exposed.includes(a.name)} onToggle={onToggleAbility} onExpose={onExpose} />
      ))}
    </div>
  );
}

/* ── Gates: plugins that could do more ─────────────────────────── */

function GatesSection({
  gates,
  busy,
  onProvider,
  onRuleEnabled,
  onRuleDelete,
  onRescan,
}: {
  gates: AbilityGates;
  busy: boolean;
  onProvider: (id: string, enabled: boolean) => void;
  onRuleEnabled: (id: string, enabled: boolean) => void;
  onRuleDelete: (id: string) => void;
  onRescan: () => void;
}) {
  const { t } = useT();
  /* A provider is worth a row when its gate is closed, or when WPOS is the
     one holding it open (so the owner can close it again). */
  const providers = gates.providers.filter((p) => p.gated !== false || p.enabled_by_wpos);
  if (providers.length === 0 && gates.dormant.length === 0 && gates.rules.length === 0) return null;

  const rowStyle: React.CSSProperties = { display: 'flex', alignItems: 'flex-start', gap: 12, padding: '12px 16px', borderTop: `1px solid ${COLOR.rowStroke}` };

  return (
    <div style={{ borderRadius: 8, border: `1px solid ${COLOR.cardStroke}`, background: COLOR.cardBg, marginBottom: 12 }}>
      <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', padding: '12px 16px', gap: 12 }}>
        <div>
          <div style={{ fontFamily: FONT, fontSize: 14, color: COLOR.textHeading }}>{t('abilities.gates.heading')}</div>
          <div style={{ ...text12, marginTop: 2 }}>{t('abilities.gates.description')}</div>
        </div>
        <button type="button" data-styled className="ewb-ab-btn" style={actionBtn()} disabled={busy} onClick={onRescan}>{t('abilities.gates.rescan')}</button>
      </div>

      {providers.map((p) => (
        <div key={p.id} style={rowStyle}>
          <div style={{ flex: 1, minWidth: 0 }}>
            <div style={{ display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
              <span style={{ ...text13, color: COLOR.textHeading }}>{p.label}</span>
              {p.gated === true && <Pill tone="warn">{t('abilities.gates.abilitiesOff')}</Pill>}
              {p.gated === false && <Pill tone="ok">{t('abilities.gates.registered', { n: p.abilities })}</Pill>}
              {p.gated === null && <Pill>{t('abilities.gates.stateUnknown')}</Pill>}
              {!p.openable && <Pill tone="danger" title={t('abilities.gates.needsYouTitle')}>{t('abilities.gates.needsYou')}</Pill>}
              {p.enabled_by_wpos && <Pill tone="accent">{t('abilities.gates.openedByWpos')}</Pill>}
            </div>
            <div style={{ ...text12, marginTop: 4 }}>{p.gate}</div>
            {p.note && <div style={{ ...text12, marginTop: 2, color: COLOR.textDimmest }}>{p.note}</div>}
          </div>
          {p.openable && (
            <Switch on={p.enabled_by_wpos || p.gated === false} disabled={busy} label={t('abilities.gates.turnOnProvider', { label: p.label })} onChange={(next) => onProvider(p.id, next)} />
          )}
        </div>
      ))}

      {gates.dormant.map((d) => (
        <div key={d.file} style={rowStyle}>
          <div style={{ flex: 1, minWidth: 0 }}>
            <div style={{ display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
              <span style={{ ...text13, color: COLOR.textHeading }}>{d.name}</span>
              <span style={mono11}>{d.version}</span>
              <Pill tone="warn" title={t('abilities.gates.dormantTitle')}>{t('abilities.gates.dormant')}</Pill>
            </div>
            <div style={{ ...text12, marginTop: 4 }}>
              {t('abilities.gates.dormantBody', { files: `${d.ability_files.slice(0, 3).join(', ')}${d.ability_files.length > 3 ? ', …' : ''}` })}
            </div>
          </div>
          <button type="button" data-styled className="ewb-ab-btn" style={actionBtn()} onClick={() => chatInputBus.emit(researchPrompt(d))}>{t('abilities.gates.askToEnable')}</button>
        </div>
      ))}

      {gates.rules.map((r) => (
        <div key={r.id} style={rowStyle}>
          <div style={{ flex: 1, minWidth: 0 }}>
            <div style={{ display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
              <span style={{ ...text13, color: COLOR.textHeading }}>{r.label}</span>
              <Pill>{r.type}</Pill>
              <Pill tone="accent">{r.source === 'agent' ? t('abilities.gates.addedByWpos') : t('abilities.gates.addedByYou')}</Pill>
              {r.last_error && <Pill tone="danger" title={r.last_error}>{t('abilities.gates.failing')}</Pill>}
            </div>
            <div style={{ ...mono11, marginTop: 4 }}>
              {r.plugin ? `${r.plugin} · ` : ''}{r.hook ?? r.option ?? r.name ?? (r.code ? `${r.code.slice(0, 120)}${r.code.length > 120 ? '…' : ''}` : '')}
            </div>
            {r.last_error && <div style={{ ...text12, color: COLOR.danger, marginTop: 2 }}>{r.last_error}</div>}
          </div>
          <Switch on={r.enabled} disabled={busy} label={t('abilities.gates.rule', { label: r.label })} onChange={(next) => onRuleEnabled(r.id, next)} />
          <button type="button" data-styled className="ewb-ab-btn is-danger" style={actionBtn(true)} disabled={busy} onClick={() => onRuleDelete(r.id)}>{t('common.delete')}</button>
        </div>
      ))}
    </div>
  );
}

/* ── Recent runs ───────────────────────────────────────────────── */

function RunRow({ run: r }: { run: AbilityRun }) {
  const [expanded, setExpanded] = React.useState(false);
  const { t } = useT();
  const caller = callerLabel(r.caller);
  const failed = !r.ok && !!(r.error?.message || r.error?.code);
  const plain = plainRunError(r.error?.code) ?? r.error?.message ?? t('abilities.runs.failed');
  const full = [r.error?.message, r.error?.code ? t('abilities.runs.code', { code: r.error.code }) : ''].filter(Boolean).join('\n');
  return (
    <div style={{ padding: '8px 16px', borderTop: `1px solid ${COLOR.rowStroke}` }}>
      <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
        <span style={{ width: 8, height: 8, borderRadius: 4, background: r.ok ? COLOR.ok : COLOR.danger, flexShrink: 0 }} />
        <span style={{ ...mono11, color: COLOR.textBright, flex: 1, minWidth: 0 }}>{r.name}</span>
        <Pill title={caller.title}>{caller.label}</Pill>
        <span style={text12} title={t('abilities.runs.tookTitle')}>{formatTook(r.took_ms)}</span>
        <span style={{ ...text12, width: 64, textAlign: 'end' }}>{timeAgo(r.at)}</span>
        {failed && (
          <button
            type="button"
            data-styled
            aria-expanded={expanded}
            title={full}
            onClick={() => setExpanded((v) => !v)}
            style={{ ...text12, color: COLOR.danger, maxWidth: 260, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap', background: 'none', border: 'none', padding: 0, cursor: 'pointer', textAlign: 'start' }}
          >
            {plain}
          </button>
        )}
      </div>
      {failed && expanded && (
        <div style={{ ...text12, color: COLOR.danger, whiteSpace: 'pre-wrap', wordBreak: 'break-word', marginBlock: '6px 0', marginInline: '18px 0', userSelect: 'text' }}>{full}</div>
      )}
    </div>
  );
}

function RecentRuns({ runs, onClear, busy }: { runs: AbilityRun[]; onClear: () => void; busy: boolean }) {
  const { t } = useT();
  if (runs.length === 0) return null;
  return (
    <div style={{ borderRadius: 8, border: `1px solid ${COLOR.cardStroke}`, background: COLOR.cardBg }}>
      <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', padding: '12px 16px' }}>
        <span style={{ fontFamily: FONT, fontSize: 14, color: COLOR.textHeading }}>{t('abilities.runs.heading')}</span>
        <button type="button" data-styled className="ewb-ab-btn is-danger" style={actionBtn(true)} disabled={busy} onClick={onClear}>{t('abilities.runs.clear')}</button>
      </div>
      {runs.map((r, i) => <RunRow key={`${r.at}-${i}`} run={r} />)}
    </div>
  );
}

/* ── Elementor's abilities switch ──────────────────────────────── */

/* Elementor registers its abilities only with its "Elementor MCP WP
   Abilities API" feature (experiment e_wp_abilities_api) on, under
   Elementor → Settings → Features. */
const ELEMENTOR_FEATURES_PATH = 'admin.php?page=elementor-settings#tab-experiments';

function ElementorMcpFix({ blockers }: { blockers: string[] }) {
  const { t } = useT();
  if (!blockers.some((b) => /MCP module is inactive/i.test(b))) return null;
  const config = window.wposConfig ?? window.wpchatNext;
  const href = config?.adminUrl ? `${config.adminUrl}${ELEMENTOR_FEATURES_PATH}` : null;
  return (
    <>
      {' '}{t('abilities.elementor.turnOnUnder')}{' '}
      {href
        ? <a href={href} target="_blank" rel="noreferrer" style={{ color: COLOR.accent }}>Elementor → Settings → Features</a>
        : 'Elementor → Settings → Features'}
      .
    </>
  );
}

/* ── The panel ─────────────────────────────────────────────────── */

export function AbilitiesPanel() {
  const [snapshot, setSnapshot] = React.useState<AbilitiesSnapshot | null>(null);
  const [error, setError] = React.useState<string | null>(null);
  const [busy, setBusy] = React.useState(false);
  const [search, setSearch] = React.useState('');
  const { t } = useT();

  const load = React.useCallback(async () => {
    try {
      setError(null);
      setSnapshot(await abilitiesApi.get());
    } catch (err) {
      setError(errorMessage(err));
    }
  }, []);

  React.useEffect(() => { void load(); }, [load]);

  const apply = async (work: () => Promise<AbilitiesSnapshot>) => {
    setBusy(true);
    try {
      setSnapshot(await work());
      setError(null);
    } catch (err) {
      setError(errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  const groups = React.useMemo(() => (snapshot ? filterGroups(snapshot.groups, search) : []), [snapshot, search]);
  const searching = search.trim() !== '';
  const counts = React.useMemo(() => usableCounts(snapshot?.groups ?? []), [snapshot]);

  return (
    <div className="flex flex-col h-full select-none overflow-y-auto settings-overlay-scroll" style={{ scrollbarGutter: 'stable' }}>
      <div style={{ padding: '0 40px', boxSizing: 'border-box' }}>
        <div style={{ position: 'sticky', top: 0, zIndex: 2, background: 'var(--surface-canvas)', paddingTop: 40, paddingBottom: 16 }}>
          <div style={{ display: 'flex', alignItems: 'baseline', justifyContent: 'space-between', gap: 12, marginBottom: 12 }}>
            <div>
              <div style={{ fontFamily: FONT, fontSize: 18, lineHeight: '24px', color: COLOR.textHeading }}>{t('abilities.title')}</div>
              <div style={{ ...text12, marginTop: 4 }}>
                {snapshot
                  ? snapshot.supported
                    ? `${t('abilities.summary.usable', { count: snapshot.groups.length, usable: counts.usable, total: counts.total })}${counts.hidden ? ` · ${t('abilities.summary.hidden', { count: counts.hidden })}` : ''}. ${t('abilities.summary.registered')}`
                    : t('abilities.summary.unsupported', { version: snapshot.wp_version })
                  : t('common.loading')}
              </div>
            </div>
            <button type="button" data-styled className="ewb-ab-btn" style={actionBtn()} disabled={busy} onClick={() => void load()}>{t('abilities.refresh')}</button>
          </div>
          <input
            type="text"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder={t('abilities.searchPlaceholder')}
            spellCheck={false}
            autoComplete="off"
            style={{ ...text13, color: COLOR.textHeading, width: '100%', boxSizing: 'border-box', height: 34, padding: '0 12px', borderRadius: 6, background: COLOR.searchBg, border: `1px solid ${COLOR.cardStroke}`, outline: 'none' }}
          />
        </div>

        {error && (
          <div style={{ ...text12, color: COLOR.danger, padding: '10px 12px', borderRadius: 6, border: '1px solid rgba(219,104,104,0.4)', marginBottom: 12 }}>{error}</div>
        )}

        {snapshot?.elementor && snapshot.elementor.elementor_version && (
          <div style={{ ...text12, padding: '10px 12px', borderRadius: 6, border: `1px solid ${COLOR.cardStroke}`, background: COLOR.cardBg, marginBottom: 12, display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
            <Pill tone={snapshot.elementor.available ? 'ok' : 'warn'}>Elementor {snapshot.elementor.elementor_version}</Pill>
            {snapshot.elementor.available
              ? <span>{snapshot.elementor.atomic_editor_active === false ? t('abilities.elementor.nativeOnAtomicPending') : t('abilities.elementor.nativeOn')}</span>
              : <span>{snapshot.elementor.blockers.join(' ')}<ElementorMcpFix blockers={snapshot.elementor.blockers} /></span>}
          </div>
        )}

        {snapshot?.gates && !searching && (
          <GatesSection
            gates={snapshot.gates}
            busy={busy}
            onProvider={(id, on) => void apply(() => abilitiesApi.setProvider(id, on))}
            onRuleEnabled={(id, on) => void apply(() => abilitiesApi.setRuleEnabled(id, on))}
            onRuleDelete={(id) => void apply(() => abilitiesApi.deleteRule(id))}
            onRescan={() => void apply(() => abilitiesApi.rescan())}
          />
        )}

        <div style={{ display: 'flex', flexDirection: 'column', gap: 12 }}>
          {snapshot && snapshot.supported && groups.length === 0 && (
            <div style={text12}>{searching ? t('abilities.nothingMatches') : t('abilities.noneRegistered')}</div>
          )}
          {groups.map((g) => (
            <GroupCard
              key={g.namespace}
              group={g}
              busy={busy}
              defaultOpen={searching || groups.length <= 2}
              onToggleGroup={(ns, on) => void apply(() => abilitiesApi.setGroup(ns, on))}
              onToggleAbility={(name, on) => void apply(() => abilitiesApi.setAbility(name, on))}
              exposed={snapshot?.gates?.owner_exposed_overrides ?? []}
              onExpose={(name, on) => void apply(async () => withExposed(await abilitiesApi.setExposed(name, on), name, on))}
            />
          ))}
          {snapshot && (
            <RecentRuns
              runs={snapshot.recent_runs}
              busy={busy}
              onClear={() => void apply(async () => { await abilitiesApi.clearRuns(); return abilitiesApi.get(); })}
            />
          )}
        </div>
      </div>
      <div className="shrink-0" style={{ height: 100 }} />
    </div>
  );
}
