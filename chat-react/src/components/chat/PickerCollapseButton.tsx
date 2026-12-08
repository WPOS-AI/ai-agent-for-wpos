import * as React from 'react';
import { ChevronUp } from 'lucide-react';

/** The collapse control at the right of a picker's search row (Skills, Library,
 *  Connectors) — the same chevron the Tasks panel header uses, so an open
 *  picker can be put away without hunting for Escape or an outside press. */
export function PickerCollapseButton({ onClose, label = 'Collapse' }: { onClose: () => void; label?: string }) {
  return (
    <button
      type="button"
      data-styled
      data-testid="picker-collapse"
      aria-label={label}
      title={label}
      onClick={onClose}
      className="flex items-center justify-center shrink-0"
      style={{ width: 32, height: 32, background: 'transparent', border: 'none', borderRadius: 6, cursor: 'pointer', color: 'var(--text-muted)', padding: 0 }}
    >
      <ChevronUp size={16} strokeWidth={2} />
    </button>
  );
}
