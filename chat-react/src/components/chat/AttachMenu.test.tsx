import { afterEach, describe, it, expect, vi } from 'vitest';
import { cleanup, render, screen, fireEvent } from '@testing-library/react';
import { AttachMenu } from './AttachMenu';

/**
 * The composer's + menu. What is pinned here is the behaviour that is easy to
 * regress by hand: that picking an item both acts AND closes, that dismissal
 * happens on pointerdown (before the thing underneath reacts), that the
 * keyboard can drive it without a mouse, and which way it opens.
 */
afterEach(cleanup);

/* Render into an anchor whose rect we choose, which is the only input the
   direction is decided from. jsdom reports 768px of viewport. */
const setupAtY = (top: number, height = 40) => {
  const anchor = document.createElement('div');
  const rect = { top, bottom: top + height, left: 0, right: 0, width: 0, height, x: 0, y: top };
  anchor.getBoundingClientRect = () => ({ ...rect, toJSON: () => rect }) as DOMRect;
  document.body.appendChild(anchor);
  render(<AttachMenu open onClose={vi.fn()} onSelect={vi.fn()} />, { container: anchor });
  return screen.getByRole('menu');
};

const setup = (over: Partial<React.ComponentProps<typeof AttachMenu>> = {}) => {
  const onClose = vi.fn();
  const onSelect = vi.fn();
  render(<AttachMenu open onClose={onClose} onSelect={onSelect} {...over} />);
  return { onClose, onSelect };
};

describe('AttachMenu', () => {
  it('drops under the + on the new-task screen, where the composer is centred', () => {
    const menu = setupAtY(380);
    expect(menu.style.top, 'hangs off the button, leaving the welcome copy above it alone').toBeTruthy();
    expect(menu.style.bottom).toBe('');
  });

  it('opens upward in a conversation, where the composer is pinned to the bottom', () => {
    const menu = setupAtY(700);
    /* 28px below the button: dropping down would put the whole list off the
       bottom of the panel. */
    expect(menu.style.bottom).toBeTruthy();
    expect(menu.style.top).toBe('');
  });

  it('renders nothing when closed', () => {
    render(<AttachMenu open={false} onClose={vi.fn()} onSelect={vi.fn()} />);
    expect(screen.queryByRole('menu')).toBeNull();
  });

  it('offers the four ways to attach something', () => {
    setup();
    const labels = screen.getAllByRole('menuitem').map((el) => el.textContent);
    expect(labels).toEqual(['Upload a file', 'Add from the library', 'Use skill', 'Use connector']);
  });

  it('acts and closes on a pick', () => {
    const { onSelect, onClose } = setup();
    fireEvent.click(screen.getByText('Use skill'));
    expect(onSelect).toHaveBeenCalledWith('skills');
    expect(onClose).toHaveBeenCalled();
  });

  it('closes on a pointerdown outside, and not on one inside', () => {
    const { onClose } = setup();
    fireEvent.pointerDown(screen.getByRole('menu'));
    expect(onClose).not.toHaveBeenCalled();

    fireEvent.pointerDown(document.body);
    expect(onClose).toHaveBeenCalled();
  });

  it('leaves closing to its own button: pressing the + (shown as X) does not also dismiss it', () => {
    /* The + and the menu share a wrapper, as in the composer. The menu used to
       count the button as outside, so the X closed it on pointerdown and the
       button's click that followed reopened it. */
    const onClose = vi.fn();
    render(
      <div>
        <button type="button" aria-label="toggle">+</button>
        <AttachMenu open onClose={onClose} onSelect={vi.fn()} />
      </div>,
    );
    fireEvent.pointerDown(screen.getByLabelText('toggle'));
    expect(onClose).not.toHaveBeenCalled();
    // Anywhere else still dismisses it.
    fireEvent.pointerDown(document.body);
    expect(onClose).toHaveBeenCalledTimes(1);
  });

  it('closes on Escape', () => {
    const { onClose } = setup();
    fireEvent.keyDown(document, { key: 'Escape' });
    expect(onClose).toHaveBeenCalled();
  });

  it('walks with the arrows and picks with Enter', () => {
    const { onSelect } = setup();
    fireEvent.keyDown(document, { key: 'ArrowDown' });
    fireEvent.keyDown(document, { key: 'ArrowDown' });
    fireEvent.keyDown(document, { key: 'Enter' });
    expect(onSelect).toHaveBeenCalledWith('skills');
  });

  it('wraps from the top upward to the last item', () => {
    const { onSelect } = setup();
    fireEvent.keyDown(document, { key: 'ArrowUp' });
    fireEvent.keyDown(document, { key: 'Enter' });
    expect(onSelect).toHaveBeenCalledWith('connectors');
  });
});
