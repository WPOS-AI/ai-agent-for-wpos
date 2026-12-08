<?php
/**
 * The media library — the files, not just the rows.
 *
 * The old transfer said this out loud and did it anyway: "inline media files
 * keep pointing at the source, which still serves them". That is a reasonable
 * trade for a copy and a disaster for a migration, which is the case people
 * actually use. The source is being switched off — that is WHY the site is
 * moving — and the day it goes, every image on the destination goes with it.
 * Until then the new site is quietly serving its pictures off somebody else's
 * hosting, from an address the customer no longer wants to be seen at.
 *
 * So the files cross. Three parts, and all three are needed for an image to
 * actually appear:
 *
 *   the row       an `attachment` post, carried like any other post, with
 *                 `_wp_attached_file` (the path) and `_wp_attachment_metadata`
 *                 (the sizes) in its meta.
 *   the files     the original, every generated size, the -scaled variant and
 *                 the retained original. Fetched in batches through the backend
 *                 relay, unpacked at the SAME relative path under uploads —
 *                 the path is the address, and a file that lands anywhere else
 *                 is invisible to WordPress.
 *   the id        `_thumbnail_id` and every gallery, slider and builder widget
 *                 refer to attachments by id, and every id is re-keyed on
 *                 arrival. Handled by the import's map, not here.
 *
 * WHAT MAKES THIS SAFE TO RUN LONG: the files are the only part of a transfer
 * that can be finished later without anything being wrong in the meantime. The
 * rows are all in place when the import returns, so the site is complete and
 * navigable; what is still arriving is pixels. Anything past the request's
 * budget is handed to WP-Cron and continues in the background, which is what
 * keeps a 4 GB media library from turning into a 502 halfway through a delete.
 *
 * @package WPOS
 */

namespace WPOS\Chat\Transfer;

use WPOS\Chat\Security;

if (!defined('ABSPATH')) {
    exit;
}

class Media {

    /** The cron hook that carries on after the request has returned. */
    const CRON_HOOK = 'wpos_transfer_media_tick';

    /** Where the unfinished work lives between ticks. */
    const QUEUE_OPTION = 'wpos_transfer_media_queue';

    /** Files this site refused to store (PG-046: an SVG the sanitiser would not
     *  pass), keyed by relative path: `[reason, bytes, at]`. Remembered so a
     *  re-run or a cron tick does not fetch the same refused bytes forever, and
     *  so the transfer status can say which files were left out and why. A
     *  source file whose size changes is fetched again (it is different bytes). */
    const REFUSED_OPTION = 'wpos_transfer_media_refused';

    /** How many refused files the status and the run's errors name. */
    const REFUSED_SHOWN = 20;

    /** Ceilings on what one transfer will carry. Past these it is a backup
     *  restore, and a JSON manifest of half a million files helps nobody. */
    const MAX_FILES = 20000;
    const MAX_TOTAL_BYTES = 21474836480; // 20 GB

    /** One relayed batch: enough files that the round trips do not dominate,
     *  small enough that a failure costs seconds and a retry is cheap. */
    const BATCH_MAX_FILES = 150;
    const BATCH_MAX_BYTES = 41943040; // 40 MB

    /** A single file bigger than this is left behind and named. It is a video,
     *  and pulling it through three hops of HTTP is not the way to move it. */
    const MAX_FILE_BYTES = 268435456; // 256 MB

    /** How long the import may spend on files before handing the rest to cron.
     *
     *  Ninety seconds once, because the user was watching a spinner and the
     *  request they were watching had a proxy timeout over it. The import runs
     *  in a worker now (see Transfer\Job) and the screen reads a progress bar
     *  rather than holding a socket open, so this can be long enough for an
     *  ordinary library to arrive with the rest of the site instead of trickling
     *  in behind it — a migrated site whose images appear over the following ten
     *  minutes is one the user inspects, disbelieves, and migrates again.
     *
     *  Cron still takes the tail, which is what makes a big library safe rather
     *  than this number. */
    const FOREGROUND_BUDGET_SECONDS = 600;

    /** How long one cron tick may run. Under the PHP default of 30s only in
     *  the sense that we lift that limit; kept modest so a tick that dies takes
     *  one batch with it and the next one carries on. */
    const TICK_BUDGET_SECONDS = 120;

    /* ---------------------------------------------------------------- source */

    /**
     * Every file the media library is made of, with its size.
     *
     * Walked from the attachment rows rather than from the directory: uploads
     * also holds caches, builder CSS, backups and whatever else a plugin left
     * there, and a migration that carried the lot would move gigabytes of
     * regenerable junk before it moved a single photograph. What the site
     * REFERS to is what crosses.
     *
     * @return array{files:array<int,array{path:string,bytes:int}>, total_files:int, total_bytes:int, truncated:bool}
     */
    public static function manifest(): array {
        global $wpdb;

        $uploads = wp_upload_dir();
        $basedir = trailingslashit((string) ($uploads['basedir'] ?? ''));

        $rows = $wpdb->get_results(
            "SELECT post_id, meta_key, meta_value
               FROM {$wpdb->postmeta}
              WHERE meta_key IN ('_wp_attached_file', '_wp_attachment_metadata')",
            ARRAY_A
        );

        $files     = [];
        $seen      = [];
        $bytes     = 0;
        $truncated = false;

        $add = static function (string $relative) use (&$files, &$seen, &$bytes, &$truncated, $basedir) {
            $relative = Archive::safeRelative($relative);
            if ($relative === '' || isset($seen[$relative])) {
                return;
            }
            $absolute = $basedir . $relative;
            if (!is_file($absolute)) {
                return;
            }
            if (count($files) >= self::MAX_FILES || $bytes >= self::MAX_TOTAL_BYTES) {
                $truncated = true;
                return;
            }
            $size = (int) @filesize($absolute);
            if ($size > self::MAX_FILE_BYTES) {
                $truncated = true;
                return;
            }
            $seen[$relative] = true;
            $bytes += $size;
            $files[] = ['path' => $relative, 'bytes' => $size];
        };

        foreach ((array) $rows as $row) {
            if ($row['meta_key'] === '_wp_attached_file') {
                $add((string) $row['meta_value']);
                continue;
            }

            $meta = maybe_unserialize($row['meta_value']);
            if (!is_array($meta)) {
                continue;
            }
            /* The generated sizes live beside the original, named relative to
               its DIRECTORY rather than to uploads — `hero-300x200.jpg` next to
               `2024/03/hero.jpg`. Carrying only the originals is why a migrated
               site used to show full-resolution images in thumbnail slots, or
               nothing at all where a theme asked for a size that was never
               regenerated. */
            $dir = isset($meta['file']) ? trailingslashit(dirname((string) $meta['file'])) : '';
            if ($dir === './') {
                $dir = '';
            }
            foreach ((array) ($meta['sizes'] ?? []) as $size) {
                if (!empty($size['file'])) {
                    $add($dir . (string) $size['file']);
                }
            }
            if (!empty($meta['original_image'])) {
                $add($dir . (string) $meta['original_image']);
            }
        }

        return [
            'files'       => $files,
            'total_files' => count($files),
            'total_bytes' => $bytes,
            'truncated'   => $truncated,
        ];
    }

    /**
     * Zip a requested set of uploads files. Called on the SOURCE.
     *
     * Every path is checked against the uploads base after resolution, not
     * before: `2024/03/../../../wp-config.php` is a valid-looking relative path
     * right up until it is concatenated, and this route is reachable by anyone
     * holding the migration key.
     *
     * @param array<int,string> $paths relative to uploads.
     * @return string|\WP_Error absolute path to the archive.
     */
    public static function buildBatchZip(array $paths) {
        $uploads = wp_upload_dir();
        $basedir = (string) ($uploads['basedir'] ?? '');
        if ($basedir === '' || !is_dir($basedir)) {
            return new \WP_Error(
                'wpos_transfer_no_uploads',
                __('This site has no readable uploads directory.', 'ai-agent-for-wpos'),
                ['status' => 500]
            );
        }

        $real  = realpath($basedir);
        $clean = [];
        foreach (array_slice($paths, 0, self::BATCH_MAX_FILES) as $path) {
            $relative = Archive::safeRelative((string) $path);
            if ($relative === '') {
                continue;
            }
            $resolved = realpath(trailingslashit($basedir) . $relative);
            if ($resolved === false || $real === false || strpos($resolved, $real) !== 0) {
                continue;
            }
            $clean[] = $relative;
        }

        if (!$clean) {
            return new \WP_Error(
                'wpos_transfer_no_files',
                __('None of the requested files are on this site any more.', 'ai-agent-for-wpos'),
                ['status' => 404]
            );
        }

        return Archive::files('media', $basedir, $clean);
    }

    /* ----------------------------------------------------------- destination */

    /**
     * Bring the files across, as many as fit in the budget; queue the rest.
     *
     * Files already here at the right size are skipped without a request, which
     * is what makes re-running a transfer cheap: the second run carries only
     * what the first one missed.
     *
     * @return array{files:int, queued:int, failed:int, errors:array<int,string>}
     */
    public static function pull(array $payload, string $relayUrl, string $migrationKey, array &$result): array {
        $summary = ['files' => 0, 'queued' => 0, 'failed' => 0, 'errors' => [], 'refused' => [], 'notices' => []];

        $media = $payload['media'] ?? null;
        if (!is_array($media) || empty($media['files'])) {
            return $summary;
        }

        if (!Archive::available()) {
            $result['errors'][] = __('Media files were not copied: this site’s PHP has no ZipArchive extension, so it cannot unpack them. The images still load from the old site until it goes offline.', 'ai-agent-for-wpos');
            return $summary;
        }

        $refusedBefore = [];
        $pending  = self::outstanding((array) $media['files'], $refusedBefore);
        $deadline = microtime(true) + self::FOREGROUND_BUDGET_SECONDS;
        $done     = self::drain($pending, $relayUrl, $migrationKey, $deadline, $summary);
        $files    = (int) $done['files'];
        $failed   = $done['failed'];

        /* FAILED BATCHES ARE RETRIED HERE, NOT LEFT FOR A RE-RUN.
           They used to be named in `failed` and abandoned — not queued for
           cron either — so the only way to get them was to run the whole
           migration again, which nobody knew to do because the run said
           "done". Most failures are one batch meeting one slow moment on the
           relay: a retry after a pause, in smaller batches (a batch that timed
           out at 40 MB often goes through at 10), recovers them. */
        $attempt = 0;
        foreach (\WPOS\Chat\TransferApi::retryDelays() as $delay) {
            if (!$failed || !empty($done['aborted']) || microtime(true) + $delay >= $deadline) {
                break;
            }
            $attempt++;
            sleep($delay);
            $retry  = self::drain($failed, $relayUrl, $migrationKey, $deadline, $summary, max(10, intdiv(self::BATCH_MAX_FILES, 2 ** $attempt)));
            $files += (int) $retry['files'];
            $failed = array_merge($retry['failed'], $retry['pending']);
            if (!empty($retry['aborted'])) {
                $done['aborted'] = true;
            }
        }

        /* A drain that gave up because the source stopped answering left its
           remainder in `pending` — not files that ran out of time, files the
           source would not send. Counted as missing, not as "still arriving". */
        if (!empty($done['aborted'])) {
            $failed          = array_merge($failed, $done['pending']);
            $done['pending'] = [];
        }

        $summary['files']  = $files;
        $summary['failed'] = count($failed);

        /* REFUSED FILES ARE NAMED, NOT LEFT OUTSTANDING (PG-046). An SVG the
           sanitiser will not pass is never written, and used to be silently
           re-fetched on every run and every cron tick. It is remembered now
           (see remember()) and named here — this run's refusals and the ones
           earlier runs already made — so "not copied: why" reaches the user.
           Not an `incomplete` gap: a re-run cannot bring it, and the site is
           whole without it. */
        $refused = array_merge($refusedBefore, (array) $summary['refused']);
        if ($refused) {
            $names = [];
            foreach (array_slice($refused, 0, 5, true) as $path => $reason) {
                $names[] = sprintf('%s (%s)', $path, $reason);
            }
            $result['errors'][] = sprintf(
                /* translators: 1: number of files, 2: some of their paths with the reason. */
                _n(
                    '%1$d media file was not copied because it is not safe to store: %2$s. It is still on the old site; check it there before re-uploading it.',
                    '%1$d media files were not copied because they are not safe to store: %2$s. They are still on the old site; check them there before re-uploading them.',
                    count($refused),
                    'ai-agent-for-wpos'
                ),
                count($refused),
                implode(', ', $names) . (count($refused) > 5 ? sprintf(' (+%d)', count($refused) - 5) : '')
            );
            $result['media_refused'] = self::refusedList($refused);
        }

        /* Anything else the unpack had to say about files it could not place
           (a path it would not write to, a directory it could not create).
           Those are retried by a re-run, so they are reported, not remembered. */
        foreach (array_slice(array_values(array_unique((array) $summary['notices'])), 0, 5) as $notice) {
            $result['errors'][] = (string) $notice;
        }

        if ($failed) {
            /* Named, and marked as a gap in the run rather than a footnote.
               Still handed to cron below — the source may come back — but the
               run is reported as incomplete until they are here. */
            $paths = array_map(static function ($f) { return (string) ($f['path'] ?? ''); }, $failed);
            $result['errors'][] = sprintf(
                /* translators: 1: number of files, 2: some of their paths. */
                _n(
                    '%1$d media file could not be copied from the source, even after retrying: %2$s. It will be tried again in the background; until then it is still on the old site.',
                    '%1$d media files could not be copied from the source, even after retrying: %2$s. They will be tried again in the background; until then they are still on the old site.',
                    count($paths),
                    'ai-agent-for-wpos'
                ),
                count($paths),
                implode(', ', array_slice($paths, 0, 5)) . (count($paths) > 5 ? sprintf(' (+%d)', count($paths) - 5) : '')
            );
            /* And WHY, which the batch errors held and nothing ever showed. */
            if (!empty($summary['errors'])) {
                $result['errors'][] = (string) end($summary['errors']);
            }
            $result['incomplete'][] = [
                'what'    => 'media',
                'missing' => count($paths),
                'names'   => array_slice($paths, 0, 20),
            ];
        }

        $later = array_merge($done['pending'], $failed);
        if ($later) {
            self::queue($later, $relayUrl, $migrationKey);
            $summary['queued'] = count($done['pending']);
        }

        if ($done['pending']) {
            /* Named, not silent. "Still arriving" is a fact the user can act on
               — wait, or re-run — while a media count quietly lower than the
               source's reads as files that were lost. */
            $result['errors'][] = sprintf(
                /* translators: %d: number of files still to come. */
                _n(
                    '%d media file is still being copied in the background. The site is complete and usable now; the image will appear on its own within a few minutes.',
                    '%d media files are still being copied in the background. The site is complete and usable now; the images appear on their own over the next few minutes.',
                    count($done['pending']),
                    'ai-agent-for-wpos'
                ),
                count($done['pending'])
            );
        }

        if (!empty($media['truncated'])) {
            $result['errors'][] = __('The source’s media library is larger than one transfer can carry, so the largest files were left behind. They are still on the old site.', 'ai-agent-for-wpos');
            $result['incomplete'][] = ['what' => 'media_too_large', 'missing' => 0, 'names' => []];
        }

        return $summary;
    }

    /**
     * The files that are not already here, at the right size — and not already
     * refused at this size (those go to $refused, path => reason).
     *
     * @param array<int,array>     $files
     * @param array<string,string> $refused out: files skipped because they were refused before.
     * @return array<int,array{path:string,bytes:int}>
     */
    private static function outstanding(array $files, array &$refused = []): array {
        $uploads = wp_upload_dir();
        $basedir = trailingslashit((string) ($uploads['basedir'] ?? ''));
        $known   = self::refusedMap();

        $pending = [];
        foreach ($files as $file) {
            $path  = Archive::safeRelative((string) ($file['path'] ?? ''));
            $bytes = (int) ($file['bytes'] ?? 0);
            if ($path === '') {
                continue;
            }
            $local = $basedir . $path;
            if (is_file($local) && ($bytes === 0 || (int) @filesize($local) === $bytes)) {
                continue;
            }
            if (isset($known[$path]) && (int) ($known[$path]['bytes'] ?? -1) === $bytes) {
                $refused[$path] = (string) ($known[$path]['reason'] ?? '');
                continue;
            }
            $pending[] = ['path' => $path, 'bytes' => $bytes];
        }
        return $pending;
    }

    /**
     * Fetch batches until the deadline or the list runs out.
     *
     * @param int $batchFiles files per batch; smaller on a retry.
     * @return array{files:int, failed:array<int,array>, pending:array<int,array>, aborted:bool}
     */
    private static function drain(array $pending, string $relayUrl, string $migrationKey, float $deadline, array &$summary, int $batchFiles = self::BATCH_MAX_FILES): array {
        $uploads     = wp_upload_dir();
        $basedir     = (string) ($uploads['basedir'] ?? '');
        $files       = 0;
        $failed      = [];
        $consecutive = 0;

        while ($pending && microtime(true) < $deadline) {
            $batch = [];
            $bytes = 0;
            while ($pending && count($batch) < $batchFiles && $bytes < self::BATCH_MAX_BYTES) {
                $next   = array_shift($pending);
                $batch[] = $next;
                $bytes  += (int) $next['bytes'];
            }

            $outcome = self::fetchBatch($relayUrl, $migrationKey, wp_list_pluck($batch, 'path'), $basedir);
            if (is_string($outcome)) {
                /* A whole batch failed. Not retried inside THIS pass — a source
                   refusing one request refuses the next twenty the same way,
                   and burning the budget on it is what leaves the working files
                   behind — but handed back in `failed`, whole, so the caller
                   can retry them once the rest is in (see pull). */
                foreach ($batch as $file) {
                    $failed[] = $file;
                }
                $summary['errors'][] = $outcome;
                $consecutive++;
                if ($consecutive >= 3) {
                    /* Three failures IN A ROW is the source being gone, not a
                       flaky file. It used to count every error of the pass,
                       so three scattered failures across a 4 GB library ended
                       it as surely as a dead source. */
                    return ['files' => $files, 'failed' => $failed, 'pending' => $pending, 'aborted' => true];
                }
                continue;
            }
            $consecutive = 0;
            $files += (int) $outcome['files'];
            self::remember($batch, (array) $outcome['refused']);
            foreach ((array) $outcome['refused'] as $path => $reason) {
                $summary['refused'][$path] = (string) $reason;
            }
            foreach ((array) $outcome['notices'] as $notice) {
                $summary['notices'][] = (string) $notice;
            }
            /* The onboarding screen's bar, which is watching the longest part
               of the run. Per batch rather than per file: a batch is one request
               and one unpack, so it is the smallest unit whose completion this
               loop actually knows about. */
            \WPOS\Chat\TransferApi::progressTick(count($batch));
        }

        return ['files' => $files, 'failed' => $failed, 'pending' => $pending, 'aborted' => false];
    }

    /**
     * One batch: request, stream to disk, unpack into uploads.
     *
     * @return array{files:int, refused:array<string,string>, notices:array<int,string>}|string
     *         what was written, what was refused for good (path => reason) and
     *         what else the unpack reported; or the reason the batch failed.
     */
    private static function fetchBatch(string $relayUrl, string $migrationKey, array $paths, string $basedir) {
        $tmp = wp_tempnam('wpos-media');
        if (!$tmp) {
            return __('this site has no writable temp directory, so media could not be copied', 'ai-agent-for-wpos');
        }

        $response = wp_remote_post($relayUrl, [
            'timeout'  => 120,
            'headers'  => ['Content-Type' => 'application/json', 'Accept' => 'application/zip'],
            'body'     => wp_json_encode([
                'migrationKey' => $migrationKey,
                'kind'         => 'media',
                'files'        => array_values($paths),
            ]),
            'stream'   => true,
            'filename' => $tmp,
        ]);

        if (is_wp_error($response)) {
            wp_delete_file($tmp);
            return sprintf(
                /* translators: %s: the transport error. */
                __('Media files could not be fetched: %s.', 'ai-agent-for-wpos'),
                $response->get_error_message()
            );
        }

        $code = wp_remote_retrieve_response_code($response);
        if ($code !== 200) {
            $why = '';
            if (@filesize($tmp) < 4096) {
                $decoded = json_decode((string) @file_get_contents($tmp), true);
                $why = is_array($decoded) ? (string) ($decoded['message'] ?? '') : '';
            }
            wp_delete_file($tmp);
            return sprintf(
                /* translators: %s: the reason from the source, or an HTTP status. */
                __('Media files could not be fetched: %s.', 'ai-agent-for-wpos'),
                $why !== '' ? $why : sprintf('HTTP %d', $code)
            );
        }

        $unpacked = Archive::unpackInto($tmp, $basedir);
        wp_delete_file($tmp);

        return self::batchOutcome($unpacked);
    }

    /**
     * Split an unpack result into what the transfer tracks: files written,
     * files refused for good, and the other errors (which are not about a
     * refused file — those are already carried by `refused`).
     *
     * @param array{files?:int, errors?:array<int,string>, refused?:array<string,string>} $unpacked
     * @return array{files:int, refused:array<string,string>, notices:array<int,string>}
     */
    public static function batchOutcome(array $unpacked): array {
        $refused = array_map('strval', (array) ($unpacked['refused'] ?? []));
        $notices = [];
        foreach ((array) ($unpacked['errors'] ?? []) as $error) {
            $error = (string) $error;
            $aboutRefused = false;
            foreach (array_keys($refused) as $path) {
                if (strpos($error, (string) $path) !== false) {
                    $aboutRefused = true;
                    break;
                }
            }
            if (!$aboutRefused) {
                $notices[] = $error;
            }
        }
        return ['files' => (int) ($unpacked['files'] ?? 0), 'refused' => $refused, 'notices' => $notices];
    }

    /**
     * Record a batch's refusals, and forget earlier ones for files in the batch
     * that have now been written (the source changed them).
     *
     * @param array<int,array{path:string,bytes:int}> $batch
     * @param array<string,string>                    $refused path => reason
     */
    private static function remember(array $batch, array $refused): void {
        $map = self::refusedMap();
        $before = $map;
        foreach ($batch as $file) {
            $path = (string) ($file['path'] ?? '');
            if (isset($refused[$path])) {
                $map[$path] = ['reason' => (string) $refused[$path], 'bytes' => (int) ($file['bytes'] ?? 0), 'at' => time()];
            } else {
                unset($map[$path]);
            }
        }
        if ($map === $before) {
            return;
        }
        if ($map) {
            update_option(self::REFUSED_OPTION, $map, false);
        } else {
            delete_option(self::REFUSED_OPTION);
        }
    }

    /** @return array<string,array{reason:string,bytes:int,at:int}> */
    private static function refusedMap(): array {
        $map = get_option(self::REFUSED_OPTION);
        return is_array($map) ? $map : [];
    }

    /**
     * @param array<string,string> $refused path => reason
     * @return array<int,array{path:string,reason:string}> the first few, for a screen.
     */
    private static function refusedList(array $refused): array {
        $list = [];
        foreach (array_slice($refused, 0, self::REFUSED_SHOWN, true) as $path => $reason) {
            $list[] = ['path' => (string) $path, 'reason' => (string) $reason];
        }
        return $list;
    }

    /* ----------------------------------------------------------------- queue */

    /** Park the rest of the work and wake cron up for it. */
    private static function queue(array $pending, string $relayUrl, string $migrationKey): void {
        update_option(self::QUEUE_OPTION, [
            'pending'  => array_values($pending),
            'relay'    => $relayUrl,
            /* Encrypted at rest, like every other credential this plugin
               stores. The queue outlives the request by design, and a migration
               key in plaintext in the options table is a standing read of the
               source site for anyone who can see the database. */
            'key'      => Security::encrypt($migrationKey),
            'total'    => count($pending),
            'done'     => 0,
            'failed'   => 0,
            'started'  => time(),
        ], false);

        self::schedule();
    }

    /** Ask cron to run a tick, unless one is already booked. */
    public static function schedule(): void {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_single_event(time() + 20, self::CRON_HOOK);
        }
    }

    /**
     * One background tick: carry on where the request left off.
     *
     * Reschedules itself while there is work, so a library of any size finishes
     * eventually without any single execution being long enough to be killed.
     */
    public static function runQueue(): void {
        $queue = get_option(self::QUEUE_OPTION);
        if (!is_array($queue) || empty($queue['pending'])) {
            delete_option(self::QUEUE_OPTION);
            return;
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        @ignore_user_abort(true);

        $key = Security::decryptSecret((string) ($queue['key'] ?? ''));
        $relay = (string) ($queue['relay'] ?? '');
        if ($key === '' || $relay === '') {
            delete_option(self::QUEUE_OPTION);
            return;
        }

        $summary  = ['errors' => [], 'refused' => [], 'notices' => []];
        $deadline = microtime(true) + self::TICK_BUDGET_SECONDS;
        $done     = self::drain((array) $queue['pending'], $relay, $key, $deadline, $summary);

        /* Failed batches go back on the END of the queue rather than being
           dropped: in the background there is time to try them again, and
           the stall counter below is what ends a file that can never come. */
        $queue['pending'] = array_merge($done['pending'], $done['failed']);
        $queue['done']    = (int) ($queue['done'] ?? 0) + (int) $done['files'];
        $queue['failed']  = count($done['failed']);

        if (!$queue['pending']) {
            Security::logEvent('site_media_transfer_finished', [
                'files'   => (int) $queue['done'],
                'failed'  => (int) $queue['failed'],
                'refused' => count(self::refusedMap()),
            ]);
            delete_option(self::QUEUE_OPTION);
            return;
        }

        /* No progress and errors reported means the source is gone, not slow.
           Retrying forever would keep a dead migration alive in cron for weeks;
           the files are named in the log and a re-run of the transfer is the
           way back. */
        if ($done['files'] === 0 && $summary['errors']) {
            $queue['stalls'] = (int) ($queue['stalls'] ?? 0) + 1;
            if ($queue['stalls'] >= 5) {
                Security::logEvent('site_media_transfer_abandoned', [
                    'remaining' => count($queue['pending']),
                    'reason'    => (string) ($summary['errors'][0] ?? ''),
                ]);
                delete_option(self::QUEUE_OPTION);
                return;
            }
        } else {
            $queue['stalls'] = 0;
        }

        update_option(self::QUEUE_OPTION, $queue, false);
        wp_schedule_single_event(time() + 60, self::CRON_HOOK);
    }

    /**
     * What is still coming, for the screen that asked.
     *
     * `refused` / `refused_files` are the files this site would not store
     * (PG-046), named with the reason, whether a run or a cron tick met them.
     *
     * @return array{running:bool, total:int, done:int, remaining:int, failed:int, refused:int, refused_files:array<int,array{path:string,reason:string}>}
     */
    public static function status(): array {
        $refusedMap = self::refusedMap();
        $refused    = [];
        foreach ($refusedMap as $path => $entry) {
            $refused[(string) $path] = (string) ($entry['reason'] ?? '');
        }
        $named = ['refused' => count($refused), 'refused_files' => self::refusedList($refused)];

        $queue = get_option(self::QUEUE_OPTION);
        if (!is_array($queue)) {
            return ['running' => false, 'total' => 0, 'done' => 0, 'remaining' => 0, 'failed' => 0] + $named;
        }
        return [
            'running'   => !empty($queue['pending']),
            'total'     => (int) ($queue['total'] ?? 0),
            'done'      => (int) ($queue['done'] ?? 0),
            'remaining' => count((array) ($queue['pending'] ?? [])),
            'failed'    => (int) ($queue['failed'] ?? 0),
        ] + $named;
    }

    /**
     * Remove the destination's own attachment ROWS, leaving the FILES on disk.
     *
     * Deliberately not wp_delete_attachment(), and this is the one place in the
     * transfer that goes round the API on purpose. That function always takes
     * the file off disk with the row — correct for a delete, ruinous here:
     *
     *   - the arriving library unpacks into the SAME uploads directory, and a
     *     file already sitting at the right path is one the transfer does not
     *     have to fetch. A media library that survived the first run is what
     *     makes the second run cheap.
     *   - a run that is repeating after an interruption would delete the very
     *     files its own previous attempt had just spent ten minutes copying.
     *
     * Orphaned files cost disk and nothing else; a re-fetched 4 GB library
     * costs the migration. The rows go, the bytes stay.
     */
    public static function clearAttachments(array $keep = []): int {
        global $wpdb;

        $ids = get_posts([
            'post_type'        => 'attachment',
            'post_status'      => 'any',
            'numberposts'      => -1,
            'fields'           => 'ids',
            'suppress_filters' => false,
        ]);
        /* Rows an interrupted earlier attempt at this migration already
           landed — see TransferApi::importPayload on resuming. */
        if ($ids && $keep) {
            $ids = array_values(array_diff(array_map('intval', $ids), array_map('intval', $keep)));
        }
        if (!$ids) {
            return 0;
        }

        $removed = 0;
        foreach (array_chunk(array_map('intval', $ids), 200) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '%d'));
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$in})", ...$chunk));
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->term_relationships} WHERE object_id IN ({$in})", ...$chunk));
            $removed += (int) $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->posts} WHERE ID IN ({$in})", ...$chunk));
            foreach ($chunk as $id) {
                clean_post_cache($id);
            }
        }

        return $removed;
    }
}
