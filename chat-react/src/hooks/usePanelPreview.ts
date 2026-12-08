import { useSyncExternalStore } from 'react';
import { isPreviewingPanels, subscribePanelPreview } from '../constants/panelCapabilities';

/**
 * Whether the chat is currently standing in for the client's view.
 *
 * The panel gates are plain functions so they can be called from places that
 * cannot hold hooks (ChatContext, the deep-link effect). That leaves React
 * with nothing to re-render on when preview flips — this is the read half of
 * the useSyncExternalStore pair that fixes it. Components that must repaint
 * when preview starts or stops call this; everything else keeps calling
 * isPanelAvailable() and is repainted by its own parent.
 */
export function usePanelPreview(): boolean {
  return useSyncExternalStore(subscribePanelPreview, isPreviewingPanels, () => false);
}
