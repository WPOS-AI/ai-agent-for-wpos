import { afterEach, describe, it, expect, vi } from 'vitest';
import { cleanup, render, screen, fireEvent } from '@testing-library/react';
import { AnnotationNote } from './AnnotationNote';

/**
 * The note under an expanded annotation chip.
 *
 * The thing worth pinning: the note's real home is inside the preview iframe
 * (the bridge's `selectedComments`), and it re-broadcasts on every selection
 * change. So the field holds a LOCAL draft and only hands it over when the
 * user commits — otherwise an in-flight broadcast would overwrite what is
 * being typed. Discard means "back to what is stored", not "empty".
 */
afterEach(cleanup);

const note = () => screen.getByLabelText('Edit this note') as HTMLTextAreaElement;
const save = () => screen.getByLabelText('Save this note') as HTMLButtonElement;
const discard = () => screen.getByLabelText('Discard changes to this note') as HTMLButtonElement;

describe('AnnotationNote', () => {
  it('unchanged, both buttons close the row instead of sitting there dead', () => {
    const onSave = vi.fn();
    const onClose = vi.fn();
    render(<AnnotationNote value="make this green" onSave={onSave} onClose={onClose} />);
    expect(note().value).toBe('make this green');
    fireEvent.click(screen.getByLabelText('Close this note'));
    fireEvent.click(save());
    expect(onClose).toHaveBeenCalledTimes(2);
    expect(onSave).not.toHaveBeenCalled();
  });

  it('commits the edited note, trimmed', () => {
    const onSave = vi.fn();
    render(<AnnotationNote value="old" onSave={onSave} />);
    fireEvent.change(note(), { target: { value: '  new text  ' } });
    fireEvent.click(save());
    expect(onSave).toHaveBeenCalledWith('new text');
  });

  it('discards back to the stored note without saving', () => {
    const onSave = vi.fn();
    render(<AnnotationNote value="original" onSave={onSave} />);
    fireEvent.change(note(), { target: { value: 'scribble' } });
    fireEvent.click(discard());
    expect(note().value).toBe('original');
    expect(onSave).not.toHaveBeenCalled();
  });

  it('treats whitespace-only edits as no change, so nothing is committed', () => {
    const onSave = vi.fn();
    render(<AnnotationNote value="same" onSave={onSave} />);
    fireEvent.change(note(), { target: { value: '  same  ' } });
    fireEvent.click(save());
    expect(onSave).not.toHaveBeenCalled();
  });

  it('Enter commits; Shift+Enter is a newline, not a save', () => {
    const onSave = vi.fn();
    render(<AnnotationNote value="a" onSave={onSave} />);
    fireEvent.change(note(), { target: { value: 'b' } });

    fireEvent.keyDown(note(), { key: 'Enter', shiftKey: true });
    expect(onSave).not.toHaveBeenCalled();

    fireEvent.keyDown(note(), { key: 'Enter' });
    expect(onSave).toHaveBeenCalledWith('b');
  });

  it('Escape discards, same as the X', () => {
    const onSave = vi.fn();
    render(<AnnotationNote value="keep me" onSave={onSave} />);
    fireEvent.change(note(), { target: { value: 'throw away' } });
    fireEvent.keyDown(note(), { key: 'Escape' });
    expect(note().value).toBe('keep me');
    expect(onSave).not.toHaveBeenCalled();
  });

  it('follows the stored note when it changes underneath (another surface edited it)', () => {
    const { rerender } = render(<AnnotationNote value="first" onSave={vi.fn()} />);
    rerender(<AnnotationNote value="edited elsewhere" onSave={vi.fn()} />);
    expect(note().value).toBe('edited elsewhere');
  });

  it('keeps its keystrokes to itself, so the composer shortcuts do not fire', () => {
    const onKeyDown = vi.fn();
    render(<div onKeyDown={onKeyDown}><AnnotationNote value="x" onSave={vi.fn()} /></div>);
    fireEvent.keyDown(note(), { key: 'a', bubbles: true });
    expect(onKeyDown).not.toHaveBeenCalled();
  });
});
