import type { ElementInfo } from '../types';

/** Page key for a preview frame whose address can't be read at all
 *  (cross-origin, or an older bridge that doesn't report its page). */
export const UNKNOWN_PAGE_KEY = 'about:unknown-preview-page';

/** The preview page a pick belongs to: its key, or for picks stamped before
 *  keys existed, its URL. */
export const pickPage = (el: Pick<ElementInfo, 'pageKey' | 'pageUrl'>) => el.pageKey || el.pageUrl;
