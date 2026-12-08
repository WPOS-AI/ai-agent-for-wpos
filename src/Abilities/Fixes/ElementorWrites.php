<?php
/**
 * Two things every Elementor 4.3 ability write gets wrong, put right.
 *
 * Both were found on the first real agent build on a beta site (a landing page
 * that lost its canvas template twice and rendered unstyled after a rebuild),
 * and both are reproduced step by step in the test beside this class.
 *
 * 1. A staged edit resets the LIVE page's template.
 *    An edit to a published document is saved as an autosave. WordPress inserts
 *    that autosave as a `revision` and carries the parent's page_template into
 *    wp_insert_post(), which validates it against the templates known for a
 *    *revision*. Elementor registers elementor_canvas / elementor_header_footer
 *    for pages, not revisions, so core calls
 *    update_post_meta( $revision_id, '_wp_page_template', 'default' ) — and
 *    post meta written to a revision id lands on its parent. The published
 *    page gets the theme's header, title and footer the moment an agent stages
 *    an edit, before anything is published.
 *
 * 2. A write to a draft leaves the frontend stylesheet stale.
 *    Elementor invalidates its atomic CSS on `elementor/document/after_save`,
 *    for the `preview` context when the post is not published. But the token
 *    preview link the abilities hand out, and the page once it is published
 *    with wp_update_post(), are both served from the `frontend` context, which
 *    nothing clears. New style ids are stored correctly and appear in no
 *    stylesheet: the rebuilt section renders unstyled, in the preview and live.
 *
 * Core fires wp_before_execute_ability / wp_after_execute_ability for every
 * caller (WordPress 6.9+), Elementor's own MCP included, so the fix sits there:
 * remember the template before an `elementor/*` ability runs on a post, and
 * afterwards put it back if it was knocked to default, then ask Elementor to
 * rebuild that post's stylesheets through its own clear action.
 *
 * Remove each half when Elementor fixes it upstream; the tests say which.
 *
 * Folded into the engine (spec/elementor-engine/09-migration.md §3): the
 * engine runs abilities through its access ladder, whose registry rung calls
 * Elementor's ability object directly and fires none of core's
 * *_execute_ability hooks, so el_ability reaches the same fixes through
 * around(). There the template is not put back afterwards but never written:
 * a draft-editing ability on a published or private document runs inside the
 * writer's own guard (Writer::liveTemplateGuarded(), 03 §4.4 rule 7), and
 * ElementorStaging settles publish-document without annotating the result
 * (el_ability returns Elementor's result untouched, 03 §7). While around()
 * runs, the hooks stand aside, so a ladder rung that does fire them
 * (wp_get_ability()->execute()) is not fixed twice.
 *
 * @package WPOS\Abilities\Fixes
 */

namespace WPOS\Abilities\Fixes;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Ability;
use WPOS\ElementorEngine\Document\DocumentResolver;
use WPOS\ElementorEngine\Driver\V3\Writer;

final class ElementorWrites
{
    /** The one ability whose job is to change the template. */
    private const SETTINGS = 'elementor/update-page-settings';

    /** Abilities that take a post_id and change nothing. */
    private const READS = ['elementor/get-page-structure', 'elementor/create-preview-link'];

    /** @var array<int,string> post id => template before the ability ran */
    private static array $templateBefore = [];

    /** Depth of around() calls: the engine is running an ability, the hooks stand aside. */
    private static int $engine = 0;

    public static function init(): void
    {
        add_action('wp_before_execute_ability', [self::class, 'before'], 10, 2);
        add_action('wp_after_execute_ability', [self::class, 'after'], 10, 3);
    }

    /**
     * @param mixed $name
     * @param mixed $input
     */
    public static function before($name = '', $input = []): void
    {
        if (self::engineRunning()) {
            return;
        }
        self::remember($name, $input);
    }

    /**
     * @param mixed $name
     * @param mixed $input
     * @param mixed $result
     */
    public static function after($name = '', $input = [], $result = null): void
    {
        if (self::engineRunning()) {
            return;
        }
        self::settle($name, $input, $result);
    }

    /**
     * Run an Elementor ability for the engine (el_ability) with both fixes
     * and ElementorStaging's publish settlement applied; $run's result is
     * returned untouched and its exception rethrown.
     *
     * @template T
     * @param array<string,mixed> $input the ability's input, as passed to $run
     * @param callable(): T $run
     * @return T
     */
    public static function around(string $name, array $input, callable $run)
    {
        self::$engine++;
        try {
            self::remember($name, $input);
            ElementorStaging::noteForEngine($name, $input);
            $postId = self::postId($name, $input);
            $guarded = $postId > 0 && self::guardsLiveTemplate($name, (string) get_post_status($postId));
            try {
                $result = $guarded ? Writer::liveTemplateGuarded($postId, $run) : $run();
            } catch (\Throwable $e) {
                // Whatever the ability saved before it threw keeps its template.
                self::settle($name, $input, new \WP_Error('el_ability_threw', $e->getMessage()));
                ElementorStaging::forgetForEngine($name, $input);
                throw $e;
            }
            self::settle($name, $input, $result);
            ElementorStaging::settleForEngine($result, $name, $input);

            return $result;
        } finally {
            self::$engine--;
        }
    }

    /** Whether around() is running an ability for the engine right now. */
    public static function engineRunning(): bool
    {
        return self::$engine > 0;
    }

    /**
     * Whether an engine-run ability must not write the main post's template:
     * it edits a published or private document, whose edits Elementor stages
     * in an autosave (01 §4.3, 03 §4.4 rule 7), and it is not one of the
     * abilities that save or publish live (02 §4: update-page-settings sets
     * the template on purpose, publish-document promotes a staged one).
     */
    public static function guardsLiveTemplate(string $name, string $status): bool
    {
        return strpos($name, 'elementor/') === 0
            && $name !== self::SETTINGS
            && !in_array($name, self::READS, true)
            && !Ability::bypassesDraft($name)
            && in_array($status, DocumentResolver::DRAFT_STATUSES, true);
    }

    /**
     * @param mixed $name
     * @param mixed $input
     */
    private static function remember($name, $input): void
    {
        $postId = self::postId($name, $input);
        if ($postId > 0) {
            self::$templateBefore[$postId] = (string) get_post_meta($postId, '_wp_page_template', true);
        }
    }

    /**
     * @param mixed $name
     * @param mixed $input
     * @param mixed $result
     */
    private static function settle($name, $input, $result): void
    {
        $postId = self::postId($name, $input);
        if ($postId <= 0) {
            return;
        }
        $before = self::$templateBefore[$postId] ?? null;
        unset(self::$templateBefore[$postId]);

        try {
            if ($before !== null && $name !== self::SETTINGS) {
                self::restoreTemplate($postId, $before);
            }
            if (!in_array($name, self::READS, true) && !is_wp_error($result)) {
                self::refreshStyles($postId);
            }
        } catch (\Throwable $e) {
            // A fix must never be the thing that breaks the ability.
            error_log('[WPOS abilities] ElementorWrites: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
    }

    /**
     * Put back a template the write knocked to default. Only that one change:
     * a template nobody had set, or one changed to anything else, is left alone.
     */
    public static function restoreTemplate(int $postId, string $before): bool
    {
        if ($before === '' || $before === 'default') {
            return false;
        }
        $now = (string) get_post_meta($postId, '_wp_page_template', true);
        if ($now !== 'default' && $now !== '') {
            return false;
        }
        update_post_meta($postId, '_wp_page_template', $before);

        return true;
    }

    /** Every context of this post's atomic stylesheet, through Elementor's own action. */
    public static function refreshStyles(int $postId): void
    {
        // Harmless without Elementor: nothing listens.
        do_action('elementor/atomic-widgets/styles/clear', ['local', $postId]);
    }

    /**
     * The main post an `elementor/*` ability is about to touch, or 0.
     *
     * @param mixed $name
     * @param mixed $input
     */
    private static function postId($name, $input): int
    {
        if (!is_string($name) || strpos($name, 'elementor/') !== 0 || !is_array($input) || !isset($input['post_id'])) {
            return 0;
        }
        $postId = (int) $input['post_id'];
        if ($postId <= 0) {
            return 0;
        }
        $parent = wp_is_post_revision($postId);

        return $parent ? (int) $parent : $postId;
    }
}
