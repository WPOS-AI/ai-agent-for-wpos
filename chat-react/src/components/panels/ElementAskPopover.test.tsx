/**
 * The "Describe the change to this element" card over the preview.
 *
 * It opens for a pick made while inspect is on. Turning inspect off unmounts
 * it; turning inspect on again mounts it with the earlier pick still selected,
 * and that must NOT pop the old pick's card back open with nothing newly
 * selected. A new pick after that opens it as usual.
 */
import * as React from 'react';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

type Pick = { pageKey?: string; cssSelector: string; textContent: string; comment?: string; boundingRect: { x: number; y: number; width: number; height: number } };
const preview = vi.hoisted(() => ({ selectedElements: [] as Pick[] }));
const chat = vi.hoisted(() => ({ sendMessage: vi.fn() }));

vi.mock('../../context/PreviewContext', () => ({
  usePreview: () => ({ selectedElements: preview.selectedElements, clearSelection: vi.fn(), inspectorMode: true }),
}));
vi.mock('../../context/ChatContext', () => ({
  useChat: () => ({ sendMessage: chat.sendMessage, steerRun: vi.fn(), isProcessing: false }),
}));
vi.mock('../../context/LayoutContext', () => ({
  useLayout: () => ({ activeRightPanel: 'page-preview', rightPanelCollapsed: false }),
}));
vi.mock('../../utils/buildElementReference', () => ({
  buildElementReferenceBlock: (el: Pick) => `${el.cssSelector} note=${el.comment ?? ''}`,
}));

import { ElementAskPopover } from './ElementAskPopover';

const pick = (name: string): Pick => ({
  cssSelector: `#${name}`, textContent: name, boundingRect: { x: 40, y: 40, width: 200, height: 40 },
});

function Host() {
  const iframeRef = React.useRef<HTMLIFrameElement>(null);
  return (
    <>
      <iframe ref={iframeRef} title="preview" />
      <ElementAskPopover iframeRef={iframeRef} />
    </>
  );
}

const card = () => screen.queryByPlaceholderText('Describe the change to this element...');

beforeEach(() => {
  preview.selectedElements = [];
  chat.sendMessage.mockReset();
  // jsdom lays nothing out: give the preview a real box so the card can place itself.
  vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockReturnValue(
    { x: 0, y: 0, left: 0, top: 0, right: 800, bottom: 600, width: 800, height: 600, toJSON() {} } as DOMRect,
  );
  Object.defineProperty(HTMLIFrameElement.prototype, 'offsetWidth', { configurable: true, get: () => 800 });
});
afterEach(() => { cleanup(); vi.restoreAllMocks(); });

describe('ElementAskPopover', () => {
  it('opens for a pick made while inspect is on', () => {
    const view = render(<Host />);
    expect(card()).toBeNull();
    preview.selectedElements = [pick('title')];
    act(() => { view.rerender(<Host />); });
    expect(card()).toBeTruthy();
  });

  it('turning inspect off and on again does not reopen the earlier pick', () => {
    // Inspect on, a pick, inspect off (unmount)...
    preview.selectedElements = [];
    const first = render(<Host />);
    preview.selectedElements = [pick('title')];
    act(() => { first.rerender(<Host />); });
    expect(card()).toBeTruthy();
    first.unmount();

    // ...inspect on again (mount) with that pick still selected.
    render(<Host />);
    expect(card()).toBeNull();
  });

  it('a card dismissed on one page stays closed after the preview visits another page and comes back', () => {
    const view = render(<Host />);
    const here = { ...pick('title'), pageKey: 'about:blank' };
    preview.selectedElements = [here];
    act(() => { view.rerender(<Host />); });
    expect(card()).toBeTruthy();
    act(() => { card()!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true })); });
    expect(card()).toBeNull();
    // A chip click takes the preview to another page: no pick on screen...
    preview.selectedElements = [{ ...here, pageKey: 'https://site.test/other/' }];
    act(() => { view.rerender(<Host />); });
    // ...and back again.
    preview.selectedElements = [here];
    act(() => { view.rerender(<Host />); });
    expect(card()).toBeNull();
  });

  it('after that, a new pick opens the card as usual', () => {
    preview.selectedElements = [pick('title')];
    const view = render(<Host />);
    expect(card()).toBeNull();
    preview.selectedElements = [pick('title'), pick('image')];
    act(() => { view.rerender(<Host />); });
    expect(card()).toBeTruthy();
  });

  it('with several picks, Send makes the typed sentence that pick\'s annotation, like the others', () => {
    const view = render(<Host />);
    preview.selectedElements = [{ ...pick('a'), comment: 'make it green' }, { ...pick('b'), comment: 'animate' }, pick('c')];
    act(() => { view.rerender(<Host />); });
    fireEvent.change(card()!, { target: { value: 'make it purple' } });
    fireEvent.click(screen.getByLabelText('Send 3 annotations'));
    const prompt = chat.sendMessage.mock.calls[0][0] as string;
    expect(prompt).toContain('#a note=make it green');
    expect(prompt).toContain('#b note=animate');
    expect(prompt).toContain('#c note=make it purple');
    // Not repeated as a separate top-line instruction above the picks.
    expect(prompt.startsWith('[Element Reference 1 of 3]')).toBe(true);
  });

  it('the Send button counts the queued annotations, singular and plural', () => {
    const view = render(<Host />);
    preview.selectedElements = [pick('a')];
    act(() => { view.rerender(<Host />); });
    expect(screen.getByRole('button', { name: 'Send 1 annotation' }).textContent?.trim()).toBe('Send 1 annotation');
    preview.selectedElements = [pick('a'), pick('b'), pick('c'), pick('d')];
    act(() => { view.rerender(<Host />); });
    expect(screen.getByRole('button', { name: 'Send 4 annotations' }).textContent?.trim()).toBe('Send 4 annotations');
  });
});
