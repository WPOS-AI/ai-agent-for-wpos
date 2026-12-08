import * as React from 'react';
import { ArrowUpRight } from 'lucide-react';

interface FollowUpSuggestionsProps {
  suggestions: string[];
  onSelect: (text: string) => void;
}

/**
 * Contextual follow-up suggestion chips shown after AI completes a response.
 * Clicking a chip sends it as a new user message.
 * Chips fade in with a staggered animation for polish.
 */
export function FollowUpSuggestions({ suggestions, onSelect }: FollowUpSuggestionsProps) {
  if (suggestions.length === 0) return null;

  return (
    <div className="flex flex-wrap gap-2 mt-1 animate-in fade-in duration-300">
      {suggestions.map((text, i) => (
        <button
          key={i}
          onClick={() => onSelect(text)}
          className="group flex items-center gap-1.5 px-3 py-1.5 rounded-full
            bg-[var(--surface-composer)] border border-[var(--border-input)] hover:border-[var(--border-composer)] hover:bg-[var(--surface-hover)]
            text-[13px] text-[var(--text-muted)] hover:text-[var(--text-body)]
            transition-all duration-150 cursor-pointer"
          style={{ animationDelay: `${i * 75}ms` }}
        >
          <span>{text}</span>
          <ArrowUpRight
            size={12}
            className="opacity-0 group-hover:opacity-100 transition-opacity duration-150 shrink-0"
          />
        </button>
      ))}
    </div>
  );
}
