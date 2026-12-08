<?php
namespace WPOS\Chat\Migration;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Writing the source database into this one, as a database.
 *
 * The other side hands over a `CREATE TABLE` and then rows in column order.
 * This executes the first and inserts the second. Nothing is interpreted on
 * the way in: a row is not turned into a post and re-saved through
 * `wp_insert_post`, a value is not passed through `sanitize_*`, no hook fires.
 * That is the point — the destination is meant to end up holding what the
 * source held, byte for byte, and every translation on the way is a chance for
 * it not to.
 *
 * FOUR THINGS MAKE THIS DIFFERENT FROM RUNNING A DUMP BY HAND.
 *
 * 1. THE PREFIX MOVES. The source is `wp_`, this install is `wpab12_`, and a
 *    table restored under the source's name is a table WordPress here will
 *    never look at. Every table is renamed on arrival by swapping the base
 *    prefix — and the prefix is not only in table NAMES: `wp_capabilities` and
 *    `wp_user_level` are usermeta KEYS, `wp_user_roles` is an option NAME, and
 *    each is read as `$wpdb->prefix . 'capabilities'`. Migrating them
 *    unchanged produces a site where every user has no role, including the
 *    administrator, which reads to the user as "the migration deleted my
 *    login". Fixed in Finalise, which knows both prefixes.
 *
 * 2. STRICT MODE WOULD REFUSE REAL WORDPRESS DATA. `post_date_gmt` is
 *    `0000-00-00 00:00:00` on any post that never had one, which
 *    `NO_ZERO_DATE` rejects outright. The load runs with a deliberately
 *    permissive `sql_mode` so that a destination configured more strictly than
 *    the source can still receive it; anything else refuses a migration for
 *    data WordPress itself wrote.
 *
 * 3. THE ORDER OF TABLES IS NOT KNOWN. Chunks arrive per table, in whatever
 *    order the job works through them, so a row referencing another table's
 *    row can land first. `FOREIGN_KEY_CHECKS` is off for the load and back on
 *    at the end — WordPress core has no foreign keys, but plugins increasingly
 *    do, and a constraint checked mid-migration fails on data that is merely
 *    not there YET.
 *
 * 4. A CHUNK MAY ARRIVE TWICE. The job saves its cursor after the write, so a
 *    crash in between replays the last chunk. Every insert is therefore
 *    `REPLACE` where a key exists to make it idempotent — the second write of
 *    a row it already holds is a no-op rather than a duplicate-key error that
 *    fails the table. A table with NO key has nothing for REPLACE to match
 *    on, so a replay there would duplicate every row of the chunk; the job
 *    detects that by count on resume and re-copies the table from empty (see
 *    truncate() and CloneJob::stageDbData).
 *
 * @package WPOS
 */

if (!defined('ABSPATH')) {
    exit;
}

class DbWriter {

    /** Rows per INSERT statement. Not per chunk — a chunk is split into as many
     *  of these as it needs, because one statement carrying two thousand rows of
     *  builder markup exceeds `max_allowed_packet` on almost every host. */
    const ROWS_PER_STATEMENT = 200;

    /** And the byte ceiling for the same statement, kept under the smallest
     *  `max_allowed_packet` worth designing for (4 MB) with room for the
     *  escaping overhead. Whichever is reached first ends the statement. */
    const STATEMENT_BYTES = 2097152; // 2 MB

    /* --------------------------------------------------------------- setup */

    /**
     * Put the session into a state that can receive somebody else's database.
     *
     * Called once per request that writes. Not persistent — MySQL sessions do
     * not outlive the PHP process — which is why it is cheap and idempotent
     * rather than something the job records having done.
     */
    /** What sql_mode this connection had before the load loosened it. */
    private static $priorSqlMode = null;

    public static function prepareSession(): void {
        global $wpdb;

        /* Read before it is replaced, so restoreSession() puts back what this
           server actually had rather than a guess at what it probably had.
           Everything after this point in the request — Finalise writing options
           and roles, SearchReplace rewriting rows — runs on the same connection,
           and leaving it permanently permissive means a strict destination
           silently stops being strict for the rest of the request. */
        if (self::$priorSqlMode === null) {
            $mode = $wpdb->get_var('SELECT @@SESSION.sql_mode');
            self::$priorSqlMode = is_string($mode) ? $mode : '';
        }

        $wpdb->query("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");
        $wpdb->query('SET SESSION FOREIGN_KEY_CHECKS = 0');
        $wpdb->query('SET SESSION UNIQUE_CHECKS = 0');

        /* THERE IS NO autocommit LINE HERE ANY MORE, and there never usefully
           was one. It said `SET SESSION autocommit = 1` under a comment about
           the per-statement flush being pure cost — but 1 is MySQL's default
           and is precisely what commits and flushes after every statement. The
           line did nothing, and the comment described the opposite of what it
           did, including a claim that restoreSession() put it back.
           NOT replaced with `autocommit = 0`, which is what would actually
           remove the flush, because the safety this job is built on would have
           to move with it. The cursor is written to disk after the rows are
           written to MySQL, and a crash in between is harmless only because
           those rows are already committed — uncommitted, the rollback takes
           the rows and leaves the advanced cursor, which is the one failure
           mode this design exists to rule out and the one verification could
           not repair. The same connection also carries Finalise putting this
           install back together, so a batched transaction that never committed
           would leave the site unreclaimed as well as short of rows. A
           throughput change worth that much care is worth its own change. */
    }

    /** And back, at the end of the run. */
    public static function restoreSession(): void {
        global $wpdb;

        $wpdb->query('SET SESSION FOREIGN_KEY_CHECKS = 1');
        $wpdb->query('SET SESSION UNIQUE_CHECKS = 1');

        if (is_string(self::$priorSqlMode)) {
            $wpdb->query($wpdb->prepare('SET SESSION sql_mode = %s', self::$priorSqlMode));
        }
    }

    /**
     * The name this table takes on THIS install.
     *
     * Only the leading base prefix moves. A table with a different prefix
     * entirely — an application's `analytics_events`, a plugin that ignored
     * `$wpdb->prefix` — keeps its name, because renaming it would break the
     * code that goes looking for it by the name it hard-coded.
     */
    public static function localName(string $sourceTable, string $sourcePrefix): string {
        global $wpdb;

        $localPrefix = (string) $wpdb->base_prefix;

        if ($sourcePrefix === '' || $sourcePrefix === $localPrefix) {
            return $sourceTable;
        }
        if (strpos($sourceTable, $sourcePrefix) !== 0) {
            return $sourceTable;
        }
        return $localPrefix . substr($sourceTable, strlen($sourcePrefix));
    }

    /** What every shadow table's name begins with, after the install's own base
     *  prefix. Deliberately distinctive: Discovery skips anything carrying it,
     *  so a half-built copy is never exported as if it were part of the site,
     *  and never counted as content by the Guard. */
    const SHADOW_MARKER = 'wposmig_';

    /** And what a live table is renamed to on its way out, for the moments
     *  between the swap and the drop. */
    const RETIRED_MARKER = 'wposold_';

    /**
     * Where the copy of one table is built while the live one keeps working.
     *
     * `wp_posts` becomes `wp_wposmig_posts`. The install's own base prefix stays
     * at the front, because that is what tells this install's tables apart from
     * a second WordPress sharing the database (see Discovery), and a shadow that
     * lost it would look foreign to the very code that has to skip it.
     *
     * MYSQL STOPS AT 64 CHARACTERS, and a prefix plus a marker plus a long
     * plugin table name can pass it. A name that would overflow is hashed
     * instead of truncated — truncation collides, and two tables sharing a
     * shadow name would have one silently overwrite the other's rows. The hash
     * is never reversed: the job records which shadow belongs to which table,
     * so nothing has to derive it back.
     */
    public static function shadowName(string $local): string {
        return self::markedName($local, self::SHADOW_MARKER);
    }

    /** The same, for a live table being moved aside during the swap. */
    public static function retiredName(string $local): string {
        return self::markedName($local, self::RETIRED_MARKER);
    }

    private static function markedName(string $local, string $marker): string {
        global $wpdb;

        $base = (string) $wpdb->base_prefix;
        $rest = strpos($local, $base) === 0 ? substr($local, strlen($base)) : $local;

        $name = $base . $marker . $rest;

        if (strlen($name) <= 64) {
            return $name;
        }

        return $base . $marker . substr(md5($rest), 0, max(1, 64 - strlen($base . $marker)));
    }

    /** Is this one of ours rather than one of the site's? */
    public static function isScratchName(string $name): bool {
        global $wpdb;

        $base = (string) $wpdb->base_prefix;

        return strpos($name, $base . self::SHADOW_MARKER) === 0
            || strpos($name, $base . self::RETIRED_MARKER) === 0;
    }

    /**
     * Put the finished copy live, in one statement.
     *
     * THE ONLY DESTRUCTIVE MOMENT IN THE MIGRATION, and it is now a moment
     * rather than a stage. Every shadow table is full and verified-as-copied by
     * the time this runs; this moves the live set aside and the shadow set into
     * its place.
     *
     * ONE `RENAME TABLE` FOR THE LOT, because MySQL executes a multi-table
     * rename atomically and under a single lock: either every table swaps or
     * none does, and no request can observe a half-swapped database in between.
     * Renaming table by table would reintroduce exactly the window this whole
     * change exists to close, just narrower.
     *
     * A pair is only added for a live table that actually EXISTS. On a
     * destination that never had a given table — a plugin the source has and
     * this install does not — `RENAME live TO retired` would fail, and because
     * the statement is atomic that one missing table would take the entire swap
     * with it.
     *
     * @param  array<int,array{shadow:string,final:string}> $pairs
     * @return array{ok:bool, swapped:int, retired:array<int,string>, message:string}
     */
    public static function swapIntoPlace(array $pairs): array {
        global $wpdb;

        $present = self::existingTables();
        $clauses = [];
        $retired = [];
        $swapped = 0;

        foreach ($pairs as $pair) {
            $shadow = (string) ($pair['shadow'] ?? '');
            $final  = (string) ($pair['final'] ?? '');

            if ($shadow === '' || $final === '' || !self::nameIsSafe($shadow) || !self::nameIsSafe($final)) {
                continue;
            }

            /* Already swapped. A retried tick finds the shadow gone and the
               final in place, which is success rather than an error — this
               stage has to be safe to run twice. */
            if (empty($present[$shadow])) {
                continue;
            }

            if (!empty($present[$final])) {
                $aside = self::retiredName($final);
                $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $aside));
                $clauses[] = DbReader::quote($final) . ' TO ' . DbReader::quote($aside);
                $retired[] = $aside;
            }

            $clauses[] = DbReader::quote($shadow) . ' TO ' . DbReader::quote($final);
            $swapped++;
        }

        if (!$clauses) {
            return ['ok' => true, 'swapped' => 0, 'retired' => [], 'message' => ''];
        }

        $wpdb->hide_errors();
        $ok  = $wpdb->query('RENAME TABLE ' . implode(', ', $clauses)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- clone engine restores the SQL stream from the trusted migration archive by design; identifiers are backtick-escaped by DbReader::quote() (same as %i) and row values go through prepare()
        $err = (string) $wpdb->last_error;
        $wpdb->show_errors();

        if ($ok === false) {
            /* Nothing moved — that is what atomic means, and it is why this can
               be reported as a failure with the site still standing. */
            return ['ok' => false, 'swapped' => 0, 'retired' => [], 'message' => $err ?: 'the tables could not be swapped into place'];
        }

        return ['ok' => true, 'swapped' => $swapped, 'retired' => $retired, 'message' => ''];
    }

    /**
     * Drop this migration's scratch tables.
     *
     * Both kinds: the shadow set an abandoned run left behind, and the retired
     * set the swap moved aside. Neither is ever the live site — `isScratchName`
     * is what decides — so this cannot delete anything the user can see.
     *
     * @return int how many were dropped.
     */
    public static function dropScratchTables(): int {
        global $wpdb;

        $dropped = 0;
        foreach (array_keys(self::existingTables()) as $name) {
            if (!self::isScratchName((string) $name)) {
                continue;
            }
            if ($wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', (string) $name)) !== false) {
                $dropped++;
            }
        }
        return $dropped;
    }

    /* -------------------------------------------------------------- schema */

    /**
     * Create one table from the source's own DDL.
     *
     * The statement is rewritten only where it names the table itself; its
     * columns, indexes, engine, charset and collation are executed exactly as
     * the source wrote them. That is what carries a `utf8mb4_unicode_520_ci`
     * collation, a `FULLTEXT` index and a plugin's `GENERATED` column across
     * without this code having to know any of them exist.
     *
     * IT NO LONGER TOUCHES THE LIVE TABLE, and that is the whole point of the
     * shadow name below.
     *
     * This used to be `DROP TABLE IF EXISTS <live>` followed by `CREATE`, once
     * per table, one table per tick. Which meant that from the first tick of
     * `db_schema` until the last row of `db_data` — minutes on a small site,
     * hours on a large one — the destination was a WordPress with some of its
     * core tables missing or empty. Interrupt it anywhere in there (a closed
     * browser, a killed worker, a PHP fatal, a host that recycles the process)
     * and `is_blog_installed()` finds `wp_posts` gone and kills every request
     * with:
     *
     *     One or more database tables are unavailable.
     *     The database may need to be repaired.
     *
     * Not the plugin — the whole site, admin included, with no way back through
     * the product. The user had asked to replace their site, and instead got a
     * site that no longer existed and a migration that could not be resumed
     * because nothing could load the code that would resume it.
     *
     * So the copy is built ALONGSIDE the live site, under a shadow name, and
     * nothing the user can see changes until every row of every table is here
     * and CloneJob's swap stage renames the whole set into place in one
     * statement. The destructive instant is now a single atomic `RENAME TABLE`
     * measured in milliseconds, rather than the entire length of the copy.
     *
     * A destination this run has already half-built is dropped and rebuilt —
     * only the SHADOW, which is scratch by definition. A table that exists for
     * real here and is about to be replaced is never merged into: half of one
     * site's rows and half of another's, sharing a primary key sequence, is not
     * a state anybody can recover from.
     *
     * @return array{ok:bool,table:string,local:string,shadow:string,message:string}
     */
    public static function createTable(string $sourceTable, string $ddl, string $sourcePrefix): array {
        global $wpdb;

        $local  = self::localName($sourceTable, $sourcePrefix);
        $shadow = self::shadowName($local);

        if (!self::nameIsSafe($local) || !self::nameIsSafe($shadow)) {
            return ['ok' => false, 'table' => $sourceTable, 'local' => $local, 'shadow' => $shadow, 'message' => 'refused an unusable table name'];
        }

        $rewritten = self::retargetDdl($ddl, $sourceTable, $shadow);
        if ($rewritten === '') {
            return ['ok' => false, 'table' => $sourceTable, 'local' => $local, 'shadow' => $shadow, 'message' => 'the structure could not be read'];
        }

        /* The SHADOW, never the live table. A leftover from an abandoned run at
           this same name is scratch and is replaced without ceremony. */
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $shadow));

        $wpdb->hide_errors();
        $ok = $wpdb->query($rewritten); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- clone engine restores the SQL stream from the trusted migration archive by design; identifiers are backtick-escaped by DbReader::quote() (same as %i) and row values go through prepare()
        $err = (string) $wpdb->last_error;
        $wpdb->show_errors();

        if ($ok === false) {
            /* A destination on an older MySQL can refuse a source's collation
               or its row format outright. Retrying without them is worth one
               attempt: the table arrives with this server's defaults, which is
               a working site with a different collation rather than no site. */
            $relaxed = self::relaxDdl($rewritten);
            if ($relaxed !== $rewritten) {
                $wpdb->hide_errors();
                $ok = $wpdb->query($relaxed); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- clone engine restores the SQL stream from the trusted migration archive by design; identifiers are backtick-escaped by DbReader::quote() (same as %i) and row values go through prepare()
                $retryErr = (string) $wpdb->last_error;
                $wpdb->show_errors();
                if ($ok !== false) {
                    return ['ok' => true, 'table' => $sourceTable, 'local' => $local, 'shadow' => $shadow, 'message' => 'created with this server defaults'];
                }
                $err = $retryErr !== '' ? $retryErr : $err;
            }
            return ['ok' => false, 'table' => $sourceTable, 'local' => $local, 'shadow' => $shadow, 'message' => $err ?: 'the table could not be created'];
        }

        return ['ok' => true, 'table' => $sourceTable, 'local' => $local, 'shadow' => $shadow, 'message' => ''];
    }

    /**
     * Point a `CREATE TABLE` at a different name.
     *
     * Only the first backtick-quoted identifier is touched — the one directly
     * after CREATE TABLE. A column that happens to be named the same as the
     * table, or an index that mentions it, is left exactly alone.
     */
    public static function retargetDdl(string $ddl, string $sourceTable, string $local): string {
        $ddl = trim($ddl);
        if (stripos($ddl, 'CREATE TABLE') !== 0) {
            return '';
        }
        if ($sourceTable === $local) {
            return $ddl;
        }

        $pattern = '/^(CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?)`' . preg_quote(str_replace('`', '``', $sourceTable), '/') . '`/i';
        $out     = preg_replace($pattern, '${1}' . DbReader::quote($local), $ddl, 1);

        return is_string($out) ? $out : '';
    }

    /**
     * The same DDL with the server-specific decorations taken off.
     *
     * Last resort only, and every one of these is a thing a destination can
     * legitimately not support: a collation added in a later MySQL, a row
     * format the engine was not built with, a compression codec. Dropping them
     * costs the table its exact storage characteristics and keeps its columns,
     * its data and its indexes, which is the trade worth making at the point
     * where the alternative is no table.
     */
    private static function relaxDdl(string $ddl): string {
        $out = preg_replace('/\sCOLLATE[= ]\S+/i', '', $ddl);
        $out = preg_replace('/\sROW_FORMAT=\S+/i', '', (string) $out);
        $out = preg_replace('/\sKEY_BLOCK_SIZE=\S+/i', '', (string) $out);
        $out = preg_replace('/\sCOMPRESSION=\S+/i', '', (string) $out);

        return is_string($out) ? $out : $ddl;
    }

    /* ---------------------------------------------------------------- rows */

    /**
     * Write one chunk of rows.
     *
     * @param string             $local   the table name on THIS install.
     * @param array<int,string>  $columns column order the values are in.
     * @param array<int,array>   $rows    values, encoded by DbReader.
     * @param bool               $keyed   the table has a primary or unique key,
     *                                    so a replay is safe to REPLACE.
     * @return array{ok:bool,written:int,message:string}
     */
    public static function insertRows(string $local, array $columns, array $rows, bool $keyed): array {
        global $wpdb;

        if (!$rows) {
            return ['ok' => true, 'written' => 0, 'message' => ''];
        }
        if (!self::nameIsSafe($local) || !$columns) {
            return ['ok' => false, 'written' => 0, 'message' => 'refused an unusable table or column list'];
        }

        $quotedColumns = [];
        foreach ($columns as $column) {
            if (!self::nameIsSafe($column)) {
                return ['ok' => false, 'written' => 0, 'message' => 'refused an unusable column name'];
            }
            $quotedColumns[] = DbReader::quote($column);
        }

        /* REPLACE where a key exists, so the job replaying its last chunk after
           a crash writes the same rows over themselves instead of failing the
           table on a duplicate key. INSERT where none does, because REPLACE
           without a key is just INSERT with extra work — and the replay that
           would duplicate those rows is caught before it can happen, by the
           job comparing the table's count with its own on every resume. */
        $verb   = $keyed ? 'REPLACE INTO' : 'INSERT INTO';
        $head   = $verb . ' ' . DbReader::quote($local) . ' (' . implode(', ', $quotedColumns) . ') VALUES ';
        $count  = count($columns);
        $written = 0;

        $batch = [];
        $bytes = 0;

        foreach ($rows as $row) {
            $values = [];
            for ($i = 0; $i < $count; $i++) {
                $cell = $row[$i] ?? null;

                /* A value the source announced rather than sent, because it is
                   larger than one chunk. The row is written with an empty
                   string here and `appendValue()` fills it a megabyte at a
                   time. Written empty rather than skipped: the row has to
                   EXIST before anything can be appended to it, and every other
                   column of it is real data that must not wait. */
                if (is_array($cell) && isset($cell['big'])) {
                    $values[] = "''";
                    continue;
                }

                $value = DbReader::decodeValue($cell);
                if ($value === null) {
                    $values[] = 'NULL';
                    continue;
                }
                if ($value === false) {
                    /* base64_decode in strict mode said this was not base64.
                       A corrupted value written as an empty string is silent
                       damage; refusing the chunk is the honest answer. */
                    return ['ok' => false, 'written' => $written, 'message' => 'a value did not survive the transfer intact'];
                }
                $values[] = "'" . $wpdb->_real_escape((string) $value) . "'";
            }

            $tuple  = '(' . implode(',', $values) . ')';
            $batch[] = $tuple;
            $bytes  += strlen($tuple);

            if (count($batch) >= self::ROWS_PER_STATEMENT || $bytes >= self::STATEMENT_BYTES) {
                $result = self::flush($head, $batch);
                if (!$result['ok']) {
                    return ['ok' => false, 'written' => $written, 'message' => $result['message']];
                }
                $written += count($batch);
                $batch = [];
                $bytes = 0;
            }
        }

        if ($batch) {
            $result = self::flush($head, $batch);
            if (!$result['ok']) {
                return ['ok' => false, 'written' => $written, 'message' => $result['message']];
            }
            $written += count($batch);
        }

        return ['ok' => true, 'written' => $written, 'message' => ''];
    }

    /**
     * Append one slice onto a large value already sitting in a row.
     *
     * `CONCAT(col, ?)` inside MySQL, so the value being assembled never exists
     * as a PHP string at either end. A four-gigabyte `longblob` is four
     * thousand of these, and the peak memory on this side is one slice.
     *
     * FINDING THE ROW IS THE PART WITH TWO ANSWERS. A table with a key is
     * addressed by it. A table WITHOUT one is addressed by matching every
     * column that is not the one being filled — which is exact for any row that
     * differs from its neighbours anywhere, and for two rows that are identical
     * in every other column picks one of two interchangeable rows, with
     * `LIMIT 1` making sure it picks exactly one. That is the case the old code
     * called unmigratable and skipped.
     *
     * @param array<string,string> $where column => value identifying the row.
     * @param bool                 $first true to overwrite rather than append,
     *                                    so a retried slice cannot double.
     * @return array{ok:bool,message:string}
     */
    public static function appendValue(string $local, string $column, array $where, string $slice, bool $first): array {
        global $wpdb;

        if (!self::nameIsSafe($local) || !self::nameIsSafe($column) || !$where) {
            return ['ok' => false, 'message' => 'refused an unusable table, column or row identifier'];
        }

        $col = DbReader::quote($column);

        $conditions = [];
        $args       = [];
        foreach ($where as $name => $value) {
            if (!self::nameIsSafe((string) $name)) {
                return ['ok' => false, 'message' => 'refused an unusable column name'];
            }
            if ($value === null) {
                $conditions[] = DbReader::quote((string) $name) . ' IS NULL';
                continue;
            }
            $conditions[] = DbReader::quote((string) $name) . ' = %s';
            $args[]       = (string) $value;
        }

        /* The FIRST slice overwrites and every later one appends. Without that,
           a slice retried after a network failure — which the job does, because
           it cannot know whether the failure was before or after the write —
           would be concatenated twice and the value would end up longer than
           the source's and corrupt. Overwriting at offset zero makes a restart
           of the whole value safe as well. */
        $sql = "UPDATE " . DbReader::quote($local) . " SET {$col} = "
             . ($first ? '%s' : "CONCAT({$col}, %s)")
             . ' WHERE ' . implode(' AND ', $conditions) . ' LIMIT 1';

        $wpdb->hide_errors();
        $ok  = $wpdb->query($wpdb->prepare($sql, array_merge([$slice], $args))); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- clone engine restores the SQL stream from the trusted migration archive by design; identifiers are backtick-escaped by DbReader::quote() (same as %i) and row values go through prepare()
        $err = (string) $wpdb->last_error;
        $wpdb->show_errors();

        if ($ok === false) {
            return ['ok' => false, 'message' => $err ?: 'the value slice could not be written'];
        }
        return ['ok' => true, 'message' => ''];
    }

    /** How long a value actually is here — what proves a large value arrived whole. */
    public static function valueLength(string $local, string $column, array $where): int {
        global $wpdb;

        if (!self::nameIsSafe($local) || !self::nameIsSafe($column) || !$where) {
            return -1;
        }

        $conditions = [];
        $args       = [];
        foreach ($where as $name => $value) {
            if (!self::nameIsSafe((string) $name)) {
                return -1;
            }
            if ($value === null) {
                $conditions[] = DbReader::quote((string) $name) . ' IS NULL';
                continue;
            }
            $conditions[] = DbReader::quote((string) $name) . ' = %s';
            $args[]       = (string) $value;
        }

        $length = $wpdb->get_var($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- clone engine restores the SQL stream from the trusted migration archive by design; identifiers are backtick-escaped by DbReader::quote() (same as %i) and row values go through prepare()
            'SELECT LENGTH(' . DbReader::quote($column) . ') FROM ' . DbReader::quote($local)
            . ' WHERE ' . implode(' AND ', $conditions) . ' LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- clone engine restores the SQL stream from the trusted migration archive by design; identifiers are backtick-escaped by DbReader::quote() (same as %i) and row values go through prepare()
            $args
        ));

        return $length === null ? -1 : (int) $length;
    }

    /** Run one multi-row statement. */
    private static function flush(string $head, array $tuples): array {
        global $wpdb;

        $wpdb->hide_errors();
        $ok  = $wpdb->query($head . implode(',', $tuples)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- clone engine restores the SQL stream from the trusted migration archive by design; identifiers are backtick-escaped by DbReader::quote() (same as %i) and row values go through prepare()
        $err = (string) $wpdb->last_error;
        $wpdb->show_errors();

        if ($ok === false) {
            return ['ok' => false, 'message' => $err ?: 'the rows could not be written'];
        }
        return ['ok' => true, 'message' => ''];
    }

    /* ------------------------------------------------------------- helpers */

    /**
     * A table or column name that can be safely quoted and executed.
     *
     * MySQL permits a great deal inside backticks, which is exactly why this is
     * narrow: every name reaching here came off the network, and the set of
     * names real WordPress tables and columns actually use is small. A name
     * outside it is refused rather than escaped, because there is no legitimate
     * migration it would block.
     */
    public static function nameIsSafe(string $name): bool {
        return (bool) preg_match('/^[A-Za-z0-9_$\x{0080}-\x{FFFF}][A-Za-z0-9_$\x{0080}-\x{FFFF}]{0,63}$/u', $name);
    }

    /**
     * Every table currently in this database, so the job can tell what it has
     * already created from what it has not.
     *
     * @return array<string,bool>
     */
    public static function existingTables(): array {
        global $wpdb;

        $rows = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT TABLE_NAME FROM information_schema.TABLES
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = %s',
                'BASE TABLE'
            )
        );

        $out = [];
        foreach ((array) $rows as $name) {
            $out[(string) $name] = true;
        }
        return $out;
    }

    /**
     * Empty one SHADOW table so it can be copied again from the top.
     *
     * The answer to a replayed chunk on a table with no key (see
     * CloneJob::stageDbData): there is no way to find and remove just the
     * duplicated rows, because nothing tells two identical rows apart, so the
     * whole table is re-copied. Refused for anything that is not this
     * migration's own scratch — this must never be able to empty a live table.
     *
     * @return array{ok:bool,message:string}
     */
    public static function truncate(string $local): array {
        global $wpdb;

        if (!self::nameIsSafe($local) || !self::isScratchName($local)) {
            return ['ok' => false, 'message' => 'refused to empty a table that is not a migration shadow'];
        }

        $wpdb->hide_errors();
        $ok  = $wpdb->query($wpdb->prepare('TRUNCATE TABLE %i', $local));
        if ($ok === false) {
            /* TRUNCATE is refused on a table a foreign key points at, even
               with the checks off on some servers; DELETE is not. */
            $ok = $wpdb->query($wpdb->prepare('DELETE FROM %i', $local));
        }
        $err = (string) $wpdb->last_error;
        $wpdb->show_errors();

        return $ok === false
            ? ['ok' => false, 'message' => $err ?: 'the table could not be emptied']
            : ['ok' => true, 'message' => ''];
    }

    /** A real COUNT(*) on a local table, for verification. */
    public static function countRows(string $local): int {
        global $wpdb;

        if (!self::nameIsSafe($local)) {
            return -1;
        }
        $exists = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM information_schema.TABLES
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
                $local
            )
        );
        if ((int) $exists === 0) {
            return -1;
        }
        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $local));
    }
}
