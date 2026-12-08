/**
 * Picking Attach > Use skill keeps what was already typed in the box.
 * (closeSlash used to be called from the attach menu and emptied it.)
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


const box = () => document.querySelector('textarea') as HTMLTextAreaElement;

beforeEach(() => { h.sendMessage.mockClear(); });
afterEach(() => cleanup());

describe('attach menu and the typed draft', () => {
  it('keeps a typed draft when Use skill is chosen', () => {
    render(<ChatInput />);
    fireEvent.change(box(), { target: { value: 'hi, there, testing' } });
    fireEvent.click(screen.getByLabelText('Attach'));
    fireEvent.click(screen.getByText('Use skill'));
    expect(box().value).toBe('hi, there, testing');
  });
});
