<?php
/**
 * What a full-site transfer considers part of "the site".
 *
 * The old transfer carried what WPOS itself had made — pages, posts, the
 * plugin's own tables, Elementor's kit — and left the rest of the WordPress
 * behind. That is defensible for "bring my agent's work with me" and wrong for
 * what people actually paste a migration key expecting: the site, as it looks,
 * on the new address. A theme, a menu, a footer widget, a category, an uploaded
 * image and a settings page are not decoration around the content; without them
 * the content arrives and the SITE does not.
 *
 * So the rule inverted. It used to be an allowlist of the few things known to
 * travel safely; it is now a denylist of the few things that must NOT travel,
 * and everything else goes. This class is that denylist, in one place, because
 * the question "does this cross?" is asked from five different files and used
 * to be answered differently by each.
 *
 * The things that still do not cross, and why:
 *
 *   users, roles      A user row is a credential. Copying them hands the
 *                     destination's admin seat to whoever owned the source, or
 *                     overwrites it with an account nobody here can log into.
 *                     Post authorship is matched by email where a matching user
 *                     already exists and falls back to the importing admin.
 *   this install's    site url, home url, the MCP key, the licence, the site id.
 *   identity          A copy of those makes the destination claim to BE the
 *                     source: it would validate as it, spend as it, and be
 *                     reachable at an address it is not at.
 *   licence keys of   The plugin FILES cross because a site cannot run without
 *   other plugins     them; the seat was bought once and stays where it was.
 *   machine state     cron schedules, transients, caches, rewrite rules, version
 *                     stamps. All re-derived here, and all describing a
 *                     different machine.
 *
 * @package WPOS
 */

namespace WPOS\Chat\Transfer;

if (!defined('ABSPATH')) {
    exit;
}

class Inventory {

    /**
     * Every post type whose rows are part of the site.
     *
     * Built from what is REGISTERED rather than from a list, because the list
     * is unknowable: a site's content lives in whatever types its plugins
     * invented — `product`, `tribe_events`, `acf-field-group`, `brizy_template`
     * — and naming them one by one guarantees that the next site migrates
     * without the half that mattered.
     *
     * The denylist is short and every entry is machine state:
     *
     *   revision              a post's own history. Multiplies the payload by
     *                         ten and restores nothing the user can see.
     *   oembed_cache          a cache, keyed on this install's urls.
     *   customize_changeset   an unsaved customiser draft.
     *   user_request          GDPR export/erase jobs belonging to users who are
     *                         not crossing.
     *   scheduled-action      Action Scheduler's queue: work items for a
     *                         machine, several hundred thousand rows on a busy
     *                         WooCommerce, and all of it already done.
     *
     * `attachment` IS here — deliberately. It is how a media library crosses,
     * and leaving it out is what made every migrated site point its images back
     * at a source that was about to be switched off.
     */
    public static function postTypes(): array {
        $deny = [
            'revision',
            'oembed_cache',
            'customize_changeset',
            'user_request',
            'scheduled-action',
        ];

        $types = array_values(array_diff(array_keys(get_post_types([], 'names')), $deny));

        /* Types that only exist while their plugin is running. On the SOURCE
           they are registered, so they are already in the list above; this is
           for the destination, which asks the same question in a request where
           Elementor was activated moments ago and its `init` has been and gone.
           Named explicitly so the clear-before-import covers them. */
        foreach (['page', 'post', 'attachment', 'nav_menu_item', 'wp_block',
                  'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation',
                  'elementor_library', 'e-landing-page'] as $type) {
            if (!in_array($type, $types, true)) {
                $types[] = $type;
            }
        }

        /** Filter the post types a site transfer carries. */
        return array_values(array_unique((array) apply_filters('wpos_transfer_post_types', $types)));
    }

    /**
     * The post types THIS transfer is really dealing with.
     *
     * Not postTypes(), and the difference is a bug that only appears on the
     * destination. get_post_types() answers from what was registered on `init`
     * — which fired long before this REST request. Elementor and WooCommerce
     * are installed and activated moments earlier in the same request, so their
     * code is loaded but their `init` has been and gone: the types they
     * register do not exist yet and will not until the next page load.
     *
     * The payload has no such problem. It was built on the SOURCE, where every
     * plugin had been running all along, so it names every type that is really
     * in play. Read it from there.
     */
    public static function typesInPlay(array $payload): array {
        $types = self::postTypes();
        foreach (($payload['posts'] ?? []) as $p) {
            $type = (string) ($p['type'] ?? '');
            if ($type !== '' && !in_array($type, $types, true)) {
                $types[] = $type;
            }
        }
        foreach ((array) ($payload['post_types'] ?? []) as $type) {
            $type = (string) $type;
            if ($type !== '' && !in_array($type, $types, true)) {
                $types[] = $type;
            }
        }
        return $types;
    }

    /**
     * The taxonomies whose terms cross.
     *
     * Everything registered, minus the one WordPress keeps for a link manager
     * it has not shipped a UI for since 3.5. `nav_menu` is the important one: a
     * menu IS a term, its items are posts, and a transfer that skipped
     * taxonomies delivered a site with a header and nothing in it.
     */
    public static function taxonomies(): array {
        $deny = ['link_category'];
        $taxes = array_values(array_diff(array_keys(get_taxonomies([], 'names')), $deny));

        foreach (['category', 'post_tag', 'nav_menu'] as $tax) {
            if (!in_array($tax, $taxes, true)) {
                $taxes[] = $tax;
            }
        }

        /** Filter the taxonomies a site transfer carries. */
        return array_values(array_unique((array) apply_filters('wpos_transfer_taxonomies', $taxes)));
    }

    /**
     * Post meta keys that describe THIS install rather than the post.
     *
     * Everything else travels — builder payloads, SEO fields, ACF values, the
     * lot — because a meta key this code does not recognise is far more likely
     * to be the page's configuration than it is to be junk.
     *
     * `_thumbnail_id` is NOT here any more, and that is the media library
     * arriving: it names an attachment, attachments now cross as posts, and the
     * import re-points it through the same id map as every other reference.
     * Skipping it meant re-fetching every featured image over HTTP one at a
     * time — the slowest part of the old transfer, and the first thing to be
     * dropped when it ran out of budget.
     */
    public static function skippedPostMeta(): array {
        return [
            '_edit_lock',
            '_edit_last',
            '_wp_old_slug',
            '_wp_old_date',
            '_wp_trash_meta_status',
            '_wp_trash_meta_time',
            '_wp_trash_meta_comments_status',
            /* Elementor's compiled-CSS pointer: names a file under the SOURCE's
               uploads that this install does not have. Elementor recompiles on
               first view once it is absent; left behind, the page loads a
               stylesheet that 404s and renders unstyled. */
            '_elementor_css',
            /* Where THIS install's copy of the post came from. A source that
               was itself migrated into carries its own source's stamp; sent
               on, it would make the destination match against a site it has
               never heard of. The destination stamps its own. */
            SourceRef::META_KEY,
        ];
    }

    /**
     * Post meta whose VALUE is a post id and has to be re-pointed on arrival.
     *
     * A number in meta is the commonest silent breakage in a migration: it
     * lands unchanged, still points at 4213, and 4213 on this install is
     * somebody else's page. These are the ones WordPress and the builders use.
     *
     * @return array<int,string> meta keys holding a single post/attachment id.
     */
    public static function postIdMeta(): array {
        return [
            '_thumbnail_id',
            '_menu_item_object_id',
            '_menu_item_menu_item_parent',
            '_product_image_gallery',
            '_elementor_template_id',
        ];
    }

    /**
     * Options that must never cross, whatever else does.
     *
     * Three kinds, and mixing them up is how a migration used to end with a
     * destination that believed it was the source:
     *
     *   IDENTITY   siteurl/home decide what URL this WordPress thinks it lives
     *              at. Copied, the destination redirects every request to the
     *              source — the single most destructive option on the table.
     *   CREDENTIAL this plugin's own licence, MCP key and site id, plus every
     *              other plugin's licence. The files cross; the seat does not.
     *   MACHINE    cron, transients, caches, rewrite rules, db version, the
     *              user table's role map. All re-derived, all local.
     *
     * @return array{exact:array<int,string>, prefix:array<int,string>, contains:array<int,string>}
     */
    public static function optionDenylist(): array {
        global $wpdb;

        return [
            'exact' => [
                // Identity — where this WordPress is.
                'siteurl', 'home', 'upload_path', 'upload_url_path', 'blog_public',
                // Who runs it.
                'admin_email', 'new_admin_email', 'users_can_register', 'default_role',
                $wpdb->prefix . 'user_roles', 'user_count', 'admin_email_lifespan',
                // What is installed here, which the plugin and theme passes decide.
                'active_plugins', 'active_sitewide_plugins', 'recently_activated',
                'stylesheet', 'template', 'current_theme', 'theme_switched',
                'uninstall_plugins',
                // Machine state.
                'cron', 'db_version', 'initial_db_version', 'db_upgraded',
                'rewrite_rules', 'recently_edited', 'can_compress_scripts',
                'fresh_site', 'auto_update_core_dev', 'auto_update_core_minor',
                'auto_update_core_major', 'auto_update_plugins', 'auto_update_themes',
                // Mail and FTP credentials belonging to the source's host.
                'mailserver_url', 'mailserver_login', 'mailserver_pass', 'mailserver_port',
                'ftp_credentials',
            ],
            'prefix' => [
                '_transient', '_site_transient',
                /* This plugin's entire option namespace. It holds the licence
                   key, the MCP key, the backend site id and the chat pointers —
                   the DESTINATION's own, which a transfer must leave exactly
                   alone. Copying them is how a migrated install ended up
                   authenticating as the site it had just copied. */
                'widget_wpcursor', // pre-rename widget option namespace (old name kept so it never crosses)
            ],
            'contains' => [
                'license', 'licence', 'api_key', 'apikey', 'secret_key',
                '_cache', 'log_', '_scheme_', 'remote_info', 'edd_sl_',
            ],
        ];
    }

    /** True when this option name must not cross. */
    public static function optionIsExcluded(string $key): bool {
        /* The few entries under this plugin's namespace that are SITE CONTENT
           rather than this install's identity: which page is the header and
           the footer, which page a post type is templated with, where widgets
           are previewed. The `wpos_` prefix below would otherwise take
           them with the licence and the keys — and a migrated site came up
           with its header and footer pages present and nothing rendering them.
           The clone engine carries the same list (Migration\Finalise); the ids
           inside are re-pointed on arrival by IdRemapper::siteOwnedOption.
           Still subject to the filter, like everything else. */
        if (in_array($key, IdRemapper::SITE_OWNED_OPTIONS, true)) {
            return (bool) apply_filters('wpos_transfer_option_excluded', false, $key);
        }

        /* This plugin's own namespace: every `wpcursor*` option and the new
           name of each (RenameMigration::ownsOption). Options that were
           `wpos_*` all along (SEO engine, Gutenberg engine, Site Agents)
           are site content and cross, as they always did. */
        if (\WPOS\Core\RenameMigration::ownsOption($key)) {
            return true;
        }

        $deny = self::optionDenylist();

        if (in_array($key, $deny['exact'], true)) {
            return true;
        }
        foreach ($deny['prefix'] as $prefix) {
            if (strpos($key, $prefix) === 0) {
                return true;
            }
        }
        foreach ($deny['contains'] as $needle) {
            if (strpos($key, $needle) !== false) {
                return true;
            }
        }

        /** Filter whether one option crosses. */
        return (bool) apply_filters('wpos_transfer_option_excluded', false, $key);
    }
}
