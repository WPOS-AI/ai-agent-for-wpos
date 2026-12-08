<?php
/**
 * Files landing on the destination.
 *
 * The counterpart to FileScanner: it names and serves, this decides what is
 * still wanted and writes it down.
 *
 * RESUME IS DECIDED BY THE DISK, NOT BY A LEDGER. The obvious way to make a
 * ten-gigabyte upload directory resumable is to record every file as it
 * arrives — but that ledger is then a quarter of a million entries the job has
 * to hold, write and re-read on every tick, and it is wrong the moment it
 * disagrees with reality. Instead each manifest entry is compared against what
 * is actually on this disk: same relative path, same byte size, and the file is
 * already here. A run that died at six gigabytes finds six gigabytes present
 * and asks for the rest.
 *
 * That also makes the stage self-healing rather than merely resumable. A file
 * that arrived truncated has the wrong size, so it is asked for again on the
 * next pass without anybody having to notice it was damaged.
 *
 * SIZE, NOT MTIME, IS THE TEST. An unzip sets the modification time from the
 * archive on some hosts and to now on others, so an mtime comparison declares
 * either everything present or nothing present depending on which host it is
 * running on. Size is the property that survives the trip.
 *
 * WHAT IS DELETED, AND WHEN. A clone means the destination ends up holding what
 * the source holds — so a plugin directory that exists HERE and not there has
 * to go, or the destination runs a plugin the source does not. That sweep is
 * deliberately the LAST thing the file stage does, after every file has landed:
 * deleting first would mean a migration interrupted halfway had removed the
 * destination's plugins and not yet installed the source's, which is a site
 * that does not boot.
 *
 * @package WPOS
 */

namespace WPOS\Chat\Migration;

if (!defined('ABSPATH')) {
    exit;
}

class FileReceiver {

    /** Where incoming archives are written before being unpacked. */
    private static function workDir(): string {
        return Discovery::workDir();
    }

    /** Where the destination keeps its own copy of the source's file list. */
    private static function expectedPath(): string {
        return self::workDir() . '/expected.tsv';
    }

    /** Paths the source said had vanished by the time they were asked for. */
    private static function vanishedPath(): string {
        return self::workDir() . '/vanished.tsv';
    }

    /** Paths that arrived a different size from the manifest's, with the size
     *  that actually arrived — the file changed on the source in between. */
    private static function resizedPath(): string {
        return self::workDir() . '/resized.tsv';
    }

    /**
     * Record what the source said it has, as the pages arrive.
     *
     * ON DISK, NOT IN THE JOB. The obvious place is the job record — and it was,
     * until the arithmetic: a site with a quarter of a million files makes that
     * array twenty megabytes of JSON that every status poll re-reads and every
     * step re-writes. Worse, it was DELETED after the sweep, which meant the one
     * thing verification most needs — the definitive list of what should be here
     * — did not exist by the time verification ran, and the file check could
     * only compare two counters.
     *
     * A tab-separated file appended to as pages arrive costs nothing to write,
     * survives the database being replaced, and lets the audit below name every
     * missing file rather than reporting a shortfall.
     */
    public static function recordExpected(array $entries, bool $reset = false): void {
        if ($reset) {
            /* A new list is a new run: what vanished or changed size during the
               last one says nothing about this one. */
            wp_delete_file(self::vanishedPath());
            wp_delete_file(self::resizedPath());
        }

        $path   = self::expectedPath();
        $handle = @fopen($path, $reset ? 'wb' : 'ab'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streams a multi-GB clone transfer to disk in chunks; WP_Filesystem has no streaming API
        if (!$handle) {
            return;
        }
        foreach ($entries as $entry) {
            $relative = isset($entry['path']) ? (string) $entry['path'] : '';
            if ($relative === '' || strpos($relative, "\t") !== false || strpos($relative, "\n") !== false) {
                continue;
            }
            fwrite($handle, $relative . "\t" . (int) ($entry['bytes'] ?? 0) . "\n"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- streams a multi-GB clone transfer to disk in chunks; WP_Filesystem has no streaming API
        }
        fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streams a multi-GB clone transfer to disk in chunks; WP_Filesystem has no streaming API
    }

    /**
     * Compare what the source said it has against what is actually on this disk.
     *
     * The whole list, every file, not a sample — a `stat` is cheap and the
     * question being answered is whether a migration lost anything, which a
     * sample cannot answer. Names what is missing and what arrived the wrong
     * size, both bounded in the report so a catastrophically failed run does not
     * produce a hundred-megabyte status document.
     *
     * NOT EVERY ABSENCE IS A LOSS. Two kinds of file are exempt — counted in
     * `skipped` / `drifted` rather than in `missing` / `wrong_size`, and left
     * out of `expected`:
     *
     *   vanished  the source said, when the batch was asked for, that the file
     *             no longer existed there (FileScanner::batchZip's `missing`,
     *             recorded by unpack(), plus any passed in `$vanished`). A file
     *             the source does not have is not one this site failed to get.
     *   volatile  under a path a plugin regenerates (FileScanner::isVolatilePath)
     *             — page caches, Elementor's per-page CSS. Absent or a
     *             different size is the normal state of those on a live site,
     *             and the plugin rebuilds them on the next request.
     *
     * A file the source served at a different size than its manifest line
     * said (it changed in between) is measured against the size that ARRIVED,
     * which unpack() recorded — otherwise every file edited during a migration
     * would fail the size check despite being exactly the source's current
     * copy.
     *
     * @param  array<int,string> $vanished extra vanished paths, e.g. the job's `vanished_files`.
     * @return array{expected:int,expected_bytes:int,present:int,present_bytes:int,
     *               missing:array<int,string>,missing_count:int,
     *               wrong_size:array<int,string>,wrong_size_count:int,
     *               skipped:array<int,string>,skipped_count:int,drifted_count:int,ok:bool}
     */
    public static function auditExpected(int $report = 25, array $vanished = []): array {
        $out = [
            'expected' => 0, 'expected_bytes' => 0,
            'present'  => 0, 'present_bytes'  => 0,
            'missing'  => [], 'missing_count'  => 0,
            'wrong_size' => [], 'wrong_size_count' => 0,
            'skipped'  => [], 'skipped_count' => 0, 'drifted_count' => 0,
            'ok' => false,
        ];

        $path = self::expectedPath();
        if (!is_file($path)) {
            return $out;
        }

        $handle = @fopen($path, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streams a multi-GB clone transfer to disk in chunks; WP_Filesystem has no streaming API
        if (!$handle) {
            return $out;
        }

        $base    = Discovery::contentDir();
        $gone    = self::vanishedIndex() + array_fill_keys(array_map('strval', $vanished), true);
        $resized = self::resizedIndex();

        while (($line = fgets($handle)) !== false) {
            $line = rtrim($line, "\n");
            if ($line === '') {
                continue;
            }
            $parts = explode("\t", $line);
            if (count($parts) < 2) {
                continue;
            }
            $relative = $parts[0];
            $size     = isset($resized[$relative]) ? (int) $resized[$relative] : (int) $parts[1];
            $exempt   = isset($gone[$relative]) || FileScanner::isVolatilePath($relative);

            $local = $base . '/' . $relative;
            if (!is_file($local)) {
                if ($exempt) {
                    $out['skipped_count']++;
                    if (count($out['skipped']) < $report) {
                        $out['skipped'][] = $relative;
                    }
                    continue;
                }
                $out['expected']++;
                $out['expected_bytes'] += $size;
                $out['missing_count']++;
                if (count($out['missing']) < $report) {
                    $out['missing'][] = $relative;
                }
                continue;
            }

            $have = (int) @filesize($local);
            $out['expected']++;
            $out['expected_bytes'] += $exempt ? $have : $size;
            $out['present']++;
            $out['present_bytes'] += $have;

            if ($have !== $size && $exempt) {
                $out['drifted_count']++;
                continue;
            }
            if ($have !== $size) {
                $out['wrong_size_count']++;
                if (count($out['wrong_size']) < $report) {
                    $out['wrong_size'][] = sprintf('%s (%d bytes, expected %d)', $relative, $have, $size);
                }
            }
        }
        fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streams a multi-GB clone transfer to disk in chunks; WP_Filesystem has no streaming API

        $out['ok'] = $out['missing_count'] === 0 && $out['wrong_size_count'] === 0;
        return $out;
    }

    /**
     * A sample of local files with their checksums, to be compared against the
     * source's.
     *
     * Sampled, and this is the one place sampling is right: a size match already
     * proves length, so a hash is guarding against the rarer failure where bytes
     * were corrupted in transit without changing the count. Hashing a
     * ten-gigabyte library to rule that out would cost more than the migration.
     * `crc32b` rather than sha256 for the same reason — it catches transport
     * corruption, which is what is being looked for.
     *
     * Vanished and volatile paths (see auditExpected) are never sampled: a
     * cache file the source regenerated between the copy and this check
     * differs byte for byte and proves nothing about the transport — it would
     * only fail a migration that carried every byte it was given.
     *
     * @param  array<int,string> $vanished extra vanished paths, as for auditExpected.
     * @return array<string,string> relative path => crc32b
     */
    public static function sampleChecksums(int $count = 40, array $vanished = []): array {
        $path = self::expectedPath();
        if (!is_file($path)) {
            return [];
        }

        $lines = 0;
        $handle = @fopen($path, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streams a multi-GB clone transfer to disk in chunks; WP_Filesystem has no streaming API
        if (!$handle) {
            return [];
        }
        while (fgets($handle) !== false) {
            $lines++;
        }
        if ($lines === 0) {
            fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streams a multi-GB clone transfer to disk in chunks; WP_Filesystem has no streaming API
            return [];
        }

        /* Evenly spaced through the list rather than the first N, so the sample
           covers plugins, themes and uploads instead of whatever sorts first. */
        $step = max(1, (int) floor($lines / max(1, $count)));
        rewind($handle);

        $base = Discovery::contentDir();
        $gone = self::vanishedIndex() + array_fill_keys(array_map('strval', $vanished), true);
        $out  = [];
        $i    = 0;

        while (($line = fgets($handle)) !== false && count($out) < $count) {
            if ($i++ % $step !== 0) {
                continue;
            }
            $parts = explode("\t", rtrim($line, "\n"));
            if (count($parts) < 2) {
                continue;
            }
            if (isset($gone[$parts[0]]) || FileScanner::isVolatilePath($parts[0])) {
                continue;
            }
            $local = $base . '/' . $parts[0];
            if (!is_file($local)) {
                continue;
            }
            /* A very large file is skipped rather than read in full for a
               checksum whose only job is to catch transit corruption. */
            if ((int) @filesize($local) > 33554432) {
                continue;
            }
            $hash = @hash_file('crc32b', $local);
            if (is_string($hash)) {
                $out[$parts[0]] = $hash;
            }
        }
        fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streams a multi-GB clone transfer to disk in chunks; WP_Filesystem has no streaming API

        return $out;
    }

    /**
     * Of these manifest entries, which are not already here?
     *
     * @param  array<int,array{path:string,bytes:int}> $entries
     * @return array{wanted:array<int,array>, present:int, presentBytes:int}
     */
    public static function outstanding(array $entries): array {
        $base   = Discovery::contentDir();
        $wanted = [];
        $have   = 0;
        $bytes  = 0;

        foreach ($entries as $entry) {
            $relative = isset($entry['path']) ? (string) $entry['path'] : '';
            if ($relative === '' || !Discovery::pathIsReceived($relative)) {
                continue;
            }
            $size  = isset($entry['bytes']) ? (int) $entry['bytes'] : 0;
            $local = $base . '/' . ltrim(str_replace('\\', '/', $relative), '/');

            if (is_file($local) && (int) @filesize($local) === $size) {
                $have++;
                $bytes += $size;
                continue;
            }
            $wanted[] = ['path' => $relative, 'bytes' => $size];
        }

        return ['wanted' => $wanted, 'present' => $have, 'presentBytes' => $bytes];
    }

    /**
     * Write an archive of relative paths into wp-content.
     *
     * NOT `unzip_file()`, and the difference matters: that one clears its
     * destination before extracting, which here is wp-content — it would delete
     * the site to make room for a batch of forty files from it.
     *
     * Every entry is re-validated on the way out of the archive. The archive
     * came over the network, and a zip is perfectly capable of holding an entry
     * called `../../wp-config.php`; the name inside the archive is treated with
     * exactly as much suspicion as the request that asked for it.
     *
     * WHAT CAME BACK, NOT JUST HOW MUCH. Besides the counts:
     *
     *   missing   paths the source said no longer exist there (its batch
     *             report, see FileScanner::batchZip). The caller should stop
     *             asking for these; they are also recorded on disk so
     *             auditExpected() does not call them lost.
     *   refused   paths the source will not hand over.
     *   sizes     relative path => bytes actually written, for every file that
     *             landed. A file that changed on the source since the manifest
     *             arrives at its NEW size, and this is the number to compare
     *             against — not the manifest's.
     *
     * @param  array<string,int> $expectedSizes optional path => manifest size;
     *                                          a file landing at a different
     *                                          size is recorded as resized so
     *                                          the audit measures it correctly.
     * @return array{files:int,bytes:int,errors:array<int,string>,missing:array<int,string>,refused:array<int,string>,sizes:array<string,int>}
     */
    public static function unpack(string $zipPath, array $expectedSizes = []): array {
        $out = ['files' => 0, 'bytes' => 0, 'errors' => [], 'missing' => [], 'refused' => [], 'sizes' => []];

        if (!class_exists('ZipArchive')) {
            $out['errors'][] = __('the ZipArchive PHP extension is not installed here', 'ai-agent-for-wpos');
            return $out;
        }

        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            $out['errors'][] = __('a batch of files arrived damaged and could not be opened', 'ai-agent-for-wpos');
            return $out;
        }

        $report = self::parseBatchReport((string) $zip->getArchiveComment());
        $out['missing'] = $report['missing'];
        $out['refused'] = $report['refused'];
        if ($report['missing']) {
            self::recordVanished($report['missing']);
        }

        $base = Discovery::contentDir();

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if ($name === '' || substr($name, -1) === '/') {
                continue;
            }

            $relative = self::safeRelative($name);
            if ($relative === '') {
                $out['errors'][] = sprintf(
                    /* translators: %s: a file path from inside the archive. */
                    __('a file was refused because of where it wanted to be written (%s)', 'ai-agent-for-wpos'),
                    $name
                );
                continue;
            }

            $destination = $base . '/' . $relative;
            $directory   = dirname($destination);

            if (!is_dir($directory) && !wp_mkdir_p($directory)) {
                $out['errors'][] = sprintf(
                    /* translators: %s: a directory path. */
                    __('%s could not be created', 'ai-agent-for-wpos'),
                    dirname($relative)
                );
                continue;
            }

            $stream = $zip->getStream($name);
            if (!$stream) {
                $out['errors'][] = sprintf(
                    /* translators: %s: a file path. */
                    __('%s could not be read out of the batch', 'ai-agent-for-wpos'),
                    $relative
                );
                continue;
            }

            /* Written to a neighbouring temporary name and moved into place, so
               a write that dies halfway leaves the previous file intact rather
               than a truncated one that the size check would then accept as
               correct on the next pass. */
            $temporary = $destination . '.wpos-part';
            $handle    = @fopen($temporary, 'wb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streams a multi-GB clone transfer to disk in chunks; WP_Filesystem has no streaming API
            if (!$handle) {
                fclose($stream); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streams a multi-GB clone transfer to disk in chunks; WP_Filesystem has no streaming API
                $out['errors'][] = sprintf(
                    /* translators: %s: a file path. */
                    __('%s could not be written', 'ai-agent-for-wpos'),
                    $relative
                );
                continue;
            }

            $written = stream_copy_to_stream($stream, $handle);
            fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streams a multi-GB clone transfer to disk in chunks; WP_Filesystem has no streaming API
            fclose($stream); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streams a multi-GB clone transfer to disk in chunks; WP_Filesystem has no streaming API

            if ($written === false || !@rename($temporary, $destination)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic swap of the fully written temp file into place; WP_Filesystem::move() is not atomic
                wp_delete_file($temporary);
                $out['errors'][] = sprintf(
                    /* translators: %s: a file path. */
                    __('%s could not be put in place', 'ai-agent-for-wpos'),
                    $relative
                );
                continue;
            }

            /* Ordinary file permissions for this install, not the source's.
               Copying the source's mode is how a migration lands a 0600 plugin
               file that the destination's web server cannot read. */
            @chmod($destination, defined('FS_CHMOD_FILE') ? FS_CHMOD_FILE : 0644); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- same direct-filesystem context as the streamed write above; resets the mode to FS_CHMOD_FILE

            $out['files']++;
            $out['bytes'] += (int) $written;
            $out['sizes'][$relative] = (int) $written;
        }

        $zip->close();

        $resized = [];
        foreach ($out['sizes'] as $relative => $written) {
            if (isset($expectedSizes[$relative]) && (int) $expectedSizes[$relative] !== $written) {
                $resized[$relative] = $written;
            }
        }
        if ($resized) {
            self::recordResized($resized);
        }

        return $out;
    }

    /**
     * The source's batch report, read out of an archive without unpacking it.
     *
     * @return array{missing:array<int,string>,refused:array<int,string>}
     */
    public static function batchReport(string $zipPath): array {
        if (!class_exists('ZipArchive')) {
            return ['missing' => [], 'refused' => []];
        }
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return ['missing' => [], 'refused' => []];
        }
        $comment = (string) $zip->getArchiveComment();
        $zip->close();
        return self::parseBatchReport($comment);
    }

    /**
     * An archive comment into a batch report.
     *
     * An archive from a source that predates the report has no comment, and
     * reports nothing — which is exactly what it used to mean. Every path is
     * put through safeRelative(): the comment came over the network like the
     * entries did, and these names end up in the job and in files on disk.
     *
     * @return array{missing:array<int,string>,refused:array<int,string>}
     */
    public static function parseBatchReport(string $comment): array {
        $out  = ['missing' => [], 'refused' => []];
        $data = $comment === '' ? null : json_decode($comment, true);
        if (!is_array($data) || empty($data[\WPOS\Core\LegacyProtocol::JSON_BATCH_MARKER])) {
            return $out;
        }
        foreach (['missing', 'refused'] as $key) {
            foreach (array_slice((array) ($data[$key] ?? []), 0, FileScanner::BATCH_MAX_FILES) as $path) {
                if (!is_string($path) || strpos($path, "\t") !== false || strpos($path, "\n") !== false) {
                    continue;
                }
                $safe = self::safeRelative($path);
                if ($safe !== '') {
                    $out[$key][] = $safe;
                }
            }
        }
        return $out;
    }

    /** Note paths the source reported gone, for the audit. */
    public static function recordVanished(array $paths): void {
        $handle = @fopen(self::vanishedPath(), 'ab'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streams a multi-GB clone transfer to disk in chunks; WP_Filesystem has no streaming API
        if (!$handle) {
            return;
        }
        foreach ($paths as $path) {
            $path = (string) $path;
            if ($path === '' || strpos($path, "\t") !== false || strpos($path, "\n") !== false) {
                continue;
            }
            fwrite($handle, $path . "\n"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- streams a multi-GB clone transfer to disk in chunks; WP_Filesystem has no streaming API
        }
        fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streams a multi-GB clone transfer to disk in chunks; WP_Filesystem has no streaming API
    }

    /** @return array<string,bool> */
    private static function vanishedIndex(): array {
        $path = self::vanishedPath();
        if (!is_file($path)) {
            return [];
        }
        $out = [];
        foreach ((array) @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $out[(string) $line] = true;
        }
        return $out;
    }

    /** @param array<string,int> $sizes */
    private static function recordResized(array $sizes): void {
        $handle = @fopen(self::resizedPath(), 'ab'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streams a multi-GB clone transfer to disk in chunks; WP_Filesystem has no streaming API
        if (!$handle) {
            return;
        }
        foreach ($sizes as $path => $bytes) {
            fwrite($handle, $path . "\t" . (int) $bytes . "\n"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- streams a multi-GB clone transfer to disk in chunks; WP_Filesystem has no streaming API
        }
        fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streams a multi-GB clone transfer to disk in chunks; WP_Filesystem has no streaming API
    }

    /** @return array<string,int> later lines win, so the newest size counts. */
    private static function resizedIndex(): array {
        $path = self::resizedPath();
        if (!is_file($path)) {
            return [];
        }
        $out = [];
        foreach ((array) @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $parts = explode("\t", (string) $line);
            if (count($parts) === 2) {
                $out[$parts[0]] = (int) $parts[1];
            }
        }
        return $out;
    }

    /**
     * Append a range of bytes to a file being fetched in slices.
     *
     * Very large files — a course video, a database export somebody left in
     * uploads — do not fit in a batch and are not worth failing a migration
     * over. They arrive as ranges, appended in order, into a `.part` file that
     * becomes the real one when the last range lands.
     *
     * WRITTEN AT THE OFFSET IT NAMES, which is what makes a slice safe to send
     * twice. A slice whose answer was lost on the way back is asked for again
     * from the same offset — by which time the part file already holds it. It
     * used to be that any offset other than the part file's exact length
     * deleted the part file and dropped the file from the migration, so one
     * lost reply cost a four-hundred-megabyte video. Now:
     *
     *   offset == what is here   appended, as before.
     *   offset <  what is here   the part file is cut back to the offset and
     *                            the slice written there. Same bytes, same
     *                            place — idempotent.
     *   offset >  what is here   a gap, which cannot be filled from this slice.
     *                            Nothing is deleted: the answer is not-ok with
     *                            `next_offset` naming where to resume from.
     *
     * @return array{ok:bool,written:int,next_offset:int,message:string}
     */
    public static function appendRange(string $relative, string $bytes, int $offset, int $total): array {
        $relative = self::safeRelative($relative);
        if ($relative === '') {
            return ['ok' => false, 'written' => 0, 'next_offset' => 0, 'message' => 'refused a file path'];
        }

        $destination = Discovery::contentDir() . '/' . $relative;
        $temporary   = $destination . '.wpos-part';

        if (!is_dir(dirname($destination)) && !wp_mkdir_p(dirname($destination))) {
            return ['ok' => false, 'written' => 0, 'next_offset' => 0, 'message' => 'the directory could not be created'];
        }

        $offset = max(0, $offset);
        clearstatcache(true, $temporary);
        $have = is_file($temporary) ? (int) @filesize($temporary) : 0;

        /* A slice from past the end of what is here would leave a hole that the
           size check could not see. Refused WITHOUT touching the part file, so
           the bytes already here are kept and the fetch resumes from them. */
        if ($offset > $have) {
            return ['ok' => false, 'written' => 0, 'next_offset' => $have, 'message' => 'a slice arrived ahead of the file; it will resume from what is already here'];
        }

        /* 'c+b', not 'ab': append mode ignores the seek on every platform
           PHP runs on, and the whole point is writing AT the offset. */
        $handle = @fopen($temporary, $offset === 0 ? 'wb' : 'c+b'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streams a multi-GB clone transfer to disk in chunks; WP_Filesystem has no streaming API
        if (!$handle) {
            return ['ok' => false, 'written' => 0, 'next_offset' => $have, 'message' => 'the file could not be opened for writing'];
        }
        if ($offset > 0) {
            ftruncate($handle, $offset);
            fseek($handle, $offset);
        }
        $written = @fwrite($handle, $bytes); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- streams a multi-GB clone transfer to disk in chunks; WP_Filesystem has no streaming API
        fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streams a multi-GB clone transfer to disk in chunks; WP_Filesystem has no streaming API

        if ($written === false) {
            return ['ok' => false, 'written' => 0, 'next_offset' => $offset, 'message' => 'the slice could not be written'];
        }

        clearstatcache(true, $temporary);
        $now = (int) @filesize($temporary);
        if ($now >= $total) {
            if (!@rename($temporary, $destination)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic swap of the fully written temp file into place; WP_Filesystem::move() is not atomic
                wp_delete_file($temporary);
                return ['ok' => false, 'written' => (int) $written, 'next_offset' => 0, 'message' => 'the finished file could not be put in place'];
            }
            @chmod($destination, defined('FS_CHMOD_FILE') ? FS_CHMOD_FILE : 0644); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- same direct-filesystem context as the streamed write above; resets the mode to FS_CHMOD_FILE
        }

        return ['ok' => true, 'written' => (int) $written, 'next_offset' => $now, 'message' => ''];
    }

    /** Save an incoming archive to scratch and hand back its path. */
    public static function stash(string $body): string {
        $path   = self::workDir() . '/incoming-' . wp_generate_password(16, false, false) . '.zip';
        $handle = @fopen($path, 'wb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streams a multi-GB clone transfer to disk in chunks; WP_Filesystem has no streaming API
        if (!$handle) {
            return '';
        }
        fwrite($handle, $body); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- streams a multi-GB clone transfer to disk in chunks; WP_Filesystem has no streaming API
        fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streams a multi-GB clone transfer to disk in chunks; WP_Filesystem has no streaming API
        return $path;
    }

    /**
     * Delete what this site has under wp-content that the source does not.
     *
     * Run once, at the END of the file stage, from the completed manifest. A
     * clone that only ever adds leaves the destination running the plugins it
     * had before alongside the ones that arrived — which for a security plugin
     * or a second cache plugin is a site that behaves like neither source nor
     * destination.
     *
     * Bounded to what the migration was actually responsible for: a path is
     * removed only if it is inside a top-level wp-content entry the SOURCE also
     * sent something for. A destination directory the source has never heard of
     * — an agency's own `wp-content/deploy-scripts` — is left alone, because a
     * migration is not a licence to empty a server.
     *
     * @param  array<string,bool> $expected every relative path the source sent.
     * @param  array<string,bool> $roots    top-level entries the source has.
     * @return array{removed:int,bytes:int}
     */
    public static function sweepExtras(array $expected, array $roots): array {
        $base    = Discovery::contentDir();
        $removed = 0;
        $bytes   = 0;

        /* The expected set is read off disk rather than taken from the caller:
           it is the same list verification uses, it is complete (the caller's
           copy no longer is, since holding a quarter of a million paths in the
           job record was what made every status poll expensive), and a sweep
           working from a PARTIAL list would delete files that did arrive. */
        $expected = self::expectedIndex() ?: $expected;
        if (!$expected) {
            /* No list at all means no basis for deciding what is extra. Doing
               nothing is the only safe answer — the alternative is deleting the
               destination's wp-content because a file could not be read. */
            return ['removed' => 0, 'bytes' => 0];
        }

        foreach (array_keys($roots) as $root) {
            /* Only the roots this install writes. In the free edition that is
               uploads and fonts: a destination's own plugins and themes are
               never swept for being absent on the source. */
            if (!Discovery::rootIsCarried((string) $root)) {
                continue;
            }
            $path = $base . '/' . $root;
            if (!is_dir($path)) {
                continue;
            }
            foreach (self::walkLocal($base, (string) $root) as $relative) {
                if (isset($expected[$relative])) {
                    continue;
                }
                $full = $base . '/' . $relative;
                if (!is_file($full)) {
                    continue;
                }
                $size = (int) @filesize($full);
                if (\WPOS\Support\Files::delete($full)) {
                    $removed++;
                    $bytes += $size;
                }
            }
        }

        return ['removed' => $removed, 'bytes' => $bytes];
    }

    /**
     * Drop the cache drop-ins this install is left holding.
     *
     * A drop-in is a single PHP file in wp-content that WordPress loads before
     * almost anything else, and the two cache ones are written by a plugin
     * against the machine they were written on — LiteSpeed's names the absolute
     * path of its own plugin directory, W3TC's and WP Rocket's name theirs, a
     * Redis drop-in names a socket.
     *
     * Neither side's copy can be right here. The SOURCE's is excluded from the
     * transfer (Discovery::fileDenylist) because it quotes the source server's
     * home directory: copied verbatim, LiteSpeed's printed "Can NOT find LSCWP
     * path for object cache initialization in /home/<source>/.../object-cache.php"
     * on every request of the migrated site. And THIS install's own copy names
     * a plugin directory that the migration has just replaced with the
     * source's — so if the destination had LiteSpeed and the source did not,
     * the file that survives points at a directory the sweep deleted.
     *
     * So both go, and the answer is the one WordPress ships with: no persistent
     * object cache, no page cache, the in-memory cache that has always been the
     * default. A caching plugin that is actually installed writes its drop-in
     * again the first time it runs — that is how it got there to begin with.
     *
     * `db.php` is deliberately NOT swept. It is the database layer rather than
     * a cache: a WPOS trial sandbox runs the SQLite integration drop-in, and
     * deleting it leaves an install that cannot reach its own database at all.
     * It is excluded from the COPY for the same reason, and left alone here.
     *
     * @return array{removed:array<int,string>}
     */
    public static function clearStaleDropins(): array {
        $base    = Discovery::contentDir();
        $removed = [];

        /* An install that does not carry code does not replace the plugin
           directories these drop-ins name, so its own drop-ins are still
           right — and deleting a top-level wp-content PHP file is exactly the
           code-file write the free edition does not make. */
        if (!Discovery::carriesCode()) {
            return ['removed' => $removed];
        }

        foreach (['object-cache.php', 'advanced-cache.php'] as $dropin) {
            $path = $base . '/' . $dropin;
            if (!is_file($path)) {
                continue;
            }
            if (\WPOS\Support\Files::delete($path)) {
                $removed[] = $dropin;
            }
        }

        /* WP_CACHE stays as it is. It lives in wp-config.php, which no
           migration writes, and `advanced-cache.php` being absent with
           WP_CACHE true is a case WordPress already handles by loading
           nothing. */
        return ['removed' => $removed];
    }

    /**
     * The expected list as a lookup, for the sweep.
     *
     * @return array<string,bool>
     */
    private static function expectedIndex(): array {
        $path = self::expectedPath();
        if (!is_file($path)) {
            return [];
        }
        $handle = @fopen($path, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streams a multi-GB clone transfer to disk in chunks; WP_Filesystem has no streaming API
        if (!$handle) {
            return [];
        }
        $out = [];
        while (($line = fgets($handle)) !== false) {
            $tab = strpos($line, "\t");
            if ($tab === false) {
                continue;
            }
            $out[substr($line, 0, $tab)] = true;
        }
        fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streams a multi-GB clone transfer to disk in chunks; WP_Filesystem has no streaming API
        return $out;
    }

    /** Every file under one wp-content entry on THIS disk. */
    private static function walkLocal(string $base, string $relative) {
        $dir    = $base . '/' . $relative;
        $handle = @opendir($dir);
        if (!$handle) {
            return;
        }
        $entries = [];
        while (($entry = readdir($handle)) !== false) {
            if ($entry !== '.' && $entry !== '..') {
                $entries[] = $entry;
            }
        }
        closedir($handle);

        foreach ($entries as $entry) {
            $childRelative = $relative . '/' . $entry;
            $childPath     = $base . '/' . $childRelative;

            if (is_link($childPath)) {
                continue;
            }
            if (!Discovery::pathIsReceived($childRelative)) {
                continue;
            }
            if (is_dir($childPath)) {
                foreach (self::walkLocal($base, $childRelative) as $nested) {
                    yield $nested;
                }
                continue;
            }
            yield $childRelative;
        }
    }

    /**
     * A relative path that is safe to write under wp-content.
     *
     * String-level only, and deliberately so: this runs on names coming OUT of
     * an archive, where the file does not exist yet and `realpath` has nothing
     * to resolve. Traversal, absolute paths, drive letters and null bytes are
     * all refused, and the denylist is applied again so an archive cannot write
     * into this migration's own scratch directory.
     */
    public static function safeRelative(string $name): string {
        $name = trim(str_replace('\\', '/', $name));

        if ($name === '' || strpos($name, "\0") !== false) {
            return '';
        }
        /* An ABSOLUTE path is refused rather than made relative. Stripping the
           leading slash turns `/etc/passwd` into `etc/passwd`, which lands
           inside wp-content and is therefore not an escape — but it is still a
           file being written somewhere nobody asked for, from a name that could
           only have been chosen to try. Archives built by this migration never
           contain one, so refusing costs nothing real. */
        if ($name[0] === '/') {
            return '';
        }
        if (preg_match('#(^|/)\.\.(/|$)#', $name)) {
            return '';
        }
        if (preg_match('#^[A-Za-z]:#', $name)) {
            return '';
        }
        /* And never outside what this install writes: in the WordPress.org
           edition an archive cannot land plugins, themes, mu-plugins or a
           drop-in, whatever the source put in it. See Discovery::carriedRoots. */
        if (!Discovery::pathIsReceived($name)) {
            return '';
        }
        return $name;
    }

    /** Throw away incoming archives and part files left by a dead run. */
    public static function cleanWorkspace(): void {
        $dir    = self::workDir();
        $handle = @opendir($dir);
        if (!$handle) {
            return;
        }
        while (($entry = readdir($handle)) !== false) {
            if (strpos($entry, 'incoming-') === 0 || strpos($entry, 'batch-') === 0) {
                wp_delete_file($dir . '/' . $entry);
            }
        }
        closedir($handle);
    }
}
