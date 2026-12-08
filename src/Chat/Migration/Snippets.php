<?php
namespace WPOS\Chat\Migration;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The one thing a site cannot copy: its own encryption key.
 *
 * A PHP snippet is stored encrypted at rest (`is_encrypted = 1`), and the key
 * is `hash('sha256', AUTH_KEY)` — a salt in the destination's own
 * `wp-config.php`. Every migration engine here copies the DATABASE and
 * `wp-content`; none of them copies `wp-config.php`, and none of them should:
 * those salts are what sign the destination's own cookies and nonces, and
 * carrying them over would hand the source's operator a session on this
 * install for ever.
 *
 * So the ciphertext arrives and the key does not, and `Security::decrypt()`
 * answers with an EMPTY STRING rather than an error. What that produces is the
 * quietest failure in the product:
 *
 *   1. `SnippetRepository::hydrateRow` decrypts to ''.
 *   2. `code_hash` was taken over the PLAINTEXT, so `executeSnippet` fails its
 *      integrity check and records "Code integrity check failed".
 *   3. The snippet returns nothing. It is still listed, still shown as active,
 *      still opens in the editor — showing empty code.
 *
 * And snippets are where a WPOS-built site keeps the things that are not
 * pages: the custom post types behind a "Bookings" or "Clients" admin menu, the
 * hooks that render a header and a footer around every template. A migration
 * that lands every page and silently disables every snippet arrives looking
 * like a site with no menus and no chrome — which reads as "the migration only
 * copied half the site", because from the outside that is exactly what it is.
 *
 * WHAT THIS DOES ABOUT IT. The plaintext is recoverable on the SOURCE, where
 * the key still is. So the source hands over the decrypted code for exactly
 * those rows, and the destination re-encrypts them under its OWN key on
 * arrival. Nothing is stored in the clear at either end; the plaintext exists
 * only in the payload, which is already carrying every page, every option and
 * every plugin file over the same authenticated hop.
 *
 * WHAT THAT CHANGES, SAID PLAINLY, because it is the sort of thing somebody
 * will be asked one day and should not have to reconstruct: snippet PHP now
 * crosses the relay as SOURCE, where before it crossed as ciphertext. The
 * backend can therefore see it. That is not a new category of exposure on this
 * path — the same relay already carries `wp_users` password hashes and the
 * whole of `wp_options`, which routinely holds third-party API keys in the
 * clear — and it is bounded by the MCP key and TLS like everything else here.
 * It is still a change in what transits a migration, and it is deliberate:
 * there is no other shape that works, because the alternative to sending the
 * code is sending the destination's `wp-config.php` salts, and those must
 * never travel.
 *
 * Scoped to `is_encrypted = 1` for the same reason. A snippet that was already
 * stored in the clear crosses intact under both engines, so asking for it here
 * would put plaintext in the payload and buy nothing.
 *
 * IT IS KEYED BY `name`, not by id. `name` is the snippets table's unique key
 * and it is preserved by both engines — the clone copies the row verbatim, the
 * legacy import re-keys `id` but never touches `name` — while `id` is
 * reassigned on insert and means nothing across installs.
 *
 * @package WPOS
 */

use WPOS\Chat\Security;
use WPOS\Database\Schema;
use WPOS\Security\CodeValidator;

if (!defined('ABSPATH')) {
    exit;
}

class Snippets {

    /** A snippet larger than this is not a snippet. Bounds the payload; the
     *  rows this carries are hand-written PHP measured in kilobytes. */
    const MAX_CODE_BYTES = 1048576; // 1 MB

    /** And a ceiling on the lot, so one site's snippet library cannot make the
     *  answer too large to relay. */
    const MAX_TOTAL_BYTES = 8388608; // 8 MB

    /**
     * THE SOURCE SIDE: every encrypted PHP snippet, decrypted.
     *
     * Only the rows that actually need it — an unencrypted snippet crosses
     * intact under both engines and asking for it here would put plaintext in a
     * payload for no reason.
     *
     * A row whose own decryption fails is REPORTED rather than skipped
     * silently. It means the source's key has already changed under it (a
     * restored backup with fresh salts, a host that regenerated
     * `wp-config.php`), so that snippet was already dead before anybody pressed
     * migrate — and saying so here is the difference between the user knowing
     * that and blaming the migration for it.
     *
     * THREE WAYS TO SKIP, THREE ANSWERS. They used to collapse into two, and
     * one of those was never read — so every skip reached the user as the same
     * sentence, "their code is on the site you copied from, re-save each one
     * there, then migrate again", which is only true for one of the three.
     * An oversized snippet decrypts perfectly on the source, so that advice
     * sends the user hunting a decryption fault that does not exist — the exact
     * wrong-site hunt `broken` exists to prevent. And past the total ceiling
     * the advice cannot work at all: re-saving changes nothing and the next run
     * stops at the same row.
     *
     * @return array{
     *   items:array<int,array{name:string,code:string,active:int}>,
     *   broken:array<int,string>, oversize:array<int,string>, truncated:bool
     * }
     */
    public static function exportPlain(): array {
        global $wpdb;

        $table = Schema::snippetsTable();

        if (!self::tableExists($table)) {
            return ['items' => [], 'broken' => [], 'oversize' => [], 'truncated' => false];
        }

        /* ORDERED, because the total ceiling below makes the order matter. An
           unordered read means a site past the ceiling drops an ARBITRARY set of
           snippets, and a different set on the next attempt — so the user cannot
           be told which ones to expect, and a second run does not converge on
           the same answer. By name, which is the table's unique key, so the
           answer is the same every time it is asked. */
        /* `is_active` travels with the code, and it is not a nicety.
           A snippet arrives at the destination holding the SOURCE's ciphertext
           and cannot be decrypted there until this export answers — and every
           request in that window runs it, fails the executor's integrity check
           and earns a strike. Three strikes sets `is_active = 0`
           (SnippetRepository::recordError), so by the time the re-key lands the
           row is switched OFF: correct code, never executed, and the custom
           post type it registers has no admin menu. Sending the source's own
           value is what lets importPlain() put the row back into the state it
           is in over there. */
        $rows = $wpdb->get_results(
            "SELECT name, code, code_hash, is_active FROM `{$table}` WHERE is_encrypted = 1 AND language = 'php' ORDER BY name ASC",
            ARRAY_A
        );

        $items     = [];
        $broken    = [];
        $oversize  = [];
        $bytes     = 0;
        $truncated = false;

        foreach ((array) $rows as $row) {
            $name = (string) ($row['name'] ?? '');
            if ($name === '') {
                continue;
            }

            $code = Security::decrypt((string) ($row['code'] ?? ''));

            /* JUDGED BY THE HASH, NOT BY EMPTINESS — see readable().
               Empty is the common way a row that cannot be decrypted here
               answers, but not the only one: AES-CBC on foreign ciphertext
               sometimes yields non-empty garbage with accidentally-valid
               padding. Sending THAT would be worse than sending nothing — the
               destination would overwrite its row with rubbish and report a
               successful re-key. */
            if (!self::readable((string) ($row['code'] ?? ''), (string) ($row['code_hash'] ?? ''))) {
                $broken[] = $name;
                continue;
            }

            /* Its own list, not `broken`. This row decrypts perfectly here —
               it is simply too big to carry — and calling it broken sends the
               user to the source to fix a decryption fault that does not
               exist. */
            if (strlen($code) > self::MAX_CODE_BYTES) {
                $oversize[] = $name;
                continue;
            }

            /* `continue`, not `break`. One row near the ceiling used to end the
               whole export, taking every smaller row after it — so a single
               large snippet could cost a site every other snippet it had, and
               nothing said which. Skipping just this one keeps going, and the
               flag still says the answer is short. */
            if ($bytes + strlen($code) > self::MAX_TOTAL_BYTES) {
                $truncated  = true;
                $oversize[] = $name;
                continue;
            }

            $bytes += strlen($code);
            $items[] = [
                'name'   => $name,
                'code'   => $code,
                'active' => (int) ($row['is_active'] ?? 1),
            ];
        }

        return [
            'items'     => $items,
            'broken'    => $broken,
            'oversize'  => $oversize,
            'truncated' => $truncated,
        ];
    }

    /**
     * THE DESTINATION SIDE: put them back under this install's key.
     *
     * Matched by `name`, re-encrypted with `Security::encrypt` (which reads
     * this install's own AUTH_KEY), and the hash rewritten from the plaintext
     * so the integrity check the executor runs can pass. A row whose plaintext
     * does not survive `CodeValidator`'s own hash is still written: the check
     * belongs to the executor, and refusing to write here would leave the row
     * holding the SOURCE's ciphertext, which is strictly worse than holding
     * code the executor will decline.
     *
     * Idempotent. Running it twice re-encrypts the same plaintext under the
     * same key, which is what makes it safe to call from a finalise stage that
     * a job may retry.
     *
     * THE SOURCE'S ADDRESS IS REWRITTEN IN THE CODE FIRST. The url_rewrite
     * stage moved every URL in the database — but it moved the CIPHERTEXT of
     * these rows, which no string search can see into, and the plaintext that
     * replaces it here comes straight from the source. So a snippet that
     * hard-codes `https://old.com/wp-json/...` or an absolute path on the old
     * server arrived still pointing there, the one place in the site the
     * rewrite never reached. The same pairs the rewrite used are applied here,
     * before the hash is taken, so the hash matches the code that is stored.
     * `$pairs` null means "the running clone job's", which is the ordinary
     * caller; an empty array means none.
     *
     * A FAILURE IS SAID, NOT FOLDED INTO A COUNT. `ok` is false whenever a row
     * could not be written, did not read back under this install's key, or was
     * not on this site at all — and `failed`/`errors` name which and why. The
     * caller decides whether that fails the run; it can no longer mistake it
     * for success.
     *
     * @param  array<int,array{name:string,code:string,active:int}> $items from exportPlain().
     * @param  array<int,array{0:string,1:string}>|null             $pairs SearchReplace pairs.
     * @return array{ok:bool, rekeyed:int, missing:array<int,string>,
     *               failed:array<int,string>, errors:array<int,string>}
     */
    public static function importPlain(array $items, ?array $pairs = null): array {
        global $wpdb;

        $table = Schema::snippetsTable();
        $out   = ['ok' => true, 'rekeyed' => 0, 'missing' => [], 'failed' => [], 'errors' => []];

        if (!self::tableExists($table)) {
            /* Snippets arrived and there is nowhere to put them. */
            if ($items) {
                $out['ok']       = false;
                $out['errors'][] = 'the snippets table does not exist on this site';
            }
            return $out;
        }

        if ($pairs === null) {
            $pairs = self::jobPairs();
        }

        foreach ($items as $item) {
            $name = (string) ($item['name'] ?? '');
            $code = (string) ($item['code'] ?? '');
            if ($name === '' || $code === '') {
                continue;
            }

            $code = self::rewriteCode($code, $pairs);

            $cipher = Security::encrypt($code);
            if ($cipher === '') {
                $out['failed'][] = $name;
                $out['errors'][] = sprintf('%s: could not be encrypted under this install key', $name);
                continue;
            }
            /* Defaults to ON for a source too old to send the field. That is
               the safe direction: the row is being re-keyed because its code
               arrived unreadable, and the reason it is off here is almost
               always the strike counter rather than a choice anybody made. */
            $active = array_key_exists('active', $item) ? (int) !empty($item['active']) : 1;

            $updated = $wpdb->update(
                $table,
                [
                    'code'         => $cipher,
                    /* Taken over the PLAINTEXT, which is what the executor
                       compares against after it decrypts. Rewritten rather than
                       carried from the source because the source's hash is only
                       correct if the plaintext survived the trip byte for byte
                       — and if it did not, a hash computed here fails honestly
                       instead of matching a string nobody can run. */
                    'code_hash'    => CodeValidator::generateHash($code),
                    'is_encrypted' => 1,
                    /* THE STATE THE SOURCE HAS IT IN, not the state this
                       install's strike counter left it in.
                       Between the database swap and this re-key the row held
                       the source's ciphertext, so every request that ran it
                       failed the executor's integrity check and earned a
                       strike; at three, recordError() sets `is_active = 0`. The
                       code is correct again by the time we get here, but a
                       switched-off snippet never runs — and a migrated site
                       came up with its custom post types unregistered and their
                       admin menus simply absent, which reads as content the
                       migration failed to bring rather than as a flag.
                       A snippet the source had genuinely disabled stays
                       disabled: this copies the source's value, it does not
                       force anything on. */
                    'is_active'    => $active,
                    /* And the strikes that were earned for a fault that no
                       longer exists. Left standing, the row is one ordinary
                       hiccup away from being switched off again — the counter
                       is cumulative and nothing else clears it. */
                    'error_count'  => 0,
                    'updated_at'   => current_time('mysql'),
                ],
                ['name' => $name],
                ['%s', '%s', '%d', '%d', '%d', '%s'],
                ['%s']
            );

            /* A refused UPDATE is a database error, not an absent row — it used
               to be filed under `missing`, which sent the user looking for a
               snippet that was there all along. */
            if ($updated === false) {
                $out['failed'][] = $name;
                $out['errors'][] = sprintf('%s: %s', $name, (string) $wpdb->last_error ?: 'the database refused the update');
                continue;
            }

            /* ZERO CHANGED ROWS IS NOT THE SAME AS NO SUCH ROW, and treating
               them alike reported a perfectly re-keyed snippet as one that
               never arrived. MySQL returns 0 from an UPDATE whose values all
               match what is already stored, which is exactly what a re-run of
               this idempotent step produces — and it got more likely the moment
               `is_active` and `error_count` joined the write, because a second
               pass changes nothing at all. So the row is asked for by name
               before it is called missing. */
            if ($updated === 0) {
                $exists = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM `{$table}` WHERE name = %s",
                    $name
                ));
                if ($exists === 0) {
                    /* Genuinely not here. The snippet was on the source and did
                       not cross — a truncated export, a table that was not
                       carried — which is a gap in the migration rather than in
                       this step, and is reported as one. */
                    $out['missing'][] = $name;
                    continue;
                }
            }

            /* READ BACK, the way the executor will. A write the database
               accepted is not yet a snippet that runs: this is the check that
               would catch a key that changed under the request, or a column
               that truncated the ciphertext. */
            $stored = $wpdb->get_row($wpdb->prepare(
                "SELECT code, code_hash FROM `{$table}` WHERE name = %s",
                $name
            ), ARRAY_A);
            if (!is_array($stored) || !self::readable((string) $stored['code'], (string) $stored['code_hash'])) {
                $out['failed'][] = $name;
                $out['errors'][] = sprintf('%s: was written but does not read back under this install key', $name);
                continue;
            }

            $out['rekeyed']++;
        }

        if ($out['missing']) {
            $out['errors'][] = sprintf('not on this site: %s', implode(', ', array_slice($out['missing'], 0, 6)));
        }
        $out['ok'] = !$out['failed'] && !$out['missing'];

        return $out;
    }

    /**
     * The source's addresses in snippet code, pointed here.
     *
     * Through `SearchReplace::apply`, so it is the same matcher, the same
     * boundaries and the same idempotency the database rewrite has — a
     * snippet re-keyed twice is not rewritten twice.
     *
     * @param array<int,array{0:string,1:string}> $pairs
     */
    public static function rewriteCode(string $code, array $pairs): string {
        if (!$pairs || $code === '') {
            return $code;
        }
        return SearchReplace::apply($code, $pairs);
    }

    /** The running clone's replacements, or none outside a clone. */
    private static function jobPairs(): array {
        $job = CloneJob::read();
        return $job === null ? [] : SearchReplace::forJob($job);
    }

    /**
     * WHICH SNIPPETS THE COPY BROUGHT SWITCHED ON — read the moment it lands.
     *
     * The clone copies this table byte for byte, so immediately after the swap
     * every row holds the SOURCE's `is_active`. What happens next is that the
     * rows hold the source's ciphertext too: until the re-key runs at the end
     * of finalising, every request that executes one fails the integrity check
     * and earns a strike, and three strikes sets `is_active = 0`
     * (SnippetRepository::recordError). The migration then finishes with
     * correct code that is never allowed to run — a custom post type with no
     * admin menu, which reads as content that did not arrive.
     *
     * importPlain() puts the flag back for every row it re-keys, and that
     * covers the ordinary case. It does NOT cover a row that was struck out
     * while its code happened to stay readable — nothing re-keys that one, so
     * nothing turns it back on. This pair does: the truth is read here, before
     * a single request can touch it, and written back at the end.
     *
     * @return array<string,int> snippet name => is_active as it arrived.
     */
    public static function captureActiveState(): array {
        global $wpdb;

        $table = Schema::snippetsTable();
        if (!self::tableExists($table)) {
            return [];
        }

        $rows = $wpdb->get_results(
            "SELECT name, is_active FROM `{$table}` WHERE language = 'php'",
            ARRAY_A
        );

        $state = [];
        foreach ((array) $rows as $row) {
            $name = (string) ($row['name'] ?? '');
            if ($name !== '') {
                $state[$name] = (int) !empty($row['is_active']);
            }
        }
        return $state;
    }

    /**
     * Put those flags back, and only where this migration moved them.
     *
     * Deliberately narrow. It writes a row ONLY when the state now differs from
     * the state that arrived, and only towards what arrived — so a snippet the
     * source had switched off stays off, and a row nobody touched is not
     * rewritten at all. `error_count` goes with it: the strikes were earned for
     * a fault that no longer exists, and left standing they put the row one
     * ordinary hiccup away from switching itself off again.
     *
     * @param  array<string,int> $state from captureActiveState().
     * @return array<int,string> the names actually put back on.
     */
    public static function restoreActiveState(array $state): array {
        global $wpdb;

        $table = Schema::snippetsTable();
        if (!$state || !self::tableExists($table)) {
            return [];
        }

        $restored = [];
        foreach ($state as $name => $wanted) {
            $name = (string) $name;
            if ($name === '') {
                continue;
            }

            $now = $wpdb->get_var($wpdb->prepare(
                "SELECT is_active FROM `{$table}` WHERE name = %s",
                $name
            ));
            /* Gone, or already as it should be. */
            if ($now === null || (int) !empty($now) === (int) $wanted) {
                continue;
            }

            $wpdb->update(
                $table,
                ['is_active' => (int) $wanted, 'error_count' => 0],
                ['name' => $name],
                ['%d', '%d'],
                ['%s']
            );
            if ((int) $wanted === 1) {
                $restored[] = $name;
            }
        }
        return $restored;
    }

    /**
     * Encrypted PHP snippets on THIS install that no longer decrypt.
     *
     * What is left over after a re-key: rows still holding another install's
     * ciphertext. Named so a migration can report them instead of leaving the
     * user to discover a dead admin menu on their own.
     *
     * @return array<int,string> snippet names.
     */
    public static function unreadable(): array {
        global $wpdb;

        $table = Schema::snippetsTable();
        if (!self::tableExists($table)) {
            return [];
        }

        $rows = $wpdb->get_results(
            "SELECT name, code, code_hash FROM `{$table}` WHERE is_encrypted = 1 AND language = 'php'",
            ARRAY_A
        );

        $dead = [];
        foreach ((array) $rows as $row) {
            if (!self::readable((string) ($row['code'] ?? ''), (string) ($row['code_hash'] ?? ''))) {
                $dead[] = (string) $row['name'];
            }
        }
        return $dead;
    }

    /**
     * Is this row's code really this row's code?
     *
     * AN EMPTY STRING IS NOT THE ONLY WAY A FOREIGN ROW FAILS, which is the
     * part that is easy to get wrong. `Security::decrypt` runs AES-CBC and then
     * checks PKCS#7 padding, and padding is a property of the DECRYPTED bytes —
     * so ciphertext from another install occasionally decrypts to non-empty
     * GARBAGE whose last bytes happen to form valid padding, rather than to ''.
     * It is roughly one row in two hundred, which on a site with a real snippet
     * library is not a hypothetical.
     *
     * Judged on '' alone, that row reads as fine: it is not reported as
     * unreadable, it is not re-keyed, and it is handed to the destination as if
     * it were the source's code. What actually happens then is that the
     * executor's own integrity check fails and the snippet silently does not
     * run — which is precisely the outcome this whole class exists to end,
     * arrived at by a different door.
     *
     * So the hash decides, not the emptiness. `code_hash` is taken over the
     * plaintext (see SnippetRepository), so it is the same question the
     * executor asks, asked early enough to do something about.
     *
     * A row with no hash at all predates that column and can only be judged the
     * old way.
     */
    public static function readable(string $stored, string $hash): bool {
        $plain = Security::decrypt($stored);

        if ($plain === '') {
            return false;
        }
        if ($hash === '') {
            return true;
        }

        return CodeValidator::verifyHash($plain, $hash);
    }

    /**
     * Does the table exist here?
     *
     * `SHOW TABLES LIKE` and not `information_schema`, because this runs on the
     * destination and the destination may be a trial sandbox on the SQLite
     * drop-in, which has no `information_schema` at all — see
     * Migration\Guard::databaseIsSupported. `SHOW TABLES` is one of the
     * statements that drop-in does translate.
     */
    private static function tableExists(string $table): bool {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table;
    }
}
