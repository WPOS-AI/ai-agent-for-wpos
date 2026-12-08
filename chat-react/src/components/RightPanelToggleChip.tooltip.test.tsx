/**
 * Hovering the right-panel toggle says what a click will do, styled like the
 * left sidebar's tooltip: "Open panel" while the panel is closed, "Close
 * panel" while it is open. It hides on press, and the native `title` is gone
 * so there is only one tooltip.
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';

const layout = vi.hoisted(() => ({ rightPanelCollapsed: true, toggleRightPanelCollapsed: () => {} }));
vi.mock('../context/LayoutContext', () => ({ useLayout: () => layout }));
vi.mock('../context/ChatContext', () => ({ useChat: () => ({ credits: null }) }));

import { PanelToggleButton } from './RightPanelToggleChip';

afterEach(cleanup);

describe('the right-panel toggle tooltip', () => {
  it('panel closed: hovering shows "Open panel", leaving hides it', () => {
    render(<PanelToggleButton onToggle={() => {}} expanded={false} />);
    const btn = screen.getByRole('button', { name: 'Show right panel' });
    expect(screen.queryByRole('tooltip')).toBeNull();
    fireEvent.mouseEnter(btn);
    expect(screen.getByRole('tooltip')).toHaveTextContent('Open panel');
    fireEvent.mouseLeave(btn);
    expect(screen.queryByRole('tooltip')).toBeNull();
  });

  it('panel open: hovering shows "Close panel"', () => {
    render(<PanelToggleButton onToggle={() => {}} expanded />);
    fireEvent.mouseEnter(screen.getByRole('button', { name: 'Hide right panel' }));
    expect(screen.getByRole('tooltip')).toHaveTextContent('Close panel');
  });

  it('in the tabs bar (no onToggle) it follows rightPanelCollapsed', () => {
    layout.rightPanelCollapsed = false;
    render(<PanelToggleButton />);
    fireEvent.mouseEnter(screen.getByRole('button', { name: 'Hide right panel' }));
    expect(screen.getByRole('tooltip')).toHaveTextContent('Close panel');
    layout.rightPanelCollapsed = true;
  });

  it('hides on press, and has no native title doubling it', () => {
    render(<PanelToggleButton onToggle={() => {}} expanded={false} />);
    const btn = screen.getByRole('button', { name: 'Show right panel' });
    expect(btn).not.toHaveAttribute('title');
    fireEvent.mouseEnter(btn);
    fireEvent.mouseDown(btn);
    expect(screen.queryByRole('tooltip')).toBeNull();
  });
});
