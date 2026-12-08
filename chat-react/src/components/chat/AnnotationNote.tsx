import * as React from 'react';
import { Check, X } from 'lucide-react';
import { useT } from '../../i18n/react';

/**
 * The editable note under an expanded annotation chip.
 *
 * Kept as its own component because it needs a draft of its own. The note
 * itself lives inside the preview iframe (the bridge's `selectedComments`) and
 * rides back out on every selection broadcast, so binding the field straight
 * to that value made the two fight on each keystroke. The draft is local until
 * it is committed or thrown away:
 *
 *   check → commit (if changed) and close the row
 *   X     → back to the saved note; with nothing to discard, close the row
 *
 * Both stay clickable: disabling them while the note was unchanged made them
 * look like dead buttons, since that is the state the row opens in.
 *
 * `value` changing from outside (another surface edited the same pick) resets
 * the draft, which is the honest outcome: the field shows what is stored.
 */
export function AnnotationNote({
  value,
  onSave,
  onClose,
  commitRef,
}: {
  value: string;
  onSave: (next: string) => void;
  onClose?: () => void;
  /** Lets the chip row's ✓ commit this draft too. */
  commitRef?: React.MutableRefObject<(() => void) | null>;
}) {
  const { t } = useT();
  const [draft, setDraft] = React.useState(value);
  React.useEffect(() => { setDraft(value); }, [value]);

  const dirty = draft.trim() !== (value || '').trim();
  const commit = () => { if (dirty) onSave(draft.trim()); onClose?.(); };
  /* Hand the chip row's ✓ the current commit from an effect, not the render
     body, and take it back on unmount: a stale handle pointed at a closed
     row's commit and kept the ✓ from reaching its own close fallback. */
  React.useEffect(() => {
    if (!commitRef) return;
    commitRef.current = commit;
    return () => { if (commitRef.current === commit) commitRef.current = null; };
  });
  const revert = () => { if (dirty) setDraft(value); else onClose?.(); };

  return (
    <div
      className="mt-2 rounded-[10px] ewb-note-in flex items-end"
      /* One row: the note, then its two actions beside it. The actions used
         to sit on a line of their own under the text, which roughly doubled
         the height of a one-line note for two 20px icons. */
      style={{ gap: 8, paddingBlock: '7px 7px', paddingInline: '10px 8px', backgroundColor: 'var(--surface-hover)', border: '1px solid var(--border-input)' }}
      onClick={(e) => e.stopPropagation()}
    >
      <textarea
        data-styled
        value={draft}
        rows={1}
        aria-label={t('chat.annotation.editNote')}
        onChange={(e) => setDraft(e.target.value)}
        onKeyDown={(e) => {
          e.stopPropagation();
          // Enter commits, Shift+Enter keeps its newline. Escape is the same
          // as the X: the saved note comes back.
          if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); commit(); }
          if (e.key === 'Escape') { e.preventDefault(); revert(); }
        }}
        style={{
          display: 'block',
          flex: 1,
          minWidth: 0,
          /* As tall as its text and no taller. WP admin's textarea rule set a
             min-height that left a blank line under a one-line note; a long
             note still grows, up to four lines, then scrolls. */
          minHeight: 0,
          height: 'auto',
          maxHeight: 76,
          fieldSizing: 'content',
          overflowY: 'auto',
          resize: 'none',
          margin: 0,
          padding: 0,
          background: 'transparent',
          border: 'none',
          outline: 'none',
          boxShadow: 'none',
          fontFamily: 'var(--font-system)',
          fontSize: 13,
          lineHeight: '19px',
          color: 'var(--text-body)',
          wordBreak: 'break-word',
        }}
      />

      <div className="flex items-center shrink-0" style={{ gap: 4 }}>
        <button
          type="button"
          data-styled
          onClick={revert}
          aria-label={dirty ? t('chat.annotation.discardChanges') : t('chat.annotation.closeNote')}
          title={dirty ? t('chat.annotation.discardChangesTitle') : t('common.close')}
          className="flex items-center justify-center rounded-[6px] transition-colors"
          style={{
            width: 20,
            height: 20,
            border: 'none',
            background: 'transparent',
            color: 'var(--text-muted)',
            cursor: 'pointer',
          }}
        >
          <X size={14} strokeWidth={2.4} />
        </button>
        <button
          type="button"
          data-styled
          className="ewb-note-save flex items-center justify-center rounded-[6px] transition-colors"
          onClick={commit}
          aria-label={t('chat.annotation.saveNote')}
          title={t('chat.annotation.saveTitle')}
          style={{
            width: 20,
            height: 20,
            border: 'none',
            background: 'var(--text-primary)',
            color: 'var(--bg-base)',
            cursor: 'pointer',
          }}
        >
          <Check size={14} strokeWidth={2.6} />
        </button>
      </div>
    </div>
  );
}
