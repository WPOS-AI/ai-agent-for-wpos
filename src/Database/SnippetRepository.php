<?php
/**
 * Snippet Repository
 *
 * @package WPOS
 */

namespace WPOS\Database;

defined('ABSPATH') || exit;

use WPOS\Chat\Security;
use WPOS\Security\CodeValidator;

/**
 * Repository class for snippet CRUD operations
 */
class SnippetRepository {

    /**
     * Cache for loaded snippets
     */
    private array $cache = [];

    /**
     * Valid languages
     */
    const VALID_LANGUAGES = ['php', 'javascript', 'css'];

    /**
     * Valid execution types
     */
    const VALID_EXECUTION_TYPES = ['global', 'shortcode', 'manual'];

    /**
     * How many code-edit revisions to keep per snippet.
     */
    const MAX_REVISIONS = 20;

    /**
     * Code-edit history. Lives in the file-revisions table, keyed
     * revisionKey($id). Lazy so read-only callers never construct it.
     */
    private ?FileRevisionRepository $revisions;

    /**
     * Whether the last code-changing update() saved its revision: true, false
     * (the insert failed, e.g. the revisions table is missing), or null (no
     * revision was due — code unchanged, or no old code to keep).
     */
    private ?bool $lastRevisionSaved = null;

    /**
     * @param FileRevisionRepository|null $revisions Injected in tests.
     */
    public function __construct(?FileRevisionRepository $revisions = null) {
        $this->revisions = $revisions;
    }

    /**
     * The revision-table key for a snippet's code history.
     *
     * @param int $id Snippet ID
     * @return string
     */
    public static function revisionKey(int $id): string {
        return "snippet:{$id}";
    }

    /**
     * Marks a revision whose content is encrypted. The revisions table has no
     * is_encrypted or code_hash column, and rows written before revisions were
     * encrypted are plaintext, so the marker tells them apart. No PHP snippet
     * starts this way.
     *
     * Current form: "ewb-enc:v2:" . sha256(plaintext) . ":" . Security::encrypt()
     * (the v2 GCM envelope, or v1 CBC when the operator pinned
     * WPOS_ENCRYPTION_V1). The hash plays the part code_hash plays for
     * the snippets table: v1 CBC under a wrong key can return garbage instead
     * of '', and the hash is what catches it.
     */
    const REVISION_CIPHER_PREFIX = 'ewb-enc:v2:';

    /**
     * Earlier form, written by pre-release builds of this change: the marker
     * then Security::encrypt() output, no hash. Still read.
     */
    const REVISION_CIPHER_PREFIX_V1 = 'ewb-enc:v1:';

    /**
     * The form a snippet's code is stored in as a revision: PHP encrypted,
     * the same as the snippets table stores it; other languages as is.
     *
     * @param string $code     Plaintext code
     * @param string $language Snippet language
     * @return string|null Null when PHP code could not be encrypted: the
     *                     caller keeps no revision rather than a plaintext one.
     */
    public static function encodeRevisionContent(string $code, string $language): ?string {
        if ($language !== 'php' || $code === '') {
            return $code;
        }

        $cipher = Security::encrypt($code);
        if ($cipher === '') {
            return null;
        }

        return self::REVISION_CIPHER_PREFIX . CodeValidator::generateHash($code) . ':' . $cipher;
    }

    /**
     * A revision's code as plaintext. Encrypted rows are decrypted (v2 GCM,
     * v1 CBC and legacy envelopes, via Security::decrypt()) and checked;
     * rows without a marker (plaintext revisions written before encryption)
     * are returned as they are.
     *
     * @param string $stored Revision content as stored
     * @return string Plaintext code, or '' when the ciphertext can't be read
     *                or doesn't decrypt to what was saved (e.g. the site's
     *                encryption key changed). Never garbage.
     */
    public static function decodeRevisionContent(string $stored): string {
        return self::decodeRevisionWith($stored, [Security::class, 'decrypt']);
    }

    /**
     * decodeRevisionContent() with the decrypt step supplied: the current key
     * (Security::decrypt) or a previous one (Security::withPreviousKeys()).
     *
     * @param string                  $stored  Revision content as stored
     * @param callable(string):string $decrypt Decrypts one envelope, '' on failure
     */
    private static function decodeRevisionWith(string $stored, callable $decrypt): string {
        if (strncmp($stored, self::REVISION_CIPHER_PREFIX, strlen(self::REVISION_CIPHER_PREFIX)) === 0) {
            $rest = substr($stored, strlen(self::REVISION_CIPHER_PREFIX));
            $sep  = strpos($rest, ':');
            if ($sep === false) {
                return '';
            }
            $hash  = substr($rest, 0, $sep);
            $plain = (string) $decrypt(substr($rest, $sep + 1));
            if ($plain === '' || $hash === '' || !CodeValidator::verifyHash($plain, $hash)) {
                return '';
            }
            return $plain;
        }

        if (strncmp($stored, self::REVISION_CIPHER_PREFIX_V1, strlen(self::REVISION_CIPHER_PREFIX_V1)) === 0) {
            $cipher = substr($stored, strlen(self::REVISION_CIPHER_PREFIX_V1));
            $plain  = (string) $decrypt($cipher);
            if ($plain === '') {
                return '';
            }
            // No hash in this form. A v2 envelope is authenticated; a v1 one
            // under a wrong key can be random bytes, which are almost never
            // valid UTF-8 free of NULs.
            if (strncmp($cipher, Security::V2_PREFIX, strlen(Security::V2_PREFIX)) !== 0
                && (!mb_check_encoding($plain, 'UTF-8') || strpos($plain, "\0") !== false)) {
                return '';
            }
            return $plain;
        }

        return $stored;
    }

    /**
     * See $lastRevisionSaved. Callers surface a false as a warning, so a
     * save that lost its undo point is not silent.
     *
     * @return bool|null
     */
    public function lastRevisionSaved(): ?bool {
        return $this->lastRevisionSaved;
    }

    /**
     * Get all snippets
     *
     * @return array Array of snippet arrays
     */
    public function getAll(): array {
        global $wpdb;

        $table = Schema::snippetsTable();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema constant
        $results = $wpdb->get_results(
            "SELECT * FROM {$table} ORDER BY title ASC",
            ARRAY_A
        );

        if (empty($results)) {
            return [];
        }

        return $this->hydrateResults($results);
    }

    /**
     * Get all active snippets
     *
     * @return array Array of snippet arrays
     */
    public function getAllActive(): array {
        global $wpdb;

        $table = Schema::snippetsTable();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema constant
        $results = $wpdb->get_results(
            "SELECT * FROM {$table} WHERE is_active = 1 ORDER BY title ASC",
            ARRAY_A
        );

        if (empty($results)) {
            return [];
        }

        return $this->hydrateResults($results);
    }

    /**
     * Get snippets by execution type and optionally hook name
     *
     * @param string      $type     Execution type (global, shortcode, manual)
     * @param string|null $hookName Optional hook name filter
     * @return array Array of snippet arrays
     */
    public function getByExecutionType(string $type, ?string $hookName = null): array {
        global $wpdb;

        $table = Schema::snippetsTable();

        if ($hookName !== null) {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema constant
            $results = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM {$table} WHERE is_active = 1 AND execution_type = %s AND hook_name = %s ORDER BY hook_priority ASC, title ASC",
                    $type,
                    $hookName
                ),
                ARRAY_A
            );
        } else {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema constant
            $results = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM {$table} WHERE is_active = 1 AND execution_type = %s ORDER BY hook_priority ASC, title ASC",
                    $type
                ),
                ARRAY_A
            );
        }

        if (empty($results)) {
            return [];
        }

        return $this->hydrateResults($results);
    }

    /**
     * Get snippets by language
     *
     * @param string $language Language (php, javascript, css)
     * @return array Array of snippet arrays
     */
    public function getByLanguage(string $language): array {
        global $wpdb;

        $table = Schema::snippetsTable();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema constant
        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE language = %s ORDER BY title ASC",
                $language
            ),
            ARRAY_A
        );

        if (empty($results)) {
            return [];
        }

        return $this->hydrateResults($results);
    }

    /**
     * Get a snippet by ID
     *
     * @param int $id Snippet ID
     * @return array|null
     */
    public function getById(int $id): ?array {
        // Check cache
        if (isset($this->cache['id_' . $id])) {
            return $this->cache['id_' . $id];
        }

        global $wpdb;

        $table = Schema::snippetsTable();
        $row = $wpdb->get_row(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema constant
            $wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id),
            ARRAY_A
        );

        if (empty($row)) {
            return null;
        }

        $snippet = $this->hydrateRow($row);

        // Cache by ID and name
        $this->cache['id_' . $id] = $snippet;
        $this->cache['name_' . $snippet['name']] = $snippet;

        return $snippet;
    }

    /** Whether the last create() failed on the UNIQUE name index. */
    private bool $lastCreateDuplicate = false;

    public function lastCreateWasDuplicate(): bool {
        return $this->lastCreateDuplicate;
    }

    /**
     * The form a snippet name is stored in (create() sanitizes it).
     */
    public static function storedName(string $name): string {
        return sanitize_key($name);
    }

    /**
     * Find a snippet by name
     *
     * @param string $name Snippet name
     * @return array|null
     */
    public function findByName(string $name): ?array {
        // create() stores sanitize_key($name); look up the stored form, or a
        // snippet created as "My Snippet" ("mysnippet") cannot be found by the
        // name it was created with.
        $name = self::storedName($name);

        // Check cache
        if (isset($this->cache['name_' . $name])) {
            return $this->cache['name_' . $name];
        }

        global $wpdb;

        $table = Schema::snippetsTable();
        $row = $wpdb->get_row(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema constant
            $wpdb->prepare("SELECT * FROM {$table} WHERE name = %s", $name),
            ARRAY_A
        );

        if (empty($row)) {
            return null;
        }

        $snippet = $this->hydrateRow($row);

        // Cache by ID and name
        $this->cache['id_' . $snippet['id']] = $snippet;
        $this->cache['name_' . $name] = $snippet;

        return $snippet;
    }

    /**
     * Create a new snippet
     *
     * @param array $data Snippet data
     * @return int|false Snippet ID on success, false on failure
     */
    public function create(array $data) {
        global $wpdb;

        $this->lastCreateDuplicate = false;

        // Validate required fields
        if (empty($data['name']) || empty($data['title']) || empty($data['code'])) {
            return false;
        }

        // Validate language
        $language = $data['language'] ?? 'php';
        if (!in_array($language, self::VALID_LANGUAGES, true)) {
            return false;
        }

        // Validate execution type
        $executionType = $data['execution_type'] ?? 'shortcode';
        if (!in_array($executionType, self::VALID_EXECUTION_TYPES, true)) {
            return false;
        }

        // Validate code
        $validation = CodeValidator::validate($data['code'], $language);
        if (!$validation['valid']) {
            return false;
        }

        // Encrypt PHP code
        $code        = $data['code'];
        $isEncrypted = 0;
        if ($language === 'php') {
            $code        = Security::encrypt($code);
            $isEncrypted = 1;
            if ($code === '') {
                return false; // No usable encryption key (PG-001); never store the code as empty.
            }
        }

        // Generate code hash from original (unencrypted) code
        $codeHash = CodeValidator::generateHash($data['code']);

        $table  = Schema::snippetsTable();
        $result = $wpdb->insert(
            $table,
            [
                'name'           => self::storedName($data['name']),
                'title'          => sanitize_text_field($data['title']),
                'description'    => sanitize_textarea_field($data['description'] ?? ''),
                'language'       => $language,
                'code'           => $code,
                'code_hash'      => $codeHash,
                'execution_type' => $executionType,
                'hook_name'      => sanitize_key($data['hook_name'] ?? ''),
                'hook_priority'  => (int) ($data['hook_priority'] ?? 10),
                'is_active'      => (int) ($data['is_active'] ?? 0),
                'is_encrypted'   => $isEncrypted,
                'audit_runs'     => (int) ($data['audit_runs'] ?? 0),
                'error_count'    => 0,
                'last_error'     => null,
                'last_executed'  => null,
                'created_at'     => current_time('mysql'),
                'updated_at'     => current_time('mysql'),
            ],
            ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s']
        );

        if ($result === false) {
            // Two creates of one name both pass nameExists(); the loser meets
            // the UNIQUE index. The caller answers that as a duplicate.
            $this->lastCreateDuplicate = stripos((string) $wpdb->last_error, 'duplicate entry') !== false;
            return false;
        }

        $this->clearCache();

        return $wpdb->insert_id;
    }

    /**
     * Update an existing snippet
     *
     * @param int   $id   Snippet ID
     * @param array $data Snippet data
     * @return bool
     */
    public function update(int $id, array $data): bool {
        global $wpdb;

        $table    = Schema::snippetsTable();
        $existing = $this->getById($id);

        if (!$existing) {
            return false;
        }

        $updateData = [];
        $formats    = [];

        /* PG-001: a row whose code the current key can't read hydrates with
           code ''. An editor or export round-trip that saves that '' back
           would replace the old ciphertext — recoverable if the old key
           returns — with nothing. Only real new code may replace it. */
        if (isset($data['code']) && trim((string) $data['code']) === '' && !empty($existing['decrypt_failed'])) {
            return false;
        }

        // Handle code update with validation
        if (isset($data['code'])) {
            $language = $data['language'] ?? $existing['language'];

            // Validate code
            $validation = CodeValidator::validate($data['code'], $language);
            if (!$validation['valid']) {
                return false;
            }

            // Encrypt if PHP
            if ($language === 'php') {
                $updateData['code']         = Security::encrypt($data['code']);
                $updateData['is_encrypted'] = 1;
                if ($updateData['code'] === '' && $data['code'] !== '') {
                    return false; // No usable encryption key (PG-001); never store the code as empty.
                }
            } else {
                $updateData['code']         = $data['code'];
                $updateData['is_encrypted'] = 0;
            }
            $updateData['code_hash'] = CodeValidator::generateHash($data['code']);
            $formats[]               = '%s';
            $formats[]               = '%d';
            $formats[]               = '%s';

            // Clear error count when code is updated
            $updateData['error_count'] = 0;
            $updateData['last_error']  = null;
            $formats[]                 = '%d';
            $formats[]                 = '%s';
        }

        // Handle language change (requires code to be provided too if changing from/to PHP)
        if (isset($data['language'])) {
            if (!in_array($data['language'], self::VALID_LANGUAGES, true)) {
                return false;
            }
            $updateData['language'] = $data['language'];
            $formats[]              = '%s';
        }

        // Simple field updates
        if (isset($data['title'])) {
            $updateData['title'] = sanitize_text_field($data['title']);
            $formats[]           = '%s';
        }

        if (isset($data['description'])) {
            $updateData['description'] = sanitize_textarea_field($data['description']);
            $formats[]                 = '%s';
        }

        if (isset($data['execution_type'])) {
            if (!in_array($data['execution_type'], self::VALID_EXECUTION_TYPES, true)) {
                return false;
            }
            $updateData['execution_type'] = $data['execution_type'];
            $formats[]                    = '%s';
        }

        if (isset($data['hook_name'])) {
            $updateData['hook_name'] = sanitize_key($data['hook_name']);
            $formats[]               = '%s';
        }

        if (isset($data['hook_priority'])) {
            $updateData['hook_priority'] = (int) $data['hook_priority'];
            $formats[]                   = '%d';
        }

        if (isset($data['is_active'])) {
            $updateData['is_active'] = (int) $data['is_active'];
            $formats[]               = '%d';
        }

        if (isset($data['audit_runs'])) {
            $updateData['audit_runs'] = (int) $data['audit_runs'];
            $formats[]                = '%d';
        }

        // Always update timestamp
        $updateData['updated_at'] = current_time('mysql');
        $formats[]                = '%s';

        if (count($updateData) <= 1) { // Only timestamp
            return false;
        }

        // Every code change keeps the previous code as a revision, here rather
        // than in each caller, so no write path (PUT, replace-code, restore,
        // bundle overwrite) can skip it. Taken before the write: a failed
        // write then leaves a harmless duplicate, never a lost original.
        $this->lastRevisionSaved = null;
        if (isset($data['code'])) {
            $this->snapshotCode($id, $existing, (string) $data['code']);
        }

        $result = $wpdb->update(
            $table,
            $updateData,
            ['id' => $id],
            $formats,
            ['%d']
        );

        $this->clearCache();

        return $result !== false;
    }

    /**
     * Save the outgoing code as a revision when it is actually changing.
     *
     * Skipped when the old code is empty (nothing to restore; a PHP snippet
     * whose ciphertext no longer decrypts also reads as '') or doesn't match
     * its code_hash (a v1 row decrypted to garbage): only code that was
     * really saved becomes an undo point.
     *
     * PHP code is stored encrypted (encodeRevisionContent()), like the
     * snippets table, so the history is not a plaintext copy of every edit.
     *
     * @param int    $id       Snippet ID
     * @param array  $existing The snippet as it stands (hydrated)
     * @param string $newCode  Code about to be written
     */
    private function snapshotCode(int $id, array $existing, string $newCode): void {
        $oldCode  = (string) ($existing['code'] ?? '');
        $language = (string) ($existing['language'] ?? '');
        if ($oldCode === '' || $oldCode === $newCode || !empty($existing['decrypt_failed'])) {
            return;
        }
        if (!empty($existing['code_hash']) && !CodeValidator::verifyHash($oldCode, (string) $existing['code_hash'])) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            \error_log("WPOS: snippet {$id}'s current code fails its hash; no revision was kept.");
            return;
        }

        $content = self::encodeRevisionContent($oldCode, $language);
        if ($content === null) {
            $this->lastRevisionSaved = false;
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            \error_log("WPOS: could not encrypt a revision for snippet {$id}; none was kept.");
            return;
        }

        $this->revisions ??= new FileRevisionRepository();

        $key   = self::revisionKey($id);
        $saved = $this->revisions->createRevision($key, $content, get_current_user_id() ?: null);
        $this->lastRevisionSaved = $saved !== false;

        if ($saved === false) {
            global $wpdb;
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            \error_log("WPOS: could not save a revision for snippet {$id}. " . ($wpdb->last_error ?? ''));
            return;
        }

        $this->revisions->limitRevisionsPerFile($key, self::MAX_REVISIONS);
    }

    /**
     * Delete a snippet
     *
     * @param int $id Snippet ID
     * @return bool
     */
    public function delete(int $id): bool {
        global $wpdb;

        $table  = Schema::snippetsTable();
        $result = $wpdb->delete(
            $table,
            ['id' => $id],
            ['%d']
        );

        // A deleted snippet's code must not live on in its history.
        if ($result) {
            $this->revisions ??= new FileRevisionRepository();
            $this->revisions->deleteRevisionsForFile(self::revisionKey($id));
        }

        $this->clearCache();

        return $result !== false;
    }

    /**
     * Toggle snippet active status
     *
     * @param int  $id     Snippet ID
     * @param bool $active New active status
     * @return bool
     */
    public function toggleActive(int $id, bool $active): bool {
        // If activating, clear errors first
        if ($active) {
            $this->clearErrors($id);
        }

        return $this->update($id, ['is_active' => $active ? 1 : 0]);
    }

    /**
     * Duplicate a snippet
     *
     * @param int $id Snippet ID to duplicate
     * @return int|false New snippet ID on success, false on failure
     */
    public function duplicate(int $id) {
        $snippet = $this->getById($id);

        if ($snippet === null) {
            return false;
        }

        // Generate unique name
        $baseName = $snippet['name'] . '_copy';
        $newName  = $baseName;
        $counter  = 1;

        while ($this->findByName($newName) !== null) {
            $newName = $baseName . '_' . $counter;
            $counter++;
        }

        return $this->create([
            'name'           => $newName,
            'title'          => $snippet['title'] . ' (Copy)',
            'description'    => $snippet['description'],
            'language'       => $snippet['language'],
            'code'           => $snippet['code'], // Already decrypted by hydration
            'execution_type' => $snippet['execution_type'],
            'hook_name'      => $snippet['hook_name'],
            'hook_priority'  => $snippet['hook_priority'],
            'is_active'      => 0, // Set inactive by default
        ]);
    }

    /**
     * Record an execution error
     *
     * @param int    $id    Snippet ID
     * @param string $error Error message
     */
    public function recordError(int $id, string $error): void {
        global $wpdb;

        $table = Schema::snippetsTable();

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema constant
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$table} SET error_count = error_count + 1, last_error = %s, updated_at = %s WHERE id = %d",
                $error,
                current_time('mysql'),
                $id
            )
        );

        // Auto-disable after 3 errors
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema constant
        $errorCount = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT error_count FROM {$table} WHERE id = %d",
                $id
            )
        );

        if ((int) $errorCount >= 3) {
            $this->update($id, ['is_active' => 0]);
        }

        $this->clearCache();
    }

    /**
     * Set or clear last_error WITHOUT a strike (PG-001).
     *
     * For a snippet whose code can't be decrypted because the site's
     * encryption key changed. Deliberately not recordError(): the snippet is
     * fine, and counting this toward the three-strike rule switched every PHP
     * snippet off for good within three page loads. is_active and error_count
     * are left alone, so the snippet is visibly "active but cannot run" and
     * runs again by itself once the old key is back. The caller writes once,
     * not on every request. updated_at is left alone too: nobody edited the
     * snippet, so its modified time must not move.
     *
     * @param int         $id    Snippet ID
     * @param string|null $error The last_error text, or null to clear it
     */
    public function setLastError(int $id, ?string $error): void {
        global $wpdb;

        $wpdb->update(
            Schema::snippetsTable(),
            ['last_error' => $error],
            ['id' => $id],
            ['%s'],
            ['%d']
        );

        $this->clearCache();
    }

    /** last_error prefix SnippetExecutor::KEY_CHANGED_ERROR starts with. */
    const KEY_CHANGED_ERROR_PREFIX = 'encryption_key_changed:';

    /** Does this last_error say the row's code is under an old key? */
    public static function isKeyChangedError($lastError): bool {
        return is_string($lastError) && strncmp($lastError, self::KEY_CHANGED_ERROR_PREFIX, strlen(self::KEY_CHANGED_ERROR_PREFIX)) === 0;
    }

    /**
     * PG-100: the encryption_key_changed text for a snippet that is switched
     * off. SnippetExecutor::KEY_CHANGED_ERROR says "still active", which is
     * wrong for these.
     */
    const KEY_CHANGED_ERROR_INACTIVE = 'encryption_key_changed: the site\'s encryption key changed (WordPress AUTH_KEY or the '
        . 'WPOS fallback key), so this snippet\'s code can\'t be read. It is switched off, so nothing runs from it, '
        . 'but it can\'t be switched back on until its code is readable. Restore the previous key, re-save the same code '
        . '(its SHA-256 must match code_hash), or delete it.';

    /**
     * The encryption_key_changed text that matches the snippet's state.
     *
     * @param bool $active Whether the snippet is switched on
     */
    public static function keyChangedErrorFor(bool $active): string {
        return $active ? \WPOS\Snippet\SnippetHooks::KEY_CHANGED_ERROR : self::KEY_CHANGED_ERROR_INACTIVE;
    }

    /**
     * Mark every encrypted PHP row the current key can't read (empty, or
     * garbage that fails its code_hash) as encryption_key_changed, without
     * a strike. Run when an administrator accepts the new key: from then on
     * the fingerprint matches, so hydration can only tell these rows from a
     * real integrity failure by the marker. Rows with no code_hash predate
     * the column and can only be judged on ''.
     *
     * @param string $error The last_error to write for an active row (SnippetExecutor::KEY_CHANGED_ERROR);
     *                      a switched-off row gets KEY_CHANGED_ERROR_INACTIVE (PG-100).
     * @return int[] IDs marked.
     */
    public function markUnreadableAsKeyChanged(string $error): array {
        global $wpdb;

        $table = Schema::snippetsTable();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema constant
        $rows = $wpdb->get_results(
            "SELECT id, code, code_hash, last_error, is_active FROM {$table} WHERE is_encrypted = 1 AND language = 'php'",
            ARRAY_A
        );

        $marked = [];
        foreach ((array) $rows as $row) {
            if ((string) ($row['code'] ?? '') === '' || self::isKeyChangedError($row['last_error'] ?? null)) {
                continue;
            }
            if (\WPOS\Chat\Migration\Snippets::readable((string) $row['code'], (string) ($row['code_hash'] ?? ''))) {
                continue;
            }
            $text = (int) ($row['is_active'] ?? 1) === 1 ? $error : self::KEY_CHANGED_ERROR_INACTIVE;
            $wpdb->update($table, ['last_error' => $text], ['id' => (int) $row['id']], ['%s'], ['%d']);
            $marked[] = (int) $row['id'];
        }
        if ($marked !== []) {
            $this->clearCache();
        }
        return $marked;
    }

    /**
     * PG-100. Re-encrypt under the current key every encrypted PHP row (active
     * or switched off) and every encrypted snippet revision that the current
     * key can't read but a previous key can (Security::withPreviousKeys()).
     *
     * A row is only rewritten with its own code: the plaintext must match the
     * row's code_hash (a revision's embedded hash). Rows without a hash are
     * taken only from an authenticated v2 envelope. Each write is conditional
     * on the stored ciphertext still being the one that was read, so a save in
     * between is never overwritten. is_active, error_count and updated_at are
     * left alone; a stale encryption_key_changed last_error is cleared.
     *
     * @param float|null $deadline microtime(true) after which it stops (complete
     *                            false); rows already moved read fine and are
     *                            skipped by the next call.
     * @return array{reencrypted: int[], unreadable: int[], revisions: int[], complete: bool}
     */
    public function reencryptUnderCurrentKey(?float $deadline = null): array {
        global $wpdb;

        $out   = ['reencrypted' => [], 'unreadable' => [], 'revisions' => [], 'complete' => true];
        $table = Schema::snippetsTable();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema constant
        $rows = $wpdb->get_results(
            "SELECT id, code, code_hash, last_error FROM {$table} WHERE is_encrypted = 1 AND language = 'php'",
            ARRAY_A
        );

        foreach ((array) $rows as $row) {
            if ($deadline !== null && microtime(true) >= $deadline) {
                $out['complete'] = false;
                break;
            }
            $cipher = (string) ($row['code'] ?? '');
            $hash   = (string) ($row['code_hash'] ?? '');
            if ($cipher === '' || \WPOS\Chat\Migration\Snippets::readable($cipher, $hash)) {
                continue;
            }
            $plain = Security::withPreviousKeys(static function (callable $decrypt) use ($cipher, $hash): string {
                $p = $decrypt($cipher);
                if ($p === '') {
                    return '';
                }
                if ($hash !== '') {
                    return CodeValidator::verifyHash($p, $hash) ? $p : '';
                }
                return strncmp($cipher, Security::V2_PREFIX, strlen(Security::V2_PREFIX)) === 0 ? $p : '';
            });
            $fresh = $plain !== '' ? Security::encrypt($plain) : '';
            if ($fresh === '') {
                $out['unreadable'][] = (int) $row['id'];
                continue;
            }
            $data = ['code' => $fresh];
            if (self::isKeyChangedError($row['last_error'] ?? null)) {
                $data['last_error'] = null;
            }
            if ($wpdb->update($table, $data, ['id' => (int) $row['id'], 'code' => $cipher], null, ['%d', '%s'])) {
                $out['reencrypted'][] = (int) $row['id'];
            }
        }

        if ($out['complete']) {
            $out['revisions'] = $this->reencryptRevisions($deadline, $out['complete']);
        }

        if ($out['reencrypted'] !== []) {
            $this->clearCache();
        }
        return $out;
    }

    /**
     * The revision half of reencryptUnderCurrentKey().
     *
     * @param float|null $deadline See reencryptUnderCurrentKey()
     * @param bool       $complete Set to false when the deadline cut it short
     * @return int[] Revision IDs rewritten.
     */
    private function reencryptRevisions(?float $deadline, bool &$complete): array {
        global $wpdb;

        $table = Schema::fileRevisionsTable();
        $suppress = method_exists($wpdb, 'suppress_errors') ? $wpdb->suppress_errors(true) : null;
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema constant
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, content FROM {$table} WHERE file_path LIKE %s AND content LIKE %s",
                $wpdb->esc_like('snippet:') . '%',
                $wpdb->esc_like('ewb-enc:') . '%'
            ),
            ARRAY_A
        );
        if ($suppress !== null) {
            $wpdb->suppress_errors($suppress);
        }

        $done = [];
        foreach ((array) $rows as $row) {
            if ($deadline !== null && microtime(true) >= $deadline) {
                $complete = false;
                break;
            }
            $stored = (string) ($row['content'] ?? '');
            if ($stored === '' || self::decodeRevisionContent($stored) !== '') {
                continue;
            }
            $plain = Security::withPreviousKeys(static fn (callable $decrypt): string => self::decodeRevisionWith($stored, $decrypt));
            $fresh = $plain !== '' ? self::encodeRevisionContent($plain, 'php') : null;
            if ($fresh === null || $fresh === '') {
                continue;
            }
            if ($wpdb->update(
                $table,
                ['content' => $fresh, 'content_hash' => hash('sha256', $fresh)],
                ['id' => (int) $row['id'], 'content' => $stored],
                ['%s', '%s'],
                ['%d', '%s']
            )) {
                $done[] = (int) $row['id'];
            }
        }
        return $done;
    }

    /**
     * PG-100. Put back the code of a snippet the current key can't read, when
     * the caller proves it is the same code: its sha256 matches the row's
     * code_hash. Stored under the current key; is_active, error_count and
     * updated_at are left as they were (nothing was edited), no revision is
     * written, and a stale encryption_key_changed last_error is cleared.
     *
     * @param int    $id   Snippet ID
     * @param string $code The code as it was saved
     * @return string 'restored', 'not_found', 'not_unreadable' (the code
     *                reads fine: use update()), 'no_hash' (nothing to prove it
     *                against), 'hash_mismatch', or 'failed' (no usable key, or
     *                the write failed), 'invalid' (fails today's code
     *                validation)
     */
    public function restoreUnreadableCode(int $id, string $code): string {
        global $wpdb;

        $existing = $this->getById($id);
        if (!$existing) {
            return 'not_found';
        }
        if (empty($existing['decrypt_failed'])) {
            return 'not_unreadable';
        }
        $hash = (string) ($existing['code_hash'] ?? '');
        if ($hash === '') {
            return 'no_hash';
        }
        if ($code === '' || !CodeValidator::verifyHash($code, $hash)) {
            return 'hash_mismatch';
        }
        // Same bytes, but today's rules still apply (as for a revision restore).
        $validation = CodeValidator::validate($code, (string) $existing['language']);
        if (empty($validation['valid'])) {
            return 'invalid';
        }

        $cipher = Security::encrypt($code);
        if ($cipher === '') {
            return 'failed';
        }
        $data = ['code' => $cipher, 'is_encrypted' => 1];
        if (self::isKeyChangedError($existing['last_error'] ?? null)) {
            $data['last_error'] = null;
        }
        $ok = $wpdb->update(Schema::snippetsTable(), $data, ['id' => $id], null, ['%d']);
        $this->clearCache();
        if ($ok === false) {
            return 'failed';
        }
        Security::logEventAlways('snippet_code_restored', ['id' => $id]);
        return 'restored';
    }

    /**
     * PG-100. Snippets whose code the current key can't read and that are
     * switched off: what the bulk "delete unreadable" action removes.
     *
     * @return array<int, array{id: int, name: string, title: string, language: string}>
     */
    public function unreadableInactive(): array {
        $out = [];
        foreach ($this->getAll() as $snippet) {
            if (!empty($snippet['decrypt_failed']) && empty($snippet['is_active'])) {
                $out[] = [
                    'id'       => (int) $snippet['id'],
                    'name'     => (string) $snippet['name'],
                    'title'    => (string) $snippet['title'],
                    'language' => (string) $snippet['language'],
                ];
            }
        }
        return $out;
    }

    /**
     * Delete the unreadable, switched-off snippets (and their revisions), or
     * (dry run, the default) only list them. Each one is re-checked just
     * before it is deleted, so one that was re-saved or switched on in the
     * meantime is kept.
     *
     * @return array{dry_run: bool, snippets: array<int, array<string, mixed>>, deleted: int[]}
     */
    public function deleteUnreadableInactive(bool $dryRun = true): array {
        $candidates = $this->unreadableInactive();
        $deleted    = [];
        if (!$dryRun) {
            foreach ($candidates as $snippet) {
                $this->clearCache();
                $now = $this->getById($snippet['id']);
                if (!$now || empty($now['decrypt_failed']) || !empty($now['is_active'])) {
                    continue;
                }
                if ($this->delete($snippet['id'])) {
                    $deleted[] = $snippet['id'];
                }
            }
            if ($deleted !== []) {
                Security::logEventAlways('unreadable_snippets_deleted', ['ids' => $deleted]);
            }
        }
        return ['dry_run' => $dryRun, 'snippets' => $candidates, 'deleted' => $deleted];
    }

    /**
     * Clear error count for a snippet
     *
     * @param int $id Snippet ID
     */
    public function clearErrors(int $id): void {
        global $wpdb;

        $table = Schema::snippetsTable();

        $wpdb->update(
            $table,
            [
                'error_count' => 0,
                'last_error'  => null,
                'updated_at'  => current_time('mysql'),
            ],
            ['id' => $id],
            ['%d', '%s', '%s'],
            ['%d']
        );

        $this->clearCache();
    }

    /**
     * How stale `last_executed` may get before a run writes it again.
     *
     * A global or shortcode snippet runs on every uncached page view. Writing
     * the timestamp each time made a site with 53 active snippets do 53
     * UPDATEs per view. The column only answers "is this snippet still being
     * used?", so an hour of resolution is plenty.
     */
    const LAST_EXECUTED_RESOLUTION = 3600;

    /**
     * Snippets whose timestamp this request already wrote or skipped, keyed by
     * "<table>:<id>" so that after switch_to_blog() the same ID on another
     * blog's table is still decided on its own.
     *
     * @var array<string, true>
     */
    private static array $lastExecutedSeen = [];

    /**
     * Update last executed timestamp, at most once per LAST_EXECUTED_RESOLUTION.
     *
     * @param int         $id       Snippet ID
     * @param string|null $previous The row's current `last_executed`, as loaded
     *                              with the snippet. Null when unknown, which
     *                              always writes (first run, or a caller that
     *                              has no row to hand).
     */
    public function updateLastExecuted(int $id, ?string $previous = null): void {
        global $wpdb;

        $table = Schema::snippetsTable();

        // A snippet on a repeating hook (`the_content`, `the_post`) runs many
        // times per request; one decision per request is enough.
        $seenKey = $table . ':' . $id;
        if (isset(self::$lastExecutedSeen[$seenKey])) {
            return;
        }
        self::$lastExecutedSeen[$seenKey] = true;

        $now = current_time('mysql');
        if (!self::lastExecutedIsStale($previous, $now)) {
            return;
        }

        $wpdb->update(
            $table,
            ['last_executed' => $now],
            ['id' => $id],
            ['%s'],
            ['%d']
        );

        // Don't clear cache for execution updates (performance)
    }

    /**
     * Whether a stored `last_executed` is old enough to be written again.
     *
     * Both values are site-local MySQL datetimes from current_time('mysql'),
     * so comparing them parsed in the same PHP timezone is consistent. A value
     * that is empty, unparseable or in the future (clock or timezone change)
     * counts as stale, so the column self-corrects.
     *
     * @param string|null $previous Stored `last_executed`
     * @param string      $now      current_time('mysql')
     */
    public static function lastExecutedIsStale(?string $previous, string $now): bool {
        if ($previous === null || $previous === '' || $previous === '0000-00-00 00:00:00') {
            return true;
        }

        $then  = strtotime($previous);
        $nowTs = strtotime($now);
        if ($then === false || $nowTs === false) {
            return true;
        }

        $age = $nowTs - $then;
        return $age < 0 || $age >= self::LAST_EXECUTED_RESOLUTION;
    }

    /**
     * Forget which snippets this request already stamped. For tests and
     * long-running processes (WP-CLI loops) that span many logical requests.
     */
    public static function resetLastExecutedSeen(): void {
        self::$lastExecutedSeen = [];
    }

    /**
     * Check if a snippet name exists
     *
     * @param string   $name      Snippet name
     * @param int|null $excludeId Exclude this ID from check
     * @return bool
     */
    public function nameExists(string $name, ?int $excludeId = null): bool {
        global $wpdb;

        $name = self::storedName($name);

        $table = Schema::snippetsTable();

        if ($excludeId !== null) {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema constant
            $count = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$table} WHERE name = %s AND id != %d",
                    $name,
                    $excludeId
                )
            );
        } else {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema constant
            $count = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$table} WHERE name = %s",
                    $name
                )
            );
        }

        return (int) $count > 0;
    }

    /**
     * Get snippet count
     *
     * @param bool $activeOnly Count only active snippets
     * @return int
     */
    public function count(bool $activeOnly = false): int {
        global $wpdb;

        $table = Schema::snippetsTable();

        if ($activeOnly) {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema constant
            $sql = "SELECT COUNT(*) FROM {$table} WHERE is_active = 1";
        } else {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema constant
            $sql = "SELECT COUNT(*) FROM {$table}";
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Static SQL: plugin table name from Schema plus constant clauses; no user input.
        return (int) $wpdb->get_var($sql);
    }

    /**
     * Clear the cache
     */
    public function clearCache(): void {
        $this->cache = [];
    }

    /**
     * Hydrate multiple database results
     *
     * @param array $results Database results
     * @return array Hydrated snippets
     */
    private function hydrateResults(array $results): array {
        $snippets = [];
        foreach ($results as $row) {
            $snippets[] = $this->hydrateRow($row);
        }
        return $snippets;
    }

    /**
     * Hydrate a single database row
     *
     * @param array $row Database row
     * @return array Hydrated snippet
     */
    private function hydrateRow(array $row): array {
        // Decrypt PHP code
        $code = $row['code'];
        $decryptFailed = false;
        if ((int) $row['is_encrypted'] === 1 && $row['language'] === 'php') {
            $code = Security::decrypt($code);
            // PG-001: stored ciphertext the current key can't read is not
            // "empty code" — the site's encryption key changed. Flag it so the
            // executor can tell the two apart.
            //
            // A wrong key can also "succeed" with garbage (v1 is AES-CBC with
            // no MAC; the padding happens to check out about 1 time in 256),
            // which only the hash catches. A hash mismatch is a key change,
            // never run and never struck, when:
            //  - the key is not the one the site stamped, or
            //  - the row was already unreadable when an administrator
            //    accepted the new key (acceptCurrentEncryptionKey() marks
            //    those rows, and the executor marks any it met before): the
            //    fingerprint matches again, but this ciphertext is still the
            //    old key's.
            // Otherwise the code decrypted under the stamped key and is not
            // what was saved: a real integrity failure, left to the
            // executor's integrity check, which strikes and logs it.
            $decryptFailed = false;
            if ((string) $row['code'] !== '') {
                if ($code === '') {
                    $decryptFailed = true;
                } elseif (!empty($row['code_hash'])
                    && !CodeValidator::verifyHash($code, (string) $row['code_hash'])
                    && (!Security::keyMatchesFingerprint() || self::isKeyChangedError($row['last_error'] ?? null))) {
                    $decryptFailed = true;
                }
            }
            if ($decryptFailed) {
                $code = '';
            }
        }

        /* PG-100: say what an unreadable snippet's state really is. The stored
           encryption_key_changed text may have been written while the row was
           active ("still active") or for an active row; show the one for its
           state now. */
        $lastError = $row['last_error'];
        if (self::isKeyChangedError($lastError)) {
            $lastError = self::keyChangedErrorFor((bool) $row['is_active']);
        }
        $decryptMessage = $decryptFailed ? self::keyChangedErrorFor((bool) $row['is_active']) : null;

        return [
            'id'             => (int) $row['id'],
            'name'           => $row['name'],
            'title'          => $row['title'],
            'description'    => $row['description'],
            'language'       => $row['language'],
            'code'           => $code,
            'code_hash'      => $row['code_hash'],
            'execution_type' => $row['execution_type'],
            'hook_name'      => $row['hook_name'],
            'hook_priority'  => (int) $row['hook_priority'],
            'is_active'      => (bool) $row['is_active'],
            'is_encrypted'   => (bool) $row['is_encrypted'],
            'decrypt_failed' => $decryptFailed,
            // State-correct explanation when decrypt_failed, else null (PG-100).
            'decrypt_message' => $decryptMessage,
            // Opt-in per-snippet success logging. Absent on rows written before
            // the 1.8.0 migration, so never assume the key exists.
            'audit_runs'     => (bool) ($row['audit_runs'] ?? false),
            'error_count'    => (int) $row['error_count'],
            'last_error'     => $lastError,
            'last_executed'  => $row['last_executed'],
            'created_at'     => $row['created_at'],
            'updated_at'     => $row['updated_at'],
        ];
    }
}
