<?php
/**
 * Reading the source database as a database — schema first, then rows, in
 * chunks that resume.
 *
 * The migration this replaces asked WordPress what it had: `WP_Query` for
 * posts, `get_option` for settings, `get_terms` for taxonomies. Everything
 * WordPress does not have an API for — a plugin's own tables, a shop's orders,
 * a queue's backlog — was invisible, and everything it does have an API for
 * came back as objects that then had to be written again through another API
 * on the other side. Two translations, and a site's data is only ever as
 * complete as the vocabulary of whoever wrote them.
 *
 * This reads MySQL instead. `SHOW CREATE TABLE` for the structure — which
 * carries the columns, the types, the indexes, the keys, the engine, the
 * charset and the collation in one string that the destination can execute
 * verbatim — and then the rows, ordered by a key so a chunk can say where it
 * stopped.
 *
 * KEYSET, NOT OFFSET, and on a big table it is the difference between a
 * migration and a timeout. `LIMIT 2000 OFFSET 900000` makes MySQL walk and
 * discard nine hundred thousand rows to hand back two thousand; the cost of
 * page N grows with N, so the last page of a million-row `wp_postmeta` is the
 * most expensive query in the whole run. `WHERE (meta_id) > (898000) LIMIT
 * 2000` is an index seek — the same cost on the last page as the first.
 *
 * The cursor is the primary key, or a unique key when there is no primary, and
 * it is the resume point: a chunk that arrives records its last key in the
 * job, so an interrupted table restarts at the row after the last one that
 * landed rather than at the top. Tables with neither key fall back to OFFSET
 * and are the one place the old cost returns — they are also, by construction,
 * tables no plugin author expected to be large.
 *
 * BINARY IS NOT TEXT. A `longblob` of a serialized object, a `varbinary` hash,
 * a `post_content` holding a stray invalid byte: none of it survives being
 * JSON-encoded, and json_encode() answers a whole chunk containing one such
 * value with `false` — a silently empty page rather than an error. So each
 * value is tagged: valid UTF-8 without null bytes travels as a plain string,
 * and anything else travels base64 in a wrapper the writer unwraps.
 *
 * @package WPOS
 */

namespace WPOS\Chat\Migration;

if (!defined('ABSPATH')) {
    exit;
}

class DbReader {

    /** Rows in one chunk. A ceiling on the REQUEST, never on the table: the
     *  cursor below is what carries a million-row table across, one of these
     *  at a time, for as many as it takes. */
    const CHUNK_ROWS = 2000;

    /** And a byte budget for the same chunk, because rows are not the thing
     *  that runs a process out of memory. One `wp_postmeta` row holding a
     *  builder's page layout is a megabyte on its own, so two thousand of them
     *  is two gigabytes — the row count alone would promise a chunk size it
     *  could not keep. Whichever ceiling is reached first ends the chunk. */
    const CHUNK_BYTES = 4194304; // 4 MB

    /** The largest value carried INLINE, inside its chunk.
     *
     *  There is no ceiling on a value any more, only on how much of one travels
     *  at a time. Anything past this is announced rather than sent — the chunk
     *  carries its column, its length and how to find its row, and the value
     *  itself is then fetched in slices by `slice()` below and appended into
     *  the destination column a megabyte at a time.
     *
     *  This used to be a 32 MB SKIP: a row holding a bigger value was dropped
     *  and named. That is a migration knowingly losing site data — a plugin
     *  that keeps a generated PDF, an image cache or a serialized report in a
     *  `longblob` simply lost it — and no amount of naming it in a summary
     *  makes that acceptable. A `longblob` holds four gigabytes; all four of
     *  them now cross. */
    const INLINE_MAX_BYTES = 2097152; // 2 MB

    /** One slice of a large value. Sized so the UPDATE that appends it on the
     *  other side stays far under the smallest `max_allowed_packet` worth
     *  designing for, since the slice is base64'd on the wire and escaped
     *  again into the statement. */
    const SLICE_BYTES = 1048576; // 1 MB

    /* -------------------------------------------------------------- schema */

    /**
     * One table's structure, exactly as MySQL would recreate it.
     *
     * AUTO_INCREMENT is stripped from the table options. Kept, the destination
     * would start its own sequence at the source's next value, which is
     * harmless — but it also makes the DDL differ between two runs of the same
     * migration, and a schema that changes when nothing changed is a schema
     * that cannot be compared at verification time.
     *
     * @return array{ok:bool,table:string,ddl:string,columns:array,key:array,rows:int,message:string}
     */
    public static function schema(string $table): array {
        global $wpdb;

        if (!self::tableIsOurs($table)) {
            return ['ok' => false, 'table' => $table, 'message' => 'unknown table'];
        }

        $quoted = self::quote($table);
        $row    = $wpdb->get_row("SHOW CREATE TABLE {$quoted}", ARRAY_N);
        if (!is_array($row) || !isset($row[1])) {
            return ['ok' => false, 'table' => $table, 'message' => 'could not read structure'];
        }

        $ddl = (string) $row[1];
        $ddl = preg_replace('/\sAUTO_INCREMENT=\d+/i', '', $ddl);

        return [
            'ok'      => true,
            'table'   => $table,
            'ddl'     => $ddl,
            'columns' => self::columns($table),
            'key'     => self::cursorKey($table),
            'rows'    => self::countRows($table),
            'message' => '',
        ];
    }

    /**
     * Column names in ordinal position — the order every chunk's values are in.
     *
     * Sent with the schema and repeated on each chunk, because the two halves
     * of a migration can be different MySQL versions and a chunk that assumed
     * `SELECT *` came back in the same order on both sides would write the
     * right values into the wrong columns.
     *
     * @return array<int,string>
     */
    public static function columns(string $table): array {
        return array_keys(self::columnTypes($table));
    }

    /**
     * Column name => lowercase data type, in ordinal position.
     *
     * The type decides two things the reader cannot work out otherwise: which
     * columns might hold something too large to carry inline (so their length
     * is asked for instead of their value), and which can be ORDERed BY on a
     * table that has no key (a `longblob` cannot, without a prefix).
     *
     * @return array<string,string>
     */
    public static function columnTypes(string $table): array {
        static $cache = [];

        if (isset($cache[$table])) {
            return $cache[$table];
        }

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

        $out = [];
        foreach ((array) $rows as $row) {
            $out[(string) $row['COLUMN_NAME']] = strtolower((string) $row['DATA_TYPE']);
        }

        $cache[$table] = $out;
        return $out;
    }

    /**
     * Types that can hold more than one chunk.
     *
     * `varchar` is here as well as the obvious ones: MySQL allows a
     * `varchar(65535)`, and while that is under the inline ceiling today, the
     * cost of asking for its length first is one comparison and the cost of
     * being wrong is a chunk that will not encode.
     */
    private static function isLargeCapable(string $type): bool {
        return in_array($type, [
            'text', 'mediumtext', 'longtext',
            'blob', 'mediumblob', 'longblob',
            'json', 'varbinary', 'varchar',
        ], true);
    }

    /** Types MySQL can ORDER BY without a length prefix. */
    private static function isSortable(string $type): bool {
        return !in_array($type, [
            'text', 'mediumtext', 'longtext', 'tinytext',
            'blob', 'mediumblob', 'longblob', 'tinyblob',
            'json', 'geometry',
        ], true);
    }

    /**
     * The columns a chunk is ordered by, and paged on.
     *
     * PRIMARY first. Failing that the first UNIQUE index that has no nullable
     * column in it — nullable is disqualifying because `WHERE (a) > (NULL)` is
     * NULL, not true, and a cursor that steps onto one never advances again.
     * Failing that, nothing, and the caller pages by offset.
     *
     * @return array<int,string>
     */
    public static function cursorKey(string $table): array {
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
            $name = (string) $row['INDEX_NAME'];
            if ((int) $row['NON_UNIQUE'] === 1) {
                continue;
            }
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

    /** A real COUNT(*), which is what verification compares against. */
    public static function countRows(string $table): int {
        global $wpdb;

        if (!self::tableIsOurs($table)) {
            return 0;
        }
        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table));
    }

    /* ---------------------------------------------------------------- rows */

    /**
     * One chunk of a table, starting after `$after`.
     *
     * NOTHING IS EVER SKIPPED HERE. A value too large to travel inside this
     * chunk is not dropped — it is ANNOUNCED. The chunk carries, in its place,
     * the column it belongs to, its exact length, and a locator naming the row
     * it came out of; the destination then fetches it through `slice()` a
     * megabyte at a time and appends it into the column. So a `longblob`
     * holding four gigabytes crosses in four thousand slices, and the only
     * thing bounded is how much of it moves per request.
     *
     * LARGE VALUES ARE NEVER READ INTO MEMORY TO FIND THAT OUT. The SELECT asks
     * for `LENGTH(col)` and for the value only when the length is under the
     * inline ceiling — so a chunk containing a two-gigabyte row costs the same
     * PHP memory as one containing none. Reading first and measuring second
     * would put the whole value in a string before anything could decide it was
     * too big, which is the exact allocation the ceiling exists to avoid.
     *
     * @param string     $table
     * @param array|null $after  the previous chunk's `cursor`, or null to start.
     * @param int        $offset used only for keyless tables.
     * @param int        $limit  rows, clamped to CHUNK_ROWS.
     * @return array{ok:bool,table:string,columns:array,rows:array,locators:array,
     *               big:array,cursor:?array,offset:int,done:bool,bytes:int,message:string}
     */
    public static function rows(string $table, $after = null, int $offset = 0, int $limit = 0): array {
        global $wpdb;

        if (!self::tableIsOurs($table)) {
            return ['ok' => false, 'table' => $table, 'message' => 'unknown table', 'rows' => [], 'done' => true];
        }

        $limit   = $limit > 0 ? min($limit, self::CHUNK_ROWS) : self::CHUNK_ROWS;
        $quoted  = self::quote($table);
        $types   = self::columnTypes($table);
        $columns = array_keys($types);
        $key     = self::cursorKey($table);

        if (!$columns) {
            return ['ok' => false, 'table' => $table, 'message' => 'the table has no columns', 'rows' => [], 'done' => true];
        }

        /* Ask for the length of anything that could be large, and for the value
           itself only when it will fit. `LENGTH(NULL)` is NULL, which is what
           tells a genuinely NULL value apart from one withheld for its size. */
        $select    = [];
        $lengthOf  = [];
        foreach ($columns as $i => $column) {
            $q = self::quote($column);
            if (self::isLargeCapable($types[$column])) {
                $alias = '__len_' . $i;
                $select[] = 'LENGTH(' . $q . ') AS ' . self::quote($alias);
                $select[] = 'IF(LENGTH(' . $q . ') <= ' . (int) self::INLINE_MAX_BYTES . ', ' . $q . ', NULL) AS ' . $q;
                $lengthOf[$column] = $alias;
                continue;
            }
            $select[] = $q;
        }

        $order = self::orderBy($table, $key, $types);

        if ($key) {
            $where = '';
            if (is_array($after) && $after) {
                /* Row-constructor comparison, which is what makes a COMPOSITE
                   key resumable in one predicate. Spelled `(a,b) > (x,y)`
                   rather than `a > x OR (a = x AND b > y)` because MySQL can
                   use the index for the former and cannot always for the
                   latter. */
                $names   = [];
                $holders = [];
                $values  = [];
                foreach ($key as $column) {
                    $names[]   = self::quote($column);
                    $holders[] = '%s';
                    $values[]  = isset($after[$column]) ? (string) $after[$column] : '';
                }
                $where = $wpdb->prepare(
                    ' WHERE (' . implode(', ', $names) . ') > (' . implode(', ', $holders) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- identifier lists come from the table's own schema, backtick-escaped by self::quote() exactly as %i does; every value goes through prepare()
                    $values
                );
            }
            $sql = 'SELECT ' . implode(', ', $select) . " FROM {$quoted}{$where}{$order} LIMIT " . (int) $limit;
        } else {
            /* No key at all. Offset paging, ordered by every column MySQL can
               sort — which on a keyless table is what makes the order stable
               enough to page through and to locate a row again for its large
               values. Rows identical in all sortable columns tie, and a tie
               between two identical rows is harmless: either one carries the
               same data. */
            $sql = 'SELECT ' . implode(', ', $select) . " FROM {$quoted}{$order} LIMIT " . (int) $limit . ' OFFSET ' . max(0, $offset);
        }

        $raw = $wpdb->get_results($sql, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- identifier lists come from the table's own schema, backtick-escaped by self::quote() exactly as %i does; every value goes through prepare()
        if (!is_array($raw)) {
            return [
                'ok' => false, 'table' => $table, 'rows' => [], 'done' => true,
                'message' => (string) $wpdb->last_error ?: 'the table could not be read',
            ];
        }

        $out       = [];
        $locators  = [];
        $big       = [];
        $bytes     = 0;
        $cursor    = is_array($after) ? $after : null;
        $read      = 0;
        $rowOffset = max(0, $offset);

        foreach ($raw as $row) {
            $index = count($out);

            if ($key) {
                $cursor = [];
                foreach ($key as $column) {
                    $cursor[$column] = isset($row[$column]) ? (string) $row[$column] : '';
                }
                $locator = $cursor;
            } else {
                /* The row's absolute position under the ordering above. Paired
                   with the same ORDER BY, it names the same row again. */
                $locator = ['__offset' => $rowOffset + $read];
            }

            $encoded = [];
            foreach ($columns as $i => $column) {
                $alias  = $lengthOf[$column] ?? null;
                $length = $alias !== null && $row[$alias] !== null ? (int) $row[$alias] : null;

                if ($alias !== null && $length === null) {
                    $encoded[] = null;                       // genuinely NULL
                    continue;
                }
                if ($alias !== null && $length > self::INLINE_MAX_BYTES) {
                    /* Announced, not sent. The destination writes the row with
                       an empty string here and fills it by slices. */
                    $encoded[] = ['big' => $column, 'length' => $length];
                    $big[] = ['row' => $index, 'column' => $column, 'length' => $length];
                    continue;
                }

                $value = array_key_exists($column, $row) ? $row[$column] : null;
                if ($value === null) {
                    $encoded[] = null;
                    continue;
                }
                $value = (string) $value;
                $bytes += strlen($value);
                $encoded[] = self::encodeValue($value);
            }

            $out[]      = $encoded;
            $locators[] = $locator;
            $read++;

            /* The byte ceiling ends the chunk early; the cursor is already
               where the next one needs to pick up. Large values are not counted
               towards it — none of them is in this response. */
            if ($bytes >= self::CHUNK_BYTES) {
                break;
            }
        }

        /* Done when MySQL had fewer rows to give than were asked for. Measured
           on rows READ against what came back, so a chunk cut short by the byte
           budget is emphatically not done. */
        $done = $read >= count($raw) && count($raw) < $limit;

        return [
            'ok'       => true,
            'table'    => $table,
            'columns'  => $columns,
            'rows'     => $out,
            'locators' => $locators,
            'big'      => $big,
            'cursor'   => $cursor,
            'offset'   => $key ? 0 : $rowOffset + $read,
            'done'     => $done,
            'bytes'    => $bytes,
            'message'  => '',
        ];
    }

    /**
     * The ORDER BY a chunk is read under.
     *
     * The cursor key when there is one. When there is not, every column MySQL
     * can sort without a length prefix — which turns an unordered heap into a
     * sequence that can be paged and, more importantly, that a row can be found
     * in again when one of its values has to be fetched separately.
     */
    private static function orderBy(string $table, array $key, array $types): string {
        $columns = $key;

        if (!$columns) {
            foreach ($types as $column => $type) {
                if (self::isSortable($type)) {
                    $columns[] = $column;
                }
            }
        }
        if (!$columns) {
            return '';
        }

        $parts = [];
        foreach ($columns as $column) {
            $parts[] = self::quote($column) . ' ASC';
        }
        return ' ORDER BY ' . implode(', ', $parts);
    }

    /**
     * One slice of one large value.
     *
     * `SUBSTRING` does the cutting inside MySQL, so a five-hundred-megabyte
     * column is never a five-hundred-megabyte PHP string at either end — the
     * server hands back exactly the megabyte that was asked for.
     *
     * The row is found by the locator the chunk carried: a primary key tuple
     * where the table has one, and a position under the same deterministic
     * ORDER BY where it does not.
     *
     * @return array{ok:bool,bytes:string,offset:int,length:int,total:int,done:bool,message:string}
     */
    public static function slice(string $table, $locator, string $column, int $offset, int $length): array {
        global $wpdb;

        if (!self::tableIsOurs($table)) {
            return ['ok' => false, 'message' => 'unknown table', 'bytes' => '', 'done' => true];
        }

        $types = self::columnTypes($table);
        if (!isset($types[$column])) {
            return ['ok' => false, 'message' => 'unknown column', 'bytes' => '', 'done' => true];
        }

        $length = $length > 0 ? min($length, self::SLICE_BYTES) : self::SLICE_BYTES;
        $offset = max(0, $offset);
        $quoted = self::quote($table);
        $col    = self::quote($column);
        $key    = self::cursorKey($table);

        /* SUBSTRING is 1-based. */
        $expression = 'SUBSTRING(' . $col . ', ' . ($offset + 1) . ', ' . (int) $length . ')';
        $total      = 'LENGTH(' . $col . ')';

        if ($key && is_array($locator) && !isset($locator['__offset'])) {
            $conditions = [];
            $values     = [];
            foreach ($key as $keyColumn) {
                $conditions[] = self::quote($keyColumn) . ' = %s';
                $values[]     = isset($locator[$keyColumn]) ? (string) $locator[$keyColumn] : '';
            }
            $sql = $wpdb->prepare(
                "SELECT {$expression} AS s, {$total} AS t FROM {$quoted} WHERE " . implode(' AND ', $conditions) . ' LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- identifier lists come from the table's own schema, backtick-escaped by self::quote() exactly as %i does; every value goes through prepare()
                $values
            );
        } else {
            $position = is_array($locator) ? max(0, (int) ($locator['__offset'] ?? 0)) : 0;
            $order    = self::orderBy($table, $key, $types);
            $sql      = "SELECT {$expression} AS s, {$total} AS t FROM {$quoted}{$order} LIMIT 1 OFFSET " . $position;
        }

        $row = $wpdb->get_row($sql, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- identifier lists come from the table's own schema, backtick-escaped by self::quote() exactly as %i does; every value goes through prepare()
        if (!is_array($row)) {
            return ['ok' => false, 'message' => 'the value could not be read', 'bytes' => '', 'done' => true];
        }

        $bytes = (string) ($row['s'] ?? '');
        $whole = (int) ($row['t'] ?? 0);

        return [
            'ok'      => true,
            'bytes'   => base64_encode($bytes),
            'offset'  => $offset,
            'length'  => strlen($bytes),
            'total'   => $whole,
            'done'    => ($offset + strlen($bytes)) >= $whole,
            'message' => '',
        ];
    }

    /* ------------------------------------------------------------- helpers */

    /**
     * A value in a form JSON can carry without losing a byte.
     *
     * Plain string when it is valid UTF-8 with no null byte. Anything else — a
     * blob, a latin1 column, a serialized structure with a stray 0x80 — is
     * wrapped, because json_encode() does not fail on the VALUE, it fails on
     * the whole chunk and returns false. One bad byte in one row would
     * otherwise empty a page of two thousand.
     *
     * @param  string $value
     * @return string|array{b64:string}
     */
    public static function encodeValue(string $value) {
        if (strpos($value, "\0") === false && preg_match('//u', $value) === 1) {
            return $value;
        }
        return ['b64' => base64_encode($value)];
    }

    /** The inverse, used by the writer on the other side. */
    public static function decodeValue($value) {
        if ($value === null) {
            return null;
        }
        if (is_array($value) && isset($value['b64'])) {
            return base64_decode((string) $value['b64'], true);
        }
        return (string) $value;
    }

    /**
     * Backtick-quote an identifier.
     *
     * Every identifier reaching SQL here has already been checked against the
     * discovered set (tables) or against `information_schema` (columns), so
     * this is the second line rather than the first — but a table name IS
     * interpolated, `$wpdb->prepare` cannot parameterise an identifier, and
     * a doubled backtick is what makes that safe rather than merely intended.
     */
    public static function quote(string $identifier): string {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    /**
     * Is this a table this site may hand over?
     *
     * The gate for every read above, and the reason a table name arriving over
     * the network cannot reach a query it should not. Answered from Discovery,
     * so a foreign install's tables in a shared schema are refused here as well
     * as omitted from the manifest.
     */
    public static function tableIsOurs(string $table): bool {
        static $set = null;

        if ($set === null) {
            $set = [];
            foreach (Discovery::tables()['tables'] as $entry) {
                $set[$entry['name']] = true;
            }
        }
        return isset($set[$table]);
    }
}
