<?php
/**
 * WPOS Security Class
 *
 * Handles encryption, nonce verification, capability checks, and rate limiting.
 *
 * @package WPOS\Chat
 */

namespace WPOS\Chat;

defined('ABSPATH') || exit;

/**
 * Security and licensing handler
 */
class Security {

    /**
     * Encryption method
     */
    const ENCRYPTION_METHOD = 'aes-256-cbc';

    /**
     * Rate limit: requests per hour (high limit for admin tool)
     */
    const RATE_LIMIT = 10000;

    /**
     * Rate limit window in seconds
     */
    const RATE_LIMIT_WINDOW = 3600;

    /**
     * IV length for AES-256-CBC
     */
    const IV_LENGTH = 16;

    /**
     * v2 envelope (authenticated): "v2:" . base64(IV . tag . ciphertext),
     * AES-256-GCM. See encrypt().
     */
    const V2_PREFIX = 'v2:';
    const V2_METHOD = 'aes-256-gcm';
    const V2_IV_LENGTH = 12;
    const V2_TAG_LENGTH = 16;
    const V2_AAD = \WPOS\Core\LegacyProtocol::ENCRYPTION_AAD_V2;

    /**
     * Outage grace window (kanban #1172): how long a previously-validated site
     * keeps working after TRANSIENT validation failures — backend down/5xx,
     * DNS/SSL errors, rate limiting, an expired token that can't be refreshed
     * right now, a wiped object cache. Within this window of the last known-
     * good validation the site stays licensed and revalidation retries in the
     * background. Only an explicit "invalid/revoked" answer from the backend,
     * or a manual disconnect, detaches earlier.
     */
    const LICENSE_GRACE_PERIOD = 7 * DAY_IN_SECONDS;

    /**
     * Durable option holding the UNIX timestamp of the last time the license
     * was positively verified (backend said valid, or the signed token checked
     * out). Anchors the grace window above. An option — never a transient —
     * so cache flushes can't erase it.
     */
    const LICENSE_LAST_VALID_OPTION = 'wpos_license_last_valid_at';

    /**
     * Get the encryption key derived from WordPress salts
     *
     * SECURITY: If WordPress salts are undefined, generates and stores
     * a site-specific random key instead of using a hardcoded fallback.
     *
     * @return string
     */
    private static function getEncryptionKey(): string {
        if (defined('AUTH_KEY') && AUTH_KEY !== '' && AUTH_KEY !== 'put your unique phrase here') {
            $salt = AUTH_KEY;
        } else {
            $salt = self::getFallbackKey();
            if ($salt === '') {
                // No key at all (see getFallbackKey): encrypt() and decrypt()
                // refuse rather than use sha256('') as a key.
                return '';
            }
        }
        return hash('sha256', $salt, true);
    }

    /**
     * Get legacy static IV for backward compatibility
     * Used only for decrypting old data encrypted with static IV
     *
     * SECURITY: If WordPress salts are undefined, uses the site-specific
     * fallback key instead of a hardcoded default.
     *
     * @return string
     */
    private static function getLegacyIv(): string {
        if (defined('SECURE_AUTH_KEY') && SECURE_AUTH_KEY !== '' && SECURE_AUTH_KEY !== 'put your unique phrase here') {
            $salt = SECURE_AUTH_KEY;
        } else {
            $salt = self::getFallbackKey();
        }
        return substr(hash('sha256', $salt), 0, self::IV_LENGTH);
    }

    /**
     * Get or generate a site-specific fallback encryption key
     *
     * SECURITY: This replaces the old hard-coded default-key fallback.
     * Generates a random 64-character key on first use and stores it in wp_options.
     *
     * @return string
     */
    private static function getFallbackKey(): string {
        $key = get_option('wpos_encryption_fallback_key', '');
        if (!empty($key)) {
            return $key;
        }

        // Already found missing earlier in this request: every encrypt() and
        // decrypt() lands here, and each of them would otherwise repeat the
        // table read and the snippets probe below.
        if (self::$fallbackKeyMissing) {
            return '';
        }

        /* PG-001. An empty read is not proof the key is gone: a stale
           alloptions/object-cache entry answers '' for an option that is in
           the table. Generating here on such a miss replaced the one key that
           could read every encrypted value on the site. Ask the table itself
           before believing it. */
        $key = self::readOptionFromDb('wpos_encryption_fallback_key');
        if ($key !== '') {
            return $key;
        }

        /* Truly missing — but if anything is already encrypted, a new random
           key can never read it, and saving one would make the loss permanent
           (the old key could no longer be put back by restoring the option).
           Fail closed and say so; an administrator accepts a new key
           explicitly (acceptCurrentEncryptionKey()). */
        if (self::hasEncryptedData()) {
            self::$fallbackKeyMissing = true;
            return '';
        }

        return self::createFallbackKey();
    }

    /**
     * Generate, store and return a new fallback key. Only for a site that has
     * nothing encrypted yet, or an administrator accepting a new key.
     */
    private static function createFallbackKey(): string {
        // Generate a site-specific random key
        $key = wp_generate_password(64, true, true);
        update_option('wpos_encryption_fallback_key', $key, false);
        self::$fallbackKeyMissing = false;

        // Log warning — site should configure proper WordPress salts
        self::logEvent('encryption_fallback_generated', [
            'warning' => 'WordPress AUTH_KEY/SECURE_AUTH_KEY not configured. Generated site-specific fallback key.',
        ]);

        return $key;
    }

    /**
     * Option holding a fingerprint of the derived encryption key — an HMAC of
     * a fixed label under the key, never the key. PG-001: lets the plugin
     * notice that the key it is using now is not the one it encrypted with.
     */
    const KEY_CHECK_OPTION = 'wpos_enc_key_check';

    /**
     * Per-request memo: getFallbackKey() already found there is no key. In that
     * state every encrypt()/decrypt() would repeat a table read and a snippets
     * query, and the MCP auth path runs before authentication.
     */
    private static bool $fallbackKeyMissing = false;

    /**
     * @internal Forget the per-request memo. For tests, which change the key
     * inside one process; production state changes go through
     * createFallbackKey(), which clears it itself.
     */
    public static function resetEncryptionKeyMemo(): void {
        self::$fallbackKeyMissing = false;
    }

    /**
     * Option set while the current key can't read what was encrypted before.
     * Holds the reason and when it was first seen, so the change is logged
     * once rather than on every request.
     */
    const KEY_CHANGED_OPTION = 'wpos_encryption_key_changed';

    /** The machine-readable code every surface uses for this state. */
    const KEY_CHANGED_CODE = 'encryption_key_changed';

    /** Options written with encrypt(). */
    const ENCRYPTED_OPTIONS = [
        'wpos_mcp_api_key',
        'wpos_license_key',
        'wpos_figma_api_key',
        'wpos_figma_official_api_key',
        'wpos_stitch_api_key',
        'wpos_monday_api_key',
        'wpos_shutterstock_api_key',
        'wpos_woo_consumer_key',
        'wpos_woo_consumer_secret',
    ];

    /**
     * Read an option straight from the options table, past any cache.
     */
    private static function readOptionFromDb(string $name): string {
        global $wpdb;
        if (!isset($wpdb) || !is_object($wpdb) || !method_exists($wpdb, 'get_var')) {
            return '';
        }
        $value = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
            $name
        ));
        return is_string($value) ? $value : '';
    }

    /**
     * Whether anything on this site was already encrypted (and so depends on
     * the key staying the same).
     */
    private static function hasEncryptedData(): bool {
        if ((string) get_option(self::KEY_CHECK_OPTION, '') !== '') {
            return true;
        }
        foreach (self::ENCRYPTED_OPTIONS as $name) {
            if ((string) get_option($name, '') !== '') {
                return true;
            }
        }

        global $wpdb;
        if (isset($wpdb) && is_object($wpdb) && method_exists($wpdb, 'get_var')
            && class_exists(\WPOS\Database\Schema::class)) {
            $table = \WPOS\Database\Schema::snippetsTable();
            $suppress = method_exists($wpdb, 'suppress_errors') ? $wpdb->suppress_errors(true) : null;
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema
            $hit = $wpdb->get_var("SELECT 1 FROM {$table} WHERE is_encrypted = 1 LIMIT 1");
            if ($suppress !== null) {
                $wpdb->suppress_errors($suppress);
            }
            if ($hit) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when $cipher holds something and the current key can't read it.
     * decrypt() alone can't say this: it answers '' for "nothing stored" and
     * for "stored under another key" alike.
     */
    public static function isUndecryptable(string $cipher): bool {
        if ($cipher === '') {
            return false;
        }
        $plain = self::decrypt($cipher);
        return $plain === '' || !self::isPlainText($plain);
    }

    /**
     * Fingerprint of the key encrypt() would use now; '' when there is none.
     */
    private static function keyFingerprint(): string {
        $key = self::getEncryptionKey();
        if ($key === '') {
            return '';
        }
        return substr(hash_hmac('sha256', \WPOS\Core\LegacyProtocol::KEY_CHECK_LABEL, $key), 0, 32);
    }

    /**
     * @return string[] Names of encrypted options the current key can't read.
     */
    private static function undecryptableOptions(): array {
        $out = [];
        foreach (self::ENCRYPTED_OPTIONS as $name) {
            $value = get_option($name, '');
            if (is_string($value) && self::isUndecryptable($value)) {
                $out[] = $name;
            }
        }
        return $out;
    }

    /**
     * Has the encryption key changed under data encrypted with the old one?
     *
     * PG-001 / PG-002. Everything encrypted — PHP snippet code, the MCP key,
     * the licence key, connector keys — is encrypted with a key derived from
     * AUTH_KEY (or the fallback option). When that changes (a salt reset, a
     * host config change, a lost fallback option) every one of those values
     * reads back as '' and, before this, nothing said why: snippets were
     * auto-disabled as "Code integrity check failed" and the MCP key was
     * silently replaced.
     *
     * Compares the stored fingerprint with the current key's. On a site that
     * has no fingerprint yet (written before this check existed) it stamps one
     * only if the encrypted options AND the encrypted PHP snippet rows still
     * decrypt; if they don't, the key had already changed. The first detection is logged once; the state clears by
     * itself if the old key comes back, or when an administrator accepts the
     * new key (acceptCurrentEncryptionKey()).
     *
     * @return array{changed: bool, code: ?string, reason: ?string, detected_at: ?string, unreadable_options: string[], unreadable_snippets: string[], message: ?string, reconnect: ?string[]}
     */
    public static function encryptionKeyState(): array {
        $current = self::keyFingerprint();
        $stored = (string) get_option(self::KEY_CHECK_OPTION, '');

        /* PG-100: the key changed but the previous one is still derivable
           (WPOS_PREVIOUS_KEYS, or the fallback option after AUTH_KEY was
           set). Move everything it reads to the current key while it can:
           here only from cron, WP-CLI or an administrator; a visitor's
           request schedules it (maybeReencryptUnderCurrentKey()). */
        if ($current !== '' && ($stored === '' || !hash_equals($stored, $current))
            && self::maybeReencryptUnderCurrentKey(self::canReencryptInline()) === 'done') {
            $stored = (string) get_option(self::KEY_CHECK_OPTION, '');
        }

        $unreadable = self::undecryptableOptions();
        $unreadableSnippets = [];

        $reason = null;
        if ($current === '') {
            $reason = 'key_missing';
        } elseif ($stored !== '' && !hash_equals($stored, $current)) {
            $reason = 'key_mismatch';
        } elseif ($stored === '') {
            /* First run on a site with no fingerprint yet. Stamp only when
               EVERYTHING still decrypts — the options and the encrypted PHP
               snippet rows. A site the old ensureMcpApiKey() already "healed"
               (MCP key re-minted, licence re-entered) reads fine on the
               options alone while its snippets are dead; stamping it would
               bless the new key with no notice. */
            $unreadableSnippets = self::unreadableSnippets();
            if ($unreadable !== [] || $unreadableSnippets !== []) {
                $reason = 'undecryptable_data';
            } else {
                update_option(self::KEY_CHECK_OPTION, $current, true);
            }
        }

        $flag = get_option(self::KEY_CHANGED_OPTION, []);
        $flag = is_array($flag) ? $flag : [];
        if ($reason !== null) {
            if (($flag['reason'] ?? null) !== $reason) {
                $flag = ['reason' => $reason, 'detected_at' => gmdate('c')];
                update_option(self::KEY_CHANGED_OPTION, $flag, false);
                self::logEventAlways(self::KEY_CHANGED_CODE, [
                    'reason' => $reason,
                    'unreadable_options' => $unreadable,
                    'unreadable_snippets' => count($unreadableSnippets),
                ]);
            }
        } elseif ($flag !== []) {
            delete_option(self::KEY_CHANGED_OPTION);
            self::logEventAlways('encryption_key_restored');
            $flag = [];
        }

        return [
            'changed' => $reason !== null,
            'code' => $reason !== null ? self::KEY_CHANGED_CODE : null,
            'reason' => $reason,
            'detected_at' => $flag['detected_at'] ?? null,
            'unreadable_options' => $reason !== null ? $unreadable : [],
            // Only counted on the first-run check (a full decrypt of every
            // snippet row); after a fingerprint mismatch, all of them are.
            'unreadable_snippets' => $unreadableSnippets,
            'message' => $reason !== null ? self::keyChangedMessage() : null,
            'reconnect' => $reason !== null ? self::reconnectSteps() : null,
        ];
    }

    /** What happened and what it means, for the notice, health and the agent. */
    public static function keyChangedMessage(): string {
        return 'The site\'s encryption key changed (WordPress AUTH_KEY in wp-config.php, or the '
            . 'wpos_encryption_fallback_key option), so data WPOS encrypted before - PHP snippet '
            . 'code, the MCP key, the licence key, connector keys - can\'t be read. Affected PHP snippets '
            . 'are not running but have NOT been disabled. WPOS chat and agent tools stop working until '
            . 'this is fixed: the MCP key is no longer replaced automatically. Restore the previous key '
            . 'to recover everything; otherwise follow the reconnect steps.';
    }

    /**
     * How an administrator gets the site connected again when the old key
     * can't be restored. Opening the chat no longer re-mints the MCP key by
     * itself (that hid the problem), so this has to be spelled out.
     *
     * @return string[]
     */
    public static function reconnectSteps(): array {
        return [
            'If you can, put the previous AUTH_KEY back in wp-config.php (or restore the '
                . 'wpos_encryption_fallback_key option from a backup). Everything recovers by itself; stop here.',
            'If the new AUTH_KEY must stay but you still have the previous one, add '
                . 'define(\'WPOS_PREVIOUS_KEYS\', \'<previous AUTH_KEY>\'); to wp-config.php and load any wp-admin '
                . 'page: WPOS re-encrypts every snippet (active or switched off), revision and stored key under the '
                . 'new key. Remove the line once this notice is gone.',
            'Otherwise, in wp-admin click "Accept the new key and reconnect" on the red WPOS notice (shown to '
                . 'administrators on every admin page). That drops the unreadable MCP key, issues a new one and '
                . 'sends it to WPOS.',
            'Open WPOS AI > Chat. If it asks you to connect, paste your licence key from the WPOS dashboard: '
                . 'saving it registers the new MCP key with WPOS. Then reconnect any connectors (Figma, Stitch, '
                . 'monday.com, WooCommerce) from the chat settings.',
            'Re-save the code of each affected PHP snippet (WPOS AI > Snippets), or have the agent rewrite it. '
                . 'Until then they stay active but do not run.',
        ];
    }

    /**
     * Names of encrypted PHP snippet rows the current key can't read. Empty
     * when there are none or the table isn't there.
     *
     * @return string[]
     */
    private static function unreadableSnippets(): array {
        if (!class_exists(Migration\Snippets::class)) {
            return [];
        }
        try {
            return Migration\Snippets::unreadable();
        } catch (\Throwable $e) {
            // Can't tell: don't stamp a fingerprint we can't vouch for.
            return ['(snippets table unreadable)'];
        }
    }

    /**
     * Mark the encrypted PHP snippet rows the current key can't read as
     * encryption_key_changed. IDs marked; [] when there is no table.
     *
     * @return int[]
     */
    private static function markUnreadableSnippets(): array {
        if (!class_exists(\WPOS\Database\SnippetRepository::class)) {
            return [];
        }
        try {
            return (new \WPOS\Database\SnippetRepository())
                ->markUnreadableAsKeyChanged(\WPOS\Snippet\SnippetHooks::KEY_CHANGED_ERROR);
        } catch (\Throwable $e) {
            self::logEventAlways('snippet_mark_failed', ['error' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * True when the site has a fingerprint and it is the current key's: the
     * key has NOT changed. A snippet whose ciphertext decrypts but fails its
     * hash under this key is then an integrity failure, not a key change.
     */
    public static function keyMatchesFingerprint(): bool {
        $stored = (string) get_option(self::KEY_CHECK_OPTION, '');
        $current = self::keyFingerprint();
        return $stored !== '' && $current !== '' && hash_equals($stored, $current);
    }

    /**
     * The error every encrypted write returns when there is no usable key
     * (encrypt() answered '' for a non-empty value). Never write '' over a
     * stored value in that state: the old ciphertext is still recoverable.
     */
    public static function encryptionUnavailableError(): \WP_Error {
        return new \WP_Error(
            self::KEY_CHANGED_CODE,
            'This site\'s encryption key is missing or changed, so the value can\'t be stored encrypted and '
                . 'nothing was saved. An administrator must restore the previous key or accept the new one from '
                . 'the WPOS notice in wp-admin first.',
            ['status' => 409]
        );
    }

    /**
     * update_option() for an encrypted secret, refusing to store '' for a
     * non-empty value (no usable key). The existing option is left as it was.
     * The value is trimmed first (normaliseSecret()).
     */
    public static function updateEncryptedOption(string $name, string $value): bool {
        $value = self::normaliseSecret($value);
        $cipher = self::encrypt($value);
        if ($cipher === '' && $value !== '') {
            self::logEventAlways('encrypted_write_refused', ['option' => $name]);
            return false;
        }
        update_option($name, $cipher);
        return true;
    }

    /**
     * An administrator accepts the key in use now as the site's key.
     *
     * Creates a fallback key if there is none, drops an MCP key the current key
     * can't read (so a fresh one can be minted and handed to the backend), and
     * re-stamps the fingerprint. Snippet code and other values encrypted under
     * the old key stay unreadable until they are saved again; nothing is
     * deleted beyond the dead MCP key.
     *
     * @return array{mcp_key_dropped: bool, fallback_key_created: bool, snippets_marked: int[]}
     */
    public static function acceptCurrentEncryptionKey(): array {
        $created = false;
        if (self::keyFingerprint() === '') {
            self::createFallbackKey();
            $created = true;
        }

        /* PG-100: while an old key is still derivable, move everything it
           can read to the key being accepted (options, every PHP snippet
           row active or not, and their revisions). What it rescues is not
           dropped or marked below. */
        $rekeyed = self::reencryptUnderCurrentKey();

        $dropped = false;
        $mcp = get_option('wpos_mcp_api_key', '');
        if (is_string($mcp) && self::isUndecryptable($mcp)) {
            delete_option('wpos_mcp_api_key');
            $dropped = true;
        }

        /* Before re-stamping: once the fingerprint matches, a v1 snippet row
           still under the old key that decrypts to padding-valid garbage
           would read as an integrity failure, get three strikes and be
           auto-disabled (PG-001 again). Mark those rows so they stay
           "cannot run" until their code is re-saved. */
        $marked = self::markUnreadableSnippets();

        update_option(self::KEY_CHECK_OPTION, self::keyFingerprint(), true);
        delete_option(self::KEY_CHANGED_OPTION);
        self::logEventAlways('encryption_key_accepted', [
            'mcp_key_dropped' => $dropped,
            'fallback_key_created' => $created,
            'snippets_marked' => count($marked),
            'snippets_reencrypted' => count($rekeyed['snippets']),
        ]);

        return [
            'mcp_key_dropped' => $dropped,
            'fallback_key_created' => $created,
            'snippets_marked' => $marked,
            'reencrypted' => $rekeyed,
        ];
    }

    /**
     * Constant an operator can define in wp-config.php with the site's
     * previous key material: the old AUTH_KEY, or the old
     * wpos_encryption_fallback_key value. One string, an array, or
     * several separated by new lines. Remove it once the notice is gone.
     */
    const PREVIOUS_KEYS_CONSTANT = 'WPOS_PREVIOUS_KEYS';

    /** Option remembering which (current key, previous keys) pair was already re-encrypted, so it runs once. */
    const REKEY_DONE_OPTION = 'wpos_enc_rekey_done';

    /**
     * Derived keys, other than the current one, that may have encrypted what
     * is stored (PG-100):
     *  - each value in WPOS_PREVIOUS_KEYS;
     *  - the fallback option, when AUTH_KEY is what the key comes from now:
     *    the site encrypted under that option before AUTH_KEY was set.
     * Never returned to callers; see withPreviousKeys().
     *
     * @return string[]
     */
    private static function previousEncryptionKeys(): array {
        $salts = [];
        if (defined(self::PREVIOUS_KEYS_CONSTANT)) {
            $configured = constant(self::PREVIOUS_KEYS_CONSTANT);
            if (is_string($configured)) {
                $configured = preg_split('/\r\n|\r|\n/', $configured) ?: [];
            }
            foreach ((array) $configured as $salt) {
                if (is_string($salt) && $salt !== '') {
                    $salts[] = $salt;
                }
            }
        }
        if (defined('AUTH_KEY') && AUTH_KEY !== '' && AUTH_KEY !== 'put your unique phrase here') {
            $fallback = (string) get_option('wpos_encryption_fallback_key', '');
            if ($fallback === '') {
                $fallback = self::readOptionFromDb('wpos_encryption_fallback_key');
            }
            if ($fallback !== '') {
                $salts[] = $fallback;
            }
        }

        $current = self::getEncryptionKey();
        $keys = [];
        foreach ($salts as $salt) {
            $key = hash('sha256', $salt, true);
            if ($current !== '' && hash_equals($current, $key)) {
                continue;
            }
            $keys[bin2hex($key)] = $key;
        }
        return array_values($keys);
    }

    /** Whether any previous key is derivable now. */
    public static function hasPreviousEncryptionKeys(): bool {
        return self::previousEncryptionKeys() !== [];
    }

    /**
     * Try each previous key. $attempt gets a decrypt callable bound to one key
     * and answers the plaintext it accepts (checked against a hash, or looks
     * like text) or ''. The first accepted plaintext wins; '' when none.
     *
     * @param callable(callable(string):string):string $attempt
     */
    public static function withPreviousKeys(callable $attempt): string {
        foreach (self::previousEncryptionKeys() as $key) {
            $plain = (string) $attempt(static fn (string $cipher): string => self::decryptUnderKey($cipher, $key));
            if ($plain !== '') {
                return $plain;
            }
        }
        return '';
    }

    /**
     * PG-100. Re-encrypt, under the current key, everything a previous key
     * (previousEncryptionKeys()) can still read: the encrypted options and,
     * through SnippetRepository, every encrypted PHP snippet row (active or
     * switched off) and every encrypted snippet revision. Before this only
     * active snippets got re-saved by hand after a key change; switched-off
     * ones stayed under the old key and became unreadable for good once that
     * key was gone.
     *
     * Nothing is written when there is no current key or no previous key, and
     * a value is only replaced by its own plaintext re-encrypted (a snippet's
     * against its code_hash, a secret by looking like text).
     *
     * @param float|null $deadline microtime(true) after which the snippet and
     *                            revision passes stop; complete is then false
     *                            and a later call carries on.
     * @return array{options: string[], snippets: int[], revisions: int[], unreadable_snippets: int[], complete: bool}
     */
    public static function reencryptUnderCurrentKey(?float $deadline = null): array {
        $out = ['options' => [], 'snippets' => [], 'revisions' => [], 'unreadable_snippets' => [], 'complete' => true];
        if (self::keyFingerprint() === '' || !self::hasPreviousEncryptionKeys()) {
            return $out;
        }

        foreach (self::ENCRYPTED_OPTIONS as $name) {
            $value = get_option($name, '');
            if (!is_string($value) || !self::isUndecryptable($value)) {
                continue;
            }
            $plain = self::withPreviousKeys(static function (callable $decrypt) use ($value): string {
                $p = $decrypt($value);
                return ($p !== '' && self::isPlainText($p)) ? $p : '';
            });
            if ($plain !== '' && self::updateEncryptedOption($name, $plain)) {
                $out['options'][] = $name;
            }
        }

        if (class_exists(\WPOS\Database\SnippetRepository::class)) {
            try {
                $snippets = (new \WPOS\Database\SnippetRepository())->reencryptUnderCurrentKey($deadline);
                $out['complete'] = $snippets['complete'];
                $out['snippets'] = $snippets['reencrypted'];
                $out['revisions'] = $snippets['revisions'];
                $out['unreadable_snippets'] = $snippets['unreadable'];
            } catch (\Throwable $e) {
                self::logEventAlways('snippet_reencrypt_failed', ['error' => $e->getMessage()]);
            }
        }

        if ($out['options'] !== [] || $out['snippets'] !== [] || $out['revisions'] !== []) {
            self::logEventAlways('encryption_reencrypted', [
                'options' => $out['options'],
                'snippets' => count($out['snippets']),
                'revisions' => count($out['revisions']),
                'still_unreadable_snippets' => count($out['unreadable_snippets']),
            ]);
        }
        return $out;
    }

    /** WP-Cron hook that re-encrypts outside a visitor's request (PG-100). */
    const REKEY_CRON_HOOK = 'wpos_reencrypt_under_current_key';

    /** Lock option: one re-encryption at a time (value: when it was taken). */
    const REKEY_LOCK_OPTION = 'wpos_enc_rekey_lock';

    /** A lock older than this is taken to be from a run that died. */
    const REKEY_LOCK_TTL = 300;

    /** Seconds one run may spend on snippet rows and revisions before it stops and reschedules (cron, WP-CLI). */
    const REKEY_TIME_BUDGET = 20.0;

    /** The same, inside an administrator's wp-admin page load: short, cron does the rest. */
    const REKEY_ADMIN_TIME_BUDGET = 2.5;

    /**
     * Token for the (current key, previous keys) pair; '' when there is
     * nothing to re-encrypt with.
     */
    private static function rekeyToken(): string {
        $current = self::keyFingerprint();
        $previous = self::previousEncryptionKeys();
        if ($current === '' || $previous === []) {
            return '';
        }
        $marks = array_map(static fn (string $k): string => substr(hash_hmac('sha256', \WPOS\Core\LegacyProtocol::KEY_CHECK_LABEL, $k), 0, 32), $previous);
        sort($marks);
        return hash('sha256', $current . '|' . implode('|', $marks));
    }

    /**
     * May this request do the re-encryption itself? WP-CLI, WP-Cron, or an
     * administrator in wp-admin. Never a visitor's page request: that one
     * only schedules it.
     */
    private static function canReencryptInline(): bool {
        if (defined('WP_CLI') && WP_CLI) {
            return true;
        }
        if (function_exists('wp_doing_cron') && wp_doing_cron()) {
            return true;
        }
        return function_exists('is_admin') && is_admin()
            && !self::isBackgroundAdminRequest()
            && function_exists('current_user_can') && current_user_can('manage_options');
    }

    /**
     * admin-ajax (heartbeat included) and REST requests: is_admin() can be
     * true for them, but nobody waits on a page there, so they only schedule.
     */
    private static function isBackgroundAdminRequest(): bool {
        return (function_exists('wp_doing_ajax') && wp_doing_ajax())
            || (defined('REST_REQUEST') && REST_REQUEST);
    }

    /** Time budget for an inline run: the full one for cron/CLI, a short one in wp-admin. */
    private static function inlineBudget(): float {
        if ((defined('WP_CLI') && WP_CLI) || (function_exists('wp_doing_cron') && wp_doing_cron())) {
            return self::REKEY_TIME_BUDGET;
        }
        return self::REKEY_ADMIN_TIME_BUDGET;
    }

    /** Schedule one WP-Cron run unless one is already queued. */
    private static function scheduleReencrypt(): void {
        if (function_exists('wp_next_scheduled') && function_exists('wp_schedule_single_event')
            && !wp_next_scheduled(self::REKEY_CRON_HOOK)) {
            wp_schedule_single_event(time() + 10, self::REKEY_CRON_HOOK);
        }
    }

    /**
     * Take the lock. add_option() is what makes it atomic (it fails when the
     * unique option_name exists); a lock older than REKEY_LOCK_TTL is
     * cleared first.
     */
    private static function acquireRekeyLock(): bool {
        $since = (int) get_option(self::REKEY_LOCK_OPTION, 0);
        if ($since > 0 && time() - $since < self::REKEY_LOCK_TTL) {
            return false;
        }
        if ($since > 0) {
            delete_option(self::REKEY_LOCK_OPTION);
        }
        return add_option(self::REKEY_LOCK_OPTION, (string) time(), '', 'no');
    }

    /**
     * PG-100. Re-encrypt under the current key while a previous key is
     * derivable and the stamped key is not the current one, once per key
     * pair.
     *
     * A visitor's request ($inline false) only schedules a single WP-Cron
     * event. Cron, WP-CLI and administrators on admin_init run it, under a
     * lock so only one runs, and time-bounded: a run that does not finish
     * reschedules itself and the next one carries on (rows already moved
     * read fine and are skipped). When it finishes and nothing is left
     * unreadable, the current key is adopted.
     *
     * @return string 'none' (nothing to do), 'scheduled', 'locked', 'partial' or 'done'
     */
    public static function maybeReencryptUnderCurrentKey(bool $inline): string {
        $current = self::keyFingerprint();
        $stored = (string) get_option(self::KEY_CHECK_OPTION, '');
        if ($current === '' || ($stored !== '' && hash_equals($stored, $current))) {
            return 'none';
        }
        $token = self::rekeyToken();
        if ($token === '' || hash_equals((string) get_option(self::REKEY_DONE_OPTION, ''), $token)) {
            return 'none';
        }
        if (!$inline) {
            self::scheduleReencrypt();
            return 'scheduled';
        }
        if (!self::acquireRekeyLock()) {
            return 'locked';
        }
        try {
            $result = self::reencryptUnderCurrentKey(microtime(true) + self::inlineBudget());
            if (!$result['complete']) {
                self::scheduleReencrypt();
                return 'partial';
            }
            update_option(self::REKEY_DONE_OPTION, $token, false);
            if (self::undecryptableOptions() === [] && self::unreadableSnippets() === []) {
                update_option(self::KEY_CHECK_OPTION, $current, true);
                self::logEventAlways('encryption_key_adopted', ['after' => 'reencrypt']);
            }
            return 'done';
        } finally {
            delete_option(self::REKEY_LOCK_OPTION);
        }
    }

    /** WP-Cron callback for REKEY_CRON_HOOK. */
    public static function runScheduledReencrypt(): void {
        self::maybeReencryptUnderCurrentKey(true);
    }

    /**
     * admin_init callback: an administrator's page load may do a short slice
     * (REKEY_ADMIN_TIME_BUDGET) and leave the rest to cron; admin-ajax,
     * heartbeat and REST only schedule.
     */
    public static function reencryptOnAdminInit(): void {
        if (!function_exists('current_user_can') || !current_user_can('manage_options')) {
            return;
        }
        self::maybeReencryptUnderCurrentKey(!self::isBackgroundAdminRequest());
    }

    /**
     * Encrypt a value.
     *
     * Writes the authenticated v2 envelope: "v2:" . base64(IV(12) . tag(16) .
     * ciphertext), AES-256-GCM under a subkey of the site key. A wrong key or
     * a modified value then fails to decrypt instead of "succeeding" with
     * garbage, which the v1 format (AES-256-CBC, no MAC) does about 1 time in
     * 256: padding is checked on the decrypted bytes, and a wrong key leaves
     * valid padding by chance (PG-001 review). v1 values are still read.
     *
     * Rollback: a plugin version older than this one can't read v2 values.
     * Define WPOS_ENCRYPTION_V1 as true in wp-config.php before rolling
     * back (and re-save what was written since) to keep writing v1.
     *
     * @param string $value The value to encrypt
     * @return string The encrypted value; '' when there is no usable key
     */
    public static function encrypt(string $value): string {
        if (empty($value)) {
            return '';
        }

        $key = self::getEncryptionKey();
        if ($key === '') {
            return ''; // No usable key (PG-001): refuse rather than encrypt under a throwaway one.
        }

        if (self::writesV2()) {
            $iv = random_bytes(self::V2_IV_LENGTH);
            $tag = '';
            $encrypted = openssl_encrypt(
                $value,
                self::V2_METHOD,
                self::v2Key($key),
                OPENSSL_RAW_DATA,
                $iv,
                $tag,
                self::V2_AAD,
                self::V2_TAG_LENGTH
            );
            if ($encrypted === false || strlen($tag) !== self::V2_TAG_LENGTH) {
                return '';
            }
            return self::V2_PREFIX . base64_encode($iv . $tag . $encrypted);
        }

        // v1: random IV + AES-256-CBC, format base64(IV . ciphertext).
        $iv = openssl_random_pseudo_bytes(self::IV_LENGTH);

        $encrypted = openssl_encrypt(
            $value,
            self::ENCRYPTION_METHOD,
            $key,
            OPENSSL_RAW_DATA,
            $iv
        );

        if ($encrypted === false) {
            return '';
        }

        // Prepend IV to encrypted data
        return base64_encode($iv . $encrypted);
    }

    /** Write the v2 (GCM) envelope? Not when the operator pinned v1 or GCM is missing. */
    private static function writesV2(): bool {
        if (defined('WPOS_ENCRYPTION_V1') && WPOS_ENCRYPTION_V1) {
            return false;
        }
        return in_array(self::V2_METHOD, openssl_get_cipher_methods(), true);
    }

    /** The v2 key: a subkey of the site key, so CBC and GCM never share one. */
    private static function v2Key(string $key): string {
        return hash_hmac('sha256', \WPOS\Core\LegacyProtocol::ENCRYPTION_CONTEXT_V2, $key, true);
    }

    /**
     * Decrypt a value
     *
     * Reads the v2 envelope (authenticated: a wrong key or a changed byte
     * gives ''), the v1 format (random IV prepended) and the legacy format
     * (static IV). v1 and legacy are unauthenticated: a wrong key can return
     * garbage instead of ''. Callers holding a secret use decryptSecret();
     * snippet code is checked against its code_hash.
     *
     * @param string $encryptedValue The encrypted value
     * @return string The decrypted value; '' when it can't be read
     */
    public static function decrypt(string $encryptedValue): string {
        if (empty($encryptedValue)) {
            return '';
        }

        $key = self::getEncryptionKey();
        if ($key === '') {
            return '';
        }

        return self::decryptUnderKey($encryptedValue, $key);
    }

    /**
     * decrypt() under a given derived key (the current one, or a previous one
     * from previousEncryptionKeys()).
     */
    private static function decryptUnderKey(string $encryptedValue, string $key): string {
        if ($encryptedValue === '' || $key === '') {
            return '';
        }

        if (strncmp($encryptedValue, self::V2_PREFIX, strlen(self::V2_PREFIX)) === 0) {
            $decoded = base64_decode(substr($encryptedValue, strlen(self::V2_PREFIX)), true);
            $head = self::V2_IV_LENGTH + self::V2_TAG_LENGTH;
            if ($decoded === false || strlen($decoded) <= $head) {
                return '';
            }
            $decrypted = openssl_decrypt(
                substr($decoded, $head),
                self::V2_METHOD,
                self::v2Key($key),
                OPENSSL_RAW_DATA,
                substr($decoded, 0, self::V2_IV_LENGTH),
                substr($decoded, self::V2_IV_LENGTH, self::V2_TAG_LENGTH),
                self::V2_AAD
            );
            // Never fall through to v1: a v2 value that fails is unreadable.
            return $decrypted !== false ? $decrypted : '';
        }

        $decoded = base64_decode($encryptedValue);
        if ($decoded === false) {
            return '';
        }

        // Check if this is new format (IV prepended) or legacy format
        // New format: IV (16 bytes) + encrypted data (variable length)
        // Legacy format: encrypted data only (base64 of base64)
        if (strlen($decoded) > self::IV_LENGTH) {
            // Try new format first: extract IV from beginning
            $iv = substr($decoded, 0, self::IV_LENGTH);
            $ciphertext = substr($decoded, self::IV_LENGTH);

            $decrypted = openssl_decrypt(
                $ciphertext,
                self::ENCRYPTION_METHOD,
                $key,
                OPENSSL_RAW_DATA,
                $iv
            );

            if ($decrypted !== false) {
                return $decrypted;
            }
        }

        // Try legacy format (static IV, base64 encoded ciphertext)
        $decrypted = openssl_decrypt(
            $decoded,
            self::ENCRYPTION_METHOD,
            $key,
            0,
            self::getLegacyIv()
        );

        return $decrypted !== false ? $decrypted : '';
    }

    /**
     * decrypt() for a stored secret (API key, licence key, token): '' unless
     * the result looks like text.
     *
     * A v1 value read under the wrong key comes back as random bytes about 1
     * time in 256 instead of ''. Without this check the garbage reads as a
     * valid key: the site looks connected, the key comparison fails, and the
     * "key changed" state is never raised for that value.
     *
     * "Looks like text" is valid UTF-8 with no control characters (C0, DEL,
     * C1), so a key pasted with a non-ASCII character (an NBSP, an accented
     * letter) that sanitize_text_field() kept still reads. Random bytes almost
     * never pass: one padding-valid garbage block is 15+ bytes, and a random
     * byte string that long is valid control-free UTF-8 well under 1 time in
     * 100,000 (about 1 in 200,000 measured at 15 bytes). The result is trimmed
     * like a value being saved (normaliseSecret()), so a key stored with a
     * stray NBSP before that was done on save is usable too.
     */
    public static function decryptSecret(string $encryptedValue): string {
        $plain = self::decrypt($encryptedValue);
        if ($plain === '' || !self::isPlainText($plain)) {
            return '';
        }
        return self::normaliseSecret($plain);
    }

    /**
     * Valid UTF-8 with no control characters (C0, DEL, C1).
     */
    public static function isPlainText(string $value): bool {
        return preg_match('/^[^\x{0000}-\x{001F}\x{007F}-\x{009F}]*$/uD', $value) === 1;
    }

    /**
     * Trim a secret before it is stored or used: ASCII and Unicode whitespace
     * (NBSP, the other Zs spaces, line/paragraph separators) and zero-width
     * characters (ZWSP, ZWNJ, ZWJ, word joiner, BOM), which a key pasted from
     * a web page or document often carries and sanitize_text_field() keeps.
     * Invalid UTF-8 is only trim()med.
     */
    public static function normaliseSecret(string $value): string {
        $trimmed = preg_replace('/^[\s\p{Z}\x{200B}-\x{200D}\x{2060}\x{FEFF}]+|[\s\p{Z}\x{200B}-\x{200D}\x{2060}\x{FEFF}]+$/u', '', $value);
        return is_string($trimmed) ? $trimmed : trim($value);
    }

    /**
     * Sanitize callback for encrypting options
     *
     * @param mixed $value The value to encrypt
     * @return string The encrypted value
     */
    public static function encryptOption($value): string {
        if (empty($value) || !is_string($value)) {
            return '';
        }
        $sanitized = self::normaliseSecret(sanitize_text_field($value));
        return self::encrypt($sanitized);
    }

    /**
     * Create a sanitize callback that preserves existing value if new value is empty
     *
     * @param string $optionName The option name to preserve
     * @return callable The sanitize callback
     */
    public static function createPreservingSanitizeCallback(string $optionName): callable {
        return function ($value) use ($optionName) {
            // If new value is empty, preserve the existing value
            if (empty($value) || !is_string($value) || trim($value) === '') {
                return get_option($optionName, '');
            }
            $sanitized = self::normaliseSecret(sanitize_text_field($value));
            if ($sanitized === '') {
                return get_option($optionName, '');
            }
            $encrypted = self::encrypt($sanitized);
            if ($encrypted === '' && $sanitized !== '') {
                /* PG-001: no usable encryption key. Keep what is stored (it
                   may still be recoverable with the old key) and say why. */
                self::logEventAlways('encrypted_write_refused', ['option' => $optionName]);
                if (function_exists('add_settings_error')) {
                    add_settings_error($optionName, self::KEY_CHANGED_CODE, self::encryptionUnavailableError()->get_error_message());
                }
                return get_option($optionName, '');
            }
            return $encrypted;
        };
    }

    /**
     * Create a sanitize callback for booleans that preserves existing value
     * when the field is absent from the form submission (cross-tab save).
     *
     * @param string $optionName The option name to preserve
     * @param bool $default Default value if option doesn't exist
     * @return callable The sanitize callback
     */
    public static function createPreservingBooleanCallback(string $optionName, bool $default = true): callable {
        return function ($value) use ($optionName, $default) {
            // If value is null and the field wasn't in the POST data,
            // this is a cross-tab save — preserve the existing value
            if ($value === null && !isset($_POST[$optionName])) {
                return get_option($optionName, $default);
            }
            return rest_sanitize_boolean($value);
        };
    }

    /**
     * Create a sanitize callback for URLs that preserves existing value
     * when the field is absent from the form submission (cross-tab save).
     *
     * @param string $optionName The option name to preserve
     * @return callable The sanitize callback
     */
    public static function createPreservingUrlCallback(string $optionName): callable {
        return function ($value) use ($optionName) {
            // If value is null and the field wasn't in the POST data,
            // this is a cross-tab save — preserve the existing value
            if ($value === null && !isset($_POST[$optionName])) {
                return get_option($optionName, '');
            }
            return esc_url_raw($value);
        };
    }

    /** Per-WordPress-user licence key. See getLicenseKey() for why. */
    const USER_LICENSE_META = 'wpos_license_key';

    /**
     * The licence key for whoever is asking.
     *
     * A WordPress site used to hold exactly ONE key, in wp_options, shared by
     * everybody who signed in. That is why an owner pasting theirs made the site
     * read as "already connected" for the manager and every operator, and why a
     * manager pasting theirs put their key behind the owner's session too: one
     * slot, and the last writer took it.
     *
     * The key now belongs to the PERSON. It lives in user meta on the WordPress
     * account that entered it, so three people on one site hold three keys and
     * none of them can overwrite another.
     *
     * THE SITE OPTION IS STILL THERE, and is still the answer when nobody is
     * asking. Cron, the revalidation sweep and every backend-authenticated
     * endpoint run with no logged-in user at all — get_current_user_id() is 0 —
     * and they need the key the site was REGISTERED with, which is a property of
     * the install and not of a person. Reading user meta there would find
     * nothing and quietly disconnect the site from its own backend.
     *
     * It is also the fallback for a signed-in person who has not entered a key
     * yet, so nothing that works today stops working: a manager handed a site
     * keeps using the site's connection until they paste their own, and theirs
     * takes over the moment it exists.
     *
     * @see getSiteLicenseKey() for the install's key, ignoring who is asking.
     */
    public static function getLicenseKey(): string {
        $userId = get_current_user_id();
        if ($userId) {
            $own = get_user_meta($userId, self::userLicenseMetaKey(), true);
            if (is_string($own) && $own !== '') {
                /* Decrypt BEFORE deciding whether to fall back.
                 *
                 * Testing the ciphertext for emptiness makes the fallback below
                 * unreachable in the one case it exists for: decrypt() returns
                 * '' on failure, and that '' went straight to the caller. A
                 * personal key carried onto an install with a different
                 * encryption key — a restore, a clone, a user-table import —
                 * then gave that one person a permanent "No license key
                 * configured" on a site that is connected and working for
                 * everybody else, with no way to self-heal. */
                $plain = self::decryptSecret($own);
                if ($plain !== '') {
                    return $plain;
                }
            }
        }
        return self::getSiteLicenseKey();
    }

    /**
     * Where a person's key is stored, scoped to this install.
     *
     * wp_usermeta is NETWORK-GLOBAL. An unprefixed key would follow the user
     * across every site in a multisite network, so an admin of sites A and B
     * who connected A with K-A would have site B read K-A for them — B's
     * session authenticating B's URL against account A, while B's cron still
     * used K-B. The two would disagree permanently.
     *
     * WordPress scopes capabilities the same way, with a blog prefix. Single
     * site keeps the bare key so nothing already stored has to migrate.
     */
    private static function userLicenseMetaKey(): string {
        if (function_exists('is_multisite') && is_multisite()) {
            return self::USER_LICENSE_META . '_blog_' . get_current_blog_id();
        }
        return self::USER_LICENSE_META;
    }

    /**
     * The key the INSTALL is registered with, whoever is asking.
     *
     * Separate from getLicenseKey() because the two answer different questions,
     * and the difference only shows once several people hold keys on one site:
     * "which key does this WordPress belong to" is not "which key is this person
     * working under". Registration, revalidation and anything the backend calls
     * want the first; a chat session wants the second.
     */
    public static function getSiteLicenseKey(): string {
        return self::decryptSecret((string) get_option('wpos_license_key', ''));
    }

    /**
     * Store a key against the person who entered it.
     *
     * The site option is written ONLY when it is empty — the first key to arrive
     * is what registers this WordPress with the backend, and every key after it
     * belongs to its owner alone. Without that guard the second person to
     * connect would silently re-point the install at their own account, which is
     * exactly what the single slot made unavoidable.
     */
    public static function setLicenseKeyForCurrentUser(string $key): bool {
        $key = self::normaliseSecret($key);
        $encrypted = self::encrypt($key);
        if ($encrypted === '' && $key !== '') {
            /* PG-001: no usable encryption key. Writing '' would wipe the
               stored licence (still readable if the old key comes back) and
               report the site connected with no key. Callers answer with
               encryptionUnavailableError(). */
            self::logEventAlways('encrypted_write_refused', ['option' => 'wpos_license_key']);
            return false;
        }

        $userId = get_current_user_id();
        if ($userId) {
            update_user_meta($userId, self::userLicenseMetaKey(), $encrypted);
        }

        /* WHO MAY RE-POINT THE INSTALL.
         *
         * "Write once, when empty" was too strong, and froze the slot at
         * whatever key first landed. The owner rotating their key in the
         * dashboard then left the REVOKED one in the option — cron read it,
         * the backend answered valid:false, the licence token was deleted, and
         * hasValidLicense() went false for everyone on the site. Re-pasting the
         * good key could not repair it, because the guard refused to write.
         *
         * The rule is about authority, not about being first. An administrator
         * is the person who owns this install's registration, so their
         * successful validation refreshes the slot — rotation, reconnecting a
         * removed site, and a migration that returns a different account key
         * all work again. A manager or operator (edit_posts, not
         * manage_options) writes only their own meta and can never re-point the
         * install at their account, which is the takeover the single shared
         * slot made unavoidable.
         *
         * Empty is NOT claimable by anyone: seeding the slot registers the
         * install and provisions its access key, so it takes an administrator
         * (the connect route refuses non-admins on an unconnected site). */
        // Only an administrator seeds or re-points the site slot; see
        // restConnectPermissionCallback() for why an empty slot is no exception.
        if (current_user_can('manage_options')) {
            update_option('wpos_license_key', $encrypted);
        }
        return true;
    }

    /**
     * Forget the current person's key.
     *
     * The site option is left alone unless the caller asks: clearing your own
     * licence must not disconnect a site your colleagues are still working on.
     * Disconnecting the INSTALL is a different act and says so.
     */
    public static function clearLicenseKeyForCurrentUser(bool $includeSite = false): void {
        $userId = get_current_user_id();
        if ($userId) {
            delete_user_meta($userId, self::userLicenseMetaKey());
        }
        if ($includeSite) {
            delete_option('wpos_license_key');
        }
    }

    /**
     * Get MCP API key from options
     *
     * SECURITY: Only uses encrypted storage. Plain text fallback has been removed.
     * If a plain text key exists from an old installation, it will be migrated
     * to encrypted storage on first access.
     *
     * @return string
     */
    public static function getMcpApiKey(): string {
        // Check encrypted option (primary storage)
        $encrypted = get_option('wpos_mcp_api_key', '');
        if (!empty($encrypted)) {
            return self::decryptSecret($encrypted);
        }

        // SECURITY: Check for legacy plain text key and migrate it
        // This is a one-time migration - the plain text key is deleted after migration
        $legacyKey = get_option('wpos_mcp_api_key_legacy', '');
        if (!empty($legacyKey)) {
            // Migrate to encrypted storage
            $encryptedKey = self::encrypt($legacyKey);
            if ($encryptedKey === '') {
                // No usable encryption key (PG-001): keep the legacy copy
                // rather than delete it for an empty one.
                return $legacyKey;
            }
            update_option('wpos_mcp_api_key', $encryptedKey);

            // Delete the plain text key for security
            delete_option('wpos_mcp_api_key_legacy');

            self::logEvent('mcp_api_key_migrated', ['action' => 'encrypted_legacy_key']);

            return $legacyKey;
        }

        return '';
    }

    /**
     * Get Figma API key from options
     *
     * @return string
     */
    public static function getFigmaApiKey(): string {
        $encrypted = get_option('wpos_figma_api_key', '');
        if (!empty($encrypted)) {
            return self::decryptSecret($encrypted);
        }
        return '';
    }

    /**
     * Get Google Stitch API key from options
     *
     * @return string
     */
    public static function getStitchApiKey(): string {
        $encrypted = get_option('wpos_stitch_api_key', '');
        if (!empty($encrypted)) {
            return self::decryptSecret($encrypted);
        }
        return '';
    }

    /**
     * Get monday.com personal API token from options
     *
     * @return string
     */
    public static function getMondayApiKey(): string {
        $encrypted = get_option('wpos_monday_api_key', '');
        if (!empty($encrypted)) {
            return self::decryptSecret($encrypted);
        }
        return '';
    }

    /**
     * Get Shutterstock access token from options (the customer's own token).
     *
     * @return string
     */
    public static function getShutterstockApiKey(): string {
        $encrypted = get_option('wpos_shutterstock_api_key', '');
        if (!empty($encrypted)) {
            return self::decryptSecret($encrypted);
        }
        return '';
    }

    /**
     * Get Figma Official API key from options. Distinct from the Framelink
     * Figma personal-access-token (wpos_figma_token) — this drives Figma's
     * official remote MCP at mcp.figma.com.
     *
     * @return string
     */
    public static function getFigmaOfficialApiKey(): string {
        $encrypted = get_option('wpos_figma_official_api_key', '');
        if (!empty($encrypted)) {
            return self::decryptSecret($encrypted);
        }
        return '';
    }

    /**
     * Get WooCommerce Consumer Key from options
     *
     * @return string
     */
    public static function getWooConsumerKey(): string {
        $encrypted = get_option('wpos_woo_consumer_key', '');
        if (!empty($encrypted)) {
            return self::decryptSecret($encrypted);
        }
        return '';
    }

    /**
     * Get WooCommerce Consumer Secret from options
     *
     * @return string
     */
    public static function getWooConsumerSecret(): string {
        $encrypted = get_option('wpos_woo_consumer_secret', '');
        if (!empty($encrypted)) {
            return self::decryptSecret($encrypted);
        }
        return '';
    }

    /**
     * This install's permanent id (wpos_install_id), created on first use.
     */
    public static function getInstallId(): string {
        /* This WordPress install's permanent id, sent with every licence call.
           The backend keys "one site, one workspace" on the site's address,
           and on this as well, so the same install answering from a new URL
           is still the same site (siteOwnershipService). Not a secret: an
           identifier, made once and kept through licence changes; only the
           opt-in "remove all data" uninstall deletes it. */
        $id = strtolower((string) get_option('wpos_install_id', ''));
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id)) {
            $id = strtolower(wp_generate_uuid4());
            update_option('wpos_install_id', $id, false);
        }
        return $id;
    }

    /**
     * Generate and save a new MCP API key if none exists
     *
     * @return string The MCP API key (existing or newly generated)
     */
    public static function ensureMcpApiKey(): string {
        // Check if we already have an MCP API key
        $existingKey = self::getMcpApiKey();
        if (!empty($existingKey)) {
            return $existingKey;
        }

        /* PG-002. A key IS stored but the current encryption key can't read
           it, or the encryption key changed under other encrypted data. This
           used to mint a replacement here, silently — which made the site look
           healthy again while its snippets and licence stayed unreadable, and
           left nobody knowing why. Surface the state instead (log + admin
           notice + health); an administrator accepting the new key, or
           mcp-key/rotate, is the way to a new MCP key. */
        // encryptionKeyState() also records and logs the change, once.
        $state = self::encryptionKeyState();
        if ((string) get_option('wpos_mcp_api_key', '') !== '' || $state['changed']) {
            return '';
        }

        // Generate a new 32-character random key
        $newKey = self::generateRandomKey(32);

        // Encrypt and save it
        $encrypted = self::encrypt($newKey);
        if ($encrypted === '') {
            return '';
        }
        update_option('wpos_mcp_api_key', $encrypted);

        self::logEvent('mcp_api_key_generated');

        return $newKey;
    }

    /**
     * Replace the MCP API key with a freshly generated one.
     *
     * Audit C2 / issue #144, step 1. The key was previously write-once —
     * `ensureMcpApiKey()` returns the existing key and never replaces it — so a
     * leaked key could not be retired without reinstalling the plugin. This is
     * the revocation primitive: it does not change what the key authorises,
     * only that a compromised one can be taken out of service.
     *
     * The old key stops working the instant this returns, so the caller is
     * responsible for handing the new one to the backend.
     *
     * PG-001: with no usable encryption key, encrypt() answers ''. Writing that
     * would replace the old, still recoverable ciphertext with nothing and hand
     * the backend a key this site never stored, so it fails instead and the
     * stored key is left exactly as it was.
     *
     * @return string|\WP_Error The new key, or encryption_key_changed.
     */
    public static function rotateMcpApiKey() {
        $newKey = self::generateRandomKey(32);
        if (!self::updateEncryptedOption('wpos_mcp_api_key', $newKey)) {
            return self::encryptionUnavailableError();
        }

        // Log the event, never the key. Fingerprint is enough to correlate
        // "which key is live now" across the plugin and the backend.
        self::logEvent('mcp_api_key_rotated', [
            'fingerprint' => substr(hash('sha256', $newKey), 0, 12),
        ]);

        return $newKey;
    }

    /**
     * Delete the MCP API key outright.
     *
     * Kills every MCP-authenticated route on this site — the break-glass
     * option when a key is known to be leaked and there is no safe moment to
     * hand a replacement over.
     *
     * SCOPE, read before relying on this during an incident. Revocation is
     * durable for CONFIDENTIALITY and temporary for AVAILABILITY. The leaked
     * key is dead the instant this returns and can never come back — but the
     * closed surface reopens by itself, because Api::forceMcpResync() calls
     * ensureMcpApiKey() and so mints a FRESH key on the next chat page load or
     * settings save. It has to: a site with no key is indistinguishable from
     * the outage that self-heal exists to repair, and that outage is far more
     * common than a revocation. So this buys you "the leaked key is useless",
     * not "the site stays dark until I say otherwise". If you need the surface
     * to stay closed, disconnect the site instead of revoking its key.
     */
    public static function revokeMcpApiKey(): void {
        delete_option('wpos_mcp_api_key');
        delete_option('wpos_mcp_api_key_legacy'); // legacy plaintext, if any survived
        self::logEvent('mcp_api_key_revoked');
    }

    /**
     * The shared "this site has NO MCP key stored" answer for permission callbacks.
     *
     * A caller presented an MCP key and this site has nothing to compare it
     * against. That is not "wrong key" — there is nothing to be right about,
     * and no key the caller could ever send would work. Falling through to a
     * generic rest_forbidden / "Invalid API key" makes the two states
     * indistinguishable, and the wrong reading is the one people act on: they
     * regenerate the key in the dashboard, which cannot help, because only the
     * plugin mints it. So name the real state and the action that fixes it.
     *
     * CALL THIS LAST. The credential that matters here is the logged-in-admin
     * fallback, which in most copies sits BELOW the MCP key block: an admin
     * browsing /wp-json can be carrying a stale MCP header, and answering from
     * inside the key block would refuse them before manage_options is ever
     * consulted — turning a diagnostics improvement into an auth regression.
     * (The signed request token is not at risk: verifyRequestToken() needs a
     * stored MCP key to check its HMAC against, so it cannot succeed in this
     * state either. The admin path can, and must keep working — it is how you
     * reach mcp-key/rotate to repair the site.) So this belongs where
     * `return false` used to be, or as the `?:` alternative to the generic
     * error a key block already returns.
     *
     * @param \WP_REST_Request $request
     * @return \WP_Error|false WP_Error when a key was presented and none is
     *                         stored; false in every other case, so callers
     *                         can write `return self::mcpKeyNotProvisioned($r) ?: false;`
     */
    public static function mcpKeyNotProvisioned(\WP_REST_Request $request) {
        if (empty($request->get_header('X-MCP-API-Key'))) {
            return false;
        }
        /* PG-002. A key is stored but can't be decrypted: the site's
           encryption key changed. Not "not provisioned" — re-issuing from the
           dashboard can't help, and the snippets and licence are affected too.
           Say what it is so the backend and agent can tell the owner.

           This runs before authentication, so it costs one decrypt (the same
           one the key comparison needs anyway) and nothing else on most
           requests: the full encryptionKeyState() check, which decrypts every
           encrypted option, runs at most once per 10 minutes. The code itself
           is returned to whoever presented a key: the backend, the only
           legitimate caller, can't authenticate in this state by definition
           and needs it to tell the owner what is wrong. The message carries
           no detail beyond that. */
        $stored = (string) get_option('wpos_mcp_api_key', '');
        if ($stored !== '') {
            if (self::decryptSecret($stored) !== '') {
                return false; // A key exists; the caller's was simply wrong.
            }
            if (!get_transient('wpos_enc_key_changed_logged')) {
                set_transient('wpos_enc_key_changed_logged', 1, 10 * MINUTE_IN_SECONDS);
                self::encryptionKeyState(); // records and logs the change, once
            }
            return new \WP_Error(
                self::KEY_CHANGED_CODE,
                'This site\'s encryption key changed, so its stored MCP API key can no longer be read and no key '
                    . 'can authenticate. A site administrator must restore the previous key, or click "Accept the '
                    . 'new key and reconnect" on the WPOS notice in wp-admin.',
                ['status' => 401]
            );
        }
        if (self::getMcpApiKey() !== '') {
            return false; // A legacy key was just migrated; the caller's was simply wrong.
        }

        // Always-on, but throttled. This is reachable pre-auth by anyone who
        // can send a header, so an unthrottled always-on write is a log-flood
        // vector. Once every 10 minutes is plenty to diagnose a stuck site.
        if (!get_transient('wpos_mcp_key_np_logged')) {
            set_transient('wpos_mcp_key_np_logged', 1, 10 * MINUTE_IN_SECONDS);
            self::logEventAlways('mcp_key_not_provisioned', [
                'route' => $request->get_route(),
                'method' => $request->get_method(),
            ]);
        }

        return new \WP_Error(
            'mcp_key_not_provisioned',
            'This site has no MCP API key stored, so no key can authenticate. '
                . 'The plugin must issue one: open the WPOS chat page (which resyncs '
                . 'automatically), or POST to ' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/mcp-key/rotate as an admin. '
                . 'Regenerating the key in the dashboard will not fix this.',
            ['status' => 401]
        );
    }

    /**
     * Generate a cryptographically secure random key
     *
     * @param int $length Length of the key
     * @return string
     */
    public static function generateRandomKey(int $length = 32): string {
        // Use WordPress function if available, otherwise use PHP
        if (function_exists('wp_generate_password')) {
            return wp_generate_password($length, false, false);
        }

        $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $key = '';
        for ($i = 0; $i < $length; $i++) {
            $key .= $chars[random_int(0, strlen($chars) - 1)];
        }
        return $key;
    }

    /**
     * Check if current user has admin capability
     *
     * @return bool
     */
    public static function currentUserCanManage(): bool {
        return current_user_can('manage_options');
    }

    /**
     * Verify REST API request
     *
     * @param \WP_REST_Request $request
     * @return bool|\WP_Error
     */
    public static function verifyRestRequest(\WP_REST_Request $request, ?string $capability = null) {
        /* A SECOND gate, inside the handler, after permission_callback has
         * already run. Both have to agree or the route lets a request past the
         * door and refuses it at the desk — which is exactly what happened to
         * the licence connect route: the callback was widened for the assigned
         * WordPress user, and this line still demanded manage_options.
         *
         * The capability is a parameter rather than a second widened default:
         * sixty-odd handlers call this, and they configure the site. Only the
         * caller that has a reason to accept a non-administrator passes one.
         *
         * The refusal is the shared one, so a person meets the same sentence
         * here as at the callback instead of the older, blanker "You do not
         * have permission to access this resource" — which named neither the
         * cause nor anything they could do about it.
         */
        if (!current_user_can($capability ?: 'manage_options')) {
            return self::restRefusal();
        }

        // Verify nonce from header
        $nonce = $request->get_header('X-WP-Nonce');
        if (!$nonce || !wp_verify_nonce($nonce, 'wp_rest')) {
            return new \WP_Error(
                'wpos_invalid_nonce',
                __('Invalid security token. Please refresh the page.', 'ai-agent-for-wpos'),
                ['status' => 403]
            );
        }

        // Check rate limit
        if (!self::checkRateLimit()) {
            return new \WP_Error(
                'wpos_rate_limited',
                __('Too many requests. Please wait a moment.', 'ai-agent-for-wpos'),
                ['status' => 429]
            );
        }

        return true;
    }

    /**
     * Permission callback for REST API endpoints.
     *
     * Returns a WP_Error rather than false on refusal, and the difference is the
     * whole point. A permission_callback that returns false gets WordPress's own
     * `rest_forbidden` — "Sorry, you are not allowed to do that." — which names
     * no cause and no remedy. It reads identically whether the session expired,
     * the account lacks the role, or the route was never meant for this person,
     * and the natural reflex it produces (log out and back in) fixes exactly one
     * of those three.
     *
     * Every route sharing this callback gains the better message at once, which
     * is why it is fixed here instead of per-endpoint: the same fallthrough
     * exists in Widget, Snippet, Health, PostMeta and ElementorUltra endpoints,
     * and a fix in one of them drifts from the other four immediately.
     *
     * The two cases are told apart because they need different actions from the
     * reader. Signed out is theirs to fix; wrong role is not, and telling
     * somebody to log in again when their role is the problem sends them round a
     * loop that cannot terminate.
     *
     * @param \WP_REST_Request $request
     * @return bool|\WP_Error True when allowed, WP_Error explaining why not.
     */
    public static function restPermissionCallback(\WP_REST_Request $request) {
        if (self::currentUserCanManage()) {
            return true;
        }

        return self::restRefusal();
    }

    /**
     * THE SAME DOOR, FOR ROUTES WHOSE DESK ALREADY ASKS THE MEMBER QUESTION.
     *
     * restPermissionCallback above asks `manage_options` and nothing else,
     * which is right for the settings surface — reconfiguring a site stays
     * administrator-only. It is wrong for the handful of routes whose handler
     * calls verifyMemberGatedRequest, because those two disagree: the callback
     * refuses an assigned operator at the door for a capability the handler was
     * written not to require.
     *
     * THE BUG THIS EXISTS TO FIX. An owner assigns a site to a manager, hands
     * them the WordPress login WPOS minted for it — an Editor, deliberately, so
     * the work is recorded under their own name — and switches Handoff mode on
     * for them. The manager opens the Handoff tab and GET /handoff is refused
     * here, with "You are signed in as … (role: editor), which cannot use this
     * part of WPOS": a sentence about their WordPress role, when their role is
     * exactly what the owner intended and the grant they were given says yes.
     * The panel drew an empty form under an error naming no cause they could
     * act on.
     *
     * memberGateCapability is the whole of the widening and it is narrow by
     * construction: a RESOLVED member — one WPOS has matched to this site's
     * assignments, from the WordPress user id this request sends server-side —
     * needs only the chat capability their assigned account is provisioned
     * with. Everyone else still needs `manage_options`, so an Editor on a site
     * connected with the owner's account key gains nothing at all.
     *
     * NOT A SUBSTITUTE FOR A GRANT. This answers "may you use WPOS on this
     * site", not "may you hand sites over" — every route that switches handoff
     * on or restyles it goes through restHandoffPermissionCallback, which asks
     * this same question and then the `canHandoff` grant on top. This callback
     * is for the two that must not ask for the grant: reading the state, and
     * the way back out.
     *
     * @param \WP_REST_Request $request
     * @return bool|\WP_Error True when allowed, WP_Error explaining why not.
     */
    public static function restMemberGatedPermissionCallback(\WP_REST_Request $request) {
        /* An administrator is answered locally and never reaches the network.
           memberGateCapability resolves permissions live, and making every
           admin's page load wait on the backend to be told what
           `manage_options` already settles would be a cost with no answer
           attached. */
        if (self::currentUserCanManage()) {
            return true;
        }

        /* SIGNED IN BEFORE THE LOOKUP, exactly as grantGate does it: a
           logged-out request is refused here rather than being allowed to make
           this site call the backend on its behalf. */
        if (!is_user_logged_in()) {
            return self::restRefusal();
        }

        if (current_user_can(self::memberGateCapability())) {
            return true;
        }

        return self::restRefusal();
    }

    /**
     * Does the workspace member this site is connected as hold "Handoff mode"?
     *
     * The dashboard grants `sites.handoff` per member, and its own site menu
     * withholds the toggle without it. This panel is a SECOND door onto the
     * same switch, and it was open to any WP administrator however the owner
     * had set that — so an agency manager told they may not hand sites over
     * could simply do it from inside WordPress instead.
     *
     * Read from the cached licence info, where the backend now sends it beside
     * canBuyCredits. Absent means TRUE, deliberately and in two cases that both
     * matter: a site connected with the ACCOUNT key has no member and its owner
     * holds everything, and a plugin talking to a backend that predates the
     * field must not lock its admins out of a panel they have always had. The
     * grant is a restriction the owner opts into, not a capability the plugin
     * waits to be granted.
     */
    public static function currentMemberCanHandoff(): bool {
        return self::memberHolds('canHandoff');
    }

    /**
     * Does the workspace member at the keyboard hold one of the affordances the
     * backend sends beside the licence?
     *
     * The generalised form of currentMemberCanHandoff above, which was the only
     * member grant this plugin knew about. The backend now sends the whole set
     * (workspaceService.memberAffordances) — handoff, migration and the three
     * connector grants — and every one of them needs the same three lines, so
     * they are these three lines rather than five copies.
     *
     * RESOLVED LIVE, EVERY REQUEST. There is no cache on this path and there
     * must not be one: this used to read a five-minute transient, so an owner
     * who revoked a grant watched the member go on using it for five more
     * minutes. The dashboard refuses to have that hole for the same reason and
     * in the same words - "a demoted manager keeping manager powers for five
     * minutes is a real hole, not a rounding error" - and resolves permissions
     * per request from Postgres. This is the plugin's half of that rule.
     *
     * IT FAILS CLOSED. Unknown key, unknown site, timeout, a 500, no network at
     * all: every one of them is a refusal. The old behaviour was the opposite
     * and it was indefensible for a gate - an evicted transient or a cold start
     * re-opened every panel.
     *
     * Fail-closed is only safe because "there is no member" is a DIFFERENT
     * answer from "there was no answer", and the endpoint says which
     * (`resolved`). A site on the account key resolves to the OWNER and keeps
     * everything; only silence refuses.
     *
     * WHAT IT COSTS, AND WHY IT IS AFFORDABLE. Every act behind these gates
     * already needs the backend: a migration relays through it, every connector
     * call proxies to it. If the backend cannot answer this, the action was
     * going to fail anyway - so refusing costs nothing real and the failure is
     * at least legible. The exception worth knowing is enableHandoff, which is
     * purely local WordPress state; an outage blocks it, and that is a
     * deliberate trade. Handoff is reversible and /handoff/disable is ungated,
     * so nobody is ever locked behind a client screen by it.
     *
     * @param string $flag One of the camelCase names in memberAffordances.
     */
    public static function memberHolds(string $flag): bool {
        return self::memberGrantState($flag) === self::GRANT_ALLOWED;
    }

    /** Allowed, refused, or could-not-ask. See memberGrantState. */
    public const GRANT_ALLOWED = 'allowed';
    public const GRANT_DENIED = 'denied';
    public const GRANT_UNREACHABLE = 'unreachable';

    /** How long a permission lookup may block a request, in seconds. */
    private const PERMISSION_TIMEOUT = 3;

    /**
     * THE MEMO, and what it deliberately is not.
     *
     * One PHP request answers one lookup, however many gates ask - and
     * ReactChatPage alone asks nine times while rendering a page. It is a plain
     * static, so it dies with the request: nothing is written to a transient,
     * an option or the object cache, and the next request resolves again from
     * the database. That is what makes "revoke takes effect on the next
     * request" literally true rather than approximately true.
     *
     * Null means "not asked yet this request". Once asked the shape is
     * ['ok'=>bool, 'resolved'=>'member'|'owner'|null, 'permissions'=>array].
     */
    private static $permissionMemo = null;

    /** Count of real lookups this request. Read by tests; never by a gate. */
    private static $permissionLookups = 0;

    /** Forget this request's answer. For tests and long-running CLI only. */
    public static function resetPermissionMemo(): void {
        self::$permissionMemo = null;
        self::$permissionLookups = 0;
    }

    /** How many times the backend was actually asked this request. */
    public static function permissionLookupCount(): int {
        return self::$permissionLookups;
    }

    /**
     * Ask the backend what this person may do, once per request.
     *
     * @return array{ok:bool,resolved:?string,permissions:array}
     */
    private static function memberPermissions(): array {
        if (self::$permissionMemo !== null) {
            return self::$permissionMemo;
        }

        $licenseKey = self::getLicenseKey();
        $apiUrl = Settings::getApiUrl();

        /* NO LICENCE KEY IS NOT A REFUSAL, and this is the one case that would
           break the product if it were.

           A site with no key belongs to no workspace: there is no owner, no
           member and no grant to check, and the person in front of it is just a
           WordPress administrator. It is also the state every install is in
           while somebody is pasting a migration key on the onboarding screen -
           fail closed here and a fresh install could never be migrated onto,
           which is the flow these gates exist to protect rather than prevent.
           Treated as an unconnected site, not as an unanswered question. */
        if ($licenseKey === '' || $apiUrl === '') {
            self::$permissionMemo = ['ok' => true, 'resolved' => 'owner', 'permissions' => []];
            return self::$permissionMemo;
        }

        self::$permissionLookups++;

        $url = add_query_arg(
            [
                'licenseKey' => $licenseKey,
                'siteUrl'    => home_url(),
                /* Server-side, from the WordPress session - never a value the
                   browser sent. The backend scopes it further against this
                   site's assignments, so naming a member you are not is worth
                   nothing. */
                'wpUserId'   => get_current_user_id(),
            ],
            rtrim($apiUrl, '/') . '/api/license/member-permissions'
        );

        $response = wp_remote_get($url, [
            /* SECONDS, not the thirty the general helper uses. This blocks a
               permission_callback, so a slow backend must not become a frozen
               wp-admin: it becomes a refusal, quickly. */
            'timeout'   => self::PERMISSION_TIMEOUT,
            'headers'   => ['Accept' => 'application/json'],
            'sslverify' => true,
        ]);

        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            self::logEvent('member_permissions_unreachable', [
                'code' => is_wp_error($response)
                    ? $response->get_error_code()
                    : wp_remote_retrieve_response_code($response),
            ]);
            self::$permissionMemo = ['ok' => false, 'resolved' => null, 'permissions' => []];
            return self::$permissionMemo;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($body) || empty($body['ok'])) {
            self::$permissionMemo = ['ok' => false, 'resolved' => null, 'permissions' => []];
            return self::$permissionMemo;
        }

        self::$permissionMemo = [
            'ok'          => true,
            'resolved'    => isset($body['resolved']) ? (string) $body['resolved'] : null,
            'permissions' => isset($body['permissions']) && is_array($body['permissions'])
                ? $body['permissions']
                : [],
        ];
        return self::$permissionMemo;
    }

    /**
     * The whole affordance map for THIS request, for presentation only.
     *
     * Same live lookup the gates use, memoized the same way, so asking for it
     * costs nothing extra once anything else has asked. Returns null when the
     * backend could not be reached — the caller then sends nothing rather than
     * guessing, and the UI draws the conservative thing.
     *
     * FOR DRAWING CONTROLS AND NOTHING ELSE. It is deliberately not a gate and
     * has no `$flag` to check: a caller that wants a decision must go through
     * memberGrantState, which is what every route does. This exists so
     * /license-info and ReactChatPage can hand the browser a set of hints in
     * one shape without either of them becoming an authorization path.
     *
     * A resolved OWNER gets the map the backend sends for an owner (everything
     * true). An unconnected site — no licence key at all — has no workspace and
     * therefore no map; null is the honest answer and the UI keeps its
     * pre-connection behaviour.
     */
    public static function memberAffordancesForDisplay(): ?array {
        $result = self::memberPermissions();
        if (!$result['ok']) {
            return null;
        }
        if ($result['resolved'] === 'owner' && empty($result['permissions'])) {
            /* Resolved owner with nothing sent: either an unconnected site or a
               backend that answered `owner` without a map. Null, so the UI
               falls back rather than being handed an empty map it would read as
               "everything withheld". */
            return null;
        }
        return $result['permissions'];
    }

    /**
     * Did the backend resolve a real workspace MEMBER for this request?
     *
     * The difference decides who is allowed to authorise the request at all.
     *
     *   true  - WPOS knows exactly who this is: it matched the logged-in
     *           WordPress user to a workspace_members row through this site's
     *           assignments, and it has told us what they hold. That is a
     *           stronger statement than any WordPress capability, and it is the
     *           one the grant belongs to.
     *
     *   false - either an account-key site with nobody assigned (`owner`), or
     *           we could not ask. WPOS has no opinion about this person, so the
     *           local WordPress capability is all there is to go on.
     */
    public static function isResolvedMember(): bool {
        $result = self::memberPermissions();
        return $result['ok'] && $result['resolved'] === 'member';
    }

    /**
     * The WordPress capability a member-gated route requires LOCALLY.
     *
     * THE BUG THIS EXISTS TO FIX. WPOS hands an assigned operator a WordPress
     * account that is deliberately NOT an administrator - an Editor - so that
     * their work is recorded under their own name. Every member gate here then
     * asked for `manage_options` BEFORE consulting the grant, so an owner could
     * switch "View connectors" on for that operator and the plugin would still
     * refuse them, with a message about their WordPress role that named neither
     * the real cause nor anything they could do about it. The grant was
     * unreachable by the very people it was written for.
     *
     * restConnectPermissionCallback already records this trap for
     * /validate-license: "Gating this on manage_options made the model
     * unusable: a manager assigned a site signed in with the WordPress login
     * WPOS gave them, opened chat, and could not paste the key that was minted
     * for them." This is the same trap, one door along.
     *
     * So for a RESOLVED MEMBER the authority is the grant, and WordPress only
     * has to confirm they are signed in as somebody who may use WPOS at all -
     * the chat capability, which is what their assigned account is provisioned
     * with. The grant is the narrow half of that pair and the backend has
     * already checked it against this site's assignments.
     *
     * FOR EVERYONE ELSE NOTHING IS WIDENED. An account-key site resolves to
     * `owner`, WPOS names no member, and the requirement stays `manage_options`
     * exactly as before - so a random Editor on a site connected with the
     * owner's key gets no more than they had. That asymmetry is the whole
     * safety of this: the capability relaxes only where a stricter check has
     * already answered.
     */
    public static function memberGateCapability(): string {
        return self::isResolvedMember()
            ? \WPOS\Admin\AdminMenu::chatCapability()
            : 'manage_options';
    }

    /**
     * The in-handler twin of memberGateCapability, for the second gate.
     *
     * Handlers behind a member-gated route call verifyRestRequest again as
     * defence in depth, and it defaults to `manage_options` - so widening only
     * the permission_callback would let a member past the door and refuse them
     * at the desk, which is the exact failure the callback comment warns about.
     * Both halves have to agree, so both read the same capability.
     */
    public static function verifyMemberGatedRequest(\WP_REST_Request $request) {
        return self::verifyRestRequest($request, self::memberGateCapability());
    }

    /**
     * The three-state answer: allowed, denied, or we could not ask.
     *
     * Callers that only need a yes/no use memberHolds, which folds "could not
     * ask" into no. This exists so a refusal can SAY which it was - "your owner
     * has not given you this" and "we could not reach WPOS" send the reader to
     * two different places, and telling somebody to go and ask their owner
     * during an outage wastes both their afternoons.
     */
    public static function memberGrantState(string $flag): string {
        $result = self::memberPermissions();

        if (!$result['ok']) {
            return self::GRANT_UNREACHABLE;
        }
        /* A resolved OWNER holds everything, including capabilities no member
           can ever be granted. Checked before the map, so an owner is never
           refused by a flag the backend has not got round to sending. */
        if ($result['resolved'] === 'owner') {
            return self::GRANT_ALLOWED;
        }
        /* An UNKNOWN flag against a real member is a refusal, not a pass. This
           is the inversion that matters most: absent used to mean allowed, and
           that is how a typo, a rename or an older backend silently opened a
           gate. A member is allowed only what the backend positively says. */
        return !empty($result['permissions'][$flag])
            ? self::GRANT_ALLOWED
            : self::GRANT_DENIED;
    }

    /**
     * May they bring another site onto this install?
     *
     * EITHER migration grant opens the door, and that is not laziness. The key
     * being pasted was minted for the SOURCE site, and which grant governed
     * minting it - `sites.migrate` for a client site, `sandbox.migrate` for a
     * sandbox - is a property of that site, which this install has no way to
     * know before the backend has looked the key up. So the plugin refuses only
     * somebody who holds NEITHER, and the backend refuses the specific key.
     *
     * An owner who withholds both has said "you do not move sites", and that is
     * the sentence this enforces.
     */
    public static function currentMemberCanMigrate(): bool {
        return self::memberHolds('canMigrateSites') || self::memberHolds('canMigrateSandbox');
    }

    /**
     * Admin AND the handoff grant, for the routes that switch handoff on or
     * change how it looks.
     *
     * Deliberately NOT used on /handoff/disable: that route is the way out of
     * handoff mode, and it is registered unconditionally for exactly that
     * reason (see SettingsApi). Gating the exit on a grant is how a site ends
     * up locked behind a client screen with nobody able to open it — a worse
     * outcome than a manager turning off something they were not to turn on.
     */
    public static function restHandoffPermissionCallback(\WP_REST_Request $request) {
        return self::grantGate($request, 'canHandoff', 'handoff',
            __('Your workspace owner has not given you permission to hand sites over.', 'ai-agent-for-wpos'));
    }

    /**
     * Installing the WPOS release WordPress says is available.
     *
     * THE BUG THIS EXISTS FOR. The "Update now" banner called core's
     * update-plugin AJAX, which asks for `update_plugins` — and the account WPOS
     * gives an assigned manager or operator is an Editor on purpose. So they
     * pressed the button and WordPress said no, whatever their owner had
     * granted: no WPOS switch reached the question at all.
     *
     * Two ways in, and the first is not a widening. Somebody who already holds
     * `update_plugins` could do this from the Plugins screen, so they need no
     * grant. Everybody else goes through the ordinary member gate: a resolved
     * member with `canUpdatePlugin`, signed in with the chat capability. An
     * account-key site names no member, so a stray Editor there is still asked
     * for manage_options and refused, exactly as before.
     *
     * Safe to hand an Editor because the route is narrow: it upgrades THIS
     * plugin, to whatever the update transient already holds, and takes no
     * plugin, package or URL from the request.
     */
    public static function restPluginUpdatePermissionCallback(\WP_REST_Request $request) {
        if (is_user_logged_in() && current_user_can('update_plugins')) {
            return true;
        }
        return self::grantGate($request, 'canUpdatePlugin', 'plugin_update',
            __('Your workspace owner has not given you permission to update the WPOS plugin.', 'ai-agent-for-wpos'));
    }

    /**
     * The in-handler twin of restPluginUpdatePermissionCallback, so the door
     * and the desk ask the same question. See verifyMemberGatedRequest.
     */
    public static function verifyPluginUpdateRequest(\WP_REST_Request $request) {
        return current_user_can('update_plugins')
            ? self::verifyRestRequest($request, 'update_plugins')
            : self::verifyMemberGatedRequest($request);
    }

    /**
     * ADMIN, AND THEN THE GRANT — the shape every member-gated route here uses.
     *
     * Two questions in a fixed order, and the order is the useful one. "Are you
     * an administrator of this WordPress" is asked first because it is the one
     * a person can act on themselves (sign in as the right account); "has your
     * workspace owner allowed this" is asked second and names who to go to.
     * Reversing them would tell a logged-out stranger which grants a workspace
     * withholds.
     *
     * Factored out because there are five of these now and there were about to
     * be five copies of the same eight lines — which is how the message drifts,
     * and the message is the whole reason restPermissionCallback returns a
     * WP_Error instead of `false` in the first place.
     *
     * @param bool   $holds   Whether the member at the keyboard holds the grant.
     * @param string $slug    Error code suffix, e.g. 'migrate' -> wpos_migrate_forbidden.
     * @param string $message The sentence the person actually reads.
     */
    private static function grantGate(\WP_REST_Request $request, string $flag, string $slug, string $message) {
        /* SIGNED IN FIRST, and cheaply, before anything reaches the network.
           A logged-out request is refused here rather than being allowed to
           make this site call the backend, which is both pointless and a way to
           make somebody else's server do work on request. */
        if (!is_user_logged_in()) {
            return self::restRefusal();
        }

        /* THE FLAG, NOT A PRE-COMPUTED BOOLEAN.
         *
         * These callbacks used to be handed `self::memberHolds(...)` as an
         * argument, which meant every gate resolved its permission while PHP
         * was building the argument list, once per callback. Now the lookup
         * happens HERE - once per request, memoized - and it also lets the
         * refusal tell the two failures apart, which a bool cannot. */
        $state = self::memberGrantState($flag);

        /* AND THEN THE LOCAL CAPABILITY, WHICH DEPENDS ON THE ANSWER.
         *
         * Resolved as a member? Their grant is the authority and WordPress only
         * confirms they may use WPOS at all - because the account WPOS gave
         * them is an Editor, and demanding manage_options here made every grant
         * unreachable by the people it was written for. Not resolved? Nothing
         * is widened: manage_options, as before. See memberGateCapability. */
        if (!current_user_can(self::memberGateCapability())) {
            return self::restRefusal();
        }
        if ($state === self::GRANT_ALLOWED) {
            return true;
        }

        if ($state === self::GRANT_UNREACHABLE) {
            /* COULD NOT ASK, SO THE ANSWER IS NO.
             *
             * Fail-closed, and said in a sentence that sends the reader
             * somewhere useful. Telling them their owner has withheld a
             * permission would be a guess, and a wrong one during an outage -
             * they would go and ask for something they already have.
             *
             * 503, not 403: this is a temporary condition about US, and a
             * client that retries on 503 and gives up on 403 should do the
             * former. */
            return new \WP_Error(
                'wpos_permission_unavailable',
                __('WPOS could not be reached to check your permissions, so this action was not allowed. Try again in a moment.', 'ai-agent-for-wpos'),
                ['status' => 503]
            );
        }

        return new \WP_Error(
            'wpos_' . $slug . '_forbidden',
            $message,
            ['status' => 403]
        );
    }

    /* NO restMigratePermissionCallback HERE, deliberately.
     *
     * The two doors onto a migration are not permission_callbacks and cannot
     * be: Migration\Api::authorizeAdmin already had its own callback and the
     * grant is folded into it, and the licence screen's Migrate tab arrives
     * mid-handler at Api::validateLicense, where the key has to be READ before
     * anyone can tell a migration from a reconnect. Both call
     * currentMemberCanMigrate() directly.
     *
     * A callback with no route would be a gate that looks enforced and is not —
     * which is the whole class of problem this work exists to remove. */

    /** Reading which connectors the workspace has. */
    public static function restConnectorViewPermissionCallback(\WP_REST_Request $request) {
        return self::grantGate($request, 'canViewConnectors', 'connectors_view',
            __('Your workspace owner has not given you permission to view connectors.', 'ai-agent-for-wpos'));
    }

    /** Linking a new third-party account, or putting one on this site. */
    public static function restConnectorConnectPermissionCallback(\WP_REST_Request $request) {
        $gate = self::grantGate($request, 'canConnectConnectors', 'connectors_connect',
            __('Your workspace owner has not given you permission to connect connectors.', 'ai-agent-for-wpos'));

        return $gate === true ? self::handoffSubGate('connectors.connect') : $gate;
    }

    /**
     * Unlinking one.
     *
     * Owner-only by default in WPOS, and the strictest of the three for a
     * reason worth repeating here: disconnecting is felt by EVERY site on that
     * connector, not just the one the person is looking at.
     */
    public static function restConnectorDisconnectPermissionCallback(\WP_REST_Request $request) {
        $gate = self::grantGate($request, 'canDisconnectConnectors', 'connectors_disconnect',
            __('Your workspace owner has not given you permission to disconnect connectors.', 'ai-agent-for-wpos'));

        return $gate === true ? self::handoffSubGate('connectors.disconnect') : $gate;
    }

    /* Hosting providers (HostingApi). Their own grants rather than the
     * connector ones: one hosting key reaches every site in the workspace and
     * can restore, delete and change DNS, so view/connect default to owner and
     * managers, disconnect to the owner, and none is ever an operator's. */

    /** Reading which hosting providers the workspace has connected. */
    public static function restHostingViewPermissionCallback(\WP_REST_Request $request) {
        return self::grantGate($request, 'canViewHosting', 'hosting_view',
            __('Your workspace owner has not given you permission to view hosting providers.', 'ai-agent-for-wpos'));
    }

    /** Connecting a hosting provider for the whole workspace, or replacing its key. */
    public static function restHostingConnectPermissionCallback(\WP_REST_Request $request) {
        return self::grantGate($request, 'canConnectHosting', 'hosting_connect',
            __('Your workspace owner has not given you permission to connect hosting providers.', 'ai-agent-for-wpos'));
    }

    /** Removing one — every site in the workspace loses its hosting tools. */
    public static function restHostingDisconnectPermissionCallback(\WP_REST_Request $request) {
        return self::grantGate($request, 'canDisconnectHosting', 'hosting_disconnect',
            __('Your workspace owner has not given you permission to disconnect hosting providers.', 'ai-agent-for-wpos'));
    }

    /**
     * The agency's handoff sub-permission, after the member grant has passed.
     *
     * Only an EXPLICIT "off" on the sub-permission refuses here — not a
     * withheld parent panel. Connectors starts withheld on every handover, and
     * paths outside the panel (the composer's connector picker) still reach
     * these routes; the parent switch has always been presentation plus the
     * agent's refusal, and this keeps it that way.
     *
     * @return true|\WP_Error
     */
    private static function handoffSubGate(string $key) {
        if (self::isHandoffMode() && (self::getHandoffPanels()[$key] ?? true) === false) {
            return new \WP_Error(
                'wpos_handoff_panel_withheld',
                __('This has been turned off for this site.', 'ai-agent-for-wpos'),
                ['status' => 403]
            );
        }

        return true;
    }

    /**
     * Permission callback for CONNECTING A LICENCE KEY.
     *
     * Separate from restPermissionCallback because it answers a different
     * question. The rest of the settings surface asks "may you reconfigure this
     * site", and the answer stays administrator-only. This one asks "may you
     * connect the key you were given", and for the per-member key model the
     * answer has to be yes for the person the site was assigned to — who is
     * deliberately NOT an administrator, since the whole point of handing them
     * their own WordPress account is that their work is recorded under their own
     * name.
     *
     * Gating this on manage_options made the model unusable: a manager assigned
     * a site signed in with the WordPress login WPOS gave them, opened chat, and
     * could not paste the key that was minted for them.
     *
     * ONE route uses this — POST /validate-license, which the onboarding screen
     * calls and which persists both wpos_license_key and the token. Widening
     * it does not widen the settings surface: API URL, handoff and every other
     * secret stay on restPermissionCallback above.
     *
     * The backend is still the authority on whether the key may act here. It
     * resolves a member key to its member, checks that member's assignment
     * against this site, and refuses a key that was never given this site — and
     * a member key can never register a NEW site at all, only the owner's
     * account key does that. So the worst an unassigned author can do with this
     * is present a key they already hold and be told no by the backend.
     *
     * @param \WP_REST_Request $request
     * @return bool|\WP_Error
     */
    public static function restConnectPermissionCallback(\WP_REST_Request $request) {
        if (self::currentUserCanManage()) {
            return true;
        }

        /* A site nobody has connected yet is connected by an administrator.
           Connecting registers the site and hands the WPOS service this
           site's access key, which can do admin-level work here; letting an
           Author seed it with their own account would be a privilege
           escalation. Members join a site that is already connected. */
        if (get_option('wpos_license_key', '') === '') {
            return self::restRefusal();
        }

        if (current_user_can(\WPOS\Admin\AdminMenu::chatCapability())) {
            return true;
        }

        return self::restRefusal();
    }

    /**
     * The shared refusal for both callbacks above, so a person meets the same
     * sentence whichever door they arrived at.
     *
     * @return \WP_Error
     */
    private static function restRefusal(): \WP_Error {
        /* Points at the credential the reader actually holds. Anyone working a
           site through WPOS was handed a WordPress account for it, and the
           dashboard shows it under "WordPress user login" behind the Login
           button on the site row. "Log in again" leaves them guessing WHICH
           account; naming where the right one is written down does not. */
        if (!is_user_logged_in()) {
            return new \WP_Error(
                'wpos_signed_out',
                __('You are signed out of WordPress. Sign in with the WordPress user login for this site — your WPOS dashboard shows it under the site\'s Login button — then reload this page.', 'ai-agent-for-wpos'),
                ['status' => 401]
            );
        }

        /* Names who they are signed in AS, not just what they lack.
         *
         * The likeliest cause of this refusal is not a missing capability at
         * all - it is being signed in as the wrong WordPress account, which
         * looks identical from the reader's side. Someone who has an admin
         * session in another tab, or who never signed out of the account the
         * site was set up with, is one sign-in away from working and would
         * otherwise be told to go and ask an administrator for a permission
         * they already hold under a different name. So the message states the
         * account and the role, offers the account switch first, and falls back
         * to the administrator only after that. */
        $user = wp_get_current_user();
        $role = !empty($user->roles) ? (string) reset($user->roles) : '';
        $login = $user->user_login ?: '';

        return new \WP_Error(
            'wpos_insufficient_role',
            ($login && $role)
                ? sprintf(
                    /* translators: 1: WordPress username, 2: WordPress role slug, e.g. "author". */
                    __('You are signed in as %1$s (role: %2$s), which cannot use this part of WPOS. If your WPOS dashboard lists a different WordPress user login for this site, sign in with that one instead. Otherwise ask a site administrator to grant access.', 'ai-agent-for-wpos'),
                    $login,
                    $role
                )
                : __('This WordPress account cannot use this part of WPOS. Sign in with the WordPress user login your WPOS dashboard lists for this site, or ask a site administrator to grant access.', 'ai-agent-for-wpos'),
            ['status' => 403]
        );
    }

    /**
     * Check rate limit for current user
     *
     * @return bool True if within limit, false if exceeded
     */
    public static function checkRateLimit(): bool {
        $userId = get_current_user_id();
        if (!$userId) {
            return false;
        }

        $transientKey = 'wpos_rate_' . $userId;
        $current = get_transient($transientKey);

        if ($current === false) {
            // First request in window
            set_transient($transientKey, 1, self::RATE_LIMIT_WINDOW);
            return true;
        }

        if ($current >= self::RATE_LIMIT) {
            return false;
        }

        // Increment counter
        set_transient($transientKey, $current + 1, self::RATE_LIMIT_WINDOW);
        return true;
    }

    /**
     * Sanitize and validate URL
     *
     * @param string $url
     * @return string|false
     */
    public static function sanitizeUrl(string $url) {
        $url = esc_url_raw($url);

        // Must be HTTPS
        if (strpos($url, 'https://') !== 0) {
            return false;
        }

        // Validate URL structure
        $parsed = wp_parse_url($url);
        if (!$parsed || empty($parsed['host'])) {
            return false;
        }

        return $url;
    }

    /**
     * Generate a secure random token
     *
     * @param int $length
     * @return string
     */
    public static function generateToken(int $length = 32): string {
        return bin2hex(random_bytes($length / 2));
    }

    /**
     * Mask a license key for display
     *
     * @param string $key
     * @return string
     */
    public static function maskLicenseKey(string $key): string {
        if (strlen($key) <= 8) {
            return str_repeat('*', strlen($key));
        }

        return substr($key, 0, 4) . str_repeat('*', strlen($key) - 8) . substr($key, -4);
    }

    /**
     * Validate license key format
     *
     * @param string $key
     * @return bool
     */
    public static function validateLicenseFormat(string $key): bool {
        // License key should be alphanumeric with dashes, 16-64 chars
        return (bool) preg_match('/^[a-zA-Z0-9\-]{16,64}$/', $key);
    }

    /**
     * The key a person MEANT, from the string they pasted.
     *
     * Whitespace is stripped from every key kind — a space from an email, the
     * newline a copy button dragged along, a line-wrap in the middle. Only
     * the account / member shape (WPC-…) is uppercased: the backend mints
     * those uppercase and matches exactly. A migration key (WPOS-MIG-…) is
     * mixed-case by construction, so changing its case would send a
     * different key.
     *
     * One place, because it has to agree in two: the REST argument validator
     * (which sees the raw value, before the handler) and the handler itself.
     */
    public static function normalizePastedKey(string $key): string {
        // \s is ASCII-only; a key copied off a rendered web page or an HTML
        // email carries NBSP, zero-width space, a BOM or narrow NBSP instead
        // of (or alongside) plain spaces, and those survive \s untouched.
        $key = (string) preg_replace('/[\s\x{00A0}\x{200B}\x{202F}\x{FEFF}]+/u', '', $key);
        if (preg_match('/^WPC-/i', $key)) {
            $key = strtoupper($key);
        }
        return $key;
    }

    /**
     * Is this a per-site MIGRATION key rather than the account license key?
     *
     * Two different keys are pasted into the same field, and they go to
     * different endpoints. A license key (`WPC-…`) connects this install as a
     * NEW site. A migration key (`WPOS-MIG-…`) moves an EXISTING site onto this
     * URL, bringing its chat history, connectors and settings with it — which
     * is the whole reason a user reaches for one.
     *
     * Told apart by prefix so the user never has to say which they hold: they
     * paste, and the plugin routes it. The backend re-checks the key against
     * its own table regardless, so a mislabelled prefix costs a clear refusal,
     * never a wrong action.
     *
     * The generated form is 62 characters of alphanumerics and dashes, so it
     * also satisfies validateLicenseFormat() above — deliberately, since that
     * check guards the same input field.
     */
    public static function isMigrationKey(string $key): bool {
        return (bool) preg_match('/^WPOS-MIG-/i', trim($key));
    }

    /**
     * Check if plugin has valid license
     *
     * SECURITY: This now verifies a signed token from the backend,
     * not just a simple transient that could be manipulated.
     *
     * @return bool
     */
    public static function hasValidLicense(): bool {
        // Domain-lock gate (MUST run before trusting the cached transient).
        //
        // The "valid" transient is cached for a full day. When a site goes live
        // on a new domain (e.g. staging → production, or a domain change), the
        // backend/WS rejects the connection because the domain no longer matches
        // the licensed one — yet this stale transient still says "valid". That
        // made hasValidLicense() return true, so needsLicense stayed "0", the
        // React app rendered the normal UI instead of LicenseOnboarding, and the
        // user was stranded on a working-looking but disconnected screen with NO
        // way to reach Settings and reconnect.
        //
        // So: if the domain genuinely changed (mismatch) or the site looks
        // cloned (signature invalid), DON'T trust the cache — drop it and report
        // "no valid license" so needsLicense flips to "1" and the app shows the
        // re-enter-key / reconnect screen. verifyDomain() already self-heals
        // punctuation-only diffs and allows staging domains, so by the time it
        // returns these codes the move is real. Never strand the user.
        $domainCheck = \WPOS\Security\DomainLock::verifyDomain();
        if (!$domainCheck['valid']
            && in_array($domainCheck['code'] ?? '', ['domain_mismatch', 'signature_invalid'], true)) {
            // Clear the stale cache so getStatus()/getLicenseInfo() also
            // re-evaluate and the "Active" badge drops immediately.
            delete_transient('wpos_license_status');
            self::recordLicenseAudit('license_gate_closed', [
                'source' => 'domain_check',
                'code'   => $domainCheck['code'] ?? '',
            ]);
            return false;
        }

        // First quick check - if transient is set and token is valid, skip full verification
        $licenseStatus = get_transient('wpos_license_status');

        // SECURITY: Verify the signed license token
        $licenseToken = get_option('wpos_license_token');
        if (empty($licenseToken)) {
            // No token stored - may be old installation, require re-validation
            return false;
        }

        // If transient is valid, trust it (avoids decoding token on every request)
        if ($licenseStatus === 'valid') {
            return true;
        }

        // Transient expired — verify the token directly
        $tokenValid = self::verifyLicenseToken($licenseToken);

        if ($tokenValid) {
            // Token checked out — refresh the fast-path cache AND the durable
            // last-known-good stamp that anchors the outage grace window.
            self::markLicenseValidated('token_verified');
        }

        // If token is also expired, verifyLicenseToken already called scheduleRevalidation()
        return $tokenValid;
    }

    /**
     * Record a positive license validation: fast-path transient for cheap
     * checks PLUS the durable last-known-good timestamp (kanban #1172). Call
     * this — not a bare set_transient — everywhere the license is confirmed
     * valid, so the grace window keeps re-anchoring while the site is healthy.
     *
     * @param string $source Which code path confirmed validity (for logs).
     */
    public static function markLicenseValidated(string $source): void {
        set_transient('wpos_license_status', 'valid', DAY_IN_SECONDS);
        update_option(self::LICENSE_LAST_VALID_OPTION, time(), false);
        self::logEvent('license_marked_valid', ['source' => $source]);
    }

    /**
     * Durable, capped audit trail of license state changes (kanban #1172).
     *
     * logEvent() is WP_DEBUG-gated so production detaches were untraceable.
     * This writes the last 50 license lifecycle events (grace activations,
     * state clears, explicit revocations) to an option so support can read
     * `wp option get wpos_license_audit_log` on any site and see exactly
     * which code path detached a license and when. Consecutive repeats of the
     * same event within 15 minutes collapse into one entry with a count, so
     * a flapping check can't flood out the interesting history.
     *
     * @param string $event Event slug.
     * @param array  $data  Context (keep it small — it's stored in the DB).
     */
    public static function recordLicenseAudit(string $event, array $data = []): void {
        $log = get_option('wpos_license_audit_log', []);
        if (!is_array($log)) {
            $log = [];
        }

        $idx  = count($log) - 1;
        $last = $idx >= 0 && is_array($log[$idx]) ? $log[$idx] : null;
        if ($last !== null
            && ($last['event'] ?? '') === $event
            && ($last['data'] ?? []) === $data
            && (time() - (int) ($last['last_at'] ?? 0)) < 15 * MINUTE_IN_SECONDS) {
            $log[$idx]['count']   = (int) ($last['count'] ?? 1) + 1;
            $log[$idx]['last_at'] = time();
        } else {
            $log[] = [
                'event'   => $event,
                'at'      => time(),
                'last_at' => time(),
                'count'   => 1,
                'data'    => $data,
            ];
            if (count($log) > 50) {
                $log = array_slice($log, -50);
            }
        }

        update_option('wpos_license_audit_log', $log, false);
        self::logEvent($event, $data);
    }

    /**
     * Whether the outage grace window still covers this site (kanban #1172).
     *
     * Called from validation-failure paths that are NOT an explicit backend
     * rejection. Returning true keeps hasValidLicense() true — the user never
     * sees the connect-license screen for infrastructure noise — while a
     * short-lived status transient paces retries and scheduleRevalidation()
     * works on refreshing the token in the background.
     *
     * @param string $reason Which failure path asked for grace (for the audit log).
     * @return bool True while within LICENSE_GRACE_PERIOD of the last known-good validation.
     */
    private static function licenseGraceActive(string $reason): bool {
        // Grace only ever applies to a site that genuinely activated before:
        // it must still hold a license key AND a backend-issued token.
        if (empty(self::getLicenseKey()) || empty(get_option('wpos_license_token'))) {
            return false;
        }

        $lastValid = (int) get_option(self::LICENSE_LAST_VALID_OPTION, 0);
        if ($lastValid === 0) {
            // Site validated before this stamp existed (plugin upgraded mid-
            // outage). Bootstrap to now so it gets a full window instead of
            // detaching; an explicit backend rejection still ends it early.
            $lastValid = time();
            update_option(self::LICENSE_LAST_VALID_OPTION, $lastValid, false);
        }

        if (time() - $lastValid > self::LICENSE_GRACE_PERIOD) {
            self::recordLicenseAudit('license_grace_exhausted', [
                'source'        => $reason,
                'last_valid_at' => $lastValid,
            ]);
            return false;
        }

        // Short "valid" cache: keeps admin pages fast during the outage and
        // paces re-checks to the same cadence as the inline-revalidation rate
        // limit. When the backend recovers, the next attempt (≤5 min away)
        // refreshes the real token and re-anchors the grace window.
        set_transient('wpos_license_status', 'valid', 5 * MINUTE_IN_SECONDS);
        self::recordLicenseAudit('license_grace_active', [
            'source'        => $reason,
            'last_valid_at' => $lastValid,
        ]);
        self::scheduleRevalidation();
        return true;
    }

    /**
     * Verify a license token from the backend
     *
     * Token format: base64(json({accountId, siteId, plan, status, issuedAt, expiresAt, signature}))
     * Signature: HMAC-SHA256(json(payload), secret)
     *
     * We can't verify the signature without the backend's secret, but we CAN:
     * 1. Check the token structure
     * 2. Check the expiration time
     * 3. Check that siteId matches our stored siteId
     *
     * The real verification happens when we make API calls to the backend.
     *
     * @param string $token The license token
     * @return bool
     */
    private static function verifyLicenseToken(string $token): bool {
        try {
            $decoded = json_decode(base64_decode($token), true);
            if (!$decoded) {
                // Corrupt stored token (interrupted write, host search-replace
                // mangling the option). The KEY may still be perfectly valid —
                // self-heal via revalidation, keep the site licensed meanwhile.
                self::logEvent('license_token_invalid', ['reason' => 'decode_failed']);
                self::scheduleRevalidation();
                return self::licenseGraceActive('token_decode_failed');
            }

            // Check required fields
            if (!isset($decoded['siteId'], $decoded['expiresAt'], $decoded['signature'], $decoded['status'])) {
                self::logEvent('license_token_invalid', ['reason' => 'missing_fields']);
                self::scheduleRevalidation();
                return self::licenseGraceActive('token_missing_fields');
            }

            // Check expiration
            if ($decoded['expiresAt'] < time()) {
                // Token expired — try inline revalidation before deciding.
                // This prevents the user from seeing a "license expired" flash.
                $revalidation = self::inlineRevalidate();
                if ($revalidation === 'valid') {
                    return true;
                }
                self::logEvent('license_token_expired', ['expiresAt' => $decoded['expiresAt']]);
                self::scheduleRevalidation();
                if ($revalidation === 'invalid') {
                    // The backend explicitly rejected the key — a genuine
                    // detach, no grace. (kanban #1172)
                    self::recordLicenseAudit('license_explicitly_invalid', [
                        'source' => 'inline_revalidation',
                    ]);
                    return false;
                }
                // 'error' / 'skipped': network failure, 5xx, rate limit — NOT
                // proof of revocation. A token expiring is a scheduled event;
                // pairing it with a transient backend blip must not throw the
                // user to the connect screen. (kanban #1172)
                return self::licenseGraceActive('token_expired_revalidation_' . $revalidation);
            }

            // Check site ID matches
            $storedSiteId = get_option('wpos_site_id', '');
            if ($decoded['siteId'] !== $storedSiteId) {
                // Site id drifted (backend minted a new id after a URL change,
                // option wiped/restored from backup). Revalidation re-registers
                // the site and re-syncs both the token and wpos_site_id —
                // schedule it and keep the license through the grace window.
                self::logEvent('license_token_invalid', ['reason' => 'site_mismatch']);
                self::scheduleRevalidation();
                return self::licenseGraceActive('site_mismatch');
            }

            // Check status is active
            if ($decoded['status'] !== 'active') {
                // An explicit non-active status inside the signed token
                // (suspended, cancelled) is a backend-issued state, not
                // infrastructure noise — fail closed. Still schedule a
                // revalidation so a since-reactivated account self-heals.
                self::logEvent('license_token_invalid', ['reason' => 'status_not_active', 'status' => $decoded['status']]);
                self::scheduleRevalidation();
                self::recordLicenseAudit('license_explicitly_invalid', [
                    'source' => 'token_status_' . (is_scalar($decoded['status']) ? (string) $decoded['status'] : 'unknown'),
                ]);
                return false;
            }

            return true;
        } catch (\Throwable $e) {
            self::logEvent('license_token_error', ['error' => $e->getMessage()]);
            return self::licenseGraceActive('token_exception');
        }
    }

    /**
     * Ask the backend, right now, whether this key is still licensed.
     *
     * The public way to get a VERDICT rather than infer one from a status
     * code. ReactChatPage::getConnectionToken() used to read a 401/403 from
     * the token mint as proof the licence was gone, and close the gate for a
     * full day on the strength of it. That endpoint answers 403 for a dozen
     * things that are not licence decisions — an operator hold, a site row
     * that has not caught up, and, until the backend was taught otherwise,
     * every internal failure it had — so a working install was told to paste
     * its key again while the key sat in the database, still valid.
     *
     * Nothing may close the licence gate on a guess. This is how a caller
     * stops guessing: it asks, and it gets the same four answers the rest of
     * the licence code works in, with the same meaning. Only 'invalid' — the
     * backend answering the licence question with a no — is grounds to detach.
     *
     * Rate-limited to one call per five minutes by inlineRevalidate(), so a
     * rejection storm costs one request; 'skipped' is the answer in between
     * and is deliberately NOT a verdict. A background revalidation is queued
     * whenever the answer is anything but 'valid', so a licence that really
     * has gone is settled by cron within the hour even if every inline attempt
     * was rate-limited.
     *
     * @return string 'valid'   — backend confirmed, fresh token stored;
     *                'invalid' — backend answered the licence question with a no;
     *                'error'   — network/5xx/garbled response, truth unknown;
     *                'skipped' — rate-limited, no attempt made.
     */
    public static function licenseVerdict(): string {
        $verdict = self::inlineRevalidate();
        if ($verdict !== 'valid') {
            self::scheduleRevalidation();
        }
        return $verdict;
    }

    /**
     * Try to revalidate the license inline (blocking).
     * Called when the token is expired to refresh it before showing an error.
     * Rate-limited to once per 5 minutes to avoid hammering the backend.
     *
     * The outcome distinguishes an EXPLICIT backend rejection from
     * infrastructure noise, because only the former may detach the license
     * (kanban #1172):
     *
     * @return string 'valid'   — backend confirmed, fresh token stored;
     *                'invalid' — backend answered the license question with a no;
     *                'error'   — network/5xx/garbled response, truth unknown;
     *                'skipped' — rate-limited, no attempt made.
     */
    private static function inlineRevalidate(): string {
        // Rate limit: once per 5 minutes
        if (get_transient('wpos_inline_revalidation_attempted')) {
            return 'skipped';
        }
        set_transient('wpos_inline_revalidation_attempted', true, 5 * MINUTE_IN_SECONDS);

        $licenseKey = self::getLicenseKey();
        if (empty($licenseKey)) {
            return 'error';
        }

        $apiUrl = \WPOS\Chat\Settings::getApiUrl();
        if (empty($apiUrl)) {
            return 'error';
        }

        $response = wp_remote_post($apiUrl . '/api/license/validate', [
            'body' => wp_json_encode([
                'licenseKey' => $licenseKey,
                'siteUrl' => home_url(),
                /* Background re-check of a key already on file. Must not
                   resurrect a site the user removed from the dashboard. */
                'intent' => 'heartbeat',
                'installId' => self::getInstallId(),
            ]),
            'headers' => ['Content-Type' => 'application/json'],
            'timeout' => 10,
        ]);

        if (is_wp_error($response)) {
            self::logEvent('license_inline_revalidation_error', [
                'error' => $response->get_error_message(),
            ]);
            return 'error';
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if (!empty($body['valid'])) {
            // Store the fresh token
            if (!empty($body['licenseToken'])) {
                update_option('wpos_license_token', $body['licenseToken']);
            }
            // The validate response carries the backend's id for this site.
            // Fill it in when we hold none: a site can be fully licensed and
            // still miss the option (sandbox provisioning, partial restore),
            // and every route that forwards siteId then answers 400 "License
            // not configured." A DIFFERENT id is deliberately left alone here —
            // that is an identity change, and registerSiteWithBackend() owns it
            // because it also drops the connection-token cache and re-registers
            // the MCP credentials against the new id.
            if (!empty($body['siteId']) && (string) get_option('wpos_site_id', '') === '') {
                update_option('wpos_site_id', $body['siteId']);
            }
            // Also refresh the account address — the default destination for
            // handoff password resets. See handoffRecoveryEmail().
            self::rememberAccountEmail($body);
            self::markLicenseValidated('inline_revalidation');

            self::logEvent('license_inline_revalidated');
            return 'valid';
        }

        // Explicit rejection ONLY when the backend actually answered the
        // license question: a non-5xx response whose JSON body carries the
        // contract's `valid` key. 5xx, 429, HTML error pages from a proxy and
        // JSON without `valid` are infrastructure noise — truth unknown.
        if (is_array($body) && array_key_exists('valid', $body) && $code < 500 && $code !== 429) {
            return 'invalid';
        }

        self::logEvent('license_inline_revalidation_error', ['code' => $code]);
        return 'error';
    }

    /**
     * Schedule a background re-validation of the license
     * This is called when the token expires to refresh it
     */
    private static function scheduleRevalidation(): void {
        // Only schedule once per hour to avoid hammering the backend
        if (get_transient('wpos_revalidation_scheduled')) {
            return;
        }

        set_transient('wpos_revalidation_scheduled', true, HOUR_IN_SECONDS);

        // Schedule the re-validation
        if (!wp_next_scheduled('wpos_revalidate_license')) {
            wp_schedule_single_event(time() + 60, 'wpos_revalidate_license');
        }
    }

    /**
     * Per-user meta holding the UNIX timestamp of the last successful unlock.
     * Presence alone does not grant access — see isHandoffUnlocked().
     */
    private const HANDOFF_UNLOCK_META = '_wpos_handoff_unlocked_at';

    /**
     * Per-user meta holding a PENDING one-time grant: the UNIX timestamp at
     * which a correct password was accepted, admitting exactly ONE admin page
     * load.
     *
     * The stamp above is deliberately not enough to render an unlocked page: a
     * handed-over site has to show the lock screen every time WPOS is opened,
     * so a refresh, a second tab and a click from the sidebar all re-ask for
     * the password. Only the page load that immediately follows a correct
     * password spends this grant, and spending it is what unlocks that load.
     *
     * This used to be a random token echoed back on the redirect's query
     * string (?handoff_unlocked=…). It worked, but it put a credential in the
     * address bar of a handed-over site — into browser history, into anything
     * syncing that history, and in front of whoever is sitting at the client's
     * desk. Holding it server-side gives the same one-load semantics with
     * nothing to display: the redirect is now a plain admin URL.
     *
     * Nothing is lost by dropping the token. It was never a second secret —
     * the password was already proven, and the token was minted for that same
     * user seconds earlier — it only marked "this is the redirect I just
     * issued". The freshness window below marks the same thing.
     */
    private const HANDOFF_UNLOCK_PENDING_META = '_wpos_handoff_unlock_pending';

    /**
     * How long a pending grant stays spendable.
     *
     * It exists to cover one redirect, so this is a transit allowance, not a
     * session: long enough to survive a slow round trip, short enough that a
     * grant nobody used cannot sit waiting to unlock some later page load.
     */
    private const HANDOFF_UNLOCK_PENDING_TTL = 60;

    /**
     * Whether this request has already been granted the unlock.
     *
     * Only *positive* results are memoised, and for two reasons. Consuming the
     * one-time token must happen once per request while every later caller in
     * that request still sees "unlocked" — menu registration, chat suppression
     * and page rendering each ask independently and must agree. And caching a
     * negative would be a trap: isHandoffMode() runs as early as plugins_loaded,
     * before REST_REQUEST is defined and potentially before the current user is
     * resolved, so an early "no" must never stick.
     */
    private static bool $unlockGrantedThisRequest = false;

    /**
     * Option holding the timestamp before which every unlock session is void.
     * Bumped whenever handoff mode is switched ON, so re-handing a site over
     * always starts locked no matter who unlocked it last time.
     */
    private const HANDOFF_UNLOCK_EPOCH = 'wpos_handoff_unlock_epoch';

    /**
     * How long an unlocked page's background requests keep working. It no longer
     * governs what the admin *sees* — every page load re-asks for the password
     * regardless — so this only has to outlast a working session at the panel,
     * while still expiring a browser left open on a client's desk by next day.
     */
    private const HANDOFF_UNLOCK_TTL = 12 * HOUR_IN_SECONDS;

    /**
     * The stored handoff flag, ignoring any unlock session.
     *
     * This is the site's real state — "is this site handed over to a client".
     * Use it for anything that reports or mutates that state (the Handoff tab
     * snapshot, enable/disable guards, dashboard sync). For "should this
     * request see the locked-down UI", use isHandoffMode() instead.
     *
     * @return bool
     */
    public static function isHandoffModeRaw(): bool {
        return (bool) get_option('wpos_handoff_mode', false);
    }

    /* ── Handoff panel access ──────────────────────────────────────────────
     *
     * Handoff used to be all-or-nothing beyond chat: Settings and Connectors
     * were locked outright and every other right-panel surface was simply
     * whatever the app happened to show. These give the agency a switch per
     * surface, so a handover can leave the client exactly the tools they are
     * meant to have.
     */

    /**
     * Every gateable right-panel surface, keyed exactly as the chat app's
     * FixedTabId union — the two lists have to agree or a toggle silently
     * governs nothing. constants/panelCapabilities.ts is the other half.
     */
    public const HANDOFF_PANEL_KEYS = [
        'preview',
        'site-tree',
        'library',
        'skills',
        'playbook',
        'connectors',
        'abilities',
        'support',
        'bug',
        'settings',
        'branding-kit',
    ];

    /**
     * Panels withheld unless the agency says otherwise.
     *
     * Settings and Connectors carry licence, usage, account and credential
     * state — the agency's, not the client's — so they are the two that start
     * off. Everything else starts on, which is what the product did before
     * these switches existed: a site that never opens the Handoff tab behaves
     * exactly as it did before this shipped.
     */
    private const HANDOFF_PANELS_OFF_BY_DEFAULT = ['settings', 'connectors', 'settings.referrals'];

    /**
     * Sub-permissions — finer switches inside a granted panel, keyed
     * `<parent>.<sub>`. Stored and resolved alongside the panel switches, so
     * they share one option, one snapshot map and one hidden list. The chat
     * app's SUB_PERMISSIONS is the other half.
     *
     * The three non-referral Settings tabs start ON: granting Settings has
     * always exposed them, and a handover must not change shape on upgrade.
     * Referrals starts OFF — it is the agency's own invite link, and was never
     * shown behind a handover before.
     */
    public const HANDOFF_SUB_PERMISSION_KEYS = [
        // "Change" halves of panels the agency grants for looking. All start
        // ON: before these existed a granted panel carried every action in it.
        'site-tree.edit',
        'library.delete',
        'skills.manage',
        'playbook.edit',
        'connectors.connect',
        'connectors.disconnect',
        'abilities.run',
        'support.reply',
        'settings.preferences',
        'settings.account',
        'settings.usage',
        'settings.referrals',
    ];

    /**
     * Option holding ONLY the explicit overrides, as [ key => bool ].
     *
     * Deliberately not a full map. Storing every key would freeze the list at
     * write time, so a panel added in a later release would arrive already
     * recorded as "off" on every site that had ever saved — and would need a
     * migration to un-freeze. Holding just the decisions the agency actually
     * made lets a new panel pick up its default everywhere, with no migration.
     */
    private const HANDOFF_PANELS_OPTION = 'wpos_handoff_panels';

    /**
     * The resolved visibility of every panel, as [ key => bool ].
     *
     * @return array<string, bool>
     */
    public static function getHandoffPanels(): array {
        $stored = get_option(self::HANDOFF_PANELS_OPTION, []);
        if (!is_array($stored)) {
            $stored = [];
        }

        $panels = [];
        foreach (array_merge(self::HANDOFF_PANEL_KEYS, self::HANDOFF_SUB_PERMISSION_KEYS) as $key) {
            $panels[$key] = array_key_exists($key, $stored)
                ? (bool) $stored[$key]
                : !in_array($key, self::HANDOFF_PANELS_OFF_BY_DEFAULT, true);
        }

        // Abilities used to be governed by the Settings switch. Until the
        // agency decides it separately, it keeps following Settings, so a
        // handover that already granted (or withheld) Settings doesn't change
        // shape on upgrade. Resolved after the loop: 'settings' comes later in
        // the key list.
        if (!array_key_exists('abilities', $stored)) {
            $panels['abilities'] = $panels['settings'];
        }

        return $panels;
    }

    /**
     * Whether THIS request is behind the handover and `$key` is withheld from it.
     *
     * Per-request lock (isHandoffMode), not the raw flag: an unlocked agency
     * admin withholds nothing from themselves — same rule the chat app applies
     * in hiddenPanelKeys().
     */
    public static function isHandoffPanelWithheld(string $key): bool {
        if (!self::isHandoffMode()) {
            return false;
        }

        $panels = self::getHandoffPanels();

        // A sub-permission is withheld with its parent too.
        $dot = strpos($key, '.');
        if ($dot !== false) {
            $parent = substr($key, 0, $dot);
            if (array_key_exists($parent, $panels) && !$panels[$parent]) {
                return true;
            }
        }

        return array_key_exists($key, $panels) && !$panels[$key];
    }

    /**
     * The panels a client must not see, as a plain list.
     *
     * Empty outside handoff: these switches describe what a handover withholds,
     * so with no handover there is nothing to withhold. Reading the raw flag
     * rather than the per-request one on purpose — an unlocked agency admin is
     * still standing on a handed-over site, and the panels they are choosing
     * for the client should not vanish from under them while they do it.
     *
     * @return list<string>
     */
    public static function hiddenHandoffPanels(): array {
        if (!self::isHandoffModeRaw()) {
            return [];
        }

        $hidden = [];
        foreach (self::getHandoffPanels() as $key => $visible) {
            if (!$visible) {
                $hidden[] = $key;
            }
        }

        return $hidden;
    }

    /**
     * Merge a partial update into the stored overrides.
     *
     * Only the keys actually sent are touched, so a save from one card cannot
     * blank a decision made on another, and unknown keys are dropped rather
     * than persisted — the option is read back by key, and junk in it would
     * outlive whatever wrote it.
     *
     * @param array<string, mixed> $patch
     */
    public static function patchHandoffPanels(array $patch): void {
        $stored = get_option(self::HANDOFF_PANELS_OPTION, []);
        if (!is_array($stored)) {
            $stored = [];
        }

        foreach ($patch as $key => $value) {
            if (!in_array($key, self::HANDOFF_PANEL_KEYS, true)
                && !in_array($key, self::HANDOFF_SUB_PERMISSION_KEYS, true)) {
                continue;
            }
            $stored[$key] = (bool) rest_sanitize_boolean($value);
        }

        update_option(self::HANDOFF_PANELS_OPTION, $stored);
    }

    /**
     * Whether this site holds a handoff password at all.
     *
     * Distinct from verifying one: a handover pushed from the dashboard sets
     * no local hash (the dashboard has none to send), and a site in that state
     * cannot be unlocked, cannot be disabled, and cannot have its password
     * reset — every one of those paths checks a hash that does not exist. The
     * claim screen repairs it; this is the condition that routes there.
     *
     * @return bool
     */
    public static function hasHandoffPassword(): bool {
        return (string) get_option('wpos_handoff_password', '') !== '';
    }

    /**
     * Whether THIS request must be treated as locked down.
     *
     * Entering the handoff password no longer switches handoff off — it admits
     * that one user to the regular dashboard while the site stays handed over
     * for everyone else. Every existing gate (menu registration, chat
     * suppression, settings writes) reads this, so an unlocked admin
     * transparently sees the normal product.
     *
     * The admission lasts a single page load: reopening, refreshing or opening
     * WPOS in a second tab lands back on the lock screen. See
     * isHandoffUnlocked() for how that is enforced without breaking the REST
     * calls made by a page that is already open.
     *
     * @return bool
     */
    public static function isHandoffMode(): bool {
        if (!self::isHandoffModeRaw()) {
            return false;
        }

        /* The licence gate outranks the handoff gate.
         *
         * A handover is a thing an agency does with a licensed site. Strip the
         * licence — cleared by hand, removed from the dashboard, lapsed — and
         * the handover is a lock on a door to an empty room: the client meets a
         * password prompt, and the owner who holds that password gets through
         * it only to be told the licence is gone. Two screens deep for one
         * problem, and the second one is the only one they can act on.
         *
         * So an unlicensed site shows the licence screen and nothing else. The
         * handover is not cancelled — wpos_handoff_mode and the password
         * are left exactly as they are, so re-entering a key restores the
         * handover intact rather than quietly handing the client a site the
         * agency still believes is locked.
         *
         * The condition is "is there a key at all", NOT hasValidLicense(), for
         * two reasons found in review (Atif):
         *
         *  1. hasValidLicense() fails closed on `domain_mismatch` — and the
         *     client, who is an administrator of their own site, can produce a
         *     domain mismatch from Settings → General by editing the Site
         *     Address. That made the lock screen something the locked-out party
         *     could switch off, and took the licence key in the settings
         *     snapshot out with it.
         *  2. It is not free. An expired token falls through to
         *     inlineRevalidate(), which is a blocking wp_remote_post with a 10s
         *     timeout; this gate runs as early as plugins_loaded, so a backend
         *     that is merely slow would hang admin page loads behind it.
         *
         * A missing key is the state the licence screen actually keys off, it
         * is one option read, and the paths that drop a site (cleared by hand,
         * removed from the dashboard) all clear the key. */
        if (self::getLicenseKey() === '') {
            return false;
        }

        return !self::isHandoffUnlocked();
    }

    /**
     * Whether THIS request holds the unlock.
     *
     * Two different questions hide behind one method, and they get different
     * answers on purpose:
     *
     *   - A background request (REST, admin-ajax) is work done *by* an already
     *     open page. It rides the unlock stamp, so a panel that was legitimately
     *     unlocked keeps saving instead of 409ing halfway through a session.
     *   - An admin page load has to present the one-time token minted by the
     *     unlock POST. Nothing else gets in, which is what makes the lock screen
     *     appear on every refresh, every new tab and every fresh open while the
     *     site is handed over.
     *
     * @return bool
     */
    public static function isHandoffUnlocked(): bool {
        if (self::$unlockGrantedThisRequest) {
            return true;
        }

        // Only reached when handoff is actually on (see isHandoffMode), so the
        // cost of resolving the current user is confined to handed-over sites.
        // pluggable.php lands after plugin files are included but before
        // plugins_loaded — bail rather than fatal if anything calls in earlier.
        if (!function_exists('wp_get_current_user')) {
            return false;
        }

        $userId = get_current_user_id();
        if (!$userId) {
            return false;
        }

        if (!self::hasLiveHandoffUnlockStamp($userId)) {
            return false;
        }

        if (self::isBackgroundRequest()) {
            self::$unlockGrantedThisRequest = true;
            return true;
        }

        return self::consumeHandoffPageGrant($userId);
    }

    /**
     * Whether the user's unlock stamp is live: it exists, it hasn't aged out,
     * and it post-dates the last revocation. The epoch check is what makes
     * "enable handoff" trustworthy — without it a stale stamp from a previous
     * handover would silently unlock the new one.
     *
     * @param int $userId
     * @return bool
     */
    private static function hasLiveHandoffUnlockStamp(int $userId): bool {
        $unlockedAt = (int) get_user_meta($userId, self::HANDOFF_UNLOCK_META, true);
        if ($unlockedAt <= 0) {
            return false;
        }
        if ($unlockedAt + self::HANDOFF_UNLOCK_TTL <= time()) {
            return false;
        }

        return $unlockedAt >= (int) get_option(self::HANDOFF_UNLOCK_EPOCH, 0);
    }

    /**
     * Spend the one-time page grant, if this request is carrying it.
     *
     * @param int $userId
     * @return bool
     */
    private static function consumeHandoffPageGrant(int $userId): bool {
        $mintedAt = (int) get_user_meta($userId, self::HANDOFF_UNLOCK_PENDING_META, true);
        if ($mintedAt <= 0) {
            return false;
        }

        // Spent on sight, whether or not it was still fresh — an expired grant
        // is finished either way, and leaving it behind would mean re-reading
        // the same dead row on every later page load.
        delete_user_meta($userId, self::HANDOFF_UNLOCK_PENDING_META);

        if ($mintedAt + self::HANDOFF_UNLOCK_PENDING_TTL <= time()) {
            self::logEvent('handoff_unlock_page_grant_expired', ['user_id' => $userId]);
            return false;
        }

        // Re-stamp so the background-request window tracks the page that is
        // actually open now, rather than counting down from the first unlock.
        update_user_meta($userId, self::HANDOFF_UNLOCK_META, time());

        self::$unlockGrantedThisRequest = true;
        self::logEvent('handoff_unlock_page_grant_spent', ['user_id' => $userId]);

        return true;
    }

    /**
     * Whether this request is work done on behalf of an already-rendered page
     * rather than a page load of its own.
     *
     * REST_REQUEST is defined during rest_api_loaded(), i.e. on parse_request —
     * later than plugins_loaded, so an early caller sees false here. That is
     * why a negative from isHandoffUnlocked() is never memoised.
     *
     * @return bool
     */
    private static function isBackgroundRequest(): bool {
        if (defined('REST_REQUEST') && REST_REQUEST) {
            return true;
        }
        if (function_exists('wp_doing_ajax') && wp_doing_ajax()) {
            return true;
        }
        if (defined('DOING_CRON') && DOING_CRON) {
            return true;
        }

        /* REST, recognised by its URL rather than by REST_REQUEST.
         *
         * REST_REQUEST is defined at parse_request. Plugin::initChat() asks
         * isChatSuppressed() — and so this — at plugins_loaded, which is
         * earlier, so on a REST request every check above answers false and
         * the request is mistaken for a page load. It then spends the one-time
         * page grant that the browser's next page load was going to need.
         *
         * The symptom is a handover that admits you on some refreshes and
         * shows the lock screen on others, with nothing the user did to
         * explain the difference: whichever of the page load and a background
         * REST call reaches plugins_loaded first takes the grant, and the chat
         * app makes those calls constantly.
         *
         * DOING_AJAX and DOING_CRON need no equivalent — admin-ajax.php and
         * wp-cron.php both define them before wp-load.php runs, so they are
         * already true this early.
         */
        $path = (string) wp_parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);

        // ?rest_route= — the form used when pretty permalinks are off.
        if (isset($_GET['rest_route'])) {
            return true;
        }

        if ($path !== '' && function_exists('rest_get_url_prefix')) {
            /* Matched anywhere in the path, not just at the start: a subdirectory
               install serves REST from /subdir/wp-json/…, and anchoring this to
               position 0 would quietly re-open the bug on exactly those sites. */
            $prefix = '/' . trim((string) rest_get_url_prefix(), '/') . '/';
            if (strpos($path, $prefix) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Open an unlock session for the current user, and arm the one-time grant
     * that admits the page load immediately after it. Callers must verify the
     * password first — this does no authentication of its own.
     *
     * Returns nothing: the grant lives in user meta, so the caller's redirect
     * is a plain admin URL with no token to carry.
     */
    public static function startHandoffUnlockSession(): void {
        $userId = get_current_user_id();
        if (!$userId) {
            return;
        }

        update_user_meta($userId, self::HANDOFF_UNLOCK_META, time());
        update_user_meta($userId, self::HANDOFF_UNLOCK_PENDING_META, time());
        self::logEvent('handoff_unlock_session_started', ['user_id' => $userId]);
    }

    /**
     * Close the current user's unlock session — the "lock again" path, and the
     * cleanup after handoff is switched off entirely (the stamp is meaningless
     * then, and leaving it behind would pre-unlock the next handover for its
     * remaining TTL).
     */
    public static function endHandoffUnlockSession(): void {
        $userId = get_current_user_id();
        if ($userId) {
            delete_user_meta($userId, self::HANDOFF_UNLOCK_META);
            delete_user_meta($userId, self::HANDOFF_UNLOCK_PENDING_META);
        }

        // Drop the memo too, or the snapshot returned by the very request that
        // re-locked would still report "unlocked".
        self::$unlockGrantedThisRequest = false;
    }

    /**
     * Invalidate every unlock session on the site. Called whenever handoff is
     * switched ON so the lock screen is what everyone sees, including the
     * admin who just enabled it (their stamp is dropped outright rather than
     * relying on the epoch, which is only second-granular).
     */
    public static function revokeHandoffUnlockSessions(): void {
        update_option(self::HANDOFF_UNLOCK_EPOCH, time());
        self::endHandoffUnlockSession();
    }

    /**
     * When the current unlock session lapses, as a UNIX timestamp. 0 when
     * there is no live session.
     *
     * @return int
     */
    public static function handoffUnlockExpiresAt(): int {
        $userId = get_current_user_id();
        // Reads the stamp, not isHandoffUnlocked(): this reports how long the
        // open page's background requests have left, and asking the page-load
        // question here would answer 0 on every request but the granted one.
        if (!$userId || !self::hasLiveHandoffUnlockStamp($userId)) {
            return 0;
        }
        $unlockedAt = (int) get_user_meta($userId, self::HANDOFF_UNLOCK_META, true);

        return $unlockedAt + self::HANDOFF_UNLOCK_TTL;
    }

    /* ── Handoff surface grants ────────────────────────────────────────────
     *
     * Separate from the unlock above, and weaker on purpose. The unlock is the
     * agency proving who they are with the password; a surface grant only says
     * "you arrived from the handoff screen", and the client — who has no
     * password — is meant to hold one.
     */

    /**
     * Per-user meta holding one-time grants, as [ page slug => minted-at ].
     *
     * Chat stays reachable during handoff when show_chat is set, but not
     * reachable *directly*: a reload, a bookmark or a second tab has to come
     * back through the handoff screen. So each "Available to you" card arms a
     * grant as that screen renders, and opening the page spends it.
     *
     * A grant admits the page load and nothing more. Handoff mode stays on, so
     * the client still gets the branded view with Settings and Connectors
     * locked — this is routing, not authentication.
     *
     * Held server-side rather than echoed as ?handoff_open=<token>, for the
     * same reason as the unlock grant above: this is the CLIENT's browser on a
     * handed-over site, and a token in that address bar is a credential on
     * display to anyone near the screen. The card links are plain admin URLs
     * now. The slug in the URL already says which surface is being asked for,
     * so the token was only ever marking "you arrived from the handoff screen"
     * — which is exactly what an armed, short-lived grant marks.
     */
    private const HANDOFF_SURFACE_GRANT_META = '_wpos_handoff_surface_grants';

    /**
     * How long an armed surface grant stays spendable — one click's worth of
     * reading the screen it was drawn on, not a session.
     */
    private const HANDOFF_SURFACE_GRANT_TTL = 15 * MINUTE_IN_SECONDS;

    /** Slugs already admitted this request, so repeated asks agree. */
    private static array $surfaceGrantsThisRequest = [];

    /**
     * Arm a one-time grant admitting one page load of $slug.
     *
     * Re-rendering the handoff screen re-arms every card, so a copy left open
     * in another tab keeps working rather than being retired — the old token
     * scheme invalidated it, which was never the intent. A grant is still spent
     * on first use, so the second click on either copy comes back here.
     *
     * @param string $slug Page slug the grant admits.
     */
    public static function mintHandoffSurfaceGrant(string $slug): void {
        $userId = get_current_user_id();
        if (!$userId || $slug === '') {
            return;
        }

        $grants = get_user_meta($userId, self::HANDOFF_SURFACE_GRANT_META, true);
        if (!is_array($grants)) {
            $grants = [];
        }
        $grants[$slug] = time();
        update_user_meta($userId, self::HANDOFF_SURFACE_GRANT_META, $grants);
    }

    /**
     * Spend the armed grant for $slug, if this user is holding a live one.
     *
     * @param string $slug
     * @return bool
     */
    public static function consumeHandoffSurfaceGrant(string $slug): bool {
        if (!empty(self::$surfaceGrantsThisRequest[$slug])) {
            return true;
        }

        $userId = get_current_user_id();
        if (!$userId) {
            return false;
        }

        $grants = get_user_meta($userId, self::HANDOFF_SURFACE_GRANT_META, true);
        if (!is_array($grants) || empty($grants[$slug])) {
            return false;
        }

        $mintedAt = (int) $grants[$slug];

        // Spent whether or not it was still live, for the same reason as the
        // unlock grant: an expired grant is finished, and leaving it in the
        // array means re-reading a dead entry on every later page load.
        unset($grants[$slug]);
        if (!empty($grants)) {
            update_user_meta($userId, self::HANDOFF_SURFACE_GRANT_META, $grants);
        } else {
            delete_user_meta($userId, self::HANDOFF_SURFACE_GRANT_META);
        }

        if ($mintedAt <= 0 || $mintedAt + self::HANDOFF_SURFACE_GRANT_TTL <= time()) {
            return false;
        }

        self::$surfaceGrantsThisRequest[$slug] = true;

        return true;
    }

    /* ── Handoff password recovery ─────────────────────────────────────────
     *
     * The password is the agency's, not the client's, and during handoff the
     * client is a WordPress administrator too. So recovery cannot work like
     * WordPress's own: it must not deliver anywhere the person at the lock
     * screen can already read. Everything below follows from that.
     */

    /** Option holding the live reset token: { hash, expires, created }. */
    private const HANDOFF_RESET_OPTION = 'wpos_handoff_reset';

    /** Address the reset link is delivered to (the agency's, captured on enable). */
    private const HANDOFF_RECOVERY_EMAIL = 'wpos_handoff_recovery_email';

    /**
     * How long a reset link stays usable. Matches the dashboard's own account
     * password reset (user-app: forgot-password route) so the two flows make
     * the same promise — the email says "1 hour" either way.
     */
    private const HANDOFF_RESET_TTL = HOUR_IN_SECONDS;

    /** Minimum gap between sends, so the button can't be used as a mail cannon. */
    private const HANDOFF_RESET_THROTTLE = 5 * MINUTE_IN_SECONDS;

    /**
     * Remember where reset links should go. Called when handoff is enabled,
     * with the enabling admin's address — they are the agency, by definition
     * of who performs the handover.
     *
     * @param string $email Blank is ignored, so a caller with nothing to offer
     *                      leaves the previous (still valid) address in place.
     */
    public static function setHandoffRecoveryEmail(string $email): void {
        $email = sanitize_email($email);
        if ($email !== '' && is_email($email)) {
            update_option(self::HANDOFF_RECOVERY_EMAIL, $email);
        }
    }

    /** The WPOS account this site's licence belongs to, learned at activation. */
    private const ACCOUNT_EMAIL = 'wpos_account_email';

    /**
     * Remember the WPOS account address from a licence validation response.
     *
     * Called on every successful validate, so the address is refreshed whenever
     * the licence is re-checked rather than only at first activation.
     *
     * @param array $body Decoded /api/license/validate response.
     */
    public static function rememberAccountEmail(array $body): void {
        $email = isset($body['email']) ? sanitize_email((string) $body['email']) : '';
        if ($email !== '' && is_email($email)) {
            update_option(self::ACCOUNT_EMAIL, $email);
        }
        self::rememberBackendFeatures($body);
    }

    /** Backend feature switch for Site Agents, learned from each licence validate. */
    public const BACKEND_SITE_AGENTS = 'wpos_backend_site_agents';

    /** When the switch above was last read from the backend (unix seconds). */
    public const BACKEND_SITE_AGENTS_AT = 'wpos_backend_site_agents_at';

    /**
     * Record whether the connected backend runs Site Agents. Only an explicit
     * boolean from the backend changes it; a backend that does not report the
     * flag (older version) or a response without it leaves the last value, so a
     * network blip or old backend never hides the module.
     *
     * @param array $body Decoded /api/license/validate response.
     */
    public static function rememberBackendFeatures(array $body): void {
        $flag = $body['backendFeatures']['siteAgents'] ?? null;
        if (is_bool($flag)) {
            update_option(self::BACKEND_SITE_AGENTS, $flag ? '1' : '0', false);
            update_option(self::BACKEND_SITE_AGENTS_AT, time(), false);
        }
    }

    /**
     * The WPOS account address, or '' if the licence has never been validated
     * against a backend that reports it.
     *
     * @return string
     */
    public static function accountEmail(): string {
        $email = sanitize_email((string) get_option(self::ACCOUNT_EMAIL, ''));

        return is_email($email) ? $email : '';
    }

    /**
     * Where reset links go, in order of trustworthiness:
     *
     *   1. The WPOS account address from licence activation. Authoritative
     *      because it is derived from the licence, which only the agency owns —
     *      no action taken on the WordPress site can influence it.
     *   2. An explicitly stored recovery address. Second, NOT first: it is
     *      captured from whoever pressed "enable handoff" in wp-admin, and on a
     *      site being handed over that can be the client's own administrator
     *      account. Trusting it over the licence would let the client become the
     *      reset recipient — the one outcome this whole flow exists to prevent.
     *      Still used when there is no licence to ask.
     *   3. The WordPress admin_email. Last resort — usually the client's address
     *      on a handed-over site. Kept only because a site with no licence and
     *      no stored address would otherwise have no way back in at all.
     *
     * @return string '' when the site has no usable address at all.
     */
    public static function handoffRecoveryEmail(): string {
        $account = self::accountEmail();
        if ($account !== '') {
            return $account;
        }

        $stored = sanitize_email((string) get_option(self::HANDOFF_RECOVERY_EMAIL, ''));
        if ($stored !== '' && is_email($stored)) {
            return $stored;
        }

        $adminEmail = sanitize_email((string) get_option('admin_email', ''));

        return is_email($adminEmail) ? $adminEmail : '';
    }

    /**
     * Redact an address for display: `agency@example.com` → `ag****@ex****.com`.
     *
     * The lock screen has to say where the link went, or the agency cannot tell
     * whether to go looking for it. It must not say the address outright — the
     * client is standing at that screen, and the recovery address is the one
     * secret that whole flow rests on.
     *
     * @param string $email
     * @return string
     */
    public static function maskEmail(string $email): string {
        if (!is_email($email)) {
            return '';
        }

        [$local, $domain] = explode('@', $email, 2);

        $keep = static function (string $part): string {
            // Two characters is enough to recognise an address you own and far
            // too little to reconstruct one you don't.
            return strlen($part) <= 2 ? $part . '****' : substr($part, 0, 2) . '****';
        };

        // Keep the TLD: "is that my gmail or my work address" is exactly the
        // question the agency needs answered.
        $dot = strrpos($domain, '.');
        $maskedDomain = $dot === false
            ? $keep($domain)
            : $keep(substr($domain, 0, $dot)) . substr($domain, $dot);

        return $keep($local) . '@' . $maskedDomain;
    }

    /**
     * Seconds until another reset link may be sent. 0 when one may go now.
     *
     * @return int
     */
    public static function handoffResetCooldown(): int {
        $reset = get_option(self::HANDOFF_RESET_OPTION, []);
        if (!is_array($reset) || empty($reset['created'])) {
            return 0;
        }

        $elapsed = time() - (int) $reset['created'];

        return $elapsed >= self::HANDOFF_RESET_THROTTLE
            ? 0
            : self::HANDOFF_RESET_THROTTLE - $elapsed;
    }

    /**
     * Mint a single-use reset token and store only its digest.
     *
     * Issuing replaces any outstanding token, so the most recent email is the
     * only one that works — a link that leaked an hour ago dies the moment a
     * new one is requested.
     *
     * @return string The plaintext token. Only ever leaves via the email.
     */
    public static function createHandoffResetToken(): string {
        $token = wp_generate_password(48, false, false);

        update_option(self::HANDOFF_RESET_OPTION, [
            // sha256, not a password hash: this is a 48-char random string, so
            // there is nothing to brute-force and constant-time compare is the
            // only property that matters.
            'hash'    => hash('sha256', $token),
            'expires' => time() + self::HANDOFF_RESET_TTL,
            'created' => time(),
        ]);

        return $token;
    }

    /**
     * Check a token from a reset link. Does NOT consume it — the caller clears
     * it once it has acted, so a failure part-way through doesn't burn the
     * agency's only way back in.
     *
     * @param string $token
     * @return bool
     */
    public static function verifyHandoffResetToken(string $token): bool {
        if ($token === '') {
            return false;
        }

        $reset = get_option(self::HANDOFF_RESET_OPTION, []);
        if (!is_array($reset) || empty($reset['hash']) || empty($reset['expires'])) {
            return false;
        }
        if (time() > (int) $reset['expires']) {
            self::clearHandoffResetToken();
            return false;
        }

        return hash_equals((string) $reset['hash'], hash('sha256', $token));
    }

    /** Burn the outstanding reset token, if any. */
    public static function clearHandoffResetToken(): void {
        delete_option(self::HANDOFF_RESET_OPTION);
    }

    /**
     * Deliver a reset link, preferring WPOS's own mail infrastructure.
     *
     * Two paths, in order:
     *
     *   1. The backend (POST /api/license/sites/handoff/reset-email). It mails
     *      the site's WPOS account owner using the same sender, template and
     *      deliverability as the dashboard's account password reset. This is
     *      the path that matters in the field: a handed-over client site
     *      usually has no working mailer, and wp_mail() failing there means
     *      the agency simply never gets the link.
     *   2. wp_mail() to the locally stored recovery address, for sites that
     *      are unlicensed, offline, or on a build older than the endpoint.
     *
     * Only the token crosses the wire — the backend rebuilds the URL from the
     * site_url it has on record, so this can't be used to mail an arbitrary
     * link over WPOS's sender reputation.
     *
     * @param string $token Plaintext reset token.
     * @return array{sent: bool, email_masked: string, via: string}
     */
    public static function deliverHandoffResetLink(string $token): array {
        $remote = self::sendHandoffResetViaBackend($token);
        if ($remote['sent']) {
            return $remote;
        }

        $link = admin_url('admin.php?page=wpos-settings&handoff_reset=' . rawurlencode($token));
        $sent = self::sendHandoffResetEmail($link);

        return [
            'sent'         => $sent,
            'email_masked' => $sent ? self::maskEmail(self::handoffRecoveryEmail()) : '',
            'via'          => 'wp_mail',
        ];
    }

    /**
     * Ask the backend to mail the reset link to the site's account owner.
     *
     * Silent on every failure — the caller falls back to wp_mail(), and an
     * unlicensed or offline site is an ordinary state here, not an error worth
     * surfacing to whoever is staring at the lock screen.
     *
     * @param string $token
     * @return array{sent: bool, email_masked: string, via: string}
     */
    private static function sendHandoffResetViaBackend(string $token): array {
        $miss = ['sent' => false, 'email_masked' => '', 'via' => 'backend'];

        $siteToken = (string) get_option('wpos_license_token', '');
        if ($siteToken === '') {
            return $miss;
        }

        /* Settings::getApiUrl(), not the WPOS_API_URL constant: the constant
           is the production default, while the wpos_api_url option is what a
           dev/staging site is actually pointed at. Reading the constant here sent
           the request to production regardless — which 404s on a backend that
           predates this endpoint, so the reset silently fell through to wp_mail
           and died on a site with no mailer. Every other backend call in the
           plugin already goes through this accessor. */
        $apiUrl = rtrim(Settings::getApiUrl(), '/');

        $response = wp_remote_post(
            $apiUrl . '/api/license/sites/handoff/reset-email',
            [
                'headers' => [
                    'Authorization' => 'Bearer ' . $siteToken,
                    'Content-Type'  => 'application/json',
                ],
                'body'    => wp_json_encode(['token' => $token]),
                // Generous: a mail send is slower than the 5s used for polling,
                // and timing out here costs the agency a working reset link.
                'timeout' => 15,
            ]
        );

        /* A 401 is recoverable, and recovering matters here more than almost
           anywhere else.

           It means the stored licence token no longer names a live site, and
           the ordinary cause is the site URL moving: a domain change,
           http→https, or a dev tunnel handed a new hostname on restart.
           Nothing re-minted the token on that path, so the WPOS mail route
           stayed dead permanently and every reset fell through to wp_mail() on
           the client's WordPress — the mailer least likely to be configured,
           on the one site where the agency cannot log in to fix it.

           So: re-register once, which re-mints the token against the current
           URL, and send again with it. A second 401 means the licence itself
           is the problem, not the token, and no amount of retrying will help —
           wp_mail is the better use of the remaining time. */
        if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 401) {
            self::logEvent('handoff_reset_token_stale_retrying');

            Api::revalidateLicense();
            $refreshed = (string) get_option('wpos_license_token', '');

            if ($refreshed !== '' && $refreshed !== $siteToken) {
                $response = wp_remote_post(
                    $apiUrl . '/api/license/sites/handoff/reset-email',
                    [
                        'headers' => [
                            'Authorization' => 'Bearer ' . $refreshed,
                            'Content-Type'  => 'application/json',
                        ],
                        'body'    => wp_json_encode(['token' => $token]),
                        'timeout' => 15,
                    ]
                );
            }
        }

        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            self::logEvent('handoff_reset_backend_failed', [
                'code' => is_wp_error($response) ? 0 : wp_remote_retrieve_response_code($response),
            ]);
            return $miss;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($body) || empty($body['sent'])) {
            return $miss;
        }

        return [
            'sent'         => true,
            // The backend masks it for us; it knows the account address, which
            // this site deliberately does not store.
            'email_masked' => isset($body['emailMasked']) ? sanitize_text_field((string) $body['emailMasked']) : '',
            'via'          => 'backend',
        ];
    }

    /**
     * Mail a reset link to the locally stored recovery address via wp_mail.
     *
     * The fallback path — see deliverHandoffResetLink() for why it is second.
     *
     * @param string $link Absolute URL carrying the token.
     * @return bool Whether wp_mail accepted it for delivery.
     */
    public static function sendHandoffResetEmail(string $link): bool {
        $email = self::handoffRecoveryEmail();
        if ($email === '') {
            return false;
        }

        $siteName = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        $agency   = (string) get_option('wpos_handoff_agency_name', '');

        $subject = sprintf(
            /* translators: %s: site name */
            __('[%s] Reset your WPOS handoff password', 'ai-agent-for-wpos'),
            $siteName
        );

        $lines = [
            $agency !== ''
                ? sprintf(
                    /* translators: 1: agency name, 2: site name */
                    __('A handoff password reset was requested for %1$s on %2$s.', 'ai-agent-for-wpos'),
                    $agency,
                    $siteName
                )
                : sprintf(
                    /* translators: %s: site name */
                    __('A handoff password reset was requested on %s.', 'ai-agent-for-wpos'),
                    $siteName
                ),
            '',
            __('Open this link to unlock WPOS and choose a new handoff password:', 'ai-agent-for-wpos'),
            $link,
            '',
            __('The link works once and expires in 1 hour.', 'ai-agent-for-wpos'),
            '',
            sprintf(
                /* translators: %s: IP address */
                __('Requested from IP %s. If that was not you, ignore this email — the handoff password has not changed.', 'ai-agent-for-wpos'),
                self::getClientIp()
            ),
        ];

        return (bool) wp_mail($email, $subject, implode("\n", $lines));
    }

    /**
     * Whether the AI chat surface must stay hidden.
     *
     * Handoff mode hides chat by default — that is the point of it. Partners can
     * opt a site back in by setting wpos_handoff_show_chat, which is pushed
     * from the dashboard via POST /remote-handoff. Defaults to false so existing
     * handoff sites keep their current (hidden) behaviour when this ships.
     *
     * Single source of truth for the whole chat stack: menu registration, the
     * React page bootstrap, asset enqueue, and the chat REST routes all defer to
     * this so the surface can never be half-enabled — a visible menu entry
     * backed by unregistered routes, or vice versa.
     *
     * @return bool
     */
    public static function isChatSuppressed(): bool {
        if (!self::isHandoffMode()) {
            return false;
        }
        return !get_option('wpos_handoff_show_chat', false);
    }

    /**
     * Verify a password against the stored handoff password hash
     *
     * @param string $password The plain-text password to verify
     * @return bool
     */
    public static function verifyHandoffPassword(string $password): bool {
        $hash = get_option('wpos_handoff_password', '');
        if (empty($hash) || empty($password)) {
            return false;
        }
        return wp_check_password($password, $hash);
    }

    /**
     * Hash and store a handoff password
     *
     * @param string $password The plain-text password to hash and store
     */
    public static function setHandoffPassword(string $password): void {
        update_option('wpos_handoff_password', wp_hash_password($password));
    }

    /**
     * Check if plugin is configured (has license and enabled)
     *
     * @return bool
     */
    public static function isConfigured(): bool {
        // Handoff hides chat — unless the partner opted this site back in via
        // show_chat. Must be isChatSuppressed(), not isHandoffMode(): every
        // caller here is a chat-access path, and ReactChatPage folds this into
        // `needsLicense`. Keyed on raw handoff mode it pins needsLicense to '1'
        // whenever handoff is on, so a client with a perfectly valid licence is
        // stranded on the "reconnect" screen — re-entering the key succeeds,
        // the reload re-evaluates, handoff is still on, and the screen returns.
        if (self::isChatSuppressed()) {
            return false;
        }

        $licenseKey = self::getLicenseKey();
        $enabled = get_option('wpos_enabled', true);

        return !empty($licenseKey) && $enabled;
    }

    /**
     * Log security event
     *
     * @param string $event
     * @param array $data
     */
    public static function logEvent(string $event, array $data = []): void {
        // Routine events (token_obtained, domain_staging_allowed, wp_api_call,
        // ...) fire on ordinary admin page loads, so WP_DEBUG alone is not
        // enough for them: they go through Support\Log::debug() (WPOS_DEBUG,
        // or WP_DEBUG_LOG + the wpos_debug_logging filter). Failures, denials
        // and blocks keep logging under WP_DEBUG as before.
        if (!self::isProblemEvent($event)) {
            if (\WPOS\Support\Log::enabled()) {
                self::writeLogLine($event, $data);
            }
            return;
        }

        if (!defined('WP_DEBUG') || !WP_DEBUG) {
            return;
        }

        self::writeLogLine($event, $data);
    }

    /** Whether an event name reports a failure, denial or block (not routine). */
    private static function isProblemEvent(string $event): bool {
        return (bool) preg_match(
            '/(fail|error|denied|blocked|invalid|mismatch|missing|refused|rejected|expired|rate_limited|unreachable|stale|abandoned|stray|not_registered|fallback)/',
            $event
        );
    }

    /**
     * Log an event even when WP_DEBUG is off.
     *
     * logEvent() is debug-only, which is right for the routine audit trail but
     * wrong for the handful of events that only ever fire when the site is
     * already broken and someone is about to go looking for why. Production
     * sites run with WP_DEBUG off, so those events would be silent in exactly
     * the environment they were written for.
     *
     * Reserve this for states that are rare, actionable, and self-limiting —
     * anything reachable pre-auth must be throttled by the caller, or it turns
     * into a log-flood vector.
     *
     * @param string $event
     * @param array $data
     */
    public static function logEventAlways(string $event, array $data = []): void {
        self::writeLogLine($event, $data);
    }

    /**
     * @param string $event
     * @param array $data
     */
    private static function writeLogLine(string $event, array $data): void {
        $logData = array_merge([
            'event' => $event,
            'user_id' => get_current_user_id(),
            'ip' => self::getClientIp(),
            'timestamp' => current_time('mysql'),
        ], $data);

        \error_log('[WPOS Security] ' . wp_json_encode($logData));
    }

    /**
     * Get client IP address
     *
     * SECURITY: This function carefully validates proxy headers to prevent IP spoofing.
     * Proxy headers (X-Forwarded-For, etc.) can be forged by attackers.
     * We only trust them if we can verify the request comes from a known proxy.
     *
     * @return string
     */
    public static function getClientIp(): string {
        // REMOTE_ADDR is always trustworthy - it's the IP that connected to the server
        $remoteAddr = isset($_SERVER['REMOTE_ADDR'])
            ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']))
            : '';

        // If REMOTE_ADDR is not set or invalid, we can't determine the IP
        if (empty($remoteAddr) || !filter_var($remoteAddr, FILTER_VALIDATE_IP)) {
            return 'unknown';
        }

        // Check if the request is from a trusted proxy
        // Only then do we trust the forwarded headers
        if (self::isFromTrustedProxy($remoteAddr)) {
            // Cloudflare - most trustworthy as it's a known service
            if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
                $ip = sanitize_text_field(wp_unslash($_SERVER['HTTP_CF_CONNECTING_IP']));
                if (filter_var($ip, FILTER_VALIDATE_IP)) {
                    return $ip;
                }
            }

            // X-Forwarded-For (take the rightmost untrusted IP, which is closest to us)
            // The format is: client, proxy1, proxy2, ...
            if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
                $forwardedIps = array_map('trim', explode(',', sanitize_text_field(wp_unslash($_SERVER['HTTP_X_FORWARDED_FOR']))));
                // Get the first (leftmost) IP which should be the original client
                $clientIp = $forwardedIps[0];
                if (filter_var($clientIp, FILTER_VALIDATE_IP)) {
                    return $clientIp;
                }
            }

            // X-Real-IP
            if (!empty($_SERVER['HTTP_X_REAL_IP'])) {
                $ip = sanitize_text_field(wp_unslash($_SERVER['HTTP_X_REAL_IP']));
                if (filter_var($ip, FILTER_VALIDATE_IP)) {
                    return $ip;
                }
            }
        }

        // Default: use REMOTE_ADDR (most secure, but may be proxy IP if behind one)
        return $remoteAddr;
    }

    /**
     * Check if an IP address belongs to a trusted proxy
     *
     * SECURITY: This function determines if we should trust forwarded headers.
     * We trust:
     * - Cloudflare IPs (well-known CDN)
     * - Private/localhost IPs (indicates we're behind nginx/load balancer)
     *
     * @param string $ip The IP to check
     * @return bool True if from a trusted proxy
     */
    private static function isFromTrustedProxy(string $ip): bool {
        // Always trust localhost and private IPs (means we're behind nginx/load balancer)
        if (self::isPrivateOrLocalIp($ip)) {
            return true;
        }

        // Cloudflare IPv4 ranges (as of 2024)
        // Source: https://www.cloudflare.com/ips-v4
        $cloudflareV4Ranges = [
            '173.245.48.0/20',
            '103.21.244.0/22',
            '103.22.200.0/22',
            '103.31.4.0/22',
            '141.101.64.0/18',
            '108.162.192.0/18',
            '190.93.240.0/20',
            '188.114.96.0/20',
            '197.234.240.0/22',
            '198.41.128.0/17',
            '162.158.0.0/15',
            '104.16.0.0/13',
            '104.24.0.0/14',
            '172.64.0.0/13',
            '131.0.72.0/22',
        ];

        // Check if IP is in Cloudflare ranges
        foreach ($cloudflareV4Ranges as $range) {
            if (self::ipInCidr($ip, $range)) {
                return true;
            }
        }

        // Allow defining custom trusted proxies via constant
        if (defined('WPOS_TRUSTED_PROXIES')) {
            $trustedProxies = array_map('trim', explode(',', WPOS_TRUSTED_PROXIES));
            foreach ($trustedProxies as $trustedIp) {
                if (strpos($trustedIp, '/') !== false) {
                    // CIDR notation
                    if (self::ipInCidr($ip, $trustedIp)) {
                        return true;
                    }
                } elseif ($ip === $trustedIp) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Check if IP is private or localhost
     *
     * @param string $ip
     * @return bool
     */
    private static function isPrivateOrLocalIp(string $ip): bool {
        // Localhost
        if ($ip === '127.0.0.1' || $ip === '::1') {
            return true;
        }

        // Private IPv4 ranges
        return filter_var($ip, FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
            && filter_var($ip, FILTER_VALIDATE_IP) !== false;
    }

    /**
     * Check if an IP is within a CIDR range
     *
     * @param string $ip
     * @param string $cidr
     * @return bool
     */
    private static function ipInCidr(string $ip, string $cidr): bool {
        list($subnet, $bits) = explode('/', $cidr);

        $ipLong = ip2long($ip);
        $subnetLong = ip2long($subnet);

        if ($ipLong === false || $subnetLong === false) {
            return false;
        }

        $mask = -1 << (32 - (int)$bits);

        return ($ipLong & $mask) === ($subnetLong & $mask);
    }
}
