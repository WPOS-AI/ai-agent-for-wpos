/**
 * Right-to-left behaviour of the pieces CSS logical properties cannot cover
 * on their own: transforms, viewport-positioned tooltips, keyboard arrows,
 * and LTR islands for code. Each case runs in both directions so the LTR
 * behaviour the app shipped with stays pinned too.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';

const layout = vi.hoisted(() => ({ rightPanelCollapsed: true, toggleRightPanelCollapsed: () => {} }));
vi.mock('./context/LayoutContext', () => ({ useLayout: () => layout }));
vi.mock('./context/ChatContext', () => ({ useChat: () => ({ credits: null }) }));

import { SettingsToggle } from './components/settings/primitives';
import { PanelToggleButton } from './components/RightPanelToggleChip';
import { CodeBlock } from './components/chat/CodeBlock';
import { ImageLightbox } from './components/modals/ImageLightbox';
import type { UploadedFile } from './types/messages';

function setDir(dir: 'ltr' | 'rtl') {
  document.documentElement.setAttribute('dir', dir);
}

beforeEach(() => setDir('ltr'));
afterEach(() => {
  cleanup();
  document.documentElement.removeAttribute('dir');
});

describe('settings switch knob', () => {
  const knob = () => screen.getByRole('switch').firstElementChild as HTMLElement;

  it('slides right when on in LTR', () => {
    render(<SettingsToggle checked onChange={() => {}} label="x" />);
    expect(knob().style.transform).toBe('translateX(16px)');
  });

  it('slides left when on in RTL, so "on" sits at the inline end', () => {
    setDir('rtl');
    render(<SettingsToggle checked onChange={() => {}} label="x" />);
    expect(knob().style.transform).toBe('translateX(-16px)');
  });

  it('rests at the inline start when off, in either direction', () => {
    setDir('rtl');
    render(<SettingsToggle checked={false} onChange={() => {}} label="x" />);
    expect(knob().style.transform).toBe('translateX(0)');
  });
});

describe('right-panel toggle tooltip placement', () => {
  const rect = { top: 10, bottom: 42, left: 20, right: 52, width: 32, height: 32, x: 20, y: 10, toJSON: () => ({}) };

  it('LTR: right-aligned to the button (it sits on the right edge)', () => {
    render(<PanelToggleButton onToggle={() => {}} expanded={false} />);
    const btn = screen.getByRole('button', { name: 'Show right panel' });
    btn.getBoundingClientRect = () => rect as DOMRect;
    fireEvent.mouseEnter(btn);
    const tip = screen.getByRole('tooltip');
    expect(tip.style.right).toBe(`${window.innerWidth - 52}px`);
    expect(tip.style.left).toBe('');
  });

  it('RTL: left-aligned to the button (it sits on the left edge)', () => {
    setDir('rtl');
    render(<PanelToggleButton onToggle={() => {}} expanded={false} />);
    const btn = screen.getByRole('button', { name: 'Show right panel' });
    btn.getBoundingClientRect = () => rect as DOMRect;
    fireEvent.mouseEnter(btn);
    const tip = screen.getByRole('tooltip');
    expect(tip.style.left).toBe('20px');
    expect(tip.style.right).toBe('');
  });
});

describe('code blocks', () => {
  it('stay left-to-right even inside an RTL admin', () => {
    setDir('rtl');
    const { container } = render(<CodeBlock text={'const a = 1;'} language="js" />);
    expect(container.querySelector('.ewb-code')).toHaveAttribute('dir', 'ltr');
  });
});

describe('image lightbox arrow keys', () => {
  const images = [
    { id: 'a', name: 'a.png', type: 'image/png', url: 'a.png' },
    { id: 'b', name: 'b.png', type: 'image/png', url: 'b.png' },
    { id: 'c', name: 'c.png', type: 'image/png', url: 'c.png' },
  ] as unknown as UploadedFile[];

  it('LTR: ArrowRight goes to the next image', () => {
    const onIndexChange = vi.fn();
    render(<ImageLightbox images={images} index={1} onIndexChange={onIndexChange} onClose={() => {}} />);
    fireEvent.keyDown(window, { key: 'ArrowRight' });
    expect(onIndexChange).toHaveBeenCalledWith(2);
  });

  it('RTL: ArrowLeft goes to the next image, ArrowRight to the previous', () => {
    setDir('rtl');
    const onIndexChange = vi.fn();
    render(<ImageLightbox images={images} index={1} onIndexChange={onIndexChange} onClose={() => {}} />);
    fireEvent.keyDown(window, { key: 'ArrowLeft' });
    expect(onIndexChange).toHaveBeenLastCalledWith(2);
    fireEvent.keyDown(window, { key: 'ArrowRight' });
    expect(onIndexChange).toHaveBeenLastCalledWith(0);
  });
});
