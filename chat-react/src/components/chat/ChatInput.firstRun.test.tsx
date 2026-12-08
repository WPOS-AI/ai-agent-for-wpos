/**
 * The real composer receiving a first-run starter from chatInputBus:
 *
 *   a card's prompt lands in the box and is NOT sent
 *   its first [placeholder] is selected, so typing replaces it
 *   a second card replaces an untouched first one; a typed draft is kept
 *   the first send with the placeholder still in is held once, then goes through
 *   a filled-in starter sends at once
 */
import * as React from 'react';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const h = vi.hoisted(() => ({
  sendMessage: vi.fn(async () => {}),
  pushNotification: vi.fn(),
}));

vi.mock('../../context/ChatContext', () => ({
  useChat: () => ({
    sendMessage: h.sendMessage, steerRun: vi.fn(), abort: vi.fn(),
    isStreaming: false, isProcessing: false, isRunActive: false, processingConversationId: null,
    currentConversation: null, model: 'sonnet', setModel: vi.fn(), providerChoices: [], providerSwitchPending: false,
    providerModelUnavailable: false, modelReady: true, effort: 'medium', effortLevels: [], setEffort: vi.fn(),
    attachedFiles: [], addAttachedFiles: vi.fn(), attachExistingFile: vi.fn(), attachSkill: vi.fn(), openSkillTab: vi.fn(),
    removeAttachedFile: vi.fn(), clearAttachedFiles: vi.fn(),
    referencedConversations: [], attachConversationRef: vi.fn(), removeConversationRef: vi.fn(),
    connectionStatus: 'connected', browserPreview: null, pagePreview: null,
    notifications: [], dismissNotification: vi.fn(), pushNotification: h.pushNotification,
    messages: [], runStopped: null, carriedTodos: [], conversations: [], selectConversation: vi.fn(),
    startNewChat: vi.fn(), compactConversation: vi.fn(), clearContext: vi.fn(), setActiveDocId: vi.fn(), setActiveSkillId: vi.fn(),
    credits: { credits: 500 },
  }),
}));
vi.mock('../../context/PreviewContext', () => ({
  SELECTION_LIMIT: 5,
  usePreview: () => ({
    selectedElements: [], removeSelectedElement: vi.fn(), clearSelection: vi.fn(), setElementComment: vi.fn(),
    focusSelectedElement: vi.fn(), activate: vi.fn(), selectionLimitHitAt: 0, inspectorMode: false, setInspectorMode: vi.fn(),
  }),
}));
vi.mock('../../context/LayoutContext', () => ({
  useLayout: () => ({
    activeRightPanel: null, rightPanelOpen: false, setActiveRightPanel: vi.fn(), setRightPanelOpen: vi.fn(), setRightPanelCollapsed: vi.fn(),
  }),
}));

import { ChatInput } from './ChatInput';
import { chatInputBus } from '../../services/chatInputBus';

class ResizeObserverStub { observe() {} unobserve() {} disconnect() {} }
(globalThis as { ResizeObserver?: unknown }).ResizeObserver ??= ResizeObserverStub;

const BUILD = 'Build a new page for my site: [what the page is for, for example a services page or a landing page for an offer]. Match my current design and use sensible placeholder text where you need to.';
const REDESIGN = 'Give my site a cleaner, more modern look: better colors, fonts and spacing. Keep my content as it is. Start with [the homepage or a specific page].';
const URL = 'Here is a site I like, or my current one: [paste a link]. Look at it and suggest what to build or change on my WordPress site. Show me the plan before you change anything.';
const CAPS = 'What can you help me with on this site? Look around and suggest three quick wins I could start with.';

const box = () => document.querySelector('textarea') as HTMLTextAreaElement;
const selected = () => box().value.slice(box().selectionStart, box().selectionEnd);
async function starter(text: string) {
  await act(async () => { chatInputBus.starter(text); await new Promise((r) => requestAnimationFrame(() => r(null))); });
}
const press = (key: string) => fireEvent.keyDown(box(), { key, code: key });

beforeEach(() => { h.sendMessage.mockClear(); h.pushNotification.mockClear(); });
afterEach(cleanup);

describe('composer receiving a first-run starter', () => {
  it('puts the prompt in the box and sends nothing', async () => {
    render(<ChatInput welcomeMode />);
    await starter(BUILD);
    expect(box().value).toBe(BUILD);
    expect(h.sendMessage).not.toHaveBeenCalled();
  });

  it('selects the first [placeholder] so typing replaces it', async () => {
    render(<ChatInput welcomeMode />);
    await starter(BUILD);
    expect(selected()).toBe('[what the page is for, for example a services page or a landing page for an offer]');
  });

  for (const [name, text] of [['redesign', REDESIGN], ['start-from-url', URL], ['what-can-wpos-do', CAPS]] as const) {
    it(`takes the ${name} prompt exactly`, async () => {
      render(<ChatInput welcomeMode />);
      await starter(text);
      expect(box().value).toBe(text);
      expect(h.sendMessage).not.toHaveBeenCalled();
    });
  }

  it('the capability prompt has no placeholder, so nothing is selected beyond the caret', async () => {
    render(<ChatInput welcomeMode />);
    await starter(CAPS);
    expect(selected()).toBe('');
  });

  it('a second card replaces an untouched first one instead of stacking', async () => {
    render(<ChatInput welcomeMode />);
    await starter(BUILD);
    await starter(REDESIGN);
    expect(box().value).toBe(REDESIGN);
  });

  it('keeps a draft the person typed and adds the starter after it', async () => {
    render(<ChatInput welcomeMode />);
    fireEvent.change(box(), { target: { value: 'I run a bakery.' } });
    await starter(URL);
    expect(box().value).toBe(`I run a bakery. ${URL}`);
  });

  it('the normal composer still takes typing after a starter', async () => {
    render(<ChatInput welcomeMode />);
    await starter(CAPS);
    fireEvent.change(box(), { target: { value: 'Something else entirely' } });
    expect(box().value).toBe('Something else entirely');
  });
});

describe('sending a starter that still has its placeholder', () => {
  it('holds the first send, tells the person, and keeps the text', async () => {
    render(<ChatInput welcomeMode />);
    await starter(URL);
    press('Enter');
    expect(h.sendMessage).not.toHaveBeenCalled();
    expect(box().value).toBe(URL);
    expect(h.pushNotification).toHaveBeenCalledWith(expect.objectContaining({ id: 'starter-placeholder' }));
    expect(selected()).toBe('[paste a link]');
  });

  it('lets the second send through, so nobody is stuck', async () => {
    render(<ChatInput welcomeMode />);
    await starter(URL);
    press('Enter');
    press('Enter');
    expect(h.sendMessage).toHaveBeenCalledTimes(1);
  });

  it('sends at once after the placeholder is filled in', async () => {
    render(<ChatInput welcomeMode />);
    await starter(URL);
    fireEvent.change(box(), { target: { value: URL.replace('[paste a link]', 'https://example.com') } });
    press('Enter');
    expect(h.sendMessage).toHaveBeenCalledTimes(1);
    expect(h.pushNotification).not.toHaveBeenCalled();
  });

  it('sends the capability prompt at once, it has nothing to fill in', async () => {
    render(<ChatInput welcomeMode />);
    await starter(CAPS);
    press('Enter');
    expect(h.sendMessage).toHaveBeenCalledTimes(1);
  });

  it('never holds an ordinary message that happens to contain brackets', async () => {
    render(<ChatInput welcomeMode />);
    fireEvent.change(box(), { target: { value: 'Use the [hero] block' } });
    press('Enter');
    expect(h.sendMessage).toHaveBeenCalledTimes(1);
    expect(h.pushNotification).not.toHaveBeenCalled();
  });
});
