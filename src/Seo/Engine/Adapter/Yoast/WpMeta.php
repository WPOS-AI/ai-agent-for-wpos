<?php

declare(strict_types=1);

namespace WposSeo\Adapter\Yoast;

defined('ABSPATH') || exit;

/**
 * Production {@see WpMetaGateway} that delegates to the global WordPress
 * functions. Only ever instantiated inside a booted WP request; the function
 * calls are guarded with function_exists() so the class can be autoloaded
 * (and reflected over in CI) without a fatal when WP is absent.
 *
 * This class is intentionally logic-free — every method is a one-line bridge
 * to WP — so the adapter's behaviour can be fully exercised against an
 * in-memory fake of the gateway instead.
 *
 * @codeCoverageIgnore — exercised only under a real WordPress.
 */
final class WpMeta implements WpMetaGateway
{
    public function getPostMeta(int $postId, string $key): mixed
    {
        if (!function_exists('get_post_meta')) {
            return '';
        }

        return get_post_meta($postId, $key, true);
    }

    public function postMetaExists(int $postId, string $key): bool
    {
        if (!function_exists('metadata_exists')) {
            return false;
        }

        return (bool) metadata_exists('post', $postId, $key);
    }

    public function updatePostMeta(int $postId, string $key, mixed $value): void
    {
        if (function_exists('update_post_meta')) {
            update_post_meta($postId, $key, $value);
        }
    }

    public function deletePostMeta(int $postId, string $key): void
    {
        if (function_exists('delete_post_meta')) {
            delete_post_meta($postId, $key);
        }
    }

    public function getOption(string $name, mixed $default = false): mixed
    {
        if (!function_exists('get_option')) {
            return $default;
        }

        return get_option($name, $default);
    }

    public function removeAction(string $hook, callable|array|string $callback, int $priority): bool
    {
        if (!function_exists('remove_action')) {
            return false;
        }

        return (bool) remove_action($hook, $callback, $priority);
    }

    public function addFilter(string $hook, callable|array|string $callback, int $priority): void
    {
        if (function_exists('add_filter')) {
            add_filter($hook, $callback, $priority);
        }
    }

    public function evictIndexable(int $postId): void
    {
        // Preferred: ask Yoast's surface to rebuild the indexable row directly.
        if (function_exists('YoastSEO')) {
            try {
                $container = YoastSEO()->classes->get(
                    \Yoast\WP\SEO\Builders\Indexable_Builder::class
                );
                if (is_object($container) && method_exists($container, 'build_for_id_and_type')) {
                    $container->build_for_id_and_type($postId, 'post');

                    return;
                }
            } catch (\Throwable) {
                // Fall through to the lazy-rebuild path below.
            }
        }

        // Fallback: nudge a known Yoast meta key so the shutdown
        // Indexable_Post_Meta_Watcher re-queues and rebuilds the row lazily.
        // Re-writing the same value still fires updated_post_meta.
        if (function_exists('get_post_meta') && function_exists('update_post_meta')) {
            $key = YoastFieldMap::PREFIX . 'meta-robots-noindex';
            $current = get_post_meta($postId, $key, true);
            if ($current !== '' && $current !== false) {
                update_post_meta($postId, $key, $current);
            }
        }
    }
}
