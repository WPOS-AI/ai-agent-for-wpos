<?php
/**
 * What a page builder must provide for the Template Library to export and restore its sites.
 *
 * PHASE 0: the contract only. Elementor does NOT implement it: Elementor keeps its own, already verified code (SnapshotBuilder,
 * ApplyPlan, ApplyRunner), and BuilderRegistry refuses to register an adapter under its name. Every other builder gets one adapter,
 * registered only once its export, import, security scan and preview have passed and it has been approved.
 *
 * An adapter keeps the builder's OWN editable structure. It never converts one builder's data into another's.
 *
 * @package WPOS
 */

namespace WPOS\Templates\Builders;

if (!defined('ABSPATH')) {
    exit;
}

interface TemplateBuilderAdapter {

    /** The builder's slug: one of BuilderRegistry::KNOWN, and never 'elementor'. */
    public function slug(): string;

    /** The manifest formats this adapter writes and reads. A builder's first format is 2 (1 is Elementor's). */
    public function formats(): array;

    /** Whether the builder is active here: ['active' => bool, 'version' => string, 'flavor' => string] (flavor: Divi 4 or 5, block or classic theme). */
    public function detect(): array;

    /** Post types this builder's templates travel as, beyond pages. */
    public function postTypes(): array;

    /** The post meta keys that may leave the site for this builder. Anything not listed is never read. */
    public function metaAllowlist(): array;

    /** The plugins and the theme a restore needs: ['plugins' => [{slug,name,min_version}], 'theme' => string]. */
    public function requirements(): array;

    /** The builder's global styles, fonts and design tokens, as named files => data (the manifest's `globals`). */
    public function exportGlobals(): array;

    /** The media a post's builder data uses: attachment id => url. */
    public function mediaRefs(array $post): array;

    /** The post with its media re-pointed at what was imported. Only references that were imported are touched. */
    public function remapMedia(array $post, array $idMap, array $urlMap): array;

    /** Whether a manifest can be restored on this site: a list of ['code' => ..., 'level' => 'ok'|'warn'|'block', 'message' => ...]. */
    public function validateForApply(array $manifest): array;

    /** The address that opens the post in this builder's editor, or '' when it has none. */
    public function editUrl(int $postId): string;
}
