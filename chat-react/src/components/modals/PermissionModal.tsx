import * as React from 'react';
import { Shield, Check, CheckCheck, X, Copy } from 'lucide-react';
import { useChat } from '../../context/ChatContext';
import { useT } from '../../i18n/react';
import type { GatePrompt } from '../../types/messages';
import { codeIsFragment, deriveGateSummary, gateCode, gateCodeLine, gateCodeRaw, neutralisedCount, isReasonLine, type GateSummary } from './gateSummary';

export const REASON_COLLAPSE_AT = 220;


const optCls = 'flex items-center gap-3 w-full h-10 px-3.5 rounded-[10px] cursor-pointer transition-colors text-start leading-none text-[var(--text-body)] bg-transparent hover:bg-[var(--surface-hover)] border border-transparent disabled:opacity-50 disabled:cursor-default [&>svg]:w-4 [&>svg]:h-4 [&>svg]:shrink-0 [&>svg]:text-[var(--text-muted)]';
const optStyle: React.CSSProperties = { fontFamily: 'var(--font-geist)', fontSize: 14, fontWeight: 500 };

export function PermissionModal() {
  const { pendingPermission, approvePermission, denyPermission, allowToolFromNowOn, allowAllFromNowOn } = useChat();
  const { t } = useT();

  // P5: in-flight guard. Allow + Allow-all (or a double-click) could otherwise
  // dispatch approve/deny twice; once any action fires we disable the buttons.
  const [acted, setActed] = React.useState(false);
  // Ref mirror of the guard: the Escape effect below only re-runs on
  // `pendingPermission`, so its closure would hold a stale `acted` — reading a
  // ref keeps the guard correct regardless of which handler fires.
  const actedRef = React.useRef(false);
  // Reset the guard whenever a fresh permission request arrives.
  React.useEffect(() => {
    setActed(false);
    actedRef.current = false;
  }, [pendingPermission]);
  // Single source of truth for the in-flight guard — returns false if already
  // acted, otherwise latches the guard (ref + state) and returns true.
  const claimAction = React.useCallback(() => {
    if (actedRef.current) return false;
    actedRef.current = true;
    setActed(true);
    return true;
  }, []);

  // "Allow all" asks which scope first (this chat only / everywhere) before it approves.
  const [confirmAll, setConfirmAll] = React.useState(false);
  React.useEffect(() => { setConfirmAll(false); }, [pendingPermission]);
  const allowAllIn = (scope: 'session' | 'always') => {
    if (!claimAction()) return;
    allowAllFromNowOn(scope);
  };
  const allowTool = (scope: 'session' | 'always') => {
    if (!claimAction()) return;
    allowToolFromNowOn(scope);
  };

  // P3 (a11y): focus the primary action on mount and close on Escape.
  const allowBtnRef = React.useRef<HTMLButtonElement>(null);
  const denyBtnRef = React.useRef<HTMLButtonElement>(null);
  React.useEffect(() => {
    if (!pendingPermission) return;
    // A gated prompt focuses Deny: an Enter key already in flight must not approve money movement.
    (pendingPermission.gate ? denyBtnRef : allowBtnRef).current?.focus();
    // No click-outside / Escape dismiss: the user must pick one of the choices.
    // denyPermission identity is stable enough; re-run when the request changes.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [pendingPermission]);

  // The derived view of the request, computed once per request. gateCode/neutralisedCount scan the whole
  // code and the raw JSON dump stringifies the whole input; redoing that on every render (a click, a timer
  // tick, a focus change) with a large input stalled the tab, which is what a prompt "never appearing" looks
  // like. The raw dump is only ever shown for an ungated prompt, so a gated one never builds it.
  const derived = React.useMemo(() => {
    if (!pendingPermission) return null;
    const g = pendingPermission.gate;
    return {
      summary: deriveGateSummary(pendingPermission.tool, pendingPermission.input, g),
      code: gateCode(pendingPermission.input, g),
      hiddenChars: neutralisedCount(gateCodeRaw(pendingPermission.input, g)),
      fragment: codeIsFragment(pendingPermission.input, g),
      inputStr: g ? '' : JSON.stringify(pendingPermission.input, null, 2),
    };
  }, [pendingPermission]);

  if (!pendingPermission || !derived) return null;

  // P5: wrap the bare context handlers so they too respect the in-flight guard.
  const allow = () => {
    if (!claimAction()) return;
    approvePermission();
  };
  const deny = () => {
    if (!claimAction()) return;
    denyPermission();
  };

  const gate = pendingPermission.gate;
  const { summary, code, hiddenChars, fragment, inputStr } = derived;
  // Bounded copy of a larger input: the backend flags it, and older ones only carry the "Large input" line.
  const truncated = !!pendingPermission.inputTruncated || !!gate?.lines.some((l) => l.label === 'Large input');
  const tooLarge = pendingPermission.refusal === 'input_too_large';
  // Only a Code line of a code gate is the code block; a money gate's `Code` (a coupon code) stays a row.
  const codeLine = gateCodeLine(gate);
  const reasonLines = gate ? gate.lines.filter(isReasonLine) : [];
  const otherLines = gate ? gate.lines.filter((l) => !isReasonLine(l) && l !== codeLine) : [];
  const toolName = pendingPermission.tool.replace(/^mcp__(gate__)?/, '').replace(/__/g, ' · ').replace(/_/g, ' ');

  return (
    <div
      className="fixed inset-0 z-50 flex items-center justify-center"
      style={{ fontFamily: 'var(--font-geist)' }}
    >
      {/* Backdrop */}
      <div
        className="absolute inset-0"
        style={{ background: 'rgba(0,0,0,0.6)', backdropFilter: 'blur(2px)' }}
      />

      {/* Card — design-system surface: B5-DM (var(--surface-composer)) + B6-DM (#222) hairline */}
      {/* P3 (a11y): expose as a labelled modal dialog. */}
      <div
        role="dialog"
        aria-modal="true"
        aria-labelledby="permission-modal-title"
        className={gate ? 'ewb-perm-card ewb-perm-card--gate' : 'ewb-perm-card'}
        style={{
          background: 'var(--surface-composer)',
          border: '1px solid var(--border-composer)',
          borderRadius: 16,
          boxShadow: '0 24px 64px rgba(0,0,0,0.55)',
        }}
      >
        {/* Header */}
        <div className="ewb-perm-header flex items-center gap-3">
          <div
            className="flex items-center justify-center shrink-0"
            style={{ width: 36, height: 36, borderRadius: 10, background: 'var(--surface-hover)' }}
          >
            <Shield size={18} strokeWidth={1.75} className="text-[var(--text-muted)]" />
          </div>
          <div style={{ minWidth: 0 }}>
            <h3 id="permission-modal-title" style={{ fontSize: 16, fontWeight: 600, lineHeight: '20px', color: 'var(--text-body)' }}>
              {t('modals.permission.title')}
            </h3>
            <p style={{ fontSize: 13, lineHeight: '17px', color: 'var(--text-dim)', marginTop: 2 }}>
              {toolName}
            </p>
          </div>
        </div>

        <div className="ewb-perm-body">
        {gate && (
          <GateBody
            key={`${pendingPermission.requestId}:${gate.nonce}`}
            gate={gate}
            summary={summary}
            code={code}
            fragment={fragment}
            hiddenChars={hiddenChars}
            otherLines={otherLines}
            reasonLines={reasonLines}
            truncated={truncated}
          />
        )}

        {tooLarge && (
          <p data-testid="perm-too-large" className="ewb-perm-note" role="alert">{t('modals.permission.inputTooLarge')}</p>
        )}

        {truncated && !tooLarge && !gate && (
          <p data-testid="perm-truncated" className="ewb-perm-note">{t('modals.permission.inputTruncated')}</p>
        )}

        {!gate && pendingPermission.description && (
          <p style={{ fontSize: 14, lineHeight: '21px', color: 'var(--text-muted)', marginBottom: 14 }}>
            {pendingPermission.description}
          </p>
        )}

        {/* Input preview — recessed B1_5-DM (var(--bg-panel)) box. A gated prompt shows its plain-language summary instead. */}
        {!gate && !tooLarge && <div
          style={{
            background: 'var(--bg-panel)',
            border: '1px solid var(--border-composer)',
            borderRadius: 10,
            padding: 12,
            maxHeight: 200,
            overflowY: 'auto',
          }}
        >
          <pre
            className="whitespace-pre-wrap break-all"
            style={{
              margin: 0,
              direction: 'ltr',
              textAlign: 'start',
              minWidth: 0,
              fontSize: 12,
              lineHeight: '18px',
              color: 'var(--text-dim)',
              fontFamily: "'JetBrains Mono', ui-monospace, monospace",
            }}
          >
            {inputStr}
          </pre>
        </div>}
        </div>

                {/* Claude-style choices: once / this tool / everything, with an "are you sure" scope step for Allow all. */}
        <div className="ewb-perm-footer flex flex-col gap-0.5">
          {tooLarge ? (
            <button ref={denyBtnRef} type="button" data-styled onClick={deny} disabled={acted} className={optCls} style={optStyle}>
              <X size={16} />{t('modals.permission.dismiss')}
            </button>
          ) : confirmAll ? (
            <>
              <div style={{ fontFamily: 'var(--font-geist)', fontSize: 13, color: 'var(--text-body)' }}>
                {gate ? t('modals.permission.confirmAllGated') : t('modals.permission.confirmAll')}
              </div>
              <button type="button" data-styled onClick={() => allowAllIn('session')} disabled={acted} className={optCls} style={optStyle}>
                <CheckCheck size={16} />{t('modals.permission.allowAllChat')}
              </button>
              <button type="button" data-styled onClick={() => allowAllIn('always')} disabled={acted} className={optCls} style={optStyle}>
                <CheckCheck size={16} />{t('modals.permission.allowAllEverywhere')}
              </button>
              <button type="button" data-styled onClick={() => setConfirmAll(false)} disabled={acted} className={optCls} style={optStyle}>
                {t('modals.permission.back')}
              </button>
            </>
          ) : (
            <>
              <button ref={allowBtnRef} type="button" data-styled onClick={allow} disabled={acted} className={optCls} style={{ ...optStyle, fontWeight: 600 }}>
                <Check size={16} />{t('modals.permission.allowOnce')}
              </button>
              {!gate && <button type="button" data-styled onClick={() => allowTool('session')} disabled={acted} className={optCls} style={optStyle}>
                <Check size={16} />{t('modals.permission.allowToolSession')}
              </button>}
              {!gate && <button type="button" data-styled onClick={() => allowTool('always')} disabled={acted} className={optCls} style={optStyle}>
                <Check size={16} />{t('modals.permission.allowToolAlways')}
              </button>}
              <button type="button" data-styled onClick={() => setConfirmAll(true)} disabled={acted} title={gate ? t('modals.permission.allowAllGatedHint') : t('modals.permission.allowAllHint')} className={optCls} style={optStyle}>
                <CheckCheck size={16} />{gate ? t('modals.permission.allowAllGated') : t('modals.permission.allowAllRecommended')}
              </button>
              <button ref={denyBtnRef} type="button" data-styled onClick={deny} disabled={acted} className={optCls} style={optStyle}>
                <X size={16} />{t('modals.permission.deny')}
              </button>
            </>
          )}
        </div>
      </div>
    </div>
  );
}

type GateLine = { label: string; value: string };

/** Body of a gated prompt: what it does (derived), the real code, other facts, then the unverified reason. */
function GateBody({ gate, summary, code, fragment, hiddenChars, otherLines, reasonLines, truncated }: {
  gate: GatePrompt; summary: GateSummary; code: string; fragment: boolean; hiddenChars: number; otherLines: GateLine[]; reasonLines: GateLine[]; truncated: boolean;
}) {
  const { t } = useT();
  const [copied, setCopied] = React.useState(false);
  const copiedTimer = React.useRef<ReturnType<typeof setTimeout> | undefined>(undefined);
  React.useEffect(() => () => clearTimeout(copiedTimer.current), []);
  const copy = () => {
    void navigator.clipboard?.writeText(code).then(() => {
      setCopied(true);
      clearTimeout(copiedTimer.current);
      copiedTimer.current = setTimeout(() => setCopied(false), 2000);
    }, () => undefined);
  };
  return (
    <div data-testid="gate-summary" className={`ewb-perm-gate${gate.irreversible ? ' ewb-perm-gate--irreversible' : ''}`}>
      <p data-testid="gate-what" data-kind={summary.kind} className="ewb-perm-what">{summary.text}</p>
      {summary.detected && (
        <p data-testid="gate-detected" className="ewb-perm-sub">{summary.detected}</p>
      )}
      {gate.irreversible && (
        <p data-testid="gate-irreversible" className="ewb-perm-irreversible">{t('modals.permission.irreversible')}</p>
      )}
      {otherLines.length > 0 && (
        <dl className="ewb-perm-rows">
          {otherLines.map((l, i) => (
            <div key={`${l.label}-${i}`} className="ewb-perm-row">
              <dt>{l.label}</dt>
              <dd>{l.value}</dd>
            </div>
          ))}
        </dl>
      )}
      {code && (
        <div className="ewb-perm-codewrap">
          <div className="ewb-perm-codehead">
            <span>{fragment ? t('modals.permission.codeFragmentLabel') : t('modals.permission.codeLabel')}</span>
            {/* A bounded copy would put partial code on the clipboard: no Copy for it. */}
            {!truncated && (
              <button type="button" data-styled onClick={copy} className="ewb-perm-copy" aria-label={t('modals.permission.copy')}>
                <Copy size={13} />{copied ? t('modals.permission.copied') : t('modals.permission.copy')}
              </button>
            )}
          </div>
          <pre data-testid="gate-code" className="ewb-perm-code" tabIndex={0}>{code}</pre>
          {truncated && (
            <p data-testid="gate-truncated" className="ewb-perm-note">{t('modals.permission.inputTruncated')}</p>
          )}
          {hiddenChars > 0 && (
            <p data-testid="gate-hidden-chars" className="ewb-perm-note">{t('modals.permission.hiddenChars', { count: hiddenChars })}</p>
          )}
        </div>
      )}
      {reasonLines.map((l, i) => (
        <ReasonBlock key={`${l.label}-${i}`} value={l.value} />
      ))}
      {gate.note && <p className="ewb-perm-note">{gate.note}</p>}
    </div>
  );
}

function ReasonBlock({ value }: { value: string }) {
  const { t } = useT();
  const text = value.replace(/\s*\(assistant-provided\)\s*$/i, '');
  const long = text.length > REASON_COLLAPSE_AT;
  const [open, setOpen] = React.useState(false);
  return (
    <div data-testid="gate-reason" className="ewb-perm-reason">
      <div className="ewb-perm-reason-label">{t('modals.permission.reasonLabel')}</div>
      <p className={long && !open ? 'ewb-perm-reason-text ewb-perm-reason-text--clamped' : 'ewb-perm-reason-text'}>{text}</p>
      {long && (
        <button type="button" data-styled className="ewb-perm-more" aria-expanded={open} onClick={() => setOpen((o) => !o)}>
          {open ? t('modals.permission.showLess') : t('modals.permission.showMore')}
        </button>
      )}
    </div>
  );
}
