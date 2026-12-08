import { refreshSitePages } from './useSitePages';
import { refreshSiteWidgets } from './useSiteWidgets';
import { refreshSiteSnippets } from './useSiteSnippets';
import { invalidatePageWidgets } from './useWidgetsForPage';

/**
 * Re-read everything the Site tree lists. Each list is a module-level cache
 * loaded once per Command Center session, so without this a page, widget or
 * snippet created since then — by the agent, in wp-admin, or in another tab —
 * stays invisible until a full reload.
 *
 * `pageWidgets` also drops every page's cached widget list (the tree re-reads
 * them as it renders). Off when merely opening the tree: nothing changed on
 * the site that only an agent run or another tab could have changed.
 */
export function refreshSiteTree(opts: { pageWidgets?: boolean } = {}): void {
  if (opts.pageWidgets) invalidatePageWidgets();
  void refreshSitePages();
  refreshSiteWidgets();
  refreshSiteSnippets();
}
