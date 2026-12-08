import * as React from 'react';
import * as ReactDOM from 'react-dom';
import { Check } from 'lucide-react';
import { portalRoot } from '../../../utils/direction';
import { Input } from './ui';

/**
 * The Model field of "My own AI key": a text field that suggests the verified models.
 *
 * It replaces a native `<input list>` + `<datalist>`. The browser draws a datalist's popup itself, from its own idea of
 * where the input is, so inside this panel (a scrolling, animated column) it could land far from the field: below the
 * "Go live" button, off to the right. Nothing in the page's CSS can move it, and it ignores the design system's menu
 * styling. This list is drawn by the app, positioned from the input's own rectangle and re-placed on scroll and resize,
 * so it is always attached to the field, flips above it when there is no room below, and looks like every other menu.
 *
 * Any model id can still be typed: the suggestions only help.
 */

const GAP = 6;
const MENU_MAX_HEIGHT = 240;

interface Pos { left: number; top?: number; bottom?: number; width: number; maxHeight: number }

/** The suggestions that fit what is typed. A value that is already one of them (picked, or the placeholder echo) shows all. */
export function filterModels(options: string[], typed: string): string[] {
  const q = typed.trim().toLowerCase();
  if (!q || options.some((o) => o.toLowerCase() === q)) return options;
  return options.filter((o) => o.toLowerCase().includes(q));
}

export function ModelCombobox({
  value, onChange, options, placeholder, ariaLabel,
}: { value: string; onChange: (v: string) => void; options: string[]; placeholder?: string; ariaLabel?: string }) {
  const id = React.useId();
  const inputRef = React.useRef<HTMLInputElement>(null);
  const menuRef = React.useRef<HTMLDivElement>(null);
  const [open, setOpen] = React.useState(false);
  // The highlighted suggestion. -1 = none: Enter then keeps exactly what is typed, as a native datalist does. Only the
  // arrow keys or the pointer highlight one.
  const [active, setActive] = React.useState(-1);
  const [pos, setPos] = React.useState<Pos | null>(null);

  const shown = filterModels(options, value);
  const visible = open && shown.length > 0;

  // Place the menu from the input's own rectangle, and keep it there while the page scrolls or resizes.
  React.useEffect(() => {
    if (!visible) { setPos(null); return; }
    const place = () => {
      const el = inputRef.current;
      if (!el) return;
      const r = el.getBoundingClientRect();
      const width = Math.min(Math.max(r.width, 180), window.innerWidth - 16);
      const left = Math.min(Math.max(8, r.left), Math.max(8, window.innerWidth - width - 8));
      const below = window.innerHeight - r.bottom - GAP - 8;
      const above = r.top - GAP - 8;
      if (below >= Math.min(MENU_MAX_HEIGHT, 140) || below >= above) {
        setPos({ left, width, top: r.bottom + GAP, maxHeight: Math.max(80, Math.min(MENU_MAX_HEIGHT, below)) });
      } else {
        setPos({ left, width, bottom: window.innerHeight - r.top + GAP, maxHeight: Math.max(80, Math.min(MENU_MAX_HEIGHT, above)) });
      }
    };
    place();
    window.addEventListener('resize', place);
    window.addEventListener('scroll', place, true);
    return () => {
      window.removeEventListener('resize', place);
      window.removeEventListener('scroll', place, true);
    };
  }, [visible]);

  // A press outside the field and the menu closes it.
  React.useEffect(() => {
    if (!open) return;
    const onDown = (e: PointerEvent) => {
      const target = e.target as Node;
      if (inputRef.current?.contains(target) || menuRef.current?.contains(target)) return;
      setOpen(false);
    };
    document.addEventListener('pointerdown', onDown, true);
    return () => document.removeEventListener('pointerdown', onDown, true);
  }, [open]);

  React.useEffect(() => { setActive(-1); }, [value]);

  // Keep the highlighted suggestion in view when the arrow keys walk past the end of a list taller than the menu.
  React.useEffect(() => {
    if (!visible || active < 0) return;
    document.getElementById(`${id}-opt-${active}`)?.scrollIntoView?.({ block: 'nearest' });
  }, [visible, active, id]);

  // The input keeps focus through a pick (the option's mousedown is prevented), so there is nothing to re-focus: doing so
  // would fire onFocus and open the list again.
  const pick = (m: string) => {
    onChange(m);
    setOpen(false);
  };

  const onKeyDown = (e: React.KeyboardEvent<HTMLInputElement>) => {
    if (e.key === 'ArrowDown') {
      e.preventDefault();
      if (!visible) { setOpen(true); return; }
      setActive((i) => (i + 1) % shown.length);
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      if (!visible) { setOpen(true); return; }
      setActive((i) => (i <= 0 ? shown.length - 1 : i - 1));
    } else if (e.key === 'Enter') {
      // Pick only what the user highlighted. With nothing highlighted Enter just closes the list and the typed id stays.
      if (visible) {
        setOpen(false);
        if (active >= 0 && shown[active]) { e.preventDefault(); pick(shown[active]); }
      }
    } else if (e.key === 'Escape') {
      if (visible) { e.preventDefault(); e.stopPropagation(); setOpen(false); }
    } else if (e.key === 'Tab') {
      setOpen(false);
    }
  };

  const listId = `${id}-models`;

  return (
    <>
      <Input
        ref={inputRef}
        role="combobox"
        aria-expanded={visible}
        aria-controls={visible ? listId : undefined}
        aria-autocomplete="list"
        aria-activedescendant={visible && active >= 0 ? `${id}-opt-${active}` : undefined}
        aria-label={ariaLabel}
        autoComplete="off"
        spellCheck={false}
        value={value}
        placeholder={placeholder}
        onChange={(e) => { onChange(e.target.value); setOpen(true); }}
        onFocus={() => setOpen(true)}
        onClick={() => setOpen(true)}
        onKeyDown={onKeyDown}
      />
      {visible && pos && ReactDOM.createPortal(
        <div
          ref={menuRef}
          id={listId}
          role="listbox"
          className="ewb-lang-list overflow-y-auto"
          style={{
            position: 'fixed', left: pos.left, top: pos.top, bottom: pos.bottom, zIndex: 100000,
            width: pos.width, maxHeight: pos.maxHeight, boxSizing: 'border-box',
            background: 'var(--surface-menu)', border: '1px solid var(--border-composer)',
            borderRadius: 10, boxShadow: 'none', padding: 6,
            fontFamily: 'var(--font-content)',
          }}
        >
          {shown.map((m, i) => {
            const selected = m === value;
            return (
              <div
                key={m}
                id={`${id}-opt-${i}`}
                role="option"
                aria-selected={selected}
                // mousedown, not click: the input's blur must not close the list before the pick lands.
                onMouseDown={(e) => { e.preventDefault(); pick(m); }}
                onMouseEnter={() => setActive(i)}
                className="flex items-center justify-between gap-2 cursor-pointer rounded-[6px] px-[6px] py-[7px]"
                style={{
                  fontSize: 13,
                  color: selected ? 'var(--text-primary)' : 'var(--text-body)',
                  background: i === active ? 'var(--surface-hover)' : 'transparent',
                }}
              >
                <span className="truncate">{m}</span>
                {selected && <Check size={14} className="shrink-0" />}
              </div>
            );
          })}
        </div>,
        portalRoot(),
      )}
    </>
  );
}
