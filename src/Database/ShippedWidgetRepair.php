<?php
/**
 * Shipped Widget Repair
 *
 * @package WPOS
 */

namespace WPOS\Database;

defined('ABSPATH') || exit;

/**
 * Puts the corrected templates back on shipped widgets that still carry the
 * pre-H8 copy.
 *
 * H8 fixed the sample widget and the ten seed widgets (they used the sandbox-
 * blocked `|raw` / `|truncate` and read bare variables), but only in the code
 * that inserts them. A row inserted before the fix — every existing site, and
 * every sandbox built from an older snapshot — kept the broken template, so a
 * "fresh" sandbox still showed "Widget Error (HTML)" for the sample widget.
 *
 * A row is repaired only when its templates are byte-for-byte the ones that
 * shipped (a fingerprint match), so a widget anyone has edited is never
 * touched. Its config is replaced too when that is also untouched. Updates go
 * through WidgetRepository, so the old version is kept as a revision.
 */
class ShippedWidgetRepair {

    /**
     * Fingerprints (see templatesFingerprint()) of the templates each shipped
     * widget had before the H8 fix. Recomputed from the legacy fixtures by
     * tests/Api/Widget/ShippedWidgetRepairTest.
     */
    const LEGACY_TEMPLATES = [
        'sample_widget' => '91315c5f3c3b1e97757919567b4d50fa58d0a2ab',
        'posts_grid' => '89d168d967e229c799195f1585ee47cb6d2925b2',
        'team_members' => 'bd2cf89330421dbfbac0dba13dd39081c592affc',
        'testimonials' => '3a6bb217f0980ab36a4bd99a3bdbab407e08deed',
        'pricing_table' => '5366c684e9841dccce6aa822ddeb2665b7ef7756',
        'faq_accordion' => '7e21f15fd3bebc055d8717a2045464d0baa8ae6a',
        'cta_banner' => 'd2d3f907483bb44b056f5a36d30942d2f6cded23',
        'icon_box' => '0947cbcab3bbc253af70ca298bfe074056708f3f',
        'logo_carousel' => '39cc36e5a0abaa0dde6600a1216bd4ce65621055',
        'contact_info' => '4978b13acf7866edfb82fdce002b986ce9f66135',
        'social_icons' => 'f5c1c6d62f250b5d14fceca0d670d8c722f88bec',
    ];

    /**
     * Fingerprints (see configFingerprint()) of the configs each shipped widget
     * had before the H8 fix.
     */
    const LEGACY_CONFIGS = [
        'sample_widget' => '8654651b3589f4e8dd1c404e057e711d22d56865',
        'posts_grid' => 'fdd9dae4f8c1004c753a6e07ac4a05dadbadcb1e',
        'team_members' => '029a5aa794fdbcc72007160b7c6736cc4ebd60a4',
        'testimonials' => '1c603d857a88f5a11c7470fabb1802a4a16d7804',
        'pricing_table' => 'ad5f9dccac0f7f27fca121f757e7a6ecd7f03d7e',
        'faq_accordion' => 'cdad9bf9f8d12c97920dfbf30119e046b80140ff',
        'cta_banner' => 'bda446986174ee2f347f77a791035803a600b5a0',
        'icon_box' => 'aa2604c369f4b11ede79ba75914d865bf68377b3',
        'logo_carousel' => 'f024ef1fff4f36dbfb2f77761cf5049e362a75cb',
        'contact_info' => '3839a690fd11cf90a28939a60f1bdb72536d3a07',
        'social_icons' => '0ca94eda0b68ffeb614efc50c83fd7f783f1b652',
    ];

    /**
     * Repair every shipped widget still carrying its pre-H8 templates.
     *
     * @return string[] Names of the widgets repaired.
     */
    public static function run(): array {
        if (!Schema::tableExists(Schema::TABLE_WIDGETS)) {
            return [];
        }

        global $wpdb;
        $table = Schema::widgetsTable();
        $names = array_keys(self::LEGACY_TEMPLATES);
        $placeholders = implode(', ', array_fill(0, count($names), '%s'));

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema, placeholders built above
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id, name, templates, config FROM {$table} WHERE name IN ({$placeholders})", $names), ARRAY_A);
        if (empty($rows)) {
            return [];
        }

        $current = self::currentDefinitions();
        $repository = new WidgetRepository();
        $repaired = [];

        foreach ($rows as $row) {
            $name = $row['name'];
            $templates = json_decode((string) $row['templates'], true);
            if (!is_array($templates) || !isset($current[$name])
                || !hash_equals(self::LEGACY_TEMPLATES[$name], self::templatesFingerprint($templates))) {
                continue;
            }

            $update = ['templates' => $current[$name]['templates']];

            $config = json_decode((string) $row['config'], true);
            if (is_array($config) && hash_equals(self::LEGACY_CONFIGS[$name], self::configFingerprint($config))) {
                $update['config'] = $current[$name]['config'];
            }

            if ($repository->update((int) $row['id'], $update)) {
                $repaired[] = $name;
            }
        }

        return $repaired;
    }

    /**
     * What each shipped widget is now: name => [templates, config].
     *
     * @return array<string, array{templates: array, config: array}>
     */
    public static function currentDefinitions(): array {
        $sample = Migrator::sampleWidget();
        $definitions = [$sample['name'] => ['templates' => $sample['templates'], 'config' => $sample['config']]];

        foreach ((new WidgetSeeder(new WidgetRepository()))->getWidgets() as $widget) {
            $definitions[$widget['name']] = ['templates' => $widget['templates'], 'config' => $widget['config']];
        }

        return $definitions;
    }

    /**
     * Fingerprint of a widget's html/css/js, insensitive to line endings.
     */
    public static function templatesFingerprint(array $templates): string {
        $parts = [];
        foreach (['html', 'css', 'js'] as $key) {
            $parts[] = str_replace("\r\n", "\n", (string) ($templates[$key] ?? ''));
        }
        return sha1(implode("\n\0\n", $parts));
    }

    /**
     * Fingerprint of a widget's decoded config.
     */
    public static function configFingerprint(array $config): string {
        return sha1((string) json_encode($config));
    }
}
