<?php
/**
 * `wp wpos-svg scan` — rescan the SVGs already in the uploads directory (PG-046).
 *
 * The upload sanitiser only sees files stored after it shipped. SVGs a site
 * stored earlier (through the plugin's media routes, a Transfer, or anything
 * else) are untouched until somebody looks, so this walks uploads and runs
 * every .svg/.svgz through the same sanitiser.
 *
 * Dry run by default: it only reports. With --fix, a file in which the
 * sanitiser found active or external content is rewritten in place with the
 * cleaned copy. Files that cannot be sanitised at all (entities, malformed XML,
 * svgz, a root that is not <svg>) are never changed; they are listed for a
 * person to look at and delete from the Media Library if they are hostile.
 *
 * @package WPOS\Security
 */

namespace WPOS\Security;

defined('ABSPATH') || exit;

final class SvgRescanCommand
{
    /**
     * Scan the uploads directory for SVGs with active or external content.
     *
     * ## OPTIONS
     *
     * [--fix]
     * : Rewrite each SVG that has active/external content with its cleaned copy,
     * and update its attachment's content hash. Without it nothing is written.
     *
     * [--format=<format>]
     * : table, csv or json. Default table.
     *
     * ## EXAMPLES
     *
     *     wp wpos-svg scan
     *     wp wpos-svg scan --fix
     *
     * @param list<string>         $args
     * @param array<string,string> $assoc
     */
    public function scan(array $args, array $assoc): void
    {
        $uploads = wp_upload_dir(null, false);
        $base    = (string) ($uploads['basedir'] ?? '');
        if ($base === '' || !is_dir($base)) {
            \WP_CLI::error('The uploads directory could not be found.');
        }

        $fix  = !empty($assoc['fix']);
        $rows = [];
        $tally = ['clean' => 0, 'threats' => 0, 'cleaned' => 0, 'unsanitisable' => 0, 'unreadable' => 0];
        foreach (self::svgFiles($base) as $path) {
            $r = self::scanFile($path, $fix);
            $tally[$r['status']]++;
            $relative = ltrim(str_replace('\\', '/', substr($path, strlen($base))), '/');
            if ($r['status'] === 'cleaned') {
                self::refreshAttachmentHash($relative, $path);
            }
            if ($r['status'] !== 'clean') {
                $rows[] = [
                    'file'   => $relative,
                    'status' => $r['status'],
                    'detail' => $r['detail'],
                ];
            }
        }

        if ($rows) {
            \WP_CLI\Utils\format_items($assoc['format'] ?? 'table', $rows, ['file', 'status', 'detail']);
        }
        \WP_CLI::log(sprintf(
            '%d clean, %d with active/external content%s, %d cleaned, %d unsanitisable, %d unreadable.',
            $tally['clean'],
            $tally['threats'],
            $fix ? '' : ' (dry run: re-run with --fix to clean them)',
            $tally['cleaned'],
            $tally['unsanitisable'],
            $tally['unreadable']
        ));
        if ($tally['unsanitisable'] > 0) {
            \WP_CLI::warning('Unsanitisable SVGs were left as they are. Check each one and delete it from the Media Library if it is not a legitimate image.');
        }
    }

    /**
     * Scan one file; with $fix, rewrite it when the sanitiser found threats.
     *
     * @return array{status:'clean'|'threats'|'cleaned'|'unsanitisable'|'unreadable', detail:string}
     */
    public static function scanFile(string $path, bool $fix): array
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return ['status' => 'unreadable', 'detail' => 'the file could not be read'];
        }
        $result = SvgSanitizer::sanitize($raw);
        if (!$result['ok'] || $result['svg'] === null) {
            return ['status' => 'unsanitisable', 'detail' => (string) $result['error']];
        }
        if ($result['threats'] === []) {
            return ['status' => 'clean', 'detail' => ''];
        }
        $detail = implode('; ', array_slice($result['threats'], 0, 5));
        if (!$fix) {
            return ['status' => 'threats', 'detail' => $detail];
        }
        if (@file_put_contents($path, $result['svg']) === false) {
            return ['status' => 'threats', 'detail' => 'could not be rewritten: ' . $detail];
        }
        return ['status' => 'cleaned', 'detail' => $detail];
    }

    /**
     * After --fix rewrote a file, bring its attachment's `_wpos_sha256`
     * (the media routes' content dedupe key) up to date. Left stale, a later
     * upload of the ORIGINAL hostile bytes would match it and be answered with
     * this attachment, and the cleaned bytes would never match. Only
     * attachments that already carry the meta are touched.
     */
    private static function refreshAttachmentHash(string $relative, string $path): void
    {
        $ids = get_posts([
            'post_type'      => 'attachment',
            'post_status'    => 'any',
            'posts_per_page' => 5,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'meta_key'       => '_wp_attached_file',
            'meta_value'     => $relative,
        ]);
        if (!$ids) {
            return;
        }
        $hash = @hash_file('sha256', $path);
        if (!$hash) {
            return;
        }
        foreach ($ids as $id) {
            if (metadata_exists('post', (int) $id, '_wpos_sha256')) {
                update_post_meta((int) $id, '_wpos_sha256', $hash);
            }
        }
    }

    /** @return \Generator<int,string> absolute paths of every .svg/.svgz under $base */
    public static function svgFiles(string $base): \Generator
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY,
            \RecursiveIteratorIterator::CATCH_GET_CHILD
        );
        foreach ($it as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isFile() && !$file->isLink() && SvgSanitizer::isSvgFilename($file->getFilename())) {
                yield $file->getPathname();
            }
        }
    }
}
