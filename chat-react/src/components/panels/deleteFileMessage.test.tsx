/**
 * Pins the Files panel's single-file delete confirmation against long names.
 * An upload name is one unbroken token (`q8XKOIyw5DJG4GON…-da4be105.png`), so as
 * plain message text it ran straight out of the modal. The name now renders
 * middle-truncated (start + last 12 chars, so the extension stays) inside a box
 * capped at the message width, and the dialog's message wraps anything that is
 * still unbreakable.
 */
import { afterEach, describe, expect, it } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import { DeleteFileMessage } from './MediaGalleryPanel';
import { ConfirmDialog } from '../modals/ConfirmDialog';

afterEach(cleanup);

const LONG = 'q8XKOIyw5DJG4GONqpo4mRr8rzyR3c_vs_KSnEdRIVJDJsHZPjzOw0itHkUABahzVULPJE7-da4be105.png';

describe('delete confirmation with a long file name', () => {
  it('middle-truncates the name inside a width-capped box, quotes included', () => {
    render(<ConfirmDialog title="Delete this file?" message={<DeleteFileMessage name={LONG} />} onConfirm={() => {}} onCancel={() => {}} />);
    const box = screen.getByTestId('delete-file-name');
    // Capped at the message width; only the head shrinks (it carries the "…").
    expect(box.style.maxWidth).toBe('100%');
    expect(box.style.overflow).toBe('hidden');
    const [head, tail] = Array.from(box.querySelectorAll('span')) as HTMLElement[];
    expect(head.style.textOverflow).toBe('ellipsis');
    expect(head.textContent).toBe(LONG.slice(0, -12));
    expect(tail.textContent).toBe('da4be105.png');
    expect(tail.style.flexShrink).toBe('0');
    // The locale's quote marks sit inside the box, so they never wrap away.
    expect(box.textContent).toBe(`"${LONG}"`);
    expect(box.title).toBe(LONG);
    // Kept out of session replay: the dialog sits outside the Files panel.
    expect(box.classList.contains('ph-no-capture')).toBe(true);
    // The rest of the sentence is still there, after the name.
    const message = document.getElementById('confirm-dialog-message')!;
    expect(message.textContent).toBe(`"${LONG}" will be permanently deleted. This can't be undone.`);
    // Buttons are untouched.
    expect(screen.getByRole('button', { name: 'Cancel' })).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Delete' })).toBeTruthy();
  });

  it('leaves a short name whole', () => {
    render(<DeleteFileMessage name="logo.png" />);
    const box = screen.getByTestId('delete-file-name');
    expect(box.querySelectorAll('span')).toHaveLength(0);
    expect(box.textContent).toBe('"logo.png"');
  });

  it('the dialog message wraps any unbroken text instead of overflowing', () => {
    render(<ConfirmDialog title="t" message={'x'.repeat(300)} onConfirm={() => {}} onCancel={() => {}} />);
    expect(document.getElementById('confirm-dialog-message')!.className).toContain('[overflow-wrap:anywhere]');
  });
});
