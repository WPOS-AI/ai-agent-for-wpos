import * as React from 'react';

/**
 * The scroll container of the pickers above the composer (Use connector, Use
 * skill, Add from the library), with the design system's scroll fades: the
 * Files panel list's, 24px at the top once the list has moved and 56px at the
 * bottom while there is more below, from the surface to transparent.
 *
 * Each fade shows only when it means something: the top one never dims the
 * first row at rest, and the bottom one never dims the last row of a list
 * that fits or has been scrolled to its end.
 *
 * The fades are laid OVER the list from a wrapper, not placed inside it as
 * the Files panel does with sticky anchors: these lists are flex columns with
 * a gap, and extra children would add spacing. Clicks pass straight through.
 */
export function ScrollFadeList({
  children,
  className = 'ewb-lib-scroll-y',
  style,
  surface = 'var(--surface-composer)',
}: {
  children: React.ReactNode;
  className?: string;
  style?: React.CSSProperties;
  /** What the list sits on; the fades run from this to transparent. */
  surface?: string;
}) {
  const ref = React.useRef<HTMLDivElement>(null);
  const [fades, setFades] = React.useState({ top: false, bottom: false });

  // 2px of slack for sub-pixel rounding, as the Files panel allows.
  const measure = React.useCallback(() => {
    const el = ref.current;
    if (!el) return;
    const top = el.scrollTop > 2;
    const bottom = el.scrollHeight - el.scrollTop - el.clientHeight > 2;
    setFades((prev) => (prev.top === top && prev.bottom === bottom ? prev : { top, bottom }));
  }, []);

  /* After every render: rows arriving, a search narrowing the list, a section
     expanding. Three layout reads, and the state only changes when a fade
     actually flips, so this cannot loop. */
  React.useLayoutEffect(measure);

  /* The pickers open by animating their height, so the list's own size moves
     after the content has settled; that is what this catches. */
  React.useEffect(() => {
    const el = ref.current;
    if (!el || typeof ResizeObserver === 'undefined') return;
    const ro = new ResizeObserver(measure);
    ro.observe(el);
    return () => ro.disconnect();
  }, [measure]);

  const fade = (edge: 'top' | 'bottom'): React.CSSProperties => ({
    position: 'absolute',
    left: 0,
    right: 0,
    [edge]: 0,
    height: edge === 'top' ? 24 : 56,
    background: `linear-gradient(to ${edge === 'top' ? 'bottom' : 'top'}, ${surface} 0%, transparent 100%)`,
    pointerEvents: 'none',
    zIndex: 2,
  });

  return (
    <div style={{ position: 'relative' }}>
      <div ref={ref} onScroll={measure} className={className} style={style}>
        {children}
      </div>
      {fades.top && <div aria-hidden data-testid="scroll-fade-top" style={fade('top')} />}
      {fades.bottom && <div aria-hidden data-testid="scroll-fade-bottom" style={fade('bottom')} />}
    </div>
  );
}
