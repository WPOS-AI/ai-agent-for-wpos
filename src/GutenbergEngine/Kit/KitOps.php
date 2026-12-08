<?php
/**
 * gb_kit: the batch of global-styles ops, applied to the staged layer (03 §6, D8, decision I).
 *
 * Pipeline:
 *  1. admin scope on a token-carrying request (06 §4) and edit_theme_options;
 *  2. every op's fields checked (unknown fields are gb_invalid_input);
 *  3. under the kit mutex (the active theme's wp_global_styles post id, the post created first with
 *     WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( $theme, true ), 04 §11.1; a dry run takes no
 *     lock and creates nothing): kit_hash (gb_conflict), a staged kit of another theme or a stale one
 *     (gb_draft_stale unless `draft`: adopt keeps the staged layer and rebases it, reset starts again from live);
 *  4. the ops run in memory on the staged layer (a copy of live when nothing is staged), stopping at the first
 *     error; font.install installs live (decision J) and is undone again when a later step fails;
 *  5. the layer is sanitized as WordPress will read it, `new WP_Theme_JSON( $layer, 'custom' )`
 *     (class-wp-theme-json.php:1091, 7.1.5), with the staged section styles and the theme's block style partials
 *     registered for the check (as WP_REST_Global_Styles_Controller::prepare_item_for_database does); a key the
 *     sanitizer would drop is gb_invalid_input naming its path, so nothing is lost silently at publish;
 *  6. StyleCheck warnings (02 §6.7) for every style written, against the kit as staged;
 *  7. saved once: the staged option (Staging) and the section-style registrations (SectionStyles).
 *
 * Feature detection (never a version compare): `@tablet` / `@mobile` and settings.viewport need
 * WP_Theme_JSON::get_viewport_media_queries (7.1); block pseudo states need WP_Theme_JSON::
 * VALID_BLOCK_PSEUDO_SELECTORS (7.0); fonts need the Font Library (6.5). Missing: gb_unsupported_feature.
 *
 * Presets are stored by origin as the Site Editor stores the user layer: WP_Theme_JSON::merge() replaces a
 * preset list per origin (class-wp-theme-json.php merge(), 7.1.5), so overriding one theme preset means the user
 * layer's `theme` list holds the whole theme list with that preset changed; any other slug goes to `custom`.
 *
 * Owner: GB-KIT. Spec: 03 §6, 01 §6, 02 §6.
 *
 * @package WPOS\GutenbergEngine\Kit
 */

namespace WPOS\GutenbergEngine\Kit;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Concurrency\Mutex;
use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Document\BaseHash;
use WPOS\GutenbergEngine\EngineError;
use WPOS\GutenbergEngine\Publish;
use WPOS\GutenbergEngine\Result;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class KitOps
{
    /** op => [required fields, optional fields] (03 §6). */
    public const FIELDS = [
        'token.set' => [['type', 'slug', 'value'], ['name']],
        'token.delete' => [['type', 'slug'], []],
        'layout.set' => [[], ['content_size', 'wide_size']],
        'viewport.set' => [[], ['mobile', 'tablet']],
        'style.set' => [['style'], ['block', 'element', 'variation', 'mode']],
        'style.delete' => [[], ['block', 'element', 'variation', 'keys']],
        'section_style.set' => [['name', 'label', 'block_types', 'style'], []],
        'section_style.delete' => [['name'], []],
        'variation.apply' => [[], ['title', 'slug']],
        'font.install' => [[], ['slug', 'name', 'font_family', 'faces', 'collection', 'collection_family', 'activate']],
        'font.uninstall' => [['slug'], []],
        'css.set' => [['css'], ['block']],
        'settings.set' => [['path', 'value'], []],
    ];

    /** token.set type => [settings path of the preset list, value key] (WP_Theme_JSON::PRESETS_METADATA). */
    public const TOKEN_TYPES = [
        'color' => [['color', 'palette'], 'color'],
        'gradient' => [['color', 'gradients'], 'gradient'],
        'duotone' => [['color', 'duotone'], 'colors'],
        'font_size' => [['typography', 'fontSizes'], 'size'],
        'font_family' => [['typography', 'fontFamilies'], 'fontFamily'],
        'spacing' => [['spacing', 'spacingSizes'], 'size'],
        'shadow' => [['shadow', 'presets'], 'shadow'],
    ];

    public const SLUG_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,99}$/';

    /** WP_Theme_JSON::is_valid_viewport_breakpoint_size (class-wp-theme-json.php, 7.1). */
    public const BREAKPOINT_PATTERN = '/^(?:\d+|\d*\.\d+)(?:px|em|rem)$/';

    public const RESPONSIVE = ['@tablet', '@mobile'];

    private const UNDO_RECORDER = '\\WPOS\\Undo\\UndoRecorder';

    /**
     * @param \Closure|null $context fn(): array — the WordPress context of the ops (tests; see context())
     */
    public function __construct(
        private readonly Staging $staging = new Staging(),
        private readonly SectionStyles $sections = new SectionStyles(),
        private readonly Fonts $fonts = new Fonts(),
        private readonly GlobalStyles $styles = new GlobalStyles(),
        private readonly Mutex $mutex = new Mutex(),
        private readonly ?\Closure $context = null,
    ) {
    }

    /**
     * The gb_kit result.
     *
     * @param list<array<string,mixed>> $ops
     * @return array<string,mixed>
     */
    public function apply(array $ops, ?string $kitHash, ?string $draft, bool $dryRun): array
    {
        Publish::requireAdminScope('gb_kit');
        if (function_exists('current_user_can') && !current_user_can('edit_theme_options')) {
            throw new EngineError(ErrorCodes::GB_FORBIDDEN, ['doc' => 'kit', 'capability' => 'edit_theme_options']);
        }
        if (!class_exists('\WP_Theme_JSON_Resolver')) {
            throw EngineError::ofRole(EngineError::ROLE_INTERNAL, ['reason' => 'WP_Theme_JSON_Resolver is not available']);
        }
        if (!GlobalStyles::userLayerAvailable()) {
            // Not gb_internal: WordPress has no user style layer for this theme (GlobalStyles::userLayerAvailable).
            throw self::unsupported('Global styles for a classic theme without theme.json (WordPress 7.0 or later)');
        }
        if ($draft !== null && !in_array($draft, ['adopt', 'reset'], true)) {
            throw EngineError::invalidInput('draft must be "adopt" or "reset"', ['draft' => $draft]);
        }
        foreach (array_values($ops) as $i => $op) {
            self::checkFields($i, is_array($op) ? $op : []);
        }
        $ops = array_values($ops);

        if ($dryRun) {
            return $this->run($ops, $kitHash, $draft, true);
        }
        // A kit_hash read before the post existed hashed an empty live layer (01 §6): still current here.
        $hashWithoutPost = self::hasGlobalStylesPost() ? null : $this->staging->kitHash();
        $id = self::globalStylesId();
        return $this->mutex->withLock($id, fn (): array => $this->run($ops, $kitHash === $hashWithoutPost ? null : $kitHash, $draft, false));
    }

    // -----------------------------------------------------------------

    /** @return array<string,mixed> */
    private function run(array $ops, ?string $kitHash, ?string $draft, bool $dryRun): array
    {
        // 01 §6: the staged kit, its staleness, kit_hash.
        $foreign = $this->staging->foreignTheme();
        $staged = $foreign === null ? $this->staging->staged() : null;
        $current = $this->staging->kitHash();
        if ($kitHash !== null && $kitHash !== '' && !hash_equals($current, $kitHash)) {
            throw new EngineError(ErrorCodes::GB_CONFLICT, ['doc' => 'kit', 'base_hash' => $kitHash, 'current_base_hash' => $current]);
        }
        $live = $this->styles->userLayer();               // gb_corrupt_data for live JSON that does not decode
        $rebase = false;
        if ($foreign !== null) {
            if ($draft !== 'reset') {
                throw EngineError::make(ErrorCodes::GB_DRAFT_STALE, ['doc' => 'kit', 'reason' => 'theme_switched', 'theme' => $foreign],
                    "The staged kit was made for the theme \"{$foreign}\", not the active one.");
            }
            $rebase = true;
        } elseif ($staged !== null && $this->staging->isStale($staged)) {
            if ($draft === null) {
                throw new EngineError(ErrorCodes::GB_DRAFT_STALE, ['doc' => 'kit']);
            }
            $rebase = true;
            if ($draft === 'reset') {
                $staged = null;
            }
        }
        $base = $staged !== null && is_array($staged['layer'] ?? null) ? $staged['layer'] : $live;
        $fontsBefore = $staged !== null ? $this->staging->fonts() : ['installed' => [], 'uninstall' => []];
        $rowsBefore = $this->sections->rows();
        if ($foreign !== null || ($rebase && $draft === 'reset')) {
            $rowsBefore = SectionStyles::discarded($rowsBefore);
        }

        $ctx = $this->context();
        $state = [
            'layer' => $base,
            'rows' => $rowsBefore,
            'fonts' => $fontsBefore,
            'checks' => [],
            'warnings' => [],
        ];
        $rows = [];
        $installed = [];
        try {
            foreach ($ops as $i => $op) {
                $before = self::fingerprint($state);
                $extra = [];
                $sideEffect = false;
                switch ($op['op']) {
                    case 'font.install':
                        [$state, $extra, $sideEffect] = $this->fontInstall($state, $i, $op, $ctx, $dryRun, $installed);
                        break;
                    case 'font.uninstall':
                        [$state, $extra] = $this->fontUninstall($state, (string) $op['slug'], $ctx);
                        break;
                    default:
                        [$state, $extra] = self::applyOp($state, $i, $op, $ctx);
                }
                $changed = $sideEffect || self::fingerprint($state) !== $before;
                $rows[] = ['i' => $i, 'op' => (string) $op['op'], 'outcome' => $changed ? ($dryRun ? 'dry_run' : 'saved') : 'noop'] + $extra;
            }

            $layer = self::prune($state['layer']);
            $this->sanitizeCheck($base, $layer, $state['rows']);
            $warnings = $state['warnings'];
            foreach ($this->styleWarnings($layer, $state['checks']) as $w) {
                $warnings[] = $w;
            }
        } catch (\Throwable $e) {
            $this->undoInstalls($installed);
            throw $e;
        }

        $changed = self::canonical($layer) !== self::canonical(self::prune($base))
            || self::canonical(SectionStyles::clean($state['rows'])) !== self::canonical(SectionStyles::clean($this->sections->rows()))
            || self::canonical($state['fonts']) !== self::canonical($fontsBefore)
            || $installed !== []
            || $rebase;                                   // adopt rebases, reset replaces the stale staged kit
        $outcome = $dryRun ? 'dry_run' : ($changed ? 'saved' : 'noop');
        $hash = $current;
        $layer += ['version' => (int) ($live['version'] ?? 3), 'isGlobalStylesUserThemeJSON' => true];
        if ($dryRun) {
            $hash = $changed ? $this->staging->kitHashOf($layer) : $current;
        } elseif ($changed) {
            $hash = $this->staging->stage($layer, self::runId() ?? '', $rebase || $staged === null, $state['fonts']);
            $this->sections->save($state['rows']);
        }

        $out = ['outcome' => $outcome, 'source' => 'staged', 'kit_hash' => $hash, 'ops' => $rows, 'warnings' => Result::dedupe($warnings)];
        $run = self::runId();
        if ($run !== null && !$dryRun) {
            $out['undo'] = ['run_id' => $run];
        }
        return $out;
    }

    // -----------------------------------------------------------------
    // Pure op application
    // -----------------------------------------------------------------

    /**
     * Apply one op (not the font ops) to $state {layer, rows, fonts, checks, warnings}: [state, op row extras].
     * $ctx: theme_presets (token type => the theme origin list), features {responsive, viewport, states},
     * block_pseudo (block => pseudo selectors), elements, is_block fn(string): bool, foreign fn(type, name): bool,
     * can_edit_css, variations (theme style variations: title, slug, kind, settings, styles).
     *
     * @return array{0:array<string,mixed>,1:array<string,mixed>}
     */
    public static function applyOp(array $state, int $i, array $op, array $ctx): array
    {
        self::checkFields($i, $op);
        $layer = $state['layer'];
        $extra = [];
        switch ($op['op']) {
            case 'token.set':
                [$type, $slug] = self::tokenKey($i, $op);
                [$path, $valueKey] = self::TOKEN_TYPES[$type];
                $entry = ['slug' => $slug] + self::tokenValue($i, $type, $valueKey, $op['value']);
                [$layer, $key, $origin] = self::upsertPreset($layer, $type, $entry, isset($op['name']) ? (string) $op['name'] : null, $ctx);
                $extra = ['key' => $key, 'origin' => $origin];
                break;

            case 'token.delete':
                [$type, $slug] = self::tokenKey($i, $op);
                [$path] = self::TOKEN_TYPES[$type];
                $customPath = array_merge(['settings'], $path, ['custom']);
                $list = self::get($layer, $customPath);
                $found = is_array($list) ? self::indexOfSlug($list, $slug) : null;
                if ($found === null) {
                    if (self::indexOfSlug((array) ($ctx['theme_presets'][$type] ?? []), $slug) !== null) {
                        throw self::invalid($i, "\"{$slug}\" is a theme preset: it can be overridden with token.set, not deleted", ['slug' => $slug, 'origin' => 'theme']);
                    }
                    throw new EngineError(ErrorCodes::GB_NOT_FOUND, ['what' => 'Preset', 'id' => $type . ':' . $slug, 'i' => $i]);
                }
                array_splice($list, $found, 1);
                $layer = $list === [] ? self::remove($layer, $customPath) : self::set($layer, $customPath, $list);
                $extra = ['key' => implode('.', $customPath)];
                break;

            case 'layout.set':
                if (!array_key_exists('content_size', $op) && !array_key_exists('wide_size', $op)) {
                    throw self::invalid($i, 'layout.set needs content_size and/or wide_size');
                }
                foreach (['content_size' => 'contentSize', 'wide_size' => 'wideSize'] as $field => $key) {
                    if (!array_key_exists($field, $op)) {
                        continue;
                    }
                    $v = $op[$field];
                    if ($v !== null && (!is_string($v) || trim($v) === '')) {
                        throw self::invalid($i, "{$field} must be a CSS length or null", ['field' => $field]);
                    }
                    $layer = $v === null ? self::remove($layer, ['settings', 'layout', $key]) : self::set($layer, ['settings', 'layout', $key], trim($v));
                }
                $extra = ['key' => 'settings.layout'];
                break;

            case 'viewport.set':
                if (empty($ctx['features']['viewport'])) {
                    throw self::unsupported('settings.viewport breakpoints (viewport.set)');
                }
                if (!array_key_exists('mobile', $op) && !array_key_exists('tablet', $op)) {
                    throw self::invalid($i, 'viewport.set needs mobile and/or tablet');
                }
                $vp = (array) (self::get($layer, ['settings', 'viewport']) ?? []);
                foreach (['mobile', 'tablet'] as $k) {
                    if (!array_key_exists($k, $op)) {
                        continue;
                    }
                    if ($op[$k] === null) {
                        unset($vp[$k]);
                    } elseif (!is_string($op[$k]) || preg_match(self::BREAKPOINT_PATTERN, trim($op[$k])) !== 1) {
                        throw self::invalid($i, "{$k} must be a px, em or rem length", ['field' => $k]);
                    } else {
                        $vp[$k] = trim($op[$k]);
                    }
                }
                if (isset($vp['mobile'], $vp['tablet']) && self::px($vp['mobile']) >= self::px($vp['tablet'])) {
                    throw self::invalid($i, 'the tablet breakpoint must be larger than the mobile one', ['mobile' => $vp['mobile'], 'tablet' => $vp['tablet']]);
                }
                $layer = $vp === [] ? self::remove($layer, ['settings', 'viewport']) : self::set($layer, ['settings', 'viewport'], $vp);
                $extra = ['key' => 'settings.viewport'];
                break;

            case 'style.set':
                [$target, $block] = self::styleTarget($i, $op, $ctx);
                $style = $op['style'];
                if (!is_array($style) || $style === [] || array_is_list($style)) {
                    throw self::invalid($i, 'style must be a non-empty object', ['field' => 'style']);
                }
                $mode = $op['mode'] ?? 'patch';
                if (!in_array($mode, ['patch', 'replace'], true)) {
                    throw self::invalid($i, 'mode must be "patch" or "replace"', ['field' => 'mode']);
                }
                self::checkStyleFeatures($i, $style, $block, isset($op['element']), $ctx);
                $node = self::get($layer, $target);
                $new = $mode === 'replace' || !is_array($node) ? self::withoutNulls($style) : self::mergePatch($node, $style);
                $layer = $new === [] ? self::remove($layer, $target) : self::set($layer, $target, $new);
                $state['checks'][] = ['i' => $i, 'block' => $block ?? '', 'style' => self::withoutNulls(isset($op['element']) ? ['elements' => [(string) $op['element'] => $style]] : $style), 'path' => implode('.', $target)];
                $extra = ['key' => implode('.', $target)];
                break;

            case 'style.delete':
                [$target] = self::styleTarget($i, $op, $ctx);
                if (isset($op['keys'])) {
                    if (!is_array($op['keys']) || $op['keys'] === [] || !array_is_list($op['keys'])) {
                        throw self::invalid($i, 'keys must be a list of dotted style keys', ['field' => 'keys']);
                    }
                    foreach ($op['keys'] as $k) {
                        if (!is_string($k) || $k === '' || in_array('', explode('.', $k), true)) {
                            throw self::invalid($i, 'keys must be a list of dotted style keys', ['field' => 'keys']);
                        }
                        $layer = self::remove($layer, array_merge($target, explode('.', $k)));
                    }
                } else {
                    $layer = self::remove($layer, $target);
                }
                $extra = ['key' => implode('.', $target)];
                break;

            case 'section_style.set':
                $name = $op['name'];
                if (!is_string($name) || preg_match(SectionStyles::NAME_PATTERN, $name) !== 1) {
                    throw self::invalid($i, 'name must be a lowercase slug (a-z, 0-9, -)', ['field' => 'name']);
                }
                if (in_array($name, ['default'], true)) {
                    throw self::invalid($i, '"default" is not a section style name', ['field' => 'name']);
                }
                if (!is_string($op['label']) || trim($op['label']) === '') {
                    throw self::invalid($i, 'label must be a non-empty string', ['field' => 'label']);
                }
                $types = $op['block_types'];
                if (!is_array($types) || $types === [] || !array_is_list($types)) {
                    throw self::invalid($i, 'block_types must be a non-empty list of block names', ['field' => 'block_types']);
                }
                foreach ($types as $t) {
                    if (!is_string($t) || !($ctx['is_block'])($t)) {
                        throw self::invalid($i, 'block type "' . (is_string($t) ? $t : gettype($t)) . '" is not registered', ['field' => 'block_types']);
                    }
                    if (($ctx['foreign'])($t, $name)) {
                        throw self::invalid($i, "\"{$name}\" is a block style the theme or a plugin registered for {$t}; style it with style.set {block, variation}", ['field' => 'name', 'block' => $t]);
                    }
                }
                $style = $op['style'];
                if (!is_array($style) || $style === [] || array_is_list($style)) {
                    throw self::invalid($i, 'style must be a non-empty object', ['field' => 'style']);
                }
                self::checkStyleFeatures($i, $style, $types[0], false, $ctx);
                $old = SectionStyles::effectiveOf($state['rows'])[$name] ?? null;
                foreach ((array) ($old['block_types'] ?? []) as $t) {
                    if (!in_array($t, $types, true)) {
                        $layer = self::remove($layer, ['styles', 'blocks', $t, 'variations', $name]);
                    }
                }
                $clean = self::withoutNulls($style);
                foreach ($types as $t) {
                    $layer = self::set($layer, ['styles', 'blocks', $t, 'variations', $name], $clean);
                    $state['checks'][] = ['i' => $i, 'block' => $t, 'style' => $clean, 'path' => "styles.blocks.{$t}.variations.{$name}"];
                }
                $state['rows'] = SectionStyles::upsertStaged($state['rows'], $name, trim($op['label']), $types);
                $extra = ['key' => 'section_styles.' . $name, 'class' => 'is-style-' . $name];
                break;

            case 'section_style.delete':
                $name = (string) $op['name'];
                $old = SectionStyles::effectiveOf($state['rows'])[$name] ?? null;
                if ($old === null) {
                    throw new EngineError(ErrorCodes::GB_NOT_FOUND, ['what' => 'Section style', 'id' => $name, 'i' => $i]);
                }
                foreach ((array) $old['block_types'] as $t) {
                    $layer = self::remove($layer, ['styles', 'blocks', $t, 'variations', $name]);
                }
                $state['rows'] = SectionStyles::deleteStaged($state['rows'], $name);
                $extra = ['key' => 'section_styles.' . $name];
                break;

            case 'variation.apply':
                $want = $op['slug'] ?? $op['title'] ?? null;
                if (!is_string($want) || $want === '') {
                    throw self::invalid($i, 'variation.apply needs title or slug', ['field' => 'title']);
                }
                $variation = null;
                foreach ((array) ($ctx['variations'] ?? []) as $v) {
                    if ((isset($op['slug']) && ($v['slug'] ?? null) === $want) || (!isset($op['slug']) && strcasecmp((string) ($v['title'] ?? ''), $want) === 0)) {
                        $variation = $v;
                        break;
                    }
                }
                if ($variation === null) {
                    throw new EngineError(ErrorCodes::GB_NOT_FOUND, ['what' => 'Style variation', 'id' => $want, 'i' => $i]);
                }
                [$layer, $report] = self::applyVariation($layer, $variation, SectionStyles::effectiveOf($state['rows']));
                $extra = ['key' => 'variation.' . (string) ($variation['slug'] ?? $want), 'kind' => (string) ($variation['kind'] ?? 'full')] + $report;
                break;

            case 'css.set':
                if (empty($ctx['can_edit_css'])) {
                    throw new EngineError(ErrorCodes::GB_FORBIDDEN, ['doc' => 'kit', 'capability' => 'edit_css', 'i' => $i]);
                }
                if (!is_string($op['css'])) {
                    throw self::invalid($i, 'css must be a string', ['field' => 'css']);
                }
                // Core ignores CSS that holds HTML markup (wp_render_custom_css_support_styles) and its controller
                // refuses closing tags (WP_REST_Global_Styles_Controller::validate_custom_css, 7.1.5).
                if (preg_match('#</?\w+#', $op['css']) === 1) {
                    throw self::invalid($i, 'css must not contain HTML markup', ['field' => 'css']);
                }
                $block = null;
                if (isset($op['block'])) {
                    $block = (string) $op['block'];
                    if (!($ctx['is_block'])($block)) {
                        throw self::invalid($i, "block type \"{$block}\" is not registered", ['field' => 'block']);
                    }
                }
                $path = $block === null ? ['styles', 'css'] : ['styles', 'blocks', $block, 'css'];
                $layer = trim($op['css']) === '' ? self::remove($layer, $path) : self::set($layer, $path, $op['css']);
                if (trim($op['css']) !== '') {
                    $state['warnings'][] = Result::blockWarning(ErrorCodes::GB_CUSTOM_CSS, ['where' => $block === null ? 'the whole site (global styles)' : $block . ' (global styles)'], $i, null, implode('.', $path));
                }
                $extra = ['key' => implode('.', $path)];
                break;

            case 'settings.set':
                $path = $op['path'];
                if (!is_string($path) || preg_match('/^(settings|styles)\.[^.]/', $path) !== 1 || in_array('', explode('.', $path), true)) {
                    throw self::invalid($i, 'path must be dotted and start with "settings." or "styles."', ['field' => 'path']);
                }
                $segments = explode('.', $path);
                $value = $op['value'];
                if (is_array($value) && array_is_list($value) && $value !== [] && self::isPresetPath(array_slice($segments, 1))) {
                    // A preset list given flat is the custom origin (the constructor keys it by origin).
                    $segments[] = 'custom';
                }
                if ($segments[0] === 'styles' || $segments[0] === 'settings') {
                    self::checkStyleFeatures($i, [end($segments) => $value], null, false, $ctx, true);
                }
                $layer = $value === null ? self::remove($layer, $segments) : self::set($layer, $segments, $value);
                $extra = ['key' => implode('.', $segments)];
                break;

            default:
                throw self::invalid($i, 'unknown op "' . (string) $op['op'] . '"', ['field' => 'op']);
        }
        $state['layer'] = $layer;
        return [$state, $extra];
    }

    /**
     * Upsert a preset (pure): [layer, key written, origin]. A slug of the theme's list overrides it in the user
     * layer's `theme` list (a copy of the theme list when the user layer has none); any other slug goes to `custom`.
     *
     * @param array<string,mixed> $entry {slug, value key => value, ...}
     * @return array{0:array<string,mixed>,1:string,2:string}
     */
    public static function upsertPreset(array $layer, string $type, array $entry, ?string $name, array $ctx): array
    {
        [$path] = self::TOKEN_TYPES[$type];
        $slug = (string) $entry['slug'];
        $theme = array_values((array) ($ctx['theme_presets'][$type] ?? []));
        $origin = self::indexOfSlug($theme, $slug) !== null ? 'theme' : 'custom';
        $listPath = array_merge(['settings'], $path, [$origin]);
        $list = self::get($layer, $listPath);
        if (!is_array($list) || !array_is_list($list)) {
            $list = $origin === 'theme' ? $theme : [];
        }
        $at = self::indexOfSlug($list, $slug);
        $old = $at !== null && is_array($list[$at]) ? $list[$at] : [];
        $row = ['name' => $name ?? (string) ($old['name'] ?? self::nameOf($slug))] + $entry;
        // Keep what the op does not set (a font family's fontFace, a font size's fluid when not given).
        foreach ($old as $k => $v) {
            if (!array_key_exists($k, $row)) {
                $row[$k] = $v;
            }
        }
        if ($at === null) {
            $list[] = $row;
        } else {
            $list[$at] = $row;
        }
        return [self::set($layer, $listPath, array_values($list)), implode('.', $listPath), $origin];
    }

    /**
     * variation.apply (pure). A full variation replaces the layer's settings and styles (as the Site Editor applies
     * one). A colour or typography partial changes only its group, the way the Site Editor merges one
     * (useCurrentMergeThemeStyleVariationsWithUserConfig, edit-site global-styles hooks): every `color` (or
     * `typography`) key in the layer's styles, at any depth, gives way to the variation's, and the variation's
     * `settings.<group>` merges into the layer's (its origin lists replace the same origin, so presets the user
     * added under `custom`, such as installed fonts or token.set colours, stay). Everything else (other groups,
     * other elements and blocks, custom CSS) stays. In every kind the engine's section styles keep their
     * variation styles.
     *
     * Returns [layer, op row extras]: `set` (the variation's groups written), `replaced` (the paths of user values
     * it replaced or removed) and `kept` (section styles carried over).
     *
     * @param array<string,array<string,mixed>> $sections SectionStyles::effectiveOf()
     * @return array{0:array<string,mixed>,1:array<string,mixed>}
     */
    public static function applyVariation(array $layer, array $variation, array $sections = []): array
    {
        $kept = [];
        $keptNames = [];
        foreach ($sections as $name => $row) {
            foreach ((array) $row['block_types'] as $t) {
                $s = self::get($layer, ['styles', 'blocks', $t, 'variations', $name]);
                if (is_array($s)) {
                    $kept[] = [['styles', 'blocks', $t, 'variations', $name], $s];
                    $keptNames[(string) $name] = true;
                }
            }
        }
        $settings = is_array($variation['settings'] ?? null) ? $variation['settings'] : [];
        $styles = is_array($variation['styles'] ?? null) ? $variation['styles'] : [];
        $kind = (string) ($variation['kind'] ?? 'full');
        $replaced = [];
        $set = [];
        if (!in_array($kind, ['color', 'typography'], true)) {
            foreach (['settings' => $settings, 'styles' => $styles] as $top => $value) {
                if (self::prune(is_array($layer[$top] ?? null) ? $layer[$top] : []) !== []) {
                    $replaced[] = $top;
                }
                $layer[$top] = $value;
                $set[] = $top;
            }
        } else {
            $userSettings = is_array($layer['settings'] ?? null) ? $layer['settings'] : [];
            foreach ($settings as $k => $v) {
                $before = $userSettings[$k] ?? null;
                $after = is_array($v) && is_array($before) && self::isMap($v) && self::isMap($before) ? self::mergePatch($before, $v) : $v;
                if ($before !== null && $before !== [] && self::canonical($before) !== self::canonical($after)) {
                    $replaced[] = 'settings.' . $k;
                }
                $layer['settings'][$k] = $after;
                $set[] = 'settings.' . $k;
            }
            $userStyles = is_array($layer['styles'] ?? null) ? $layer['styles'] : [];
            $layer['styles'] = self::mergePatch(self::withoutKey($userStyles, $kind, 'styles', $replaced), $styles);
            foreach (array_keys($styles) as $k) {
                $set[] = 'styles.' . $k;
            }
        }
        foreach ($kept as [$path, $s]) {
            $layer = self::set($layer, $path, $s);
        }
        // Section styles are carried over whatever the variation said about them: not "replaced".
        $replaced = array_values(array_filter($replaced, static function (string $p) use ($keptNames): bool {
            foreach (array_keys($keptNames) as $name) {
                if (preg_match('~^styles\.blocks\.[^.]+/[^.]+\.variations\.' . preg_quote($name, '~') . '(\.|$)~', $p) === 1) {
                    return false;
                }
            }
            return true;
        }));
        $extra = ['set' => $set, 'replaced' => $replaced];
        if ($keptNames !== []) {
            $extra['kept'] = array_map(static fn ($n) => 'section_styles.' . $n, array_keys($keptNames));
        }
        return [$layer, $extra];
    }

    /**
     * $a without every key $key at any depth (pure); the dotted paths of the removed non-empty values are added
     * to $removed.
     *
     * @param array<string,mixed> $a
     * @param list<string> $removed
     * @return array<string,mixed>
     */
    private static function withoutKey(array $a, string $key, string $prefix, array &$removed): array
    {
        foreach ($a as $k => $v) {
            if ((string) $k === $key) {
                if ($v !== null && $v !== []) {
                    $removed[] = $prefix . '.' . $k;
                }
                unset($a[$k]);
                continue;
            }
            if (is_array($v) && self::isMap($v)) {
                $a[$k] = self::withoutKey($v, $key, $prefix . '.' . $k, $removed);
            }
        }
        return $a;
    }

    /**
     * Leaf keys of $input the sanitizer dropped or changed in $output (dotted paths, pure). A preset reference
     * `var:preset|color|x` equals the `var(--wp--preset--color--x)` the sanitizer writes for it.
     */
    public static function droppedPaths(array $input, array $output, string $prefix = ''): array
    {
        $out = [];
        foreach ($input as $k => $v) {
            $path = $prefix === '' ? (string) $k : $prefix . '.' . $k;
            $o = array_key_exists($k, $output) ? $output[$k] : null;
            if (self::isMap($v)) {
                if ($o === null || self::isMap($o)) {
                    array_push($out, ...self::droppedPaths($v, $o ?? [], $path));
                    continue;
                }
                $out[] = $path;
            } elseif (!array_key_exists($k, $output) || self::canonical(self::cssVar($v)) !== self::canonical(self::cssVar($o))) {
                $out[] = $path;
            }
        }
        return $out;
    }

    /** `var:preset|a|b` as `var(--wp--preset--a--b)` (WP_Theme_JSON's own conversion), other values as they are. */
    private static function cssVar(mixed $v): mixed
    {
        if (is_string($v) && str_starts_with($v, 'var:')) {
            return 'var(--wp--' . str_replace('|', '--', substr($v, 4)) . ')';
        }
        if (is_array($v)) {
            return array_map([self::class, 'cssVar'], $v);
        }
        return $v;
    }

    /** Check an op's fields: required present, nothing unknown (03 §6). */
    public static function checkFields(int $i, array $op): void
    {
        $name = $op['op'] ?? null;
        if (!is_string($name) || !isset(self::FIELDS[$name])) {
            throw self::invalid($i, 'unknown op "' . (is_string($name) ? $name : '') . '"', ['field' => 'op']);
        }
        [$required, $optional] = self::FIELDS[$name];
        foreach ($required as $f) {
            if (!array_key_exists($f, $op)) {
                // A token type names its values (EVAL2).
                $values = $f === 'type' && str_starts_with($name, 'token.') ? ' (one of ' . implode(', ', array_keys(self::TOKEN_TYPES)) . ')' : '';
                throw self::invalid($i, "{$name} needs \"{$f}\"{$values}", ['field' => $f]);
            }
        }
        $unknown = array_values(array_diff(array_keys($op), array_merge(['op'], $required, $optional)));
        if ($unknown !== []) {
            throw self::invalid($i, "{$name} does not take " . implode(', ', $unknown), ['field' => $unknown[0], 'unknown' => $unknown]);
        }
    }

    /** Nested empty maps removed (pure). */
    public static function prune(array $a): array
    {
        foreach ($a as $k => $v) {
            if (is_array($v) && ($v === [] || !array_is_list($v))) {
                $v = self::prune($v);
                if ($v === []) {
                    unset($a[$k]);
                    continue;
                }
                $a[$k] = $v;
            }
        }
        return $a;
    }

    /** Merge $patch into $base: maps merge, null deletes, anything else (lists included) replaces (pure). */
    public static function mergePatch(array $base, array $patch): array
    {
        foreach ($patch as $k => $v) {
            if ($v === null) {
                unset($base[$k]);
            } elseif (self::isMap($v) && isset($base[$k]) && self::isMap($base[$k])) {
                $base[$k] = self::mergePatch($base[$k], $v);
            } else {
                $base[$k] = is_array($v) && !array_is_list($v) ? self::withoutNulls($v) : $v;
            }
        }
        return $base;
    }

    // -----------------------------------------------------------------
    // Fonts (side effects)
    // -----------------------------------------------------------------

    /** @return array{0:array<string,mixed>,1:array<string,mixed>,2:bool} */
    private function fontInstall(array $state, int $i, array $op, array $ctx, bool $dryRun, array &$installed): array
    {
        if (empty($ctx['features']['fonts'])) {
            throw self::unsupported('The Font Library (font.install)');
        }
        $byCollection = isset($op['collection']);
        $activate = !array_key_exists('activate', $op) || $op['activate'] !== false;
        if ($dryRun) {
            if ($byCollection) {
                if (!is_string($op['collection']) || !is_string($op['collection_family'] ?? null)) {
                    throw self::invalid($i, 'collection and collection_family must be strings', ['field' => 'collection']);
                }
                return [$state, ['key' => 'fonts.' . $op['collection_family'], 'data' => ['collection' => $op['collection']]], true];
            }
            $spec = self::withIndex($i, static fn () => Fonts::specOf($op));
            if ($activate) {
                [$state['layer']] = self::upsertPreset($state['layer'], 'font_family', ['slug' => $spec['slug'], 'fontFamily' => $spec['font_family']], $spec['name'], $ctx);
            }
            return [$state, ['key' => 'fonts.' . $spec['slug']], true];
        }
        $made = self::withIndex($i, fn () => $this->fonts->install($op));
        $installed[] = $made;
        $slug = (string) $made['slug'];
        $state['fonts']['uninstall'] = array_values(array_diff($state['fonts']['uninstall'], [$slug]));
        $new = $made['created'] || $made['face_ids'] !== [];
        if ($new) {
            $state['fonts']['installed'] = array_values(array_unique(array_merge($state['fonts']['installed'], [$slug])));
            $state['warnings'][] = Result::blockWarning(ErrorCodes::GB_FONT_INSTALLED, ['slug' => $slug], $i);
        }
        if ($activate) {
            $preset = $made['preset'];
            [$state['layer']] = self::upsertPreset($state['layer'], 'font_family', ['slug' => $slug] + array_diff_key($preset, ['name' => 1, 'slug' => 1]), (string) $preset['name'], $ctx);
        }
        return [$state, ['key' => 'fonts.' . $slug, 'data' => ['family_id' => $made['family_id'], 'face_ids' => $made['face_ids'], 'created' => $made['created'], 'activated' => $activate]], $new];
    }

    /** @return array{0:array<string,mixed>,1:array<string,mixed>} */
    private function fontUninstall(array $state, string $slug, array $ctx): array
    {
        $customPath = ['settings', 'typography', 'fontFamilies', 'custom'];
        $list = self::get($state['layer'], $customPath);
        $at = is_array($list) ? self::indexOfSlug($list, $slug) : null;
        $info = $this->fonts->uninstall($slug);
        if ($at === null && !$info['scheduled']) {
            throw new EngineError(ErrorCodes::GB_NOT_FOUND, ['what' => 'Font family', 'id' => $slug]);
        }
        if ($at !== null) {
            array_splice($list, $at, 1);
            $state['layer'] = $list === [] ? self::remove($state['layer'], $customPath) : self::set($state['layer'], $customPath, $list);
        }
        if ($info['scheduled']) {
            $state['fonts']['uninstall'] = array_values(array_unique(array_merge($state['fonts']['uninstall'], [$slug])));
        }
        return [$state, ['key' => 'fonts.' . $slug, 'data' => ['family_id' => $info['family_id'], 'delete_at_publish' => $info['scheduled']]]];
    }

    private function undoInstalls(array $installed): void
    {
        foreach (array_reverse($installed) as $made) {
            $this->fonts->remove(['family_id' => $made['family_id'], 'created' => $made['created'], 'face_ids' => $made['face_ids']]);
        }
    }

    // -----------------------------------------------------------------
    // WordPress checks
    // -----------------------------------------------------------------

    /**
     * gb_invalid_input for keys WordPress would drop from the layer (and did not already drop from $base).
     */
    private function sanitizeCheck(array $base, array $layer, array $rows): void
    {
        if (!class_exists('\WP_Theme_JSON')) {
            return;
        }
        // Staged section styles, and the theme's block style partials as core's controller registers them
        // (class-wp-rest-global-styles-controller.php prepare_item_for_database, 7.1.5).
        $this->sections->registerSet('staged', $rows);
        if (function_exists('wp_register_block_style_variations_from_theme_json_partials')) {
            wp_register_block_style_variations_from_theme_json_partials(\WP_Theme_JSON_Resolver::get_style_variations('block'));
        }
        $pick = static fn (array $l): array => array_intersect_key($l, ['settings' => 1, 'styles' => 1]);
        $sanitized = static function (array $l) use ($pick): array {
            $raw = (new \WP_Theme_JSON($pick($l) + ['version' => \WP_Theme_JSON::LATEST_SCHEMA], 'custom'))->get_raw_data();
            return $pick(is_array($raw) ? $raw : []);
        };
        $already = self::droppedPaths($pick(self::prune($base)), $sanitized(self::prune($base)));
        $dropped = array_values(array_diff(self::droppedPaths($pick($layer), $sanitized($layer)), $already));
        if ($dropped !== []) {
            throw EngineError::invalidInput(
                'WordPress would drop ' . implode(', ', array_slice($dropped, 0, 5)) . (count($dropped) > 5 ? ' …' : '') . ' from the global styles (unknown key, unregistered block or style variation, or a state or breakpoint this block does not take)',
                ['paths' => array_slice($dropped, 0, 50)]
            );
        }
    }

    /** StyleCheck warnings for the styles written, against the kit as staged. */
    private function styleWarnings(array $layer, array $checks): array
    {
        if ($checks === []) {
            return [];
        }
        $tokens = null;
        $check = new StyleCheck(static function () use ($layer, &$tokens): array {
            if ($tokens === null) {
                // Core defaults, blocks and theme (class-wp-theme-json-resolver.php:644), then the staged layer.
                $merged = \WP_Theme_JSON_Resolver::get_merged_data('theme');
                $merged->merge(new \WP_Theme_JSON(array_intersect_key($layer, ['settings' => 1, 'styles' => 1]) + ['version' => \WP_Theme_JSON::LATEST_SCHEMA], 'custom'));
                $raw = $merged->get_raw_data();
                $tokens = GlobalStyles::tokensOf(is_array($raw) ? $raw : []);
            }
            return $tokens;
        });
        $out = [];
        foreach ($checks as $c) {
            foreach ($check->check((string) $c['block'], ['style' => $c['style']], (string) $c['path']) as $w) {
                $out[] = ['i' => (int) $c['i']] + $w;
            }
        }
        return $out;
    }

    /** @return array<string,mixed> the op context from WordPress (or the test closure) */
    private function context(): array
    {
        if ($this->context !== null) {
            return ($this->context)() + self::defaultContext();
        }
        $themePresets = [];
        $theme = \WP_Theme_JSON_Resolver::get_theme_data()->get_raw_data();
        foreach (self::TOKEN_TYPES as $type => [$path]) {
            $list = self::get(is_array($theme) ? $theme : [], array_merge(['settings'], $path, ['theme']));
            $themePresets[$type] = is_array($list) ? array_values($list) : [];
        }
        $registry = class_exists('\WP_Block_Type_Registry') ? \WP_Block_Type_Registry::get_instance() : null;
        $styles = class_exists('\WP_Block_Styles_Registry') ? \WP_Block_Styles_Registry::get_instance() : null;
        $engine = array_column($this->sections->rows(), 'name');
        $variations = [];
        try {
            $variations = (array) ($this->styles->get('variations', 'theme')['variations'] ?? []);
        } catch (EngineError $e) {
            $variations = [];
        }
        $variations = array_map(static fn ($v) => json_decode((string) wp_json_encode($v), true), $variations);
        return [
            'theme_presets' => $themePresets,
            'features' => [
                // class-wp-theme-json.php:720 (7.1); VALID_BLOCK_PSEUDO_SELECTORS (7.0).
                'responsive' => method_exists('\WP_Theme_JSON', 'get_viewport_media_queries'),
                'viewport' => method_exists('\WP_Theme_JSON', 'get_viewport_media_queries'),
                'states' => defined('\WP_Theme_JSON::VALID_BLOCK_PSEUDO_SELECTORS'),
                'fonts' => Fonts::libraryAvailable(),
            ],
            'block_pseudo' => defined('\WP_Theme_JSON::VALID_BLOCK_PSEUDO_SELECTORS') ? (array) constant('\WP_Theme_JSON::VALID_BLOCK_PSEUDO_SELECTORS') : [],
            'elements' => array_keys((array) constant('\WP_Theme_JSON::ELEMENTS')),
            'is_block' => static fn (string $b): bool => $registry !== null && $registry->is_registered($b),
            'foreign' => static fn (string $type, string $name): bool => $styles !== null && $styles->is_registered($type, $name)
                && !in_array($name, $engine, true) && !SectionStyles::isOurs($type, $name),
            'can_edit_css' => function_exists('current_user_can') && current_user_can('edit_css'),
            'variations' => $variations,
        ];
    }

    /** @return array<string,mixed> */
    private static function defaultContext(): array
    {
        return [
            'theme_presets' => [],
            'features' => ['responsive' => true, 'viewport' => true, 'states' => true, 'fonts' => true],
            'block_pseudo' => ['core/button' => [':hover', ':focus', ':focus-visible', ':active'], 'core/navigation-link' => [':hover', ':focus', ':focus-visible', ':active']],
            'elements' => ['link', 'heading', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'button', 'caption', 'cite', 'select', 'textInput'],
            'is_block' => static fn (string $b): bool => str_contains($b, '/'),
            'foreign' => static fn (string $t, string $n): bool => false,
            'can_edit_css' => true,
            'variations' => [],
        ];
    }

    private static function hasGlobalStylesPost(): bool
    {
        $post = \WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles(wp_get_theme(), false);
        return is_array($post) && !empty($post['ID']);
    }

    /** The active theme's wp_global_styles post id, created when missing (04 §11.1). */
    private static function globalStylesId(): int
    {
        // class-wp-theme-json-resolver.php:478: $create_post true creates the empty user layer post.
        $post = \WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles(wp_get_theme(), true);
        $id = is_array($post) ? (int) ($post['ID'] ?? 0) : 0;
        if ($id <= 0) {
            throw new EngineError(ErrorCodes::GB_INTERNAL, ['doc' => 'kit', 'step' => 'global_styles_post']);
        }
        if (class_exists('\WP_Theme_JSON_Resolver')) {
            \WP_Theme_JSON_Resolver::clean_cached_data();
        }
        return $id;
    }

    private static function runId(): ?string
    {
        $recorder = self::UNDO_RECORDER;
        return class_exists($recorder) && method_exists($recorder, 'currentRunId') ? $recorder::currentRunId() : null;
    }

    // -----------------------------------------------------------------
    // Pure internals
    // -----------------------------------------------------------------

    /** @return array{0:string,1:string} [type, slug] */
    private static function tokenKey(int $i, array $op): array
    {
        $type = $op['type'];
        if (!is_string($type) || !isset(self::TOKEN_TYPES[$type])) {
            throw self::invalid($i, 'type must be one of ' . implode(', ', array_keys(self::TOKEN_TYPES)), ['field' => 'type']);
        }
        $slug = $op['slug'];
        if (!is_string($slug) || preg_match(self::SLUG_PATTERN, $slug) !== 1) {
            throw self::invalid($i, 'slug must be letters, digits, "-" or "_"', ['field' => 'slug']);
        }
        return [$type, $slug];
    }

    /** @return array<string,mixed> the preset's value fields */
    private static function tokenValue(int $i, string $type, string $valueKey, mixed $value): array
    {
        if ($type === 'duotone') {
            if (!is_array($value) || count($value) < 2 || !array_is_list($value) || array_filter($value, 'is_string') !== $value) {
                throw self::invalid($i, 'a duotone value is a list of two or more colours', ['field' => 'value']);
            }
            return ['colors' => $value];
        }
        if ($type === 'font_size' && is_array($value)) {
            if (!isset($value['size']) || !is_string($value['size']) || array_diff(array_keys($value), ['size', 'fluid']) !== []) {
                throw self::invalid($i, 'a font_size value is a size string or {size, fluid}', ['field' => 'value']);
            }
            $out = ['size' => $value['size']];
            if (array_key_exists('fluid', $value)) {
                if (!is_bool($value['fluid']) && !is_array($value['fluid'])) {
                    throw self::invalid($i, 'fluid is false or {min?, max?}', ['field' => 'value.fluid']);
                }
                $out['fluid'] = $value['fluid'];
            }
            return $out;
        }
        if (!is_string($value) || trim($value) === '') {
            throw self::invalid($i, "a {$type} value is a non-empty string", ['field' => 'value']);
        }
        return [$valueKey => trim($value)];
    }

    /**
     * The layer path a style op targets, and its block: root styles, a block, an element (of a block), or a
     * block's style variation.
     *
     * @return array{0:list<string>,1:?string}
     */
    private static function styleTarget(int $i, array $op, array $ctx): array
    {
        $block = isset($op['block']) ? $op['block'] : null;
        $element = isset($op['element']) ? $op['element'] : null;
        $variation = isset($op['variation']) ? $op['variation'] : null;
        $path = ['styles'];
        if ($block !== null) {
            if (!is_string($block) || !($ctx['is_block'])($block)) {
                throw self::invalid($i, 'block type "' . (is_string($block) ? $block : '') . '" is not registered', ['field' => 'block']);
            }
            $path = ['styles', 'blocks', $block];
        }
        if ($variation !== null) {
            if ($block === null || !is_string($variation) || $variation === '') {
                throw self::invalid($i, 'variation needs block and is a style variation name', ['field' => 'variation']);
            }
            if ($element !== null) {
                throw self::invalid($i, 'give variation or element, not both', ['field' => 'element']);
            }
            $path[] = 'variations';
            $path[] = $variation;
        }
        if ($element !== null) {
            if (!is_string($element) || !in_array($element, (array) $ctx['elements'], true)) {
                throw self::invalid($i, 'element must be one of ' . implode(', ', (array) $ctx['elements']), ['field' => 'element']);
            }
            $path[] = 'elements';
            $path[] = $element;
        }
        return [$path, is_string($block) ? $block : null];
    }

    /**
     * gb_unsupported_feature for `@tablet` / `@mobile` or block pseudo states the site cannot render; a block pseudo
     * state outside VALID_BLOCK_PSEUDO_SELECTORS is gb_invalid_input (WordPress drops it).
     */
    private static function checkStyleFeatures(int $i, array $style, ?string $block, bool $inElement, array $ctx, bool $anyPath = false): void
    {
        foreach ($style as $k => $v) {
            $k = (string) $k;
            if (in_array($k, self::RESPONSIVE, true) && empty($ctx['features']['responsive'])) {
                throw self::unsupported('Responsive styles (@tablet / @mobile)');
            }
            if ($k === 'viewport' && $anyPath && empty($ctx['features']['viewport'])) {
                throw self::unsupported('settings.viewport breakpoints');
            }
            if (str_starts_with($k, ':') && !$inElement && !$anyPath) {
                if (empty($ctx['features']['states'])) {
                    throw self::unsupported('Block states (' . $k . ')');
                }
                if ($block === null || !in_array($k, (array) ($ctx['block_pseudo'][$block] ?? []), true)) {
                    $allowed = [];
                    foreach ((array) $ctx['block_pseudo'] as $b => $ps) {
                        $allowed[] = $b . ' ' . implode(' ', (array) $ps);
                    }
                    throw self::invalid($i, "{$k} is not a state WordPress renders for " . ($block ?? 'root styles') . ' (block states: ' . implode('; ', $allowed) . ')', ['field' => 'style', 'state' => $k]);
                }
            }
            if (is_array($v) && !array_is_list($v)) {
                self::checkStyleFeatures($i, $v, $block, $inElement || $k === 'elements', $ctx, $anyPath);
            }
        }
    }

    private static function isPresetPath(array $segments): bool
    {
        foreach (self::TOKEN_TYPES as [$path]) {
            if ($segments === $path) {
                return true;
            }
        }
        return false;
    }

    private static function nameOf(string $slug): string
    {
        return ucwords(str_replace(['-', '_'], ' ', $slug));
    }

    private static function px(string $v): float
    {
        $n = (float) $v;
        return str_ends_with($v, 'px') ? $n : $n * 16;
    }

    private static function indexOfSlug(array $list, string $slug): ?int
    {
        foreach (array_values($list) as $n => $p) {
            if (is_array($p) && (string) ($p['slug'] ?? '') === $slug) {
                return $n;
            }
        }
        return null;
    }

    private static function get(array $a, array $path): mixed
    {
        foreach ($path as $p) {
            if (!is_array($a) || !array_key_exists($p, $a)) {
                return null;
            }
            $a = $a[$p];
        }
        return $a;
    }

    private static function set(array $a, array $path, mixed $value): array
    {
        if ($path === []) {
            return is_array($value) ? $value : $a;
        }
        $key = array_shift($path);
        $child = isset($a[$key]) && is_array($a[$key]) && ($path === [] || !array_is_list($a[$key]) || $a[$key] === []) ? $a[$key] : [];
        $a[$key] = $path === [] ? $value : self::set($child, $path, $value);
        return $a;
    }

    /** Remove the key at $path and the maps it leaves empty. */
    private static function remove(array $a, array $path): array
    {
        $key = array_shift($path);
        if ($key === null || !array_key_exists($key, $a)) {
            return $a;
        }
        if ($path === []) {
            unset($a[$key]);
            return $a;
        }
        if (!is_array($a[$key])) {
            return $a;
        }
        $a[$key] = self::remove($a[$key], $path);
        if ($a[$key] === []) {
            unset($a[$key]);
        }
        return $a;
    }

    private static function withoutNulls(array $a): array
    {
        foreach ($a as $k => $v) {
            if ($v === null) {
                unset($a[$k]);
            } elseif (is_array($v) && !array_is_list($v)) {
                $a[$k] = self::withoutNulls($v);
            }
        }
        return $a;
    }

    private static function isMap(mixed $v): bool
    {
        return is_array($v) && $v !== [] && !array_is_list($v);
    }

    private static function canonical(mixed $v): string
    {
        static $hash = null;
        $hash ??= new BaseHash();
        return $hash->canonicalJson($v);
    }

    private static function fingerprint(array $state): string
    {
        return self::canonical([self::prune($state['layer']), SectionStyles::clean($state['rows']), $state['fonts']]);
    }

    /** Run $fn, adding the op index to an EngineError's data. */
    private static function withIndex(int $i, \Closure $fn): mixed
    {
        try {
            return $fn();
        } catch (EngineError $e) {
            if (!array_key_exists('i', $e->data())) {
                throw EngineError::make($e->errorCode(), $e->data() + ['i' => $i], $e->getMessage());
            }
            throw $e;
        }
    }

    private static function invalid(int $i, string $reason, array $data = []): EngineError
    {
        return EngineError::invalidInput("ops[{$i}]: {$reason}", $data + ['i' => $i]);
    }

    private static function unsupported(string $feature): EngineError
    {
        return new EngineError(ErrorCodes::GB_UNSUPPORTED_FEATURE, ['feature' => $feature]);
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
