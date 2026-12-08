import { describe, it, expect } from 'vitest';
// `?raw` rather than node:fs: the app's tsconfig carries Vite's types, not
// Node's, and inspectorBridgeWorking.test.ts reads its source the same way.
import src from './ChatInput.tsx?raw';

/**
 * The file-type badge on an attachment thumbnail ("PNG", "PDF") in the
 * composer must theme its background and its label TOGETHER.
 *
 * A light-mode pass once switched only the label to --text-primary and left
 * the background as a hard-coded dark scrim, so in light mode the badge read
 * black on black. The fix makes it the Files panel's chip, token for token:
 * --overlay-chip-bg behind --text-primary, a dark scrim with a light label in
 * dark mode and a white chip with a dark label in light.
 *
 * This reads the source rather than rendering ChatInput, which needs the whole
 * chat runtime to mount; what it pins is the pairing, which is the thing that
 * broke.
 */

/** Each badge: the label span plus the dozen lines above it (its container). */
function badges(): string[] {
  const lines = src.split(/\r?\n/);
  return lines
    .map((l, i) => (l.includes('>{ext}</span>') ? lines.slice(Math.max(0, i - 12), i + 1).join('\n') : null))
    .filter((b): b is string => b !== null);
}

describe('attachment file-type badge', () => {
  it('exists in the composer (the guard is watching something)', () => {
    expect(badges().length).toBeGreaterThanOrEqual(2);
  });

  it('takes its background and its label from the same themed pair', () => {
    for (const b of badges()) {
      expect(b, 'background comes from the chip token').toContain('var(--overlay-chip-bg)');
      expect(b, 'label comes from the matching text token').toContain('var(--text-primary)');
      // The regression: a fixed dark scrim under a themed label.
      expect(b).not.toMatch(/backgroundColor:\s*'rgba\(5,\s*5,\s*5/);
    }
  });
});
