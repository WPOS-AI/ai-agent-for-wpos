import * as React from 'react';
import { ScrollFadeList } from './ScrollFadeList';
import { PickerCollapseButton } from './PickerCollapseButton';
import { useDismissOnOutside } from './useDismissOnOutside';
import { Check, Puzzle, Search } from 'lucide-react';
import { useSkills } from '../../hooks/useSkills';
import type { SkillListEntry } from '../../services/skillsApi';
import { shortDescription } from '../../utils/shortDescription';
import { useT } from '../../i18n/react';

/* Yours first: a skill you wrote is the one you are looking for, and the
   built-ins are a long tail you scroll to. */
const SECTIONS: readonly { origin: SkillListEntry['origin']; labelKey: string }[] = [
  { origin: 'user', labelKey: 'composer.skills.sectionYours' },
  { origin: 'workspace', labelKey: 'composer.skills.sectionWorkspace' },
  { origin: 'builtin', labelKey: 'composer.skills.sectionBuiltin' },
];

/** The id ChatContext gives a skill pill, so a tile can tell whether its own
 *  skill is already on the message. */
const pillId = (name: string) => `skill:${name}`;

/**
 * The skills strip above the composer, built to match the library picker: the
 * skills themselves rather than a list of categories to drill into, sections
 * that scroll sideways, and a pick that toggles.
 *
 * A skill has no thumbnail, so the tile is its name over its description. That
 * makes it wider than a library tile and a little shorter, which is the only
 * place the two designs part company.
 */
export function SkillPicker({
  open,
  onClose,
  onAttach,
  onDetach,
  attached,
  boundary,
}: {
  open: boolean;
  onClose: () => void;
  /** The prompt box. A press outside it puts the strip away; there is no
   *  close button of its own. Escape still closes it. */
  boundary?: React.RefObject<HTMLElement | null>;
  onAttach: (skill: SkillListEntry) => void;
  onDetach: (attachedId: string) => void;
  attached: ReadonlyArray<{ id: string }>;
}) {
  const { t } = useT();
  const { skills, loading, refresh } = useSkills();
  useDismissOnOutside(open, boundary, onClose);
  const [query, setQuery] = React.useState('');
  /* readOnly until focused, the same autofill guard the other two pickers
     carry: a bare text field is a target for saved-username autofill. */
  const [searchFocused, setSearchFocused] = React.useState(false);
  React.useEffect(() => { if (!open) { setQuery(''); setSearchFocused(false); } }, [open]);

  /* Revalidate every time the strip opens. The picker stays mounted with the
     composer, so its one mount-time fetch usually runs before the first chat
     session has installed the built-ins into the workspace, and comes back
     empty. Without this the strip kept that empty answer ("No skills yet.")
     until a skill create/delete happened to refetch. refresh() coalesces with
     any fetch already in flight. */
  const [revalidating, setRevalidating] = React.useState(false);
  React.useEffect(() => {
    if (!open) return;
    let live = true;
    setRevalidating(true);
    refresh().finally(() => { if (live) setRevalidating(false); });
    return () => { live = false; };
  }, [open, refresh]);
  const busy = loading || revalidating;

  const groups = React.useMemo(() => {
    const q = query.trim().toLowerCase();
    const all = (skills ?? []).filter((k) => !q
      || k.name.toLowerCase().includes(q)
      || (k.description || '').toLowerCase().includes(q));
    return SECTIONS
      .map((s) => ({ ...s, items: all.filter((k) => k.origin === s.origin) }))
      .filter((g) => g.items.length > 0);
  }, [skills, query]);

  const attachedOf = React.useCallback(
    (k: SkillListEntry) => attached.find((f) => f.id === pillId(k.name)),
    [attached],
  );

  React.useEffect(() => {
    if (!open) return;
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') { e.preventDefault(); onClose(); }
    };
    document.addEventListener('keydown', onKey, true);
    return () => document.removeEventListener('keydown', onKey, true);
  }, [open, onClose]);

  const pick = React.useCallback((k: SkillListEntry) => {
    const already = attachedOf(k);
    if (already) { onDetach(already.id); return; }
    onAttach(k);
  }, [attachedOf, onAttach, onDetach]);

  const emptyStyle: React.CSSProperties = {
    padding: '14px 4px',
    fontFamily: 'var(--font-geist)',
    fontSize: 13,
    color: 'var(--text-muted)',
  };

  const tile = (k: SkillListEntry) => {
    const picked = !!attachedOf(k);
    return (
      <div
        key={k.name}
        role="option"
        aria-selected={picked}
        tabIndex={0}
        title={k.description || k.name}
        onClick={() => pick(k)}
        onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pick(k); } }}
        data-testid="skill-item"
        className="flex flex-col cursor-pointer transition-colors"
        style={{
          position: 'relative',
          width: '100%',
          borderRadius: 10,
          overflow: 'hidden',
          backgroundColor: 'var(--surface-composer)',
          border: '1px solid var(--border-composer)',
          padding: '10px 12px',
          gap: 3,
          boxShadow: picked ? 'inset 0 0 0 2px var(--status-update-accent)' : 'none',
          transition: 'box-shadow 140ms ease',
        }}
      >
        {picked && (
          <span
            aria-hidden
            className="absolute flex items-center justify-center"
            style={{
              top: 4,
              insetInlineEnd: 4,
              width: 16,
              height: 16,
              borderRadius: '50%',
              background: 'var(--status-update-accent)',
              color: 'var(--bg-base)',
            }}
          >
            <Check size={11} strokeWidth={3} />
          </span>
        )}

        <span className="flex items-center min-w-0" style={{ gap: 6 }}>
          <span className="shrink-0 flex items-center" style={{ color: 'var(--text-muted)' }}>
            <Puzzle size={13} strokeWidth={2} />
          </span>
          <span
            className="truncate"
            data-testid="skill-name"
            style={{
              fontFamily: 'var(--font-geist)',
              fontWeight: 500,
              fontSize: 12,
              lineHeight: '16px',
              color: 'var(--text-body)',
            }}
          >
            {k.name}
          </span>
        </span>

        {/* Two lines of the description: enough to tell two similarly named
            skills apart, without the tile becoming a paragraph. */}
        <span
          className="truncate"
          style={{
            fontFamily: 'var(--font-geist)',
            fontSize: 10,
            lineHeight: '13px',
            color: 'var(--text-muted)',
          }}
        >
          {shortDescription(k.name, k.description)}
        </span>
      </div>
    );
  };

  return (
    <div
      className="grid"
      style={{
        transition: 'grid-template-rows 260ms cubic-bezier(0.16, 1, 0.3, 1), margin-bottom 260ms cubic-bezier(0.16, 1, 0.3, 1)',
        gridTemplateRows: open ? '1fr' : '0fr',
        marginBottom: open ? 6 : 0,
      }}
    >
      <div style={{ overflow: 'hidden' }}>
        <div
          role="listbox"
          aria-label={t('composer.attach.skills')}
          className="relative"
          style={{
            backgroundColor: 'var(--surface-composer)',
            /* The welcome screen centres the composer's contents and every
               row in here inherited it. Stated once at the panel root so
               nothing inside has to think about it. */
            textAlign: 'start',
            borderRadius: 14,
            border: '1px solid var(--border-composer)',
            boxSizing: 'border-box',
            overflow: 'hidden',
            opacity: open ? 1 : 0,
            transition: 'opacity 200ms ease',
          }}
        >
          {/* Search bar, matching the other pickers. No close button: a press
              outside the prompt box, or Escape, puts the strip away. */}
          <div className="flex items-center" style={{ padding: '10px 10px 0', gap: 8 }}>
            <div
              className="flex items-center"
              style={{
                flex: 1,
                minWidth: 0,
                height: 32,
                backgroundColor: 'var(--surface-hover)',
                borderRadius: 6,
                padding: '0 9px',
                gap: 6,
              }}
            >
              <Search size={14} color="var(--text-placeholder)" strokeWidth={2} />
              <input
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                readOnly={!searchFocused}
                onFocus={() => setSearchFocused(true)}
                placeholder={t('composer.skills.searchPlaceholder')}
                aria-label={t('composer.skills.searchPlaceholder')}
                data-testid="skill-search"
                name="wpos-skill-picker-search"
                autoComplete="off"
                autoCorrect="off"
                autoCapitalize="off"
                spellCheck={false}
                data-1p-ignore
                data-lpignore="true"
                className="ewb-connector-search-input flex-1 bg-transparent outline-none border-none"
                style={{
                  fontFamily: 'var(--font-content)',
                  fontSize: 13,
                  fontWeight: 500,
                  lineHeight: '16px',
                  color: 'var(--G1-DM)',
                  padding: 0,
                  margin: 0,
                }}
              />
            </div>
            <PickerCollapseButton onClose={onClose} />
          </div>

          {/* The design system's scroll fades, shared by the three pickers
              above the composer: see ScrollFadeList. */}
          <ScrollFadeList
            style={{
              display: 'flex',
              flexDirection: 'column',
              gap: 12,
              padding: 10,
              maxHeight: 320,
              overflowY: 'auto',
              scrollbarWidth: 'none',
            }}
          >
            {busy && groups.length === 0 && (
              <span style={emptyStyle}>{t('composer.skills.loading')}</span>
            )}
            {!busy && groups.length === 0 && !query.trim() && (
              <span style={emptyStyle}>{t('composer.skills.empty')}</span>
            )}
            {!busy && groups.length === 0 && query.trim() && (
              <span style={emptyStyle}>{t('composer.skills.noMatches')}</span>
            )}

            {groups.map((g) => (
              <div key={g.origin} data-testid={`skill-section-${g.origin}`}>
                <div
                  style={{
                    textAlign: 'start',
                    padding: '0 2px 6px',
                    fontFamily: 'var(--font-geist)',
                    fontWeight: 500,
                    fontSize: 11,
                    lineHeight: '14px',
                    letterSpacing: '0.02em',
                    color: 'var(--text-muted)',
                  }}
                >
                  {t(g.labelKey)}
                </div>
                <div style={{ display: 'flex', flexDirection: 'column', gap: 6 }}>
                  {g.items.map(tile)}
                </div>
              </div>
            ))}
          </ScrollFadeList>
        </div>
      </div>
    </div>
  );
}
