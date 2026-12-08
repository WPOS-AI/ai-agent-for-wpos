<?php
/**
 * What an agent needs to know about THIS site before it plans anything.
 *
 * Computed live from WordPress and the plugin's own tables — never cached,
 * because a site changes under the agent's feet (it installed Elementor five
 * calls ago). Cheap enough: a handful of counts and option reads.
 *
 * @package WPOS\SiteMcp\Context
 */

namespace WPOS\SiteMcp\Context;

defined('ABSPATH') || exit;

final class SiteProfile
{
    /** @return array<string,mixed> */
    public static function build(): array
    {
        $theme = wp_get_theme();
        $editor = self::editor();

        return [
            'site' => [
                'name'      => get_bloginfo('name'),
                'tagline'   => get_bloginfo('description'),
                'home_url'  => home_url(),
                'language'  => get_locale(),
                'timezone'  => wp_timezone_string(),
                'permalinks' => (string) get_option('permalink_structure') ?: 'plain',
            ],
            'versions' => [
                'wordpress' => get_bloginfo('version'),
                'php'       => PHP_VERSION,
                'wpos'      => defined('WPOS_VERSION') ? WPOS_VERSION : '',
            ],
            'editor'   => $editor,
            'builders' => [
                'elementor'     => defined('ELEMENTOR_VERSION') ? ELEMENTOR_VERSION : null,
                'elementor_pro' => defined('ELEMENTOR_PRO_VERSION') ? ELEMENTOR_PRO_VERSION : null,
                'divi'          => defined('ET_BUILDER_VERSION') ? ET_BUILDER_VERSION : null,
                'woocommerce'   => defined('WC_VERSION') ? WC_VERSION : null,
                'acf'           => function_exists('acf_get_field_groups'),
            ],
            'theme' => [
                'name'     => $theme->get('Name'),
                'slug'     => $theme->get_stylesheet(),
                'version'  => (string) $theme->get('Version'),
                'template' => $theme->get_template(),
                // A child theme's own version says nothing about the theme it
                // extends, and security fixes ship in the parent.
                'parent'   => $theme->parent() ? [
                    'name'    => $theme->parent()->get('Name'),
                    'slug'    => $theme->parent()->get_stylesheet(),
                    'version' => (string) $theme->parent()->get('Version'),
                ] : null,
                'is_block' => function_exists('wp_is_block_theme') && wp_is_block_theme(),
            ],
            'active_plugins' => self::activePlugins(),
            'front_page'     => self::frontPage(),
            'content'        => self::contentCounts(),
            'menus'          => self::menus(),
            'header_footer'  => self::headerFooter(),
            'widget_library' => self::widgets(),
            'snippets'       => self::snippets(),
            // PG-001: when `changed`, PHP snippets and stored keys can't be
            // decrypted; tell the owner instead of editing snippets.
            'encryption_key' => self::encryptionKey(),
            'seo_engine'     => (string) get_option('wpos_seo_engine', ''),
            // PG-095: off by default; recommended. Change with wp_privacy_settings.
            'privacy'        => self::privacy(),
            'recommended_guides' => self::recommendedGuides($editor),
        ];
    }

    /** One paragraph for the server instructions. */
    public static function summary(): string
    {
        $p = self::build();
        $bits = [];
        $bits[] = sprintf('%s (%s)', $p['site']['name'], $p['site']['home_url']);
        $bits[] = sprintf('WordPress %s, PHP %s, WPOS %s', $p['versions']['wordpress'], $p['versions']['php'], $p['versions']['wpos']);
        $bits[] = sprintf('theme %s%s', $p['theme']['name'], $p['theme']['is_block'] ? ' (block theme)' : '');
        $bits[] = 'editor: ' . $p['editor'];
        $present = array_keys(array_filter($p['builders']));
        if ($present) {
            $bits[] = 'present: ' . implode(', ', $present);
        }
        $counts = [];
        foreach ($p['content'] as $type => $row) {
            $counts[] = sprintf('%d %s', $row['published'] + $row['draft'], $type);
        }
        if ($counts) {
            $bits[] = 'content: ' . implode(', ', array_slice($counts, 0, 6));
        }
        $bits[] = sprintf('%d WPOS widgets, %d snippets', count($p['widget_library']), $p['snippets']['total']);
        if ($p['front_page']['id']) {
            $bits[] = sprintf('front page: #%d "%s"', $p['front_page']['id'], $p['front_page']['title']);
        }
        if (!$p['privacy']['hide_user_list']) {
            $bits[] = 'user list is public (recommended: wp_privacy_settings hide_user_list)';
        }

        return implode('. ', $bits) . '.';
    }

    public static function editor(): string
    {
        $preferred = \WPOS\Chat\Settings::storedPreferredEditor();
        if ($preferred !== '') {
            return $preferred;
        }
        if (defined('ELEMENTOR_VERSION')) {
            return 'elementor';
        }
        if (defined('ET_BUILDER_VERSION')) {
            return 'divi';
        }

        return 'gutenberg';
    }

    /** @return list<string> */
    private static function recommendedGuides(string $editor): array
    {
        $guides = ['start-here', 'safety-and-billing'];
        // Block sites get the Gutenberg Engine guide while its flag is on (GB-GUIDE); Elementor sites unchanged.
        $guides[] = $editor === 'elementor' ? 'elementor-pages' : GuideLibrary::blockGuide();
        if (defined('ELEMENTOR_VERSION')) {
            $guides[] = 'wpos-widgets';
        }
        $guides[] = 'content-media';

        return $guides;
    }

    /** @return list<array{name:string,version:string,file:string}> */
    private static function activePlugins(): array
    {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $out = [];
        foreach (get_plugins() as $file => $meta) {
            if (is_plugin_active($file)) {
                $out[] = ['name' => (string) $meta['Name'], 'version' => (string) $meta['Version'], 'file' => $file];
            }
        }

        return $out;
    }

    /** @return array{mode:string,id:int,title:string,is_elementor:bool} */
    private static function frontPage(): array
    {
        $mode = (string) get_option('show_on_front', 'posts');
        $id = $mode === 'page' ? (int) get_option('page_on_front', 0) : 0;
        $post = $id ? get_post($id) : null;

        return [
            'mode'         => $mode,
            'id'           => $post ? $id : 0,
            'title'        => $post ? $post->post_title : '',
            'is_elementor' => $post ? get_post_meta($id, '_elementor_edit_mode', true) === 'builder' : false,
        ];
    }

    /** @return array<string,array{label:string,published:int,draft:int}> */
    private static function contentCounts(): array
    {
        $out = [];
        foreach (get_post_types(['public' => true], 'objects') as $type) {
            // Attachments are counted below; Elementor's internal types
            // (templates, floating buttons, landing pages) are not content.
            if ($type->name === 'attachment' || $type->name === 'elementor_library' || str_starts_with($type->name, 'e-')) {
                continue;
            }
            $counts = wp_count_posts($type->name);
            $out[$type->name] = [
                'label'     => (string) $type->labels->name,
                'published' => (int) ($counts->publish ?? 0),
                'draft'     => (int) ($counts->draft ?? 0) + (int) ($counts->pending ?? 0),
            ];
        }
        $media = wp_count_attachments();
        $total = 0;
        foreach ((array) $media as $n) {
            $total += (int) $n;
        }
        $out['attachment'] = ['label' => 'Media', 'published' => $total, 'draft' => 0];

        return $out;
    }

    /** @return list<array{id:int,name:string,items:int,locations:list<string>}> */
    private static function menus(): array
    {
        $locations = (array) get_nav_menu_locations();
        $out = [];
        foreach (wp_get_nav_menus() as $menu) {
            $out[] = [
                'id'        => (int) $menu->term_id,
                'name'      => (string) $menu->name,
                'items'     => (int) $menu->count,
                'locations' => array_values(array_keys(array_filter($locations, static fn ($id) => (int) $id === (int) $menu->term_id))),
            ];
        }

        return $out;
    }

    /** @return array<string,mixed> */
    private static function headerFooter(): array
    {
        $settings = (array) get_option('wpos_site_header_footer', []);
        $describe = static function (string $prefix) use ($settings): array {
            $id = (int) ($settings[$prefix . '_page_id'] ?? 0);
            $post = $id ? get_post($id) : null;

            return [
                'enabled' => !empty($settings[$prefix . '_enabled']) && $post !== null,
                'page_id' => $post ? $id : 0,
                'title'   => $post ? $post->post_title : '',
                'display_targets' => array_values((array) ($settings[$prefix . '_display_targets'] ?? [])),
            ];
        };

        return ['header' => $describe('header'), 'footer' => $describe('footer')];
    }

    /** @return list<array{id:int,name:string,title:string,active:bool,elementor_type:string}> */
    private static function widgets(): array
    {
        if (!class_exists(\WPOS\Database\WidgetRepository::class)) {
            return [];
        }
        $out = [];
        try {
            foreach ((new \WPOS\Database\WidgetRepository())->getAll() as $w) {
                $row = is_object($w) && method_exists($w, 'toArray') ? $w->toArray() : (array) $w;
                $name = (string) ($row['name'] ?? '');
                if ($name === '') {
                    continue;
                }
                $out[] = [
                    'id'             => (int) ($row['id'] ?? 0),
                    'name'           => $name,
                    'title'          => (string) ($row['title'] ?? $name),
                    'active'         => (bool) ($row['is_active'] ?? true),
                    'elementor_type' => 'ewb_' . $name,
                ];
            }
        } catch (\Throwable $e) {
            return [];
        }

        return $out;
    }

    /** @return array<string,mixed> */
    /** @return array{hide_user_list: bool, recommended: bool, effect: string, how: string} */
    public static function privacy(): array
    {
        return \WPOS\Security\UserListPrivacy::view() + ['how' => 'wp_privacy_settings(hide_user_list: true)'];
    }

    private static function encryptionKey(): array
    {
        try {
            $state = \WPOS\Chat\Security::encryptionKeyState();

            return [
                'changed'            => $state['changed'],
                'code'               => $state['code'],
                'detected_at'        => $state['detected_at'],
                'unreadable_options' => $state['unreadable_options'],
                'unreadable_snippets' => $state['unreadable_snippets'],
                'message'            => $state['message'],
                // Chat no longer re-mints the MCP key by itself; relay these
                // to the owner as they are.
                'reconnect'          => $state['reconnect'],
            ];
        } catch (\Throwable $e) {
            return ['changed' => false];
        }
    }

    /** @return array{total:int,active:int} */
    private static function snippets(): array
    {
        if (!class_exists(\WPOS\Database\SnippetRepository::class)) {
            return ['total' => 0, 'active' => 0];
        }
        try {
            $repo = new \WPOS\Database\SnippetRepository();

            return ['total' => $repo->count(false), 'active' => $repo->count(true)];
        } catch (\Throwable $e) {
            return ['total' => 0, 'active' => 0];
        }
    }
}
