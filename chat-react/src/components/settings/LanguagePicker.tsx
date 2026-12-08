import React from 'react';
import { createPortal } from 'react-dom';
import { Check, ChevronDown } from 'lucide-react';
import { LANGUAGES, matchLanguage, type Language } from '../../i18n/languages';
import { translatedLanguages } from '../../i18n';
import { useT } from '../../i18n/react';
import { alignToInlineEnd, getDirection, portalRoot } from '../../utils/direction';

/* The menu is as wide as the trigger so their edges line up. A trigger narrower
   than this still gets a menu wide enough to read, aligned at its inline end. */
const MENU_MIN_WIDTH = 200;

/* Only languages that actually ship a translation (English plus every
   locales/<code>.json) are offered. A language without a catalog used to be
   listed anyway and just showed English, which read as a broken choice. The list
   follows the files on disk, so adding a catalog adds the language here with no
   other change. languages.ts keeps its full table: it still names, matches and
   sets the direction of any locale (a stored choice, the WordPress language). */
const OFFERED_LANGUAGES: readonly Language[] = (() => {
  const shipped = new Set(translatedLanguages());
  return LANGUAGES.filter((l) => shipped.has(l.code));
})();
const MENU_MAX_HEIGHT = 360;
const GAP = 6;

/**
 * Settings → Language dropdown. Lists every language that has a translation
 * under its own name (العربية, اردو, हिन्दी…), with "Auto" (the WordPress
 * language) first and a search box. `value` is 'auto' or a language code.
 *
 * The list is portaled and fixed-positioned from the trigger's rect. Drawn
 * inside the card it sat UNDER the Settings cards that follow, so a click on
 * any option over them landed on the card and nothing was picked. It opens
 * upward when there isn't room below, is exactly as wide as the trigger, and
 * lines up with it on both edges (it edge-aligns on the inline-end side when the
 * trigger is narrower than MENU_MIN_WIDTH). Row text and the check mark sit on
 * the trigger's own 12px padding, so the label and the chevron line up.
 */
export function LanguagePicker({
  value,
  wordpressLocale,
  onChange,
}: {
  value: string;
  /** The WordPress user locale ('ar', 'fr_FR'…), what Auto resolves to. */
  wordpressLocale: string;
  onChange: (code: string) => void;
}) {
  const { t } = useT();
  const [open, setOpen] = React.useState(false);
  const [query, setQuery] = React.useState('');
  const [pos, setPos] = React.useState<{ left: number; width: number; top?: number; bottom?: number; maxHeight: number } | null>(null);
  const triggerRef = React.useRef<HTMLButtonElement>(null);
  const menuRef = React.useRef<HTMLDivElement>(null);
  const searchRef = React.useRef<HTMLInputElement>(null);

  // Place the menu under (or above) the trigger; re-place on scroll/resize.
  React.useLayoutEffect(() => {
    if (!open) { setPos(null); return; }
    const place = () => {
      const el = triggerRef.current;
      if (!el) return;
      const r = el.getBoundingClientRect();
      const width = Math.min(Math.max(r.width, MENU_MIN_WIDTH), window.innerWidth - 16);
      const left = alignToInlineEnd(r, width, getDirection(el));
      const below = window.innerHeight - r.bottom - GAP - 8;
      const above = r.top - GAP - 8;
      if (below >= Math.min(MENU_MAX_HEIGHT, 220) || below >= above) {
        setPos({ left, width, top: r.bottom + GAP, maxHeight: Math.min(MENU_MAX_HEIGHT, below) });
      } else {
        setPos({ left, width, bottom: window.innerHeight - r.top + GAP, maxHeight: Math.min(MENU_MAX_HEIGHT, above) });
      }
    };
    place();
    window.addEventListener('resize', place);
    window.addEventListener('scroll', place, true);
    return () => {
      window.removeEventListener('resize', place);
      window.removeEventListener('scroll', place, true);
    };
  }, [open]);

  // Close on a press outside both the trigger and the (portaled) menu.
  React.useEffect(() => {
    if (!open) return;
    const onDown = (e: PointerEvent) => {
      const target = e.target as Node;
      if (triggerRef.current?.contains(target) || menuRef.current?.contains(target)) return;
      setOpen(false);
    };
    document.addEventListener('pointerdown', onDown, true);
    return () => document.removeEventListener('pointerdown', onDown, true);
  }, [open]);

  React.useEffect(() => {
    if (open) { setQuery(''); searchRef.current?.focus(); }
  }, [open, pos !== null]);

  // Auto names the language you will actually see: the WordPress language when it
  // is offered, otherwise English (its UI falls back to English anyway).
  const wordpressMatch = matchLanguage(wordpressLocale);
  const autoLanguage = (wordpressMatch && OFFERED_LANGUAGES.some((l) => l.code === wordpressMatch.code) ? wordpressMatch : null) ?? LANGUAGES[0];
  const autoLabel = t('settings.language.auto', { name: autoLanguage.nativeName });
  const selected = value === 'auto' ? null : matchLanguage(value);
  const triggerLabel = selected ? selected.nativeName : autoLabel;

  const q = query.trim().toLowerCase();
  const matches = (l: Language) => !q
    || l.nativeName.toLowerCase().includes(q)
    || l.englishName.toLowerCase().includes(q)
    || l.code.toLowerCase().startsWith(q);
  const list = OFFERED_LANGUAGES.filter(matches);
  const showAuto = !q || autoLabel.toLowerCase().includes(q) || 'auto'.includes(q);

  const pick = (code: string) => { setOpen(false); if (code !== value) onChange(code); };

  const row = (code: string, label: React.ReactNode, active: boolean, lang?: string, hint?: string) => (
    <div
      key={code}
      role="option"
      aria-selected={active}
      tabIndex={0}
      lang={lang}
      title={hint}
      onClick={() => pick(code)}
      onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pick(code); } }}
      className="ewb-bidi flex items-center justify-between gap-2 cursor-pointer rounded-[6px] px-[6px] py-[7px] hover:bg-[var(--surface-hover)]"
      style={{ fontSize: 13, color: active ? 'var(--text-primary)' : 'var(--text-body)' }}
    >
      <span className="truncate">{label}</span>
      {active && <Check size={14} className="shrink-0" />}
    </div>
  );

  return (
    <div style={{ width: 240, maxWidth: '100%', minWidth: 0 }}>
      <button
        ref={triggerRef}
        type="button"
        data-styled
        aria-haspopup="listbox"
        aria-expanded={open}
        aria-label={t('settings.language.title')}
        onClick={() => setOpen((v) => !v)}
        className="ewb-lang-trigger flex w-full items-center justify-between gap-2 cursor-pointer"
        style={{
          height: 40, padding: '0 12px', borderRadius: 8,
          background: 'var(--B3-DM)', border: '1px solid var(--B6-DM)',
          color: 'var(--G3-DM)', fontSize: 13, fontFamily: 'var(--font-content)',
        }}
      >
        <span className="truncate" lang={selected?.code}>{triggerLabel}</span>
        <ChevronDown size={14} className="shrink-0" style={{ color: 'var(--text-dim)' }} />
      </button>
      {open && pos && createPortal(
        <div
          ref={menuRef}
          className="flex flex-col"
          style={{
            position: 'fixed', left: pos.left, top: pos.top, bottom: pos.bottom, zIndex: 100000,
            width: pos.width, maxHeight: pos.maxHeight,
            background: 'var(--surface-menu)', border: '1px solid var(--border-composer)',
            borderRadius: 10, boxShadow: 'none', padding: 6,
            fontFamily: 'var(--font-content)',
          }}
        >
          <input
            ref={searchRef}
            data-styled
            className="ewb-lang-search"
            type="text"
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            onKeyDown={(e) => { if (e.key === 'Escape') setOpen(false); }}
            placeholder={t('settings.language.searchPlaceholder')}
            aria-label={t('settings.language.searchPlaceholder')}
            style={{
              height: 32, padding: '0 5px', marginBottom: 6, borderRadius: 6, fontSize: 13, flexShrink: 0,
              background: 'var(--B3-DM)', border: '1px solid var(--B6-DM)', color: 'var(--text-body)', outline: 'none',
            }}
          />
          <div role="listbox" aria-label={t('settings.language.title')} className="ewb-lang-list overflow-y-auto" style={{ minHeight: 0 }}>
            {showAuto && row('auto', autoLabel, value === 'auto')}
            {list.map((l) => row(l.code, l.nativeName, value !== 'auto' && selected?.code === l.code, l.code, l.englishName))}
            {!showAuto && list.length === 0 && (
              <div style={{ padding: '8px 6px', fontSize: 13, color: 'var(--text-dim)' }}>{t('settings.language.noMatch')}</div>
            )}
          </div>
        </div>,
        portalRoot(),
      )}
    </div>
  );
}
