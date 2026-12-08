<?php
/**
 * The endpoints, on both sides of a migration.
 *
 * Every install runs all of them, because which side a site is on is decided at
 * the moment somebody pastes a key rather than at install time. The routes fall
 * into three groups, and the three have three DIFFERENT credentials — which is
 * the whole of the security model here and is worth stating plainly:
 *
 *   the source's export routes    X-MCP-API-Key. Held only by the backend.
 *                                 These hand over the entire site — every row
 *                                 of every table, every file under wp-content —
 *                                 so they take the strongest credential the
 *                                 product has and deliberately do NOT accept a
 *                                 browser session, a nonce, or the migration
 *                                 key. A logged-in administrator of the source
 *                                 cannot call them; the backend can.
 *   the destination's control     `manage_options`. Starting a clone destroys
 *   routes                        this site, so it takes the capability that
 *                                 means "may destroy this site", checked
 *                                 against a real WordPress session.
 *   the worker                    the job's own one-time token. It has to be
 *                                 its own thing: the ordinary caller is this
 *                                 site making a loopback request to itself,
 *                                 which carries no cookies, and the token is
 *                                 minted per job and destroyed when the job
 *                                 ends — so it opens exactly one migration that
 *                                 somebody with `manage_options` already asked
 *                                 for.
 *
 * WHY THE EXPORT ROUTES TAKE NO PATHS AND NO SQL. Everything a caller can name
 * is a TABLE NAME or a path RELATIVE TO wp-content, and both are checked
 * against what discovery found rather than against a pattern: a table must be
 * in the discovered set (so another install's tables in a shared database are
 * refused here as well as omitted from the manifest), and a file must resolve,
 * via `realpath`, to somewhere inside wp-content. There is no parameter that
 * reaches a query as SQL and none that reaches the filesystem as a path.
 *
 * @package WPOS
 */

namespace WPOS\Chat\Migration;

use WPOS\Chat\Security;

if (!defined('ABSPATH')) {
    exit;
}

class Api {

    const REST_NAMESPACE = \WPOS\Core\LegacyProtocol::NS_V1;

    /** Same deferral every other API class here uses — routes cannot be added
     *  before `rest_api_init`, and Plugin::init runs earlier than that. */
    public static function registerRoutesOnInit(): void {
        add_action('rest_api_init', [self::class, 'registerRoutes']);
        add_action(CloneJob::CRON_HOOK, [CloneJob::class, 'runFromCron']);
    }

    public static function registerRoutes(): void {

        /* ------------------------------------------------- source: export */

        /* What this site IS: its tables with their sizes, and a file list built
         * and handed back by id. One call, because the destination needs all of
         * it before it can plan anything, and two round trips to learn the same
         * thing is two chances to half-learn it. */
        register_rest_route(self::REST_NAMESPACE, '/migrate/manifest', [
            'methods'             => ['GET', 'POST'],
            'callback'            => [self::class, 'manifest'],
            'permission_callback' => [self::class, 'authorizeMcpKey'],
            'args'                => [
                /* Opt in to a file list built in time-boxed steps. Absent —
                   an older destination — the whole walk happens in this one
                   request, as it always did. */
                'paged'  => ['required' => false, 'type' => 'boolean'],
                'cursor' => ['required' => false, 'type' => 'string'],
            ],
        ]);

        /* One table's CREATE TABLE, plus its exact row count and its cursor
         * key — everything the other side needs to make the table and then page
         * through it. */
        register_rest_route(self::REST_NAMESPACE, '/migrate/db/schema', [
            'methods'             => ['GET', 'POST'],
            'callback'            => [self::class, 'dbSchema'],
            'permission_callback' => [self::class, 'authorizeMcpKey'],
            'args'                => [
                'table' => ['required' => true, 'type' => 'string'],
            ],
        ]);

        /* One chunk of one table. */
        register_rest_route(self::REST_NAMESPACE, '/migrate/db/rows', [
            'methods'             => ['GET', 'POST'],
            'callback'            => [self::class, 'dbRows'],
            'permission_callback' => [self::class, 'authorizeMcpKey'],
            'args'                => [
                'table'  => ['required' => true, 'type' => 'string'],
                'offset' => ['required' => false, 'type' => 'integer'],
                'limit'  => ['required' => false, 'type' => 'integer'],
            ],
        ]);

        /* One slice of a value too large to have travelled inside its chunk.
         *
         * This is what makes "no value is ever skipped" true. `SUBSTRING` cuts
         * it inside MySQL, so neither side ever holds the whole thing: a
         * four-gigabyte `longblob` crosses as four thousand of these and costs
         * a megabyte of memory at each end. */
        register_rest_route(self::REST_NAMESPACE, '/migrate/db/value', [
            'methods'             => ['GET', 'POST'],
            'callback'            => [self::class, 'dbValue'],
            'permission_callback' => [self::class, 'authorizeMcpKey'],
            'args'                => [
                'table'  => ['required' => true, 'type' => 'string'],
                'column' => ['required' => true, 'type' => 'string'],
                'offset' => ['required' => false, 'type' => 'integer'],
                'length' => ['required' => false, 'type' => 'integer'],
            ],
        ]);

        /* One page of the file list, read from a built manifest by byte
         * offset. */
        register_rest_route(self::REST_NAMESPACE, '/migrate/files/page', [
            'methods'             => ['GET', 'POST'],
            'callback'            => [self::class, 'filesPage'],
            'permission_callback' => [self::class, 'authorizeMcpKey'],
            'args'                => [
                'manifest' => ['required' => true, 'type' => 'string'],
                'offset'   => ['required' => false, 'type' => 'integer'],
            ],
        ]);

        /* A zip of named files. POST only: a batch is four hundred paths, and
         * four hundred paths do not go in a query string. */
        register_rest_route(self::REST_NAMESPACE, '/migrate/files/batch', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'filesBatch'],
            'permission_callback' => [self::class, 'authorizeMcpKey'],
        ]);

        /* A slice of one very large file. The old migration skipped anything
         * over 256 MB; this is what replaces that with "it takes a few more
         * round trips". */
        register_rest_route(self::REST_NAMESPACE, '/migrate/files/range', [
            'methods'             => ['GET', 'POST'],
            'callback'            => [self::class, 'filesRange'],
            'permission_callback' => [self::class, 'authorizeMcpKey'],
            'args'                => [
                'path'   => ['required' => true, 'type' => 'string'],
                'offset' => ['required' => false, 'type' => 'integer'],
                'length' => ['required' => false, 'type' => 'integer'],
            ],
        ]);

        /* Checksums of named files, so the destination can prove a sample
         * arrived byte-identical rather than merely the right length. */
        register_rest_route(self::REST_NAMESPACE, '/migrate/files/hash', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'filesHash'],
            'permission_callback' => [self::class, 'authorizeMcpKey'],
        ]);

        /* The one thing the database copy cannot carry: PHP snippet code that
         * only decrypts with THIS site's `AUTH_KEY`.
         *
         * Every other export route above hands over bytes that mean the same
         * thing wherever they land. These do not — the rows cross intact and
         * are unreadable on arrival, which silently disables every custom post
         * type and every header/footer hook a WPOS-built site keeps in a
         * snippet. See Migration\Snippets for the whole of why.
         *
         * Behind the MCP key like the rest, and deliberately: this is the only
         * route in the product that returns snippet code in the clear, so it
         * takes the strongest credential there is and a logged-in administrator
         * of this site cannot call it.
         *
         * IT IS REACHED WITH A MIGRATION KEY, one hop removed, and that is
         * worth stating rather than glossing: a destination asks the BACKEND
         * for `snippets.plain` holding only the pasted key, and the backend —
         * which is the only party holding this site's MCP key — makes the call.
         * Exactly the arrangement every other export op here already has. The
         * key does not open this route; it asks the one party that can. */
        register_rest_route(self::REST_NAMESPACE, '/migrate/snippets/plain', [
            'methods'             => ['GET', 'POST'],
            'callback'            => [self::class, 'snippetsPlain'],
            'permission_callback' => [self::class, 'authorizeMcpKey'],
        ]);

        /* -------------------------------------------- destination: control */

        /* Look before leaping: what is on this site now, and would a clone need
         * confirming? Read-only, and the screen calls it before it offers the
         * button. */
        register_rest_route(self::REST_NAMESPACE, '/migrate/inspect', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [self::class, 'inspect'],
            'permission_callback' => [self::class, 'authorizeAdmin'],
        ]);

        /* Start one. */
        register_rest_route(self::REST_NAMESPACE, '/migrate/start', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'start'],
            'permission_callback' => [self::class, 'authorizeAdmin'],
            'args'                => [
                'key'     => ['required' => true, 'type' => 'string'],
                'mode'    => ['required' => false, 'type' => 'string'],
                'confirm' => ['required' => false, 'type' => 'boolean'],
            ],
        ]);

        /* Watch one. */
        register_rest_route(self::REST_NAMESPACE, '/migrate/status', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [self::class, 'status'],
            'permission_callback' => [self::class, 'authorizeStatus'],
        ]);

        /* Do the work. Whoever calls this RUNS the migration, in a request of
         * its own with no browser waiting on it. */
        register_rest_route(self::REST_NAMESPACE, '/migrate/run', [
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'run'],
            'permission_callback' => '__return_true',
            'args'                => [
                'token' => ['required' => false, 'type' => 'string'],
            ],
        ]);
    }

    /* ------------------------------------------------------- authorisation */

    /**
     * The backend, and only the backend.
     *
     * A browser session is deliberately NOT accepted on any route using this:
     * they hand over the entire site, and the credential for that should be one
     * that lives in exactly one place rather than one that any administrator's
     * logged-in browser tab satisfies.
     *
     * `hash_equals` rather than `===`, because a plain comparison returns as
     * soon as two bytes differ and the time it takes leaks how much of the key
     * a guesser has right.
     */
    public static function authorizeMcpKey(\WP_REST_Request $request) {
        // The site MCP bridge injects the MCP key into every nested request.
        // This reader hands over whole tables and decrypted code: it is for
        // the WPOS backend only, never for a scoped MCP token.
        if (\WPOS\SiteMcp\RestBridge::inBridgeCall()) {
            return new \WP_Error(
                \WPOS\Core\LegacyProtocol::ERR_MIGRATION_FORBIDDEN,
                __('This site did not recognise the credential.', 'ai-agent-for-wpos'),
                ['status' => 403]
            );
        }

        $provided = (string) $request->get_header('X-MCP-API-Key');
        $expected = (string) Security::getMcpApiKey();

        if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
            return new \WP_Error(
                \WPOS\Core\LegacyProtocol::ERR_MIGRATION_FORBIDDEN,
                __('This site did not recognise the credential.', 'ai-agent-for-wpos'),
                ['status' => 403]
            );
        }
        return true;
    }

    /**
     * Somebody who may destroy this site — an administrator of this WordPress,
     * AND a workspace member their owner has trusted with migration.
     *
     * The second half was missing, and it made the dashboard's switch a
     * suggestion. `sites.migrate` / `sandbox.migrate` decide whether a member
     * may move a site, the dashboard withholds the migration key without them,
     * and this route ran on `manage_options` alone — so an agency manager told
     * they may not move sites could paste a key they already held and do it
     * from inside WordPress instead. That is the same shape the Handoff panel
     * had before restHandoffPermissionCallback existed.
     *
     * The order matters: administrator first, because that is the half the
     * person can fix themselves by signing in as the right WordPress account.
     *
     * A key minted while the grant was held keeps working forever otherwise —
     * checking at the moment of USE is what makes revoking the grant actually
     * stop a migration.
     */
    public static function authorizeAdmin(\WP_REST_Request $request) {
        if (!current_user_can('manage_options')) {
            return new \WP_Error(
                \WPOS\Core\LegacyProtocol::ERR_MIGRATION_FORBIDDEN,
                __('You do not have permission to migrate this site.', 'ai-agent-for-wpos'),
                ['status' => 403]
            );
        }
        /* Either migration grant opens the door - which one governs the key
           being pasted is a property of the SOURCE site, and this install
           cannot know it before the backend has looked the key up. */
        $sites = Security::memberGrantState('canMigrateSites');
        $sandbox = Security::memberGrantState('canMigrateSandbox');

        if ($sites === Security::GRANT_ALLOWED || $sandbox === Security::GRANT_ALLOWED) {
            return true;
        }

        /* COULD NOT ASK IS STILL A NO, but it is a different sentence.
           Telling somebody their owner withheld a permission during a backend
           outage sends them to ask for something they may already have, and
           they come back none the wiser. 503 rather than 403 so a client that
           retries on the one and gives up on the other does the right thing. */
        if ($sites === Security::GRANT_UNREACHABLE || $sandbox === Security::GRANT_UNREACHABLE) {
            return new \WP_Error(
                'wpos_permission_unavailable',
                __('WPOS could not be reached to check your permissions, so this migration was not started. Try again in a moment.', 'ai-agent-for-wpos'),
                ['status' => 503]
            );
        }

        return new \WP_Error(
            \WPOS\Core\LegacyProtocol::ERR_MIGRATION_FORBIDDEN,
            __('Your workspace owner has not given you permission to migrate sites.', 'ai-agent-for-wpos'),
            ['status' => 403]
        );
    }

    /**
     * Status: an administrator, or the job token.
     *
     * The token is accepted because the screen that watches a migration is
     * frequently no longer logged in by the time it ends — the clone replaced
     * the users table, and the session it was polling with belonged to a
     * database that no longer exists. Without this, every successful migration
     * would end with the progress screen showing a 403 rather than a summary.
     */
    public static function authorizeStatus(\WP_REST_Request $request) {
        if (current_user_can('manage_options')) {
            return true;
        }

        $token = (string) $request->get_param('token');
        $job   = CloneJob::read();

        if ($job !== null && $token !== '' && hash_equals((string) $job['token'], $token)) {
            return true;
        }

        return new \WP_Error(
            \WPOS\Core\LegacyProtocol::ERR_MIGRATION_FORBIDDEN,
            __('You do not have permission to see this migration.', 'ai-agent-for-wpos'),
            ['status' => 403]
        );
    }

    /* ------------------------------------------------------ source: export */

    /**
     * What this site is, and a file list to page through.
     *
     * PAGED when the caller asks (`paged: true`, or any `cursor`): the walk of
     * wp-content stops after FileScanner::MANIFEST_STEP_SECONDS and the answer
     * carries `next_cursor`. The caller sends that back as `cursor` until an
     * answer comes back with `next_cursor` empty and `manifest_complete` true;
     * only then is `manifest_id` a list `files/page` will serve. Every page
     * carries the full site description, so whichever page a caller keeps is a
     * complete one. A caller that never sends either parameter gets the whole
     * walk in this request, exactly as before — and a caller talking to a
     * source that predates this gets no `next_cursor` at all, which it treats
     * as complete.
     *
     * A cursor this site can no longer continue (its partial list was swept,
     * or it is malformed) is a 410 with `reason: manifest_expired` /
     * `bad_cursor`; the answer to both is to start again without one.
     */
    public static function manifest(\WP_REST_Request $request): \WP_REST_Response {
        global $wpdb;

        @set_time_limit(0);

        $cursor = trim((string) $request->get_param('cursor'));
        $paged  = $cursor !== '' || (bool) $request->get_param('paged');

        $manifest = $paged
            ? FileScanner::buildStep($cursor, FileScanner::MANIFEST_STEP_SECONDS)
            : FileScanner::build();

        if ($paged && empty($manifest['ok'])) {
            return new \WP_REST_Response([
                'ok'      => false,
                'reason'  => (string) $manifest['reason'],
                'message' => (string) $manifest['message'],
            ], 410);
        }

        $discovered = Discovery::tables();

        return new \WP_REST_Response([
            'ok'          => true,
            'site_url'    => rtrim((string) home_url(), '/'),
            /* WordPress's own address, which is not always `home`: a site
               installed in a subdirectory and served from the root has two,
               and content links to both. The destination rewrites each. */
            'siteurl'     => rtrim((string) site_url(), '/'),
            'abspath'     => rtrim(str_replace('\\', '/', (string) ABSPATH), '/'),
            'base_prefix' => (string) $wpdb->base_prefix,
            'prefix'      => (string) $wpdb->prefix,
            'wp_version'  => (string) get_bloginfo('version'),
            'php_version' => PHP_VERSION,
            'db_version'  => (string) $wpdb->db_version(),
            'multisite'   => is_multisite(),
            'tables'      => $discovered['tables'],
            'foreign'     => $discovered['foreign'],
            'views'       => $discovered['views'],
            'total_rows'  => $discovered['total_rows'],
            'total_bytes' => $discovered['total_bytes'],
            /* Which database this is, and whether listing it worked — so an
               empty `tables` is never again read as "SQLite" when it meant
               "the query failed". See CloneJob::sourceRoute. */
            'db_engine'   => (string) ($discovered['engine'] ?? ''),
            'db_ok'       => (bool) ($discovered['ok'] ?? true),
            'db_error'    => (string) ($discovered['error'] ?? ''),
            'manifest_id' => (string) $manifest['id'],
            'files'       => (int) $manifest['files'],
            'bytes'       => (int) $manifest['bytes'],
            'roots'       => $manifest['roots'],
            'message'     => (string) $manifest['message'],
            'next_cursor' => (string) ($manifest['next_cursor'] ?? ''),
            'manifest_complete' => !empty($manifest['complete']),
        ], 200);
    }

    public static function dbSchema(\WP_REST_Request $request): \WP_REST_Response {
        $table  = (string) $request->get_param('table');
        $schema = DbReader::schema($table);

        if (empty($schema['ok'])) {
            return new \WP_REST_Response(['ok' => false, 'message' => (string) $schema['message']], 404);
        }
        return new \WP_REST_Response(['ok' => true] + $schema, 200);
    }

    public static function dbRows(\WP_REST_Request $request): \WP_REST_Response {
        @set_time_limit(0);

        $after = $request->get_param('after');
        if (is_string($after) && $after !== '') {
            $decoded = json_decode($after, true);
            $after   = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($after)) {
            $after = null;
        }

        $chunk = DbReader::rows(
            (string) $request->get_param('table'),
            $after,
            (int) $request->get_param('offset'),
            (int) $request->get_param('limit')
        );

        if (empty($chunk['ok'])) {
            return new \WP_REST_Response(['ok' => false, 'message' => (string) $chunk['message']], 400);
        }
        return new \WP_REST_Response(['ok' => true] + $chunk, 200);
    }

    public static function dbValue(\WP_REST_Request $request): \WP_REST_Response {
        @set_time_limit(0);

        $locator = $request->get_param('locator');
        if (is_string($locator) && $locator !== '') {
            $decoded = json_decode($locator, true);
            $locator = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($locator)) {
            $locator = [];
        }

        $slice = DbReader::slice(
            (string) $request->get_param('table'),
            $locator,
            (string) $request->get_param('column'),
            (int) $request->get_param('offset'),
            (int) $request->get_param('length')
        );

        if (empty($slice['ok'])) {
            return new \WP_REST_Response(['ok' => false, 'message' => (string) $slice['message']], 400);
        }
        return new \WP_REST_Response(['ok' => true] + $slice, 200);
    }

    public static function filesPage(\WP_REST_Request $request): \WP_REST_Response {
        $page = FileScanner::page(
            (string) $request->get_param('manifest'),
            (int) $request->get_param('offset')
        );

        if (empty($page['ok'])) {
            return new \WP_REST_Response([
                'ok'      => false,
                /* Carried so the destination can tell "this list is gone, ask
                   for another" apart from "this source cannot be read" — the
                   two arrive on the same route with the same status. */
                'reason'  => (string) ($page['reason'] ?? ''),
                'message' => (string) $page['message'],
            ], 410);
        }
        return new \WP_REST_Response(['ok' => true] + $page, 200);
    }

    /**
     * A zip of the named files, streamed.
     *
     * Streamed rather than returned through a `WP_REST_Response`: that one
     * JSON-encodes the body, which for sixty megabytes of binary means base64
     * and three copies of it in memory.
     *
     * Files that have vanished since the manifest do NOT fail the batch: the
     * archive carries what is still here and names the rest in its comment
     * (see FileScanner::batchZip for the shape). An error here now means the
     * archive itself could not be made.
     */
    public static function filesBatch(\WP_REST_Request $request) {
        @set_time_limit(0);

        $paths = $request->get_param('paths');
        if (is_string($paths)) {
            $decoded = json_decode($paths, true);
            $paths   = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($paths) || !$paths) {
            return new \WP_Error(
                'wpos_migration_no_files',
                __('No files were named.', 'ai-agent-for-wpos'),
                ['status' => 400]
            );
        }

        $built = FileScanner::batchZip(array_map('strval', $paths));
        if (empty($built['ok'])) {
            return new \WP_Error(
                'wpos_migration_batch_failed',
                (string) $built['message'],
                ['status' => 500]
            );
        }

        self::streamFile((string) $built['zip'], 'batch.zip', 'application/zip', true);
        return null;
    }

    /**
     * A slice of one file, base64 in JSON.
     *
     * JSON and not a stream, deliberately: a range needs to say where it
     * started and whether it is the last one, and a bare body cannot. The
     * base64 cost is a third more bytes on the wire for the small number of
     * files that are big enough to need this at all.
     */
    public static function filesRange(\WP_REST_Request $request): \WP_REST_Response {
        $path   = (string) $request->get_param('path');
        $offset = max(0, (int) $request->get_param('offset'));
        $length = (int) $request->get_param('length');
        $length = $length > 0 ? min($length, FileScanner::RANGE_BYTES) : FileScanner::RANGE_BYTES;

        $real = FileScanner::resolve($path);
        if ($real === '') {
            return new \WP_REST_Response(['ok' => false, 'message' => 'that file is not one this site will hand over'], 403);
        }

        $total  = (int) filesize($real);
        $handle = @fopen($real, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- serves clone files and archives in byte ranges; WP_Filesystem has no streaming/ranged read
        if (!$handle) {
            return new \WP_REST_Response(['ok' => false, 'message' => 'the file could not be opened'], 500);
        }

        if ($offset > 0) {
            fseek($handle, $offset);
        }
        $bytes = (string) fread($handle, $length); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- serves clone files and archives in byte ranges; WP_Filesystem has no streaming/ranged read
        fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- serves clone files and archives in byte ranges; WP_Filesystem has no streaming/ranged read

        return new \WP_REST_Response([
            'ok'     => true,
            'path'   => $path,
            'offset' => $offset,
            'length' => strlen($bytes),
            'total'  => $total,
            'done'   => ($offset + strlen($bytes)) >= $total,
            'bytes'  => base64_encode($bytes),
        ], 200);
    }

    public static function filesHash(\WP_REST_Request $request): \WP_REST_Response {
        $paths = $request->get_param('paths');
        if (is_string($paths)) {
            $decoded = json_decode($paths, true);
            $paths   = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($paths)) {
            $paths = [];
        }

        $hashes = [];
        foreach (array_slice($paths, 0, 200) as $path) {
            $hashes[(string) $path] = FileScanner::checksum((string) $path);
        }

        return new \WP_REST_Response(['ok' => true, 'hashes' => $hashes], 200);
    }

    /**
     * Snippet code this site can read and the destination cannot.
     *
     * `broken` names rows that would not decrypt HERE either — the source's own
     * salts changed at some point and those snippets were already dead before
     * anyone pressed migrate. Reported rather than dropped, so the destination
     * can say which ones did not come and the user can look at the right site.
     */
    public static function snippetsPlain(\WP_REST_Request $request): \WP_REST_Response {
        $plain = Snippets::exportPlain();

        return new \WP_REST_Response([
            'ok'        => true,
            'items'     => $plain['items'],
            'broken'    => $plain['broken'],
            /* Rows that decrypt here and are too large to carry. Kept apart
               from `broken` because the advice differs: nothing is wrong with
               these on the source, so "re-save it there" is the wrong thing to
               tell anyone about them. */
            'oversize'  => $plain['oversize'],
            'truncated' => $plain['truncated'],
        ], 200);
    }

    /* ------------------------------------------------ destination: control */

    public static function inspect(\WP_REST_Request $request): \WP_REST_Response {
        /* THE ENGINE FIRST, exactly as Guard::allow does it and for both of its
           reasons.
           The one that matters to the caller: where the clone cannot run,
           Bridge::queue hands off to the entity-level transfer BEFORE
           Guard::allow is ever reached, so `confirm` is never forwarded and
           there is nothing to confirm. A screen told `needs_confirm: true`
           there would put a mandatory "this cannot be undone" tick in front of
           the destination the product is most often pointed at, to authorise a
           check that is not made. `engine_supported: false` is how it knows.

           The one that matters here: `inspect()` counts by querying, and
           Guard::databaseIsSupported's own note says that on the SQLite drop-in
           those queries "may not merely return nothing — [they] can raise". So
           this returns before making them rather than after. */
        $engine = Guard::databaseIsSupported();

        if (!$engine['ok']) {
            return new \WP_REST_Response([
                'ok'               => true,
                'engine_supported' => false,
                'engine'           => (string) $engine['engine'],
                /* Nothing is measured, so nothing is claimed. `needs_confirm`
                   is false because on this stack the question is not asked —
                   not because the site was found to be empty. */
                'fresh'            => null,
                'needs_confirm'    => false,
                'reasons'          => [],
                'counts'           => [],
                /* WHY the clone cannot run here, and WHAT RUNS INSTEAD — both
                   said before anything is pasted rather than discovered in the
                   result. The migration is not refused on this stack: it falls
                   back to the entity-level engine and succeeds with less. A
                   screen that knows only `engine_supported: false` can either
                   say nothing (which is what produced a sandbox migration
                   reporting plain success while leaving users, comments and
                   plugin tables behind) or invent the reason. */
                'engine_note'      => (string) $engine['message'],
                'engine_limits'    => \WPOS\Chat\TransferApi::engineLimits(),
                'migration_active' => CloneJob::isActive(),
            ], 200);
        }

        $inspect = Guard::inspect();

        return new \WP_REST_Response([
            'ok'               => true,
            'engine_supported' => true,
            'engine'           => (string) $engine['engine'],
            'fresh'            => (bool) $inspect['fresh'],
            'needs_confirm'    => !$inspect['fresh'],
            'reasons'          => $inspect['reasons'],
            'counts'           => [
                'posts'    => $inspect['posts'],
                'users'    => $inspect['users'],
                'comments' => $inspect['comments'],
                'uploads'  => $inspect['uploads'],
                'plugins'  => $inspect['plugins'],
                'tables'   => $inspect['tables'],
            ],
            /* The full clone carries every table and every file, so there is
               nothing to warn about. Sent empty rather than omitted so the
               screen reads one field either way. */
            'engine_note'      => '',
            'engine_limits'    => [],
            'migration_active' => CloneJob::isActive(),
        ], 200);
    }

    public static function start(\WP_REST_Request $request): \WP_REST_Response {
        $key = trim((string) $request->get_param('key'));

        if (!Security::isMigrationKey($key)) {
            return new \WP_REST_Response([
                'ok'      => false,
                'reason'  => 'not_a_migration_key',
                'message' => __('That is not a site migration key. A site key starts with WPOS-MIG-.', 'ai-agent-for-wpos'),
            ], 400);
        }

        $queued = CloneJob::queue($key, [
            'mode'     => (string) ($request->get_param('mode') ?: 'migrate'),
            'confirm'  => (bool) $request->get_param('confirm'),
            'operator' => get_current_user_id(),
        ]);

        if (empty($queued['ok'])) {
            return new \WP_REST_Response([
                'ok'      => false,
                'reason'  => (string) $queued['reason'],
                'message' => (string) $queued['message'],
                'inspect' => $queued['inspect'],
            ], $queued['reason'] === 'destination_not_empty' ? 409 : 400);
        }

        return new \WP_REST_Response([
            'ok'      => true,
            'joined'  => $queued['reason'] === 'already_running',
            'job'     => $queued['job'],
        ], 200);
    }

    public static function status(\WP_REST_Request $request): \WP_REST_Response {
        $job = CloneJob::read();
        if ($job === null) {
            return new \WP_REST_Response(['ok' => true, 'job' => null], 200);
        }
        return new \WP_REST_Response(['ok' => true, 'job' => CloneJob::publicView($job)], 200);
    }

    public static function run(\WP_REST_Request $request): \WP_REST_Response {
        $outcome = CloneJob::run((string) $request->get_param('token'));

        return new \WP_REST_Response([
            'ok'    => (bool) $outcome['ran'],
            'state' => (string) $outcome['state'],
        ], 200);
    }

    /* ------------------------------------------------------------- helpers */

    /**
     * Send a file and stop.
     *
     * Past this point WordPress must not add a byte to the body: the REST
     * server would otherwise print its JSON envelope after the archive and
     * produce a zip the other side cannot open.
     */
    private static function streamFile(string $path, string $name, string $type, bool $deleteAfter): void {
        nocache_headers();
        header('Content-Type: ' . $type);
        header('Content-Disposition: attachment; filename="' . sanitize_file_name($name) . '"');
        header('Content-Length: ' . (string) filesize($path));
        header('X-Robots-Tag: noindex, nofollow');

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        readfile($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- serves clone files and archives in byte ranges; WP_Filesystem has no streaming/ranged read

        if ($deleteAfter) {
            wp_delete_file($path);
        }
        exit;
    }
}
