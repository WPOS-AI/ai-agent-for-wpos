<?php
/**
 * Transient cache for widget schemas keyed by Elementor version + active
 * plugin set (02 §3.3; port of V3 Abilities TransientKeys and the
 * WidgetCatalogue cache key).
 *
 * The fingerprint covers, besides the spec minimum (Elementor version and the
 * active plugins with their versions), what else changes a stack without a
 * plugin update: Elementor Pro's version, must-use plugins and drop-ins, the
 * active theme, the locale (labels are translated), Elementor's active
 * experiments (they register controls) and the active breakpoints (they
 * decide the responsive keys). A schema is stored under a key derived from
 * the fingerprint, so any change misses.
 *
 * The locale is the one input that differs between requests of one site
 * (each user's admin language), so it does not evict: the index option
 * records the site fingerprint (every input but the locale) and the keys
 * written under it, whatever their locale. The first write under a new site
 * fingerprint deletes every old key; the oldest beyond MAX_KEYS go first.
 * Schemas are stored as deflated JSON (a full site is ~22 MB of JSON, about
 * a tenth once deflated).
 *
 * @package WPOS\ElementorEngine\Driver\V3\Schema
 */

namespace WPOS\ElementorEngine\Driver\V3\Schema;

defined('ABSPATH') || exit;

final class SchemaCache
{
    /** Stored format; part of the fingerprint (a new format never reads old entries). */
    public const FORMAT = 3;

    /** Transient name stem (Core\Uninstaller removes `wpos_*` transients). */
    public const PREFIX = 'wpos_el_schema_';

    /** Lifetime of a cached schema (12 h). */
    public const TTL = 43200;

    /** Most keys kept in the index; the oldest are deleted first. */
    public const MAX_KEYS = 300;

    private ?string $fingerprint = null;

    private ?string $siteFingerprint = null;

    /** @var \Closure():array<string,mixed> */
    private \Closure $inputs;

    /**
     * @param CacheStore $store persistence (transients by default)
     * @param callable|null $inputs callable(): array of fingerprint inputs; null = read WordPress and Elementor
     */
    public function __construct(private readonly CacheStore $store = new TransientStore(), ?callable $inputs = null)
    {
        $this->inputs = $inputs !== null ? \Closure::fromCallable($inputs) : \Closure::fromCallable([self::class, 'siteInputs']);
    }

    /** Cache key for $type under the current fingerprint. */
    public function key(string $type): string
    {
        return self::PREFIX . md5($this->fingerprint() . '|' . $type);
    }

    /** @return array<string,mixed>|null */
    public function get(string $type): ?array
    {
        $stored = $this->store->read($this->key($type));
        if (!is_array($stored) || ($stored['fingerprint'] ?? null) !== $this->fingerprint()
            || ($stored['type'] ?? null) !== $type) {
            return null;
        }
        if (is_string($stored['z'] ?? null)) {
            $schema = self::unpack($stored['z']);
            return is_array($schema) ? $schema : null;
        }
        return is_array($stored['schema'] ?? null) ? $stored['schema'] : null;
    }

    /** @param array<string,mixed> $schema */
    public function put(string $type, array $schema): void
    {
        $fingerprint = $this->fingerprint();
        $site = $this->siteFingerprint();
        $key = $this->key($type);
        $index = $this->store->readIndex();
        $keys = is_array($index['keys'] ?? null) ? array_values(array_filter($index['keys'], 'is_string')) : [];
        if (($index['site'] ?? null) !== $site) {
            // The site changed (or the index predates FORMAT 2): no old entry can be read again.
            foreach ($keys as $old) {
                $this->store->delete($old);
            }
            $keys = [];
        }
        if (!in_array($key, $keys, true)) {
            $keys[] = $key;
        }
        while (count($keys) > self::MAX_KEYS) {
            $this->store->delete((string) array_shift($keys));
        }
        $entry = ['fingerprint' => $fingerprint, 'type' => $type];
        $packed = self::pack($schema);
        if ($packed !== null) {
            $entry['z'] = $packed;
        } else {
            $entry['schema'] = $schema;
        }
        $this->store->write($key, $entry, self::TTL);
        $this->store->writeIndex(['site' => $site, 'keys' => $keys]);
    }

    /**
     * Fingerprint of every input but the locale: what decides whether the
     * entries of other locales are still valid.
     */
    public function siteFingerprint(): string
    {
        if ($this->siteFingerprint === null) {
            $inputs = ($this->inputs)();
            $inputs = is_array($inputs) ? $inputs : [];
            unset($inputs['locale']);
            $this->siteFingerprint = md5(self::canonical(['format' => self::FORMAT] + $inputs));
        }
        return $this->siteFingerprint;
    }

    /**
     * base64 of deflated JSON (text: transients are serialized into a
     * longtext column), or null when zlib or JSON encoding is unavailable.
     *
     * @param array<string,mixed> $schema
     */
    private static function pack(array $schema): ?string
    {
        if (!function_exists('gzdeflate')) {
            return null;
        }
        $json = json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        $deflated = is_string($json) ? gzdeflate($json, 6) : false;
        return is_string($deflated) ? base64_encode($deflated) : null;
    }

    /** @return mixed the decoded schema, or null */
    private static function unpack(string $packed)
    {
        if (!function_exists('gzinflate')) {
            return null;
        }
        $deflated = base64_decode($packed, true);
        $json = is_string($deflated) ? @gzinflate($deflated) : false;
        return is_string($json) ? json_decode($json, true) : null;
    }

    /** Elementor version + active plugins fingerprint. */
    public function fingerprint(): string
    {
        if ($this->fingerprint === null) {
            $inputs = ($this->inputs)();
            $this->fingerprint = md5(self::canonical(['format' => self::FORMAT] + (is_array($inputs) ? $inputs : [])));
        }
        return $this->fingerprint;
    }

    /**
     * Unambiguous, key-order independent text of a value (length-prefixed
     * scalars, maps sorted by key; lists keep their order).
     *
     * @param mixed $value
     */
    public static function canonical($value): string
    {
        if (is_array($value)) {
            if (!array_is_list($value)) {
                ksort($value, SORT_STRING);
            }
            $out = '[' . count($value) . ':';
            foreach ($value as $key => $item) {
                $out .= self::canonical((string) $key) . self::canonical($item);
            }
            return $out . ']';
        }
        $text = is_bool($value) ? ($value ? '1' : '0') : (is_scalar($value) ? (string) $value : '');
        return strlen($text) . ':' . $text;
    }

    /**
     * The fingerprint inputs of this site.
     *
     * @return array<string,mixed>
     */
    public static function siteInputs(): array
    {
        $inputs = [
            // Elementor 4.3.5 elementor.php:31 defines ELEMENTOR_VERSION; Pro 4.3.2 elementor-pro.php:20 ELEMENTOR_PRO_VERSION.
            'elementor' => defined('ELEMENTOR_VERSION') ? (string) constant('ELEMENTOR_VERSION') : '',
            'elementor_pro' => defined('ELEMENTOR_PRO_VERSION') ? (string) constant('ELEMENTOR_PRO_VERSION') : '',
            'plugins' => self::activePlugins(),
            'locale' => function_exists('determine_locale') ? (string) determine_locale() : '',
            'experiments' => self::activeExperiments(),
            'devices' => (new ElementorSource())->devices(),
        ];
        if (function_exists('get_mu_plugins') && function_exists('get_dropins')) {
            $mu = [];
            foreach (array_merge((array) get_mu_plugins(), (array) get_dropins()) as $file => $data) {
                $mu[(string) $file] = is_array($data) ? (string) ($data['Version'] ?? '') : '';
            }
            $inputs['mu_plugins'] = $mu;
        }
        if (function_exists('wp_get_theme')) {
            $theme = wp_get_theme();
            $inputs['theme'] = [$theme->get_stylesheet() => (string) $theme->get('Version')];
        }
        return $inputs;
    }

    /** @return array<string,string> active plugin file => version */
    private static function activePlugins(): array
    {
        if (!function_exists('get_option')) {
            return [];
        }
        $active = (array) get_option('active_plugins', []);
        if (function_exists('is_multisite') && is_multisite()) {
            $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        }
        if (!function_exists('get_plugins') && defined('ABSPATH') && is_file(ABSPATH . 'wp-admin/includes/plugin.php')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $installed = function_exists('get_plugins') ? get_plugins() : [];
        $out = [];
        foreach ($active as $file) {
            $file = (string) $file;
            $out[$file] = (string) ($installed[$file]['Version'] ?? '');
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /**
     * Experiments_Manager::get_active_features() (Elementor 4.3.5
     * core/experiments/manager.php:245), names sorted.
     *
     * @return list<string>
     */
    private static function activeExperiments(): array
    {
        if (!class_exists('Elementor\Plugin', false) || !\Elementor\Plugin::$instance instanceof \Elementor\Plugin) {
            return [];
        }
        $experiments = \Elementor\Plugin::$instance->experiments ?? null;
        if (!is_object($experiments) || !method_exists($experiments, 'get_active_features')) {
            return [];
        }
        $names = array_map('strval', array_keys((array) $experiments->get_active_features()));
        sort($names, SORT_STRING);
        return $names;
    }
}
