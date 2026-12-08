<?php
/**
 * Makes Elementor's staged edits publishable, and says honestly whether they went live.
 *
 * Elementor 4.3's abilities save every edit to a *published* document as an
 * autosave revision ("preserving live status"), and tell the agent to call
 * elementor/publish-document to go live. Up to 4.3.3 publish-document returned
 * early when the post was already published, so the autosave was never merged
 * (verified against 4.3.0-beta3). From 4.3.4 it promotes the caller's autosave
 * itself, before anything below runs (promote_pending_autosave(),
 * publish-document-ability.php:102 and :129-139, Elementor 4.3.5). Reads make
 * it worse either way: get-page-structure and create-preview-link read the
 * published tree while build-composition and manage-elements write to the
 * autosave, so after one staged edit the ids an agent reads are not the ids it
 * can write to.
 *
 * Core fires `wp_before_execute_ability` and runs every result through
 * `wp_ability_execute_result`, so this works for every caller, Elementor's own
 * MCP included:
 *
 *  - before publish-document runs, the document's state is noted: does the
 *    caller have an autosave newer than the live post, with a different tree;
 *  - after it, an autosave Elementor left in place (before 4.3.4) is promoted
 *    into the live document by WPOS and discarded;
 *  - `promoted_staged_edits` then describes the document, never who merged:
 *    true when there was a staged autosave before the call, there is none
 *    after it, and the live tree is the staged one;
 *  - get-page-structure and create-preview-link say so when they are showing
 *    a published tree that has newer staged edits behind it.
 *
 * Remove the promotion once no supported Elementor is older than 4.3.4.
 *
 * Folded into the engine (spec/elementor-engine/09-migration.md §3): when the
 * engine runs an ability (el_ability, through ElementorWrites::around()) the
 * hooks stand aside and the engine calls noteForEngine() / settleForEngine()
 * instead: staged edits are still promoted on an Elementor that leaves them,
 * but the result is not annotated, because el_ability returns Elementor's
 * result untouched (03 §7). The engine's own publish is el_publish (04 §3),
 * which reports `promoted` itself (Publish::promoted()).
 *
 * @package WPOS\Abilities\Fixes
 */

namespace WPOS\Abilities\Fixes;

defined('ABSPATH') || exit;

final class ElementorStaging
{
    private const PUBLISH = 'elementor/publish-document';
    private const READS = ['elementor/get-page-structure', 'elementor/create-preview-link'];

    /** @var array<int,array{tree:array<int,mixed>,user:int}> staged autosave per post, noted before publish ran */
    private static array $before = [];

    public static function init(): void
    {
        add_action('wp_before_execute_ability', [self::class, 'beforeExecute'], 10, 2);
        add_filter('wp_ability_execute_result', [self::class, 'onResult'], 10, 3);

        // That filter arrived in WordPress 7.1. On 6.9 and 7.0 the result can
        // not be annotated, but the part that matters still can happen: the
        // staged edits are promoted when publish runs on a published page.
        if (version_compare((string) get_bloginfo('version'), '7.1', '<')) {
            add_action('wp_after_execute_ability', [self::class, 'afterExecute'], 10, 3);
        }
    }

    /**
     * Note what the caller has staged before publish-document runs, since
     * Elementor 4.3.4+ consumes the autosave inside the call.
     *
     * @param mixed $name
     * @param mixed $input
     */
    public static function beforeExecute($name = '', $input = []): void
    {
        if (ElementorWrites::engineRunning()) {
            return;
        }
        self::note($name, $input);
    }

    /**
     * The engine's beforeExecute() (ElementorWrites::around()).
     *
     * @param array<string,mixed> $input
     */
    public static function noteForEngine(string $name, array $input): void
    {
        self::note($name, $input);
    }

    /**
     * The engine's onResult(): settles the document (staged edits an Elementor
     * older than 4.3.4 left in the autosave are merged) and leaves $result alone.
     *
     * @param mixed $result
     * @param array<string,mixed> $input
     */
    public static function settleForEngine($result, string $name, array $input): void
    {
        self::apply($result, $name, $input);
    }

    /**
     * The ability threw: drop what noteForEngine() noted; nothing is settled.
     *
     * @param array<string,mixed> $input
     */
    public static function forgetForEngine(string $name, array $input): void
    {
        if ($name === self::PUBLISH && isset($input['post_id'])) {
            unset(self::$before[(int) $input['post_id']]);
        }
    }

    /**
     * @param mixed $name
     * @param mixed $input
     */
    private static function note($name, $input): void
    {
        if ($name !== self::PUBLISH || !is_array($input) || !isset($input['post_id'])) {
            return;
        }
        $postId = (int) $input['post_id'];
        if ($postId <= 0) {
            return;
        }
        try {
            $staged = self::stagedAutosave($postId);
        } catch (\Throwable $e) {
            $staged = null;
        }
        if ($staged === null) {
            unset(self::$before[$postId]);
            return;
        }
        self::$before[$postId] = ['tree' => $staged['elements'], 'user' => get_current_user_id()];
    }

    /**
     * @param mixed $name
     * @param mixed $input
     * @param mixed $result
     */
    public static function afterExecute($name = '', $input = [], $result = null): void
    {
        if ($name === self::PUBLISH && !ElementorWrites::engineRunning()) {
            self::apply($result, $name, $input);
        }
    }

    /**
     * @param mixed $result
     * @param mixed $name
     * @param mixed $input
     * @return mixed
     */
    public static function onResult($result, $name = '', $input = [])
    {
        if (ElementorWrites::engineRunning()) {
            return $result;
        }

        return self::apply($result, $name, $input);
    }

    /**
     * @param mixed $result
     * @param mixed $name
     * @param mixed $input
     * @return mixed
     */
    private static function apply($result, $name, $input)
    {
        if (!is_string($name) || !is_array($result) || is_wp_error($result)) {
            return $result;
        }
        $postId = is_array($input) && isset($input['post_id']) ? (int) $input['post_id'] : (int) ($result['post_id'] ?? 0);
        if ($postId <= 0 || !class_exists('\Elementor\Plugin')) {
            return $result;
        }

        try {
            if ($name === self::PUBLISH) {
                return self::promoteOnPublish($result, $postId);
            }
            if (in_array($name, self::READS, true) && self::stagedAutosave($postId) !== null) {
                $result['staged_edits_notice'] = 'This document has staged edits (an autosave) newer than the published tree shown here. Element ids below are the PUBLISHED ones; build-composition and manage-elements work on the staged tree, whose ids came back in their own results. Call el_publish (or elementor_publish_document) to merge the staged edits, then read again.';
            }
        } catch (\Throwable $e) {
            // A fix must never be the thing that breaks the ability.
            $result['wpos_staging_fix_error'] = $e->getMessage();
        }

        return $result;
    }

    /**
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    private static function promoteOnPublish(array $result, int $postId): array
    {
        $before = self::$before[$postId] ?? null;
        unset(self::$before[$postId]);

        // Staging only exists on a post that was published before the call.
        if (($result['previous_status'] ?? '') !== 'publish') {
            return $result;
        }

        // Without a note from before the call (a caller that skipped the
        // before hook), the state now is the state before: Elementor has not
        // merged anything, or the autosave would be gone.
        if ($before === null) {
            $now = self::stagedAutosave($postId);
            $before = $now !== null ? ['tree' => $now['elements'], 'user' => get_current_user_id()] : null;
        }

        // An Elementor that left the autosave alone (before 4.3.4): merge it.
        $left = self::stagedAutosave($postId);
        if ($before !== null && $left !== null) {
            $result = self::merge($result, $postId, $left);
        }

        $result['promoted_staged_edits'] = $before !== null && self::wentLive($postId, $before);

        return $result;
    }

    /**
     * Was the staged tree noted before the call promoted: no autosave of that
     * user is left and the live tree is the staged one?
     *
     * @param array{tree:array<int,mixed>,user:int} $before
     */
    private static function wentLive(int $postId, array $before): bool
    {
        if (wp_get_post_autosave($postId, $before['user']) instanceof \WP_Post) {
            return false;
        }
        $live = json_decode((string) get_post_meta($postId, '_elementor_data', true), true);

        return is_array($live) && self::canonical($live) === self::canonical($before['tree']);
    }

    /**
     * A tree as content, without what Document::save() adds or drops on the
     * way to the database: empty settings, `isInner`, `version`
     * (core/base/document.php get_elements_raw_data / element-base.php
     * get_raw_data, Elementor 4.3.5). Elementor 4.3.4+ copies the autosave's
     * meta verbatim (Revisions_Manager::restore_revision), so its merge compares
     * equal either way; WPOS's own merge goes through save().
     *
     * @param mixed $elements
     * @return list<array<string,mixed>>
     */
    private static function canonical($elements): array
    {
        $out = [];
        foreach ((array) $elements as $element) {
            if (!is_array($element)) {
                continue;
            }
            $node = [];
            foreach ($element as $key => $value) {
                if ($key === 'isInner' || $key === 'version') {
                    continue;
                }
                $value = $key === 'elements' ? self::canonical($value) : self::prune($value);
                if ($value === [] || $value === null || $value === '') {
                    continue;
                }
                $node[(string) $key] = $value;
            }
            ksort($node);
            $out[] = $node;
        }

        return $out;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function prune($value)
    {
        if (!is_array($value)) {
            return $value;
        }
        $kept = [];
        foreach ($value as $key => $child) {
            $child = self::prune($child);
            if ($child === [] || $child === null) {
                continue;
            }
            $kept[$key] = $child;
        }
        ksort($kept);

        return $kept;
    }

    /**
     * Promote an autosave Elementor left in place through Document::save(), then discard it.
     *
     * @param array<string,mixed> $result
     * @param array{id:int, elements:array<int,mixed>, settings:mixed} $autosave
     * @return array<string,mixed>
     */
    private static function merge(array $result, int $postId, array $autosave): array
    {
        $document = \Elementor\Plugin::$instance->documents->get($postId);
        if (!$document || !current_user_can('publish_post', $postId)) {
            return $result;
        }

        $data = ['elements' => $autosave['elements']];
        if (is_array($autosave['settings']) && $autosave['settings'] !== []) {
            $data['settings'] = $autosave['settings'];
        }

        $saved = $document->save($data);
        if ($saved === false || is_wp_error($saved)) {
            $result['wpos_staging_fix_error'] = is_wp_error($saved) ? $saved->get_error_message() : 'Elementor refused to save the staged tree.';
            return $result;
        }

        wp_delete_post_revision($autosave['id']);
        $result['wpos_note'] = 'The page was already published and this Elementor\'s publish left your staged edits in the autosave; WPOS merged them into the live document. Element ids are now the ones from your last build-composition / manage-elements results.';

        return $result;
    }

    /**
     * The current user's autosave of a published document, when it is not
     * older than the live post and its element tree differs from the live one.
     *
     * @return array{id:int, elements:array<int,mixed>, settings:mixed}|null
     */
    private static function stagedAutosave(int $postId): ?array
    {
        if (get_post_status($postId) !== 'publish') {
            return null;
        }
        $autosave = wp_get_post_autosave($postId, get_current_user_id());
        if (!$autosave instanceof \WP_Post) {
            return null;
        }
        // An autosave older than the live post is stale, not staged (core's
        // editor ignores it too, wp-admin/includes/post.php post_preview / edit form).
        $post = get_post($postId);
        if ($post instanceof \WP_Post && strtotime((string) $autosave->post_modified_gmt . ' UTC') < strtotime((string) $post->post_modified_gmt . ' UTC')) {
            return null;
        }

        $staged = get_post_meta($autosave->ID, '_elementor_data', true);
        $live = get_post_meta($postId, '_elementor_data', true);
        if (!is_string($staged) || $staged === '' || $staged === $live) {
            return null;
        }
        $elements = json_decode($staged, true);
        if (!is_array($elements)) {
            return null;
        }

        return [
            'id'       => (int) $autosave->ID,
            'elements' => $elements,
            'settings' => get_post_meta($autosave->ID, '_elementor_page_settings', true),
        ];
    }
}
