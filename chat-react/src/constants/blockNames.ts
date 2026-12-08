/**
 * Namespace of the plugin's widget blocks (mirror of src/Gutenberg/BlockNames.php).
 * New blocks are `wpos/<slug>`; pages saved before the WPOS rename still hold
 * `wpcursor-ewb/<slug>`, which stays registered, so both wrappers can be on a page.
 */
export const BLOCK_NS = 'wpos';
/** Pre-rename block namespace, still in saved post content (old-name alias). */
export const LEGACY_BLOCK_NS = 'wpcursor-ewb';

/** CSS selectors for a widget block's wrapper, under both namespaces. */
export function blockWrapperSelectors(dashedSlug: string): string[] {
  return [`.wp-block-${BLOCK_NS}-${dashedSlug}`, `.wp-block-${LEGACY_BLOCK_NS}-${dashedSlug}`];
}
