import * as React from 'react';
import { useT } from '../../i18n/react';

/**
 * "Drive" pixel-grid loader (from beautifului.dev Loading State): a 3x3 grid of
 * 4px squares pulsing 0.15 -> 1 -> 0.15 on a horizontal wave.
 *
 * Cycle was 0.65s, which read as frantic on a long task; 1.3s is calm but still
 * visibly alive in a one-second text turn. Delays are the original stagger
 * scaled by the same factor (x2) so the wave keeps its shape.
 */
const DRIVE_CYCLE_S = 1.3;
const DRIVE_DELAYS = [0.18, 0.36, 0.54, 0, 0.18, 0.36, 0.18, 0.36, 0.54];

export function DriveLoader({ size = 4 }: { size?: number }) {
  return (
    <div
      aria-hidden
      style={{ display: 'grid', gridTemplateColumns: `repeat(3, ${size}px)`, gap: '1.5px', flexShrink: 0 }}
    >
      {DRIVE_DELAYS.map((d, i) => (
        <span
          key={i}
          style={{
            width: size, height: size, borderRadius: 1,
            background: 'currentColor', opacity: 0.15,
            animation: `wpos-pixel-on ${DRIVE_CYCLE_S}s ${d}s infinite`,
          }}
        />
      ))}
    </div>
  );
}

/**
 * A working-state word: muted with a bright "flash" sweeping across (shimmer-text,
 * from beautifului.dev), and a quick vertical flip whenever the word changes.
 * `font` lets callers match the surrounding type (e.g. tool rows).
 */
export function ShimmerFlipText({ text, flipKey, size = 15, weight = 500, truncate = false }: { text: string; flipKey?: string; size?: number; weight?: number; truncate?: boolean }) {
  return (
    <span style={{ display: 'inline-block', minWidth: 0, maxWidth: truncate ? '100%' : undefined }}>
      <span
        key={flipKey ?? text}
        className={truncate ? 'truncate block' : 'whitespace-nowrap'}
        style={{
          display: truncate ? 'block' : 'inline-block',
          fontSize: size,
          fontWeight: weight,
          lineHeight: '26px',
          transformOrigin: 'center',
          backgroundImage:
            'linear-gradient(90deg, #7C7C7C 35%, var(--text-primary) 50%, #7C7C7C 65%)',
          backgroundSize: '200% 100%',
          WebkitBackgroundClip: 'text',
          backgroundClip: 'text',
          color: 'transparent',
          animation:
            'wpos-verb-flip 500ms cubic-bezier(0.23,1,0.32,1) both, wpos-shimmer-text 2.4s linear infinite',
        }}
      >
        {text}
      </span>
    </span>
  );
}

interface WaitingMessageProps {
  isFirstMessage?: boolean;
  label?: string;
}

/**
 * WPOS working indicator: Drive pixel-grid loader + the REAL current stage.
 *
 * `label` is the backend's live processing_stage ("Loading tools…", "Starting
 * workspace…", "Thinking", or a custom message). We show it verbatim and flip to
 * the next one only when it actually changes — no fixed-timer cycle of generic
 * verbs, which used to display things that weren't happening (e.g. "Drafting"
 * while a tool was reading a widget). Falls back to "Thinking" before the first
 * stage arrives. The pulsing loader carries the sense of motion, so a stable
 * word is honest, not static-feeling.
 */
export function WaitingMessage({ label }: WaitingMessageProps) {
  const { t } = useT();
  const text = label && label.trim() ? label : t('spinner.thinking');
  return (
    <div className="flex items-center gap-2" role="status" aria-label={t('spinner.working')} aria-live="polite" style={{ color: 'var(--text-body)' }}>
      <DriveLoader />
      <ShimmerFlipText text={text} flipKey={text} />
    </div>
  );
}
