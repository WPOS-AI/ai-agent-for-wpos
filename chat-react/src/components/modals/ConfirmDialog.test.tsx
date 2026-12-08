/**
 * The confirm dialog sits on the design-system modal and its buttons survive
 * WP admin's `button { background: none !important }` reset: they are painted
 * by id-scoped !important classes, not Tailwind/inline fills (which is how
 * Cancel and Delete ended up as bare white text). Every colour is a token.
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { ConfirmDialog } from './ConfirmDialog';
import source from './ConfirmDialog.tsx?raw';
import css from '../../styles/globals.css?raw';

afterEach(cleanup);

const setup = (variant?: 'danger' | 'default') => {
  const onConfirm = vi.fn();
  const onCancel = vi.fn();
  render(
    <ConfirmDialog
      title="Delete conversation"
      message="This conversation and all its messages will be permanently deleted."
      variant={variant}
      onConfirm={onConfirm}
      onCancel={onCancel}
    />,
  );
  return { onConfirm, onCancel };
};

describe('ConfirmDialog behaviour', () => {
  it('is a labelled, described modal that focuses the confirm action', () => {
    setup();
    const dialog = screen.getByRole('dialog', { name: 'Delete conversation' });
    expect(dialog).toHaveAttribute('aria-modal', 'true');
    expect(dialog).toHaveAccessibleDescription(/permanently deleted/);
    expect(screen.getByRole('button', { name: 'Delete' })).toHaveFocus();
  });

  it('Delete confirms, Cancel and Escape cancel', () => {
    const { onConfirm, onCancel } = setup();
    fireEvent.click(screen.getByRole('button', { name: 'Delete' }));
    expect(onConfirm).toHaveBeenCalledOnce();
    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    fireEvent.keyDown(window, { key: 'Escape' });
    expect(onCancel).toHaveBeenCalledTimes(2);
  });

  it('portals to <body> above the WP admin bar, so the WP strips are dimmed too', () => {
    // The chat root is fixed and stops at the admin bar/menu; inside it the
    // scrim could only dim the chat.
    const root = document.createElement('div');
    root.id = 'wpos-chat-root';
    document.body.appendChild(root);
    render(
      <ConfirmDialog title="Delete conversation" message="m" onConfirm={() => {}} onCancel={() => {}} />,
      { container: root },
    );
    const overlay = screen.getByRole('dialog').closest('.ewb-dialog-portal') as HTMLElement;
    // It mounts in the portal container (which carries the app's text
    // direction): a plain block sitting directly on <body>, with no stacking
    // context of its own, so the overlay's z-index still competes with the
    // WP admin bar exactly as a direct child of <body> would.
    const host = overlay.parentElement as HTMLElement;
    expect(host.id).toBe('wpos-portal-root');
    expect(host.parentElement).toBe(document.body);
    expect(host.style.position).toBe('');
    expect(host.style.zIndex).toBe('');
    expect(host.style.transform).toBe('');
    expect(root).not.toContainElement(overlay);
    expect(overlay).toHaveClass('fixed', 'inset-0');
    // WP admin bar is z-index 99999.
    expect(Number(overlay.style.zIndex)).toBeGreaterThan(99999);
    root.remove();
  });

  it('danger uses the danger button, default the primary one', () => {
    setup('danger');
    expect(screen.getByRole('button', { name: 'Delete' })).toHaveClass('ewb-dialog-btn', 'ewb-dialog-btn--danger');
    expect(screen.getByRole('button', { name: 'Cancel' })).toHaveClass('ewb-dialog-btn');
    expect(screen.getByRole('button', { name: 'Cancel' })).not.toHaveClass('ewb-dialog-btn--danger');
    cleanup();
    setup('default');
    expect(screen.getByRole('button', { name: 'Delete' })).toHaveClass('ewb-dialog-btn--primary');
  });
});

describe('ConfirmDialog design system', () => {
  it('the card is the design-system modal, from tokens only', () => {
    expect(source).toContain("background: 'var(--surface-composer)', boxShadow: 'var(--modal-ring)'");
    expect(source).toContain('rounded-[18px]');
    // No hard-coded colours and no Tailwind fills WP would strip.
    expect(source).not.toMatch(/#[0-9a-f]{3,8}\b|rgba?\(/i);
    expect(source).not.toMatch(/\bbg-\[var|hover:bg-/);
  });

  it('the buttons are painted by id-scoped !important token rules', () => {
    const rule = (sel: string) => {
      const at = css.indexOf(`.ewb-dialog-portal ${sel} {`);
      expect(at, sel).toBeGreaterThan(-1);
      return css.slice(at, css.indexOf('}', at));
    };
    const base = rule('button.ewb-dialog-btn');
    expect(base).toContain('background: transparent !important;');
    expect(base).toContain('color: var(--text-body) !important;');
    expect(base).toContain('border: 1px solid var(--border-composer) !important;');
    const danger = rule('button.ewb-dialog-btn--danger');
    expect(danger).toContain('color-mix(in srgb, var(--danger-strong) 14%, transparent) !important;');
    expect(danger).toContain('color: var(--danger-strong) !important;');
    const primary = rule('button.ewb-dialog-btn--primary');
    expect(primary).toContain('background: var(--btn-primary-bg) !important;');
    expect(primary).toContain('color: var(--btn-primary-text) !important;');
    expect(rule('button.ewb-dialog-btn:focus-visible')).toContain('outline: 1px solid var(--text-dim) !important;');
  });
});
