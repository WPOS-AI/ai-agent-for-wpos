import * as React from 'react';
import {
  getFirstRunMode,
  setFirstRunMode,
  shouldShowFirstRunSuggestions,
  subscribeFirstRunMode,
  type FirstRunMode,
} from '../services/firstRunSuggestions';
import { analytics } from '../utils/analytics';

/** The person's own choice about the starter cards, live. */
export function useFirstRunMode(): FirstRunMode {
  return React.useSyncExternalStore(subscribeFirstRunMode, getFirstRunMode, () => null);
}

/**
 * The Settings switch: are the starter cards on for this person?
 *
 * "On" means what they would actually get on a blank New task screen, so the
 * switch never disagrees with the screen. Everyone reads on until they
 * switch it off here.
 */
export function useFirstRunPreference() {
  const mode = useFirstRunMode();

  const enabled = shouldShowFirstRunSuggestions({ creditsExhausted: false, mode });

  const setEnabled = React.useCallback((on: boolean) => {
    setFirstRunMode(on ? 'on' : 'off');
    analytics.firstRunSuggestionsToggled(on, 'settings');
  }, []);

  return { enabled, setEnabled };
}
