<?php
/**
 * The plugin's folders under wp-content/uploads, new and pre-rename names.
 *
 * The folders moved from `wpcursor-*` to `wpos*` names. RenameMigration moves
 * them with WP_Filesystem; when a move fails (permissions, a read-only mount)
 * or is not attempted (a folder whose files are linked from saved content, a
 * job that is still running in it), the old folder stays where it is and the
 * code keeps using it. resolve() is that rule: the new folder when it exists
 * or the old one does not, otherwise the old one.
 *
 * @package WPOS\Core
 */

namespace WPOS\Core;

defined('ABSPATH') || exit;

final class UploadDirs
{
    /**
     * New folder name => pre-rename folder name (the migration map; the old
     * names are only read from, never created).
     */
    public const LEGACY = [
        'wpos'              => 'wpcursor-ewb',
        'wpos-tpl-fonts'    => 'wpcursor-tpl-fonts',
        'wpos-mcp-sessions' => 'wpcursor-mcp-sessions',
        'wpos-acf-sessions' => 'wpcursor-acf-sessions',
        'wpos-migration'    => 'wpcursor-migration',
        'wpos-transfer'     => 'wpcursor-transfer',
    ];

    /**
     * Folders RenameMigration moves. The others stay: template fonts are
     * linked by URL from saved content, and the migration/transfer work
     * folders may hold a job that is still running.
     */
    public const MOVABLE = ['wpos', 'wpos-mcp-sessions', 'wpos-acf-sessions'];

    /** The pre-rename name of $new, or null. */
    public static function legacyName(string $new): ?string
    {
        return self::LEGACY[$new] ?? null;
    }

    /**
     * "$parent/$new", unless only the pre-rename folder exists, in which case
     * "$parent/<old>". No trailing slash, nothing is created.
     */
    public static function resolve(string $parent, string $new): string
    {
        $parent = rtrim($parent, '/\\');
        $newPath = $parent . '/' . $new;
        $old = self::legacyName($new);
        if ($old === null || is_dir($newPath)) {
            return $newPath;
        }
        $oldPath = $parent . '/' . $old;

        return is_dir($oldPath) ? $oldPath : $newPath;
    }

    /** resolve() under the uploads base dir; null when uploads is unusable. */
    public static function path(string $new): ?string
    {
        if (!function_exists('wp_upload_dir')) {
            return null;
        }
        $uploads = wp_upload_dir(null, false);
        if (!is_array($uploads) || !empty($uploads['error']) || empty($uploads['basedir'])) {
            return null;
        }

        return self::resolve((string) $uploads['basedir'], $new);
    }

    /** Both names of every folder (new first), for exclusion lists and cleanup. */
    public static function allNames(): array
    {
        $names = [];
        foreach (self::LEGACY as $new => $old) {
            $names[] = $new;
            $names[] = $old;
        }

        return $names;
    }
}
