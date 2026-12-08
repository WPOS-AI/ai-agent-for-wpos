<?php
/**
 * Reaching the source, through the one party that can reach both.
 *
 * The destination cannot simply call the source. It routinely cannot see it at
 * all: a sandbox container resolves the source's `localhost:8080` to itself, a
 * staging site sits behind an IP allowlist, a private network is not
 * addressable from wherever the destination happens to be running. Worse, it
 * holds no credential for the source — the pasted migration key authorises the
 * MIGRATION, and the thing that opens the source's export endpoints is its MCP
 * API key, which only the backend has.
 *
 * So every read of the source goes through the backend, which knows both sites
 * and holds a credential for each:
 *
 *     destination ──{migrationKey, op}──▶ backend ──X-MCP-API-Key──▶ source
 *     destination ◀────── answer ─────── backend ◀────── answer ──── source
 *
 * ONE ROUTE, AN OPERATION NAME, AND AN ALLOWLIST. The obvious design is a
 * generic proxy — pass a path, the backend forwards it — and it is a hole: the
 * destination would be able to reach ANY endpoint on the source under the
 * source's own strongest credential, which is a privilege escalation dressed as
 * a convenience. Instead the operation is a name from a fixed set, and the
 * backend maps names to paths. A destination cannot ask for a path because
 * there is nowhere to put one.
 *
 * RETRIES ARE HERE AND NOT IN THE JOB. A migration is thousands of these calls
 * and some proportion of them will fail on any real network. The job treats a
 * failed step as a stage that did not advance and comes back to it; that is the
 * coarse safety net. This is the fine one — a request that failed for a reason
 * that might not recur (a timeout, a 502 from a load balancer, a connection
 * reset) is retried a few times with a growing pause, so an ordinary blip costs
 * seconds rather than a whole tick of the job.
 *
 * @package WPOS
 */

namespace WPOS\Chat\Migration;

use WPOS\Chat\Settings;

if (!defined('ABSPATH')) {
    exit;
}

class Relay {

    /** Operations the destination may ask the backend to perform for it.
     *  Names, never paths — see the class note. */
    const OPS = [
        'manifest',    // what the source is: tables, sizes, file list id
        'db.schema',   // one table's CREATE TABLE
        'db.rows',     // one chunk of one table
        'db.value',    // a slice of one value too large to travel inside a chunk
        'files.page',  // one page of the file manifest
        'files.batch', // a zip of named files
        'files.range', // a slice of one very large file
        'files.hash',  // checksums of named files, for verification
        /* PHP snippet code, decrypted by the site that can decrypt it. The
           only op whose answer is not a copy of bytes already on disk — see
           Migration\Snippets. */
        'snippets.plain',
    ];

    /** How long one relayed call may take. Generous: the far end may be
     *  building a zip of sixty megabytes off a slow disk. */
    const TIMEOUT = 180;

    /** A JSON call is small and should be quick; a stall is a failure. */
    const JSON_TIMEOUT = 60;

    /** Attempts per call, including the first. A 429 does not use one up —
     *  see RATE_LIMIT_BUDGET. */
    const ATTEMPTS = 3;

    /** The longest a single `Retry-After` is honoured for. */
    const MAX_RETRY_AFTER = 60;

    /** How long one call may spend in total waiting out rate limits before it
     *  hands back to the job as "throttled". A 429 is the backend pacing this
     *  migration, not the source failing — so it neither consumes an attempt
     *  nor, once returned, counts towards the job giving up. But a limiter that
     *  never lets go must not park a runner for ever either, and the job's own
     *  next step is a perfectly good place to keep waiting. */
    const RATE_LIMIT_BUDGET = 300;

    /** Called before every attempt and every few seconds of every wait, so a
     *  runner inside one long relay call keeps saying it is alive. See
     *  CloneJob::run and RunLock. */
    private static $heartbeat = null;

    public static function onHeartbeat(?callable $beat): void {
        self::$heartbeat = $beat;
    }

    private static function beat(): void {
        if (self::$heartbeat !== null) {
            try {
                (self::$heartbeat)();
            } catch (\Throwable $e) {
                // A heartbeat is never worth failing a transfer for.
            }
        }
    }

    /**
     * Ask the source something, through the backend, and get JSON back.
     *
     * @param  string $op     one of OPS.
     * @param  array  $params operation arguments.
     * @return array{ok:bool, data:array, message:string, status:int}
     */
    public static function call(string $migrationKey, string $op, array $params = []): array {
        if (!in_array($op, self::OPS, true)) {
            return ['ok' => false, 'data' => [], 'message' => 'unknown operation', 'status' => 0];
        }

        $url = self::endpoint();
        if ($url === '') {
            return ['ok' => false, 'data' => [], 'message' => __('This site has no WPOS backend configured, so it cannot reach the site it is copying.', 'ai-agent-for-wpos'), 'status' => 0];
        }

        $body = wp_json_encode([
            'migrationKey' => $migrationKey,
            'op'           => $op,
            'params'       => self::withDestination($params),
        ]);

        $last    = '';
        $waited  = 0;
        $attempt = 0;
        while ($attempt < self::ATTEMPTS) {
            self::beat();

            $response = wp_remote_post($url, [
                'timeout' => self::JSON_TIMEOUT,
                'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
                'body'    => $body,
            ]);

            if (is_wp_error($response)) {
                $attempt++;
                $last = $response->get_error_message();
                self::pause($attempt);
                continue;
            }

            $status = (int) wp_remote_retrieve_response_code($response);
            $raw    = (string) wp_remote_retrieve_body($response);
            $data   = json_decode($raw, true);

            /* A 429 IS THE BACKEND'S, NOT THE SOURCE'S, and the difference is
               what an operator does about it. The relay meters per migration
               key; a burst answered with 429 has not reached the source at all,
               so reporting "the source site answered 429" sends somebody to
               look at the wrong machine. Waited out rather than retried
               immediately: three attempts half a second apart all land inside
               the same window and all three are refused.

               AND IT DOES NOT SPEND AN ATTEMPT. It used to: the third 429 in a
               row skipped its wait (there was "no attempt after it") and handed
               the job a failure, which the job counted towards giving up — so
               a busy backend pacing a large migration ended it. The wait is
               honoured every time, the attempt counter is left alone, and only
               a limiter that is still saying no after RATE_LIMIT_BUDGET
               returns — marked `rate_limited`, which CloneJob does not count
               as a failure. */
            if ($status === 429) {
                $last = __('WPOS asked this migration to slow down.', 'ai-agent-for-wpos');
                $wait = self::retryAfterSeconds(
                    (string) wp_remote_retrieve_header($response, 'retry-after'),
                    (string) wp_remote_retrieve_header($response, 'ratelimit-reset'),
                    time()
                );
                if ($waited + $wait > self::RATE_LIMIT_BUDGET) {
                    return ['ok' => false, 'data' => [], 'message' => $last, 'status' => 429, 'rate_limited' => true];
                }
                self::sleepAlive($wait);
                $waited += $wait;
                continue;
            }

            $attempt++;

            if ($status >= 200 && $status < 300 && is_array($data)) {
                if (!empty($data['ok'])) {
                    return ['ok' => true, 'data' => (array) ($data['payload'] ?? $data), 'message' => '', 'status' => $status];
                }
                /* A refusal the far end MEANT — an expired key, a table it does
                   not have. Retrying it changes nothing and only delays the
                   error the user needs to see. */
                return [
                    'ok'      => false,
                    'data'    => [],
                    'message' => (string) ($data['message'] ?? 'the source site refused the request'),
                    'status'  => $status,
                    /* What the SOURCE called it, where the backend carried it
                       through. Some refusals have an answer that is not
                       failing — see CloneJob::stageFiles. */
                    'reason'  => (string) ($data['sourceReason'] ?? ''),
                    /* Paths the source says it no longer has — see
                       missingPaths() and CloneJob::stageFiles. */
                    'missing' => self::missingPaths($data),
                ];
            }

            /* WHAT THE RELAY SAID, NOT A NUMBER ABOUT IT.
               Every refusal on this route arrives as {ok:false, reason,
               message}, and the message is the specific one: a key that has
               expired, a key already bound to a different destination, a
               source whose plugin is too old to answer this op. Printing the
               status instead threw all of that away — and printed "the
               source site answered 404" for refusals the SOURCE never saw,
               because the backend refuses 400 and 409 itself. That sends
               somebody to inspect the wrong machine, or to inspect a machine
               at all when the answer was about a key.

               The status is kept as the fallback for the answers with
               nothing to read: a proxy's HTML error page, an empty body, no
               reply at all. */
            $said = (is_array($data) && isset($data['message']) && is_string($data['message']))
                ? trim($data['message'])
                : '';

            /* EXCEPT WHEN THE RELAY IS TALKING TO A DEVELOPER, NOT TO A SITE
               OWNER. A refusal carrying one of these reasons is about the
               SHAPE of the request — an op the deployed backend has never
               heard of, arguments it could not parse — which happens during a
               deploy window where the plugin is ahead of the backend. Its
               wording is written for whoever is reading a log: the real one
               reached a site owner as "3 code snippets could not be re-keyed
               for this install (That is not a migration operation)". True, and
               nothing anybody can act on. Keyed off `reason`, which the backend
               sets, rather than off the sentence, which it may reword.

               `invalid_key` is deliberately NOT on this list: it is about the
               value the user typed, not the shape of the call, and its
               sentence ("This migration key is not valid") is the one refusal
               on this route a site owner can act on — a key rotated, pasted
               from the wrong site, or belonging to another account. */
            $reason = (is_array($data) && isset($data['reason']) && is_string($data['reason']))
                ? $data['reason']
                : '';
            if (in_array($reason, ['invalid_op', 'invalid_params'], true)) {
                $said = '';
            }

            $last = $said !== ''
                ? $said
                : ($status > 0
                    /* translators: %d: HTTP status code. */
                    ? sprintf(__('the migration relay answered %d', 'ai-agent-for-wpos'), $status)
                    : __('the migration relay did not answer', 'ai-agent-for-wpos'));

            /* 4xx other than 408/429 is a decision, not a blip. */
            if ($status >= 400 && $status < 500 && $status !== 408 && $status !== 429) {
                return ['ok' => false, 'data' => [], 'message' => $last, 'status' => $status, 'missing' => self::missingPaths($data)];
            }
            self::pause($attempt);
        }

        return ['ok' => false, 'data' => [], 'message' => $last ?: 'the source site could not be reached', 'status' => 0];
    }

    /**
     * The files a source says it does not have, from a refusal or a header.
     *
     * A file listed in the manifest can be deleted on the source before the
     * destination gets to it — a cache plugin clearing its directory, an
     * upload removed while the copy runs. A source new enough to say so names
     * them (`missing: [paths]`, in the body of a refusal or in an
     * `X-WPOS-Missing` header on a partial zip), and the destination drops
     * them from what it expects instead of asking again until it gives up.
     *
     * @param  mixed $data a decoded body, or a raw header value.
     * @return array<int,string>
     */
    public static function missingPaths($data): array {
        if (is_string($data)) {
            $decoded = json_decode($data, true);
            $data    = is_array($decoded) ? ['missing' => $decoded] : [];
        }
        if (!is_array($data)) {
            return [];
        }
        $list = $data['missing'] ?? ($data['data']['missing'] ?? ($data['payload']['missing'] ?? []));
        if (!is_array($list)) {
            return [];
        }
        $out = [];
        foreach ($list as $path) {
            if (is_string($path) && $path !== '') {
                $out[] = $path;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Fetch bytes rather than JSON — a zip of files, or a slice of one.
     *
     * Written straight to a file rather than returned, because the alternative
     * is holding sixty megabytes in a PHP string and then a second copy of it
     * when it is written out. `stream` hands the body to the HTTP layer to
     * write as it arrives, so the peak cost is one buffer.
     *
     * @return array{ok:bool, path:string, bytes:int, message:string}
     */
    public static function fetchBytes(string $migrationKey, string $op, array $params, string $intoPath): array {
        if (!in_array($op, self::OPS, true)) {
            return ['ok' => false, 'path' => '', 'bytes' => 0, 'message' => 'unknown operation'];
        }

        $url = self::endpoint();
        if ($url === '') {
            return ['ok' => false, 'path' => '', 'bytes' => 0, 'message' => __('This site has no WPOS backend configured, so it cannot reach the site it is copying.', 'ai-agent-for-wpos')];
        }

        $body = wp_json_encode([
            'migrationKey' => $migrationKey,
            'op'           => $op,
            'params'       => self::withDestination($params),
        ]);

        $last    = '';
        $waited  = 0;
        $attempt = 0;
        while ($attempt < self::ATTEMPTS) {
            self::beat();
            wp_delete_file($intoPath);

            $response = wp_remote_post($url, [
                'timeout'  => self::TIMEOUT,
                'headers'  => ['Content-Type' => 'application/json'],
                'body'     => $body,
                'stream'   => true,
                'filename' => $intoPath,
            ]);

            if (is_wp_error($response)) {
                $attempt++;
                $last = $response->get_error_message();
                self::pause($attempt);
                continue;
            }

            $status = (int) wp_remote_retrieve_response_code($response);

            /* The same rule as call(): a rate limit is waited out in full and
               does not spend an attempt. It used to fall through to the
               generic retry below — half a second later, inside the same
               window, three times — and then fail the batch. */
            if ($status === 429) {
                wp_delete_file($intoPath);
                $last = __('WPOS asked this migration to slow down.', 'ai-agent-for-wpos');
                $wait = self::retryAfterSeconds(
                    (string) wp_remote_retrieve_header($response, 'retry-after'),
                    (string) wp_remote_retrieve_header($response, 'ratelimit-reset'),
                    time()
                );
                if ($waited + $wait > self::RATE_LIMIT_BUDGET) {
                    return ['ok' => false, 'path' => '', 'bytes' => 0, 'message' => $last, 'status' => 429, 'rate_limited' => true, 'missing' => []];
                }
                self::sleepAlive($wait);
                $waited += $wait;
                continue;
            }

            $attempt++;

            /* A source new enough to build a PARTIAL zip names what it left
               out, in a header, because the body is the zip. */
            $missing = self::missingPaths((string) wp_remote_retrieve_header($response, 'x-wpos-missing'));

            if ($status >= 200 && $status < 300 && is_file($intoPath) && filesize($intoPath) > 0) {
                return ['ok' => true, 'path' => $intoPath, 'bytes' => (int) filesize($intoPath), 'message' => '', 'status' => $status, 'missing' => $missing];
            }

            /* A refusal arrives as a JSON body written into the file that was
               meant to hold a zip. Read it for the reason rather than reporting
               "empty archive", which tells the user nothing. */
            if (is_file($intoPath)) {
                $head = (string) @file_get_contents($intoPath, false, null, 0, 65536);
                $data = json_decode($head, true);
                if (is_array($data) && !empty($data['message'])) {
                    wp_delete_file($intoPath);
                    return [
                        'ok'      => false,
                        'path'    => '',
                        'bytes'   => 0,
                        'message' => (string) $data['message'],
                        'status'  => $status,
                        /* Every file of the batch gone from the source is the
                           case that used to loop until the job gave up: the
                           source refused the whole batch and nothing counted
                           the refusal against any one file. */
                        'missing' => array_values(array_unique(array_merge($missing, self::missingPaths($data)))),
                    ];
                }
                wp_delete_file($intoPath);
            }

            /* Same rule as call(): the JSON refusal above is read first and
               returned in its own words. This is what is left when the body
               held nothing readable. */
            $last = $status > 0
                /* translators: %d: HTTP status code. */
                ? sprintf(__('the migration relay answered %d', 'ai-agent-for-wpos'), $status)
                : __('the download did not complete', 'ai-agent-for-wpos');

            if ($status >= 400 && $status < 500 && $status !== 408) {
                return ['ok' => false, 'path' => '', 'bytes' => 0, 'message' => $last, 'status' => $status, 'missing' => $missing];
            }
            self::pause($attempt);
        }

        return ['ok' => false, 'path' => '', 'bytes' => 0, 'message' => $last ?: 'the files could not be fetched', 'status' => 0, 'missing' => []];
    }

    /**
     * The backend base URL, when it must not be read from the database.
     *
     * `Settings::getApiUrl()` reads an option, and for most of a clone the
     * options table is either being replaced or has just been replaced by the
     * source's. The job captures this URL before any of that happens and hands
     * it back here, so the destination can still reach the backend during the
     * exact window in which it has no settings of its own.
     */
    private static $override = '';

    public static function useEndpoint(string $base): void {
        self::$override = rtrim($base, '/');
    }

    /**
     * This install's own address, for the same window and the same reason.
     *
     * `home_url()` reads the options table, which stops being ours partway
     * through `db_data` — see withDestination() at the foot of this file.
     */
    private static $destination = '';

    public static function useDestination(string $base): void {
        self::$destination = rtrim($base, '/');
    }

    /** Where the backend's relay lives. */
    private static function endpoint(): string {
        $base = self::$override !== '' ? self::$override : rtrim(Settings::getApiUrl(), '/');
        return $base === '' ? '' : $base . '/api/license/migrate/relay';
    }

    /**
     * Wait before trying again — a little longer each time.
     *
     * Capped, and short in absolute terms: this runs inside a job tick that has
     * its own budget, and a backoff that grows without limit spends the tick
     * sleeping instead of transferring.
     */
    private static function pause(int $attempt): void {
        if ($attempt >= self::ATTEMPTS) {
            return;
        }
        usleep(min(4, $attempt) * 500000);
    }

    /**
     * How long a rate limit asked to be left alone for.
     *
     * `Retry-After` is the only number here that is not a guess — the limiter
     * knows when its window rolls over and says so. Retrying before then is
     * a refusal for nothing. It comes in two spellings, both in the RFC: a
     * number of seconds, or an HTTP date. The date form used to be cast to an
     * int, which is 0, which fell back to five seconds whatever the server
     * had said. `RateLimit-Reset` is the draft-standard header some limiters
     * send instead.
     *
     * Capped at MAX_RETRY_AFTER so a misconfigured limiter cannot park a
     * runner for an hour on one answer; the call's own RATE_LIMIT_BUDGET
     * bounds the total.
     */
    public static function retryAfterSeconds(string $retryAfter, string $reset, int $now): int {
        $retryAfter = trim($retryAfter);
        $after      = 0;

        if ($retryAfter !== '') {
            if (ctype_digit($retryAfter)) {
                $after = (int) $retryAfter;
            } else {
                $when = strtotime($retryAfter);
                if ($when !== false) {
                    $after = $when - $now;
                }
            }
        }
        if ($after <= 0) {
            $reset = trim($reset);
            $after = ctype_digit($reset) ? (int) $reset : 0;
        }
        if ($after <= 0) {
            $after = 5;
        }

        return max(1, min(self::MAX_RETRY_AFTER, $after));
    }

    /** Sleep, saying the runner is alive every few seconds while it does. */
    private static function sleepAlive(int $seconds): void {
        while ($seconds > 0) {
            $slice = min(5, $seconds);
            sleep($slice);
            $seconds -= $slice;
            self::beat();
        }
    }

    /**
     * Name this install on every relay call.
     *
     * The backend binds a migration key to the FIRST destination that reads
     * with it, and refuses a second — a migration has one destination, and a
     * key that keeps working from anywhere is a leaked key that keeps working
     * from anywhere. Sent on every call rather than once, because there is no
     * session here: each request stands alone.
     *
     * IT MUST NOT BE `home_url()` DURING A CLONE, for the same reason the
     * backend URL above is not `Settings::getApiUrl()`. `home` and `siteurl`
     * are rows in the options table, the options table is one of the first
     * things `db_data` replaces, and they are not put back until
     * `stageDbReclaim` runs after the last table has landed. A tick is 110
     * seconds; anything larger hands off to a fresh request in between, and
     * that request reads the SOURCE's `home`. Every call from there on would
     * name the source as the destination, the backend would see a second
     * destination and refuse with 409, and `call()` treats a 4xx as final — so
     * the job would fail after its tables had already been dropped, reporting
     * that the source kept refusing to answer. The job captures this address
     * before a single table is touched and hands it back here.
     */
    private static function withDestination(array $params): array {
        $params['destination'] = self::$destination !== ''
            ? self::$destination
            : rtrim((string) home_url(), '/');
        return $params;
    }
}
