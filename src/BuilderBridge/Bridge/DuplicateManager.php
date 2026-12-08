<?php
namespace WPOS\BuilderBridge\Bridge;

defined('ABSPATH') || exit;

/**
 * Duplicate-before-edit safety workflow.
 *
 * Creates a draft copy of a post (with all builder meta) before
 * AI makes changes. Backups can be listed, restored, or deleted.
 */
class DuplicateManager {

    /** Meta key that marks a post as a WPOS Bridge backup. */
    const BACKUP_META_KEY = '_wpcbridge_backup_of';

    /**
     * Meta key on a backup listing the builder meta keys it covers. A backup
     * made before this list existed has none, and restores the old way (only
     * the keys it holds are copied back).
     */
    const BACKUP_KEYS_META = '_wpcbridge_backup_keys';

    /**
     * Builder meta keys to copy when creating a backup: everything the Bridge
     * can change on a post, so a restore puts the page back as it was, not
     * just its content (page settings, custom CSS, template and layout used
     * to be left as the last write set them).
     */
    const BUILDER_META_KEYS = [
        '_et_pb_use_builder',
        '_et_pb_page_layout',
        '_et_pb_layout_content',
        '_et_pb_page_content',
        '_et_pb_builder_version',
        '_et_pb_old_content',
        '_et_pb_side_nav',
        '_et_pb_post_hide_nav',
        '_et_pb_show_title',
        '_et_pb_custom_css',
        '_et_pb_page_background_color',
        '_et_pb_gutter_width',
        '_et_pb_color_palette',
        '_et_pb_section_padding',
        '_et_pb_builder_settings',
        '_et_pb_built_for_post_type',
        '_wp_page_template',
    ];

    /**
     * Create a draft backup of $postId.
     * Returns array with original_id, backup_id, backup_url on success.
     * Returns WP_Error on failure.
     */
    public static function createBackup( int $postId ): array|\WP_Error {
        $post = get_post( $postId );
        if ( ! $post ) {
            return new \WP_Error( 'wpcbridge_not_found', "Post {$postId} not found." );
        }

        // wp_insert_post() expects slashed input, and filters post_content
        // through kses for a caller without unfiltered_html. A backup is a copy
        // of what is already stored, so it is neither re-slashed away nor
        // re-filtered.
        $newPostData = wp_slash( [
            'post_title'   => $post->post_title . ' [WPC Backup ' . wp_date( 'Y-m-d H:i' ) . ']',
            'post_content' => $post->post_content,
            'post_excerpt' => $post->post_excerpt,
            'post_status'  => 'draft',
            'post_type'    => $post->post_type,
            'post_author'  => $post->post_author,
            'post_parent'  => $post->post_parent,
        ] );

        $backupId = self::withoutKses( fn() => wp_insert_post( $newPostData, true ) );
        if ( is_wp_error( $backupId ) ) {
            return $backupId;
        }

        // Copy all builder-related meta. A key the page does not have is not
        // copied, and is what a restore uses to know it should not have it
        // either; a key it has with an empty value is copied as empty.
        foreach ( self::BUILDER_META_KEYS as $key ) {
            if ( metadata_exists( 'post', $postId, $key ) ) {
                update_post_meta( $backupId, $key, wp_slash( get_post_meta( $postId, $key, true ) ) );
            }
        }
        update_post_meta( $backupId, self::BACKUP_KEYS_META, self::BUILDER_META_KEYS );

        // Tag the backup.
        update_post_meta( $backupId, self::BACKUP_META_KEY, $postId );
        update_post_meta( $backupId, '_wpcbridge_backup_at', current_time( 'mysql' ) );
        update_post_meta( $backupId, '_wpcbridge_version', WPOS_VERSION );

        return [
            'original_id' => $postId,
            'backup_id'   => $backupId,
            'backup_url'  => get_edit_post_link( $backupId, 'raw' ) ?? '',
            'created_at'  => current_time( 'c' ),
        ];
    }

    /**
     * Run $write with WordPress's post kses filters detached, then put them
     * back exactly as they were (a caller with unfiltered_html never had them).
     *
     * @template T
     * @param callable():T $write
     * @return T
     */
    public static function withoutKses( callable $write ) {
        $attached = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
        if ( $attached ) {
            kses_remove_filters();
        }
        try {
            return $write();
        } finally {
            if ( $attached ) {
                kses_init_filters();
            }
        }
    }

    /**
     * List all backup drafts for a given post.
     */
    public static function listBackups( int $postId ): array {
        $posts = get_posts( [
            'post_type'      => 'any',
            'post_status'    => 'draft',
            'posts_per_page' => 20,
            'meta_key'       => self::BACKUP_META_KEY,
            'meta_value'     => $postId,
            'orderby'        => 'date',
            'order'          => 'DESC',
        ] );

        return array_map( function ( \WP_Post $p ) {
            return [
                'backup_id'  => $p->ID,
                'title'      => $p->post_title,
                'created_at' => get_post_meta( $p->ID, '_wpcbridge_backup_at', true ),
                'backup_url' => get_edit_post_link( $p->ID, 'raw' ) ?? '',
            ];
        }, $posts );
    }

    /**
     * Restore a post from one of its backup drafts.
     * Copies post_content and all builder meta from backup → original.
     */
    public static function restoreFromBackup( int $postId, int $backupId ): bool|\WP_Error {
        $originalId = (int) get_post_meta( $backupId, self::BACKUP_META_KEY, true );
        if ( $originalId !== $postId ) {
            return new \WP_Error( 'wpcbridge_invalid_backup', "Backup {$backupId} does not belong to post {$postId}." );
        }

        $backup = get_post( $backupId );
        if ( ! $backup ) {
            return new \WP_Error( 'wpcbridge_not_found', "Backup post {$backupId} not found." );
        }

        $result = self::withoutKses( fn() => wp_update_post( wp_slash( [
            'ID'           => $postId,
            'post_content' => $backup->post_content,
        ] ), true ) );

        if ( is_wp_error( $result ) ) {
            return $result;
        }

        // Restore builder meta. A backup that recorded which keys it covers is
        // restored exactly: a key it did not have is removed from the page, so
        // settings written after the backup do not survive the restore.
        // Backups from before that list only ever copied keys back.
        $covered = get_post_meta( $backupId, self::BACKUP_KEYS_META, true );
        $exact   = is_array( $covered );
        foreach ( $exact ? $covered : self::BUILDER_META_KEYS as $key ) {
            if ( ! in_array( $key, self::BUILDER_META_KEYS, true ) ) {
                continue;
            }
            if ( metadata_exists( 'post', $backupId, $key ) ) {
                $val = get_post_meta( $backupId, $key, true );
                if ( $exact || ( $val !== '' && $val !== false ) ) {
                    update_post_meta( $postId, $key, wp_slash( $val ) );
                }
            } elseif ( $exact ) {
                delete_post_meta( $postId, $key );
            }
        }

        return true;
    }

    /**
     * Delete a backup draft permanently.
     */
    public static function deleteBackup( int $backupId, int $expectedPostId ): bool|\WP_Error {
        $originalId = (int) get_post_meta( $backupId, self::BACKUP_META_KEY, true );
        if ( $originalId !== $expectedPostId ) {
            return new \WP_Error( 'wpcbridge_invalid_backup', "Backup {$backupId} does not belong to post {$expectedPostId}." );
        }

        $result = wp_delete_post( $backupId, true ); // force-delete, bypass trash.
        if ( ! $result ) {
            return new \WP_Error( 'wpcbridge_delete_failed', "Failed to delete backup {$backupId}." );
        }

        return true;
    }
}
