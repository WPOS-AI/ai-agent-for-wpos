<?php

declare(strict_types=1);

namespace WposSeo\Adapter\Aioseo;

defined('ABSPATH') || exit;

/**
 * Production {@see AioseoPostGateway} backed by the live AIOSEO `Post` model
 * (`AIOSEO\Plugin\Common\Models\Post`) over the `{prefix}aioseo_posts` table.
 *
 * AIOSEO is referenced dynamically (class-string + method calls) so this file
 * loads cleanly even when AIOSEO is not installed; {@see AioseoAdapter::detect()}
 * gates actual use behind class_exists checks. Only constructed in a real WP
 * request, never in unit tests (tests use an in-memory fake gateway).
 */
final class WpAioseoPostGateway implements AioseoPostGateway
{
    /** @var class-string */
    private const POST_MODEL = 'AIOSEO\\Plugin\\Common\\Models\\Post';

    public function getPost(int $postId): array
    {
        $post = $this->loadPost($postId);
        if ($post === null) {
            // @codeCoverageIgnoreStart
            // AIOSEO-absent guard: unreachable in any test exercising this gateway.
            return [];
            // @codeCoverageIgnoreEnd
        }

        // The Post model exposes columns as public object properties; cast to a
        // plain associative array. Closures/objects (e.g. nested options) are
        // preserved as-is for the adapter to interpret.
        return get_object_vars($post);
    }

    public function savePost(int $postId, array $columns): void
    {
        $model = self::POST_MODEL;
        if (!class_exists($model)) {
            // @codeCoverageIgnoreStart
            // AIOSEO-absent guard: unreachable in any test exercising this gateway.
            return;
            // @codeCoverageIgnoreEnd
        }

        // savePost is PATCH-aware: it merges the supplied fields onto the
        // existing row. Signature: Post::savePost( int $postId, array $data ).
        $model::savePost($postId, $this->toSaveInput($columns));
    }

    /**
     * Translate the adapter's raw `aioseo_posts` column payload into the
     * INPUT-KEY contract AIOSEO's `Post::savePost()` expects.
     *
     * AIOSEO 4.9.8 rewrote savePost to whitelist input by a logical field map
     * (see Post::getSanitizeFieldMap), NOT by raw column name: robots arrive as
     * `default`/`noindex`/…, the OG/Twitter image columns are recomputed from
     * `*_image_type` + `*_image_custom_url`, and `keyphrases` must be an
     * array — so the adapter's raw-column shape (correct for the table and for
     * the read path) is silently dropped on write unless translated here. This
     * gateway owns that WP-runtime translation; the adapter stays storage-shaped.
     *
     * @param array<string, mixed> $columns raw column => value
     * @return array<string, mixed> AIOSEO savePost input
     */
    private function toSaveInput(array $columns): array
    {
        // Raw robots column => AIOSEO savePost input key.
        $robotsKeyByColumn = [
            'robots_default' => 'default',
            'robots_noindex' => 'noindex',
            'robots_nofollow' => 'nofollow',
            'robots_noarchive' => 'noarchive',
            'robots_nosnippet' => 'nosnippet',
            'robots_noimageindex' => 'noimageindex',
            'robots_notranslate' => 'notranslate',
            'robots_noodp' => 'noodp',
            'robots_max_snippet' => 'maxSnippet',
            'robots_max_videopreview' => 'maxVideoPreview',
            'robots_max_imagepreview' => 'maxImagePreview',
        ];

        $input = [];

        foreach ($columns as $column => $value) {
            // Robots: column → logical input key (4.9.8 applyPatchFields map).
            if (isset($robotsKeyByColumn[$column])) {
                $input[$robotsKeyByColumn[$column]] = $value;
                continue;
            }

            switch ($column) {
                // canonical_url is handled via the `canonical_url` input key.
                case 'canonical_url':
                    $input['canonical_url'] = $value;
                    break;

                // The og/twitter *_url columns are recomputed by AIOSEO from the
                // *_image_type + *_image_custom_url inputs; a direct url column is
                // discarded. Route a non-empty url through the custom-image path.
                case 'og_image_url':
                    if ($value === null || $value === '') {
                        $input['og_image_type'] = 'default';
                    } else {
                        $input['og_image_type'] = 'custom_image';
                        $input['og_image_custom_url'] = $value;
                    }
                    break;

                case 'twitter_image_url':
                    if ($value === null || $value === '') {
                        $input['twitter_image_type'] = 'default';
                    } else {
                        $input['twitter_image_type'] = 'custom_image';
                        $input['twitter_image_custom_url'] = $value;
                    }
                    break;

                // keyphrases must be an array/object, not a JSON string.
                case 'keyphrases':
                    if (is_string($value)) {
                        $decoded = json_decode($value, true);
                        $value = is_array($decoded) ? $decoded : $value;
                    }
                    $input['keyphrases'] = $value;
                    break;

                // title/description/og_title/og_description/twitter_title/
                // twitter_description/twitter_use_og/twitter_card already match
                // their input key 1:1.
                default:
                    $input[$column] = $value;
                    break;
            }
        }

        return $input;
    }

    public function flushCache(int $postId): void
    {
        // AIOSEO caches the per-post row in its in-request Models cache; clearing
        // the object cache group + post cache forces a fresh DB read on next get.
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($postId, 'aioseo_posts');
        }
        if (function_exists('clean_post_cache')) {
            clean_post_cache($postId);
        }
    }

    /**
     * @return object|null the AIOSEO Post model, or null when unavailable.
     */
    private function loadPost(int $postId): ?object
    {
        $model = self::POST_MODEL;
        if (!class_exists($model)) {
            // @codeCoverageIgnoreStart
            // AIOSEO-absent guard: unreachable when the gateway is under test.
            return null;
            // @codeCoverageIgnoreEnd
        }

        /** @var object $post */
        $post = $model::getPost($postId);

        return $post;
    }
}
