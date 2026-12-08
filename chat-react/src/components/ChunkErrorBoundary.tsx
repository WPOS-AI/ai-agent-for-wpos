import * as React from 'react';
import { t as translate } from '../i18n';

/**
 * Catches a lazy panel that failed to load (or threw while rendering) so the
 * failure stays inside that panel. Without it React 18 unmounts the whole
 * root and the Command Center goes blank.
 */
interface Props { children: React.ReactNode; label?: string }
interface State { failed: boolean }

export class ChunkErrorBoundary extends React.Component<Props, State> {
  state: State = { failed: false };

  static getDerivedStateFromError(): State {
    return { failed: true };
  }

  componentDidCatch(error: unknown) {
    console.error('[WPOS] panel failed to load', error);
  }

  render() {
    if (!this.state.failed) return this.props.children;
    return (
      <div role="alert" className="flex flex-1 flex-col items-center justify-center gap-3 p-6 text-center text-[13px] text-[var(--text-muted)]">
        <p>{translate('format.chunk.failed', { label: this.props.label ?? translate('format.chunk.thisPanel') })}</p>
        <button
          type="button"
          onClick={() => window.location.reload()}
          className="rounded-md border border-[var(--border-input)] px-3 py-1.5 text-[var(--text-primary)]"
        >
          {translate('format.chunk.reload')}
        </button>
      </div>
    );
  }
}
