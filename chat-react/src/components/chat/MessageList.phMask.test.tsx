import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render } from '@testing-library/react';
import { MessageList } from './MessageList';

vi.mock('../../context/ChatContext', () => ({
  useChat: () => ({
    messages: [],
    isStreaming: false,
    isProcessing: false,
    isRunActive: false,
    isThinking: false,
    thinkingDuration: 0,
    processingStage: null,
    sendMessage: vi.fn(),
    attachExistingFile: vi.fn(),
    attachedFiles: [],
  }),
}));

// jsdom has no ResizeObserver; the list only uses it for scroll anchoring.
vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} });

afterEach(cleanup);

describe('MessageList session-replay masking', () => {
  it('marks the whole message list for text masking', () => {
    const { container } = render(<MessageList />);
    expect((container.firstElementChild as HTMLElement).hasAttribute('data-ph-mask')).toBe(true);
  });
});
