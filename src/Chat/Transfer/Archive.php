<?php
/**
 * Zips, built to disk and streamed — never into a REST body.
 *
 * Everything that crosses as FILES rather than as rows goes through here:
 * plugin directories, theme directories, and batches of the media library. They
 * share one rule, learned the expensive way: a WP_REST_Response carrying a
 * 200 MB body is JSON-encoded, which means base64 and three copies of the file
 * in memory on a host that allocated 256 MB to the whole request. Built to a
 * temp file under uploads, streamed with readfile(), deleted, the peak cost is
 * one copy on disk and a fixed few megabytes of RAM.
 *
 * The work directory is protected on creation. It briefly holds an archive of a
 * plugin's entire source — including whatever configuration the site keeps
 * beside it — under a public uploads URL, and "briefly public" is still public.
 *
 * @package WPOS
 */

namespace WPOS\Chat\Transfer;

use WPOS\Security\SvgSanitizer;
use WPOS\Security\SvgUploadGuard;

if (!defined('ABSPATH')) {
    exit;
}

class Archive {

    /** Where archives are built, under uploads. */
    const WORK_DIR = 'wpos-transfer';

    /**
     * The protected work directory, or a WP_Error saying why there is not one.
     *
     * @return string|\WP_Error absolute path, no trailing slash.
     */
    public static function workDir() {
        $uploads = wp_upload_dir();
        $dir     = \WPOS\Core\UploadDirs::resolve((string) $uploads['basedir'], self::WORK_DIR);

        if (!wp_mkdir_p($dir)) {
            return new \WP_Error(
                'wpos_transfer_no_workdir',
                __('This site’s uploads directory is not writable, so transfer archives cannot be packaged.', 'ai-agent-for-wpos'),
                ['status' => 500]
            );
        }
        if (!file_exists($dir . '/index.php')) {
            @file_put_contents($dir . '/index.php', "<?php // Silence is golden.\n");
        }
        if (!file_exists($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "Deny from all\n");
        }

        return $dir;
    }

    /** A fresh archive path in the work directory. */
    private static function targetPath(string $label) {
        $dir = self::workDir();
        if (is_wp_error($dir)) {
            return $dir;
        }
        return $dir . '/' . sanitize_file_name($label) . '-' . wp_generate_password(8, false, false) . '.zip';
    }

    /** True when this PHP can build archives at all. */
    public static function available(): bool {
        return class_exists('ZipArchive');
    }

    private static function missingZip(): \WP_Error {
        return new \WP_Error(
            'wpos_transfer_no_zip',
            __('This site cannot build transfer archives — the ZipArchive PHP extension is not installed.', 'ai-agent-for-wpos'),
            ['status' => 501]
        );
    }

    /**
     * Zip one directory (or single file), named so it unpacks into a directory
     * of its own.
     *
     * Entries are `<dirname>/…` because that is what WordPress's installers
     * expect and what every wordpress.org zip does — a flat archive sprays its
     * contents across wp-content/plugins instead.
     *
     * @return string|\WP_Error absolute path to the archive.
     */
    public static function directory(string $label, string $source) {
        if (!self::available()) {
            return self::missingZip();
        }

        $target = self::targetPath($label);
        if (is_wp_error($target)) {
            return $target;
        }

        $zip = new \ZipArchive();
        if ($zip->open($target, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return new \WP_Error(
                'wpos_transfer_zip_failed',
                __('The transfer archive could not be created.', 'ai-agent-for-wpos'),
                ['status' => 500]
            );
        }

        if (is_file($source)) {
            $zip->addFile($source, basename($source));
        } else {
            $base     = trailingslashit(dirname($source));
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($iterator as $item) {
                $absolute = $item->getPathname();
                $relative = str_replace('\\', '/', substr($absolute, strlen($base)));
                if ($item->isDir()) {
                    $zip->addEmptyDir($relative);
                } elseif ($item->isFile() && $item->isReadable()) {
                    $zip->addFile($absolute, $relative);
                }
            }
        }
        $zip->close();

        if (!file_exists($target)) {
            return new \WP_Error(
                'wpos_transfer_zip_failed',
                __('The transfer archive could not be created.', 'ai-agent-for-wpos'),
                ['status' => 500]
            );
        }
        return $target;
    }

    /**
     * Zip a named set of files, each kept at its path RELATIVE to a base.
     *
     * This is how the media library crosses: the relative path under uploads is
     * not decoration, it is the address. `_wp_attached_file` holds
     * `2024/03/hero.jpg` and every URL in every page is built from it, so a
     * file that unpacks anywhere else is a file WordPress cannot find.
     *
     * Files that have vanished since the manifest was built are skipped rather
     * than failing the batch — a missing thumbnail must not cost the other
     * ninety-nine images in the same request.
     *
     * @param array<int,string> $relatives paths relative to $base.
     * @return string|\WP_Error absolute path to the archive.
     */
    public static function files(string $label, string $base, array $relatives) {
        if (!self::available()) {
            return self::missingZip();
        }

        $target = self::targetPath($label);
        if (is_wp_error($target)) {
            return $target;
        }

        $base = trailingslashit(str_replace('\\', '/', $base));
        $zip  = new \ZipArchive();
        if ($zip->open($target, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return new \WP_Error(
                'wpos_transfer_zip_failed',
                __('The transfer archive could not be created.', 'ai-agent-for-wpos'),
                ['status' => 500]
            );
        }

        $added = 0;
        foreach ($relatives as $relative) {
            $relative = self::safeRelative((string) $relative);
            if ($relative === '') {
                continue;
            }
            $absolute = $base . $relative;
            if (is_file($absolute) && is_readable($absolute)) {
                $zip->addFile($absolute, $relative);
                $added++;
            }
        }
        $zip->close();

        if (!file_exists($target)) {
            return new \WP_Error(
                'wpos_transfer_zip_failed',
                __('The transfer archive could not be created.', 'ai-agent-for-wpos'),
                ['status' => 500]
            );
        }
        if ($added === 0) {
            wp_delete_file($target);
            return new \WP_Error(
                'wpos_transfer_no_files',
                __('None of the requested files are on this site any more.', 'ai-agent-for-wpos'),
                ['status' => 404]
            );
        }
        return $target;
    }

    /**
     * A relative path that cannot climb out of its base, or ''.
     *
     * The paths come from a payload built by another WordPress, which is to say
     * from the network. `../../wp-config.php` is a perfectly ordinary string
     * until it is concatenated onto a base and handed to a zip builder, so it
     * is rejected here rather than trusted anywhere downstream.
     */
    public static function safeRelative(string $relative): string {
        $relative = str_replace('\\', '/', trim($relative));
        $relative = ltrim($relative, '/');

        if ($relative === '' || strpos($relative, '..') !== false || strpos($relative, "\0") !== false) {
            return '';
        }
        // An absolute Windows path ("C:/…") survives the leading-slash trim.
        if (preg_match('#^[A-Za-z]:#', $relative)) {
            return '';
        }
        return $relative;
    }

    /**
     * Unpack an archive of relative-path files into a base directory.
     *
     * Deliberately not unzip_file(): that one clears the target first, which
     * for the uploads directory would delete the media library it is being
     * asked to fill. Each entry is written where it belongs, existing files
     * overwritten (a re-run of a transfer is a repair, not a duplication).
     *
     * SVGs ARE CLEANED ON THE WAY IN (PG-046). An SVG is a document that runs
     * script on this site's origin when opened, and these bytes come from
     * another site. Each .svg entry goes through the same sanitiser as the
     * media upload routes; one that cannot be sanitised is not written and is
     * named in `errors` — and in `refused` (relative path => reason), so the
     * caller can remember it and not fetch the same bytes again on every run:
     * the sanitiser's answer for a given file never changes. A cleaned SVG is
     * usually a few bytes smaller than the source's, so a later re-run sees a
     * size mismatch and fetches it again — harmless, it is cleaned again to the
     * same bytes.
     *
     * @return array{files:int, errors:array<int,string>, refused:array<string,string>}
     */
    public static function unpackInto(string $zipPath, string $base): array {
        $out = ['files' => 0, 'errors' => [], 'refused' => []];

        if (!self::available()) {
            $out['errors'][] = __('the ZipArchive PHP extension is not installed here', 'ai-agent-for-wpos');
            return $out;
        }

        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            $out['errors'][] = __('the archive could not be opened', 'ai-agent-for-wpos');
            return $out;
        }

        $base = trailingslashit(str_replace('\\', '/', $base));

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if ($name === '' || substr($name, -1) === '/') {
                continue;
            }
            $relative = self::safeRelative($name);
            if ($relative === '') {
                $out['errors'][] = sprintf(
                    /* translators: %s: a file path from the archive. */
                    __('a file was refused because of where it wanted to be written (%s)', 'ai-agent-for-wpos'),
                    $name
                );
                continue;
            }

            /* Media only. Nothing a web server would run or read as config
               (PHP, CGI scripts, .htaccess, .user.ini) is written into
               uploads from another site's archive. Refused for good, like an
               SVG the sanitiser rejects. */
            if (\WPOS\Chat\Migration\Discovery::isExecutableName($relative)) {
                $reason = __('executable or server configuration files are not copied', 'ai-agent-for-wpos');
                $out['errors'][] = sprintf(
                    /* translators: 1: a file path, 2: why it was refused. */
                    __('%1$s was not copied: %2$s', 'ai-agent-for-wpos'),
                    $relative,
                    $reason
                );
                $out['refused'][$relative] = $reason;
                continue;
            }

            $destination = $base . $relative;
            if (!wp_mkdir_p(dirname($destination))) {
                $out['errors'][] = sprintf(
                    /* translators: %s: a directory path. */
                    __('%s could not be created', 'ai-agent-for-wpos'),
                    dirname($relative)
                );
                continue;
            }

            if (SvgSanitizer::isSvgFilename($relative)) {
                $refusal = self::writeCleanSvg($zip, $name, $destination);
                if ($refusal !== null) {
                    $out['errors'][] = sprintf(
                        /* translators: 1: a file path, 2: why it was refused. */
                        __('%1$s was not copied: %2$s', 'ai-agent-for-wpos'),
                        $relative,
                        $refusal['reason']
                    );
                    /* Only the sanitiser's verdict is final. A write that
                       failed is this site's disk, and worth trying again. */
                    if ($refusal['final']) {
                        $out['refused'][$relative] = $refusal['reason'];
                    }
                    continue;
                }
                $out['files']++;
                continue;
            }

            $stream = $zip->getStream($name);
            if (!$stream) {
                continue;
            }
            $handle = @fopen($destination, 'wb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streams a zip entry to disk with stream_copy_to_stream; WP_Filesystem has no streaming API
            if (!$handle) {
                fclose($stream); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streams a zip entry to disk with stream_copy_to_stream; WP_Filesystem has no streaming API
                $out['errors'][] = sprintf(
                    /* translators: %s: a file path. */
                    __('%s could not be written', 'ai-agent-for-wpos'),
                    $relative
                );
                continue;
            }
            stream_copy_to_stream($stream, $handle);
            fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streams a zip entry to disk with stream_copy_to_stream; WP_Filesystem has no streaming API
            fclose($stream); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streams a zip entry to disk with stream_copy_to_stream; WP_Filesystem has no streaming API
            $out['files']++;
        }

        $zip->close();
        return $out;
    }

    /**
     * Read one SVG entry, sanitise it, write the cleaned copy.
     *
     * @return array{reason:string, final:bool}|null null when written,
     *         otherwise why not, and whether the same bytes would always be
     *         refused (`final`) or the failure was this site's (worth a retry).
     */
    private static function writeCleanSvg(\ZipArchive $zip, string $name, string $destination): ?array {
        $stat = $zip->statName($name);
        if (is_array($stat) && (int) ($stat['size'] ?? 0) > SvgSanitizer::MAX_BYTES) {
            return ['reason' => __('the SVG is too large to sanitise', 'ai-agent-for-wpos'), 'final' => true];
        }
        $raw = $zip->getFromName($name);
        if ($raw === false) {
            return ['reason' => __('it could not be read out of the batch', 'ai-agent-for-wpos'), 'final' => false];
        }
        $clean = SvgUploadGuard::cleanImported($raw);
        if ($clean['svg'] === null) {
            return ['reason' => (string) $clean['error'], 'final' => true];
        }
        if (@file_put_contents($destination, $clean['svg']) === false) {
            return ['reason' => __('it could not be written', 'ai-agent-for-wpos'), 'final' => false];
        }
        return null;
    }
}
