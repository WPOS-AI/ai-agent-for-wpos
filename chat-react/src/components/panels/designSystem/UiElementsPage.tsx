import type { CSSProperties } from 'react';
import { Check, ChevronDown, House, MousePointer2 } from 'lucide-react';
import { useT } from '../../../i18n/react';
import { cn } from '../../../utils/cn';
import { EmptyPage, Label, PageHeader, type PageProps } from './shared';

/* Every specimen here is drawn from the site's own tokens (the --bk-* variables
   set on the panel root): its colours, body and heading fonts, radius. A token
   the kit does not have falls back to the panel's neutral ramp, never to a
   made-up brand value. */

const BG = 'var(--bk-bg, var(--bg-elevated))';
const TEXT = 'var(--bk-text, var(--G3-DM))';
const MUTED = 'var(--bk-muted, var(--G1-DM))';
const FAINT = 'var(--bk-faint, var(--G1-DM))'; // disabled and off states, a step lighter than MUTED
const BODY_TEXT = 'var(--bk-body, var(--G2-DM))'; // body copy on a card, a step darker than MUTED
const PRIMARY = 'var(--bk-primary, var(--G3-DM))';
const ON_PRIMARY = 'var(--bk-on-primary, var(--B3-DM))';
// The primary as TEXT (outline button labels, the success notice): readable on the soft fill, whatever the primary is.
const PRIMARY_TEXT = 'var(--bk-primary-text, var(--bk-primary, var(--G3-DM)))';
const ACCENT = 'var(--bk-accent, var(--accent-red))';
const ON_ACCENT = 'var(--bk-on-accent, var(--B3-DM))';
const SURFACE = 'var(--bk-soft, var(--bk-surface, var(--row-active)))';
// The accent as TEXT (a link, an error value): darkened until it reads, since a bright accent is a fill, not an ink.
const ACCENT_INK = 'var(--bk-accent-text, var(--accent-red))';
const CARD = 'var(--bk-card, var(--bg-elevated))';
// Error is always red: a brand accent that is blue made it look identical to the focused field.
const ERROR_RED = 'var(--accent-red, #d93025)';
const RADIUS = 'min(var(--bk-radius, 8px), 12px)';
const BODY: CSSProperties = { fontFamily: 'var(--bk-font-body, inherit)' };

/** A brand-coloured panel the specimens sit on, as in the design. */
const PANEL = 'rounded-[10px] p-3';
const panelStyle: CSSProperties = { background: BG, color: TEXT, ...BODY };

/** The specimens the UI elements page draws, counted the way the design counts them:
 *  6 buttons (2 styles x 3 states) + 4 form fields + 6 selection controls
 *  (4 boxes, 2 toggles) + 2 notices. The Overview row and the sidebar show it. */
export const UI_PIECE_COUNT = 18;

/** The page draws its specimens from the brand's colours and fonts, so it has
 *  pieces to count only when the kit has one of them. */
export const hasUiPieces = (kit: { colors: unknown[]; fonts: unknown[] }) => kit.colors.length > 0 || kit.fonts.length > 0;

type State = 'default' | 'hover' | 'disabled';

function Button({ label, variant, state }: { label: string; variant: 'solid' | 'outline'; state: State }) {
  const { t } = useT();
  const solid = variant === 'solid';
  const style: CSSProperties = {
    ...BODY,
    height: 26,
    padding: '0 12px',
    display: 'inline-flex',
    alignItems: 'center',
    borderRadius: RADIUS,
    fontSize: 9,
    fontWeight: 600,
    whiteSpace: 'nowrap',
    cursor: state === 'disabled' ? 'not-allowed' : 'default',
    ...(solid
      ? {
          background: state === 'disabled' ? SURFACE : state === 'hover' ? 'var(--bk-primary-hover, var(--G2-DM))' : PRIMARY,
          color: state === 'disabled' ? FAINT : ON_PRIMARY,
        }
      : {
          background: state === 'hover' ? 'var(--bk-primary-hover-soft, var(--row-active))' : 'transparent',
          boxShadow: `inset 0 0 0 1.2px ${state === 'disabled' ? SURFACE : PRIMARY}`,
          color: state === 'disabled' ? FAINT : PRIMARY_TEXT,
        }),
  };
  return (
    <span className="inline-flex flex-col items-center gap-[5px]">
      <span style={style} aria-disabled={state === 'disabled' ? true : undefined}>{label}</span>
      <span className="bk-mono text-[6.5px] leading-2" style={{ color: MUTED }}>{t(`designSystem.ui.state.${state}`)}</span>
    </span>
  );
}

const fieldEdge = (state: 'default' | 'focus' | 'error'): CSSProperties => ({
  borderRadius: RADIUS,
  boxShadow: `inset 0 0 0 ${state === 'default' ? 1 : 1.5}px ${state === 'error' ? ERROR_RED : state === 'focus' ? PRIMARY : SURFACE}`,
});

function Field({ label, value, state, select }: { label: string; value: string; state: 'default' | 'focus' | 'error'; select?: boolean }) {
  return (
    <div className="flex flex-col gap-[3px] min-w-0" style={BODY}>
      <span className="text-[8px] font-medium leading-3" style={{ color: TEXT }}>{label}</span>
      <span
        className="h-[25px] px-[10px] flex items-center justify-between text-[8.5px]"
        style={{ ...fieldEdge(state), background: CARD, color: state === 'error' ? ERROR_RED : TEXT }}
      >
        <span className="flex items-center min-w-0">
          <span className="truncate">{value}</span>
          {state === 'focus' && <span className="w-px h-[11px] ms-[2px]" style={{ background: PRIMARY }} aria-hidden="true" />}
        </span>
        {select && <ChevronDown size={9} style={{ color: MUTED }} aria-hidden="true" />}
      </span>
    </div>
  );
}

function Box({ checked, round, label }: { checked: boolean; round?: boolean; label: string }) {
  const on = `inset 0 0 0 ${round ? 4 : 0}px ${PRIMARY}`;
  return (
    <span className="flex items-center gap-[5px] text-[8.5px]" style={{ ...BODY, color: TEXT }}>
      <span
        aria-hidden="true"
        className="w-[14px] h-[14px] shrink-0 flex items-center justify-center"
        style={{
          borderRadius: round ? '999px' : 4,
          background: checked && !round ? PRIMARY : CARD,
          boxShadow: checked ? (round ? on : 'none') : `inset 0 0 0 1.2px ${SURFACE}`,
          color: ON_PRIMARY,
        }}
      >
        {checked && !round && <Check size={9} strokeWidth={3} />}
      </span>
      {label}
    </span>
  );
}

function Toggle({ on, label }: { on: boolean; label: string }) {
  return (
    <span className="flex items-center gap-[5px] text-[8.5px]" style={{ ...BODY, color: on ? TEXT : FAINT }}>
      <span aria-hidden="true" className="relative w-[27px] h-[15px] rounded-full shrink-0" style={{ background: on ? PRIMARY : SURFACE }}>
        <span className="absolute top-[2px] w-[11px] h-[11px] rounded-full" style={{ insetInlineStart: on ? 14 : 2, background: CARD }} />
      </span>
      {label}
    </span>
  );
}

function Notice({ tone, children }: { tone: 'success' | 'error'; children: string }) {
  const success = tone === 'success';
  return (
    <div
      role="note"
      className="h-[30px] px-3 flex items-center gap-2 text-[8.5px] min-w-0"
      style={{
        ...BODY,
        borderRadius: RADIUS,
        background: success ? 'var(--bk-primary-soft, var(--row-active))' : 'var(--bk-accent-soft, var(--row-active))',
        color: success ? PRIMARY_TEXT : 'var(--bk-accent-ink, var(--accent-red))',
      }}
    >
      <span
        aria-hidden="true"
        className="w-[14px] h-[14px] rounded-full shrink-0 flex items-center justify-center"
        style={{ background: success ? PRIMARY : ACCENT, color: success ? ON_PRIMARY : ON_ACCENT }}
      >
        {success && <Check size={9} strokeWidth={3} />}
      </span>
      <span className="truncate">{children}</span>
    </div>
  );
}

export function UiElementsPage({ kit, ask, compact = false }: PageProps) {
  const { t } = useT();
  const header = <PageHeader title={t('designSystem.ui.title')} subtitle={t('designSystem.ui.subtitle')} />;

  if (!hasUiPieces(kit)) {
    return (
      <EmptyPage header={header}
          icon={<MousePointer2 size={28} />}
          title={t('designSystem.ui.empty')}
          hint={t('designSystem.ui.emptyHint')}
          action={{ label: t('designSystem.ui.emptyAction'), onClick: () => ask(t('designSystem.ui.emptyPrompt')) }}
        />
    );
  }

  return (
    <>
      {header}
      <div className="h-px bg-[var(--sidebar-border)] mb-[14px]" />

      <section>
        <Label strong gap={13} aside={t('designSystem.ui.buttonsMeta')}>{t('designSystem.ui.buttons')}</Label>
        <div className={cn(PANEL, 'flex flex-wrap items-start gap-x-[10px] gap-y-2')} style={panelStyle}>
          <Button label={t('designSystem.ui.primaryAction')} variant="solid" state="default" />
          <Button label={t('designSystem.ui.primaryAction')} variant="solid" state="hover" />
          <Button label={t('designSystem.ui.primaryAction')} variant="solid" state="disabled" />
          <Button label={t('designSystem.ui.secondaryAction')} variant="outline" state="default" />
          <Button label={t('designSystem.ui.secondaryAction')} variant="outline" state="hover" />
          <Button label={t('designSystem.ui.secondaryAction')} variant="outline" state="disabled" />
        </div>
      </section>

      <section className="mt-[13px]">
        <Label strong gap={13} aside={t('designSystem.ui.fieldStates')}>{t('designSystem.ui.formFields')}</Label>
        <div className={cn(PANEL, 'grid gap-3', compact ? 'grid-cols-2' : 'grid-cols-[repeat(4,minmax(0,148px))]')} style={panelStyle}>
          <Field label={t('designSystem.ui.fieldName')} value={t('designSystem.ui.fieldNameValue')} state="default" />
          <Field label={t('designSystem.ui.fieldEmail')} value={t('designSystem.ui.fieldEmailValue')} state="focus" />
          <Field label={t('designSystem.ui.fieldError')} value={t('designSystem.ui.fieldErrorValue')} state="error" />
          <Field label={t('designSystem.ui.fieldSelect')} value={t('designSystem.ui.fieldSelectValue')} state="default" select />
        </div>
      </section>

      <div className={cn('mt-[13px] flex gap-[14px]', compact ? 'flex-col' : 'flex-row')}>
        <section className={cn('shrink-0', !compact && 'w-[175px]')}>
          <Label strong>{t('designSystem.ui.selection')}</Label>
          {/* Three left-aligned rows, 14px between items, as the design draws them: the second item of
              each row starts where the first one ends, not on a shared column. */}
          <div className={cn(PANEL, 'flex flex-col gap-[10px]')} style={panelStyle}>
            <div className="flex items-center gap-[14px]">
              <Box checked label={t('designSystem.ui.optionA')} />
              <Box checked={false} label={t('designSystem.ui.optionB')} />
            </div>
            <div className="flex items-center gap-[14px]">
              <Box checked round label={t('designSystem.ui.optionC')} />
              <Box checked={false} round label={t('designSystem.ui.optionD')} />
            </div>
            <div className="flex items-center gap-[14px]">
              <Toggle on label={t('designSystem.ui.toggleOn')} />
              <Toggle on={false} label={t('designSystem.ui.toggleOff')} />
            </div>
          </div>
        </section>
        <section className={cn('flex-1 min-w-0', !compact && 'max-w-[328px]')}>
          <Label strong>{t('designSystem.ui.cardChips')}</Label>
          <div className={cn(PANEL, 'flex items-center gap-3')} style={panelStyle}>
            <div className="w-[127px] min-w-[96px] shrink p-[10px] rounded-[10px]" style={{ background: CARD, boxShadow: `inset 0 0 0 1px ${SURFACE}` }}>
              <span className="w-[22px] h-[22px] rounded-[6px] flex items-center justify-center" style={{ background: PRIMARY, color: ON_PRIMARY }} aria-hidden="true">
                <House size={11} />
              </span>
              <div className="mt-[5px] text-[11px] font-bold leading-[15px]" style={{ fontFamily: 'var(--bk-font-heading, inherit)' }}>{t('designSystem.ui.cardTitle')}</div>
              <div className="mt-[5px] text-[8px] leading-3" style={{ ...BODY, color: BODY_TEXT }}>{t('designSystem.ui.cardBody')}</div>
              <div className="mt-[5px] text-[8.5px] font-semibold" style={{ ...BODY, color: ACCENT_INK }}>{t('designSystem.ui.cardLink')}</div>
            </div>
            <div className="min-w-0 flex-1 flex flex-col items-start gap-[7px]" style={BODY}>
              <span className="flex flex-wrap gap-[5px]">
                {[t('designSystem.ui.chipA'), t('designSystem.ui.chipB')].map((chip) => (
                  <span key={chip} className="h-[18px] px-[9px] inline-flex items-center rounded-full text-[8px] font-medium" style={{ background: SURFACE, color: TEXT }}>{chip}</span>
                ))}
              </span>
              <span className="h-[17px] px-2 inline-flex items-center rounded-full text-[7px] font-semibold uppercase tracking-[0.12em]" style={{ background: ACCENT, color: ON_ACCENT }}>
                {t('designSystem.ui.badge')}
              </span>
              <span className="text-[8.5px] font-semibold" style={{ color: ACCENT_INK }}>{t('designSystem.ui.cardLinkAlt')}</span>
            </div>
          </div>
        </section>
      </div>

      <section className="mt-[13px]">
        <Label strong gap={13} aside={t('designSystem.ui.noticeStates')}>{t('designSystem.ui.notices')}</Label>
        <div className={cn('grid gap-[14px]', compact ? 'grid-cols-1' : 'grid-cols-2')}>
          <Notice tone="success">{t('designSystem.ui.noticeSuccess')}</Notice>
          <Notice tone="error">{t('designSystem.ui.noticeError')}</Notice>
        </div>
      </section>
    </>
  );
}
