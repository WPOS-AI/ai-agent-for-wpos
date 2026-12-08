<?php
/**
 * gb_status (03 §1.1): what this site can do with blocks. Always answers,
 * also while the engine flag is off.
 *
 * GB-FOUND built the baseline report: engine.enabled (the flag), version,
 * the WordPress and theme facts, the limits after filters, the Abilities
 * door state and the "engine is off" blocker. GB-STATUS adds feature
 * detection (features.*), the runtime, generator proofs and binding sources.
 *
 * Every feature is detected by the function, class, method or registration
 * that provides it (spec principle 8); the WordPress version is informational.
 * The release that introduced each one is noted for readers only.
 *
 * Owner after GB-FOUND: GB-STATUS.
 *
 * @package WPOS\GutenbergEngine
 */

namespace WPOS\GutenbergEngine;

defined('ABSPATH') || exit;

use WPOS\Abilities\GutenbergAbilities;
use WPOS\GutenbergEngine\Catalog\BindingSources;
use WPOS\GutenbergEngine\Catalog\BlockRegistry;

final class Status
{
    /** @var \Closure(): bool */
    private \Closure $enabled;

    /** @var \Closure(string): bool */
    private \Closure $exists;

    /**
     * @param \Closure|null $exists override of symbol detection (tests); fn(string $symbol): bool where
     *        $symbol is "fn:name", "class:Name", "method:Class::name", "const:Class::NAME" or "filter:name"
     */
    public function __construct(
        private readonly Limits $limits = new Limits(),
        ?\Closure $enabled = null,
        ?\Closure $exists = null,
        private readonly ?BlockRegistry $blocks = null,
        private readonly BindingSources $bindings = new BindingSources(),
    ) {
        $this->enabled = $enabled ?? static fn (): bool => Engine::enabled();
        $this->exists = $exists ?? static fn (string $symbol): bool => self::symbolExists($symbol);
    }

    /**
     * The 03 §1.1 features and the symbol each is detected by (all must exist). Since-versions are notes.
     */
    public const FEATURES = [
        // class-wp-block-processor.php (6.9)
        'block_processor' => ['class:WP_Block_Processor'],
        // rest-api/endpoints/class-wp-rest-template-autosaves-controller.php (6.4)
        'template_autosaves' => ['class:WP_REST_Template_Autosaves_Controller'],
        // class-wp-theme-json-resolver.php:988 inject_variations_from_block_styles_registry (6.6)
        'section_styles' => ['method:WP_Theme_JSON_Resolver::inject_variations_from_block_styles_registry'],
        // block-supports/custom-css.php:41 (7.0)
        'custom_css' => ['fn:wp_render_custom_css_support_styles'],
        // block-supports/block-visibility.php (6.9: hide a block)
        'block_visibility' => ['fn:wp_render_block_visibility_support'],
        // block-visibility.php reading WP_Theme_JSON::get_viewport_media_queries (7.1; 7.0 hid per fixed
        // viewport sizes without that method, which this does not detect)
        'block_visibility_viewport' => ['fn:wp_render_block_visibility_support', 'method:WP_Theme_JSON::get_viewport_media_queries'],
        // class-wp-theme-json.php:720, settings.viewport breakpoints (7.1)
        'viewport_settings' => ['method:WP_Theme_JSON::get_viewport_media_queries'],
        // block-supports/states.php:540 (7.1)
        'responsive_styles' => ['fn:wp_render_block_states_support', 'method:WP_Theme_JSON::get_viewport_media_queries'],
        'block_states' => ['fn:wp_render_block_states_support', 'const:WP_Theme_JSON::VALID_BLOCK_PSEUDO_SELECTORS'],
        // block-supports/custom-css.php wp_get_custom_css_state_entries (7.2-RC2 source; unverified on a release)
        'custom_css_states' => ['fn:wp_get_custom_css_state_entries'],
        // abilities-api.php:290 (6.9)
        'abilities_api' => ['fn:wp_register_ability'],
        // fonts.php:96 (6.5)
        'font_library' => ['fn:wp_register_font_collection'],
        // block-bindings/pattern-overrides.php (6.5; synced pattern overrides 6.6)
        'pattern_overrides' => ['binding:core/pattern-overrides'],
        // block-bindings.php:142 applies block_bindings_supported_attributes (6.9)
        'bindings_supported_filter' => ['fn:get_block_bindings_supported_attributes'],
        // block-supports/auto-register.php:30 (7.0)
        'auto_register' => ['fn:wp_mark_auto_generate_control_attributes'],
    ];

    /**
     * The gb_status result (contracts/tools/gb_status.json output_schema).
     *
     * @return array<string,mixed>
     */
    public function report(): array
    {
        $enabled = (bool) ($this->enabled)();
        $blockers = [];
        if (!$enabled) {
            $blockers[] = 'The Gutenberg engine is switched off on this site: set the option ' . Engine::FLAG
                . ' to true (or return true from the filter ' . Engine::FLAG . ') to use the gb_* tools.';
        }
        return [
            'engine' => ['enabled' => $enabled, 'version' => Engine::VERSION],
            'wordpress' => $this->wordpress(),
            'features' => $this->features(),
            'runtime' => $this->runtime(),
            'generators' => $this->generators(),
            'bindings' => $this->bindings->names(),
            'abilities' => [
                'registered' => $enabled && function_exists('wp_register_ability'),
                'mcp_adapter' => GutenbergAbilities::mcpPublic(),
            ],
            'limits' => [
                'max_ops' => $this->limits->maxOps('gb_apply'),
                'max_kit_ops' => $this->limits->maxOps('gb_kit'),
                'max_items' => $this->limits->maxOps('gb_publish'),
                'max_media_items' => $this->limits->maxOps('gb_media'),
                'max_request_bytes' => $this->limits->maxRequestBytes(),
                'max_blocks' => $this->limits->maxNodes(),
                'max_response_bytes' => $this->limits->maxResponseBytes(),
            ],
            'blockers' => $blockers,
        ];
    }

    /**
     * Feature detection, one boolean per 03 §1.1 feature (FEATURES), plus `block_theme` and `user_style_layer`.
     *
     * @return array<string,bool>
     */
    public function features(): array
    {
        $out = [];
        foreach (self::FEATURES as $feature => $symbols) {
            $on = true;
            foreach ($symbols as $symbol) {
                if (!($this->exists)($symbol)) {
                    $on = false;
                    break;
                }
            }
            $out[$feature] = $on;
        }
        // wp-includes/theme.php wp_is_block_theme() (5.9).
        $out['block_theme'] = ($this->exists)('fn:wp_is_block_theme') && function_exists('wp_is_block_theme') && wp_is_block_theme();
        // Whether WordPress keeps a user style layer (wp_global_styles) for the active theme: the one feature no
        // symbol tells apart (6.9 has none for a theme without theme.json, 7.0+ always does), so it is
        // Kit\GlobalStyles::userLayerAvailable(), which gates gb_kit (gb_unsupported_feature, 03 §6).
        $out['user_style_layer'] = Kit\GlobalStyles::userLayerAvailable();
        return $out;
    }

    /**
     * Whether a detection symbol exists on this site.
     */
    public static function symbolExists(string $symbol): bool
    {
        [$kind, $name] = explode(':', $symbol, 2) + [1 => ''];
        switch ($kind) {
            case 'fn':
                return function_exists($name);
            case 'class':
                return class_exists($name, false) || class_exists($name);
            case 'method':
                [$class, $method] = explode('::', $name, 2) + [1 => ''];
                return class_exists($class) && method_exists($class, $method);
            case 'const':
                [$class, $const] = explode('::', $name, 2) + [1 => ''];
                return class_exists($class) && defined($class . '::' . $const);
            case 'binding':
                return (new BindingSources())->has($name);
        }
        return false;
    }

    /**
     * runtime.* (02 §5.2, §5.4): a gb-runtime token can be signed when the site has an MCP API key and the
     * runtime page is served (Validate\RuntimeScreen hooks admin_post[_nopriv]_wpos_gb_runtime). The last
     * accepted job result is Validate\RuntimeHost::lastUse() (recorded by Materializer::accept() and
     * gb_validate's results), null before any.
     *
     * @return array{mintable:bool,last_used_at:?string,last_used_via:?string,served:bool}
     */
    private function runtime(): array
    {
        $key = class_exists('\WPOS\Chat\Security') && function_exists('get_option')
            && \WPOS\Chat\Security::getMcpApiKey() !== '';
        // wp-admin/admin-post.php dispatches admin_post_nopriv_{action} / admin_post_{action} (02 §5.1).
        $served = function_exists('has_action')
            && has_action('admin_post_nopriv_wpos_gb_runtime') !== false
            && has_action('admin_post_wpos_gb_runtime') !== false;
        $last = \WPOS\GutenbergEngine\Validate\RuntimeHost::lastUse();
        return ['mintable' => $key && $served, 'last_used_at' => $last['at'] ?? null, 'last_used_via' => in_array($last['via'] ?? null, ['server_browser', 'spa', 'ci'], true) ? $last['via'] : null, 'served' => $served];
    }

    /**
     * generators.* (02 §3, §4): the block library version, and the registered generator blocks whose
     * fingerprint is proven / unproven for it. Nothing is proven before GB-GEN-PROOF records proofs.
     *
     * @return array{block_library:string,proven:list<string>,unproven:list<string>}
     */
    private function generators(): array
    {
        if (!class_exists('\WP_Block_Type_Registry')) {
            return ['block_library' => '', 'proven' => [], 'unproven' => []];
        }
        $registry = $this->blocks ?? new BlockRegistry($this->bindings);
        $proven = [];
        $unproven = [];
        foreach (BlockRegistry::generatorBlocks() as $name) {
            $facts = $registry->type($name);
            if ($facts === null) {
                continue;
            }
            if ($facts['generator_proven']) {
                $proven[] = $name;
            } else {
                $unproven[] = $name;
            }
        }
        return ['block_library' => $registry->blockLibraryVersion(), 'proven' => $proven, 'unproven' => $unproven];
    }

    /** @return array<string,mixed> wordpress.* (03 §1.1); version is informational only. */
    private function wordpress(): array
    {
        if (!function_exists('get_bloginfo')) {
            return ['version' => '', 'block_theme' => false, 'theme' => '', 'template_parts' => false, 'block_templates' => false];
        }
        // wp-includes/theme.php: wp_is_block_theme(), current_theme_supports() (01 §1.2).
        $block = function_exists('wp_is_block_theme') && wp_is_block_theme();
        return [
            'version' => (string) get_bloginfo('version'),
            'block_theme' => $block,
            'theme' => (string) get_stylesheet(),
            'template_parts' => $block || current_theme_supports('block-template-parts'),
            'block_templates' => $block || current_theme_supports('block-templates'),
        ];
    }
}
