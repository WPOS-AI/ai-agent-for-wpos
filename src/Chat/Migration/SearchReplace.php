<?php
/**
 * Turning the source's address into this one, everywhere it is written.
 *
 * A cloned database is the source's database, which means every absolute URL in
 * it points at the site somebody just migrated away from. Left alone the
 * destination loads its images, its stylesheets, its builder assets and half
 * its internal links off the old domain — and on the day that domain is
 * switched off, which is usually why the site moved, all of it disappears at
 * once.
 *
 * WHY NOT `UPDATE ... SET col = REPLACE(col, old, new)`. It is one statement,
 * it is fast, and it destroys the site. WordPress stores structured data as PHP
 * serialized strings, and a serialized string encodes the LENGTH of every
 * string inside it:
 *
 *     a:1:{s:3:"url";s:19:"https://old-one.com";}
 *
 * Replace `old-one.com` with `a-much-longer-domain.com` and the payload now
 * says `s:19` in front of thirty-two characters. `unserialize()` returns false
 * for the whole structure — so the widget has no settings, the theme has no
 * mods, the builder page has no content. It does not error; it silently
 * evaluates to nothing, and the page renders blank. This is the single most
 * common way a hand-run WordPress migration destroys a site.
 *
 * So every value is UNSERIALIZED, walked as a structure, replaced at the
 * leaves, and RESERIALIZED — which recomputes every length from what is
 * actually there. A value that is not serialized is replaced as a plain string,
 * where no length is encoded and no such problem exists.
 *
 * THREE SPELLINGS OF THE SAME URL, because a site writes its own address three
 * ways and a replacement that knew only the first leaves the other two behind:
 *
 *     https://old.com          plain — post_content, ordinary meta
 *     https:\/\/old.com        JSON-escaped — how Elementor stores every URL in
 *                              `_elementor_data`, and how most builders do
 *     https%3A%2F%2Fold.com    percent-encoded — redirect targets, share links
 *
 * WHAT IS WALKED IS EVERY TEXT COLUMN OF EVERY TABLE, discovered from
 * `information_schema`. Not a list of tables known to hold URLs — the reason
 * this stage exists is that a plugin nobody here has heard of stores its
 * settings in its own table, and a curated list is exactly the thing that
 * leaves that plugin pointing at a dead domain.
 *
 * @package WPOS
 */

namespace WPOS\Chat\Migration;

if (!defined('ABSPATH')) {
    exit;
}

class SearchReplace {

    /** Rows examined per pass. A ceiling on the REQUEST — the cursor carries a
     *  table of any size across as many passes as it needs. */
    const CHUNK_ROWS = 1000;

    /** And a ceiling on the BYTES a pass holds, which is the one that actually
     *  runs out. A thousand `_elementor_data` rows at a few megabytes each is
     *  gigabytes in PHP before a single one is rewritten — and `apply()` holds
     *  the unserialized copy and the rewritten copy beside the original. The
     *  row limit shrinks to whatever fits this; one row always goes, however
     *  large, because a pass that takes nothing never finishes. */
    const CHUNK_BYTES = 8388608; // 8 MB

    /** Column types that are measured before a pass reads them. The small
     *  types cannot add up to anything that matters in a thousand rows. */
    private const LARGE_TYPES = [
        'text', 'mediumtext', 'longtext', 'blob', 'mediumblob', 'longblob', 'json',
    ];

    /** `@@max_allowed_packet`, read once per request. */
    private static $packet = null;

    /** Column types that can hold a URL. `blob` and its relatives are IN, and
     *  that is deliberate: several plugins declare a `longblob` and then store
     *  a perfectly ordinary serialized PHP array in it, so skipping binary
     *  types leaves those pointing at the source for ever. A value in one that
     *  really is binary is left alone by the guard in `apply()`. */
    private static function textTypes(): array {
        return [
            'char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext',
            'binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob',
            'json',
        ];
    }

    /**
     * The columns in one table worth rewriting, and the key to page by.
     *
     * @return array{key:array<int,string>, columns:array<int,string>}
     */
    public static function targets(string $table): array {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s
                  ORDER BY ORDINAL_POSITION ASC',
                $table
            ),
            ARRAY_A
        );

        $types   = self::textTypes();
        $columns = [];
        foreach ((array) $rows as $row) {
            if (in_array(strtolower((string) $row['DATA_TYPE']), $types, true)) {
                $columns[] = (string) $row['COLUMN_NAME'];
            }
        }

        return ['key' => self::localCursorKey($table), 'columns' => $columns];
    }

    /**
     * One pass over one table.
     *
     * Rows are read by key, examined in PHP, and written back one at a time —
     * only the ones that actually changed. A table where nothing mentions the
     * old domain costs one SELECT per chunk and no writes at all, which is what
     * makes running this over every table in the database affordable.
     *
     * `failed` counts rows whose rewrite the database REFUSED. They used to be
     * dropped on the floor — `changed` simply did not go up — so a table whose
     * every UPDATE failed reported a clean pass and the site kept pointing at
     * the source. The caller treats a non-zero count as an error; `message`
     * carries the first reason.
     *
     * @param  array|null $after cursor from the previous pass.
     * @return array{ok:bool,examined:int,changed:int,failed:int,cursor:?array,done:bool,message:string}
     */
    public static function pass(string $table, array $pairs, $after = null, int $limit = 0): array {
        global $wpdb;

        if (!DbWriter::nameIsSafe($table)) {
            return ['ok' => false, 'examined' => 0, 'changed' => 0, 'failed' => 0, 'cursor' => null, 'done' => true, 'message' => 'refused an unusable table name'];
        }

        $target = self::targets($table);
        $key    = $target['key'];
        $columns = $target['columns'];

        if (!$columns) {
            /* Nothing in this table can hold a URL. */
            return ['ok' => true, 'examined' => 0, 'changed' => 0, 'failed' => 0, 'cursor' => null, 'done' => true, 'message' => ''];
        }

        /* A table with no unique key is NOT skipped. It used to be, on the
           grounds that a row cannot be addressed without one — but the rows are
           right here, every value in hand, so the row can be addressed by
           matching ALL of its columns and updating `LIMIT 1`. Two rows
           identical in every column are interchangeable, so updating either is
           correct; a row differing anywhere is matched exactly.
           `keyless` is what switches that on. */
        $keyless = empty($key);

        $limit  = $limit > 0 ? min($limit, self::CHUNK_ROWS) : self::CHUNK_ROWS;
        $quoted = DbReader::quote($table);

        /* A keyless table is read WHOLE-ROW: every column comes back, because
           every column is then needed to address the row again in the UPDATE.
           A keyed one only needs its key and the columns that can hold a URL. */
        $types    = DbReader::columnTypes($table);
        $all      = array_keys($types);
        $fetch    = $keyless ? $all : array_values(array_unique(array_merge($key, $columns)));

        /* Order by the key when there is one; otherwise by every column MySQL
           can sort WITHOUT a length prefix — a `longtext` cannot be an ORDER BY
           term, and asking makes the statement fail rather than merely sort
           oddly. */
        $orderCols = $key;
        if ($keyless) {
            $orderCols = [];
            foreach ($types as $column => $type) {
                if (!in_array($type, ['text', 'mediumtext', 'longtext', 'tinytext', 'blob', 'mediumblob', 'longblob', 'tinyblob', 'json', 'geometry'], true)) {
                    $orderCols[] = $column;
                }
            }
        }

        $select = [];
        foreach ($fetch as $column) {
            $select[] = DbReader::quote($column);
        }
        $order = [];
        foreach ($orderCols as $column) {
            $order[] = DbReader::quote($column) . ' ASC';
        }

        $where = '';
        if (!$keyless && is_array($after) && $after) {
            $names   = [];
            $holders = [];
            $values  = [];
            foreach ($key as $column) {
                $names[]   = DbReader::quote($column);
                $holders[] = '%s';
                $values[]  = isset($after[$column]) ? (string) $after[$column] : '';
            }
            $where = $wpdb->prepare(
                ' WHERE (' . implode(', ', $names) . ') > (' . implode(', ', $holders) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- identifiers come from the table's own schema, backtick-escaped by DbReader::quote() exactly as %i does; every value goes through prepare()
                $values
            );
        }

        /* A keyless table pages by OFFSET, carried in the cursor under a name
           no column can have. Rewriting a row does not change what it sorts by
           in any way that reorders it — the URL columns are part of the sort,
           but a rewritten row sorts no earlier than it did — so walking forward
           by offset visits every row exactly once. */
        $offset = $keyless && is_array($after) ? max(0, (int) ($after['__offset'] ?? 0)) : 0;
        $orderClause = $order ? ' ORDER BY ' . implode(', ', $order) : '';

        /* HOW MANY ROWS FIT, asked before any of them is read. Only for a table
           with a column that can be large — `LENGTH()` over the same window
           the read below will use, which the server answers without sending
           the values themselves. A probe that fails is not a reason to stop:
           the pass falls back to the row limit, which is what it always did. */
        $take    = $limit;
        $probed  = null;
        $lengths = [];
        foreach ($columns as $column) {
            if (in_array((string) ($types[$column] ?? ''), self::LARGE_TYPES, true)) {
                $lengths[] = 'COALESCE(LENGTH(' . DbReader::quote($column) . '), 0)';
            }
        }
        if ($lengths) {
            $probeTail = $keyless ? ' LIMIT ' . (int) $limit . ' OFFSET ' . $offset : ' LIMIT ' . (int) $limit;
            $sizes     = $wpdb->get_col('SELECT ' . implode(' + ', $lengths) . " FROM {$quoted}{$where}{$orderClause}{$probeTail}"); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- identifiers come from the table's own schema, backtick-escaped by DbReader::quote() exactly as %i does; every value goes through prepare()
            if (is_array($sizes)) {
                $probed = count($sizes);
                $take   = max(1, self::fitRowsToBudget($sizes, self::CHUNK_BYTES));
            }
        }

        $tail = $keyless ? ' LIMIT ' . (int) $take . ' OFFSET ' . $offset : ' LIMIT ' . (int) $take;

        $sql  = 'SELECT ' . implode(', ', $select) . " FROM {$quoted}{$where}{$orderClause}{$tail}";
        $rows = $wpdb->get_results($sql, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- identifiers come from the table's own schema, backtick-escaped by DbReader::quote() exactly as %i does; every value goes through prepare()

        if (!is_array($rows)) {
            return ['ok' => false, 'examined' => 0, 'changed' => 0, 'failed' => 0, 'cursor' => $after, 'done' => false, 'message' => (string) $wpdb->last_error ?: 'the table could not be read'];
        }

        $examined = 0;
        $changed  = 0;
        $failed   = 0;
        $problem  = '';
        $packet   = self::maxPacket();
        $cursor   = is_array($after) ? $after : null;

        foreach ($rows as $row) {
            $examined++;

            if ($keyless) {
                $cursor = ['__offset' => $offset + $examined];
            } else {
                $cursor = [];
                foreach ($key as $column) {
                    $cursor[$column] = isset($row[$column]) ? (string) $row[$column] : '';
                }
            }

            $updates = [];
            foreach ($columns as $column) {
                if (!array_key_exists($column, $row) || $row[$column] === null) {
                    continue;
                }
                $original = (string) $row[$column];
                if ($original === '' || !self::mentions($original, $pairs)) {
                    continue;
                }
                $rewritten = self::apply($original, $pairs);
                if ($rewritten !== $original) {
                    $updates[$column] = $rewritten;
                }
            }

            if (!$updates) {
                continue;
            }

            $set  = [];
            $args = [];
            foreach ($updates as $column => $value) {
                $set[]  = DbReader::quote($column) . ' = %s';
                $args[] = $value;
            }
            /* A keyed row is addressed by its key. A KEYLESS one is addressed
               by every column it has, as they were BEFORE this rewrite — which
               identifies it exactly unless another row is identical in all of
               them, in which case either will do. `LIMIT 1` below is what makes
               that a promise rather than a hope. */
            $conditions = [];
            if ($keyless) {
                foreach ($fetch as $column) {
                    if (!array_key_exists($column, $row) || $row[$column] === null) {
                        $conditions[] = DbReader::quote($column) . ' IS NULL';
                        continue;
                    }
                    $conditions[] = DbReader::quote($column) . ' = %s';
                    $args[]       = (string) $row[$column];
                }
            } else {
                foreach ($key as $column) {
                    $conditions[] = DbReader::quote($column) . ' = %s';
                    $args[]       = $cursor[$column];
                }
            }

            /* A STATEMENT THE SERVER WILL NOT ACCEPT, said before it is sent.
               Past `max_allowed_packet` MySQL drops the connection rather than
               answering, and what reached this code was a bare `false` — the
               row stayed on the source's address and nothing said so. It is
               counted as a failure with a reason a person can act on. */
            if (!self::statementFits($args, $packet)) {
                $failed++;
                if ($problem === '') {
                    $problem = sprintf(
                        'a row in %s is too large to rewrite in one statement (%d bytes; this database accepts %d)',
                        $table,
                        array_sum(array_map('strlen', $args)),
                        $packet
                    );
                }
                continue;
            }

            $ok = $wpdb->query($wpdb->prepare(
                "UPDATE {$quoted} SET " . implode(', ', $set) . ' WHERE ' . implode(' AND ', $conditions) . ' LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- identifiers come from the table's own schema, backtick-escaped by DbReader::quote() exactly as %i does; every value goes through prepare()
                $args
            ));
            if ($ok !== false) {
                $changed++;
            } else {
                $failed++;
                if ($problem === '') {
                    $problem = (string) $wpdb->last_error ?: 'the database refused the update';
                }
            }
        }

        /* Done when this read reached the end of the table: fewer rows than it
           asked for, or — when the probe shrank the ask — the probe itself
           having seen the end and every row it saw having been taken. */
        $done = count($rows) < $take || ($probed !== null && $probed < $limit && $take >= $probed);

        return [
            'ok'       => true,
            'examined' => $examined,
            'changed'  => $changed,
            'failed'   => $failed,
            'cursor'   => $cursor,
            'done'     => $done,
            'message'  => $problem,
        ];
    }

    /**
     * How many of these rows fit the byte budget, in order.
     *
     * At least one whenever there is one: a single row larger than the whole
     * budget still has to be rewritten by somebody, and a pass that took
     * nothing would be asked the same question for ever.
     *
     * @param array<int,int|string> $lengths bytes per row, in read order.
     */
    public static function fitRowsToBudget(array $lengths, int $budget): int {
        $taken = 0;
        $bytes = 0;
        foreach ($lengths as $length) {
            $bytes += max(0, (int) $length);
            if ($taken > 0 && $bytes > $budget) {
                break;
            }
            $taken++;
        }
        return $taken;
    }

    /**
     * Will an UPDATE carrying these values fit in one packet?
     *
     * Measured as the server will receive it: every value escaped — each quote,
     * backslash, NUL, CR, LF and ^Z costs a second byte — plus room for the
     * statement around it. `$packet` of zero means the limit is unknown, and an
     * unknown limit is not a reason to refuse.
     *
     * @param array<int,string> $values
     */
    public static function statementFits(array $values, int $packet, int $overhead = 4096): bool {
        if ($packet <= 0) {
            return true;
        }
        $bytes = $overhead;
        foreach ($values as $value) {
            $value  = (string) $value;
            $bytes += strlen($value) + (int) preg_match_all('/[\x00\x1a\n\r\'"\\\\]/', $value);
            if ($bytes > $packet) {
                return false;
            }
        }
        return true;
    }

    /** This server's `max_allowed_packet`, or 0 when it will not say. */
    private static function maxPacket(): int {
        global $wpdb;

        if (self::$packet === null) {
            self::$packet = max(0, (int) $wpdb->get_var('SELECT @@max_allowed_packet'));
        }
        return self::$packet;
    }

    /**
     * A cheap "is this worth unserializing?" test.
     *
     * The replacement below is recursive and allocates; running it on every
     * value of every text column of every table would be the slowest thing this
     * migration does, and on almost all of them it would change nothing. A
     * substring search first means the expensive path is only taken by values
     * that genuinely mention the source.
     */
    private static function mentions(string $value, array $pairs): bool {
        foreach ($pairs as $pair) {
            if ($pair[0] !== '' && strpos($value, $pair[0]) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Replace inside one value, whatever shape it is in.
     *
     * @param string $value
     * @param array<int,array{0:string,1:string}> $pairs from → to, already expanded
     *                                                   into every encoding.
     */
    public static function apply(string $value, array $pairs): string {
        /* Serialized? Then it must be rebuilt, not edited — see the class note.
           `is_serialized` is WordPress's own test and is deliberately strict;
           a value it says no to is one where a plain replacement is safe. */
        if (is_serialized($value, true)) {
            $data = @unserialize($value, self::UNSERIALIZE_OPTIONS);
            if ($data !== false || $value === 'b:0;') {
                $replaced = self::walk($data, $pairs);
                $out      = @serialize($replaced);
                if (is_string($out)) {
                    return $out;
                }
            }
            /* Unserializable — a value that was ALREADY broken before this
               migration touched it, or one holding a class this install does
               not have. Editing it as a string would only break it further, so
               it is left exactly as it is. */
            return $value;
        }

        /* Not valid UTF-8 and not serialized: real binary — an image thumbnail
           in a blob, a compressed payload. A byte sequence that happens to
           contain the source domain is a coincidence, and rewriting it corrupts
           the file. */
        if (preg_match('//u', $value) !== 1) {
            return $value;
        }

        return self::plain($value, $pairs);
    }

    /**
     * Walk a decoded structure and replace at the leaves.
     *
     * Objects are rebuilt property by property rather than serialized whole,
     * because an object of a class this install does not have comes back as
     * `__PHP_Incomplete_Class` — whose properties are readable, and whose
     * original class name must survive the round trip.
     */
    /**
     * The values come from another site. No class is instantiated from them
     * (object injection): every object except stdClass becomes
     * __PHP_Incomplete_Class, which keeps its class name and properties and
     * serializes back byte-for-byte, so walk() can still rewrite its strings.
     */
    private const UNSERIALIZE_OPTIONS = ['allowed_classes' => ['stdClass']];

    private static function walk($value, array $pairs) {
        if (is_string($value)) {
            /* A string INSIDE a structure can itself be serialized — WordPress
               does exactly this in `wp_options` where a value is a serialized
               array of serialized arrays. Recursing through `apply` rather than
               replacing here is what carries that case. */
            return self::apply($value, $pairs);
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[is_string($k) ? self::plain($k, $pairs) : $k] = self::walk($v, $pairs);
            }
            return $out;
        }
        if (is_object($value)) {
            /* Cloned rather than mutated: the original may be referenced
               elsewhere in the same structure, and PHP objects are handles. */
            $clone = clone $value;
            try {
                foreach (get_object_vars($clone) as $property => $v) {
                    if ($property === '__PHP_Incomplete_Class_Name') {
                        continue;
                    }
                    $clone->$property = self::walk($v, $pairs);
                }
            } catch (\Error $e) {
                /* A PHP that refuses writes to an incomplete object: keep the
                   object exactly as it came. */
                return $value;
            }
            return $clone;
        }
        return $value;
    }

    /**
     * Straight string replacement, all pairs, longest `from` first.
     *
     * NOT `str_replace`, and the difference is a domain nobody asked to move.
     * `old.example` is a prefix of `old.example.net`, which is a DIFFERENT SITE
     * — very often the source's own CDN, its staging host, or a partner's — and
     * a plain replacement rewrites it too, silently pointing every link to that
     * host at a subdomain of the destination that does not exist. The migration
     * reports success and a set of outbound links quietly 404s.
     *
     * So a match only counts when what follows it cannot be more of the same
     * hostname or path segment. `https://old.example/page` matches (`/` ends
     * it), `https://old.example"` matches, `https://old.example` at the end of a
     * value matches; `https://old.example.net` does not, and neither does
     * `https://old.example-cdn.com`.
     *
     * ONE PASS OVER THE VALUE, ALL PAIRS AT ONCE. It used to apply the pairs
     * one after another, each over the output of the last — and a site moved
     * into a subdirectory of its own host is where that breaks: `https://host`
     * becomes `https://host/sub`, and then the scheme-relative pair `//host` →
     * `//host/sub` finds `//host` again INSIDE what it just wrote and makes it
     * `https://host/sub/sub`. Every internal link on the site, one directory
     * too deep. Scanning once means replaced text is never looked at again.
     *
     * And IDEMPOTENT, because this does run twice over the same row: a pass
     * interrupted after its UPDATEs and before its cursor was saved replays the
     * chunk. An occurrence that already reads as the replacement — `from` where
     * `to` is `from` plus more, followed by the rest of `to` — is left alone.
     */
    private static function plain(string $value, array $pairs): string {
        $matches = self::occurrences($value, $pairs);

        /* null is a regex failure — a pathological backtrack on a very large
           builder payload. Keeping the original is the safe half of that
           trade: a link left pointing home is recoverable, a blanked value is
           not. */
        if (!$matches) {
            return $value;
        }

        $out = '';
        $at  = 0;
        foreach ($matches as [$offset, $from, $to]) {
            $out .= substr($value, $at, $offset - $at) . $to;
            $at   = $offset + strlen($from);
        }
        return $out . substr($value, $at);
    }

    /**
     * How many places in this value still name the source.
     *
     * The same matcher the rewrite uses, so "still mentions the old site" means
     * exactly "the rewrite would change this" — a destination that is a
     * subdirectory of the source's own host is full of the source's hostname,
     * correctly, and a plain substring count would call every one of them a
     * miss. Verification asks this after the rewrite has run.
     */
    public static function countUnrewritten(string $value, array $pairs): int {
        if ($value === '' || !self::mentions($value, $pairs)) {
            return 0;
        }
        if (is_serialized($value, true)) {
            $data = @unserialize($value, self::UNSERIALIZE_OPTIONS);
            if ($data !== false) {
                return self::countIn($data, $pairs);
            }
        }
        return count((array) self::occurrences($value, $pairs));
    }

    private static function countIn($value, array $pairs): int {
        if (is_string($value)) {
            return self::countUnrewritten($value, $pairs);
        }
        $n = 0;
        if (is_array($value) || is_object($value)) {
            foreach ((is_object($value) ? get_object_vars($value) : $value) as $k => $v) {
                $n += (is_string($k) ? count((array) self::occurrences($k, $pairs)) : 0) + self::countIn($v, $pairs);
            }
        }
        return $n;
    }

    /**
     * Every place in `$value` a pair applies, left to right, none overlapping.
     *
     * Longest `from` first in the alternation, so at any one position the most
     * specific rule wins — `https://old.com/wp` before `https://old.com`.
     *
     * @return array<int,array{0:int,1:string,2:string}>|null offset, from, to;
     *         null when the pattern could not be run.
     */
    private static function occurrences(string $value, array $pairs): ?array {
        $map = [];
        foreach ($pairs as $pair) {
            $from = (string) $pair[0];
            if ($from === '' || isset($map[$from]) || strpos($value, $from) === false) {
                continue;
            }
            $map[$from] = (string) $pair[1];
        }
        if (!$map) {
            return [];
        }

        $froms = array_keys($map);
        usort($froms, static function ($a, $b) {
            return strlen((string) $b) - strlen((string) $a);
        });
        $pattern = '#(?:' . implode('|', array_map(static function ($f) {
            return preg_quote((string) $f, '#');
        }, $froms)) . ')(?![A-Za-z0-9._-])#';

        $out = [];
        $at  = 0;
        $len = strlen($value);
        while ($at <= $len) {
            $found = preg_match($pattern, $value, $m, PREG_OFFSET_CAPTURE, $at);
            if ($found === false) {
                return null;
            }
            if ($found === 0) {
                break;
            }
            $from   = (string) $m[0][0];
            $offset = (int) $m[0][1];
            $to     = $map[$from];

            if (self::alreadyRewritten($value, $offset, $from, $to)) {
                /* Past the whole of what is already there, so no shorter rule
                   gets a second look inside it either. */
                $at = $offset + strlen($to);
                continue;
            }

            $out[] = [$offset, $from, $to];
            $at    = $offset + strlen($from);
        }
        return $out;
    }

    /**
     * Is this occurrence of `from` the start of `to`, already written?
     *
     * Only possible when `to` extends `from` — a site moved to `/sub` on its
     * own host. The character after `to` has to end it the way a match must end,
     * so `https://host/subscribe` on the source is still rewritten (to
     * `https://host/sub/subscribe`) while `https://host/sub/page` is not
     * rewritten a second time.
     */
    private static function alreadyRewritten(string $value, int $offset, string $from, string $to): bool {
        $toLen = strlen($to);
        if ($toLen <= strlen($from) || strncmp($to, $from, strlen($from)) !== 0) {
            return false;
        }
        if (substr($value, $offset, $toLen) !== $to) {
            return false;
        }
        $next = substr($value, $offset + $toLen, 1);
        return $next === '' || preg_match('/[A-Za-z0-9._-]/', $next) !== 1;
    }

    /**
     * Every spelling of every replacement, in the order they must be applied.
     *
     * Ordered longest-`from`-first, which is what stops a shorter rule eating
     * the prefix of a longer one: replacing `old.com` before
     * `https://old.com` would leave `https://new.com` unreachable by the second
     * rule and produce `https://new.com` twice over in mixed content.
     *
     * @param  array<int,array{0:string,1:string}> $replacements raw from → to.
     * @return array<int,array{0:string,1:string}>
     */
    public static function pairs(array $replacements): array {
        $out = [];

        foreach ($replacements as $pair) {
            $from = (string) $pair[0];
            $to   = (string) $pair[1];
            if ($from === '' || $from === $to) {
                continue;
            }

            $out[] = [$from, $to];
            /* JSON-escaped: how a builder writes a URL inside a JSON payload
               that is itself stored in a text column. */
            $out[] = [str_replace('/', '\\/', $from), str_replace('/', '\\/', $to)];
            /* Percent-encoded, both cases — a redirect plugin writes `%2F`, a
               share link writes `%2f`, and the two are the same URL. */
            $out[] = [rawurlencode($from), rawurlencode($to)];
            $out[] = [strtolower(rawurlencode($from)), rawurlencode($to)];
        }

        /* Deduplicate while keeping the first occurrence of each `from`. */
        $seen  = [];
        $final = [];
        foreach ($out as $pair) {
            if ($pair[0] === '' || $pair[0] === $pair[1] || isset($seen[$pair[0]])) {
                continue;
            }
            $seen[$pair[0]] = true;
            $final[] = $pair;
        }

        usort($final, static function ($a, $b) {
            return strlen($b[0]) - strlen($a[0]);
        });

        return $final;
    }

    /**
     * The replacements a clone of `$sourceUrl` onto this site needs.
     *
     * Both the URL and the DISK PATH, because a site's absolute filesystem
     * path is written into the database as well: an optimiser caches
     * `/home/oldsite/public_html/wp-content/...`, a builder records where it
     * wrote a generated stylesheet, a log names the file it was reading. Left
     * alone those point at a directory that does not exist here.
     *
     * The scheme-relative form (`//old.com`) is included as its own pair
     * because plenty of themes write it that way to stay protocol-agnostic.
     *
     * EVERY ADDRESS THE SOURCE ANSWERED TO, not only the one it reported. The
     * source says `home`; its `siteurl` can differ (WordPress in a
     * subdirectory, where every upload URL is under the `siteurl` and not the
     * home), its content is written with and without `www.` depending on who
     * pasted the link, and with `http` from before it had a certificate. Each
     * of those is a way the destination kept loading from the old server.
     *
     * @param string $sourceUrl     the source's home.
     * @param string $destUrl       this site's home.
     * @param string $sourcePath    the source's ABSPATH.
     * @param string $sourceSiteUrl the source's `siteurl`, when it is not its home.
     * @param string $destSiteUrl   this site's `siteurl`; defaults to `$destUrl`.
     * @return array<int,array{0:string,1:string}>
     */
    public static function forClone(string $sourceUrl, string $destUrl, string $sourcePath = '', string $sourceSiteUrl = '', string $destSiteUrl = ''): array {
        $sourceUrl     = rtrim(trim($sourceUrl), '/');
        $destUrl       = rtrim(trim($destUrl), '/');
        $sourceSiteUrl = rtrim(trim($sourceSiteUrl), '/');
        $destSiteUrl   = rtrim(trim($destSiteUrl), '/');

        $replacements = [];

        /* The home first: where the siteurl and the home produce the same
           `from` (a variant of one equal to a variant of the other), the home's
           destination is the one a visitor's link means, and `pairs()` keeps
           the first. The longer `from` still wins at any given position —
           that is decided by length when the value is scanned, not here. */
        $addresses = [[$sourceUrl, $destUrl]];
        if ($sourceSiteUrl !== '' && $sourceSiteUrl !== $sourceUrl) {
            $addresses[] = [$sourceSiteUrl, $destSiteUrl !== '' ? $destSiteUrl : $destUrl];
        }

        foreach ($addresses as [$from, $to]) {
            if ($from === '' || $to === '' || $from === $to) {
                continue;
            }
            foreach (self::addressPairs($from, $to) as $pair) {
                $replacements[] = $pair;
            }
        }

        $sourcePath = rtrim(str_replace('\\', '/', trim($sourcePath)), '/');
        $destPath   = rtrim(str_replace('\\', '/', (string) ABSPATH), '/');
        if ($sourcePath !== '' && $sourcePath !== $destPath) {
            $replacements[] = [$sourcePath, $destPath];
        }

        return self::pairs($replacements);
    }

    /**
     * The replacements for a clone job, from what the job recorded.
     *
     * One place that knows which fields of a job describe the two sites, so
     * the database rewrite, the snippet re-key and verification all move the
     * same addresses. The destination is the address captured BEFORE the
     * source's options landed (`dest_url`), not `home_url()`, which during
     * parts of a clone answers with the source's.
     */
    public static function forJob(array $job): array {
        $source = (array) ($job['source'] ?? []);

        $dest = rtrim((string) ($job['dest_url'] ?? ''), '/');
        if ($dest === '') {
            $dest = rtrim((string) home_url(), '/');
        }
        $destSite = function_exists('site_url') ? rtrim((string) site_url(), '/') : '';
        /* A destination whose siteurl is on another host than its home is
           not one this can reason about from here; the home is used for both. */
        if ($destSite === '' || wp_parse_url($destSite, PHP_URL_HOST) !== wp_parse_url($dest, PHP_URL_HOST)) {
            $destSite = $dest;
        }

        return self::forClone(
            (string) ($source['site_url'] ?? ''),
            $dest,
            (string) ($source['abspath'] ?? ''),
            (string) ($source['siteurl'] ?? ''),
            $destSite
        );
    }

    /**
     * Every spelling of one source address, each pointing at one destination.
     *
     * Both schemes, with and without `www.`, and scheme-relative — the forms a
     * site's own content actually uses for its own address. The destination
     * is always written with ITS scheme: an `http://` link to the old site is
     * a link to this one now, and this one says what scheme it serves.
     *
     * `www.` is only toggled for a real domain. `localhost`, a bare IP and a
     * single-label intranet name have no `www.` twin, and inventing one would
     * only add a rule that never matches.
     *
     * @return array<int,array{0:string,1:string}>
     */
    public static function addressPairs(string $sourceUrl, string $destUrl): array {
        $source = self::splitUrl($sourceUrl);
        $dest   = self::splitUrl($destUrl);
        if ($source === null || $dest === null) {
            /* Not a URL this can take apart; the literal replacement is still
               right, and is what this always did. */
            return $sourceUrl !== '' && $sourceUrl !== $destUrl ? [[$sourceUrl, $destUrl]] : [];
        }

        $hosts = [$source['host']];
        if (self::hasWwwTwin($source['host'])) {
            $hosts[] = strpos($source['host'], 'www.') === 0 ? substr($source['host'], 4) : 'www.' . $source['host'];
        }

        $destRelative = '//' . $dest['host'] . $dest['rest'];
        $out = [];
        foreach ($hosts as $host) {
            foreach (['https', 'http'] as $scheme) {
                $out[] = [$scheme . '://' . $host . $source['rest'], $destUrl];
            }
            $out[] = ['//' . $host . $source['rest'], $destRelative];
        }
        return $out;
    }

    /** @return array{scheme:string,host:string,rest:string}|null */
    private static function splitUrl(string $url): ?array {
        if (!preg_match('#^(https?)://([^/?\#]+)(.*)$#i', $url, $m)) {
            return null;
        }
        return ['scheme' => strtolower($m[1]), 'host' => $m[2], 'rest' => rtrim($m[3], '/')];
    }

    private static function hasWwwTwin(string $host): bool {
        $bare = preg_replace('/:\d+$/', '', $host);
        if (!is_string($bare) || strpos($bare, '.') === false || filter_var($bare, FILTER_VALIDATE_IP)) {
            return false;
        }
        /* `www.example.com` has `example.com`; `example.com` has
           `www.example.com`. A deeper subdomain — `shop.example.com` — has no
           such twin that anybody links to. */
        return strpos($bare, 'www.') === 0 || substr_count($bare, '.') === 1;
    }

    /**
     * The key to page a LOCAL table by. Same rule as DbReader::cursorKey, asked
     * of this database rather than the source's.
     *
     * @return array<int,string>
     */
    private static function localCursorKey(string $table): array {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT s.INDEX_NAME, s.SEQ_IN_INDEX, s.COLUMN_NAME, s.NON_UNIQUE, c.IS_NULLABLE
                   FROM information_schema.STATISTICS s
                   JOIN information_schema.COLUMNS c
                     ON c.TABLE_SCHEMA = s.TABLE_SCHEMA
                    AND c.TABLE_NAME   = s.TABLE_NAME
                    AND c.COLUMN_NAME  = s.COLUMN_NAME
                  WHERE s.TABLE_SCHEMA = DATABASE() AND s.TABLE_NAME = %s
                  ORDER BY s.INDEX_NAME ASC, s.SEQ_IN_INDEX ASC',
                $table
            ),
            ARRAY_A
        );

        $indexes = [];
        foreach ((array) $rows as $row) {
            if ((int) $row['NON_UNIQUE'] === 1) {
                continue;
            }
            $name = (string) $row['INDEX_NAME'];
            if (!isset($indexes[$name])) {
                $indexes[$name] = ['columns' => [], 'nullable' => false];
            }
            $indexes[$name]['columns'][] = (string) $row['COLUMN_NAME'];
            if (strtoupper((string) $row['IS_NULLABLE']) === 'YES') {
                $indexes[$name]['nullable'] = true;
            }
        }

        if (isset($indexes['PRIMARY']) && !$indexes['PRIMARY']['nullable']) {
            return $indexes['PRIMARY']['columns'];
        }
        foreach ($indexes as $name => $index) {
            if ($name === 'PRIMARY' || $index['nullable']) {
                continue;
            }
            return $index['columns'];
        }
        return [];
    }
}
