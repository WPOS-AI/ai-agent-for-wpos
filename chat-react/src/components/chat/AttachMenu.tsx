import * as React from 'react';
import { Paperclip } from 'lucide-react';
import { IconFolder, IconStarsTab, IconConnectors } from '../panels/RightPanelTabsBar';
import { useT } from '../../i18n/react';

export type AttachMenuAction = 'upload' | 'library' | 'skills' | 'connectors';

type Item = {
  id: AttachMenuAction;
  labelKey: string;
  Icon: React.ComponentType;
};

/* Upload is the one row that opens no panel, so it keeps a glyph of its own.
   The other three borrow the exact mark of the tab they lead to - Files,
   Skills, Connectors - because a row and the panel it opens reading as two
   different things is how a menu stops being a map of the app. */
const IconUpload = () => <Paperclip size={16} strokeWidth={1.6} />;

/* Order is by reach: the two that attach something to THIS message first, then
   the two that open a panel to pick from. */
const ITEMS: readonly Item[] = [
  { id: 'upload', labelKey: 'composer.attach.upload', Icon: IconUpload },
  { id: 'library', labelKey: 'composer.attach.library', Icon: IconFolder },
  { id: 'skills', labelKey: 'composer.attach.skills', Icon: IconStarsTab },
  { id: 'connectors', labelKey: 'composer.attach.connectors', Icon: IconConnectors },
];

/* How far the menu sits off the button. Small, because the anchor is the
   button itself: a wider gap read as two unrelated things rather than one
   control that had opened. */
const OFFSET = 6;

/* Four 36px rows, 6px of padding either side, plus that offset. Fixed, so the
   fit can be decided without measuring the menu. */
const MENU_HEIGHT = ITEMS.length * 36 + 12 + OFFSET;

/**
 * The composer's + menu.
 *
 * Opens DOWNWARD from the + whenever the menu fits below it, which is what a
 * menu hanging off a button is expected to do, and upward only when there is
 * no room. The two cases that matters for are the two the composer has: on
 * the new-task screen it is centred, so the list drops under the button and
 * the welcome copy above it stays readable; in a running conversation it is
 * pinned to the bottom of the panel, nothing fits below, and the menu goes up
 * the way it always did. Measured, not keyed off which screen it is, so a
 * short window on the new-task screen behaves too. Chrome matches
 * SlashCommandMenu, the other menu that opens from this row, so the two read
 * as one control.
 *
 * Dismissal is pointerdown rather than click, so the menu is gone before
 * whatever was clicked underneath reacts.
 */
export function AttachMenu({
  open,
  onClose,
  onSelect,
}: {
  open: boolean;
  onClose: () => void;
  onSelect: (action: AttachMenuAction) => void;
}) {
  const { t } = useT();
  const [active, setActive] = React.useState(0);
  const [dropDown, setDropDown] = React.useState(false);
  const menuRef = React.useRef<HTMLDivElement>(null);

  /* Measured off the anchor the menu is positioned against, before paint, so
     it never renders in the wrong place and jumps. ITEMS is fixed, so the
     height is known without measuring the menu itself. */
  React.useLayoutEffect(() => {
    if (!open) return;
    const anchor = menuRef.current?.parentElement;
    if (!anchor) return;
    const box = anchor.getBoundingClientRect();
    const below = window.innerHeight - box.bottom;
    const above = box.top;
    /* Down when it fits. Up is the fallback, not the default - and if neither
       side fits, the roomier one, so the list is at worst clipped rather than
       opening into the edge it is furthest from. */
    setDropDown(below >= MENU_HEIGHT || below > above);
  }, [open]);

  // A fresh open starts at the top, rather than wherever the last one ended.
  React.useEffect(() => { if (open) setActive(0); }, [open]);

  React.useEffect(() => {
    if (!open) return;
    const onPointerDown = (e: PointerEvent) => {
      /* Outside means outside the menu's ANCHOR too: the + button that opens
         it lives in the same wrapper. Counting the button as outside made its
         close (the rotated X) close the menu on pointerdown and then reopen
         it on the click that followed, since the button toggles. The button
         does its own closing. */
      const anchor = menuRef.current?.parentElement ?? menuRef.current;
      if (!anchor?.contains(e.target as Node)) onClose();
    };
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') { e.preventDefault(); onClose(); return; }
      if (e.key === 'ArrowDown') { e.preventDefault(); setActive((i) => (i + 1) % ITEMS.length); }
      if (e.key === 'ArrowUp') { e.preventDefault(); setActive((i) => (i - 1 + ITEMS.length) % ITEMS.length); }
      if (e.key === 'Enter') { e.preventDefault(); onSelect(ITEMS[active].id); onClose(); }
    };
    document.addEventListener('pointerdown', onPointerDown, true);
    document.addEventListener('keydown', onKey, true);
    return () => {
      document.removeEventListener('pointerdown', onPointerDown, true);
      document.removeEventListener('keydown', onKey, true);
    };
  }, [open, onClose, onSelect, active]);

  if (!open) return null;

  return (
    <div
      ref={menuRef}
      role="menu"
      aria-label={t('composer.attach.menuLabel')}
      className="ewb-attach-menu absolute start-0 z-50"
      style={{
        ...(dropDown
          ? { top: `calc(100% + ${OFFSET}px)` }
          : { bottom: `calc(100% + ${OFFSET}px)` }),
        minWidth: 232,
        padding: '6px 0',
        backgroundColor: 'var(--surface-composer)',
        border: '1px solid var(--border-composer)',
        borderRadius: 12,
        /* No shadow, as SlashCommandMenu, the other menu off this row: the
           border and the raised surface are what lift it. Even a soft one
           read as a dark smudge around the box against the dark page. */
        boxShadow: 'none',
      }}
    >
      {ITEMS.map((item, i) => {
        const { Icon } = item;
        return (
          <div
            key={item.id}
            role="menuitem"
            tabIndex={-1}
            onClick={() => { onSelect(item.id); onClose(); }}
            onMouseEnter={() => setActive(i)}
            className="flex items-center gap-3 cursor-pointer"
            style={{
              /* Inset and rounded, so the highlight is a pill INSIDE the menu.
                 Full-bleed, the first row’s highlight ran under the 6px of
                 top padding and stopped square against a 12px rounded corner,
                 which read as a gap above it rather than as a selection. */
              margin: '0 6px',
              padding: '9px 10px',
              borderRadius: 8,
              backgroundColor: i === active ? 'var(--border-composer)' : 'transparent',
              color: 'var(--text-body)',
              fontFamily: 'var(--font-geist)',
              fontSize: 13,
              fontWeight: 500,
              lineHeight: '18px',
            }}
          >
            <Icon />
            <span className="whitespace-nowrap">{t(item.labelKey)}</span>
          </div>
        );
      })}
    </div>
  );
}
