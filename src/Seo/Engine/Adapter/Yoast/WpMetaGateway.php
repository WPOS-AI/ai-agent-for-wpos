<?php

declare(strict_types=1);

namespace WposSeo\Adapter\Yoast;

defined('ABSPATH') || exit;

/**
 * Thin seam over the handful of WordPress primitives the Yoast adapter needs
 * (post meta CRUD, option reads, action/filter hook manipulation, indexable
 * cache eviction).
 *
 * This interface exists so the adapter is unit-testable without a booted
 * WordPress: tests inject an in-memory fake, production wires {@see WpMeta}
 * which delegates to the global WP functions. The adapter depends ONLY on this
 * seam — never on a WP global directly — so its logic is deterministic.
 */
interface WpMetaGateway
{
    /**
     * Mirror of get_post_meta($postId, $key, true).
     *
     * @return mixed The single meta value, or '' when the row is absent
     *               (matching WordPress' single=true semantics).
     */
    public function getPostMeta(int $postId, string $key): mixed;

    /**
     * Mirror of metadata_exists('post', $postId, $key) — distinguishes an
     * absent row (inherit) from a row holding a falsy value.
     */
    public function postMetaExists(int $postId, string $key): bool;

    /**
     * Mirror of update_post_meta($postId, $key, $value).
     */
    public function updatePostMeta(int $postId, string $key, mixed $value): void;

    /**
     * Mirror of delete_post_meta($postId, $key).
     */
    public function deletePostMeta(int $postId, string $key): void;

    /**
     * Mirror of get_option($name, $default) — used for the global Yoast options
     * (titles, social) that have no per-post key (e.g. twitter card type,
     * noindex-rss).
     */
    public function getOption(string $name, mixed $default = false): mixed;

    /**
     * Mirror of remove_action($hook, $callback, $priority). Returns whether the
     * action was actually registered (mirrors WP's bool return).
     */
    public function removeAction(string $hook, callable|array|string $callback, int $priority): bool;

    /**
     * Mirror of add_filter($hook, $callback, $priority).
     */
    public function addFilter(string $hook, callable|array|string $callback, int $priority): void;

    /**
     * Force a rebuild of the Yoast indexable render-cache row for a post by
     * deleting it (lazy rebuild via Indexable_Repository::find_by_id_and_type,
     * auto_create=true) — or, when available, by touching meta so the shutdown
     * watcher rebuilds. Implementations MAY no-op when Yoast internals are
     * unavailable.
     */
    public function evictIndexable(int $postId): void;
}
