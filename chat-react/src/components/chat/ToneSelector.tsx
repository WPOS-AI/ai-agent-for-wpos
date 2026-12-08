import * as React from 'react';
import { cn } from '../../utils/cn';
import { useT } from '../../i18n/react';

const TONES = [
  { id: 'professional', labelKey: 'composer.tone.professional' },
  { id: 'casual', labelKey: 'composer.tone.casual' },
  { id: 'technical', labelKey: 'composer.tone.technical' },
  { id: 'creative', labelKey: 'composer.tone.creative' },
] as const;

export type ToneId = typeof TONES[number]['id'];

interface ToneSelectorProps {
  selected: ToneId | null;
  onSelect: (tone: ToneId | null) => void;
  className?: string;
}

export function ToneSelector({ selected, onSelect, className }: ToneSelectorProps) {
  const { t } = useT();
  return (
    <div className={cn('flex items-center gap-1.5', className)}>
      {TONES.map((tone) => {
        const isActive = selected === tone.id;
        return (
          <button
            key={tone.id}
            onClick={() => onSelect(isActive ? null : tone.id)}
            className={cn(
              'px-2.5 py-1 rounded-full text-[11px] font-medium transition-all',
              'border',
              isActive
                ? 'bg-[var(--bg-surface)] border-[var(--text-muted)] text-[var(--text-primary)]'
                : 'border-transparent text-[var(--text-dim)] hover:text-[var(--text-muted)] hover:border-[var(--border)]',
            )}
          >
            {t(tone.labelKey)}
          </button>
        );
      })}
    </div>
  );
}
