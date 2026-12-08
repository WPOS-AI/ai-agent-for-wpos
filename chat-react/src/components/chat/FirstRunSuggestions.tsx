import * as React from 'react';
import { LayoutTemplate, Link2, Palette } from 'lucide-react';
import { useT } from '../../i18n/react';
import { FIRST_RUN_SUGGESTIONS, type FirstRunSuggestion } from '../../services/firstRunSuggestions';
import { analytics } from '../../utils/analytics';

/**
 * Starter suggestions: three cards (icon, short title, one-line blurb) in the
 * composer's column. A card does not send anything: it hands its prompt to
 * `onSelect`, which puts it in the composer. Turning them off is a Settings
 * switch, not a control here. Mounting this is the impression: it reports
 * `first_run_suggestions_shown` once per mount, so the event matches what the
 * person actually saw.
 * Tokens come from the design system; logical props only (RTL safe).
 */

const ICONS = {
  layout: LayoutTemplate,
  palette: Palette,
  link: Link2,
} as const;

export interface FirstRunSuggestionsProps {
  /** `text` is the prompt in the current language, ready for the composer. */
  onSelect: (suggestion: FirstRunSuggestion, text: string) => void;
}

export function FirstRunSuggestions({ onSelect }: FirstRunSuggestionsProps) {
  const { t } = useT();

  React.useEffect(() => {
    analytics.firstRunSuggestionsShown();
  }, []);

  return (
    <section
      aria-label={t('firstRun.label')}
      data-testid="first-run-suggestions"
      className="w-full flex flex-col items-center"
      style={{ gap: 6 }}
    >
      <div
        className="w-full grid"
        style={{ gap: 10, gridTemplateColumns: 'repeat(auto-fit, minmax(150px, 1fr))' }}
      >
        {FIRST_RUN_SUGGESTIONS.map((s, i) => {
          const Icon = ICONS[s.icon];
          return (
            <button
              key={s.id}
              type="button"
              data-styled
              data-suggestion-id={s.id}
              onClick={() => onSelect(s, t(s.promptKey))}
              className="ewb-starter-card flex flex-col items-start text-start cursor-pointer outline-none focus-visible:ring-2 focus-visible:ring-[var(--ring-neutral)]"
              style={{
                gap: 6,
                padding: '14px 14px 16px',
                boxSizing: 'border-box',
                borderRadius: 14,
                border: '1px solid var(--border-composer)',
                background: 'var(--surface-composer)',
                ['--i' as string]: i,
              }}
            >
              <Icon
                size={18}
                strokeWidth={1.75}
                aria-hidden="true"
                className="ewb-starter-icon shrink-0"
                style={{ color: 'var(--text-dim)', marginBottom: 4 }}
              />
              <span
                data-chip-label
                className="ewb-starter-title font-medium"
                style={{ fontFamily: 'var(--font-content)', fontSize: 14, lineHeight: '19px', color: 'var(--text-body)' }}
              >
                {t(s.titleKey)}
              </span>
              <span
                style={{ fontFamily: 'var(--font-content)', fontSize: 12.5, lineHeight: '17px', color: 'var(--text-muted)' }}
              >
                {t(s.helperKey)}
              </span>
            </button>
          );
        })}
      </div>
    </section>
  );
}
