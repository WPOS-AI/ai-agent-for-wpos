<?php
/**
 * Widget Repository
 *
 * @package WPOS
 */

namespace WPOS\Database;

defined('ABSPATH') || exit;

use WPOS\Widget\WidgetDefinition;
use WPOS\Widget\WidgetUsage;
use WPOS\Cache\CacheManager;
use WPOS\Widget\WidgetChecksum;

/**
 * Repository class for widget CRUD operations
 */
class WidgetRepository {

    /**
     * In-memory cache for loaded widgets (request-scoped)
     */
    private array $cache = [];

    /**
     * Persistent cache manager (Layer 1: Widget Definitions)
     *
     * @var CacheManager|null
     */
    private ?CacheManager $cacheManager = null;

    /**
     * Revision repository
     *
     * @var RevisionRepository|null
     */
    private ?RevisionRepository $revisionRepository = null;

    /**
     * Cache TTL for widget definitions (1 hour)
     */
    private const CACHE_TTL = 3600;

    /**
     * Why the last update() refused (empty when it did not). Its bool return
     * cannot say; callers that can show a reason (the admin editor) ask.
     */
    private string $lastUpdateError = '';

    /**
     * Whether the last update() was refused because its expected_checksum no
     * longer matched the stored widget (a stale write), as opposed to failing.
     */
    private bool $lastUpdateConflict = false;

    /** True while transaction() runs its callback (rows may then be locked). */
    private bool $inTransaction = false;

    /**
     * How many transaction() calls are open, across every repository instance
     * (the dependents hook builds its own). While any is open nothing may enter
     * the persistent cache: the rows read are not committed yet and a rollback
     * would leave them cached for CACHE_TTL.
     */
    private static int $transactionDepth = 0;

    /** @var callable[] Work queued by afterCommit() until the outermost COMMIT. */
    private static array $afterCommit = [];

    /** @var array<string,true> Persistent keys written or dropped inside the open transaction. */
    private static array $touchedKeys = [];

    /** Whether a write ran inside the open transaction (a read-only one settles nothing). */
    private static bool $wroteInTransaction = false;

    /**
     * Whether the last getAllActive() SELECT failed. Its return value cannot
     * say: wpdb returns [] for a failed query just as for an empty table.
     * The atomic registry asks, because a list that is empty or incomplete
     * for that reason must never be taken as "these widgets were deleted"
     * (see AtomicRegistry::purgeRemoved()).
     */
    private bool $lastActiveReadFailed = false;

    /**
     * Request-scoped memo of the widgets table: every row, title order.
     *
     * getAll() and getAllActive() used to run their own SELECT every call, and
     * one front-end request calls them from the Elementor, Gutenberg, pattern
     * and Divi registrations. Rows are memoised (not WidgetDefinition objects)
     * so each caller still gets its own objects to do with as it likes.
     *
     * Only a successful, non-empty read is kept: a failed read must be seen
     * again by the next caller (lastActiveReadFailed()), and an empty table is
     * cheap to ask twice. Dropped by clearCache() and forgetInMemory(), which
     * every write reaches, directly or through wpos_widget_updated.
     *
     * lastActiveReadFailed() describes the latest read of the table through
     * EITHER accessor (it used to describe getAllActive() alone): a failure
     * of getAll() is the same failure, and a memo hit is a read that worked.
     * The registry that asks calls getAllActive() and reads the flag straight
     * after, so what it sees is unchanged.
     *
     * A write through ANOTHER instance (the REST routes and the MCP tools
     * each use their own) cannot reach this one's property, and the
     * wpos_widget_updated listener that would is only registered when
     * Elementor is active. So every clearCache() also bumps $rowsGeneration,
     * which is shared by all instances, and a memo read under an older
     * generation is not used.
     *
     * @var array<int,array<string,mixed>>|null
     */
    private ?array $rowsMemo = null;

    /**
     * The generation $rowsMemo was read under.
     */
    private int $rowsMemoGeneration = -1;

    /**
     * Bumped by every write to the widgets table made through a repository.
     */
    private static int $rowsGeneration = 0;

    /**
     * Read the widgets table once per request (see $rowsMemo).
     *
     * @return array<int,array<string,mixed>>
     */
    private function readRows(): array {
        if ($this->rowsMemo !== null && $this->rowsMemoGeneration === self::$rowsGeneration) {
            $this->lastActiveReadFailed = false;
            return $this->rowsMemo;
        }

        global $wpdb;

        $table = Schema::widgetsTable();
        $results = $wpdb->get_results(
            "SELECT * FROM {$table} ORDER BY title ASC",
            ARRAY_A
        );

        $this->lastActiveReadFailed = !is_array($results) || !empty($wpdb->last_error);

        if (empty($results)) {
            return [];
        }

        if (!$this->lastActiveReadFailed) {
            $this->rowsMemo = $results;
            $this->rowsMemoGeneration = self::$rowsGeneration;
        }

        return $results;
    }

    /**
     * Get all active widgets
     *
     * @return array Array of WidgetDefinition objects
     */
    public function getAllActive(): array {
        $widgets = [];
        foreach ($this->readRows() as $row) {
            // Same rows as WHERE is_active = 1.
            if ((int) ($row['is_active'] ?? 0) !== 1) {
                continue;
            }
            $widgets[] = WidgetDefinition::fromDatabaseRow($row);
        }

        return $widgets;
    }

    /**
     * Whether the most recent getAllActive() could not read the table, in
     * which case the list it returned is not the truth about which widgets
     * exist.
     */
    public function lastActiveReadFailed(): bool {
        return $this->lastActiveReadFailed;
    }

    /**
     * Get all widgets (including inactive)
     *
     * @return array Array of WidgetDefinition objects
     */
    public function getAll(): array {
        $widgets = [];
        foreach ($this->readRows() as $row) {
            $widgets[] = WidgetDefinition::fromDatabaseRow($row);
        }

        return $widgets;
    }

    /**
     * Find a widget by ID
     *
     * @param int $id Widget ID
     * @return WidgetDefinition|null
     */
    public function find(int $id): ?WidgetDefinition {
        return $this->getById($id);
    }

    /** Option holding the widget write generation (see cacheFill()). */
    public const WRITE_GENERATION_OPTION = 'wpos_widget_gen';

    /**
     * Put a definition read from the database into the persistent cache, unless
     * a write happened since $generation was read.
     *
     * The classic race: a reader loads the row, a writer saves and deletes the
     * cache key, the reader then sets its (now old) copy, which is served for
     * the cache's whole hour. Every write bumps the generation AFTER its
     * database write and BEFORE it deletes the keys, and the reader notes the
     * generation BEFORE it reads the row; if it moved by the time the copy is
     * stored, the copy is withdrawn again.
     */
    private function cacheFill(string $key, WidgetDefinition $widget, string $generation): void {
        // Never cache from inside a transaction: the row may be rolled back.
        if (self::$transactionDepth > 0) {
            return;
        }
        $cache = $this->getCacheManager();
        $cache->set($key, $widget, self::CACHE_TTL);
        if (self::writeGeneration() !== $generation) {
            $cache->delete($key);
        }
    }

    /**
     * The current write generation, read from the database row itself.
     *
     * Not get_option(): that answers from the per-request options cache
     * (alloptions, loaded once), so a request would never see another
     * request's bump, which is the one thing this guard exists to see.
     */
    public static function writeGeneration(): string {
        global $wpdb;

        $value = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            self::WRITE_GENERATION_OPTION
        ));

        return $value === null ? '0' : (string) $value;
    }

    private static function bumpWriteGeneration(): void {
        // autoload off: the value is read straight from the table, and keeping
        // it out of alloptions stops every request carrying a stale copy.
        update_option(self::WRITE_GENERATION_OPTION, bin2hex(random_bytes(4)), false);
    }

    /** Whether a transaction() is open (on any repository instance). */
    public static function inTransaction(): bool {
        return self::$transactionDepth > 0;
    }

    /**
     * Run $work now, or, inside a transaction, once the outermost one has
     * COMMITted (dropped if it rolls back). For purges that must not show an
     * uncommitted state to the cache layers or to visitors.
     */
    public static function afterCommit(callable $work): void {
        if (self::$transactionDepth > 0) {
            self::$afterCommit[] = $work;
            return;
        }
        $work();
    }

    /**
     * Get a widget by ID (primary method)
     *
     * Layer 1 Cache: Widget definitions cached for 1 hour
     *
     * @param int $id Widget ID
     * @return WidgetDefinition|null
     */
    public function getById(int $id): ?WidgetDefinition {
        // Check in-memory cache first (fastest)
        if (isset($this->cache['id_' . $id])) {
            return $this->cache['id_' . $id];
        }

        // Check persistent cache (Layer 1)
        $cacheKey = 'ewb_widget_def_' . $id;
        $cached = $this->getCacheManager()->get($cacheKey);
        // Not a WidgetDefinition: an entry from a build whose class names differ (an
        // __PHP_Incomplete_Class after the WPOS rename). Treat it as a miss.
        if ($cached instanceof WidgetDefinition) {
            // Store in memory cache for this request
            $this->cache['id_' . $id] = $cached;
            $this->cache['name_' . $cached->getName()] = $cached;
            return $cached;
        }

        // Load from database
        global $wpdb;

        $generation = self::writeGeneration();
        $start = microtime(true);

        $table = Schema::widgetsTable();
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id),
            ARRAY_A
        );

        // Log slow queries
        $time = microtime(true) - $start;
        if ($time > 0.1) { // > 100ms
            \WPOS\Support\Log::debug(sprintf('WPOS slow query (%.3fs): getById(%d)', $time, $id));
        }

        if (empty($row)) {
            return null;
        }

        $widget = WidgetDefinition::fromDatabaseRow($row);

        // Cache in persistent storage (Layer 1)
        $this->cacheFill($cacheKey, $widget, $generation);

        // Cache in memory
        $this->cache['id_' . $id] = $widget;
        $this->cache['name_' . $widget->getName()] = $widget;

        return $widget;
    }

    /**
     * Read a widget straight from the database, ignoring every cache layer,
     * and refresh the caches with what was read.
     *
     * For the read half of a read-modify-write and for REST reads a client
     * will compare against (file sync): a cached definition can be older than
     * the row (a reader that loaded the row just before a write and cached it
     * just after the writer deleted the key keeps it for the cache's whole
     * hour), and a write built on that copy puts the old version back live.
     *
     * @param int  $id        Widget ID
     * @param bool $forUpdate Lock the row (only meaningful inside transaction())
     */
    public function getFresh(int $id, bool $forUpdate = false): ?WidgetDefinition {
        global $wpdb;

        $generation = self::writeGeneration();
        $table = Schema::widgetsTable();
        $row = $wpdb->get_row(
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query string is a fixed template (plugin table name + constant clauses with placeholders); all values go through prepare().
            $wpdb->prepare("SELECT * FROM {$table} WHERE id = %d" . ($forUpdate ? ' FOR UPDATE' : ''), $id),
            ARRAY_A
        );

        if (empty($row)) {
            unset($this->cache['id_' . $id]);
            $this->forgetWidget($id, null);
            return null;
        }

        $widget = WidgetDefinition::fromDatabaseRow($row);

        $this->cacheFill('ewb_widget_def_' . $id, $widget, $generation);
        $this->cache['id_' . $id] = $widget;
        $this->cache['name_' . $widget->getName()] = $widget;

        return $widget;
    }

    /**
     * Find a widget by name
     *
     * Layer 1 Cache: Widget definitions cached for 1 hour
     *
     * @param string $name Widget name
     * @return WidgetDefinition|null
     */
    public function findByName(string $name): ?WidgetDefinition {
        // Check in-memory cache first
        if (isset($this->cache['name_' . $name])) {
            return $this->cache['name_' . $name];
        }

        // Check persistent cache (Layer 1)
        $cacheKey = 'ewb_widget_name_' . $name;
        $cached = $this->getCacheManager()->get($cacheKey);
        // Not a WidgetDefinition: an entry from a build whose class names differ (an
        // __PHP_Incomplete_Class after the WPOS rename). Treat it as a miss.
        if ($cached instanceof WidgetDefinition) {
            // Store in memory cache
            $this->cache['id_' . $cached->getId()] = $cached;
            $this->cache['name_' . $name] = $cached;
            return $cached;
        }

        // Load from database
        global $wpdb;

        $generation = self::writeGeneration();
        $table = Schema::widgetsTable();
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE name = %s", $name),
            ARRAY_A
        );

        if (empty($row)) {
            return null;
        }

        $widget = WidgetDefinition::fromDatabaseRow($row);

        // Cache in persistent storage (Layer 1)
        $this->cacheFill($cacheKey, $widget, $generation);
        // Also cache by ID for consistency
        $this->cacheFill('ewb_widget_def_' . $widget->getId(), $widget, $generation);

        // Cache in memory
        $this->cache['id_' . $widget->getId()] = $widget;
        $this->cache['name_' . $name] = $widget;

        return $widget;
    }

    /**
     * Create a new widget
     *
     * @param array $data Widget data
     * @return int|false Widget ID on success, false on failure
     */
    public function create(array $data) {
        global $wpdb;

        $table = Schema::widgetsTable();

        // Prepare templates JSON
        $templates = isset($data['templates']) && is_array($data['templates'])
            ? wp_json_encode($data['templates'])
            : wp_json_encode(['html' => '', 'css' => '', 'js' => '']);

        // Prepare config JSON
        $config = isset($data['config']) && is_array($data['config'])
            ? wp_json_encode($data['config'])
            : wp_json_encode(['controls' => [], 'data_source' => null, 'options' => []]);

        $insert_data = [
            'name' => sanitize_key($data['name']),
            'title' => sanitize_text_field($data['title']),
            'icon' => sanitize_text_field($data['icon'] ?? 'eicon-code'),
            'templates' => $templates,
            'config' => $config,
            'is_active' => isset($data['is_active']) ? (int) $data['is_active'] : 1,
            'created_at' => current_time('mysql'),
            'updated_at' => current_time('mysql'),
        ];
        $insert_formats = ['%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s'];

        // Link widget to a theme if specified
        if (isset($data['theme_id'])) {
            $insert_data['theme_id'] = (int) $data['theme_id'];
            $insert_formats[] = '%d';
        }

        $result = $wpdb->insert($table, $insert_data, $insert_formats);

        if ($result === false) {
            return false;
        }
        // Read the id now: the ledger capture below inserts its own row and overwrites $wpdb->insert_id.
        $widgetId = $wpdb->insert_id;

        // Undo ledger: the widget did not exist before this run (restore deletes it).
        \WPOS\Undo\UndoRecorder::captureAbsentRow($table, ['id' => (int) $widgetId]);

        // Clear cache
        $this->clearCache();
        $this->forgetWidget(null, $insert_data['name']);

        // Trigger cache invalidation hook
        do_action('wpos_widget_updated', $widgetId);

        return $widgetId;
    }

    /**
     * Update an existing widget
     *
     * @param int $id Widget ID
     * @param array $data Widget data
     * @return bool
     */
    public function update(int $id, array $data): bool {
        global $wpdb;

        $this->lastUpdateError = '';
        $this->lastUpdateConflict = false;

        // Optimistic-concurrency precondition: the caller read the widget at
        // this checksum and wants the write refused if it has moved since.
        $expectedChecksum = null;
        if (array_key_exists('expected_checksum', $data)) {
            $expectedChecksum = is_string($data['expected_checksum']) && $data['expected_checksum'] !== ''
                ? $data['expected_checksum'] : null;
            unset($data['expected_checksum']);
        }

        // Get current widget for revision. Read the row, not the cache: this is
        // the base of the revision and of the precondition below.
        $current = $this->getFresh($id, $this->inTransaction);
        if (!$current) {
            return false;
        }

        if ($expectedChecksum !== null && !hash_equals(WidgetChecksum::of($current), $expectedChecksum)) {
            $this->lastUpdateConflict = true;
            $this->lastUpdateError = sprintf(
                'The widget "%s" changed since you read it (stored %s, you expected %s). Read it again before saving.',
                $current->getName(),
                WidgetChecksum::of($current),
                $expectedChecksum
            );
            return false;
        }

        // A widget is referenced by name in every page that places it, so a
        // rename of a placed widget silently blanks those pages (H3, GB-RENAME).
        if (isset($data['name']) && sanitize_key($data['name']) !== $current->getName()) {
            $usage = WidgetUsage::find($current->getName());
            if ($usage['total'] > 0) {
                $this->lastUpdateError = sprintf(
                    'The widget "%s" is placed in %s, and pages reference a widget by name: renaming it would blank them. Keep the name, or create a new widget under the new name and switch the pages over.',
                    $current->getName(),
                    $usage['unknown']
                        ? 'content that could not be checked'
                        : sprintf('%d Elementor page(s), %d Gutenberg post(s) and %d Divi post(s)', count($usage['elementor']), count($usage['gutenberg']), count($usage['divi'] ?? []))
                );
                return false;
            }
        }

        $table = Schema::widgetsTable();
        $update_data = [];
        $formats = [];

        // Build update data
        if (isset($data['name'])) {
            $update_data['name'] = sanitize_key($data['name']);
            $formats[] = '%s';
        }

        if (isset($data['title'])) {
            $update_data['title'] = sanitize_text_field($data['title']);
            $formats[] = '%s';
        }

        if (isset($data['icon'])) {
            $update_data['icon'] = sanitize_text_field($data['icon']);
            $formats[] = '%s';
        }

        if (isset($data['templates'])) {
            $update_data['templates'] = is_array($data['templates'])
                ? wp_json_encode($data['templates'])
                : $data['templates'];
            $formats[] = '%s';
        }

        if (isset($data['config'])) {
            $update_data['config'] = is_array($data['config'])
                ? wp_json_encode($data['config'])
                : $data['config'];
            $formats[] = '%s';
        }

        if (isset($data['is_active'])) {
            $update_data['is_active'] = (int) $data['is_active'];
            $formats[] = '%d';
        }

        // Handle theme_id separately: %d format cannot represent SQL NULL,
        // so we use a raw query when unlinking (setting to NULL).
        $nullifyThemeId = false;
        if (array_key_exists('theme_id', $data)) {
            if ($data['theme_id'] !== null) {
                $update_data['theme_id'] = (int) $data['theme_id'];
                $formats[] = '%d';
            } else {
                // Will run a separate query after the main update
                $nullifyThemeId = true;
            }
        }

        // Always update the timestamp
        $update_data['updated_at'] = current_time('mysql');
        $formats[] = '%s';

        if (empty($update_data)) {
            return false;
        }

        // Save revision before update
        $revisionData = [
            'id' => $current->getId(),
            'name' => $current->getName(),
            'title' => $current->getTitle(),
            'icon' => $current->getIcon(),
            'templates' => $current->getTemplates(),
            'config' => $current->getConfig(),
            'is_active' => $current->isActive(),
            'created_at' => $current->getCreatedAt(),
            'updated_at' => $current->getUpdatedAt(),
        ];

        $revisionRepo = $this->getRevisionRepository();
        $revisionRepo->createRevision($id, $revisionData, get_current_user_id());

        \WPOS\Undo\UndoRecorder::captureRow($table, ['id' => $id]);
        $result = $wpdb->update(
            $table,
            $update_data,
            ['id' => $id],
            $formats,
            ['%d']
        );

        // Set theme_id = NULL via raw query (wpdb->update can't do this with %d)
        if ($nullifyThemeId && $result !== false) {
            $wpdb->query($wpdb->prepare("UPDATE {$table} SET theme_id = NULL WHERE id = %d", $id));
        }

        if ($result !== false) {
            // Limit revisions to 10 most recent
            $revisionRepo->limitRevisionsPerWidget($id, 10);

            // Clear cache: generation first, then the keys (see cacheFill())
            $this->clearCache();
            $this->forgetWidget($id, $current->getName());
            if (isset($update_data['name'])) {
                $this->forgetWidget(null, $update_data['name']);
            }

            // Trigger cache invalidation hook
            do_action('wpos_widget_updated', $id);
        }

        return $result !== false;
    }

    /**
     * Delete a widget
     *
     * @param int $id Widget ID
     * @return bool
     */
    public function delete(int $id): bool {
        return $this->transaction(function() use ($id) {
            global $wpdb;

            // Delete all revisions first
            $revisionRepo = $this->getRevisionRepository();
            $revisionRepo->deleteByWidgetId($id);

            // Delete widget cache
            $existing = $this->getById($id);
            $this->forgetWidget($id, $existing ? $existing->getName() : null);

            // Delete widget from database
            $table = Schema::widgetsTable();
            \WPOS\Undo\UndoRecorder::captureRow($table, ['id' => $id]);
            $result = $wpdb->delete(
                $table,
                ['id' => $id],
                ['%d']
            );

            if ($result === false) {
                throw new \Exception('Failed to delete widget from database');
            }

            // Clear all cache
            $this->clearCache();

            // Trigger cache invalidation hook
            do_action('wpos_widget_updated', $id);

            return true;
        });
    }

    /**
     * Toggle widget active status
     *
     * @param int $id Widget ID
     * @param bool $active New active status
     * @return bool
     */
    public function toggleActive(int $id, bool $active): bool {
        return $this->update($id, ['is_active' => $active ? 1 : 0]);
    }

    /**
     * Duplicate a widget
     *
     * @param int $id Widget ID to duplicate
     * @return int|false New widget ID on success, false on failure
     */
    public function duplicate(int $id) {
        $widget = $this->find($id);

        if ($widget === null) {
            return false;
        }

        // Generate unique name
        $base_name = $widget->getName() . '_copy';
        $new_name = $base_name;
        $counter = 1;

        while ($this->findByName($new_name) !== null) {
            $new_name = $base_name . '_' . $counter;
            $counter++;
        }

        return $this->create([
            'name' => $new_name,
            'title' => $widget->getTitle() . ' (Copy)',
            'icon' => $widget->getIcon(),
            'templates' => [
                'html' => $widget->getHtmlTemplate(),
                'css' => $widget->getCssTemplate(),
                'js' => $widget->getJsTemplate(),
            ],
            'config' => [
                'controls' => $widget->getControls(),
                'data_source' => $widget->getDataSourceConfig(),
                'options' => $widget->getOptions(),
            ],
            'is_active' => 0, // Set inactive by default
        ]);
    }

    /**
     * Check if a widget name exists
     *
     * @param string $name Widget name
     * @param int|null $excludeId Exclude this ID from check
     * @return bool
     */
    public function nameExists(string $name, ?int $excludeId = null): bool {
        global $wpdb;

        $table = Schema::widgetsTable();
        $sql = "SELECT COUNT(*) FROM {$table} WHERE name = %s";
        $params = [$name];

        if ($excludeId !== null) {
            $sql .= " AND id != %d";
            $params[] = $excludeId;
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query string is a fixed template (plugin table name + constant clauses with placeholders); all values go through prepare().
        return (int) $wpdb->get_var($wpdb->prepare($sql, ...$params)) > 0;
    }

    /**
     * Export a widget to array
     *
     * @param int $id Widget ID
     * @return array|null
     */
    public function export(int $id): ?array {
        $widget = $this->find($id);

        if ($widget === null) {
            return null;
        }

        return [
            'name' => $widget->getName(),
            'title' => $widget->getTitle(),
            'icon' => $widget->getIcon(),
            'templates' => [
                'html' => $widget->getHtmlTemplate(),
                'css' => $widget->getCssTemplate(),
                'js' => $widget->getJsTemplate(),
            ],
            'config' => [
                'controls' => $widget->getControls(),
                'data_source' => $widget->getDataSourceConfig(),
                'options' => $widget->getOptions(),
            ],
            'version' => WPOS_VERSION,
            'exported_at' => current_time('mysql'),
        ];
    }

    /**
     * Import a widget from array
     *
     * @param array $data Widget data
     * @return int|false Widget ID on success, false on failure
     */
    public function import(array $data) {
        // Validate required fields
        if (empty($data['name']) || empty($data['title'])) {
            return false;
        }

        // Generate unique name if exists
        $name = sanitize_key($data['name']);
        $counter = 1;
        $base_name = $name;

        while ($this->nameExists($name)) {
            $name = $base_name . '_' . $counter;
            $counter++;
        }

        return $this->create([
            'name' => $name,
            'title' => $data['title'],
            'icon' => $data['icon'] ?? 'eicon-code',
            'templates' => $data['templates'] ?? [],
            'config' => $data['config'] ?? [],
            'is_active' => 1,
        ]);
    }

    /**
     * Delete one widget's persistent cache entries by their exact keys.
     *
     * clearCache()'s pattern delete depends on the cache backend: memcached
     * cannot delete by pattern at all. Exact keys work on every backend, so
     * a write clears the widget it touched whatever deletePattern() manages.
     */
    private function forgetWidget(?int $id, ?string $name): void {
        if ($id !== null) {
            $this->getCacheManager()->delete('ewb_widget_def_' . $id);
            $this->noteTouched('ewb_widget_def_' . $id);
        }
        if ($name !== null && $name !== '') {
            $this->getCacheManager()->delete('ewb_widget_name_' . $name);
            $this->noteTouched('ewb_widget_name_' . $name);
        }
    }

    private function noteTouched(string $key): void {
        if (self::$transactionDepth > 0) {
            self::$touchedKeys[$key] = true;
            self::$wroteInTransaction = true;
        }
    }

    /**
     * After the outermost COMMIT or ROLLBACK: the keys the transaction touched
     * go again and the generation moves, so a reader that cached the
     * pre-commit state while the transaction was open is withdrawn.
     */
    private function settleCaches(): void {
        $keys = array_keys(self::$touchedKeys);
        $wrote = self::$wroteInTransaction;
        self::$touchedKeys = [];
        self::$wroteInTransaction = false;
        if (!$wrote) {
            return;
        }
        self::bumpWriteGeneration();
        $cache = $this->getCacheManager();
        foreach ($keys as $key) {
            $cache->delete((string) $key);
        }
        $cache->deletePattern('ewb_widget_*');
    }

    /**
     * Forget this instance's in-memory cache only. For a caller that knows
     * the persistent cache was already cleared by whoever wrote — another
     * repository instance — and needs this one to stop answering from memory.
     */
    public function forgetInMemory(): void {
        $this->cache = [];
        $this->rowsMemo = null;
    }

    /**
     * Clear the cache (both in-memory and persistent)
     */
    public function clearCache(): void {
        $this->cache = [];
        $this->rowsMemo = null;
        self::$rowsGeneration++;

        // After the database write, before the keys go: see cacheFill().
        self::bumpWriteGeneration();
        if (self::$transactionDepth > 0) {
            self::$wroteInTransaction = true;
        }

        // Clear persistent cache for all widgets
        $this->getCacheManager()->deletePattern('ewb_widget_*');
    }

    /**
     * Get or initialize cache manager
     *
     * @return CacheManager
     */
    private function getCacheManager(): CacheManager {
        if ($this->cacheManager === null) {
            $this->cacheManager = new CacheManager();
        }
        return $this->cacheManager;
    }

    /**
     * Get or initialize revision repository
     *
     * @return RevisionRepository
     */
    private function getRevisionRepository(): RevisionRepository {
        if ($this->revisionRepository === null) {
            $this->revisionRepository = new RevisionRepository();
        }
        return $this->revisionRepository;
    }

    /**
     * Execute a callback within a database transaction
     *
     * @param callable $callback Function to execute within transaction
     * @return mixed Result of callback
     * @throws \Throwable Whatever the callback threw, after the rollback
     */
    public function transaction(callable $callback) {
        global $wpdb;

        $wpdb->query('START TRANSACTION');
        $this->inTransaction = true;
        self::$transactionDepth++;

        try {
            $result = $callback();
            $wpdb->query('COMMIT');
        } catch (\Throwable $e) {
            $this->inTransaction = false;
            self::$transactionDepth--;
            // Throwable, not Exception: a \TypeError or other \Error in the
            // callback used to leave the transaction open on the connection.
            $wpdb->query('ROLLBACK');
            // Rows read inside the transaction may not exist any more.
            $this->cache = [];
            $this->rowsMemo = null;
            self::$rowsGeneration++;
            if (self::$transactionDepth === 0) {
                // Nothing the transaction did may survive in the caches, and
                // the work queued for its commit never happens.
                self::$afterCommit = [];
                $this->settleCaches();
            }
            throw $e;
        }

        $this->inTransaction = false;
        self::$transactionDepth--;
        if (self::$transactionDepth === 0) {
            // Committed: retire anything a reader cached meanwhile, then run
            // the purges that must see the committed state.
            $this->settleCaches();
            $queued = self::$afterCommit;
            self::$afterCommit = [];
            foreach ($queued as $work) {
                try {
                    $work();
                } catch (\Throwable $e) {
                    \error_log('[wpos] post-commit work failed: ' . $e->getMessage());
                }
            }
        }

        return $result;
    }

    /**
     * Get widget count
     *
     * @param bool $activeOnly Count only active widgets
     * @return int
     */
    public function count(bool $activeOnly = false): int {
        global $wpdb;

        $table = Schema::widgetsTable();
        $sql = "SELECT COUNT(*) FROM {$table}";

        if ($activeOnly) {
            $sql .= " WHERE is_active = 1";
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Static SQL: plugin table name from Schema plus constant clauses; no user input.
        return (int) $wpdb->get_var($sql);
    }

    /**
     * Bulk create widgets
     *
     * @param array $widgets Array of widget data arrays
     * @return array Results with created widget IDs or errors
     */
    public function bulkCreate(array $widgets): array {
        return $this->transaction(function() use ($widgets) {
            $results = [];

            foreach ($widgets as $index => $widgetData) {
                try {
                    $widgetId = $this->create($widgetData);
                    if ($widgetId === false) {
                        throw new \Exception('Failed to create widget');
                    }
                    $results[] = [
                        'success' => true,
                        'widget_id' => $widgetId,
                        'name' => $widgetData['name'],
                    ];
                } catch (\Exception $e) {
                    $results[] = [
                        'success' => false,
                        'error' => $e->getMessage(),
                        'index' => $index,
                    ];
                    // Rollback will happen automatically via exception
                    throw $e;
                }
            }

            return $results;
        });
    }

    /**
     * Bulk update widgets
     *
     * @param array $updates Array of arrays with 'widget_id' and update data
     * @return array Results with success status for each update
     */
    public function bulkUpdate(array $updates): array {
        return $this->transaction(function() use ($updates) {
            $results = [];

            foreach ($updates as $index => $updateData) {
                try {
                    if (!isset($updateData['widget_id'])) {
                        throw new \Exception('widget_id is required');
                    }

                    $widgetId = $updateData['widget_id'];
                    unset($updateData['widget_id']);

                    $success = $this->update($widgetId, $updateData);
                    if (!$success) {
                        if ($this->lastUpdateConflict) {
                            throw WidgetConflictException::forWidget((int) $widgetId, $this->lastUpdateError);
                        }
                        throw new \Exception('Failed to update widget');
                    }

                    $results[] = [
                        'success' => true,
                        'widget_id' => $widgetId,
                    ];
                } catch (\Exception $e) {
                    $results[] = [
                        'success' => false,
                        'error' => $e->getMessage(),
                        'index' => $index,
                    ];
                    // Rollback will happen automatically via exception
                    throw $e;
                }
            }

            return $results;
        });
    }

    /**
     * Why the last update() refused, or '' (see $lastUpdateError).
     */
    public function getLastUpdateError(): string {
        return $this->lastUpdateError;
    }

    /**
     * Whether the last update() was refused as a stale write (see
     * $lastUpdateConflict).
     */
    public function lastUpdateWasConflict(): bool {
        return $this->lastUpdateConflict;
    }

    /**
     * Rollback widget to a specific revision.
     *
     * Restores content only: title, icon, templates and config. The NAME is
     * kept (restoring an older one is a rename that blanks every page placing
     * the widget) and so is is_active (a revision taken while the widget was a
     * draft used to deactivate a live widget on rollback).
     *
     * @param int $widgetId Widget ID
     * @param int $revisionId Revision ID
     * @return bool Success status
     */
    public function rollbackToRevision(int $widgetId, int $revisionId): bool {
        $revisionRepo = $this->getRevisionRepository();
        $revision = $revisionRepo->getRevision($revisionId);

        if (!$revision || $revision['widget_id'] !== $widgetId) {
            return false;
        }

        $revisionData = $revision['revision_data'];

        // Update widget with revision data (excluding id, name, is_active, created_at, updated_at)
        $updateData = [
            'title' => $revisionData['title'] ?? null,
            'icon' => $revisionData['icon'] ?? null,
            'templates' => $revisionData['templates'] ?? null,
            'config' => $revisionData['config'] ?? null,
        ];

        // Remove null values
        $updateData = array_filter($updateData, function($value) {
            return $value !== null;
        });

        return $this->update($widgetId, $updateData);
    }

    /**
     * Get paginated widgets with filtering and sorting
     *
     * @param int $page Page number (1-based)
     * @param int $perPage Items per page (default 50)
     * @param array $filters Filters: ['status' => bool, 'search' => string]
     * @param string $orderBy Order by field (default 'updated_at')
     * @param string $order Sort order 'ASC' or 'DESC' (default 'DESC')
     * @return array ['items' => WidgetDefinition[], 'pagination' => [...]]
     */
    public function paginate(int $page = 1, int $perPage = 50, array $filters = [], string $orderBy = 'updated_at', string $order = 'DESC'): array {
        global $wpdb;

        $start = microtime(true);

        $table = Schema::widgetsTable();
        $offset = ($page - 1) * $perPage;
        $where = ['1=1'];
        $params = [];

        // Filter by active status
        if (isset($filters['status'])) {
            $where[] = 'is_active = %d';
            $params[] = $filters['status'] ? 1 : 0;
        }

        // Search filter
        if (!empty($filters['search'])) {
            $where[] = '(name LIKE %s OR title LIKE %s)';
            $search = '%' . $wpdb->esc_like($filters['search']) . '%';
            $params[] = $search;
            $params[] = $search;
        }

        $whereClause = implode(' AND ', $where);

        // Validate orderBy to prevent SQL injection
        $allowedOrderBy = ['id', 'name', 'title', 'is_active', 'created_at', 'updated_at'];
        if (!in_array($orderBy, $allowedOrderBy, true)) {
            $orderBy = 'updated_at';
        }

        // Validate order
        $order = strtoupper($order);
        if (!in_array($order, ['ASC', 'DESC'], true)) {
            $order = 'DESC';
        }

        // Count total items
        $count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$whereClause}";
        if (!empty($params)) {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $total = (int)$wpdb->get_var($wpdb->prepare($count_sql, ...$params));
        } else {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $total = (int)$wpdb->get_var($count_sql);
        }

        // Get paginated results
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $results_sql = "SELECT * FROM {$table} WHERE {$whereClause} ORDER BY {$orderBy} {$order} LIMIT %d OFFSET %d";
        $all_params = array_merge($params, [$perPage, $offset]);
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $results = $wpdb->get_results($wpdb->prepare($results_sql, ...$all_params), ARRAY_A);

        $widgets = [];
        if (!empty($results)) {
            foreach ($results as $row) {
                $widgets[] = WidgetDefinition::fromDatabaseRow($row);
            }
        }

        // Log slow queries
        $time = microtime(true) - $start;
        if ($time > 0.1) { // > 100ms
            \WPOS\Support\Log::debug(sprintf(
                'WPOS slow query (%.3fs): paginate(page=%d, perPage=%d, filters=%s)',
                $time,
                $page,
                $perPage,
                wp_json_encode($filters)
            ));
        }

        return [
            'items' => $widgets,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total_items' => $total,
                'total_pages' => $total > 0 ? (int)ceil($total / $perPage) : 0,
                'has_next' => $page < ceil($total / $perPage),
                'has_prev' => $page > 1,
            ],
        ];
    }

    /**
     * Get all widgets with their latest revision (optimized - single query)
     *
     * @return array Array of widgets with embedded revisions
     */
    public function getAllWithLatestRevision(): array {
        global $wpdb;

        $start = microtime(true);

        $widgetsTable = Schema::widgetsTable();
        $revisionsTable = Schema::revisionsTable();

        // Single JOIN query to get widgets with their latest revision
        $sql = "
            SELECT
                w.*,
                r.id as revision_id,
                r.created_at as revision_created_at,
                r.created_by as revision_created_by
            FROM {$widgetsTable} w
            LEFT JOIN (
                SELECT r1.*
                FROM {$revisionsTable} r1
                INNER JOIN (
                    SELECT widget_id, MAX(created_at) as max_created
                    FROM {$revisionsTable}
                    GROUP BY widget_id
                ) r2 ON r1.widget_id = r2.widget_id AND r1.created_at = r2.max_created
            ) r ON r.widget_id = w.id
            ORDER BY w.updated_at DESC
        ";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $results = $wpdb->get_results($sql, ARRAY_A);

        $widgets = [];
        if (!empty($results)) {
            foreach ($results as $row) {
                $widget = WidgetDefinition::fromDatabaseRow($row);

                // Add revision data if available
                if (!empty($row['revision_id'])) {
                    $widget->latest_revision = [
                        'id' => (int)$row['revision_id'],
                        'created_at' => $row['revision_created_at'],
                        'created_by' => $row['revision_created_by'] ? (int)$row['revision_created_by'] : null,
                    ];
                }

                $widgets[] = $widget;
            }
        }

        // Log slow queries
        $time = microtime(true) - $start;
        if ($time > 0.1) { // > 100ms
            \WPOS\Support\Log::debug(sprintf('WPOS slow query (%.3fs): getAllWithLatestRevision()', $time));
        }

        return $widgets;
    }
}
