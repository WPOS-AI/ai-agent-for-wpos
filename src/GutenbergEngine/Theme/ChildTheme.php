<?php
/**
 * gb_theme (spec/gutenberg-engine 01 §9, 03 §14): block-theme customisations as real theme files, written only
 * into a child theme WPOS created (style.css header "WPOS Child Theme"), never into the parent or a vendor theme.
 *
 * Actions:
 *  - status: the active theme, whether it is a block theme and a WPOS child, the filesystem (method, writable,
 *    DISALLOW_FILE_EDIT / DISALLOW_FILE_MODS), the database customisations (published wp_template /
 *    wp_template_part posts of the active stylesheet, the wp_global_styles user layer) with a summary against the
 *    file, and what is pending (override drafts, autosaves, a staged kit). Never refuses (classic: empty lists).
 *  - create_child: a child theme of the active block theme in wp-content/themes/<slug> (default "<parent>-child"):
 *    style.css (Template: <parent>, the owner header), theme.json (the parent's schema version, raised to the user
 *    layer's when that is newer: ThemeJson::targetVersion), and the
 *    customisations that make the site look as it does today, as files. WordPress keys template overrides and
 *    the global-styles post by stylesheet (wp_theme term), so without this the child would lose them. No PHP.
 *    An existing folder is refused unless it is a WPOS child of the same parent (then its files are refreshed).
 *    activate:true switches to it (undoable, ledger kind theme_switch) and compares the look before and after
 *    (LookCheck).
 *  - save: the active WPOS child's database customisations written to its files, then the database copies
 *    removed (wp_delete_post, recorded by the ledger's post hooks) and the user layer reduced to what a theme
 *    file cannot hold, so the files are the source of truth. The look is compared before and after.
 * Pending work (01 §5 drafts, the staged kit) is refused with gb_theme_pending unless skip_pending: create_child
 * then carries the live versions and leaves the drafts with the parent; save leaves those documents (and a
 * staged kit's layer) in the database.
 * Synced patterns, navigation menus and Font Library fonts are content and stay in the database (kept_in_db).
 *
 * Refusals, in order: gb_theme_classic; gb_theme_not_owned / gb_invalid_input (which theme); admin scope
 * (gb_forbidden); gb_theme_file_edit_disabled; capabilities edit_themes (+ switch_themes to activate,
 * gb_forbidden); gb_theme_fs_unavailable (method not "direct" or the themes folder not writable); gb_theme_exists;
 * gb_theme_pending. Files: Theme\Files (path rules, size, undo). Caches: UndoState::cleanThemeCaches after writes.
 *
 * Owner: GB-THEME. Spec: 01 §9.
 *
 * @package WPOS\GutenbergEngine\Theme
 */

namespace WPOS\GutenbergEngine\Theme;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\EngineError;
use WPOS\GutenbergEngine\Kit\SectionStyles;
use WPOS\GutenbergEngine\Kit\Staging;
use WPOS\GutenbergEngine\Result;
use WPOS\SiteMcp\AccessTokens;
use WPOS\SiteMcp\RequestContext;
use WPOS\Undo\UndoRecorder;
use WPOS\Undo\UndoState;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class ChildTheme
{
    public const ACTIONS = ['status', 'create_child', 'save'];

    /** Test seam for the file-edit constants: names a constant to treat as set, only when none is (never lifts one). */
    public const FILTER_FILE_EDIT = 'wpos_gb_theme_disallowed';

    /** Content kinds that stay in the database whatever is saved (01 §9.4). */
    public const CONTENT_IN_DB = [
        ['what' => 'synced patterns (wp_block)', 'reason' => 'content, shared across themes'],
        ['what' => 'navigation menus (wp_navigation)', 'reason' => 'content, shared across themes'],
        ['what' => 'Font Library fonts', 'reason' => 'content: their posts, files and activation in the user style layer'],
    ];

    /** Posts read per query (themePosts pages, autosave lookups). */
    private const PAGE = 100;

    private ?Files $files = null;

    public function __construct(private readonly LookCheck $look = new LookCheck())
    {
    }

    /** Registers the owner header (extra_theme_headers), so WP_Theme::get() reads it too. */
    public static function register(): void
    {
        add_filter('extra_theme_headers', static function ($headers) {
            $headers = is_array($headers) ? $headers : [];
            if (!in_array(Files::OWNER_HEADER, $headers, true)) {
                $headers[] = Files::OWNER_HEADER;
            }
            return $headers;
        });
    }

    /**
     * @param array<string,mixed> $in the parsed gb_theme input
     * @return array<string,mixed>
     */
    public function run(array $in): array
    {
        return match ((string) $in['action']) {
            'status' => $this->status(),
            'create_child' => $this->createChild($in),
            'save' => $this->save($in),
            default => throw EngineError::invalidInput('unknown action'),
        };
    }

    // -----------------------------------------------------------------
    // status
    // -----------------------------------------------------------------

    /** @return array<string,mixed> */
    public function status(): array
    {
        if (!current_user_can('edit_theme_options')) {
            throw new EngineError(ErrorCodes::GB_FORBIDDEN, ['doc' => 'theme', 'capability' => 'edit_theme_options']);
        }
        $stylesheet = get_stylesheet();
        $out = [
            'action' => 'status',
            'outcome' => 'report',
            'theme' => $this->themeInfo(true),
            'filesystem' => $this->filesystem(),
            'customizations' => [],
            'pending' => [],
            'kept_in_db' => self::CONTENT_IN_DB,
            'warnings' => [],
        ];
        if (!wp_is_block_theme()) {
            return $out;
        }
        $published = $this->themePosts($stylesheet, ['publish']);
        $pending = $this->pending($stylesheet, $published);
        $pendingItems = array_flip(array_column($pending, 'item'));
        foreach ($this->overrides($stylesheet, $published) as $o) {
            $file = _get_block_template_file($o['type'], $o['slug']);
            $fileContent = is_array($file) && is_file((string) $file['path']) ? (string) file_get_contents((string) $file['path']) : null;
            $row = [
                'what' => $o['kind'],
                'doc' => $o['doc'],
                'slug' => $o['slug'],
                'title' => $o['title'],
                'has_file' => $fileContent !== null,
                'pending' => isset($pendingItems[$o['doc']]),
                'summary' => self::summary($o['content'], $fileContent),
            ];
            if ($o['area'] !== null) {
                $row['area'] = $o['area'];
            }
            $out['customizations'][] = $row;
        }
        $layer = $this->userLayer($stylesheet);
        if (self::hasData($layer['data'])) {
            $split = ThemeJson::split($layer['data'], $this->themeSettings(), self::presetPaths());
            $out['customizations'][] = [
                'what' => 'global_styles',
                'doc' => 'kit',
                'has_file' => is_file(get_stylesheet_directory() . '/theme.json') || is_file(get_template_directory() . '/theme.json'),
                'pending' => isset($pendingItems['kit']),
                'summary' => ['paths' => $split['paths'], 'to_file' => ThemeJson::paths($split['file']), 'stays_in_db' => array_column($split['kept'], 'what')],
            ];
        }
        $out['pending'] = $pending;
        return $out;
    }

    // -----------------------------------------------------------------
    // create_child
    // -----------------------------------------------------------------

    /** @return array<string,mixed> */
    public function createChild(array $in): array
    {
        $parent = wp_get_theme();
        $ps = get_stylesheet();
        $this->requireBlockTheme($ps);
        if ($ps !== get_template()) {
            if ($this->isWposChild($ps)) {
                throw EngineError::invalidInput('the active theme is already a WPOS child theme; use action "save" to write its customisations', ['theme' => $ps, 'reason' => 'already_child']);
            }
            throw new EngineError(ErrorCodes::GB_THEME_NOT_OWNED, ['theme' => $ps, 'reason' => 'it is a child theme of ' . get_template() . ', and WordPress has no child themes of child themes']);
        }
        $activate = !empty($in['activate']);
        $this->guards($activate);

        $slug = isset($in['slug']) ? (string) $in['slug'] : self::defaultSlug($ps);
        if ($slug === $ps || $slug === get_template()) {
            throw EngineError::invalidInput('the child theme needs its own folder, not the parent\'s', ['slug' => $slug]);
        }
        $name = self::cleanName(isset($in['name']) ? (string) $in['name'] : $parent->get('Name') . ' Child');
        $files = $this->files();
        $folder = $files->folder($slug);
        if ($folder['exists']) {
            $reason = $folder['link'] ? 'is a link' : (!$folder['wpos'] ? 'was not made by WPOS' : ($folder['template'] !== $ps ? 'is a WPOS child theme of ' . $folder['template'] : ''));
            if ($reason !== '') {
                throw new EngineError(ErrorCodes::GB_THEME_EXISTS, ['slug' => $slug, 'reason' => $reason]);
            }
        }
        $created = !$folder['exists'];

        $published = $this->themePosts($ps, ['publish']);
        $pending = $this->pending($ps, $published);
        if ($pending !== [] && empty($in['skip_pending'])) {
            throw self::pendingError($pending);
        }

        $warnings = [];
        $skipped = [];
        $kept = self::CONTENT_IN_DB;
        foreach ($pending as $p) {
            $skipped[] = ['item' => $p['item'], 'reason' => 'pending (' . $p['reason'] . '): stays with ' . $ps . '; the live version is carried'];
        }

        // The files: style.css, theme.json, templates and parts.
        $folders = $created ? ['wp_template' => 'templates', 'wp_template_part' => 'parts'] : get_block_theme_folders($slug);
        $plan = [];
        if ($created || $files->current($slug, 'style.css') === null) {
            $plan['style.css'] = ['content' => self::styleCss($name, $ps, $parent, $slug), 'from' => 'new'];
        }
        $overrides = $this->overrides($ps, $published);
        $newTemplates = [];
        $newParts = [];
        foreach ($overrides as $o) {
            if (preg_match(Files::FILE_SLUG_PATTERN, $o['slug']) !== 1) {
                $skipped[] = ['item' => $o['doc'], 'reason' => 'its slug cannot be a file name; it stays in the database of ' . $ps];
                continue;
            }
            $plan[$folders[$o['type']] . '/' . $o['slug'] . '.html'] = ['content' => self::withoutThemeAttribute($o['content'], [$ps, $slug]), 'from' => $o['doc']];
            $this->listEntry($o, $newTemplates, $newParts);
        }
        $layer = $this->userLayer($ps);
        $parentJson = $this->themeJsonFile(get_template_directory());
        $empty = $layer['empty'];
        $base = $created ? null : $this->themeJsonFile($files->root() . '/' . $slug, $empty);
        $json = $base ?? ['$schema' => 'https://schemas.wp.org/trunk/theme.json', 'version' => self::version($parentJson)];
        // One version for the file and the layer merged into it (01 §9.4): the older document is migrated up.
        $version = ThemeJson::targetVersion(self::version($json), self::hasData($layer['data']) ? self::version($layer['data']) : 0, \WP_Theme_JSON::LATEST_SCHEMA);
        $json = self::atVersion($json, $version, 'theme');
        $split = ThemeJson::split(self::atVersion($layer['data'], $version, 'custom'), $this->themeSettings(), self::presetPaths());
        $json = ThemeJson::merge($json, $split['file']);
        $json = $this->withLists($json, $parentJson, $newTemplates, $newParts);
        $plan['theme.json'] = ['content' => ThemeJson::encode($json, $empty), 'from' => $layer['post_id'] ? 'kit' : 'new'];
        foreach ($split['kept'] as $k) {
            $kept[] = $k;
            $warnings[] = Result::blockWarning(ErrorCodes::GB_THEME_KEPT_IN_DB, ['what' => $k['what'], 'reason' => $k['reason']]);
        }

        $out = [
            'action' => 'create_child',
            'outcome' => 'saved',
            'theme' => $this->themeInfo(false),
            'child' => ['stylesheet' => $slug, 'name' => $name, 'path' => 'themes/' . $slug, 'created' => $created, 'activated' => false],
            'files' => [],
            'kept_in_db' => $kept,
            'skipped' => $skipped,
            'warnings' => $warnings,
        ];

        if (!empty($in['dry_run'])) {
            foreach ($plan as $rel => $f) {
                $out['files'][] = ['path' => $rel, 'action' => $files->plan($slug, $rel, $f['content']), 'bytes' => strlen($f['content']), 'from' => $f['from']];
            }
            $out['outcome'] = 'dry_run';
            return $out;
        }

        // Paths and sizes are checked for every file before the first one is written.
        foreach ($plan as $rel => $f) {
            $files->plan($slug, $rel, $f['content']);
        }
        $templateSlugs = array_column(array_filter($overrides, static fn ($o) => $o['type'] === 'wp_template'), 'slug');
        $partSlugs = array_column(array_filter($overrides, static fn ($o) => $o['type'] === 'wp_template_part'), 'slug');
        $before = $activate ? $this->look->snapshot($templateSlugs, $partSlugs) : null;

        foreach ($plan as $rel => $f) {
            $out['files'][] = ['path' => $rel, 'action' => $files->write($slug, $rel, $f['content']), 'bytes' => strlen($f['content']), 'from' => $f['from']];
        }
        UndoState::cleanThemeCaches();

        // What a theme file cannot hold goes to the child's own user layer and Customizer settings (database).
        if ($split['residual'] !== []) {
            $this->writeUserLayer($slug, $split['residual'], self::version($json), true);
        }
        $this->carryCustomizer($ps, $slug, $out['kept_in_db']);

        if ($activate) {
            $theme = wp_get_theme($slug);
            if (!$theme->exists() || $theme->errors()) {
                throw new EngineError(ErrorCodes::GB_INTERNAL, ['reason' => 'the child theme is not valid: ' . ($theme->errors() ? $theme->errors()->get_error_message() : 'not found')]);
            }
            if (class_exists(UndoRecorder::class) && UndoRecorder::currentRunId() !== null) {
                UndoRecorder::capture(UndoState::THEME_SWITCH, 0, '', UndoState::read(UndoState::THEME_SWITCH, 0, ''), 'active theme');
            }
            switch_theme($slug);
            UndoState::cleanThemeCaches();
            $out['child']['activated'] = true;
            $out['theme'] = $this->themeInfo(false);
            $out['verify'] = LookCheck::compare((array) $before, $this->look->snapshot($templateSlugs, $partSlugs));
            if (!$out['verify']['same']) {
                $out['warnings'][] = self::lookWarning($out['verify']);
            }
        }
        return $out + self::undo();
    }

    // -----------------------------------------------------------------
    // save
    // -----------------------------------------------------------------

    /** @return array<string,mixed> */
    public function save(array $in): array
    {
        $ss = get_stylesheet();
        $this->requireBlockTheme($ss);
        if (!$this->isWposChild($ss)) {
            $reason = $ss === get_template()
                ? 'it is a parent theme; create a WPOS child theme of it and activate that'
                : 'it is a child theme WPOS did not create';
            throw new EngineError(ErrorCodes::GB_THEME_NOT_OWNED, ['theme' => $ss, 'reason' => $reason]);
        }
        $this->guards(false);
        $files = $this->files();

        $published = $this->themePosts($ss, ['publish']);
        $pending = $this->pending($ss, $published);
        if ($pending !== [] && empty($in['skip_pending'])) {
            throw self::pendingError($pending);
        }
        $pendingItems = array_flip(array_column($pending, 'item'));
        $skipped = [];
        foreach ($pending as $p) {
            $skipped[] = ['item' => $p['item'], 'reason' => 'pending (' . $p['reason'] . '): left in the database'];
        }
        $warnings = [];
        $kept = self::CONTENT_IN_DB;

        $folders = get_block_theme_folders($ss);
        $plan = [];
        $delete = [];
        $newTemplates = [];
        $newParts = [];
        $overrides = $this->overrides($ss, $published);
        foreach ($overrides as $o) {
            if (isset($pendingItems[$o['doc']])) {
                continue;
            }
            if (preg_match(Files::FILE_SLUG_PATTERN, $o['slug']) !== 1) {
                $skipped[] = ['item' => $o['doc'], 'reason' => 'its slug cannot be a file name; it stays in the database'];
                continue;
            }
            $rel = $folders[$o['type']] . '/' . $o['slug'] . '.html';
            $plan[$rel] = ['content' => self::withoutThemeAttribute($o['content'], [$ss, get_template()]), 'from' => $o['doc']];
            $delete[$rel] = $o;
            $this->listEntry($o, $newTemplates, $newParts);
        }

        $layer = $this->userLayer($ss);
        $parentJson = $this->themeJsonFile(get_template_directory());
        $empty = $layer['empty'];
        $json = $this->themeJsonFile(get_stylesheet_directory(), $empty) ?? ['version' => self::version($parentJson)];
        $split = ['file' => [], 'residual' => [], 'kept' => []];
        $version = self::version($json);
        if (self::hasData($layer['data']) && !isset($pendingItems['kit'])) {
            // One version for the file and the layer merged into it (01 §9.4): the older document is migrated up.
            $version = ThemeJson::targetVersion($version, self::version($layer['data']), \WP_Theme_JSON::LATEST_SCHEMA);
            $split = ThemeJson::split(self::atVersion($layer['data'], $version, 'custom'), $this->themeSettings(), self::presetPaths());
        }
        // Only a layer with something a file can hold moves; what is left (fonts, ...) stays as it is.
        $moveLayer = $split['file'] !== [];
        if ($moveLayer) {
            $json = ThemeJson::merge(self::atVersion($json, $version, 'theme'), $split['file']);
            foreach ($split['kept'] as $k) {
                $kept[] = $k;
                $warnings[] = Result::blockWarning(ErrorCodes::GB_THEME_KEPT_IN_DB, ['what' => $k['what'], 'reason' => $k['reason']]);
            }
        }
        $json = $this->withLists($json, $parentJson, $newTemplates, $newParts);
        if ($moveLayer || $newTemplates !== [] || $newParts !== []) {
            $plan['theme.json'] = ['content' => ThemeJson::encode($json, $empty), 'from' => $moveLayer ? 'kit' : 'lists'];
        }

        $out = [
            'action' => 'save',
            'outcome' => 'saved',
            'theme' => $this->themeInfo(false),
            'files' => [],
            'removed' => [],
            'kept_in_db' => $kept,
            'skipped' => $skipped,
            'warnings' => $warnings,
        ];
        if ($plan === []) {
            $out['outcome'] = 'noop';
            return $out;
        }
        if (!empty($in['dry_run'])) {
            foreach ($plan as $rel => $f) {
                $out['files'][] = ['path' => $rel, 'action' => $files->plan($ss, $rel, $f['content']), 'bytes' => strlen($f['content']), 'from' => $f['from']];
            }
            $out['removed'] = array_values(array_map(static fn ($o) => $o['doc'], $delete));
            $out['outcome'] = 'dry_run';
            return $out;
        }

        foreach ($plan as $rel => $f) {
            $files->plan($ss, $rel, $f['content']);
        }
        $templateSlugs = array_column(array_filter($overrides, static fn ($o) => $o['type'] === 'wp_template'), 'slug');
        $partSlugs = array_column(array_filter($overrides, static fn ($o) => $o['type'] === 'wp_template_part'), 'slug');
        $before = $this->look->snapshot($templateSlugs, $partSlugs);

        foreach ($plan as $rel => $f) {
            $out['files'][] = ['path' => $rel, 'action' => $files->write($ss, $rel, $f['content']), 'bytes' => strlen($f['content']), 'from' => $f['from']];
        }
        UndoState::cleanThemeCaches();
        // The files are the source of truth now: the database copies go (wp_delete_post records post_deleted).
        foreach ($delete as $o) {
            wp_delete_post($o['post_id'], true);
            clean_post_cache($o['post_id']);
            if (!get_post($o['post_id'])) {
                $out['removed'][] = $o['doc'];
            }
        }
        if ($moveLayer) {
            $this->writeUserLayer($ss, $split['residual'], self::version($json), false);
            $out['removed'][] = 'kit';
        }
        UndoState::cleanThemeCaches();
        $out['verify'] = LookCheck::compare($before, $this->look->snapshot($templateSlugs, $partSlugs));
        if (!$out['verify']['same']) {
            $out['warnings'][] = self::lookWarning($out['verify']);
        }
        return $out + self::undo();
    }

    // -----------------------------------------------------------------
    // Guards
    // -----------------------------------------------------------------

    private function requireBlockTheme(string $stylesheet): void
    {
        if (!wp_is_block_theme()) {
            throw new EngineError(ErrorCodes::GB_THEME_CLASSIC, ['theme' => $stylesheet]);
        }
    }

    /** Scope, file-edit constants, capabilities, filesystem (class doc order). */
    private function guards(bool $activate): void
    {
        if (class_exists(RequestContext::class) && RequestContext::isSet()) {
            $held = RequestContext::scope();
            if (!AccessTokens::scopeAllows($held, AccessTokens::SCOPE_ADMIN)) {
                throw EngineError::make(
                    ErrorCodes::GB_FORBIDDEN,
                    ['doc' => 'theme', 'reason' => 'scope', 'needed' => AccessTokens::SCOPE_ADMIN, 'held' => $held],
                    sprintf('This token has "%s" scope, but writing theme files needs "admin".', $held)
                );
            }
        }
        $constant = self::disallowedBy();
        if ($constant !== null) {
            throw new EngineError(ErrorCodes::GB_THEME_FILE_EDIT_DISABLED, ['constant' => $constant]);
        }
        foreach (array_merge(['edit_themes'], $activate ? ['switch_themes'] : []) as $cap) {
            if (!current_user_can($cap)) {
                throw new EngineError(ErrorCodes::GB_FORBIDDEN, ['doc' => 'theme', 'capability' => $cap]);
            }
        }
        $fs = $this->filesystem();
        if (!$fs['can_write']) {
            throw new EngineError(ErrorCodes::GB_THEME_FS_UNAVAILABLE, ['reason' => (string) $fs['reason'], 'method' => $fs['method']]);
        }
    }

    /** DISALLOW_FILE_MODS or DISALLOW_FILE_EDIT when set (MODS first: it implies EDIT), else the test seam's name. */
    public static function disallowedBy(): ?string
    {
        foreach (['DISALLOW_FILE_MODS', 'DISALLOW_FILE_EDIT'] as $c) {
            if (defined($c) && constant($c)) {
                return $c;
            }
        }
        $seam = apply_filters(self::FILTER_FILE_EDIT, null);
        return in_array($seam, ['DISALLOW_FILE_MODS', 'DISALLOW_FILE_EDIT'], true) ? $seam : null;
    }

    /** @return array{method:string,writable:bool,file_edit:bool,file_mods:bool,can_write:bool,reason:?string} */
    public function filesystem(): array
    {
        if (!function_exists('get_filesystem_method')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        $root = (string) get_theme_root();
        $disallowed = self::disallowedBy();
        $method = (string) get_filesystem_method([], $root, true);
        $writable = is_dir($root) && wp_is_writable($root);
        $reason = null;
        if ($disallowed !== null) {
            $reason = $disallowed . ' is set';
        } elseif ($method !== 'direct') {
            $reason = 'filesystem method is "' . $method . '", not "direct" (WordPress would need FTP/SSH credentials)';
        } elseif (!$writable) {
            $reason = 'wp-content/themes is not writable by the web server';
        }
        return [
            'method' => $method,
            'writable' => $writable,
            'file_edit' => !in_array($disallowed, ['DISALLOW_FILE_EDIT', 'DISALLOW_FILE_MODS'], true),
            'file_mods' => $disallowed !== 'DISALLOW_FILE_MODS',
            'can_write' => $reason === null,
            'reason' => $reason,
        ];
    }

    // -----------------------------------------------------------------
    // Reading the site
    // -----------------------------------------------------------------

    /** @return array<string,mixed> */
    private function themeInfo(bool $children): array
    {
        $theme = wp_get_theme();
        $ss = get_stylesheet();
        $out = [
            'stylesheet' => $ss,
            'name' => (string) $theme->get('Name'),
            'template' => get_template(),
            'child_theme' => $ss !== get_template(),
            'block_theme' => wp_is_block_theme(),
            'wpos_child' => $this->isWposChild($ss),
        ];
        if ($children) {
            $out['wpos_children'] = [];
            foreach ((array) glob($this->files()->root() . '/*/style.css') as $style) {
                $dir = dirname((string) $style);
                if (is_link($dir) || count($out['wpos_children']) >= 50) {
                    continue;
                }
                $h = Files::headers((string) $style);
                if ($h['wpos'] !== '' && $h['template'] === $ss) {
                    $out['wpos_children'][] = basename($dir);
                }
            }
        }
        return $out;
    }

    private function isWposChild(string $stylesheet): bool
    {
        if ($stylesheet === get_template() || preg_match(Files::SLUG_PATTERN, $stylesheet) !== 1) {
            return false;
        }
        $folder = $this->files()->folder($stylesheet);
        return $folder['wpos'] && $folder['template'] !== '' && realpath(get_stylesheet_directory()) === $this->files()->root() . '/' . $stylesheet;
    }

    private function files(): Files
    {
        return $this->files ??= new Files();
    }

    /**
     * The customisations live from the database: $published, the published template and part posts of $stylesheet.
     * post_types: the post types a template is offered for as WordPress resolves it (WP_Block_Template::$post_types,
     * set from the theme.json customTemplates entry when the template has a theme file), [] when unrestricted.
     *
     * @param list<\WP_Post> $published
     * @return list<array{post_id:int,type:string,kind:string,doc:string,slug:string,title:string,area:?string,content:string,is_custom:bool,post_types:list<string>,description:string}>
     */
    private function overrides(string $stylesheet, array $published): array
    {
        $out = [];
        foreach ($published as $post) {
            $t = _build_block_template_result_from_post($post);
            if (is_wp_error($t)) {
                continue;
            }
            $type = (string) $post->post_type;
            $kind = $type === 'wp_template' ? 'template' : 'template_part';
            $out[] = [
                'post_id' => (int) $post->ID,
                'type' => $type,
                'kind' => $kind,
                'doc' => $kind . ':' . $stylesheet . '//' . $post->post_name,
                'slug' => (string) $post->post_name,
                'title' => (string) $t->title,
                'area' => $type === 'wp_template_part' ? (string) ($t->area ?? 'uncategorized') : null,
                'content' => (string) $post->post_content,
                'is_custom' => $type === 'wp_template' && (bool) $t->is_custom,
                'post_types' => $type === 'wp_template' && is_array($t->post_types ?? null) ? array_values(array_map('strval', $t->post_types)) : [],
                'description' => (string) $post->post_excerpt,
            ];
        }
        return $out;
    }

    /**
     * Every template and part post of $stylesheet with one of $statuses, a page at a time (no cap: an override
     * left out would be neither written nor seen as pending).
     *
     * @param list<string> $statuses
     * @return list<\WP_Post>
     */
    private function themePosts(string $stylesheet, array $statuses): array
    {
        $out = [];
        for ($page = 1; ; $page++) {
            $batch = get_posts([
                'post_type' => ['wp_template', 'wp_template_part'],
                'post_status' => $statuses,
                'posts_per_page' => self::PAGE,
                'paged' => $page,
                'orderby' => 'ID',
                'order' => 'ASC',
                'no_found_rows' => true,
                'suppress_filters' => true,
                'tax_query' => [['taxonomy' => 'wp_theme', 'field' => 'name', 'terms' => $stylesheet]],
            ]);
            array_push($out, ...$batch);
            if (count($batch) < self::PAGE) {
                return $out;
            }
        }
    }

    /**
     * Engine drafts and staged changes of $stylesheet: unpublished template posts (override drafts, 01 §5.3),
     * autosaves of the published ones in $published (anyone's: deleting the post would delete them, 01 §5.2; each
     * looked up by its own name "<id>-autosave-v1", as wp_get_post_autosave does), the staged kit.
     *
     * @param list<\WP_Post> $published
     * @return list<array{item:string,reason:string}>
     */
    private function pending(string $stylesheet, array $published): array
    {
        $out = [];
        foreach ($this->themePosts($stylesheet, ['draft', 'pending', 'future', 'private']) as $post) {
            $kind = $post->post_type === 'wp_template' ? 'template' : 'template_part';
            $out[] = ['item' => $kind . ':' . $stylesheet . '//' . $post->post_name, 'reason' => 'unpublished ' . str_replace('_', ' ', $kind) . ' (' . $post->post_status . ')'];
        }
        $seen = [];
        foreach (array_chunk($published, self::PAGE) as $chunk) {
            $byId = [];
            foreach ($chunk as $p) {
                $byId[(int) $p->ID] = $p;
            }
            $autosaves = get_posts([
                'post_type' => 'revision', 'post_status' => 'inherit', 'post_parent__in' => array_keys($byId),
                'post_name__in' => array_map(static fn (int $id): string => $id . '-autosave-v1', array_keys($byId)),
                'posts_per_page' => -1, 'orderby' => 'ID', 'order' => 'ASC', 'no_found_rows' => true, 'suppress_filters' => true,
            ]);
            foreach ($autosaves as $r) {
                $parent = $byId[(int) $r->post_parent] ?? null;
                if ($parent === null || (string) $r->post_name !== $parent->ID . '-autosave-v1' || isset($seen[$parent->ID])) {
                    continue;
                }
                $seen[$parent->ID] = true;
                $kind = $parent->post_type === 'wp_template' ? 'template' : 'template_part';
                $out[] = ['item' => $kind . ':' . $stylesheet . '//' . $parent->post_name, 'reason' => 'a draft (autosave) waits to be published'];
            }
        }
        try {
            $staged = (new Staging())->staged();
        } catch (EngineError $e) {
            $staged = ['corrupt' => true];
        }
        if ($staged !== null || (new SectionStyles())->registrations('staged') !== []) {
            $out[] = ['item' => 'kit', 'reason' => 'staged global styles wait for gb_publish'];
        }
        return $out;
    }

    /**
     * The user style layer of $stylesheet.
     *
     * @return array{post_id:int,data:array<string,mixed>,empty:list<list<string>>} empty: its empty JSON objects (ThemeJson::encode)
     */
    private function userLayer(string $stylesheet): array
    {
        $post = \WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles(wp_get_theme($stylesheet), false);
        if (!is_array($post) || !isset($post['ID'])) {
            return ['post_id' => 0, 'data' => [], 'empty' => []];
        }
        $data = json_decode((string) $post['post_content'], true);
        if (!is_array($data)) {
            throw new EngineError(ErrorCodes::GB_CORRUPT_DATA, ['what' => 'global styles', 'reason' => 'the wp_global_styles post is not a JSON object']);
        }
        return ['post_id' => (int) $post['ID'], 'data' => $data, 'empty' => ThemeJson::emptyObjectPaths((string) $post['post_content'])];
    }

    /** Write $residual as $stylesheet's user layer: merged into an existing one ($merge), or replacing it. */
    private function writeUserLayer(string $stylesheet, array $residual, int $version, bool $merge): void
    {
        $post = \WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles(wp_get_theme($stylesheet), $residual !== []);
        if (!is_array($post) || !isset($post['ID'])) {
            return;
        }
        $existing = json_decode((string) $post['post_content'], true);
        if ($merge && is_array($existing) && self::hasData($existing)) {
            // Both at one version (the newer; ThemeJson::targetVersion), never newer data under an older label.
            $target = ThemeJson::targetVersion($version, self::version($existing), \WP_Theme_JSON::LATEST_SCHEMA);
            $residual = self::atVersion(['version' => $version] + $residual, $target, 'custom');
            $existing = self::atVersion($existing, $target, 'custom');
            $version = $target;
        }
        $data = $merge && is_array($existing) ? ThemeJson::merge($existing, $residual) : $residual;
        unset($data['version'], $data['isGlobalStylesUserThemeJSON']);
        $data = ['version' => $version, 'isGlobalStylesUserThemeJSON' => true] + $data;
        $content = (string) wp_json_encode($data);
        if ($content !== (string) $post['post_content']) {
            wp_update_post(['ID' => (int) $post['ID'], 'post_content' => wp_slash($content)]);
        }
        UndoState::cleanThemeCaches();
    }

    /**
     * Customizer state keyed by stylesheet: theme mods (copied when the child has none) and Additional CSS
     * (the custom_css post, copied when the child has none). Database writes, recorded by the ledger's hooks.
     *
     * @param list<array{what:string,reason:string}> $kept
     */
    private function carryCustomizer(string $parent, string $child, array &$kept): void
    {
        $mods = get_option('theme_mods_' . $parent);
        if (is_array($mods) && $mods !== [] && get_option('theme_mods_' . $child) === false) {
            unset($mods['custom_css_post_id']);
            add_option('theme_mods_' . $child, $mods);
            $kept[] = ['what' => 'Customizer settings (theme mods)', 'reason' => 'copied to the child theme in the database'];
        }
        $css = function_exists('wp_get_custom_css') ? (string) wp_get_custom_css($parent) : '';
        if (trim($css) !== '' && trim((string) wp_get_custom_css($child)) === '') {
            wp_update_custom_css_post($css, ['stylesheet' => $child]);
            $kept[] = ['what' => 'Customizer Additional CSS', 'reason' => 'copied to the child theme in the database'];
        }
    }

    /** The theme layer's settings (theme.json of the active theme and its parent, presets keyed by origin). */
    private function themeSettings(): array
    {
        $raw = \WP_Theme_JSON_Resolver::get_theme_data([], ['with_supports' => false])->get_raw_data();
        return is_array($raw['settings'] ?? null) ? $raw['settings'] : [];
    }

    /**
     * @param list<list<string>> $empty gets the file's empty JSON objects appended (ThemeJson::encode)
     * @return array<string,mixed>|null a theme folder's theme.json, decoded; null when there is none
     */
    private function themeJsonFile(string $dir, array &$empty = []): ?array
    {
        $path = $dir . '/theme.json';
        if (!is_file($path) || is_link($path)) {
            return null;
        }
        $raw = (string) file_get_contents($path);
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new EngineError(ErrorCodes::GB_CORRUPT_DATA, ['what' => 'theme.json of ' . basename($dir), 'reason' => 'not a JSON object']);
        }
        array_push($empty, ...ThemeJson::emptyObjectPaths($raw));
        return $data;
    }

    /** A theme.json document's schema version; none is the latest, as WP_Theme_JSON_Schema::migrate reads it. */
    private static function version(?array $doc): int
    {
        return isset($doc['version']) && is_numeric($doc['version']) ? (int) $doc['version'] : \WP_Theme_JSON::LATEST_SCHEMA;
    }

    /**
     * $doc at schema $version: migrated with WP_Theme_JSON_Schema::migrate (as $origin: "theme" for a theme file,
     * "custom" for a user layer) when it is older. migrate() goes to the latest version, which is the only newer
     * version ThemeJson::targetVersion() asks for.
     */
    private static function atVersion(array $doc, int $version, string $origin): array
    {
        if ($doc === [] || self::version($doc) >= $version || !class_exists('\WP_Theme_JSON_Schema')) {
            return $doc;
        }
        return (array) \WP_Theme_JSON_Schema::migrate($doc, $origin);
    }

    /** @return list<list<string>> */
    private static function presetPaths(): array
    {
        return array_map(static fn (array $m): array => $m['path'], \WP_Theme_JSON::PRESETS_METADATA);
    }

    /**
     * customTemplates / templateParts entries for an override written as a file.
     *
     * @param array<string,mixed> $o
     * @param list<array<string,mixed>> $templates
     * @param list<array<string,mixed>> $parts
     */
    private function listEntry(array $o, array &$templates, array &$parts): void
    {
        if ($o['type'] === 'wp_template_part') {
            $parts[] = ['name' => $o['slug'], 'title' => $o['title'] !== '' ? $o['title'] : $o['slug'], 'area' => (string) $o['area']];
            return;
        }
        if (!$o['is_custom']) {
            return;
        }
        // The post types WordPress offers the template for: those of its theme.json entry when it has a theme file
        // (an edited parent or child custom template keeps them). A custom template only in the database is offered
        // for every post type, and a theme.json entry without postTypes would offer it for pages only
        // (WP_Theme_JSON::get_custom_templates), so it gets the public post types with editor support.
        $types = $o['post_types'] !== [] ? $o['post_types'] : array_values(array_filter(get_post_types(['public' => true]), static fn (string $t): bool => $t !== 'attachment' && post_type_supports($t, 'editor')));
        $templates[] = ['name' => $o['slug'], 'title' => $o['title'] !== '' ? $o['title'] : $o['slug'], 'postTypes' => $types];
    }

    /** theme.json with customTemplates / templateParts written whole when there are new entries. */
    private function withLists(array $json, ?array $parentJson, array $templates, array $parts): array
    {
        if ($templates !== []) {
            $json['customTemplates'] = ThemeJson::mergeNamed((array) ($parentJson['customTemplates'] ?? []), (array) ($json['customTemplates'] ?? []), $templates);
        }
        if ($parts !== []) {
            $json['templateParts'] = ThemeJson::mergeNamed((array) ($parentJson['templateParts'] ?? []), (array) ($json['templateParts'] ?? []), $parts);
        }
        return $json;
    }

    // -----------------------------------------------------------------
    // Pure helpers
    // -----------------------------------------------------------------

    /**
     * $content with the `theme` attribute of core/template-part blocks taken out when it names one of $themes
     * (null: any theme). Core injects the stylesheet on read (_inject_theme_attribute_in_template_part_block) and
     * its own export takes it out (_remove_theme_attribute_from_template_part_block); a part block that names the
     * parent would find nothing once the child is active (render_block_core_template_part compares it with
     * get_stylesheet()). Content without such an attribute is returned byte for byte.
     *
     * @param list<string>|null $themes
     */
    public static function withoutThemeAttribute(string $content, ?array $themes): string
    {
        if (!str_contains($content, 'wp:template-part') || !str_contains($content, '"theme"') || !function_exists('traverse_and_serialize_blocks')) {
            return $content;
        }
        $found = false;
        $strip = static function (array &$block) use ($themes, &$found): void {
            if (($block['blockName'] ?? null) === 'core/template-part' && isset($block['attrs']['theme'])
                && ($themes === null || in_array($block['attrs']['theme'], $themes, true))) {
                unset($block['attrs']['theme']);
                $found = true;
            }
        };
        $out = traverse_and_serialize_blocks(parse_blocks($content), $strip);
        return $found ? $out : $content;
    }

    /** Blocks and lines of a stored copy against the file it overrides (null: no file). */
    public static function summary(string $db, ?string $file): array
    {
        $count = static fn (string $c): int => count(array_filter(parse_blocks($c), static fn ($b) => ($b['blockName'] ?? null) !== null));
        $out = ['blocks' => $count($db), 'bytes' => strlen($db)];
        if ($file === null) {
            return $out + ['file_blocks' => null, 'same_as_file' => false];
        }
        $a = preg_split('/\R/', trim($db)) ?: [];
        $b = preg_split('/\R/', trim($file)) ?: [];
        return $out + [
            'file_blocks' => $count($file),
            'same_as_file' => trim($db) === trim($file),
            'lines_added' => count(array_diff($a, $b)),
            'lines_removed' => count(array_diff($b, $a)),
        ];
    }

    /** "<parent>-child", cut to the slug pattern. */
    public static function defaultSlug(string $parent): string
    {
        $base = trim((string) preg_replace('/[^a-z0-9-]+/', '-', strtolower($parent)), '-');
        $base = substr($base !== '' ? $base : 'theme', 0, 56);
        return rtrim($base, '-') . '-child';
    }

    /** A theme name safe inside a CSS comment header line. */
    public static function cleanName(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[\x00-\x1F\x7F]+|\*\/|\/\*/', ' ', $name)));
        return $name !== '' ? mb_substr($name, 0, 80) : 'WPOS Child Theme';
    }

    public static function styleCss(string $name, string $parent, \WP_Theme $parentTheme, string $slug): string
    {
        $lines = [
            '/*',
            'Theme Name: ' . $name,
            'Template: ' . $parent,
            'Description: Child theme of ' . self::cleanName((string) $parentTheme->get('Name')) . ' created by WPOS. Holds this site\'s templates, template parts and global styles as files.',
            'Version: 1.0.0',
        ];
        foreach (['RequiresWP' => 'Requires at least', 'RequiresPHP' => 'Requires PHP'] as $key => $header) {
            $v = trim((string) $parentTheme->get($key));
            if ($v !== '' && preg_match('/^[0-9.]+$/', $v) === 1) {
                $lines[] = $header . ': ' . $v;
            }
        }
        $lines[] = 'Text Domain: ' . $slug;
        $lines[] = Files::OWNER_HEADER . ': 1';
        $lines[] = '*/';
        return implode("\n", $lines) . "\n";
    }

    private static function hasData(array $layer): bool
    {
        foreach ($layer as $k => $v) {
            if (!in_array($k, ['version', 'isGlobalStylesUserThemeJSON', '$schema', 'title'], true) && $v !== [] && $v !== null) {
                return true;
            }
        }
        return false;
    }

    /** @param list<array{item:string,reason:string}> $pending */
    private static function pendingError(array $pending): EngineError
    {
        $items = array_column($pending, 'item');
        return new EngineError(ErrorCodes::GB_THEME_PENDING, [
            'count' => count($pending),
            'items' => implode(', ', array_slice($items, 0, 10)) . (count($items) > 10 ? ', …' : ''),
            'pending' => $pending,
        ]);
    }

    /** @param array{same:bool,checks:list<array<string,mixed>>} $verify */
    private static function lookWarning(array $verify): array
    {
        $diff = array_values(array_filter($verify['checks'], static fn ($c) => !$c['same']));
        return Result::blockWarning(ErrorCodes::GB_THEME_LOOK_CHANGED, [
            'count' => count($diff),
            'total' => count($verify['checks']),
            'what' => implode(', ', array_slice(array_column($diff, 'what'), 0, 8)),
        ]);
    }

    /** @return array{undo?:array{run_id:string}} */
    private static function undo(): array
    {
        $run = class_exists(UndoRecorder::class) ? UndoRecorder::currentRunId() : null;
        return $run !== null ? ['undo' => ['run_id' => $run]] : [];
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
