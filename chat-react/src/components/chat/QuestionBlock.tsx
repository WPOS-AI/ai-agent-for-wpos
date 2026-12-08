import * as React from 'react';
import { createPortal } from 'react-dom';
import { Check, ChevronLeft, ChevronRight, ChevronDown } from 'lucide-react';
import { cn } from '../../utils/cn';
import { questionPresenceBus } from '../../services/questionPresenceBus';
import { isQuestionDismissed, markQuestionDismissed } from '../../utils/dismissedQuestions';
import { useT } from '../../i18n/react';
import { useImageSourceIntercept } from './useImageSourceIntercept';

export interface QuestionOption {
  label: string;
  description?: string;
}

export interface Question {
  question: string;
  header?: string;
  options: QuestionOption[];
  multiSelect?: boolean;
}

interface QuestionBlockProps {
  questions: Question[];
  onSubmit: (answers: Record<string, string | string[]>) => void;
  // True when the underlying tool already has a terminal result — the question
  // was answered in a prior turn (persisted in message history). Mounts the
  // block straight into its answered recap instead of a live, expandable
  // question, so navigating away and back doesn't re-open an answered question.
  answered?: boolean;
  // The tool's result string, used to reconstruct the Q&A recap when `answered`
  // is true but the local answer state was lost on remount.
  answeredResult?: string;
  // Stable identity for this question across page loads, so closing it with ✕
  // stays closed after a refresh (see utils/dismissedQuestions).
  persistKey?: string;
  // Opens the Connectors panel on the Shutterstock row (image-source question).
  onConnectShutterstock?: () => void;
}

// The free-text option. The AskUserQuestion tool always offers one (labelled
// "Other"); designs also use "Something else". Selecting it reveals a text
// field whose value replaces the literal label in the submitted answer.
// Loose start-anchored match so variants like "Other (specify)" or
// "Something else..." are still recognised — checked against label OR the
// displayed description.
const OTHER_LABEL_RE = /^\s*(other|something else)\b/i;
const SOMETHING_ELSE_LABEL = 'Something else';
const isOtherOption = (o: QuestionOption): boolean =>
  OTHER_LABEL_RE.test((o.label || '').trim()) || OTHER_LABEL_RE.test((o.description || '').trim());
const findOtherIdx = (q: Question): number => q.options.findIndex(isOtherOption);

// A listed option that asks the user to TYPE something as part of picking it —
// "Address: privacy@ (type the full address below)", "Enter your email",
// "I'll describe it", "Custom (please specify)". These used to render as a
// plain checkbox with nowhere to type, so the user typed into "Something
// else" and then ticked this option (as its label told them to) — which
// deselected "Something else" and silently dropped the typed text: the agent
// got only this option's label. Such options now get their own inline field
// when selected, and the typed text travels WITH the label.
const INVITES_TYPING_RES: RegExp[] = [
  // Parenthetical instruction: "(type the full address below)", "(please specify)".
  /\([^)]*\b(?:type|enter|paste|fill in|specify|write)\b[^)]*\)/i,
  // "Enter your email", "type it in", "write my own", "paste here".
  /\b(?:type|enter|paste|write|fill in)\s+(?:it|in|out|your|my|below|here)\b/i,
  // "type the full address below".
  /\b(?:type|enter|paste|write|fill in|specify)\b[^.]*\bbelow\b/i,
  // "I'll describe it", "Let me type it".
  /\b(?:i'?ll|i will|let me)\s+(?:describe|type|write|specify|enter|explain|provide|paste)\b/i,
  /\bspecify\b/i,
];
export const optionInvitesTyping = (o: QuestionOption): boolean =>
  INVITES_TYPING_RES.some((re) => re.test(o.label || '') || re.test(o.description || ''));
const noteKey = (step: number, idx: number): string => `${step}:${idx}`;

// Shown in the recap for a question the user handed to the agent via "Auto
// answer" — a question with no visible row would just read as unanswered.
// A catalog key, translated where the recap is built.
const AUTO_ANSWER_LABEL = 'chat.question.leftToAgent';

// What an option row shows. The appended "Something else" keeps its English
// label as data (OTHER_LABEL_RE and the submitted answer key off it) and is
// only translated for display.
const optionText = (o: QuestionOption, t: (key: string) => string): string =>
  o.description || (o.label === SOMETHING_ELSE_LABEL ? t('chat.question.somethingElse') : o.label);

export function QuestionBlock({ questions: rawQuestions, onSubmit, answered = false, answeredResult, persistKey, onConnectShutterstock }: QuestionBlockProps) {
  const { t } = useT();
  // "Image source" question: Shutterstock picker, web-image disclaimer, saved
  // preference. Inert (active=false, questions unchanged) for every other question.
  const imageSource = useImageSourceIntercept({ questions: rawQuestions, answered, onConnect: onConnectShutterstock });
  const questions = imageSource.questions;
  const [currentStep, setCurrentStep] = React.useState(0);
  const [answers, setAnswers] = React.useState<Record<number, number[]>>({});
  // Seed `isSubmitted` from `answered` so a question whose tool already carries
  // a result mounts directly into its recap — fixes the answered question
  // re-opening after switching tasks and returning.
  const [isSubmitted, setIsSubmitted] = React.useState(answered);
  const [dismissed, setDismissed] = React.useState(() => isQuestionDismissed(persistKey));
  // Per-step free-text answers for the "Something else" option.
  const [otherText, setOtherText] = React.useState<Record<number, string>>({});
  // Per-option typed details for listed options that invite typing (see
  // optionInvitesTyping), keyed `${step}:${optionIdx}` so each question keeps
  // its own text while paging Next/back.
  const [optionNotes, setOptionNotes] = React.useState<Record<string, string>>({});
  // Which STEPS the user handed to the agent via "Auto answer". Deliberately
  // per-question, not a batch-wide flag: auto-answering question 2 must leave
  // questions 1 and 3 to the user to answer themselves.
  const [autoSteps, setAutoSteps] = React.useState<Record<number, boolean>>({});
  // Collapse state for the post-submit Q&A recap card (chevron toggle).
  // Default collapsed: once the user submits, the answers fold away to the
  // "Your answers" header line; click the chevron to expand.
  const [recapCollapsed, setRecapCollapsed] = React.useState(true);
  // Collapse/expand state for the live question pill (Tasks-panel parity).
  // Starts expanded so the question is immediately answerable; collapses to a
  // dim "Questions for you" pill like the Tasks row.
  const [open, setOpen] = React.useState(true);

  /* Another panel above the composer (today: the annotations strip) asking
     for the room. Folding to the pill keeps the question available without
     two stacked panels pushing the message box down the screen.

     A plain subscription, deliberately, not useSyncExternalStore: this
     component mounts once per question in the transcript, and the snapshot
     machinery ran on every one of their renders for a signal that fires
     approximately never. It was enough to push this file's heaviest tests
     past their 5s timeout under full-suite load. Nothing here needs a
     render-consistent value; it needs a callback. */
  React.useEffect(() => questionPresenceBus.subscribeCollapse(() => setOpen(false)), []);

  const [hoveredIdx, setHoveredIdx] = React.useState<number | null>(null);
  // The ACTIVE question pill renders into the input-stack slot (above the chat
  // input) via a portal, so it floats with the notifications/Tasks stack. The
  // post-answer recap (isSubmitted/dismissed branch below) stays inline in the
  // chat where the question was asked. Falls back to inline if the slot's gone.
  const [questionSlot, setQuestionSlot] = React.useState<HTMLElement | null>(null);
  React.useEffect(() => { setQuestionSlot(document.getElementById('wpc-question-slot')); }, []);
  // While this question is still active (not yet answered/dismissed), register
  // presence so surfaces near the input (Tasks panel) know a question is pending.
  const isActive = !(isSubmitted || dismissed);
  React.useEffect(() => {
    if (!isActive) return;
    return questionPresenceBus.register();
  }, [isActive]);

  // Guarantee every question offers a free-text "Something else" — the
  // AskUserQuestion harness always lets users pick "Other", so if the agent
  // didn't include one we append it. (Deduped: skipped when one already
  // exists.) All logic below runs off these normalized questions.
  const effectiveQuestions = React.useMemo(
    () =>
      questions.map((q) =>
        q.options.some(isOtherOption)
          ? q
          : { ...q, options: [...q.options, { label: SOMETHING_ELSE_LABEL }] },
      ),
    [questions],
  );

  const currentQuestion = effectiveQuestions[currentStep];
  const isLastStep = currentStep === effectiveQuestions.length - 1;
  const otherIdx = findOtherIdx(currentQuestion);

  const handleOptionClick = (optionIndex: number) => {
    const oIdx = findOtherIdx(currentQuestion);
    // Answering a question the user had already auto-answered takes it back
    // from the agent — paging back to it and picking an option is how you
    // change your mind.
    setAutoSteps((prev) => {
      if (!prev[currentStep]) return prev;
      const next = { ...prev };
      delete next[currentStep];
      return next;
    });
    // Picking an option that asks for typed input AFTER typing into "Something
    // else" (the reported flow: type the address, then tick "Address: …
    // (type the full address below)") carries the typed text over instead of
    // dropping it along with the "Something else" selection.
    const wasSelected = (answers[currentStep] || []).includes(optionIndex);
    const opt = currentQuestion.options[optionIndex];
    if (!wasSelected && optionIndex !== oIdx && opt && optionInvitesTyping(opt)) {
      const typed = (otherText[currentStep] || '').trim();
      const key = noteKey(currentStep, optionIndex);
      if (typed && !(optionNotes[key] || '').trim()) {
        setOptionNotes((prev) => ({ ...prev, [key]: typed }));
      }
    }
    setAnswers((prev) => {
      let currentAnswers = prev[currentStep] || [];
      if (currentQuestion.multiSelect) {
        if (currentAnswers.includes(optionIndex)) {
          return { ...prev, [currentStep]: currentAnswers.filter((idx) => idx !== optionIndex) };
        }
        currentAnswers = [...currentAnswers, optionIndex];
        // Picking a predefined option clears the in-progress custom answer, and
        // picking the custom option clears the predefined ones — they're mutually
        // exclusive, so the user can switch back from "Type your answer" to a
        // listed option (or vice-versa) in a single click.
        if (oIdx >= 0) {
          currentAnswers = optionIndex === oIdx
            ? [oIdx]
            : currentAnswers.filter((idx) => idx !== oIdx);
        }
        return { ...prev, [currentStep]: currentAnswers };
      }
      // Single-select: clicking the already-selected option clears it instead
      // of being a no-op — otherwise there's no way back to "nothing selected"
      // once any option has been picked (kanban: checkbox can't be unchecked).
      return { ...prev, [currentStep]: currentAnswers.includes(optionIndex) ? [] : [optionIndex] };
    });
  };

  // Resolve an option index to its answer value. For the free-text
  // "Something else" option, the user's typed text replaces the label.
  const valueForOption = (q: Question, qIdx: number, idx: number): string => {
    if (idx === findOtherIdx(q)) {
      const typed = (otherText[qIdx] || '').trim();
      if (typed) return typed;
    }
    const label = q.options[idx]?.label || '';
    // An option that invited typing sends its label WITH what was typed, so
    // the agent gets "Address: privacy@ … — privacy@example.com", not the
    // bare label.
    const note = (optionNotes[noteKey(qIdx, idx)] || '').trim();
    if (note && q.options[idx] && optionInvitesTyping(q.options[idx])) {
      return label ? `${label} — ${note}` : note;
    }
    return label;
  };

  const canProceed = () => {
    const sel = answers[currentStep] || [];
    if (!sel.length) return false;
    // "Something else" needs a non-empty custom answer before proceeding.
    if (otherIdx >= 0 && sel.includes(otherIdx) && !(otherText[currentStep] || '').trim()) {
      return false;
    }
    return true;
  };

  /**
   * The payload handed to `onSubmit`: one entry per question the user answered
   * themselves, plus `_auto` — the LIST of questions the agent should decide.
   *
   * `_auto` used to be the string 'true', a batch-wide "you pick everything"
   * flag, so auto-answering one question threw away the answers the user had
   * already given for its siblings. It now names only the questions actually
   * handed over: auto-answered steps, plus any step paged past without an
   * answer (the forward chevron isn't answer-gated).
   *
   * `autoOverride` lets a caller submit with a step marked auto in the same
   * click that marks it — React state updates aren't visible until re-render.
   */
  const buildAnswerPayload = (
    autoOverride?: Record<number, boolean>,
  ): Record<string, string | string[]> => {
    const auto = autoOverride || autoSteps;
    const payload: Record<string, string | string[]> = {};
    const autoKeys: string[] = [];
    effectiveQuestions.forEach((q, qIdx) => {
      const key = q.header || `question_${qIdx}`;
      const selected = auto[qIdx] ? [] : answers[qIdx] || [];
      const values = selected.map((idx) => valueForOption(q, qIdx, idx)).filter(Boolean);
      if (!values.length) { autoKeys.push(key); return; }
      payload[key] = q.multiSelect ? values : values[0];
    });
    if (autoKeys.length) payload._auto = autoKeys;
    return payload;
  };

  // Every submit goes through here. For the image-source question the answer
  // first passes the picker / disclaimer; a null result means "send nothing"
  // (cancelled), so the question stays open. Other questions submit synchronously.
  const autoAnsweredRef = React.useRef(false);
  const submitPayload = async (payload: Record<string, string | string[]>) => {
    if (imageSource.active) {
      // Saving "always use this source" mid-submit must not trigger the auto-answer too.
      autoAnsweredRef.current = true;
      const final = await imageSource.intercept(payload);
      if (!final) { autoAnsweredRef.current = false; return; }
      setIsSubmitted(true);
      onSubmit(final);
      return;
    }
    setIsSubmitted(true);
    onSubmit(payload);
  };

  // A saved "always use this source" answers the image-source question itself.
  React.useEffect(() => {
    if (!imageSource.autoLabel || autoAnsweredRef.current || isSubmitted) return;
    autoAnsweredRef.current = true;
    const key = rawQuestions[0].header || 'Image source';
    void imageSource.intercept({ [key]: imageSource.autoLabel }).then((final) => {
      if (final) { setIsSubmitted(true); onSubmit(final); } else { autoAnsweredRef.current = false; }
    });
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [imageSource.autoLabel]);

  const handleNext = () => {
    if (!canProceed()) return;
    if (isLastStep) {
      void submitPayload(buildAnswerPayload());
    } else {
      setCurrentStep((s) => s + 1);
    }
  };

  const handleBack = () => {
    setCurrentStep((s) => Math.max(0, s - 1));
  };

  // Pager forward — pure navigation between questions, NOT submission. Unlike
  // handleNext (which is answer-gated via canProceed and submits on the last
  // step), the forward chevron just advances the displayed question so the
  // user can page back and forth freely. Answers persist per step.
  const handleForward = () => {
    setCurrentStep((s) => Math.min(effectiveQuestions.length - 1, s + 1));
  };

  // Auto answer — hands the CURRENT question to the agent and nothing else.
  // On any question but the last it just advances the pager, so the rest of the
  // batch is still the user's to answer; only on the last question does it
  // submit. (It used to submit the whole batch flagged `_auto: 'true'`, which
  // made one click auto-answer every question — the bug this replaces.)
  const handleAutoAnswer = () => {
    const step = currentStep;
    const nextAuto = { ...autoSteps, [step]: true };
    setAutoSteps(nextAuto);
    // Anything picked for this step is dropped — the agent's choice replaces it.
    setAnswers((prev) => { const next = { ...prev }; delete next[step]; return next; });
    setOtherText((prev) => { const next = { ...prev }; delete next[step]; return next; });
    setOptionNotes((prev) => {
      const next = { ...prev };
      for (const k of Object.keys(next)) if (k.startsWith(`${step}:`)) delete next[k];
      return next;
    });
    if (!isLastStep) {
      setCurrentStep((s) => s + 1);
      return;
    }
    void submitPayload(buildAnswerPayload(nextAuto));
  };

  const handleClose = () => {
    markQuestionDismissed(persistKey);
    setDismissed(true);
  };

  // ---------------------------------------------------------------------------
  // Inline Q&A recap — rendered after submit so the answered questions stay
  // visible in the chat history. Each question (muted) sits above its answer
  // (bright/bold), in a dark card using the project's UI colors (the layout
  // from image copy 6, recolored to our theme — no green/accent tint).
  // ---------------------------------------------------------------------------
  if (isSubmitted || dismissed) {
    // Recap pairs from the LOCAL answer state (the user just answered in this
    // session). When the block was remounted as already-`answered` (e.g. after
    // switching tasks), local state is empty — fall back to reconstructing the
    // pairs from the persisted tool result so the real answers still show.
    // Walked in question order (not answer-insertion order) so an auto-answered
    // question keeps its place in the recap instead of vanishing — the user
    // needs to see WHICH ones they left to the agent.
    let qaPairs = effectiveQuestions
      .map((q, qIdx) => {
        const question = q.question || q.header || t('chat.question.questionN', { n: qIdx + 1 });
        if (autoSteps[qIdx]) return { question, answer: t(AUTO_ANSWER_LABEL) };
        const values = (answers[qIdx] || []).map((idx) => valueForOption(q, qIdx, idx)).filter(Boolean);
        return values.length ? { question, answer: values.join(', ') } : null;
      })
      .filter((qa): qa is { question: string; answer: string } => qa !== null);

    if (qaPairs.length === 0 && answeredResult) {
      // The tool result echoes the answer payload keyed by `q.header ||
      // question_N` (see buildAnswerPayload). Parse leniently and match keys
      // back to the questions; never throw on an unexpected format.
      try {
        const parsed = JSON.parse(answeredResult);
        if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
          const autoKeys: string[] = Array.isArray((parsed as Record<string, unknown>)._auto)
            ? ((parsed as Record<string, unknown>)._auto as unknown[]).map(String)
            : [];
          qaPairs = effectiveQuestions
            .map((q, qIdx) => {
              const key = q.header || `question_${qIdx}`;
              if (autoKeys.includes(key)) {
                return { question: q.question || q.header || t('chat.question.questionN', { n: qIdx + 1 }), answer: t(AUTO_ANSWER_LABEL) };
              }
              const raw = (parsed as Record<string, unknown>)[key];
              if (raw == null) return null;
              const answer = Array.isArray(raw) ? raw.join(', ') : String(raw);
              return answer ? { question: q.question || q.header || t('chat.question.questionN', { n: qIdx + 1 }), answer } : null;
            })
            .filter((qa): qa is { question: string; answer: string } => qa !== null);
        }
      } catch { /* non-JSON result → fall through to the generic note */ }
    }

    const FONT = 'var(--font-geist, Geist, Inter, system-ui, sans-serif)';
    const card: React.CSSProperties = {
      background: 'var(--surface-composer)',
      border: '1px solid var(--border-composer)',
      borderRadius: 14,
      fontFamily: FONT,
    };

    // Dismissed, or auto-answered with no explicit picks → one-line note.
    if (qaPairs.length === 0) {
      return (
        <div className="my-3" style={{ ...card, padding: '16px 20px' }}>
          <p style={{ margin: 0, fontSize: 14, fontWeight: 500, color: '#797979', lineHeight: '20px' }}>
            {dismissed && !isSubmitted ? t('chat.question.dismissed') : t('chat.question.answerSubmitted')}
          </p>
        </div>
      );
    }

    return (
      <div className="my-4" style={card}>
        {/* Header — clickable row carrying the collapse/expand chevron. The
            chevron points down when expanded and rotates to point right when
            collapsed (folds the answers away to a single header line). */}
        <button
          type="button"
          onClick={() => setRecapCollapsed((c) => !c)}
          aria-expanded={!recapCollapsed}
          className="w-full flex items-center justify-between bg-transparent border-0 cursor-pointer"
          style={{ padding: '14px 20px', fontFamily: FONT, textAlign: 'start' }}
        >
          <span style={{ fontSize: 14, fontWeight: 500, color: 'var(--text-muted)', lineHeight: '20px' }}>
            {t('chat.question.yourAnswers')}
          </span>
          {/* Chevron convention matches the rest of the app (CollapsibleError,
              ThinkingBlock, InlineTaskCard): a down chevron (⌄) when collapsed
              = "expand me", flipping 180° to point up (⌃) when expanded =
              "collapse me". The previous rotate(-90deg)→right (›) scheme was
              the odd one out and read as a broken/never-opening accordion. */}
          <ChevronDown
            size={16}
            strokeWidth={2}
            style={{
              flex: 'none',
              color: '#797979',
              transform: recapCollapsed ? 'rotate(0deg)' : 'rotate(180deg)',
              transition: 'transform 160ms ease-out',
            }}
          />
        </button>

        {/* Body — the Q&A pairs. Hidden when collapsed. The header's 14px
            bottom padding plus this block's lack of top padding leaves a clean
            gap between the chevron row and the first question. */}
        {!recapCollapsed && (
          <div
            style={{
              display: 'flex',
              flexDirection: 'column',
              gap: 16,
              padding: '0 24px 20px',
            }}
          >
            {qaPairs.map((qa, i) => (
              <div key={i}>
                {/* Question — muted G2-DM */}
                <div style={{ fontSize: 14, fontWeight: 500, color: 'var(--text-muted)', lineHeight: '20px', marginBottom: 6 }}>
                  {qa.question}
                </div>
                {/* Answer — bright G3-DM, bold */}
                <div style={{ fontSize: 15, fontWeight: 600, color: 'var(--text-body)', lineHeight: '22px' }}>
                  {qa.answer}
                </div>
              </div>
            ))}
          </div>
        )}
      </div>
    );
  }

  // ---------------------------------------------------------------------------
  // Live question — collapsible pill matching the Tasks panel (NotificationStack
  // TasksBlock): collapsed it's a dim "Questions for you" row; expanded it
  // reveals the current question, its options, and the footer (pager + Auto
  // answer + Next/Submit). Rendered inline in the stack above the chat input —
  // NOT a portaled overlay anymore.
  // ---------------------------------------------------------------------------
  const FONT = 'var(--font-geist, Geist, Inter, system-ui, sans-serif)';
  const selected = answers[currentStep] || [];
  const total = effectiveQuestions.length;
  const proceed = canProceed();
  // This question was handed to the agent and the user paged back to it.
  const currentIsAuto = !!autoSteps[currentStep];
  const headFg = open ? '#9F9F9F' : '#575757';

  const pill = (
    /* Relative wrapper so the below-skirt isn't clipped by the card's
       overflow:hidden — matches the per-item skirt under the notification /
       Tasks stack so scrolled message text can't bleed in the gap below. */
    <div style={{ position: 'relative' }}>
    <div style={{ backgroundColor: 'var(--surface-composer)', borderRadius: 14, border: '1px solid var(--border-composer)', boxSizing: 'border-box', overflow: 'hidden', fontFamily: FONT }}>
      {/* Header pill — click toggles expand (Tasks-panel parity). Opening
          says so out loud: the pickers above the composer share this space,
          and they already fold the question away when THEY open. Without the
          mirror the rule only ran one way, and the second panel to open was
          the one that lost. */}
      <button
        type="button"
        data-styled
        onClick={() => {
          const next = !open;
          setOpen(next);
          if (next) questionPresenceBus.announceExpand();
        }}
        className="ewb-question-pill group flex items-center justify-between w-full"
        style={{ backgroundColor: 'var(--surface-composer)', height: 44, padding: '0 20px', border: 'none', boxSizing: 'border-box', outline: 'none', cursor: 'pointer' }}
      >
        <div className="flex items-center min-w-0" style={{ gap: 6 }}>
          {/* help-circle icon — follows the header colour via currentColor */}
          <span style={{ color: headFg, display: 'inline-flex' }}>
            <svg width="15" height="15" viewBox="0 0 16 16" fill="none" aria-hidden>
              <circle cx="8" cy="8" r="6.25" stroke="currentColor" strokeWidth="1.4" />
              <path d="M6.3 6.2c0-.93.76-1.6 1.7-1.6s1.7.67 1.7 1.5c0 .8-.5 1.15-1.1 1.5-.5.3-.6.55-.6 1.05" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" />
              <circle cx="8" cy="11.2" r="0.8" fill="currentColor" />
            </svg>
          </span>
          <span style={{ fontFamily: FONT, fontSize: 14, lineHeight: '18px', fontWeight: 500, color: headFg }}>{t('chat.question.questionsForYou')}</span>
        </div>
        <div className="flex items-center" style={{ flexShrink: 0, gap: 10 }}>
          {/* Dismiss (X) — closes the question without answering (the
              recap then reads "Question dismissed"). A span with
              role=button, not a <button>: the whole header IS a button
              (expand/collapse) and buttons can't nest. stopPropagation so
              the click doesn't also toggle the pill. Colour/hover come
              from `.ewb-question-close` in globals.css (id+class
              !important rule — beats WP admin's core button styles). */}
          <span
            role="button"
            tabIndex={0}
            aria-label={t('chat.question.dismissQuestion')}
            title={t('common.dismiss')}
            className="ewb-question-close flex items-center justify-center cursor-pointer"
            style={{ width: 16, height: 16, flexShrink: 0 }}
            onClick={(e) => { e.stopPropagation(); handleClose(); }}
            onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); e.stopPropagation(); handleClose(); } }}
          >
            <svg width="14" height="14" viewBox="0 0 16 16" fill="none" aria-hidden>
              <path d="M12 4L4 12M4 4L12 12" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round" />
            </svg>
          </span>
          <span className="flex items-center" style={{ color: headFg, flexShrink: 0 }} aria-hidden>
            <svg width="16" height="16" viewBox="0 0 16 16" fill="none">
              <path d={open ? 'M4 10L8 6L12 10' : 'M4 6L8 10L12 6'} stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round" />
            </svg>
          </span>
        </div>
      </button>

      {/* Expanded body — grid-rows 0fr→1fr smooth height animation (TasksBlock). */}
      <div className="grid" style={{ transition: 'grid-template-rows 240ms cubic-bezier(0.16, 1, 0.3, 1)', gridTemplateRows: open ? '1fr' : '0fr' }}>
        <div style={{ overflow: 'hidden' }}>
          <div style={{ padding: '4px 12px 12px' }}>
            {/* Scroll body — question text + options. The pill sits in the
                input stack, which is bottom-anchored with no height cap, so
                a paragraphs-long question (agent "answer these 8 points"
                prompts) grew the pill past the TOP of the chat area: the
                first lines were cut off and the wheel scrolled nothing
                (kanban: "long response text cannot be scrolled"). Capped
                to half the viewport so header, footer and the composer
                always stay on screen; heading + options scroll together. */}
            <div style={{ maxHeight: '50vh', overflowY: 'auto', margin: '0 -12px', padding: '0 12px' }}>
            {/* Question text */}
            <h3 style={{ fontSize: 15, fontWeight: 500, color: 'var(--text-body)', lineHeight: '20px', margin: '4px 8px 14px', fontFamily: FONT }}>
              {currentQuestion.question}
            </h3>

            {/* Paged back to a question already handed to the agent — say so,
                and say how to take it back (picking any option below does). */}
            {currentIsAuto && (
              <p style={{ margin: '-6px 8px 12px', fontSize: 13, fontWeight: 400, lineHeight: '18px', color: '#797979', fontFamily: FONT }}>
                {t('chat.question.agentWillAnswer')}
              </p>
            )}

            {/* Options — checkbox rows; >5 caps at 5 rows and scrolls. */}
            <ul className="m-0 p-0 list-none flex flex-col" style={{ gap: 4, maxHeight: currentQuestion.options.length > 5 ? 5 * 36 : undefined, overflowY: currentQuestion.options.length > 5 ? 'auto' : undefined }}>
              {currentQuestion.options.map((opt, idx) => {
                const isSelected = selected.includes(idx);
                const isHovered = hoveredIdx === idx;
                // CC7: the option row is the editable text field when "Something
                // else" is picked — in that case the inner textarea is the
                // keyboard target, so the row itself must NOT also be a
                // focusable control (it would steal/duplicate keyboard input).
                const isEditingOther = idx === otherIdx && isSelected;
                // While the user is writing a custom answer ("Type your answer…"),
                // the predefined options DIM out so it's clear the custom text is
                // the active answer — but they stay clickable: clicking one
                // switches back to it (clearing the custom answer) in a single
                // click, so the user is never trapped (kanban).
                const customActive = otherIdx >= 0 && selected.includes(otherIdx);
                const isDimmed = customActive && idx !== otherIdx && !isSelected;
                return (
                  <li
                    key={idx}
                    // CC7: make options keyboard-operable. multiSelect questions
                    // are checkboxes (each toggles independently); single-select
                    // are radios. role/aria-checked expose the state to AT, and
                    // Enter/Space fire the same handler as onClick. tabIndex=0
                    // puts them in the tab order (skipped while the row is an
                    // inline text input, which owns focus itself).
                    role={currentQuestion.multiSelect ? 'checkbox' : 'radio'}
                    aria-checked={isSelected}
                    tabIndex={isEditingOther ? -1 : 0}
                    onKeyDown={(e) => {
                      if (isEditingOther) return; // textarea handles its own keys
                      if (e.key === 'Enter' || e.key === ' ') {
                        e.preventDefault();
                        handleOptionClick(idx);
                      }
                    }}
                    onMouseEnter={() => setHoveredIdx(idx)}
                    onMouseLeave={() => setHoveredIdx((cur) => (cur === idx ? null : cur))}
                    onClick={() => handleOptionClick(idx)}
                    style={{ padding: '7px 8px', borderRadius: 8, cursor: 'pointer', opacity: isDimmed && !isHovered ? 0.4 : 1, backgroundColor: isHovered || isSelected ? 'var(--row-hover)' : 'transparent', transition: 'background-color 120ms ease-out, opacity 120ms ease-out' }}
                  >
                    <div className="w-full flex items-start text-start" style={{ gap: 12 }}>
                      <span aria-hidden style={{ flex: 'none', display: 'inline-flex', alignItems: 'center', justifyContent: 'center', width: 14, height: 14, marginTop: 3, borderRadius: 4, border: '1px solid var(--text-placeholder)', background: isSelected ? 'var(--text-placeholder)' : 'transparent', transition: 'background-color 120ms ease-out' }}>
                        {isSelected && <Check size={10} strokeWidth={3} className="text-[var(--bg-elevated)]" />}
                      </span>
                      <span className="flex-1 min-w-0">
                        {idx === otherIdx && isSelected ? (
                          <textarea
                            autoFocus
                            rows={1}
                            // Re-selecting "Something else" (after switching to a
                            // different option and back) mounts a brand-new node at
                            // the native 1-row height, even though `otherText` may
                            // already hold long/multi-line pasted text — onChange
                            // never fires for that, so the box stayed tiny and (with
                            // overflowY: auto) showed a native scrollbar instead of
                            // the full text. Sync the height to content on mount too.
                            ref={(el) => {
                              if (!el) return;
                              el.style.height = 'auto';
                              el.style.height = `${el.scrollHeight}px`;
                            }}
                            value={otherText[currentStep] || ''}
                            onChange={(e) => {
                              setOtherText((prev) => ({ ...prev, [currentStep]: e.target.value }));
                              // Auto-grow: reset then snap to content height so the
                              // field wraps onto new lines instead of scrolling —
                              // capped at ~6 lines (kanban #1003) via the maxHeight
                              // below, past which the field scrolls internally
                              // instead of pushing the popup past the viewport.
                              e.currentTarget.style.height = 'auto';
                              e.currentTarget.style.height = `${e.currentTarget.scrollHeight}px`;
                            }}
                            onClick={(e) => e.stopPropagation()}
                            onKeyDown={(e) => {
                              e.stopPropagation();
                              // Enter submits; Shift+Enter inserts a newline.
                              if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); if (proceed) handleNext(); }
                            }}
                            placeholder={t('chat.question.typeYourAnswer')}
                            style={{ display: 'block', width: '100%', background: 'transparent', border: 'none', outline: 'none', padding: 0, margin: 0, color: 'var(--text-muted)', fontFamily: FONT, fontSize: 14, fontWeight: 400, lineHeight: '20px', resize: 'none', maxHeight: 6 * 20, overflowY: 'auto', whiteSpace: 'pre-wrap', wordBreak: 'break-word' }}
                          />
                        ) : (
                          <>
                          <span style={{ display: 'block', fontFamily: FONT, fontSize: 14, fontWeight: 400, lineHeight: '20px', color: isSelected || isHovered ? 'var(--text-muted)' : 'var(--G1-DM)', transition: 'color 120ms ease-out' }}>
                            {optionText(opt, t)}
                          </span>
                          {/* Option invites typing ("… (type the full address
                              below)") → give it the field it promises. The
                              typed text is sent together with the label. */}
                          {isSelected && optionInvitesTyping(opt) && (
                            <textarea
                              autoFocus
                              rows={1}
                              aria-label={t('chat.question.detailsFor', { label: opt.label })}
                              ref={(el) => {
                                if (!el) return;
                                el.style.height = 'auto';
                                el.style.height = `${el.scrollHeight}px`;
                              }}
                              value={optionNotes[noteKey(currentStep, idx)] || ''}
                              onChange={(e) => {
                                const key = noteKey(currentStep, idx);
                                const value = e.target.value;
                                setOptionNotes((prev) => ({ ...prev, [key]: value }));
                                e.currentTarget.style.height = 'auto';
                                e.currentTarget.style.height = `${e.currentTarget.scrollHeight}px`;
                              }}
                              onClick={(e) => e.stopPropagation()}
                              onKeyDown={(e) => {
                                e.stopPropagation();
                                if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); if (proceed) handleNext(); }
                              }}
                              placeholder={t('chat.question.typeHere')}
                              style={{ display: 'block', width: '100%', marginTop: 6, background: 'transparent', border: 'none', borderBottom: '1px solid var(--border-composer)', outline: 'none', padding: '0 0 4px', color: 'var(--text-body)', fontFamily: FONT, fontSize: 14, fontWeight: 400, lineHeight: '20px', resize: 'none', maxHeight: 6 * 20, overflowY: 'auto', whiteSpace: 'pre-wrap', wordBreak: 'break-word' }}
                            />
                          )}
                          </>
                        )}
                      </span>
                    </div>
                  </li>
                );
              })}
            </ul>
            </div>

            {imageSource.footer}
            {imageSource.modals}

            {/* Separator */}
            <div aria-hidden style={{ height: 1, background: 'var(--border-composer)', margin: '12px 0 0' }} />

            {/* Footer — pager (left) + Auto answer / Next-Submit (right) */}
            {/* flexWrap: in a narrow panel the buttons drop to their own row instead of running past the card's edge,
                where overflow:hidden cut "Submit" to "Su" and the clipped part could not be clicked. */}
            <div className="flex items-center justify-between" style={{ paddingTop: 12, paddingInlineStart: 8, paddingInlineEnd: 0, flexWrap: 'wrap', rowGap: 8, columnGap: 12 }}>
              <div className="flex items-center" style={{ gap: 8, flexShrink: 0 }}>
                <button type="button" onClick={handleBack} disabled={currentStep === 0} aria-label={t('chat.question.previous')} className="bg-transparent border-0 p-0 flex items-center justify-center" style={{ width: 18, height: 18, cursor: currentStep > 0 ? 'pointer' : 'default' }}>
                  {/* Color lives on this span, NOT the <button> — the chat-root
                      `button { color: inherit !important }` reset would otherwise
                      override the inline color. The lucide SVG uses currentColor. */}
                  <span style={{ display: 'flex', color: currentStep > 0 ? 'var(--G1-DM)' : 'var(--text-placeholder)', transition: 'color 120ms ease-out' }}>
                    <ChevronLeft size={16} strokeWidth={2} />
                  </span>
                </button>
                <span style={{ fontSize: 13, fontWeight: 400, color: 'var(--text-placeholder)', lineHeight: '20px', fontFamily: FONT, whiteSpace: 'nowrap' }}>
                  {t('chat.question.position', { n: currentStep + 1, total })}
                </span>
                <button type="button" onClick={() => { if (!isLastStep) handleForward(); }} disabled={isLastStep} aria-label={t('chat.question.next')} className="bg-transparent border-0 p-0 flex items-center justify-center" style={{ width: 18, height: 18, cursor: !isLastStep ? 'pointer' : 'default' }}>
                  <span style={{ display: 'flex', color: !isLastStep ? 'var(--G1-DM)' : 'var(--text-placeholder)', transition: 'color 120ms ease-out' }}>
                    <ChevronRight size={16} strokeWidth={2} />
                  </span>
                </button>
              </div>
              <div className="flex items-center" style={{ gap: 12, flexShrink: 0, marginInlineStart: 'auto' }}>
                {/* Hands THIS question to the agent, then moves to the next one;
                    on the last question it submits the batch.
                    Click-only by design: NOT keyboard-focusable (tabIndex=-1, no
                    onKeyDown). On the last question it submits the agent's
                    default, which on a destructive confirmation proceeds — so it
                    must never fire from a stray key or a focus event on
                    tab-switch return (#685-followup: switching Chrome tabs
                    auto-submitted the delete confirmation). */}
                <div role="button" tabIndex={-1} aria-label={isLastStep ? t('chat.question.autoAnswerAndSubmit') : t('chat.question.autoAnswerThis')} onClick={handleAutoAnswer} style={{ background: 'var(--surface-hover)', color: 'var(--text-muted)', borderRadius: 6, padding: '4.5px 16px', fontSize: 13, fontWeight: 500, lineHeight: '20px', fontFamily: FONT, cursor: 'pointer', userSelect: 'none', whiteSpace: 'nowrap' }}>
                  {t('chat.question.autoAnswer')}
                </div>
                <div role="button" tabIndex={proceed ? 0 : -1} aria-disabled={!proceed} onClick={() => { if (proceed) handleNext(); }} onKeyDown={(e) => { if (!proceed) return; if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); handleNext(); } }} style={{ background: 'var(--btn-primary-bg)', color: 'var(--btn-primary-text)', borderRadius: 6, padding: '4.5px 16px', fontSize: 13, fontWeight: 600, lineHeight: '20px', fontFamily: FONT, cursor: proceed ? 'pointer' : 'not-allowed', opacity: proceed ? 1 : 0.6, userSelect: 'none', whiteSpace: 'nowrap' }}>
                  {isLastStep ? t('chat.question.submit') : t('common.next')}
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
      {/* below-skirt — masks the gap to the next stack item / composer */}
      <div aria-hidden className="wpc-stack-skirt" style={{ position: 'absolute', left: 14, right: 14, top: '100%', height: 6, borderRadius: 6, backgroundColor: 'var(--surface-canvas)' }} />
    </div>
  );

  // Float the active pill into the input-stack slot; inline fallback otherwise.
  return questionSlot ? createPortal(pill, questionSlot) : pill;
}

// ---------------------------------------------------------------------------
// Overlay — portaled into the chat root so the backdrop dims only the chat,
// not the surrounding WP admin chrome. Matches Figma node 6400-29337.
// ---------------------------------------------------------------------------
interface OverlayProps {
  question: Question;
  questionNumber: number;
  totalQuestions: number;
  selected: number[];
  isLastStep: boolean;
  canProceed: boolean;
  canGoBack: boolean;
  otherIdx: number;
  otherText: string;
  onOtherTextChange: (value: string) => void;
  onOptionClick: (idx: number) => void;
  onNext: () => void;
  onBack: () => void;
  onForward: () => void;
  onAutoAnswer: () => void;
  onClose: () => void;
}

function QuestionModalOverlay(props: OverlayProps) {
  const {
    question,
    questionNumber,
    totalQuestions,
    selected,
    isLastStep,
    canProceed,
    canGoBack,
    otherIdx,
    otherText,
    onOtherTextChange,
    onOptionClick,
    onNext,
    onBack,
    onForward,
    onAutoAnswer,
    onClose,
  } = props;
  const { t } = useT();

  const portalTarget = React.useMemo<HTMLElement | null>(() => {
    if (typeof document === 'undefined') return null;
    return (
      document.getElementById('wpos-chat-area')
      || document.getElementById('wpos-chat-root')
      || document.getElementById('wpchat-next-root')
      || document.body
    );
  }, []);

  React.useEffect(() => {
    if (!portalTarget || portalTarget === document.body) return;
    const prev = portalTarget.style.position;
    if (!prev || prev === 'static') portalTarget.style.position = 'relative';
    return () => { portalTarget.style.position = prev; };
  }, [portalTarget]);

  // Enter animation: modal starts the size of the chat input footprint and
  // expands upward into its full height. Uses clip-path (no child distortion
  // and preserves rounded corners via `round 19px`). Two RAFs ensure the
  // initial style is painted before the open style — otherwise React batches
  // both into one commit and the transition doesn't run.
  const [open, setOpen] = React.useState(false);
  React.useEffect(() => {
    let raf2 = 0;
    const raf1 = requestAnimationFrame(() => {
      raf2 = requestAnimationFrame(() => setOpen(true));
    });
    return () => {
      cancelAnimationFrame(raf1);
      if (raf2) cancelAnimationFrame(raf2);
    };
  }, []);

  // Hover state — driven via inline `backgroundColor` instead of Tailwind's
  // `hover:` utility because the inline `backgroundColor` for the selected
  // row (also var(--surface-hover)) wins over Tailwind on specificity, leaving non-selected
  // rows with no visible hover on some setups. Tracking hover ourselves keeps
  // selected + hover + text + checkbox driven from one source of truth.
  const [hoveredIdx, setHoveredIdx] = React.useState<number | null>(null);

  // Scroll behavior for option lists: <=5 options grow the modal naturally;
  // >5 options cap the option list at 5-rows-worth of height and scroll.
  // 32px pill height (6+20+6) + 14px gap between rows → 5*32 + 4*14 = 216.
  const needsScroll = question.options.length > 5;
  const optionsMaxHeight = 5 * 32 + 4 * 14;

  if (!portalTarget) return null;

  // Collapsed clip reveals only the bottom strip — height matches the chat
  // input's measured height (--chat-input-height, published by ChatArea).
  // Fallback 96px ≈ typical input height before the ResizeObserver fires.
  const collapsedClip =
    'inset(calc(100% - var(--chat-input-height, 96px)) 0 0 0 round 19px)';
  const expandedClip = 'inset(0 0 0 0 round 19px)';

  const overlay = (
    <div
      className="absolute inset-0 z-[60] flex items-end justify-center px-[20px] pb-[19px] pointer-events-none"
      style={{ fontFamily: 'var(--font-geist, Geist, Inter, system-ui, sans-serif)' }}
    >
      {/* No backdrop layer. Figma spec'd a dim (6422:29671, rgba(0,0,0,0.38))
          but Atif preferred the message list at full brightness and didn't
          want click-outside-to-dismiss either, so the only way to close is
          the X button in the header. */}

      {/* Outer modal — Figma 6402:29649: 920×327, B6-DM (var(--border-composer)) fill + 1px
          B6-DM stroke, radius 19px. Animates clip-path so it appears to grow
          upward from the chat input. */}
      <div
        className="relative w-full pointer-events-auto"
        style={{
          /* Match the chat input's width: same max as --chat-content-max
             (948px default, 724 in browser-expanded mode) and the same 20px
             side padding on the overlay — so the modal lines up with the
             input whether the right panel is collapsed (chat full-width) or
             expanded (chat narrow). Was a hardcoded 922px, which fell short
             of the input's 948px when the panel was collapsed. */
          maxWidth: 'var(--chat-content-max)',
          background: 'var(--border-composer)',
          border: '1px solid var(--border-composer)',
          borderRadius: 19,
          clipPath: open ? expandedClip : collapsedClip,
          opacity: open ? 1 : 0.9,
          transition:
            'clip-path 360ms cubic-bezier(0.22, 1, 0.36, 1), opacity 220ms ease-out',
          willChange: 'clip-path, opacity',
        }}
      >
        {/* Header strip — 38px tall. Title at (20, 10), X at (right 19, top 11)
            measured from Figma 6402:29650 / 6432:29678 relative to outer. */}
        <div className="relative" style={{ height: 38 }}>
          <span
            className="absolute"
            style={{
              insetInlineStart: 20,
              top: 10,
              fontSize: 14,
              fontWeight: 500,
              color: '#797979',
              lineHeight: '18px',
            }}
          >
            {t('chat.question.questionsForYou')}
          </span>
          <button
            type="button"
            onClick={onClose}
            aria-label={t('common.dismiss')}
            /* Colour comes from the `.ewb-question-close` rule in globals.css
               (`color: #797979 !important`, hover var(--text-body)). Inline color and
               Tailwind text-[] classes both lost to a WP-admin core stylesheet
               rule on the live admin page; an id+class !important rule beats it
               (same pattern as globals.css:310). The SVG path uses
               stroke=currentColor, so it follows this colour. */
            className="ewb-question-close absolute bg-transparent border-0 cursor-pointer p-0 flex items-center justify-center"
            style={{ insetInlineEnd: 19, top: 11, width: 16, height: 16 }}
          >
            {/* stroke=currentColor so the button's inline color (#797979 →
                hover var(--text-body)) drives the icon colour. */}
            <svg width="16" height="16" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg">
              <path d="M12 4L4 12M4 4L12 12" stroke="#797979" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round" />
            </svg>
          </button>
        </div>

        {/* Inner card — Figma 6402:29551: 920×289, B4-DM (var(--bg-elevated)), radius 18.
            Full-bleed horizontally — no side margins (outer's 1px stroke is
            inside-aligned in Figma so inner sits flush with outer width).
            paddingLeft/Right 12 brings the selected pill's effective width to
            896 (920 − 12×2), matching Figma 6402:29579. */}
        <div
          style={{
            margin: 0,
            background: 'var(--row-hover)',
            borderRadius: 18,
            paddingTop: 24,
            paddingBottom: 10,
            paddingInlineStart: 12,
            paddingInlineEnd: 12,
          }}
        >
          {/* Question text — 8px internal indent so it sits at inner-x=20 (Figma). */}
          <h3
            style={{
              fontSize: 18,
              fontWeight: 500,
              color: 'var(--text-body)',
              lineHeight: '23px',
              margin: 0,
              marginInlineStart: 8,
              marginInlineEnd: 8,
              // 26px = Figma gap from heading bottom (inner-y 47) to first
              // option top (inner-y 73).
              marginBottom: 26,
              fontFamily: 'var(--font-geist, Geist, Inter, system-ui, sans-serif)',
            }}
          >
            {question.question}
            {/* {question.multiSelect && (
              <span
                style={{
                  fontSize: 12,
                  fontWeight: 500,
                  color: 'var(--text-placeholder)',
                  marginInlineStart: 10,
                  letterSpacing: 0.2,
                }}
              >
                · Select multiple
              </span>
            )} */}
          </h3>

          {/* Options — pill 32h (6+20+6) × radius 7 per Figma 6402:29579,
              stacked with 14px row gap (`gap-y-[14px]` on the <ul> below)
              for breathing room — wider than the Figma-implied 8px stride
              gap (rows at y:870/910/950/990 → 40px center-to-center) but
              kept this way per design preference.
              The -12 horizontal margin on this wrapper extends the scroll
              viewport to the inner card edges so the row pills (which used
              to carry their own -12 margin) still fill edge-to-edge — needed
              because `overflow-y: auto` also clips overflow-x in browsers. */}
          <div
            style={{
              margin: '0 -12px',
              maxHeight: needsScroll ? optionsMaxHeight : undefined,
              overflowY: needsScroll ? 'auto' : undefined,
            }}
          >
            <ul className="m-0 p-0 list-none flex flex-col gap-y-[14px]" >
              {question.options.map((opt, idx) => {
                const isSelected = selected.includes(idx);
                const isHovered = hoveredIdx === idx;
                return (
                  <li
                    key={idx}
                    // Hover handlers + the row pill are on the <li>, not the
                    // inner <button>. The button's flex layout has the text-span
                    // (`flex-1 min-w-0`) shrink-fit around its text in some
                    // edge cases, leaving "dead" areas of the row that don't
                    // route pointer events back to the button. The <li> always
                    // covers the full row footprint, so hover + click are
                    // detected reliably edge-to-edge.
                    //
                    // The scroll wrapper above (margin: 0 -12px) spans the full
                    // card width; the pill itself is inset 12px each side (see
                    // margin below) so the hover/selected highlight stops short
                    // of the card edges. Padding 8 keeps checkbox + label at the
                    // Figma-spec inner-x=20.
                    //
                    // Selected = var(--surface-hover) (B7-DM); hover = var(--surface-composer) (B5-DM); idle
                    // = transparent. The Figma palette puts B5 only 2 units off
                    // the inner card so on most LCDs the hover state is subtle.
                    onMouseEnter={() => setHoveredIdx(idx)}
                    onMouseLeave={() => setHoveredIdx((cur) => (cur === idx ? null : cur))}
                    onClick={() => onOptionClick(idx)}
                    style={{
                      // Inset the row pill 12px from the card's L/R edges so the
                      // hover (var(--surface-composer)) / selected (var(--surface-hover)) highlight no longer
                      // bleeds edge-to-edge. 12px each side brings the pill to
                      // 896 wide (920 − 12×2), matching the Figma selected-pill
                      // spec. Padding drops 20→8 to keep the checkbox + label at
                      // the same inner-x=20 as the heading.
                      margin: '0 12px',
                      padding: '6px 8px',
                      borderRadius: 7,
                      cursor: 'pointer',
                      backgroundColor: isHovered ? 'var(--row-hover)' : 'transparent',
                      transition: 'background-color 120ms ease-out',
                    }}
                  >
                    <div
                      className="w-full flex items-start text-start"
                      style={{ gap: 12 }}
                    >
                      <span
                        aria-hidden
                        style={{
                          flex: 'none',
                          display: 'inline-flex',
                          alignItems: 'center',
                          justifyContent: 'center',
                          width: 14,
                          height: 14,
                          marginTop: 3,
                          borderRadius: 4,
                          borderWidth: 1,
                          borderStyle: 'solid',
                          // Selected → filled white with dark check inside.
                          // Unselected → solid #797979 stroke, identical idle
                          // and on hover (hover only repaints the row bg, not
                          // the checkbox).
                          borderColor: 'var(--text-placeholder)',
                          background: isSelected ? 'var(--text-placeholder)' : 'transparent',
                          transition: 'border-color 120ms ease-out, background-color 120ms ease-out',
                        }}
                      >
                        {isSelected && (
                          <Check size={10} strokeWidth={3} className="text-[var(--bg-elevated)]" />
                        )}
                      </span>
                      {/* Figma shows a single line per option (no label/description
                        split). Prefer description; fall back to label when an
                        option has no description so the row never goes blank.
                        Base color #797979 (G1-DM); brightens to var(--text-body) (G3-DM)
                        when the row is active (hovered or selected). */}
                      <span className="flex-1 min-w-0">
                        {idx === otherIdx && isSelected ? (
                          // "Something else" selected → the row itself becomes an
                          // inline free-text input. Transparent so it reads as the
                          // row text turning editable. stopPropagation keeps the
                          // input's clicks/keys from toggling the row off.
                          <input
                            autoFocus
                            value={otherText}
                            onChange={(e) => onOtherTextChange(e.target.value)}
                            onClick={(e) => e.stopPropagation()}
                            onKeyDown={(e) => {
                              e.stopPropagation();
                              if (e.key === 'Enter') {
                                e.preventDefault();
                                if (canProceed) onNext();
                              }
                            }}
                            placeholder={t('chat.question.typeYourAnswer')}
                            style={{
                              display: 'block',
                              width: '100%',
                              background: 'transparent',
                              border: 'none',
                              outline: 'none',
                              padding: 0,
                              margin: 0,
                              color: 'var(--text-body)',
                              fontFamily: 'var(--font-geist, Geist, Inter, system-ui, sans-serif)',
                              fontSize: 15,
                              fontWeight: 400,
                              lineHeight: '20px',
                            }}
                          />
                        ) : (
                          <span
                            style={{
                              display: 'block',
                              fontFamily: 'var(--font-geist, Geist, Inter, system-ui, sans-serif)',
                              fontSize: 15,
                              fontWeight: 400,
                              lineHeight: '20px',
                              color: '#797979',
                              transition: 'color 120ms ease-out',
                            }}
                          >
                            {optionText(opt, t)}
                          </span>
                        )}
                      </span>
                    </div>
                  </li>
                );
              })}
            </ul>
          </div>

          {/* Separator — Figma 6402:29565: 1px B7-DM (var(--surface-hover)), at inner-y 237.
              Last option pill ends at inner-y 225 → gap 12. Spans full inner
              width (overrides inner's px-12 with negative horizontal margins). */}
          <div
            aria-hidden
            style={{
              height: 1,
              background: 'var(--surface-hover)',
              marginTop: 12,
              marginInlineStart: -12,
              marginInlineEnd: -12,
            }}
          />

          {/* Footer — Figma footer text at inner-y 253, buttons at inner-y 250.
              Separator at inner-y 237 + 1px → footer paddingTop 15. Inner card
              bottom y=289; button bottom ~y=276 → 13px residual absorbed by
              inner pb (10) + the button's vertical extent. */}
          <div
            className="flex items-center justify-between"
            style={{
              paddingTop: 15,
              paddingBottom: 0,
              paddingInlineStart: 8,
              paddingInlineEnd: 8,
              // The buttons drop to their own row in a narrow panel instead of running past its edge.
              flexWrap: 'wrap',
              rowGap: 8,
              columnGap: 12,
            }}
          >
            {/* Pager — back/forward chevrons flanking the question counter
                (Figma image copy 6). The chevrons are pure navigation between
                questions (NOT answer-gated): forward just advances the step,
                back returns to the previous one. They appear only when there's
                more than one question — a single "Question 1 of 1" has nowhere
                to page, so the chevrons are hidden. Each dims to #3F3F3F only
                at the ends of the range (back on the first step, forward on the
                last), staying #797979 while navigable. */}
            <div className="flex items-center" style={{ gap: 8, flexShrink: 0 }}>
              {totalQuestions > 1 && (
                <button
                  type="button"
                  onClick={onBack}
                  disabled={!canGoBack}
                  aria-label={t('chat.question.previous')}
                  className="bg-transparent border-0 p-0 flex items-center justify-center"
                  style={{
                    width: 18,
                    height: 18,
                    cursor: canGoBack ? 'pointer' : 'default',
                    // Design-system grey ramp: G1-DM when navigable, G0-DM
                    // (dimmest token) at the range end — replaces the ad-hoc
                    // #797979/#3F3F3F pair.
                    color: canGoBack ? 'var(--G1-DM)' : 'var(--text-placeholder)',
                    transition: 'color 120ms ease-out',
                  }}
                >
                  <ChevronLeft size={16} strokeWidth={2} />
                </button>
              )}
              <span
                style={{
                  fontSize: 15,
                  fontWeight: 400,
                  color: 'var(--text-placeholder)',
                  lineHeight: '20px',
                  whiteSpace: 'nowrap',
                }}
              >
                {t('chat.question.position', { n: questionNumber, total: totalQuestions })}
              </span>
              {totalQuestions > 1 && (
                <button
                  type="button"
                  onClick={() => { if (!isLastStep) onForward(); }}
                  disabled={isLastStep}
                  aria-label={t('chat.question.next')}
                  className="bg-transparent border-0 p-0 flex items-center justify-center"
                  style={{
                    width: 18,
                    height: 18,
                    cursor: !isLastStep ? 'pointer' : 'default',
                    // Design-system grey ramp: G1-DM when navigable, G0-DM
                    // (dimmest token) at the range end — replaces the ad-hoc
                    // #797979/#3F3F3F pair.
                    color: !isLastStep ? 'var(--G1-DM)' : 'var(--text-placeholder)',
                    transition: 'color 120ms ease-out',
                  }}
                >
                  <ChevronRight size={16} strokeWidth={2} />
                </button>
              )}
            </div>
            {/* gap=7px — derived from Figma node positions: Auto answer
                at x=737, Next at x=858 (Δ=121px). Auto answer hug-width is
                ≈114 (text "Auto answer" Geist Medium 13 ≈82 + padding 32),
                leaving 121-114=7px between the buttons. */}
            <div className="flex items-center" style={{ gap: 12, flexShrink: 0, marginInlineStart: 'auto' }}>
              {/* Footer CTAs use <div role="button"> instead of <button> —
                  WP admin applies `button { background: none !important }`
                  inside the plugin root which silently kills the inline bg.
                  div bypasses that without an !important war. */}
              {/* Click-only by design: NOT keyboard-focusable (tabIndex=-1, no
                  onKeyDown). "Auto answer" submits the agent's default, which on
                  a destructive confirmation proceeds — so it must never fire from
                  a stray key or a focus event on tab-switch return (switching
                  Chrome tabs was auto-submitting the delete confirmation). */}
              <div
                role="button"
                tabIndex={-1}
                onClick={onAutoAnswer}
                style={{
                  background: 'var(--surface-hover)',
                  color: 'var(--text-muted)',
                  borderRadius: 6,
                  padding: '4.5px 16px',
                  fontSize: 13,
                  fontWeight: 500,
                  lineHeight: '20px',
                  fontFamily: 'var(--font-geist, Geist, Inter, system-ui, sans-serif)',
                  cursor: 'pointer',
                  userSelect: 'none',
                  whiteSpace: 'nowrap',
                }}
              >
                {t('chat.question.autoAnswer')}
              </div>
              {/* The old "Back" button here was removed — the chevron pager
                  (< Question X of Y >) in the footer-left now handles back. */}
              <div
                role="button"
                tabIndex={canProceed ? 0 : -1}
                aria-disabled={!canProceed}
                onClick={() => { if (canProceed) onNext(); }}
                onKeyDown={(e) => {
                  if (!canProceed) return;
                  if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    onNext();
                  }
                }}
                style={{
                  background: 'var(--btn-primary-bg)',
                  color: 'var(--btn-primary-text)',
                  borderRadius: 6,
                  padding: '4.5px 16px',
                  fontSize: 13,
                  fontWeight: 600,
                  lineHeight: '20px',
                  fontFamily: 'var(--font-geist, Geist, Inter, system-ui, sans-serif)',
                  cursor: canProceed ? 'pointer' : 'not-allowed',
                  opacity: canProceed ? 1 : 0.6,
                  userSelect: 'none',
                  whiteSpace: 'nowrap',
                }}
              >
                {isLastStep ? t('chat.question.submit') : t('common.next')}
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  );

  return createPortal(overlay, portalTarget);
}
