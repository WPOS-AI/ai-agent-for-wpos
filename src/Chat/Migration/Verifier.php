<?php
/**
 * Proving the clone before calling it done.
 *
 * The migration this replaces reported success whenever it reached the end of
 * its own code. Nothing compared the two sites. A run that lost a table to a
 * failed CREATE, dropped four thousand files to a network stall, or finished
 * with the destination pointing at a theme whose directory never arrived, said
 * "Migration complete" in green — and the user found out days later, from a
 * customer.
 *
 * So "done" is now a CONCLUSION rather than a position in the code. Every check
 * below compares something on this install against what the source said it had,
 * and a check has a severity:
 *
 *   critical   the site is not a copy of the source, or does not work. The job
 *              ends `failed`, with the check named. Anything else would be
 *              telling somebody their migration succeeded while it did not.
 *   warning    something did not arrive and the site still functions. Reported
 *              on the summary, does not fail the run — an oversized file left
 *              behind should not condemn a migration of forty thousand others.
 *
 * ROW COUNTS ARE COMPARED AGAINST A REAL `COUNT(*)` TAKEN ON EACH SIDE, never
 * against `information_schema.TABLE_ROWS`. That column is an estimate on
 * InnoDB and is routinely out by tens of percent — a verification built on it
 * would fail correct migrations and pass broken ones, which is worse than not
 * verifying at all.
 *
 * @package WPOS
 */

namespace WPOS\Chat\Migration;

if (!defined('ABSPATH')) {
    exit;
}

class Verifier {

    /**
     * Run every check.
     *
     * @param array $expected {
     *   @type array  $tables      source table name => ['rows' => int, 'local' => string]
     *   @type int    $files       manifest file count
     *   @type int    $bytes       manifest total bytes
     *   @type string $sourceUrl   where the source lived
     *   @type string $prefix      the source's base prefix
     * }
     * @return array{ok:bool, checks:array<int,array>, failures:int, warnings:int}
     */
    public static function run(array $expected): array {
        $checks = [];

        $expected = self::withJobContext($expected);

        foreach (self::database($expected) as $check) {
            $checks[] = $check;
        }
        foreach (self::files($expected) as $check) {
            $checks[] = $check;
        }
        foreach (self::wordpress($expected) as $check) {
            $checks[] = $check;
        }
        foreach (self::addresses($expected) as $check) {
            $checks[] = $check;
        }
        foreach (self::siteChrome() as $check) {
            $checks[] = $check;
        }

        $failures = 0;
        $warnings = 0;
        foreach ($checks as $check) {
            if ($check['ok']) {
                continue;
            }
            if ($check['severity'] === 'critical') {
                $failures++;
            } else {
                $warnings++;
            }
        }

        return ['ok' => $failures === 0, 'checks' => $checks, 'failures' => $failures, 'warnings' => $warnings];
    }

    /**
     * Fill in what the caller did not pass from the job and the capture.
     *
     * Everything here is optional on `$expected` so a caller that knows it can
     * say it; a caller that does not (a job queued by an older build) still
     * gets the checks, from the job record on disk.
     *
     *   vanished_files  paths the source listed and then no longer had when the
     *                   file stage asked for them — a live site deleting its
     *                   own files mid-run. Not lost by this migration.
     *   destHome / destSiteUrl   this install's own address, as captured
     *                   before anything was replaced.
     *   sourceSiteUrl   the source's `siteurl`, when it reported one.
     *   tables[*].copied  rows the copy actually read, when the job counted.
     */
    private static function withJobContext(array $expected): array {
        $job = CloneJob::read();

        if (!array_key_exists('vanished_files', $expected)) {
            $vanished = $job['vanished_files'] ?? ($job['progress']['vanished_files'] ?? []);
            $expected['vanished_files'] = is_array($vanished) ? array_values($vanished) : [];
        }

        if (!isset($expected['destHome'])) {
            $capture = Finalise::readCapture();
            $expected['destHome']    = rtrim((string) ($capture['home'] ?? ($job['dest_url'] ?? '')), '/');
            $expected['destSiteUrl'] = rtrim((string) ($capture['siteurl'] ?? ''), '/');
        }

        if (!isset($expected['sourceSiteUrl'])) {
            $expected['sourceSiteUrl'] = rtrim((string) ($job['source']['siteurl'] ?? ''), '/');
        }

        if ($job !== null && !empty($expected['tables'])) {
            foreach ((array) ($job['source']['tables'] ?? []) as $entry) {
                $name = (string) ($entry['name'] ?? '');
                if ($name === '' || !isset($expected['tables'][$name]) || isset($expected['tables'][$name]['copied'])) {
                    continue;
                }
                foreach (['copied', 'rows_copied'] as $field) {
                    if (isset($entry[$field]) && is_numeric($entry[$field])) {
                        $expected['tables'][$name]['copied'] = (int) $entry[$field];
                        break;
                    }
                }
            }
        }

        return $expected;
    }

    /* ------------------------------------------------------------ database */

    private static function database(array $expected): array {
        $tables = (array) ($expected['tables'] ?? []);
        $checks = [];

        if (!$tables) {
            return [self::check('database.tables', false, 'critical', 'no tables were recorded as migrated', 0, 0)];
        }

        $present = DbWriter::existingTables();

        /* The finalise stage's own bookkeeping — see the note at the row-count
           comparison below. Absent on a job queued by a build that predates it,
           where zero restores the previous behaviour exactly. */
        $optionsTable = (string) ($expected['options_table'] ?? '');
        $optionsDelta = (int) ($expected['options_delta'] ?? 0);

        $prefix = (string) ($expected['prefix'] ?? '');

        $missing    = [];
        $schemaOff  = [];
        $mismatched = [];
        $pruned     = [];
        $totalExpected = 0;
        $totalPresent  = 0;

        foreach ($tables as $source => $entry) {
            $local = (string) ($entry['local'] ?? $source);
            /* WHAT THE COPY READ, when the job counted it, rather than the
               COUNT(*) taken before the copy began. The source is live: between
               that count and the last chunk it can expire sessions, prune its
               logs, delete a transient — and a table that was copied perfectly
               then reads as one that lost rows. */
            $rows  = isset($entry['copied']) ? (int) $entry['copied'] : (int) ($entry['rows'] ?? 0);

            /* Applied to the running total as well as to the per-table test,
               so the summary line ("N rows match the source") counts the same
               thing the pass/fail did. */
            $allow = ($optionsTable !== '' && $local === $optionsTable) ? $optionsDelta : 0;
            $want  = max(0, $rows + $allow);
            $totalExpected += $want;

            if (!isset($present[$local])) {
                $missing[] = $local;
                continue;
            }

            $have = DbWriter::countRows($local);
            $totalPresent += max(0, $have);

            /* WHAT THIS MIGRATION DELETED ON PURPOSE, AFTER COPYING IT.
               Finalise::restoreOwnOptions drops every `wpcursor%` option the
               source owned and puts this install's own credentials back, so the
               options table ends a few rows shorter than the table it was
               copied from — on a busy source, eight or ten of them. Counted
               without this allowance that is indistinguishable from a clone
               that lost rows: `wp_options (221 of 229 rows)`, severity
               critical, and a migration that had in fact copied everything
               reported as "did not finish… run it again" — advice that fails
               the same way every time, because the next run deletes the same
               rows for the same reason.
               The number is MEASURED by the finalise stage (COUNT(*) either
               side of the restore), not estimated here: this stage cannot see
               what that one did, and a guess would either mask a real loss or
               keep failing an honest run. `$allow` / `$want` are computed at
               the top of this loop, where the running total needs them too.

               Exact, still. A clone that is one row short is a clone with a row
               missing, and "close enough" is how a migration quietly loses an
               order — the allowance above is a known quantity, not a tolerance.
               The one other tolerated difference is a table that GREW during
               the run — the source is live and may have taken an order while
               its own database was being read — so more here than expected is
               not a failure.

               EXCEPT WHERE SHRINKING IS WHAT THE TABLE DOES. A session table,
               a log, a job queue and the transients in `options` lose rows on
               a live site every minute, on the source while it is read and on
               this site once it runs its own cron — none of which is data the
               migration was trusted to keep. Those tables may come up short
               (see shrinkTolerance); posts, meta, users, orders and every
               table not named there stay exact. */
            if ($have < $want) {
                $role = self::tableRole((string) $source, $prefix);
                if ($want - $have <= self::shrinkTolerance($role, $want)) {
                    $pruned[] = sprintf('%s (%d of %d)', $local, $have, $want);
                } else {
                    $mismatched[] = $allow !== 0
                        ? sprintf('%s (%d of %d rows, after %d restored by this install)', $local, $have, $want, -$allow)
                        : sprintf('%s (%d of %d rows)', $local, $have, $rows);
                }
            }

            /* And the SHAPE, not only the count. A table created from a DDL the
               destination partly rejected can hold every row and be missing a
               column — which no row count can see, and which shows up later as
               a plugin fatal on a column that is not there. */
            $wantColumns = (int) ($entry['columns'] ?? 0);
            if ($wantColumns > 0) {
                $haveColumns = count(DbReader::columnTypes($local));
                if ($haveColumns !== $wantColumns) {
                    $schemaOff[] = sprintf('%s (%d of %d columns)', $local, $haveColumns, $wantColumns);
                }
            }
        }

        $checks[] = self::check(
            'database.tables_present',
            empty($missing),
            'critical',
            $missing
                ? sprintf('%d tables did not arrive: %s', count($missing), implode(', ', array_slice($missing, 0, 8)))
                : sprintf('all %d tables are present', count($tables)),
            count($tables) - count($missing),
            count($tables)
        );

        $checks[] = self::check(
            'database.row_counts',
            empty($mismatched),
            'critical',
            $mismatched
                ? sprintf('%d tables are short of rows: %s', count($mismatched), implode('; ', array_slice($mismatched, 0, 6)))
                : sprintf('%s rows match the source', number_format_i18n($totalPresent))
                    . ($pruned
                        ? sprintf('; %d tables the site prunes on its own are shorter: %s', count($pruned), implode('; ', array_slice($pruned, 0, 4)))
                        : ''),
            $totalPresent,
            $totalExpected
        );

        $checks[] = self::check(
            'database.schema',
            empty($schemaOff),
            'critical',
            $schemaOff
                ? sprintf('%d tables have the wrong shape: %s', count($schemaOff), implode('; ', array_slice($schemaOff, 0, 5)))
                : sprintf('all %d tables have the columns the source had', count($tables)),
            count($tables) - count($schemaOff),
            count($tables)
        );

        return $checks;
    }

    /* --------------------------------------------------------------- files */

    private static function files(array $expected): array {
        $audit = (array) ($expected['audit'] ?? []);
        $checks = [];

        if (empty($audit['expected'])) {
            return [self::check('files.manifest', false, 'critical', 'no file list was recorded for this run, so nothing could be verified', 0, 0)];
        }

        /* NOT EVERY ABSENT FILE WAS LOST. Two kinds are excused, by name:
         * files the source deleted itself after listing them (the file stage
         * records those as `vanished_files` when the source answers "no such
         * file"), and GENERATED files — compiled stylesheets and page caches
         * that the finalise stage deletes on purpose, or that the source
         * rewrites while it is read. Counted as missing, each of those failed a
         * migration that had lost nothing. The audit exempts the ones it knows
         * about itself (`skipped`); this is the same rule applied again with
         * the job's own `vanished_files`, which the audit is not always given.
         *
         * Excusing needs the NAMES, and the audit only names the first few. So
         * when there is anything to excuse and the list is cut short, the
         * audit is taken again with the full list — a cost paid only by a run
         * that is otherwise about to fail. */
        $vanished = array_map('strval', (array) ($expected['vanished_files'] ?? []));
        $short    = (int) ($audit['missing_count'] ?? 0) > count((array) ($audit['missing'] ?? []))
            || (int) ($audit['wrong_size_count'] ?? 0) > count((array) ($audit['wrong_size'] ?? []));
        if ($short) {
            $full = FileReceiver::auditExpected(200000, $vanished);
            if (!empty($full['expected'])) {
                $audit = $full;
            }
        }
        $audit = self::excuseFiles($audit, $vanished);

        /* EVERY file the source named, checked against this disk by name.
         *
         * This used to be a one-percent tolerance on two counters, which is a
         * way of saying "a few hundred files may be missing and we will call
         * that success". A full migration has no such allowance: a file the
         * source has and this site does not is data that did not arrive, and
         * the run has to say so. The audit names them. */
        $missing = (int) $audit['missing_count'];
        /* The audit's own exemptions (`skipped`) and any this stage excused. */
        $excused = (int) ($audit['excused'] ?? 0) + (int) ($audit['skipped_count'] ?? 0);
        $checks[] = self::check(
            'files.present',
            $missing === 0,
            'critical',
            $missing === 0
                ? sprintf('all %s files arrived', number_format_i18n((int) $audit['expected']))
                    . ($excused > 0 ? sprintf(' (%d generated or deleted-at-source files not counted)', $excused) : '')
                : sprintf(
                    '%s of %s files are missing: %s',
                    number_format_i18n($missing),
                    number_format_i18n((int) $audit['expected']),
                    implode(', ', array_slice((array) $audit['missing'], 0, 5))
                ),
            (int) $audit['present'],
            (int) $audit['expected']
        );

        /* And every one of them the right length. A truncated file passes an
           existence check and renders as a broken image or a fatal. */
        $wrong = (int) $audit['wrong_size_count'];
        $checks[] = self::check(
            'files.sizes',
            $wrong === 0,
            'critical',
            $wrong === 0
                ? sprintf('every file is the size the source reported (%s)', size_format((int) $audit['present_bytes']))
                : sprintf(
                    '%s files arrived the wrong size: %s',
                    number_format_i18n($wrong),
                    implode('; ', array_slice((array) $audit['wrong_size'], 0, 3))
                ),
            (int) $audit['present'] - $wrong,
            (int) $audit['present']
        );

        /* A byte total cannot tell an excused file from a lost one — the
           excused ones are simply not here — so when every named file is
           accounted for, the total is not held against the run. */
        $checks[] = self::check(
            'files.bytes',
            (int) $audit['present_bytes'] >= (int) $audit['expected_bytes']
                || ($excused > 0 && $missing === 0 && $wrong === 0),
            'warning',
            sprintf('%s of %s transferred', size_format((int) $audit['present_bytes']), size_format((int) $audit['expected_bytes'])),
            (int) $audit['present_bytes'],
            (int) $audit['expected_bytes']
        );

        /* Checksums on a sample: the only check that catches bytes corrupted in
           transit without the length changing. Critical when it ran at all — a
           single mismatch means the transport is damaging data, which is far
           worse than a missing file and must never be reported as success. */
        $sums = (array) ($expected['checksums'] ?? []);
        /* A generated file is rewritten by its owner at will, on either side,
           and one the source deleted has nothing to compare against — neither
           says anything about the transport. */
        if (!empty($sums['mismatched'])) {
            $vanishedSet = array_flip($vanished);
            $sums['mismatched'] = array_values(array_filter((array) $sums['mismatched'], static function ($path) use ($vanishedSet) {
                return !isset($vanishedSet[(string) $path]) && !self::isGeneratedPath((string) $path);
            }));
        }
        if (!empty($sums['available']) && (int) $sums['checked'] > 0) {
            $checks[] = self::check(
                'files.checksums',
                empty($sums['mismatched']),
                'critical',
                empty($sums['mismatched'])
                    ? sprintf('%d sampled files match the source byte for byte', (int) $sums['checked'])
                    : sprintf(
                        '%d sampled files do not match the source: %s',
                        count((array) $sums['mismatched']),
                        implode(', ', array_slice((array) $sums['mismatched'], 0, 3))
                    ),
                (int) $sums['matched'],
                (int) $sums['checked']
            );
        }

        return $checks;
    }

    /* ----------------------------------------------------------- wordpress */

    /**
     * Does this actually work as a WordPress?
     *
     * Every check here is one that has failed in a real migration: a theme
     * whose files did not arrive leaves a fatal on every page, an empty
     * `siteurl` makes every asset URL relative to nothing, an uploads directory
     * that is not writable means nothing can ever be added again.
     */
    private static function wordpress(array $expected): array {
        global $wpdb;

        $checks = [];

        /* The database answers at all. Trivially true here — this code is
           running a query to ask — which is the point: it is the check that
           would have caught the one case where nothing else can be trusted. */
        $checks[] = self::check(
            'wordpress.database',
            (int) $wpdb->get_var('SELECT 1') === 1,
            'critical',
            'the database is reachable',
            1,
            1
        );

        /* From the table: the object cache can still hold the values this
           request booted with. */
        $siteurl = (string) self::rawOption('siteurl');
        $home    = (string) self::rawOption('home');
        $checks[] = self::check(
            'wordpress.address',
            $siteurl !== '' && $home !== '',
            'critical',
            $siteurl !== '' ? sprintf('this site answers at %s', $home) : 'the site address is empty',
            1,
            1
        );

        /* And that it is not still the SOURCE's address, which is what a failed
           search/replace leaves behind — a destination that redirects every
           visitor to the site it was copied from. */
        $sourceUrl = rtrim((string) ($expected['sourceUrl'] ?? ''), '/');
        $checks[] = self::check(
            'wordpress.not_source_address',
            $sourceUrl === '' || (rtrim($home, '/') !== $sourceUrl && rtrim($siteurl, '/') !== $sourceUrl),
            'critical',
            $sourceUrl !== '' && rtrim($home, '/') === $sourceUrl
                ? 'this site is still pointing at the address it was copied from'
                : 'the site address is this install own',
            1,
            1
        );

        $theme  = wp_get_theme();
        $exists = $theme instanceof \WP_Theme && $theme->exists();
        $checks[] = self::check(
            'wordpress.theme',
            $exists,
            'critical',
            $exists
                ? sprintf('the active theme (%s) is installed', $theme->get('Name'))
                : sprintf('the active theme (%s) has no files here', get_option('stylesheet')),
            1,
            1
        );

        /* A child theme with no parent is a fatal on the first page load. */
        if ($exists && $theme->parent() === false && $theme->get('Template') && $theme->get('Template') !== $theme->get_stylesheet()) {
            $checks[] = self::check('wordpress.parent_theme', false, 'critical', sprintf('the parent theme (%s) did not arrive', $theme->get('Template')), 0, 1);
        }

        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $installed = get_plugins();
        $active    = (array) (self::rawOption('active_plugins') ?? []);
        $orphans   = [];
        foreach ($active as $file) {
            if (!isset($installed[(string) $file])) {
                $orphans[] = (string) $file;
            }
        }
        $checks[] = self::check(
            'wordpress.plugins',
            empty($orphans),
            'critical',
            $orphans
                ? sprintf('%d active plugins have no files: %s', count($orphans), implode(', ', array_slice($orphans, 0, 5)))
                : sprintf('all %d active plugins are installed', count($active)),
            count($active) - count($orphans),
            count($active)
        );

        $uploads = wp_upload_dir();
        $usable  = empty($uploads['error']) && is_dir((string) $uploads['basedir']) && wp_is_writable((string) $uploads['basedir']);
        $checks[] = self::check(
            'wordpress.uploads',
            $usable,
            'critical',
            $usable ? 'the uploads directory is in place and writable' : 'the uploads directory is missing or not writable',
            1,
            1
        );

        /* An administrator exists and can administer. A site whose only
           administrator lost their role in the clone is a site nobody owns. */
        $admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
        $checks[] = self::check(
            'wordpress.administrator',
            !empty($admins),
            'critical',
            !empty($admins) ? 'the site has at least one administrator' : 'no user on this site is an administrator',
            count((array) $admins),
            1
        );

        /* Attachments whose file is not on disk. Sampled rather than walked —
           a library of a hundred thousand cannot be stat'd inside a request —
           and a warning rather than a failure, because the media stage may
           legitimately still be draining. */
        $sample = self::sampleAttachments(25);
        if ($sample['checked'] > 0) {
            $checks[] = self::check(
                'wordpress.media_resolves',
                $sample['missing'] === 0,
                'warning',
                $sample['missing'] === 0
                    ? sprintf('all %d sampled media files are on disk', $sample['checked'])
                    : sprintf('%d of %d sampled media files are not on disk yet', $sample['missing'], $sample['checked']),
                $sample['checked'] - $sample['missing'],
                $sample['checked']
            );
        }

        return $checks;
    }

    /* ----------------------------------------------------------- addresses */

    /** Rows still naming the source that a run may finish with, as a warning.
     *  More than this is a rewrite that did not happen. */
    const RESIDUE_TOLERANCE = 5;

    /** Rows sampled per table when looking for the source's address. */
    const RESIDUE_SAMPLE = 50;

    /**
     * Did the site actually move?
     *
     * `wordpress.not_source_address` above asks only whether `home` is still
     * the source's. That misses the two ways this really goes wrong: an
     * address that is neither — the options put back from a stale cache, a
     * restore that wrote nothing — and a rewrite that ran and left the
     * CONTENT pointing at the old server, which is every image and every
     * internal link breaking on the day that server goes away.
     */
    private static function addresses(array $expected): array {
        $checks = [];

        $home     = rtrim((string) self::rawOption('home'), '/');
        $siteurl  = rtrim((string) self::rawOption('siteurl'), '/');
        $destHome = rtrim((string) ($expected['destHome'] ?? ''), '/');
        $destSite = rtrim((string) ($expected['destSiteUrl'] ?? ''), '/');

        if ($destHome !== '') {
            $ok = $home === $destHome && ($destSite === '' || $siteurl === $destSite);
            $checks[] = self::check(
                'wordpress.address_is_destination',
                $ok,
                'critical',
                $ok
                    ? sprintf('home and siteurl are this site own address (%s)', $home)
                    : sprintf('this site says it is at %s (siteurl %s), but its own address is %s', $home ?: '(empty)', $siteurl ?: '(empty)', $destHome),
                $ok ? 1 : 0,
                1
            );
        }

        $sourceUrl = rtrim((string) ($expected['sourceUrl'] ?? ''), '/');
        if ($sourceUrl === '' || $destHome === '') {
            return $checks;
        }

        $sourceSite = rtrim((string) ($expected['sourceSiteUrl'] ?? ''), '/');
        $pairs      = SearchReplace::forClone($sourceUrl, $destHome, '', $sourceSite, $destSite);
        if (!$pairs) {
            return $checks;
        }

        $residue = self::sampleResidue($pairs, array_filter([$sourceUrl, $sourceSite]));
        $rows    = count($residue);
        $checks[] = self::check(
            'database.urls_rewritten',
            $rows === 0,
            $rows > self::RESIDUE_TOLERANCE ? 'critical' : 'warning',
            $rows === 0
                ? 'no sampled content still points at the site this was copied from'
                : sprintf(
                    '%d sampled rows still point at %s: %s',
                    $rows,
                    $sourceUrl,
                    implode(', ', array_slice($residue, 0, 5))
                ),
            $rows,
            0
        );

        return $checks;
    }

    /**
     * Rows of content that the rewrite would still change.
     *
     * Found by the source's bare hostname first — a `LIKE` the database can
     * answer without sending anything back — then judged by the rewrite's own
     * matcher, so a destination under the same host (`host` → `host/sub`),
     * which is full of that hostname correctly, is not reported.
     *
     * This install's own options and every transient are left out: the first
     * are allowed to know where a migration came from, and the second are
     * caches that expire.
     *
     * @return array<int,string> `table #id` for each row found.
     */
    private static function sampleResidue(array $pairs, array $sourceUrls): array {
        global $wpdb;

        $hosts = [];
        foreach ($sourceUrls as $url) {
            $host = wp_parse_url((string) $url, PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                $hosts[preg_replace('/^www\./i', '', $host)] = true;
            }
        }
        if (!$hosts) {
            return [];
        }

        $skipOptions = [
            $wpdb->esc_like('wpcursor') . '%', // pre-rename option names a source on an older build still carries (old-name alias)
            $wpdb->esc_like('_transient') . '%',
            $wpdb->esc_like('_site_transient') . '%',
        ];
        $targets = [
            [$wpdb->posts, 'ID', 'post_content', '', []],
            [$wpdb->postmeta, 'meta_id', 'meta_value', '', []],
            [$wpdb->options, 'option_id', 'option_value',
                ' AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s', $skipOptions],
        ];

        $found = [];
        foreach ($targets as [$table, $id, $column, $extra, $extraArgs]) {
            foreach (array_keys($hosts) as $host) {
                // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $extra is a literal fragment from $targets above; its values are placeholders.
                $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT %i AS id, %i AS value FROM %i
                      WHERE %i LIKE %s{$extra} LIMIT %d",
                    ...array_merge([$id, $column, $table, $column, '%' . $wpdb->esc_like((string) $host) . '%'], $extraArgs, [self::RESIDUE_SAMPLE])
                ), ARRAY_A);
                foreach ((array) $rows as $row) {
                    $label = $table . ' #' . (string) $row['id'];
                    if (!isset($found[$label]) && SearchReplace::countUnrewritten((string) $row['value'], $pairs) > 0) {
                        $found[$label] = true;
                    }
                }
            }
        }
        return array_keys($found);
    }

    /* ---------------------------------------------------------- site chrome */

    /**
     * The header and footer the source rendered around every page.
     *
     * Both are stored as POINTERS — an option naming a page id — and a pointer
     * that arrives without the thing it points at renders nothing, silently:
     * the site comes up with all its content and no header. A WPOS header or
     * footer that was switched on and has no published page behind it is
     * critical; Elementor Pro's theme-builder conditions are a cache Elementor
     * Pro rebuilds itself and can be stale on the source too, so a template
     * missing there is reported and does not fail the run.
     */
    private static function siteChrome(): array {
        global $wpdb;

        $checks = [];

        $settings = self::rawOption('wpos_site_header_footer');
        if (is_array($settings)) {
            $refs = self::headerFooterRefs($settings);
            if ($refs) {
                $broken = [];
                foreach ($refs as $part => $id) {
                    $status = $wpdb->get_var($wpdb->prepare("SELECT post_status FROM {$wpdb->posts} WHERE ID = %d", $id));
                    if ($status === null) {
                        $broken[] = sprintf('%s page #%d is missing', $part, $id);
                    } elseif ($status !== 'publish') {
                        $broken[] = sprintf('%s page #%d is %s, not published', $part, $id, $status);
                    }
                }
                $checks[] = self::check(
                    'wordpress.header_footer',
                    empty($broken),
                    'critical',
                    $broken
                        ? 'the site header/footer will not render: ' . implode('; ', $broken)
                        : sprintf('the site %s page(s) arrived and are published', implode(' and ', array_keys($refs))),
                    count($refs) - count($broken),
                    count($refs)
                );
            }
        }

        $conditions = self::rawOption('elementor_pro_theme_builder_conditions');
        if (is_array($conditions)) {
            $ids = self::themeBuilderTemplateIds($conditions);
            if ($ids) {
                $placeholders = implode(', ', array_fill(0, count($ids), '%d'));
                $present = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
                    "SELECT ID FROM {$wpdb->posts} WHERE ID IN ({$placeholders}) AND post_status <> 'trash'",
                    ...$ids
                )));
                $absent = array_values(array_diff($ids, $present));
                $checks[] = self::check(
                    'elementor.theme_builder',
                    empty($absent),
                    'warning',
                    $absent
                        ? sprintf('%d Elementor theme templates in use are missing: #%s', count($absent), implode(', #', array_slice($absent, 0, 6)))
                        : sprintf('all %d Elementor theme templates in use are present', count($ids)),
                    count($ids) - count($absent),
                    count($ids)
                );
            }
        }

        return $checks;
    }

    /* ---------------------------------------------------------- pure rules */

    /**
     * A table's name without its prefix — `wp_2_options` → `options`.
     *
     * What the tolerance rules below are keyed on, so they mean the same thing
     * whatever prefix the source used and on every site of a network.
     */
    public static function tableRole(string $table, string $prefix): string {
        $role = strtolower($table);
        $prefix = strtolower($prefix);
        if ($prefix !== '' && strpos($role, $prefix) === 0) {
            $role = substr($role, strlen($prefix));
        }
        return (string) preg_replace('/^\d+_/', '', $role);
    }

    /** Tables a running site empties on its own, named exactly. */
    private const VOLATILE_TABLES = [
        'woocommerce_sessions', 'wc_rate_limits',
        'actionscheduler_actions', 'actionscheduler_logs', 'actionscheduler_claims',
        'wfhits', 'wflogins', 'wflivetraffichuman', 'wfblockediplog', 'wfcrawlers',
        'wftrafficrates', 'wfnotifications', 'wfstatus', 'wfreversecache', 'wfsnipcache',
        'redirection_404', 'litespeed_url', 'litespeed_url_file', 'wpmailsmtp_debug_events',
    ];

    /**
     * Is shrinking what this table does?
     *
     * By exact name, then by the suffixes plugins use for the same thing —
     * `_sessions`, `_logs`, `_cache`, `_queue`, `_transients`, `_locks`. A
     * content table never ends that way; one that does is by its own
     * description a place rows are thrown away.
     */
    public static function isVolatileTable(string $role): bool {
        if (in_array($role, self::VOLATILE_TABLES, true)) {
            return true;
        }
        return preg_match('/(^|_)(sessions?|logs?|log_entries|cache|caches|transients?|queue|locks?)$/', $role) === 1;
    }

    /**
     * How many rows this table may be short and still be a correct copy.
     *
     * A volatile table: all of them — it is allowed to be empty. `options`: a
     * margin for transients, which expire out of it continuously, sized so
     * that a lost chunk of real settings is still far outside it. Everything
     * else: none.
     */
    public static function shrinkTolerance(string $role, int $want): int {
        if (self::isVolatileTable($role)) {
            return max(0, $want);
        }
        if ($role === 'options') {
            return max(50, (int) ceil($want * 0.05));
        }
        return 0;
    }

    /** Paths under wp-content that are generated, not content. */
    private const GENERATED_PATHS = [
        'uploads/elementor/css',
        'cache',
        'et-cache',
        'uploads/cache',
        'uploads/wc-logs',
        'uploads/siteground-optimizer-assets',
        'uploads/bb-plugin/cache',
    ];

    /**
     * Is this file something its owner rebuilds, rather than data?
     *
     * Compiled stylesheets and page caches. Also asks the file stage's own
     * rule for volatile paths, when this build has one, so the two cannot
     * disagree about what a migration is responsible for carrying.
     */
    public static function isGeneratedPath(string $relative): bool {
        $relative = ltrim(str_replace('\\', '/', $relative), '/');
        foreach (self::GENERATED_PATHS as $prefix) {
            if ($relative === $prefix || strpos($relative, $prefix . '/') === 0) {
                return true;
            }
        }
        foreach ([FileReceiver::class, FileScanner::class] as $owner) {
            if (!method_exists($owner, 'isVolatilePath')) {
                continue;
            }
            try {
                if ($owner::isVolatilePath($relative)) {
                    return true;
                }
            } catch (\Throwable $e) {
                /* A rule that cannot run excuses nothing. */
            }
        }
        return false;
    }

    /**
     * The audit, minus the files that were never this migration's to carry.
     *
     * Removes excused paths from the named `missing` and `wrong_size` lists
     * and takes them off the counts. When a list names every entry its count
     * claims, the count is recomputed from it; when it is cut short, only the
     * excused names actually seen are subtracted — the rest stay counted,
     * because an unnamed file cannot be shown to be excusable.
     *
     * @param array<int,string> $vanished paths the source no longer had.
     */
    public static function excuseFiles(array $audit, array $vanished): array {
        $vanishedSet = array_flip(array_map(static function ($p) {
            return ltrim(str_replace('\\', '/', (string) $p), '/');
        }, $vanished));
        $excusable = static function (string $path) use ($vanishedSet): bool {
            $path = ltrim(str_replace('\\', '/', $path), '/');
            return isset($vanishedSet[$path]) || self::isGeneratedPath($path);
        };

        $excused = 0;

        $missing      = array_values(array_map('strval', (array) ($audit['missing'] ?? [])));
        $missingCount = (int) ($audit['missing_count'] ?? count($missing));
        $keptMissing  = array_values(array_filter($missing, static function ($path) use ($excusable) {
            return !$excusable((string) $path);
        }));
        $dropped      = count($missing) - count($keptMissing);
        $excused     += $dropped;
        $audit['missing']       = $keptMissing;
        $audit['missing_count'] = count($missing) >= $missingCount ? count($keptMissing) : max(0, $missingCount - $dropped);

        /* `wrong_size` entries read `path (N bytes, expected M)`. */
        $wrong      = array_values(array_map('strval', (array) ($audit['wrong_size'] ?? [])));
        $wrongCount = (int) ($audit['wrong_size_count'] ?? count($wrong));
        $keptWrong  = [];
        foreach ($wrong as $entry) {
            $path = preg_match('/^(.*) \(\d+ bytes, expected \d+\)$/s', $entry, $m) ? $m[1] : $entry;
            if (!$excusable($path)) {
                $keptWrong[] = $entry;
            }
        }
        $droppedWrong = count($wrong) - count($keptWrong);
        $excused     += $droppedWrong;
        $audit['wrong_size']       = $keptWrong;
        $audit['wrong_size_count'] = count($wrong) >= $wrongCount ? count($keptWrong) : max(0, $wrongCount - $droppedWrong);

        $audit['excused'] = (int) ($audit['excused'] ?? 0) + $excused;
        $audit['ok']      = $audit['missing_count'] === 0 && $audit['wrong_size_count'] === 0;

        return $audit;
    }

    /**
     * The header/footer pages a WPOS site has switched on.
     *
     * @return array<string,int> 'header'|'footer' => page id.
     */
    public static function headerFooterRefs(array $settings): array {
        $refs = [];
        foreach (['header', 'footer'] as $part) {
            if (!empty($settings[$part . '_enabled']) && (int) ($settings[$part . '_page_id'] ?? 0) > 0) {
                $refs[$part] = (int) $settings[$part . '_page_id'];
            }
        }
        return $refs;
    }

    /**
     * Template ids Elementor Pro's conditions cache points at.
     *
     * Shaped `[location => [template id => [conditions]]]`.
     *
     * @return array<int,int>
     */
    public static function themeBuilderTemplateIds(array $conditions): array {
        $ids = [];
        foreach ($conditions as $templates) {
            if (!is_array($templates)) {
                continue;
            }
            foreach (array_keys($templates) as $id) {
                if ((int) $id > 0) {
                    $ids[(int) $id] = true;
                }
            }
        }
        $ids = array_keys($ids);
        sort($ids);
        return $ids;
    }

    /** One option as the TABLE has it, never the cache. Null when absent. */
    private static function rawOption(string $name) {
        global $wpdb;

        $raw = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
            $name
        ));
        return $raw === null ? null : maybe_unserialize($raw);
    }

    /** Do a handful of attachments actually have their file? */
    private static function sampleAttachments(int $limit): array {
        global $wpdb;

        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->postmeta}
              WHERE meta_key = '_wp_attached_file'
              ORDER BY meta_id DESC LIMIT %d",
            $limit
        ));

        $uploads = wp_upload_dir();
        $base    = trailingslashit((string) ($uploads['basedir'] ?? ''));

        $checked = 0;
        $missing = 0;
        foreach ((array) $rows as $relative) {
            $relative = (string) $relative;
            if ($relative === '') {
                continue;
            }
            $checked++;
            if (!is_file($base . $relative)) {
                $missing++;
            }
        }

        return ['checked' => $checked, 'missing' => $missing];
    }

    /* ------------------------------------------------------------- helpers */

    private static function check(string $name, bool $ok, string $severity, string $detail, int $have, int $want): array {
        return [
            'name'     => $name,
            'ok'       => $ok,
            'severity' => $severity,
            'detail'   => $detail,
            'have'     => $have,
            'want'     => $want,
        ];
    }
}
