/**
 * The live preview mirrors the site widget: launcher icon and colours, roundness, size, avatar,
 * and the owner's Custom CSS (applied, but stripped of anything that loads or runs).
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { cleanup, render } from '@testing-library/react';

vi.mock('../../../i18n/react', () => ({ useT: () => ({ t: (k: string) => k }) }));

import { WidgetPreview, safePreviewCss } from './WidgetPreview';

afterEach(cleanup);
const show = (theme = {}, customCss = '') => render(<WidgetPreview name="Ava" color="#3b5bdb" greeting="Hi there. How can I help?" theme={theme} customCss={customCss} />).container;
const root = (c: HTMLElement) => c.querySelector('.wpv') as HTMLElement;

describe('WidgetPreview', () => {
  it('unset icon keeps the avatar orb; a named icon replaces it; none is label only', () => {
    let c = show();
    expect(c.querySelector('.launch .oimg')).toBeInTheDocument();
    expect(c.querySelector('.launch .lic')).toBeNull();
    cleanup(); c = show({ launcher_icon: 'spark' });
    expect(c.querySelector('.launch .lic svg')).toBeInTheDocument();
    expect(c.querySelector('.launch .oimg')).toBeNull();
    cleanup(); c = show({ launcher_icon: 'none' });
    expect(c.querySelector('.launch .oimg')).toBeNull();
    expect(c.querySelector('.launch .lic')).toBeNull();
    expect(c.querySelector('.launch .ll')).toBeInTheDocument();
  });

  it('colours and sliders reach the preview as CSS variables', () => {
    const r = root(show({ accent: '#e8590c', panel_bg: '#111111', launcher_bg: '#222222', launcher_text: '#fafafa', radius: 8, launcher_size: 72, offset_x: 100, offset_y: 50, width: 500, height: 700, font_size: 18 }));
    expect(r.style.getPropertyValue('--accent')).toBe('#e8590c');
    expect(r.style.getPropertyValue('--surface')).toBe('#111111');
    expect(r.style.getPropertyValue('--lbg')).toBe('#222222');
    expect(r.style.getPropertyValue('--ltx')).toBe('#fafafa');
    expect(r.style.getPropertyValue('--r-sheet')).toBe('9px');
    // The frame keeps one fixed size whatever width / height say.
    expect(r.style.getPropertyValue('--pw')).toBe('');
    expect(r.style.getPropertyValue('--fz')).toBe('1.2');
    expect(r.style.getPropertyValue('--lh')).toBe('61px'); // button size 72 → (72 − 8) × 0.96
    expect(r.style.getPropertyValue('--ox-p')).toBe('30px'); // distance from side 100 → 30px in the frame
    expect(r.style.getPropertyValue('--oy-p')).toBe('15px');
  });

  it('applies custom CSS under the preview root', () => {
    const c = show({}, '.head { border-bottom: 3px solid red; }');
    expect(c.querySelector('style')?.textContent).toContain('.wpv{.head { border-bottom: 3px solid red; }}');
  });

  it('strips what loads or runs from custom CSS', () => {
    const css = safePreviewCss('@import url(https://x.test/a.css); .a{background:url(https://x.test/i.png)} .b{background:url(data:image/png;base64,AA)} </style><script>');
    expect(css).not.toMatch(/@import|https:|<|>/);
    expect(css).toContain('data:image/png');
  });
});
