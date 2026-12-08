import * as React from 'react';
import { useChat } from '../context/ChatContext';
import { chatInputBus } from '../services/chatInputBus';
import {
  shouldShowFirstRunSuggestions,
  type FirstRunSuggestion,
} from '../services/firstRunSuggestions';
import { analytics } from '../utils/analytics';
import { useFirstRunMode } from './useFirstRunPreference';

/**
 * Whether the starter cards show, and what their clicks do. They show by
 * default for everyone on the blank welcome screen. The Settings switch turns
 * them off (or back on); running out of credits hides them while the modal is up.
 */
export function useFirstRunSuggestions() {
  const { credits } = useChat();
  const mode = useFirstRunMode();
  const creditsExhausted = !!credits && credits.credits <= 0;

  // Visible by default for everyone; only the Settings switch (mode 'off') or
  // an out-of-credits modal hides them.
  const show = shouldShowFirstRunSuggestions({ creditsExhausted, mode });

  const select = React.useCallback((suggestion: FirstRunSuggestion, text: string) => {
    analytics.firstRunSuggestionClicked(suggestion.id);
    chatInputBus.starter(text);
  }, []);

  return { show, select };
}
