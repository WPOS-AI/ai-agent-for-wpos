<?php
/**
 * Reading and re-applying the state of one object kind.
 *
 * Every kind has three operations: read() the current state (null = the object
 * does not exist), hash() a state so "changed since the agent wrote it" is one
 * string compare, and apply() a captured prior state back.
 *
 * Kinds: post (fields), post_created, post_deleted (fields + meta + terms),
 * meta (all values of one post-meta key), option, terms (one taxonomy on one
 * post), term (name/slug/description/parent), row (one row of a plugin table),
 * elementor_autosave (the Elementor draft of one post by one user, see below),
 * block_autosave (any other autosave of one post by one user: the Gutenberg engine's drafts),
 * font_file (a Font Library file), theme_file (a file of a WPOS child theme) and theme_switch (the active
 * theme: the stylesheet/template options are on the OptionsEndpoints blocklist, so a switch is its own kind).
 *
 * Secrets never get in: options on the OptionsEndpoints blocklist, transients,
 * anything whose name looks like a credential, and cache-only meta keys are
 * skipped by shouldCapture*().
 *
 * @package WPOS\Undo
 */

declare(strict_types=1);

namespace WPOS\Undo;

defined('ABSPATH') || exit;

final class UndoState
{
    public const POST_FIELDS = [
        'post_author', 'post_date', 'post_date_gmt', 'post_content', 'post_title', 'post_excerpt',
        'post_status', 'comment_status', 'ping_status', 'post_name', 'post_parent', 'menu_order',
        'post_type', 'post_content_filtered',
    ];

    /** Names that look like credentials, in an option name or meta key. */
    public const SECRET_PATTERN = '/(pass(word|wd)?\b|secret|token|api[_-]?key|private[_-]?key|credential|salt|auth[_-]?key|license|licence|nonce)/i';

    /** Meta keys that are caches, locks or bookkeeping: capturing them is noise and restoring them is wrong. */
    private const META_SKIP = '/^(_edit_lock|_edit_last|_wp_old_slug|_wp_old_date|_pingme|_encloseme|_elementor_css|_elementor_page_assets|_elementor_element_cache|_elementor_inline_svg|_elementor_controls_usage|_ewb_elementor_snapshots|_wp_trash_meta_.*|_wp_desired_post_slug|_wp_attachment_metadata|_wpos_undo.*|_oembed_.*)$/';

    /**
     * Options that are caches, queues or bookkeeping. The Gutenberg engine's own bookkeeping is here too
     * (EVAL-F1): its last runtime use (wpos_gb_runtime_last_used, written by every runtime job of any run),
     * the pending runtime queue and the L2 verdicts (transients, also when stored as options without the
     * transient prefix) and the gb_site plan records (wpos_gb_site_plans, one option for every plan). A later
     * run rewriting one of them made every earlier run's undo report `conflict`, and restoring them is wrong.
     */
    private const OPTION_SKIP = '/^(_transient_|_site_transient_|cron$|rewrite_rules$|recently_|action_scheduler|elementor_(remote|log|custom_icon)|fs_|can_compress|jetpack_|wpos_undo|wpos_undo|wpos_gb_runtime_(last_used|pending)$|wpos_gb_l2_|wpos_gb_site_plans$)/';

    /** Post types whose churn is WordPress housekeeping, not an agent edit. */
    private const POST_TYPE_SKIP = ['revision', 'auto-draft', 'oembed_cache', 'customize_changeset', 'nav_menu_item'];

    /**
     * The post that holds the site's Styles customisations (theme.json user
     * layer). It used to be in POST_TYPE_SKIP, so an agent's change to the
     * site's colours, fonts or spacing — through core's /wp/v2/global-styles or
     * the Template Library's "apply styles" — could not be undone. It is
     * captured like any post now; restoring it also drops WordPress's
     * theme.json caches (see apply()). Lazy creation of an empty styles post on
     * a read is not recorded: read requests never open a recorder session.
     */
    public const GLOBAL_STYLES = 'wp_global_styles';

    /** The SEO plugins' own editable post meta (not scores, link counters or caches). */
    public const SEO_PLUGIN_META = '/^(_yoast_wpseo_(title|metadesc|canonical|focuskw|meta-robots-(noindex|nofollow|adv)|opengraph-(title|description|image)|twitter-(title|description|image))|rank_math_(title|description|canonical_url|focus_keyword|robots|facebook_(title|description|image)|twitter_(title|description|image)))$/';

    private static ?SeoEngineDriver $seoDriver = null;

    public static function setSeoDriver(?SeoEngineDriver $d): void
    {
        self::$seoDriver = $d;
    }

    public static function seoDriver(): SeoEngineDriver
    {
        return self::$seoDriver ??= new ProviderSeoEngineDriver();
    }

    // ------------------------------------------------------------ filtering

    public static function shouldCapturePostType(string $type): bool
    {
        return !in_array($type, self::POST_TYPE_SKIP, true);
    }

    // ------------------------------------------------- Elementor drafts

    /**
     * Elementor 4.3 stages every edit to a published or private document in the acting
     * user's autosave revision instead of the live post (Document_Mutator::save_as_draft
     * with $preserve_live_status -> resolve_autosave_target -> $doc->get_autosave(0, true),
     * core/utils/document/document-mutator.php:199-279, Elementor 4.3.5). Revisions are
     * otherwise skipped, so the ledger records that draft as its own kind, keyed to the
     * PARENT document (object id) and the draft's author (key): one run's restore then
     * covers the live page and its staged draft together.
     */
    public const ELEMENTOR_AUTOSAVE = 'elementor_autosave';

    /**
     * The parent post when $postId is an Elementor autosave: a revision named
     * "{parent}-autosave-v1" (WordPress's autosave slug, _wp_post_revision_data) whose
     * parent is built with Elementor (_elementor_edit_mode = 'builder',
     * Document::BUILT_WITH_ELEMENTOR_META_KEY, core/base/document.php:46, 4.3.5), or that
     * is marked built with Elementor itself (a published or private post converted in its
     * draft: the engine marks only the autosave until el_publish, 01 §4.3), or whose parent
     * is in $converting (the posts being converted in this request, whose new draft carries
     * no meta yet when WordPress inserts it).
     * 0 for anything else, ordinary revisions and non-Elementor autosaves included.
     *
     * @param array<int,true> $converting parent post id => true
     */
    public static function elementorAutosaveParent(int $postId, array $converting = []): int
    {
        // Feature-detect: without Elementor nothing stages drafts.
        if ($postId < 1 || !defined('ELEMENTOR_VERSION')) {
            return 0;
        }
        $p = get_post($postId);
        if (!$p || $p->post_type !== 'revision') {
            return 0;
        }
        $parent = (int) $p->post_parent;
        if ($parent < 1 || (string) $p->post_name !== $parent . '-autosave-v1') {
            return 0;
        }
        if (isset($converting[$parent])) {
            return $parent;
        }
        $own = get_metadata('post', $postId, '_elementor_edit_mode', true);
        if ($own !== 'builder' && get_metadata('post', $postId, self::GB_DRAFT_MARKER_META, true) !== '') {
            // The Gutenberg engine's draft of a page converted in place from Elementor (gb_convert into same): the
            // parent stays `builder` until gb_publish, but the draft is a block draft. Classified as one at the
            // conversion (FromElementor hides the parent's edit mode for that write) and at the publish that
            // deletes it, so the run's block_autosave entry follows it (EVAL-F1, brief 20).
            return 0;
        }
        if (get_post_meta($parent, '_elementor_edit_mode', true) === 'builder') {
            return $parent;
        }
        // get_metadata on the revision id: its own meta (Elementor reads it the same way,
        // DocumentResolver; update/add/delete_post_meta would redirect to the parent).
        return get_metadata('post', $postId, '_elementor_edit_mode', true) === 'builder' ? $parent : 0;
    }

    /**
     * The engine's mark on a draft it saved (`_wpos_el_draft`, 01 §4.2): {run_id, at}.
     * Part of a draft's recorded state, so a restore puts back (or removes) the mark
     * together with the content it describes.
     */
    public const DRAFT_MARKER_META = '_wpos_el_draft';

    /**
     * Every other autosave (a block document's draft, 04 §5 of spec/gutenberg-engine): the acting user's
     * autosave of a post, page, pattern, navigation menu or stored template that is not an Elementor draft.
     * Keyed like ELEMENTOR_AUTOSAVE: the PARENT document (object id) and the draft's author (key), so a
     * restore of a run covers the live document and its draft together, and a stale draft comes back stale
     * (DRAFT_DATES). The Gutenberg engine writes these itself (`_wp_put_post_revision( $data, true )`,
     * wp_update_post on the autosave id, 01 §5.2), and marks them with `_wpos_gb_draft`.
     */
    public const BLOCK_AUTOSAVE = 'block_autosave';

    /** The Gutenberg engine's mark on a draft it saved (`_wpos_gb_draft`, 01 §5.2), part of the draft's state. */
    public const GB_DRAFT_MARKER_META = '_wpos_gb_draft';

    /** The autosave kinds: both are keyed to the parent document and the draft's author. */
    public const AUTOSAVE_KINDS = [self::ELEMENTOR_AUTOSAVE, self::BLOCK_AUTOSAVE];

    /**
     * The parent post when $postId is an autosave that is not an Elementor draft: a revision named
     * "{parent}-autosave-v1" (_wp_post_revision_data, wp-includes/revision.php) of a post whose type the
     * ledger captures. 0 for anything else (ordinary revisions, Elementor drafts).
     *
     * @param array<int,true> $converting see elementorAutosaveParent()
     */
    public static function blockAutosaveParent(int $postId, array $converting = []): int
    {
        if ($postId < 1) {
            return 0;
        }
        $p = get_post($postId);
        if (!$p || $p->post_type !== 'revision') {
            return 0;
        }
        $parent = (int) $p->post_parent;
        if ($parent < 1 || (string) $p->post_name !== $parent . '-autosave-v1') {
            return 0;
        }
        if (self::elementorAutosaveParent($postId, $converting) > 0) {
            return 0;
        }
        return self::shouldCapturePostType((string) get_post_type($parent)) ? $parent : 0;
    }

    /**
     * The autosave kind and parent of a revision id: [ELEMENTOR_AUTOSAVE|BLOCK_AUTOSAVE, parent], or
     * ['', 0] when it is no autosave the ledger records.
     *
     * @param array<int,true> $converting
     * @return array{0:string,1:int}
     */
    public static function autosaveOwner(int $postId, array $converting = []): array
    {
        $el = self::elementorAutosaveParent($postId, $converting);
        if ($el > 0) {
            return [self::ELEMENTOR_AUTOSAVE, $el];
        }
        $block = self::blockAutosaveParent($postId, $converting);
        return $block > 0 ? [self::BLOCK_AUTOSAVE, $block] : ['', 0];
    }

    /**
     * Meta of a block draft that the ledger keeps: everything shouldCaptureMeta() allows (revisioned meta
     * such as footnotes, and the engine's `_wpos_gb_draft`).
     */
    private static function isBlockAutosaveMeta(string $key): bool
    {
        return self::shouldCaptureMeta($key);
    }

    /** The meta predicate of an autosave kind. */
    private static function autosaveMetaOf(string $kind, string $key): bool
    {
        return $kind === self::BLOCK_AUTOSAVE ? self::isBlockAutosaveMeta($key) : self::isAutosaveMeta($key);
    }

    /**
     * Meta of an Elementor draft that the ledger keeps: what Elementor copies into an
     * autosave (the _elementor* keys plus _wp_page_template and _thumbnail_id,
     * Plugin::$instance->db->copy_elementor_meta, includes/db.php:357-384, 4.3.5) and the
     * engine's draft mark (DRAFT_MARKER_META), minus the caches shouldCaptureMeta() drops.
     */
    private static function isAutosaveMeta(string $key): bool
    {
        return (strpos($key, '_elementor') === 0 || $key === '_wp_page_template' || $key === '_thumbnail_id'
            || $key === self::DRAFT_MARKER_META)
            && self::shouldCaptureMeta($key);
    }

    /** The current autosave of $parent by $author (WordPress's lookup by slug and author), or null. */
    public static function findAutosave(int $parent, int $author): ?\WP_Post
    {
        if ($parent < 1 || $author < 1 || !function_exists('wp_get_post_autosave')) {
            return null;
        }
        $a = wp_get_post_autosave($parent, $author);
        return $a instanceof \WP_Post ? $a : null;
    }

    /**
     * Elementor only offers an autosave newer than its post (Utils::get_post_autosave
     * compares post_modified_gmt, includes/utils.php:494-514, 4.3.5). A restored or
     * recreated draft is dated after its parent so the editor and preview still see it.
     */
    public static function keepAutosaveCurrent(int $parent, int $author): void
    {
        $a = self::findAutosave($parent, $author);
        $p = get_post($parent);
        if (!$a || !$p) {
            return;
        }
        $parentAt = (int) strtotime((string) $p->post_modified_gmt . ' UTC');
        $at = max(time(), $parentAt + 1);
        if ((int) strtotime((string) $a->post_modified_gmt . ' UTC') > $parentAt) {
            return;
        }
        global $wpdb;
        $wpdb->update($wpdb->posts, [
            'post_modified_gmt' => gmdate('Y-m-d H:i:s', $at),
            'post_modified'     => get_date_from_gmt(gmdate('Y-m-d H:i:s', $at)),
        ], ['ID' => $a->ID]);
        clean_post_cache($a->ID);
    }

    /**
     * Key of an Elementor draft's prior state that holds its modified dates. Kept out of
     * read() (and so out of the after hash): a date-only change, like the engine making a
     * stale draft live again, is not someone else's edit. A restore uses it to give a
     * stale draft back as stale (01 §4.3 of the engine spec): Elementor offers an autosave
     * only while it is newer than its post (includes/utils.php:494-514, 4.3.5).
     */
    public const DRAFT_DATES = 'dates';

    /**
     * The dates of $parent's draft by $author (created and modified), and whether Elementor
     * treats it as a draft (strictly newer than the parent, includes/utils.php:499, 4.3.5).
     * Read straight from the table: the post cache may hold a row the engine just moved.
     *
     * @return array{post_date:string,post_date_gmt:string,post_modified:string,post_modified_gmt:string,live:bool}|null
     */
    public static function draftDates(int $parent, int $author): ?array
    {
        $a = self::findAutosave($parent, $author);
        if ($a === null) {
            return null;
        }
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT ID, post_date, post_date_gmt, post_modified, post_modified_gmt FROM {$wpdb->posts} WHERE ID IN (%d, %d)",
            $a->ID,
            $parent
        ));
        $by = [];
        foreach ((array) $rows as $row) {
            $by[(int) $row->ID] = $row;
        }
        if (!isset($by[(int) $a->ID], $by[$parent])) {
            return null;
        }
        $draftGmt = (string) $by[(int) $a->ID]->post_modified_gmt;
        return [
            'post_date'         => (string) $by[(int) $a->ID]->post_date,
            'post_date_gmt'     => (string) $by[(int) $a->ID]->post_date_gmt,
            'post_modified'     => (string) $by[(int) $a->ID]->post_modified,
            'post_modified_gmt' => $draftGmt,
            'live'              => strcmp($draftGmt, (string) $by[$parent]->post_modified_gmt) > 0,
        ];
    }

    /**
     * Was this Elementor draft prior stale (not newer than its parent) when recorded?
     * False for priors recorded without dates (treated as live, as before).
     *
     * @param array<string,mixed>|null $prior
     */
    public static function wasStaleDraft(?array $prior): bool
    {
        $dates = $prior[self::DRAFT_DATES] ?? null;
        return is_array($dates) && array_key_exists('live', $dates) && !$dates['live'];
    }

    /**
     * A state as read() returns it, for comparing and describing: an Elementor draft's
     * prior carries DRAFT_DATES, which read() leaves out.
     *
     * @param array<string,mixed>|null $state
     * @return array<string,mixed>|null
     */
    public static function comparable(string $kind, ?array $state): ?array
    {
        if ($state !== null && in_array($kind, self::AUTOSAVE_KINDS, true)) {
            unset($state[self::DRAFT_DATES]);
        }
        return $state;
    }

    /**
     * Give a restored draft that was stale before the run its old dates back, never newer
     * than its parent now, so Elementor still does not offer it (the user's draft is as
     * it was: stale until adopted, reset or discarded).
     */
    private static function keepAutosaveStale(int $parent, int $author, string $gmt): void
    {
        $a = self::findAutosave($parent, $author);
        $p = get_post($parent);
        if (!$a || !$p) {
            return;
        }
        $parentGmt = (string) $p->post_modified_gmt;
        if ($gmt === '' || strcmp($gmt, $parentGmt) > 0) {
            $gmt = $parentGmt;
        }
        global $wpdb;
        $wpdb->update($wpdb->posts, [
            'post_modified_gmt' => $gmt,
            'post_modified'     => get_date_from_gmt($gmt),
        ], ['ID' => $a->ID]);
        clean_post_cache($a->ID);
    }
    public static function shouldCaptureMeta(string $key): bool
    {
        if ($key === '' || preg_match(self::META_SKIP, $key)) {
            return false;
        }
        return !preg_match(self::SECRET_PATTERN, $key);
    }

    /** @param callable|null $blocked fn(string):bool, the options blocklist; defaults to OptionsEndpoints. */
    public static function shouldCaptureOption(string $name, ?callable $blocked = null): bool
    {
        if ($name === '' || preg_match(self::OPTION_SKIP, $name) || preg_match(self::SECRET_PATTERN, $name)) {
            return false;
        }
        $blocked = $blocked ?? [\WPOS\Rest\OptionsEndpoints::class, 'isBlockedName'];
        return !$blocked($name);
    }

    // ----------------------------------------------------------------- read

    /**
     * @return array<string,mixed>|null
     */
    public static function read(string $kind, int $id, string $key = ''): ?array
    {
        switch ($kind) {
            case 'post':
            case 'post_created':
            case 'post_deleted':
                $post = get_post($id, ARRAY_A);
                if (!is_array($post)) {
                    return null;
                }
                $fields = [];
                foreach (self::POST_FIELDS as $f) {
                    $fields[$f] = $post[$f] ?? '';
                }
                return ['fields' => $fields];

            case 'meta':
                $values = [];
                foreach ((array) get_post_meta($id, $key, false) as $v) {
                    $values[] = maybe_serialize($v);
                }
                return $values === [] ? null : ['values' => $values];

            case 'option':
                $sentinel = '__wpos_undo_absent__' . $key;
                $v = get_option($key, $sentinel);
                return $v === $sentinel ? null : ['v' => maybe_serialize($v)];

            case 'terms':
                $ids = wp_get_object_terms($id, $key, ['fields' => 'ids']);
                if (is_wp_error($ids)) {
                    return null;
                }
                $ids = array_values(array_map('intval', $ids));
                sort($ids);
                return ['ids' => $ids];

            case 'term':
                $t = get_term($id, $key, ARRAY_A);
                if (!is_array($t)) {
                    return null;
                }
                return ['fields' => [
                    'name' => $t['name'] ?? '', 'slug' => $t['slug'] ?? '',
                    'description' => $t['description'] ?? '', 'parent' => (int) ($t['parent'] ?? 0),
                ]];

            case self::ELEMENTOR_AUTOSAVE:
            case self::BLOCK_AUTOSAVE:
                // $id = the parent document, $key = the draft's author.
                $a = self::findAutosave($id, (int) $key);
                if ($a === null) {
                    return null;
                }
                $meta = [];
                foreach ((array) get_post_meta($a->ID) as $mk => $vals) {
                    if (self::autosaveMetaOf($kind, (string) $mk)) {
                        $meta[(string) $mk] = array_map('strval', (array) $vals);
                    }
                }
                ksort($meta);
                return [
                    'fields' => [
                        'post_title' => (string) $a->post_title, 'post_content' => (string) $a->post_content,
                        'post_excerpt' => (string) $a->post_excerpt, 'post_author' => (string) $a->post_author,
                    ],
                    'meta' => $meta,
                ];

            case 'seo_engine':
                // The WPOS SEO engine's field values for one post (title, description,
                // canonical, robots, OG, Twitter...). Empty values are dropped so
                // "never set" and "cleared" are the same state.
                $f = self::seoDriver()->fields($id);
                if ($f === null) {
                    return null;
                }
                $f = array_filter($f, static fn ($v) => $v !== null && $v !== '' && $v !== []);
                ksort($f);
                // The engine journal is authoritative, but the SEO plugin's own fields are
                // what a person edits in the Yoast / Rank Math box. Include them, or an edit
                // made there after the agent would not count as "changed since" and the
                // rollback would overwrite it.
                $inc = [];
                foreach ((array) get_post_meta($id) as $mk => $vals) {
                    if (preg_match(self::SEO_PLUGIN_META, (string) $mk)) {
                        $inc[(string) $mk] = implode(',', array_map('strval', (array) $vals));
                    }
                }
                ksort($inc);
                return ['fields' => $f] + ($inc ? ['incumbent' => $inc] : []);

            case self::FONT_FILE:
                // A Font Library file ($key: path relative to wp_get_font_dir() basedir, wp-includes/fonts.php:125).
                $path = self::fontFilePath($key);
                if ($path === null || !is_file($path)) {
                    return null;
                }
                $bytes = (string) file_get_contents($path);
                return ['sha1' => sha1($bytes), 'b64' => base64_encode($bytes)];

            case self::THEME_FILE:
                // A file of a WPOS child theme ($key: "<theme folder>/<relative path>", gb_theme).
                $path = self::themeFilePath($key);
                if ($path === null || !is_file($path) || is_link($path)) {
                    return null;
                }
                $bytes = (string) file_get_contents($path);
                return ['sha1' => sha1($bytes), 'content' => $bytes];

            case self::THEME_SWITCH:
                // The active theme (gb_theme create_child activate). Not an option entry: both options are blocked.
                if (!function_exists('get_option')) {
                    return null;
                }
                return ['stylesheet' => (string) get_option('stylesheet'), 'template' => (string) get_option('template')];

            case 'row':
                [$table, $where] = self::decodeRowKey($key);
                if ($table === '') {
                    return null;
                }
                global $wpdb;
                $conds = [];
                $args = [];
                foreach ($where as $col => $val) {
                    $conds[] = '`' . preg_replace('/[^A-Za-z0-9_]/', '', (string) $col) . '` = %s';
                    $args[] = (string) $val;
                }
                if ($conds === []) {
                    return null;
                }
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name is validated to [A-Za-z0-9_] by decodeRowKey(); column names are stripped to [A-Za-z0-9_]; all values go through prepare().
                $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM `{$table}` WHERE " . implode(' AND ', $conds) . ' LIMIT 1', ...$args), ARRAY_A);
                return is_array($row) ? ['row' => $row] : null;
        }
        return null;
    }

    /**
     * A Font Library file (Gutenberg engine gb_kit font.install / the font deletion at gb_publish of the kit,
     * spec/gutenberg-engine 04 §5): core deletes a face's files with its post (_wp_before_delete_font_face,
     * wp-includes/fonts.php:244), so recreating the post alone would leave it without its file. Keyed by the path
     * relative to the fonts directory; the prior state holds the bytes.
     */
    public const FONT_FILE = 'font_file';

    /** The absolute path of a font file key, or null when the key leaves the fonts directory. */
    private static function fontFilePath(string $key): ?string
    {
        if ($key === '' || !function_exists('wp_get_font_dir') || str_contains($key, '..') || str_starts_with($key, '/') || str_contains($key, "\0")) {
            return null;
        }
        return rtrim((string) wp_get_font_dir()['basedir'], '/') . '/' . $key;
    }

    /**
     * A file of a WPOS child theme (Gutenberg engine gb_theme, spec/gutenberg-engine 01 §9): the engine writes only
     * style.css, theme.json and .html templates and parts inside a theme folder it created. Keyed by the path relative
     * to the themes root ("<folder>/templates/home.html"); the prior state holds the bytes, null = the file did not
     * exist, so restoring removes it (and the folders the run left empty).
     */
    public const THEME_FILE = 'theme_file';

    /** The active theme ({stylesheet, template}); restoring switches back with switch_theme(). */
    public const THEME_SWITCH = 'theme_switch';

    /** The theme-file keys the ledger accepts (the files gb_theme writes, nothing else). */
    public const THEME_FILE_KEY = '~^[a-z0-9][a-z0-9_-]{0,62}/(style\.css|theme\.json|(templates|parts|block-templates|block-template-parts)/[a-z0-9][a-z0-9_-]{0,180}\.html)$~';

    /** The absolute path of a theme file key, or null when the key is not one gb_theme writes or leaves the themes root. */
    public static function themeFilePath(string $key): ?string
    {
        if (!function_exists('get_theme_root') || preg_match(self::THEME_FILE_KEY, $key) !== 1 || str_contains($key, '..')) {
            return null;
        }
        $root = realpath((string) get_theme_root());
        if ($root === false) {
            return null;
        }
        $folder = $root . '/' . strtok($key, '/');
        if (is_link($folder) || (is_dir($folder) && realpath($folder) !== $folder)) {
            return null;
        }
        $path = $root . '/' . $key;
        $dir = dirname($path);
        if (is_link($dir) || (is_dir($dir) && realpath($dir) !== $dir)) {
            return null;
        }
        return $path;
    }

    /** @param array<string,mixed>|null $prior @return true|string */
    private static function applyThemeFile(string $key, ?array $prior)
    {
        $path = self::themeFilePath($key);
        if ($path === null) {
            return 'bad_path';
        }
        if (is_link($path)) {
            return 'is_link';
        }
        $root = (string) realpath((string) get_theme_root());
        if ($prior === null) {
            if (is_file($path) && !\WPOS\Support\Files::delete($path)) {
                return 'delete_failed';
            }
            // Folders the run created and left empty (templates/, parts/, the theme folder itself).
            for ($dir = dirname($path); $dir !== $root && str_starts_with($dir, $root . '/'); $dir = dirname($dir)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes only empty folders this run created inside the theme root; part of a multi-condition guard.
                if (!is_dir($dir) || is_link($dir) || (scandir($dir) ?: ['x', 'y', 'z']) !== ['.', '..'] || !@rmdir($dir)) {
                    break;
                }
            }
            return true;
        }
        if (!array_key_exists('content', $prior)) {
            return 'prior_unreadable';
        }
        $bytes = (string) $prior['content'];
        if (!is_dir(dirname($path)) && !wp_mkdir_p(dirname($path))) {
            return 'mkdir_failed';
        }
        return file_put_contents($path, $bytes, LOCK_EX) === strlen($bytes) ? true : 'write_failed';
    }

    /** @param array<string,mixed>|null $prior @return true|string */
    private static function applyThemeSwitch(?array $prior)
    {
        $stylesheet = (string) ($prior['stylesheet'] ?? '');
        if ($stylesheet === '') {
            return 'no_prior';
        }
        if (function_exists('wp_clean_themes_cache')) {
            wp_clean_themes_cache();
        }
        $theme = wp_get_theme($stylesheet);
        if (!$theme->exists()) {
            return 'theme_missing';
        }
        if (get_option('stylesheet') !== $stylesheet) {
            switch_theme($stylesheet);
        }
        return true;
    }

    /** WordPress's theme caches after a theme file or the active theme changed (gb_theme, 01 §9). */
    public static function cleanThemeCaches(): void
    {
        if (function_exists('wp_clean_themes_cache')) {
            wp_clean_themes_cache();
        }
        if (function_exists('wp_clean_theme_json_cache')) {
            wp_clean_theme_json_cache();
        } elseif (class_exists('\\WP_Theme_JSON_Resolver')) {
            \WP_Theme_JSON_Resolver::clean_cached_data();
        }
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete('wp_get_theme_data_template_parts', 'theme_json');
            wp_cache_delete('wp_get_theme_data_custom_templates', 'theme_json');
        }
        // theme.json files are read once per request and kept by path (WP_Theme_JSON_Resolver::read_json_file,
        // $theme_json_file_cache, which clean_cached_data() leaves alone): a file written in this request would
        // still read as before.
        if (class_exists('\\WP_Theme_JSON_Resolver') && property_exists('\\WP_Theme_JSON_Resolver', 'theme_json_file_cache')) {
            try {
                $p = new \ReflectionProperty('\\WP_Theme_JSON_Resolver', 'theme_json_file_cache');
                $p->setValue(null, []);
            } catch (\Throwable $e) {
                // A WordPress without the cache: nothing to drop.
            }
        }
    }

    /** Everything needed to recreate a post that is about to be deleted. */
    public static function readFullPost(int $id): ?array
    {
        $state = self::read('post_deleted', $id);
        if ($state === null) {
            return null;
        }
        $meta = [];
        foreach ((array) get_post_meta($id) as $k => $vals) {
            if (!self::shouldCaptureMeta((string) $k)) {
                continue;
            }
            $meta[(string) $k] = array_map('strval', (array) $vals);
        }
        $terms = [];
        $post = get_post($id);
        if ($post) {
            foreach (get_object_taxonomies($post->post_type) as $tax) {
                $ids = wp_get_object_terms($id, $tax, ['fields' => 'ids']);
                if (!is_wp_error($ids) && $ids) {
                    $terms[$tax] = array_values(array_map('intval', $ids));
                }
            }
        }
        $state['meta'] = $meta;
        $state['terms'] = $terms;
        return $state;
    }

    // ----------------------------------------------------------------- hash

    /** @param array<string,mixed>|null $state */
    public static function hash(?array $state): string
    {
        return sha1($state === null ? '~absent~' : self::canonical($state));
    }

    /** @param mixed $v */
    private static function canonical($v): string
    {
        if (is_array($v)) {
            ksort($v);
            $parts = [];
            foreach ($v as $k => $x) {
                $parts[] = $k . '=' . self::canonical($x);
            }
            return '{' . implode(',', $parts) . '}';
        }
        return (string) $v;
    }

    // ---------------------------------------------------------------- apply

    /**
     * Put a captured prior state back.
     *
     * @param array<string,mixed>|null $prior null = the object did not exist before
     * @param array{links?:list<string>,undo_run?:string} $ctx ledger context (seo_engine needs the engine run ids)
     * @return true|string true on success, otherwise a reason
     */
    public static function apply(string $kind, int $id, string $key, ?array $prior, array $ctx = [])
    {
        // A ledger row recorded before the WPOS rename names the old key: write the live one.
        $key = self::currentKey($kind, $key);
        $prior = self::currentPrior($kind, $prior);
        // Known before the restore: a deleted post's type is only in $prior,
        // a created one is gone afterwards.
        $styles = self::isGlobalStylesEntry($kind, $id, $prior);

        $result = self::applyKind($kind, $id, $key, $prior, $ctx);

        if ($styles && $result === true) {
            self::afterGlobalStylesRestore();
        }

        return $result;
    }

    /** Whether a post-kind entry is the global-styles post. */
    private static function isGlobalStylesEntry(string $kind, int $id, ?array $prior): bool
    {
        if (!in_array($kind, ['post', 'post_created', 'post_deleted'], true)) {
            return false;
        }
        $type = (string) ($prior['fields']['post_type'] ?? '');
        if ($type === '' && $id > 0) {
            $type = (string) get_post_type($id);
        }

        return $type === self::GLOBAL_STYLES;
    }

    /**
     * WordPress caches the merged theme.json per request (WP_Theme_JSON_Resolver
     * statics, the non-persistent 'theme_json' cache group) and clears it only on
     * a theme switch (default-filters.php, WP 7.1.5), not when the styles post is
     * saved. Without this, the rest of a restore request — and its verification —
     * would still see the agent's styles.
     */
    private static function afterGlobalStylesRestore(): void
    {
        if (function_exists('wp_clean_theme_json_cache')) {
            wp_clean_theme_json_cache();
        } elseif (class_exists('\\WP_Theme_JSON_Resolver') && method_exists('\\WP_Theme_JSON_Resolver', 'clean_cached_data')) {
            \WP_Theme_JSON_Resolver::clean_cached_data();
        }
    }

    /**
     * @param array<string,mixed>|null $prior
     * @return true|string
     */
    private static function applyKind(string $kind, int $id, string $key, ?array $prior, array $ctx = [])
    {
        switch ($kind) {
            case 'seo_engine':
                return self::applySeoEngine($id, (array) ($ctx['links'] ?? []), (string) ($ctx['undo_run'] ?? ''));

            case 'post':
                if ($prior === null || !get_post($id)) {
                    return 'object_missing';
                }
                $fields = $prior['fields'];
                // page_template '' keeps wp_insert_post() from re-validating the stored _wp_page_template (it checks
                // only a non-empty one, which wp_update_post() merges in from get_post( ARRAY_A )): a page on a draft
                // custom template (gb_site, EVAL2) failed its restore with "Invalid page template". The template meta
                // is its own ledger entry.
                $res = wp_update_post(wp_slash(['ID' => $id, 'edit_date' => true] + $fields + ['page_template' => '']), true);
                if (is_wp_error($res)) {
                    return $res->get_error_message();
                }
                if (($fields['post_status'] ?? '') !== 'trash') {
                    delete_post_meta($id, '_wp_trash_meta_status');
                    delete_post_meta($id, '_wp_trash_meta_time');
                }
                return true;

            case self::ELEMENTOR_AUTOSAVE:
            case self::BLOCK_AUTOSAVE:
                return self::applyElementorAutosave($id, (int) $key, $prior, $kind);

            case 'post_created':
                // Prior = it did not exist. Removing it permanently is the undo of a create.
                if (!get_post($id)) {
                    return true;
                }
                return wp_delete_post($id, true) ? true : 'delete_failed';

            case 'post_deleted':
                if ($prior === null) {
                    return 'no_prior';
                }
                if (get_post($id)) {
                    return 'id_in_use';
                }
                $fields = $prior['fields'] + ['import_id' => $id];
                $new = wp_insert_post(wp_slash($fields), true);
                if (is_wp_error($new)) {
                    return $new->get_error_message();
                }
                foreach ((array) ($prior['meta'] ?? []) as $k => $vals) {
                    foreach ((array) $vals as $raw) {
                        add_post_meta((int) $new, (string) $k, wp_slash(maybe_unserialize($raw)));
                    }
                }
                foreach ((array) ($prior['terms'] ?? []) as $tax => $ids) {
                    wp_set_object_terms((int) $new, array_map('intval', (array) $ids), (string) $tax, false);
                }
                return (int) $new === $id ? true : 'recreated_with_different_id';

            case 'meta':
                delete_post_meta($id, $key);
                if ($prior !== null) {
                    foreach ((array) $prior['values'] as $raw) {
                        add_post_meta($id, $key, wp_slash(maybe_unserialize($raw)));
                    }
                }
                clean_post_cache($id);
                return true;

            case self::THEME_FILE:
            case self::THEME_SWITCH:
                // Recorded in the restore's own run first, so restoring the restore puts it back (redo).
                if (class_exists(UndoRecorder::class)) {
                    UndoRecorder::capture($kind, $id, $key, self::read($kind, $id, $key), ($kind === self::THEME_FILE ? 'theme file ' . $key : 'active theme'));
                }
                $res = $kind === self::THEME_FILE ? self::applyThemeFile($key, $prior) : self::applyThemeSwitch($prior);
                self::cleanThemeCaches();
                return $res;

            case self::FONT_FILE:
                $path = self::fontFilePath($key);
                if ($path === null) {
                    return 'bad_path';
                }
                if ($prior === null) {
                    if (is_file($path)) {
                        wp_delete_file($path);
                    }
                    return true;
                }
                $bytes = base64_decode((string) ($prior['b64'] ?? ''), true);
                if ($bytes === false) {
                    return 'prior_unreadable';
                }
                if (!is_dir(dirname($path))) {
                    wp_mkdir_p(dirname($path));
                }
                return file_put_contents($path, $bytes) === strlen($bytes) ? true : 'write_failed';

            case 'option':
                if ($prior === null) {
                    delete_option($key);
                    return true;
                }
                // Saved counts as restored even when a listener threw afterwards (Elementor's kit sync).
                $write = \WPOS\Core\OptionWrite::update($key, maybe_unserialize($prior['v']));
                return $write['saved'] ? true : 'exception: ' . substr((string) $write['error'], 0, 120);

            case 'terms':
                if ($prior === null) {
                    return 'no_prior';
                }
                if (!get_post($id)) {
                    // The post is gone: a template override the run created and this restore deleted
                    // (its terms were set while it was inserted). Re-assigning terms would leave orphan
                    // relationships, so an empty prior is already restored; anything else cannot be.
                    return ((array) ($prior['ids'] ?? [])) === [] ? true : 'object_missing';
                }
                $r = wp_set_object_terms($id, array_map('intval', $prior['ids']), $key, false);
                return is_wp_error($r) ? $r->get_error_message() : true;

            case 'term':
                if ($prior === null) {
                    return 'no_prior';
                }
                $r = wp_update_term($id, $key, $prior['fields']);
                return is_wp_error($r) ? $r->get_error_message() : true;

            case 'row':
                [$table, $where] = self::decodeRowKey($key);
                if ($table === '' || !self::rowTableAllowed($table)) {
                    return 'table_not_allowed';
                }
                global $wpdb;
                if ($prior === null) {
                    $res = $wpdb->delete($table, $where) === false ? 'delete_failed' : true;
                    self::afterRowRestore($table, $where);
                    return $res;
                }
                $row = $prior['row'];
                unset($row['id']);
                // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is validated to [A-Za-z0-9_] by decodeRowKey(); column names are stripped to [A-Za-z0-9_]; all values go through prepare().
                $exists = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM `{$table}` WHERE " . implode(' AND ', array_map(
                        static fn ($c) => '`' . preg_replace('/[^A-Za-z0-9_]/', '', (string) $c) . '` = %s',
                        array_keys($where)
                    )),
                    ...array_map('strval', array_values($where))
                ));
                // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
                $res = $exists ? $wpdb->update($table, $row, $where) : $wpdb->insert($table, $row + $where);
                self::afterRowRestore($table, $where);
                return $res === false ? 'write_failed' : true;
        }
        return 'unknown_kind';
    }

    /**
     * Put an Elementor draft (or a block draft, $kind BLOCK_AUTOSAVE: same rules, its own meta set) back:
     * delete it when the run created it, rewrite it in place
     * when the run changed it, recreate it (same author, content and meta) when the run
     * deleted it (a publish promotes and deletes it, publish-document-ability.php:131-141;
     * a page-settings save deletes wp_get_post_autosave(), core/settings/page/manager.php:133,
     * both Elementor 4.3.5).
     * A draft that was stale before the run (prior DRAFT_DATES, live false) is given back
     * stale, with its recorded modified date; any other is dated after its parent
     * (keepAutosaveCurrent). A recreated draft recorded with its dates (el_discard records
     * them, Publish::discard) also gets its creation date back.
     *
     * Revision meta is written with *_metadata(): update/add/delete_post_meta() redirect a
     * revision to its parent (Elementor does the same, includes/db.php:380).
     *
     * @param array<string,mixed>|null $prior
     * @return true|string
     */
    private static function applyElementorAutosave(int $parent, int $author, ?array $prior, string $kind = self::ELEMENTOR_AUTOSAVE)
    {
        $cur = self::findAutosave($parent, $author);
        if ($prior === null) {
            if ($cur === null) {
                return true;
            }
            return wp_delete_post_revision($cur->ID) ? true : 'delete_failed';
        }
        if (!get_post($parent)) {
            return 'object_missing';
        }
        $f = (array) ($prior['fields'] ?? []);
        $fields = [
            'post_title'   => (string) ($f['post_title'] ?? ''),
            'post_content' => (string) ($f['post_content'] ?? ''),
            'post_excerpt' => (string) ($f['post_excerpt'] ?? ''),
        ];
        if ($cur !== null) {
            $aid = wp_update_post(wp_slash(['ID' => $cur->ID] + $fields), true);
        } else {
            // The row WordPress writes for an autosave (_wp_post_revision_data with $autosave).
            $aid = wp_insert_post(wp_slash($fields + [
                'post_type'   => 'revision',
                'post_status' => 'inherit',
                'post_parent' => $parent,
                'post_name'   => $parent . '-autosave-v1',
                'post_author' => $author,
            ]), true);
        }
        if (is_wp_error($aid)) {
            return $aid->get_error_message();
        }
        $aid = (int) $aid;
        if ($aid < 1) {
            return 'write_failed';
        }
        $meta = (array) ($prior['meta'] ?? []);
        foreach (array_keys((array) get_post_meta($aid)) as $mk) {
            if (self::autosaveMetaOf($kind, (string) $mk) && !isset($meta[$mk])) {
                delete_metadata('post', $aid, (string) $mk);
            }
        }
        foreach ($meta as $mk => $vals) {
            delete_metadata('post', $aid, (string) $mk);
            foreach ((array) $vals as $raw) {
                add_metadata('post', $aid, (string) $mk, wp_slash(maybe_unserialize($raw)));
            }
        }
        $dates = $prior[self::DRAFT_DATES] ?? null;
        if ($cur === null && is_array($dates) && (string) ($dates['post_date_gmt'] ?? '') !== '') {
            // A recreated draft keeps the creation date it was recorded with (wp_insert_post
            // dates the new row now); its modified date is set below.
            global $wpdb;
            $wpdb->update($wpdb->posts, [
                'post_date'     => (string) ($dates['post_date'] ?? get_date_from_gmt((string) $dates['post_date_gmt'])),
                'post_date_gmt' => (string) $dates['post_date_gmt'],
            ], ['ID' => $aid]);
        }
        clean_post_cache($aid);
        if (self::wasStaleDraft($prior)) {
            self::keepAutosaveStale($parent, $author, (string) ($prior[self::DRAFT_DATES]['post_modified_gmt'] ?? ''));
        } else {
            self::keepAutosaveCurrent($parent, $author);
        }
        return true;
    }

    /**
     * Undo SEO-engine writes by rolling back the engine runs the ledger linked to
     * this entry, newest first. The compensating (rollback) run is captured and
     * linked in the restore's own run so the restore can itself be restored.
     *
     * @param list<string> $links engine run ids, oldest first
     * @return true|string
     */
    private static function applySeoEngine(int $postId, array $links, string $undoRun): bool|string
    {
        if ($links === []) {
            return 'no_engine_run_linked';
        }
        $driver = self::seoDriver();
        if (UndoRecorder::active()) {
            UndoRecorder::captureSeoEngine($postId);
        }
        foreach (array_reverse(array_values($links)) as $engineRun) {
            $res = $driver->rollback((string) $engineRun, 'undo ' . $undoRun);
            if (!$res['ok']) {
                return 'seo_rollback_failed: ' . substr((string) $res['error'], 0, 100);
            }
            if (!empty($res['rollback_run_id'])) {
                UndoRecorder::linkSeoRun($postId, (string) $res['rollback_run_id']);
            }
        }
        return true;
    }

    /** A restored widget row must not be shadowed by the widget caches. @param array<string,mixed> $where */
    private static function afterRowRestore(string $table, array $where): void
    {
        try {
            global $wpdb;
            if ($table === ($wpdb->prefix ?? '') . 'aioseo_posts' && isset($where['post_id'])) {
                // AIOSEO caches the per-post row; drop it so the next read sees the restored row.
                wp_cache_delete((int) $where['post_id'], 'aioseo_posts');
                clean_post_cache((int) $where['post_id']);
            }
            if (class_exists(\WPOS\Database\Schema::class) && $table === \WPOS\Database\Schema::widgetsTable()
                && class_exists(\WPOS\Database\WidgetRepository::class)) {
                $repo = new \WPOS\Database\WidgetRepository();
                $repo->forgetInMemory();
                $repo->clearCache();
                do_action('wpos_widget_updated', (int) ($where['id'] ?? 0));
            }
        } catch (\Throwable $e) {
            \error_log('[wpos] undo widget cache clear failed: ' . $e->getMessage());
        }
    }

    // ------------------------------------------------- pre-rename ledger rows

    /**
     * The name a recorded key has today. Ledger rows written before the WPOS
     * rename (RenameMigration) name the pre-rename option, post meta key or
     * table (the RENAME-MAP.md naming rule). The migration
     * moved that data to the new name, so a restore must read and write the
     * new one; the old name would bring back an orphan nothing reads. Mapped
     * with the migration's own rule (RenameMigration::mapName / mapCore), the
     * rule that produced RenameMap. Names that are not pre-rename come back
     * unchanged, so the call is idempotent.
     */
    public static function currentKey(string $kind, string $key): string
    {
        if ($key === '') {
            return $key;
        }
        switch ($kind) {
            case 'option':
                return \WPOS\Core\RenameMigration::mapName($key) ?? $key;
            case 'meta':
                return \WPOS\Core\RenameMigration::mapName($key, '') ?? $key;
            case 'row':
                $pos = strpos($key, '|');
                if ($pos === false) {
                    return $key;
                }
                $table = substr($key, 0, $pos);
                $new = self::currentTable($table);
                return $new === $table ? $key : $new . substr($key, $pos);
        }
        return $key;
    }

    /** The table a pre-rename table name (site table prefix included) was moved to (RenameMigration::renameTables). */
    public static function currentTable(string $table): string
    {
        global $wpdb;
        $prefix = is_object($wpdb) ? (string) ($wpdb->prefix ?? '') : '';
        if ($prefix !== '' && strpos($table, $prefix) !== 0) {
            return $table;
        }
        $stem = \WPOS\Core\RenameMigration::mapCore(substr($table, strlen($prefix)));
        return $stem === null ? $table : $prefix . $stem;
    }

    /**
     * A recorded prior state with pre-rename keys inside it renamed: the post
     * meta of a deleted post (readFullPost) is keyed by meta key. When both the
     * old and the new key are present, the new one wins (the migration's
     * collision rule).
     *
     * @param array<string,mixed>|null $prior
     * @return array<string,mixed>|null
     */
    public static function currentPrior(string $kind, ?array $prior): ?array
    {
        if ($prior === null || !is_array($prior['meta'] ?? null) || $kind !== 'post_deleted') {
            return $prior;
        }
        $meta = [];
        foreach ($prior['meta'] as $k => $vals) {
            $new = self::currentKey('meta', (string) $k);
            if ($new !== (string) $k && array_key_exists($new, $prior['meta'])) {
                continue;
            }
            $meta[$new] = $vals;
        }
        $prior['meta'] = $meta;
        return $prior;
    }

    // ------------------------------------------------------------- row keys

    /** @param array<string,scalar> $where */
    public static function encodeRowKey(string $table, array $where): string
    {
        ksort($where);
        return $table . '|' . wp_json_encode($where);
    }

    /** @return array{0:string,1:array<string,mixed>} */
    public static function decodeRowKey(string $key): array
    {
        $pos = strpos($key, '|');
        if ($pos === false) {
            return ['', []];
        }
        $table = substr($key, 0, $pos);
        $where = json_decode(substr($key, $pos + 1), true);
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table) || !is_array($where)) {
            return ['', []];
        }
        return [$table, $where];
    }

    /** Only plugin-owned tables, never core's users/options tables. */
    public static function rowTableAllowed(string $table): bool
    {
        global $wpdb;
        // AIOSEO's per-post table: the incumbent backfill writes it through AIOSEO's model, and a revert must put the row back.
        $aioseo = ($wpdb->prefix ?? '') . 'aioseo_posts';
        $allowed = apply_filters('wpos_undo_row_tables', [\WPOS\Database\Schema::seoMetadataTable(), \WPOS\Database\Schema::widgetsTable(), $aioseo]);
        return in_array($table, (array) $allowed, true);
    }
}
