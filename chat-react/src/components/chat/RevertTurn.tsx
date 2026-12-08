import { useEffect, useState } from 'react';
import { undoApi, type UndoChange, type UndoResult } from '../../services/api';
import { useT } from '../../i18n/react';

/**
 * "Revert this turn": puts back what the agent wrote during one chat turn, via
 * the undo ledger (POST wpcursor-ewb/v1/undo/revert-turn with the turn's run id).
 *
 * Always a dry run first. The person sees what would be put back, or, when
 * something was edited after the agent wrote it, the conflict diff, and has to
 * confirm. Nothing is reverted by the first click.
 */
type Phase = 'idle' | 'confirm' | 'checking' | 'preview' | 'working' | 'done';

/** Fired after a turn is reverted so the preview can reload. */
export const TURN_REVERTED_EVENT = 'ewb:turn-reverted';

const shortValue = (v: unknown): string => {
  if (v && typeof v === 'object') {
    const o = v as Record<string, unknown>;
    return String(o.now_excerpt ?? o.restore_excerpt ?? JSON.stringify(o)).slice(0, 120);
  }
  return String(v ?? '').slice(0, 120);
};

function ConflictRow({ c }: { c: UndoChange }) {
  const { t } = useT();
  const fields = c.conflict?.fields ? Object.keys(c.conflict.fields) : [];
  const first = fields.length ? (c.conflict!.fields![fields[0]] as Record<string, unknown>) : null;
  return (
    <li className="text-[13px] leading-[18px] text-[var(--text-muted)]" data-testid="revert-conflict">
      <span className="font-medium text-[var(--text)]">{c.label}</span>
      {fields.length > 0 && <span> · {t('chat.revert.fieldsChanged', { fields: fields.join(', ') })}</span>}
      {first && (
        <div className="mt-0.5 font-mono text-[12px]">
          <div>{t('chat.revert.nowLabel')} {shortValue(first.now_excerpt ?? first)}</div>
          <div>{t('chat.revert.restoreLabel')} {shortValue(first.restore_excerpt ?? '')}</div>
        </div>
      )}
      {!first && c.conflict?.detail && <div>{c.conflict.detail}</div>}
    </li>
  );
}

/** Event the "Revert task" menu item fires to start this turn's dry-run check. */
export const REVERT_TURN_EVENT = 'ewb:revert-turn';

export function RevertTurn({ runId, hideTrigger = false }: { runId: string; hideTrigger?: boolean }) {
  const { t } = useT();
  const [phase, setPhase] = useState<Phase>('idle');
  const [result, setResult] = useState<UndoResult | null>(null);
  const [error, setError] = useState<string | null>(null);

  // Simple confirm, then revert everything (no preview / conflict choices).
  const check = () => { setPhase('confirm'); setError(null); setResult(null); };

  const apply = async (opts: { skip_conflicts?: boolean; force?: boolean } = {}) => {
    setPhase('working');
    try {
      const r = await undoApi.revertTurn(runId, opts);
      setResult(r);
      if (r.status !== 'nothing') window.dispatchEvent(new CustomEvent(TURN_REVERTED_EVENT, { detail: { runId } }));
    } catch (e) {
      setError(e instanceof Error ? e.message : String(e));
    }
    setPhase('done');
  };

  const cancel = () => { setPhase('idle'); setResult(null); setError(null); };

  useEffect(() => {
    const onStart = (e: Event) => {
      if ((e as CustomEvent<{ runId: string }>).detail?.runId === runId && phase === 'idle') check();
    };
    window.addEventListener(REVERT_TURN_EVENT, onStart);
    return () => window.removeEventListener(REVERT_TURN_EVENT, onStart);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [runId, phase]);

  if (phase === 'idle') {
    if (hideTrigger) return null;
    return (
      <button type="button" onClick={check} data-testid="revert-turn"
        className="text-[13px] leading-[18px] text-[var(--text-dim)] underline-offset-2 hover:underline">
        {t('chat.revert.button')}
      </button>
    );
  }
  if (phase === 'checking' || phase === 'working') {
    return <span className="text-[13px] text-[var(--text-dim)]" role="status">{t('chat.revert.checking')}</span>;
  }

  const btn = 'rounded-md border border-[var(--border)] px-2 py-0.5 text-[13px] hover:bg-[var(--surface-hover)]';
  const status = result?.status;
  if (phase === 'confirm') {
    return (
      <div className="mt-2 rounded-lg border border-[var(--border-composer)] bg-[var(--surface-composer)] p-3" role="alertdialog" data-testid="revert-panel">
        <p className="text-[13px]">{t('chat.revert.sure')}</p>
        <div className="mt-2 flex gap-2">
          <button type="button" className={btn} onClick={() => apply({ force: true })} data-testid="revert-confirm">{t('chat.revert.confirm')}</button>
          <button type="button" className={btn} onClick={cancel}>{t('chat.revert.cancel')}</button>
        </div>
      </div>
    );
  }
  return (
    <div className="mt-2 rounded-lg border border-[var(--border-composer)] bg-[var(--surface-composer)] p-3" role="region" aria-live="polite" data-testid="revert-panel">
      {error && <p className="text-[13px]">{t('chat.revert.error', { message: error })}</p>}

      {!error && status === 'nothing' && <p className="text-[13px]">{t('chat.revert.nothing')}</p>}

      {!error && status === 'dry_run' && (
        <>
          <p className="text-[13px]">{t('chat.revert.preview', { count: result?.would_restore ?? 0 })}</p>
          <ul className="mt-1 list-disc ps-5 text-[13px] text-[var(--text-muted)]">
            {(result?.objects ?? []).map((o) => <li key={o.id}>{o.label}</li>)}
          </ul>
          <div className="mt-2 flex gap-2">
            <button type="button" className={btn} onClick={() => apply()} data-testid="revert-confirm">{t('chat.revert.confirm')}</button>
            <button type="button" className={btn} onClick={cancel}>{t('chat.revert.cancel')}</button>
          </div>
        </>
      )}

      {!error && status === 'conflict' && (
        <>
          <p className="text-[13px]">{t('chat.revert.conflictIntro')}</p>
          <ul className="mt-1 list-disc space-y-1 ps-5">
            {(result?.conflicts ?? []).map((c) => <ConflictRow key={c.id} c={c} />)}
          </ul>
          {(result?.clean ?? 0) > 0 && <p className="mt-1 text-[13px]">{t('chat.revert.cleanCount', { count: result?.clean ?? 0 })}</p>}
          <div className="mt-2 flex flex-wrap gap-2">
            {(result?.clean ?? 0) > 0 && (
              <button type="button" className={btn} onClick={() => apply({ skip_conflicts: true })} data-testid="revert-skip">{t('chat.revert.skipConflicts')}</button>
            )}
            <button type="button" className={btn} onClick={() => apply({ force: true })} data-testid="revert-force">{t('chat.revert.force')}</button>
            <button type="button" className={btn} onClick={cancel}>{t('chat.revert.cancel')}</button>
          </div>
        </>
      )}

      {!error && (status === 'restored' || status === 'partial' || status === 'failed') && (
        <>
          <p className="text-[13px]" data-testid="revert-done">
            {t('chat.revert.done', { count: result?.restored?.length ?? 0 })}
          </p>
          {(result?.failed?.length ?? 0) > 0 && (
            <p className="text-[13px]">{t('chat.revert.partial', { reasons: (result?.failed ?? []).map((f) => f.reason).join(', ') })}</p>
          )}
          {(result?.skipped_unrecorded ?? 0) > 0 && (
            <p className="text-[13px]" data-testid="revert-unrecorded">{t('chat.revert.unrecorded', { count: result?.skipped_unrecorded ?? 0 })}</p>
          )}
          <p className="text-[12px] text-[var(--text-dim)]">{t('chat.revert.undoable')}</p>
        </>
      )}
    </div>
  );
}
