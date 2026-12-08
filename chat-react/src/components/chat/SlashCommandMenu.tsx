import * as React from 'react';
import type { SlashCommand } from '../../constants/slashCommands';
import { t as translate } from '../../i18n';
import { useT } from '../../i18n/react';

/**
 * The `/` command palette that opens above the composer (kanban #1290).
 *
 * Styling follows the notification stack (Figma 8391:4446) so the composer
 * area keeps one visual language: var(--surface-composer) fill over a backdrop blur, var(--border-composer)
 * hairline, 12px radius, Geist 14/18, #797979 for secondary text and var(--text-body)
 * for the active row. It sits in the same slot the banners use, so a palette
 * and a banner can never fight for the same space.
 *
 * Purely presentational — selection state, filtering and execution live in the
 * composer (see ChatInput), which owns the textarea's keyboard handling.
 */

export interface SlashRow {
  /** Stable key + what gets executed by the caller. */
  key: string;
  /** Left-hand label, e.g. "/settings" or a conversation title. */
  label: string;
  /** Right-hand description. */
  description?: string;
}

export function toRow(c: SlashCommand): SlashRow {
  return { key: c.name, label: `/${c.name}`, description: translate(c.descriptionKey) };
}

export function SlashCommandMenu({
  rows,
  activeIndex,
  heading,
  emptyLabel,
  onPick,
  onHover,
}: {
  rows: SlashRow[];
  activeIndex: number;
  /** Shown above the list when in a submenu (e.g. "Resume a conversation"). */
  heading?: string;
  emptyLabel?: string;
  onPick: (index: number) => void;
  onHover: (index: number) => void;
}) {
  const { t } = useT();
  const listRef = React.useRef<HTMLDivElement>(null);

  // Keep the highlighted row in view when arrowing past the fold.
  React.useEffect(() => {
    const el = listRef.current?.querySelector<HTMLElement>(`[data-slash-index="${activeIndex}"]`);
    el?.scrollIntoView({ block: 'nearest' });
  }, [activeIndex]);

  return (
    <div
      data-slash-menu
      role="listbox"
      aria-label={heading ?? t('composer.slash.menuLabel')}
      className="mb-[6px] overflow-hidden"
      style={{
        backgroundColor: 'var(--surface-composer)',
        backdropFilter: 'blur(16px)',
        WebkitBackdropFilter: 'blur(16px)',
        border: '1px solid var(--border-composer)',
        borderRadius: 12,
        boxSizing: 'border-box',
      }}
    >
      {heading && (
        <div
          style={{
            fontFamily: 'Geist, var(--font-content)',
            fontSize: 12,
            fontWeight: 500,
            color: '#6E6E6E',
            padding: '10px 16px 6px',
          }}
        >
          {heading}
        </div>
      )}

      <div ref={listRef} style={{ maxHeight: 264, overflowY: 'auto' }}>
        {rows.length === 0 ? (
          <div
            style={{
              fontFamily: 'Geist, var(--font-content)',
              fontSize: 14,
              color: '#6E6E6E',
              padding: '12px 16px',
            }}
          >
            {emptyLabel ?? t('composer.slash.noMatches')}
          </div>
        ) : (
          rows.map((r, i) => {
            const active = i === activeIndex;
            return (
              <div
                key={r.key}
                data-slash-index={i}
                role="option"
                aria-selected={active}
                onMouseEnter={() => onHover(i)}
                /* mousedown, not click: the textarea keeps focus and a click
                   would first blur it, closing the menu before the pick
                   lands. preventDefault stops the blur entirely. */
                onMouseDown={(e) => { e.preventDefault(); onPick(i); }}
                className="flex items-center justify-between gap-4 cursor-pointer"
                style={{
                  padding: '9px 16px',
                  backgroundColor: active ? 'var(--border-composer)' : 'transparent',
                }}
              >
                <span
                  className="truncate"
                  style={{
                    fontFamily: 'Geist, var(--font-content)',
                    fontSize: 14,
                    lineHeight: '18px',
                    fontWeight: 500,
                    color: active ? 'var(--text-body)' : 'var(--text-faint)',
                    flexShrink: 0,
                    maxWidth: '55%',
                  }}
                >
                  {r.label}
                </span>
                {r.description && (
                  <span
                    className="truncate"
                    style={{
                      fontFamily: 'Geist, var(--font-content)',
                      fontSize: 13,
                      lineHeight: '18px',
                      color: '#6E6E6E',
                      textAlign: 'end',
                      minWidth: 0,
                    }}
                  >
                    {r.description}
                  </span>
                )}
              </div>
            );
          })
        )}
      </div>

      {/* Key hints — the palette is keyboard-first, so say so. */}
      <div
        className="flex items-center gap-3"
        style={{
          borderTop: '1px solid var(--border-composer)',
          padding: '7px 16px',
          fontFamily: 'Geist, var(--font-content)',
          fontSize: 11,
          color: '#5E5E5E',
        }}
      >
        <span>↑↓ {t('composer.slash.hintNavigate')}</span>
        <span>↵ {t('composer.slash.hintSelect')}</span>
        <span>esc {t('composer.slash.hintDismiss')}</span>
      </div>
    </div>
  );
}
