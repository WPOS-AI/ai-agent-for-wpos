import * as React from 'react';
// import { Copy, MessageSquarePlus, X } from 'lucide-react';
// import { usePreview } from '../../context/PreviewContext';
// import { cn } from '../../utils/cn';

// Inspector overlay — hidden per UX decision.
// The original implementation is kept in the comment block below for easy restore.
export function InspectorOverlay() {
  return null;
}

/* ORIGINAL IMPLEMENTATION — restore by replacing the function above with this:

import * as React from 'react';
import { Copy, MessageSquarePlus, X } from 'lucide-react';
import { usePreview } from '../../context/PreviewContext';
import { cn } from '../../utils/cn';

export function InspectorOverlay() {
  const { hoveredElement, selectedElement, clearSelection } = usePreview();

  const display = selectedElement || hoveredElement;
  if (!display) return null;

  const isSelected = !!selectedElement;

  const handleCopySelector = () => {
    if (selectedElement?.cssSelector) {
      navigator.clipboard.writeText(selectedElement.cssSelector);
    }
  };

  return (
    <div
      className={cn(
        'border-t border-[var(--border)] bg-[var(--bg-surface)] shrink-0 overflow-auto',
        isSelected ? 'max-h-[200px]' : 'max-h-[80px]',
      )}
    >
      <div className="flex items-center gap-1.5 px-3 py-1.5 border-b border-[var(--border)]">
        <span className="text-[11px] font-mono text-[var(--inspector-active)]">
          {'<'}{display.tagName}
          {display.id && <span className="text-yellow-400">#{display.id}</span>}
          {display.classes.length > 0 && (
            <span className="text-green-400">.{display.classes.slice(0, 3).join('.')}</span>
          )}
          {'>'}
        </span>
        {display.textContent && (
          <span className="text-[10px] text-[var(--text-dim)] truncate flex-1 ms-1">
            {display.textContent.length > 40
              ? display.textContent.substring(0, 40) + '…'
              : display.textContent}
          </span>
        )}
        {isSelected && (
          <button
            onClick={clearSelection}
            className="text-[var(--text-dim)] hover:text-[var(--text-primary)] transition-colors ms-auto"
            title="Clear selection"
          >
            <X size={12} />
          </button>
        )}
      </div>
      {isSelected && selectedElement && (
        <div className="px-3 py-2 space-y-2">
          <div className="flex items-center gap-1.5">
            <span className="text-[10px] text-[var(--text-dim)] uppercase shrink-0">Selector</span>
            <code className="text-[10px] text-[var(--text-muted)] font-mono truncate flex-1">
              {selectedElement.cssSelector}
            </code>
          </div>
          {Object.keys(selectedElement.computedStyles).length > 0 && (
            <div className="flex flex-wrap gap-1">
              {Object.entries(selectedElement.computedStyles).slice(0, 6).map(([prop, val]) => (
                <span
                  key={prop}
                  className="inline-flex text-[9px] bg-[var(--bg-primary)] px-1.5 py-0.5 rounded border border-[var(--border)] text-[var(--text-muted)]"
                >
                  <span className="text-[var(--text-dim)]">{prop}:</span>
                  <span className="ms-0.5">{val}</span>
                </span>
              ))}
            </div>
          )}
          <div className="flex items-center gap-2 pt-1">
            <button
              onClick={handleCopySelector}
              className="flex items-center gap-1 text-[10px] text-[var(--text-muted)] hover:text-[var(--text-primary)] transition-colors"
            >
              <Copy size={10} />
              Copy selector
            </button>
          </div>
        </div>
      )}
    </div>
  );
}

*/
