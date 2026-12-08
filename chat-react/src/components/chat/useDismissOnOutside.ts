import * as React from 'react';

/**
 * Closes a picker above the composer when the pointer goes down anywhere
 * outside the prompt box (`boundary`: the composer root, which holds the
 * pickers too), in place of a close button of its own.
 *
 * Pointerdown, not click, so it is gone before whatever was pressed
 * underneath reacts, as AttachMenu does. `paused` holds it while the picker
 * has its own overlay up (a connector's card): that overlay is outside the
 * box, and pressing in it must not put the list behind it away.
 */
export function useDismissOnOutside(
  open: boolean,
  boundary: React.RefObject<HTMLElement | null> | undefined,
  onClose: () => void,
  paused = false,
) {
  const close = React.useRef(onClose);
  close.current = onClose;

  React.useEffect(() => {
    if (!open || paused || !boundary) return;
    const onPointerDown = (e: PointerEvent) => {
      const box = boundary.current;
      if (box && !box.contains(e.target as Node)) close.current();
    };
    document.addEventListener('pointerdown', onPointerDown, true);
    return () => document.removeEventListener('pointerdown', onPointerDown, true);
  }, [open, paused, boundary]);
}
