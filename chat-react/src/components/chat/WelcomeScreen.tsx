import * as React from 'react';
import { useT } from '../../i18n/react';
import { ChatDisclaimer } from './ChatDisclaimer';
import { FirstRunSuggestions, type FirstRunSuggestionsProps } from './FirstRunSuggestions';

/**
 * Welcome screen — shown when no messages and not waiting (first-time
 * user with no chat history, or after Start-new-chat).
 *
 * Figma 5252:17552 ("Chat > Welcome"):
 *  - Heading: Hedvig Letters Serif Regular 38px, G3-DM var(--text-body), centered
 *  - Gap to ChatInput: 42px (Figma: title ends y=421, prompt box at y=463)
 *  - ChatInput max-width: 790px (Figma prompt-box width)
 *
 * children slot renders below heading — the ChatInput.
 *
 * `suggestions`: the first-run starter cards, shown under the composer only
 * when the caller says so (a first-time user, not every New task). Same
 * 790px column as the composer.
 */

export function WelcomeScreen({
  children,
  suggestions,
}: {
  children?: React.ReactNode;
  suggestions?: (FirstRunSuggestionsProps & { show: boolean }) | null;
}) {
  const { t } = useT();

  /* While the starter chips show, the screen is laid out like a chat: heading
     and chips sit in the middle of the panel and the composer is pinned to the
     bottom with its disclaimer. Without them (returning person, hidden) the
     usual centred heading + composer stays. */
  if (suggestions?.show) {
    return (
      <div className="flex flex-col items-center text-center w-full h-full" data-testid="welcome-pinned">
        <div className="flex-1 min-h-0 w-full flex flex-col items-center overflow-y-auto">
          {/* my-auto centres when there is room and lets the column scroll from the top when there is not (justify-center clipped the heading). */}
          <div className="my-auto w-full flex flex-col items-center py-4">
          <h1
            className="leading-[1.35] font-normal"
            style={{ fontFamily: 'var(--font-serif)', fontSize: 'clamp(26px, 3.2vw, 38px)', color: 'var(--heading-welcome)', margin: 0 }}
          >
            {t('welcome.title')}
          </h1>
          <div
            className="w-full"
            style={{
              marginTop: 24,
              maxWidth: 790,
              boxSizing: 'border-box',
              paddingInlineStart: 'var(--chat-pad-x, 20px)',
              paddingInlineEnd: 'var(--chat-pad-x, 20px)',
            }}
          >
            <div className="mx-auto" style={{ maxWidth: 'var(--chat-content-max)' }}>
              <FirstRunSuggestions onSelect={suggestions.onSelect} />
            </div>
          </div>
          </div>
        </div>
        {children && (
          <div className="w-full shrink-0" data-testid="welcome-composer-bottom" style={{ maxWidth: 790 }}>
            {children}
            <div style={{ marginTop: -12, paddingBottom: 12 }}>
              <ChatDisclaimer />
            </div>
          </div>
        )}
      </div>
    );
  }

  return (
    <div className="flex flex-col items-center text-center w-full">
      {/* Figma 5252:23277 — Hedvig Letters Serif Regular 38px / var(--text-body) */}
      <h1
        className="leading-[1.35] font-normal"
        style={{
          fontFamily: 'var(--font-serif)',
          fontSize: 'clamp(26px, 3.2vw, 38px)',
          color: 'var(--heading-welcome)',
          margin: 0,
        }}
      >
        {t('welcome.title')}
      </h1>

      {/* ChatInput slot — 30px below heading. 790px max-width matches prompt box. */}
      {children && (
        <div className="w-full" style={{ marginTop: 34, maxWidth: 790 }}>
          {children}
        </div>
      )}

    </div>
  );
}
