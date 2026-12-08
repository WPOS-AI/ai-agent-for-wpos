// `?raw` rather than node:fs: this tsconfig carries Vite's types, not Node's.
import { describe, expect, it } from 'vitest';
import src from './App.tsx?raw';

describe('the credits chip does not cover chat text', () => {
  it('the chat column reserves the chip row while the chip overlays the chat (panel collapsed)', () => {
    expect(src).toMatch(/const CHIP_ROW_HEIGHT = 50;/);
    expect(src).toMatch(/!panelVisible && !allPanelsHidden\(\) \? \{ paddingTop: CHIP_ROW_HEIGHT/);
  });
  it('the chip overlay uses the same height, so the two cannot drift apart', () => {
    expect(src).toMatch(/height: CHIP_ROW_HEIGHT,\s+display: 'flex',/);
  });
});
