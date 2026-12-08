/**
 * Boot warm-up for everything the Connectors surfaces paint from.
 *
 * The composer's "Use connector" strip is instant because its rows come from
 * caches that are already full. The right panel's Connectors tab read the same
 * caches plus two that nothing ever filled: the first-party settings snapshot
 * (what makes WooCommerce, Figma, Google, Stitch and monday say Connected) and
 * the Composio auth configs. Their warm-ups were written and never called, so
 * the tab paid for both, behind a loader, on every first open.
 *
 * Called once from the app root at idle. Every preload is a no-op when its cache
 * is full or a request is already in flight, and swallows failure: the surface
 * that needs the data asks again and reports a real error itself.
 *
 * The catalog and the live connections are warmed for everyone, as before. The
 * two that read settings are warmed only for someone who may VIEW connectors, so
 * a member the agency has withheld them from does not send requests for a panel
 * they cannot open.
 */
import { preloadComposioAuthConfigs, preloadComposioCatalog, preloadComposioConnections } from './composioApi';
import { preloadSettingsSnapshot } from './settingsApi';
import { preloadHostingProviders } from './hostingCache';

export function warmConnectorCaches(canViewConnectors: boolean, canViewHosting = false): void {
  preloadComposioCatalog();
  preloadComposioConnections();
  if (canViewHosting) preloadHostingProviders();
  if (!canViewConnectors) return;
  preloadSettingsSnapshot();
  preloadComposioAuthConfigs();
}
