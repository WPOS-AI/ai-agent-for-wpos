import { describe, it, expect } from 'vitest';
import { render, screen } from '@testing-library/react';
import { ChatDisclaimer, CHAT_DISCLAIMER_TEXT } from './ChatDisclaimer';

describe('ChatDisclaimer', () => {
  it('renders the AI-mistakes line as a single, non-wrapping row', () => {
    render(<ChatDisclaimer />);
    const el = screen.getByTestId('chat-disclaimer');
    expect(el.textContent).toBe(CHAT_DISCLAIMER_TEXT);
    expect(el.style.whiteSpace).toBe('nowrap');
  });
});
