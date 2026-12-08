<?php
/**
 * The staged kit (01 §6, D8, decision I): option wpos_gb_kit_staged =
 * {layer, base_live_hash, run_id, user_id, at, stylesheet, fonts: {installed, uninstall}}, kit_hash, staleness.
 *
 * - One staged kit per site and theme: the option names its `stylesheet`; a staged kit of another theme is not
 *   this theme's (staged() is null) and gb_kit treats it as stale (KitOps), so it is never overwritten silently.
 * - `base_live_hash` = first 16 hex of sha256( live post_content ) of the active theme's wp_global_styles post
 *   when staging started ('' when there is no post), the formula GB-KITREAD's GlobalStyles used before this was
 *   built (WORKPLAN gaps P2 58). A live change after staging (the Site Editor saved) makes it differ: stale.
 * - kit_hash = BaseHash::kit( stylesheet, live post_content, staged layer or null ) (01 §6).
 * - `fonts.installed` lists the families gb_kit installed for this staged kit (live and inert until referenced,
 *   decision J; gb_discard reports them), `fonts.uninstall` the families gb_publish of the kit deletes.
 *
 * The live user layer is the wp_global_styles post of WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles()
 * (wp-includes/class-wp-theme-json-resolver.php:478, 7.1.5), never created by a read.
 *
 * Owner: GB-KIT. Spec: 01 §6, D8.
 *
 * @package WPOS\GutenbergEngine\Kit
 */

namespace WPOS\GutenbergEngine\Kit;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Document\BaseHash;
use WPOS\GutenbergEngine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Staging
{
    public const OPTION = GlobalStyles::STAGED_OPTION;

    /**
     * @param \Closure|null $env fn(): array{stylesheet:string, live:string} — the active stylesheet and the live
     *                           wp_global_styles post_content (tests); default WordPress
     */
    public function __construct(
        private readonly BaseHash $hash = new BaseHash(),
        private readonly ?\Closure $env = null,
    ) {
    }

    /**
     * The staged option of the active theme, or null when nothing is staged (or the staged kit belongs to another
     * theme, see foreignTheme()). gb_corrupt_data when the option does not decode.
     *
     * @return array<string,mixed>|null
     */
    public function staged(): ?array
    {
        $value = $this->option();
        if ($value === null) {
            return null;
        }
        $theme = $this->env()['stylesheet'];
        if (isset($value['stylesheet']) && is_string($value['stylesheet']) && $value['stylesheet'] !== $theme) {
            return null;
        }
        return $value;
    }

    /**
     * Stage $layer for $runId; returns the new kit_hash. The base_live_hash of an existing staged kit is kept
     * unless $rebase (draft adopt / reset, or a first stage); $fonts replaces the font lists when given.
     *
     * @param array<string,mixed> $layer
     * @param array{installed?:list<string>,uninstall?:list<string>}|null $fonts
     */
    public function stage(array $layer, string $runId, bool $rebase = false, ?array $fonts = null): string
    {
        $env = $this->env();
        $current = $this->staged();
        $base = !$rebase && $current !== null && is_string($current['base_live_hash'] ?? null)
            ? (string) $current['base_live_hash']
            : self::liveHashOf($env['live']);
        $previousFonts = is_array($current['fonts'] ?? null) ? $current['fonts'] : [];
        $fonts ??= $previousFonts;
        $value = [
            'layer' => $layer,
            'base_live_hash' => $base,
            'run_id' => $runId,
            'user_id' => function_exists('get_current_user_id') ? (int) get_current_user_id() : 0,
            'at' => gmdate('Y-m-d\TH:i:s\Z'),
            'stylesheet' => $env['stylesheet'],
            'fonts' => [
                'installed' => array_values(array_unique(array_map('strval', (array) ($fonts['installed'] ?? [])))),
                'uninstall' => array_values(array_unique(array_map('strval', (array) ($fonts['uninstall'] ?? [])))),
            ],
        ];
        // Not autoloaded: only engine calls and previews read it (wp-includes/option.php update_option).
        update_option(self::OPTION, $value, false);
        return $this->kitHashOf($layer);
    }

    /**
     * The current kit_hash (BaseHash::kit, 01 §6).
     */
    public function kitHash(): string
    {
        $staged = $this->staged();
        return $this->kitHashOf($staged !== null && is_array($staged['layer'] ?? null) ? $staged['layer'] : null);
    }

    /**
     * Drop the staged kit.
     */
    public function clear(): void
    {
        delete_option(self::OPTION);
    }

    // -----------------------------------------------------------------
    // Added by GB-KIT (not in the GB-FOUND interface table)
    // -----------------------------------------------------------------

    /** kit_hash of $layer staged for the active theme against the live layer as it is now. */
    public function kitHashOf(?array $layer): string
    {
        $env = $this->env();
        return $this->hash->kit($env['stylesheet'], $env['live'], $layer);
    }

    /** True when the staged kit's base_live_hash no longer matches the live layer (01 §6). */
    public function isStale(?array $staged = null): bool
    {
        $staged ??= $this->staged();
        if ($staged === null) {
            return false;
        }
        $base = $staged['base_live_hash'] ?? null;
        if (!is_string($base) || $base === '') {
            return false;
        }
        return !hash_equals(self::liveHashOf($this->env()['live']), $base);
    }

    /** The stylesheet of a staged kit that belongs to another theme than the active one, else null. */
    public function foreignTheme(): ?string
    {
        $value = $this->option();
        if ($value === null || !isset($value['stylesheet']) || !is_string($value['stylesheet'])) {
            return null;
        }
        return $value['stylesheet'] !== $this->env()['stylesheet'] ? $value['stylesheet'] : null;
    }

    /** The font lists of the staged kit: {installed: list, uninstall: list}. */
    public function fonts(): array
    {
        $staged = $this->staged();
        $fonts = is_array($staged['fonts'] ?? null) ? $staged['fonts'] : [];
        return [
            'installed' => array_values(array_map('strval', (array) ($fonts['installed'] ?? []))),
            'uninstall' => array_values(array_map('strval', (array) ($fonts['uninstall'] ?? []))),
        ];
    }

    /** base_live_hash of a live post_content: first 16 hex of its sha256 (pure). */
    public static function liveHashOf(string $livePostContent): string
    {
        return substr(hash('sha256', $livePostContent), 0, BaseHash::LENGTH);
    }

    // -----------------------------------------------------------------

    /** @return array<string,mixed>|null the option decoded whatever its theme; gb_corrupt_data when it does not decode */
    private function option(): ?array
    {
        if (!function_exists('get_option')) {
            return null;
        }
        $raw = get_option(self::OPTION, null);
        if ($raw === null || $raw === false || $raw === '') {
            return null;
        }
        $value = is_string($raw) ? json_decode($raw, true) : $raw;
        if (!is_array($value) || !is_array($value['layer'] ?? null)) {
            throw new EngineError(ErrorCodes::GB_CORRUPT_DATA, ['what' => 'staged kit', 'reason' => 'the option is not a staged layer']);
        }
        return $value;
    }

    /** @return array{stylesheet:string, live:string} */
    private function env(): array
    {
        if ($this->env !== null) {
            $e = ($this->env)();
            return ['stylesheet' => (string) ($e['stylesheet'] ?? ''), 'live' => (string) ($e['live'] ?? '')];
        }
        $stylesheet = function_exists('get_stylesheet') ? (string) get_stylesheet() : '';
        $live = '';
        if (class_exists('\WP_Theme_JSON_Resolver') && function_exists('wp_get_theme')) {
            // class-wp-theme-json-resolver.php:478; $create_post false: reading never creates the post.
            $post = \WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles(wp_get_theme(), false);
            $live = is_array($post) ? (string) ($post['post_content'] ?? '') : '';
        }
        return ['stylesheet' => $stylesheet, 'live' => $live];
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
