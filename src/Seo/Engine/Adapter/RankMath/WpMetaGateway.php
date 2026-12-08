<?php

declare(strict_types=1);

namespace WposSeo\Adapter\RankMath;

defined('ABSPATH') || exit;

/**
 * Production MetaGateway backed by the WordPress post-meta API.
 *
 * Every method is a thin pass-through to the corresponding WP global. getMeta()
 * uses get_post_meta(..., single: true) which reads WordPress's own object meta
 * cache — deliberately NOT Rank Math's Post::get() static cache — so a read
 * after a write within the same request observes the fresh value. Schema rows
 * are addressed by meta_id via add_metadata / update_metadata_by_mid /
 * delete_metadata_by_mid, exactly as Rank Math persists them.
 *
 * This class only runs inside WordPress; it is excluded from unit coverage (the
 * adapter is exercised through the in-memory InMemoryMetaGateway fake).
 *
 * @codeCoverageIgnore
 */
final class WpMetaGateway implements MetaGateway
{
    public function getMeta(int $postId, string $key): mixed
    {
        $value = \get_post_meta($postId, $key, true);

        // WP returns '' for an absent single meta; normalise to null so callers
        // can distinguish "unset" from a legitimately empty string only when the
        // adapter explicitly checks metadata_exists (done in the adapter).
        if ($value === '' && !\metadata_exists('post', $postId, $key)) {
            return null;
        }

        return $value;
    }

    public function updateMeta(int $postId, string $key, mixed $value): bool
    {
        // update_post_meta returns int meta_id on insert, true on update,
        // false on failure (or when the value is unchanged). Treat the
        // unchanged/insert cases as success.
        $result = \update_post_meta($postId, $key, $value);

        return $result !== false;
    }

    public function deleteMeta(int $postId, string $key): bool
    {
        return (bool) \delete_post_meta($postId, $key);
    }

    public function getMetaRows(int $postId, string $key): array
    {
        // The contract requires meta_id => value (the adapter addresses rows by
        // meta_id via update_metadata_by_mid). get_metadata_raw / get_post_meta
        // drop the meta_id, so query the meta table directly to preserve it.
        global $wpdb;

        $rows = [];
        /** @var array<int, object>|null $records */
        $records = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s",
                $postId,
                $key,
            ),
        );
        foreach ($records ?? [] as $record) {
            $rows[(int) $record->meta_id] = \maybe_unserialize($record->meta_value);
        }

        return $rows;
    }

    public function addMeta(int $postId, string $key, mixed $value): int|false
    {
        $mid = \add_metadata('post', $postId, $key, $value);

        return is_int($mid) ? $mid : false;
    }

    public function updateMetaByMid(int $metaId, mixed $value, ?string $key = null): bool
    {
        // WP's update_metadata_by_mid signature is ($meta_type, $meta_id, $meta_value, $meta_key = false).
        return (bool) \update_metadata_by_mid('post', $metaId, $value, $key ?? false);
    }

    public function deleteMetaByMid(int $metaId): bool
    {
        return (bool) \delete_metadata_by_mid('post', $metaId);
    }
}
