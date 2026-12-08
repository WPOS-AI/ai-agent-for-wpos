import * as React from 'react';
import { Star, X, ExternalLink } from 'lucide-react';
import { useChat } from '../../context/ChatContext';
import { cn } from '../../utils/cn';
import { useT } from '../../i18n/react';
import { arrowKeyStep, getDirection } from '../../utils/direction';
import { feedbackApi, type FeedbackPrompt } from '../../services/feedbackApi';
import { clearFeedbackPrompt, useFeedbackPrompt } from '../../hooks/useFeedbackPrompt';

/*
 * "How did we do?" card shown after WPOS delivers something substantial
 * (a page, a site, a redesign, a content batch).
 *
 * One card at a time (useFeedbackPrompt). Nothing here may block the chat: an
 * API failure shows inline and leaves the card usable. Clickable parts are
 * role="button" divs: WP admin's `button { background: none !important }`
 * reset would strip a real button's fill.
 */

const AUTO_HIDE_MS = 8000;

type Phase =
  | { kind: 'ask' }
  | { kind: 'confirmOptOut' }
  | { kind: 'done'; rating: number; status: string }
  | { kind: 'optedOut' };

function onActivate(fn: () => void) {
  return {
    role: 'button' as const,
    tabIndex: 0,
    onClick: fn,
    onKeyDown: (e: React.KeyboardEvent) => {
      if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); fn(); }
    },
  };
}

function StarRating({ value, onChange, disabled }: { value: number; onChange: (n: number) => void; disabled?: boolean }) {
  const { t } = useT();
  const groupRef = React.useRef<HTMLDivElement>(null);
  const [hover, setHover] = React.useState(0);
  const shown = hover || value;

  const move = (to: number) => {
    const next = Math.min(5, Math.max(1, to));
    onChange(next);
    // Focus now (the star already exists; tabIndex catches up on re-render) so
    // fast key repeats keep stepping from the star the user is actually on.
    groupRef.current?.querySelector<HTMLElement>(`[data-star="${next}"]`)?.focus();
  };

  const onKeyDown = (e: React.KeyboardEvent, n: number) => {
    if (disabled) return;
    const step = arrowKeyStep(e.key, getDirection(groupRef.current));
    if (step) { e.preventDefault(); move(n + step); return; }
    if (e.key === 'ArrowUp') { e.preventDefault(); move(n + 1); }
    else if (e.key === 'ArrowDown') { e.preventDefault(); move(n - 1); }
    else if (e.key === 'Home') { e.preventDefault(); move(1); }
    else if (e.key === 'End') { e.preventDefault(); move(5); }
    else if (e.key === ' ' || e.key === 'Enter') { e.preventDefault(); onChange(n); }
  };

  return (
    <div
      ref={groupRef}
      role="radiogroup"
      aria-label={t('feedback.ratingLabel')}
      className="flex shrink-0 items-center gap-0.5"
      onMouseLeave={() => setHover(0)}
    >
      {[1, 2, 3, 4, 5].map((n) => {
        const checked = value === n;
        return (
          <span
            key={n}
            role="radio"
            aria-checked={checked}
            aria-label={t('feedback.star', { n })}
            aria-disabled={disabled || undefined}
            data-star={n}
            // Roving tabindex: the checked star (or the first, when none) is the tab stop.
            tabIndex={checked || (!value && n === 1) ? 0 : -1}
            onClick={() => { if (!disabled) onChange(n); }}
            onMouseEnter={() => { if (!disabled) setHover(n); }}
            onKeyDown={(e) => onKeyDown(e, n)}
            className="cursor-pointer rounded-[6px] p-[3px] focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-[var(--ring-neutral,currentColor)]"
          >
            <Star
              aria-hidden
              size={15}
              strokeWidth={1.6}
              className={cn(
                'transition-all duration-100',
                n <= shown ? 'fill-amber-400 text-amber-400' : 'text-[var(--text-muted)]',
              )}
            />
          </span>
        );
      })}
    </div>
  );
}

function FeedbackCardBody({ prompt }: { prompt: FeedbackPrompt }) {
  const { t } = useT();
  const [phase, setPhase] = React.useState<Phase>({ kind: 'ask' });
  const [rating, setRating] = React.useState(0);
  const [comment, setComment] = React.useState('');
  const [busy, setBusy] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);

  // Thank-you states tidy themselves away.
  React.useEffect(() => {
    if (phase.kind !== 'done' && phase.kind !== 'optedOut') return;
    const id = window.setTimeout(() => clearFeedbackPrompt(prompt.deliverableId), AUTO_HIDE_MS);
    return () => window.clearTimeout(id);
  }, [phase.kind, prompt.deliverableId]);

  const submit = async () => {
    if (busy) return;
    if (rating < 1) { setError(t('feedback.ratingRequired')); return; }
    setBusy(true);
    setError(null);
    try {
      const res = await feedbackApi.respond(prompt.deliverableId, rating, comment);
      setPhase({ kind: 'done', rating, status: res?.status ?? (rating === 5 ? 'satisfied' : 'pending') });
    } catch (e) {
      setError((e as Error)?.message || t('feedback.error'));
    } finally {
      setBusy(false);
    }
  };

  const notNow = async () => {
    if (busy) return;
    setBusy(true);
    // Closing without a rating counts as unanswered on the backend. If that
    // call fails the card still closes: the user's wish is honoured and the
    // backend simply asks again later.
    try { await feedbackApi.dismiss(prompt.deliverableId); } catch (_) { /* ignore */ }
    clearFeedbackPrompt(prompt.deliverableId);
  };

  const optOut = async () => {
    if (busy) return;
    setBusy(true);
    setError(null);
    try {
      await feedbackApi.optOut();
      setPhase({ kind: 'optedOut' });
    } catch (e) {
      setError((e as Error)?.message || t('feedback.error'));
      setPhase({ kind: 'ask' });
    } finally {
      setBusy(false);
    }
  };

  const isFollowUp = prompt.promptNumber > 1;

  return (
    <div
      role="region"
      aria-label={t('feedback.title')}
      data-testid="feedback-card"
      className="relative mb-3 w-full rounded-[12px] border border-[var(--border-composer)] bg-[var(--surface-composer)] px-3 py-2.5"
      style={{ fontFamily: 'var(--font-geist)' }}
    >
      {phase.kind === 'ask' || phase.kind === 'confirmOptOut' ? (
        <div
          {...onActivate(() => { void notNow(); })}
          aria-label={t('feedback.close')}
          className="absolute end-2 top-2 flex h-5 w-5 cursor-pointer items-center justify-center rounded-full text-[var(--text-muted)] transition-colors hover:bg-[var(--surface-hover)] focus-visible:outline-none focus-visible:ring-1"
        >
          <X size={12} aria-hidden />
        </div>
      ) : null}

      {phase.kind === 'done' && (
        <div role="status" className="text-[13px] leading-[1.4] text-[var(--text-body)]">
          {phase.rating === 5
            ? t('feedback.thanks5')
            : phase.status === 'gave_up'
              ? t('feedback.thanksFinal')
              : t('feedback.thanksLow')}
        </div>
      )}

      {phase.kind === 'optedOut' && (
        <div role="status" className="text-[13px] leading-[1.4] text-[var(--text-body)]">
          {t('feedback.optedOut')}
        </div>
      )}

      {(phase.kind === 'ask' || phase.kind === 'confirmOptOut') && (
        <>
          <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1.5 pe-6">
            <div className="min-w-0">
              <div className="text-[13px] font-semibold leading-[1.3] text-[var(--text-body)]">{t('feedback.title')}</div>
              <div className="mt-px truncate text-[12px] leading-[1.4] text-[var(--text-muted)]">
                {t('feedback.deliverable', { title: prompt.title })}
                {prompt.url ? (
                  <>
                    {' '}
                    <a
                      href={prompt.url}
                      target="_blank"
                      rel="noopener noreferrer"
                      className="inline-flex items-center gap-1 text-[var(--text-body)] hover:underline underline-offset-2"
                    >
                      {t('feedback.viewIt')}
                      <ExternalLink size={10} aria-hidden />
                    </a>
                  </>
                ) : null}
              </div>
            </div>
            <StarRating value={rating} onChange={(n) => { setRating(n); setError(null); }} disabled={busy} />
          </div>

          {isFollowUp && prompt.previousRating ? (
            <div data-testid="feedback-followup" className="mt-2 rounded-[10px] bg-[var(--surface-hover)] px-3 py-2 text-[12px] leading-[1.45] text-[var(--text-body)]">
              <div>{t('feedback.followUp.last', { rating: prompt.previousRating })}</div>
              {prompt.previousComment ? (
                <div className="mt-0.5 text-[var(--text-muted)]">“{prompt.previousComment}”</div>
              ) : null}
              {prompt.changeSummary ? (
                <div className="mt-1">{t('feedback.followUp.changed', { summary: prompt.changeSummary })}</div>
              ) : null}
            </div>
          ) : null}

          <label className="sr-only" htmlFor={`fb-comment-${prompt.deliverableId}`}>
            {t('feedback.commentLabel')}
          </label>
          <textarea
            id={`fb-comment-${prompt.deliverableId}`}
            value={comment}
            maxLength={2000}
            rows={1}
            disabled={busy}
            onChange={(e) => setComment(e.target.value)}
            placeholder={t('feedback.commentPlaceholder')}
            className="mt-2.5 min-h-[34px] w-full resize-y rounded-[8px] border border-[var(--border-composer)] bg-transparent px-2.5 py-1.5 text-[12.5px] leading-[1.4] text-[var(--text-body)] transition-colors placeholder:text-[var(--text-muted)] hover:border-[var(--text-muted)] focus-visible:border-[var(--text-muted)] focus-visible:outline-none"
          />

          {error ? (
            <div role="alert" className="mt-2 text-[13px] leading-[1.4] text-red-600 dark:text-red-400">{error}</div>
          ) : null}

          {phase.kind === 'confirmOptOut' ? (
            <div className="mt-3 rounded-[10px] bg-[var(--surface-hover)] px-3 py-2 text-[13px] text-[var(--text-body)]">
              <div>{t('feedback.dontAskConfirm')}</div>
              <div className="mt-2 flex items-center gap-3">
                <div
                  {...onActivate(() => { void optOut(); })}
                  aria-disabled={busy || undefined}
                  className="cursor-pointer font-semibold underline underline-offset-2 focus-visible:outline-none focus-visible:ring-1"
                >
                  {t('feedback.dontAskYes')}
                </div>
                <div
                  {...onActivate(() => setPhase({ kind: 'ask' }))}
                  className="cursor-pointer text-[var(--text-muted)] underline underline-offset-2 focus-visible:outline-none focus-visible:ring-1"
                >
                  {t('feedback.dontAskCancel')}
                </div>
              </div>
            </div>
          ) : (
            <div className="mt-2.5 flex flex-wrap items-center gap-1.5">
              <div
                {...onActivate(() => { void submit(); })}
                aria-disabled={busy || undefined}
                className={cn(
                  'cursor-pointer rounded-md bg-[var(--text-body)] px-3.5 py-1 text-[12px] font-semibold text-[var(--surface-composer)] transition-opacity hover:opacity-90 focus-visible:outline-none focus-visible:ring-2',
                  busy && 'opacity-60',
                )}
              >
                {busy ? t('feedback.submitting') : t('feedback.submit')}
              </div>
              <div
                {...onActivate(() => { void notNow(); })}
                aria-disabled={busy || undefined}
                className="cursor-pointer rounded-md px-2.5 py-1 text-[12px] text-[var(--text-muted)] transition-colors hover:bg-[var(--surface-hover)] hover:text-[var(--text-body)] focus-visible:outline-none focus-visible:ring-1"
              >
                {t('feedback.notNow')}
              </div>
              <div
                {...onActivate(() => setPhase({ kind: 'confirmOptOut' }))}
                className="ms-auto cursor-pointer text-[11px] text-[var(--text-muted)] opacity-80 transition-opacity hover:underline hover:opacity-100 underline-offset-2 focus-visible:outline-none focus-visible:ring-1"
              >
                {t('feedback.dontAsk')}
              </div>
            </div>
          )}
        </>
      )}
    </div>
  );
}

export function FeedbackCard() {
  const { connectionStatus } = useChat();
  const prompt = useFeedbackPrompt(connectionStatus === 'connected');
  if (!prompt) return null;
  // Keyed so a new deliverable starts from a clean form.
  return <FeedbackCardBody key={prompt.deliverableId + ':' + prompt.promptNumber} prompt={prompt} />;
}
