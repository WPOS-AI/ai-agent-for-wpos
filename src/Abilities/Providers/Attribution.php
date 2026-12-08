<?php
/**
 * Which plugin an ability belongs to, and which plugins could register
 * abilities but do not.
 *
 * The registry knows names, not authors. Every ability carries an execute
 * callback, and a callback lives in a file, and a file lives in a plugin
 * directory: reflection gives the plugin. The other direction — a plugin
 * whose source calls wp_register_ability() yet contributes nothing to the
 * registry — is the "dormant" case this whole layer exists for. That scan
 * reads files, so it runs once per plugin version and remembers.
 *
 * @package WPOS\Abilities\Providers
 */

namespace WPOS\Abilities\Providers;

defined('ABSPATH') || exit;

final class Attribution
{
    public const OPTION_SCAN = 'wpos_abilities_plugin_scan';

    private const MAX_FILES = 6000;
    private const MAX_FILE_BYTES = 2000000;
    private const NEEDLES = ['wp_register_ability', 'wp_abilities_api_init'];

    /** @var array<string,array{file:string,name:string,version:string}>|null */
    private static ?array $pluginsByDir = null;

    /** @var array<string,string>|null real plugin directory => directory name */
    private static ?array $realDirs = null;

    /**
     * Plugin basename for an ability, from its callback's file, or null.
     */
    public static function pluginOf(\WP_Ability $ability): ?string
    {
        $file = self::callbackFile($ability);
        if ($file === null) {
            return null;
        }

        return self::pluginForPath($file)['file'] ?? null;
    }

    /**
     * Plugin info for a filesystem path under WP_PLUGIN_DIR, or null.
     *
     * @return array{file:string,name:string,version:string}|null
     */
    public static function pluginForPath(string $path): ?array
    {
        $pluginDir = wp_normalize_path(WP_PLUGIN_DIR);
        $path = wp_normalize_path($path);
        if (strpos($path, $pluginDir . '/') !== 0) {
            return self::pluginForResolvedPath($path);
        }
        $rel = substr($path, strlen($pluginDir) + 1);
        $dir = (string) strtok($rel, '/');

        return self::pluginsByDir()[$dir] ?? null;
    }

    /**
     * A plugin that is symlinked into wp-content/plugins (a deploy tool, a
     * monorepo, a dev checkout) runs from its REAL path: reflection reports
     * files outside WP_PLUGIN_DIR and every ability it registers would go
     * unattributed. Match against where each plugin directory actually lives.
     *
     * @return array{file:string,name:string,version:string}|null
     */
    private static function pluginForResolvedPath(string $path): ?array
    {
        if (self::$realDirs === null) {
            self::$realDirs = [];
            foreach (array_keys(self::pluginsByDir()) as $dir) {
                $real = realpath(WP_PLUGIN_DIR . '/' . $dir);
                if (is_string($real) && is_dir($real)) {
                    self::$realDirs[wp_normalize_path($real)] = (string) $dir;
                }
            }
        }
        foreach (self::$realDirs as $real => $dir) {
            if (strpos($path, $real . '/') === 0) {
                return self::pluginsByDir()[$dir] ?? null;
            }
        }

        return null;
    }

    /**
     * Ability names grouped by plugin basename ('' for unattributable).
     *
     * @return array<string,list<string>>
     */
    public static function abilitiesByPlugin(): array
    {
        $out = [];
        if (!function_exists('wp_get_abilities')) {
            return $out;
        }
        foreach (wp_get_abilities() as $ability) {
            if (!$ability instanceof \WP_Ability) {
                continue;
            }
            $plugin = self::pluginOf($ability) ?? '';
            $out[$plugin][] = (string) $ability->get_name();
        }

        return $out;
    }

    /**
     * Active plugins whose source references the Abilities API, with the
     * abilities they currently contribute. `dormant` is true when that is none.
     *
     * @return list<array{file:string,name:string,version:string,dir:string,references:bool,ability_files:list<string>,abilities:list<string>,dormant:bool}>
     */
    public static function scanActivePlugins(bool $force = false): array
    {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $cache = get_option(self::OPTION_SCAN, []);
        $cache = is_array($cache) ? $cache : [];
        $byPlugin = self::abilitiesByPlugin();
        $rows = [];
        $dirty = false;
        $ourself = plugin_basename(WPOS_FILE);

        foreach (get_plugins() as $file => $meta) {
            if (!is_plugin_active($file) || $file === $ourself || strpos($file, '/') === false) {
                continue;
            }
            $dir = (string) strtok($file, '/');
            $version = (string) ($meta['Version'] ?? '');
            $key = $file;
            $entry = $cache[$key] ?? null;
            if ($force || !is_array($entry) || ($entry['version'] ?? null) !== $version) {
                $entry = ['version' => $version, 'files' => self::filesReferencing(WP_PLUGIN_DIR . '/' . $dir), 'scanned_at' => time()];
                $cache[$key] = $entry;
                $dirty = true;
            }
            $files = is_array($entry['files']) ? $entry['files'] : [];
            if ($files === []) {
                continue;
            }
            $abilities = $byPlugin[$file] ?? [];
            $rows[] = [
                'file'          => $file,
                'name'          => (string) ($meta['Name'] ?? $dir),
                'version'       => $version,
                'dir'           => $dir,
                'references'    => true,
                'ability_files' => $files,
                'abilities'     => $abilities,
                'dormant'       => $abilities === [],
            ];
        }

        if ($dirty) {
            // Forget plugins that are gone so the option does not grow forever.
            $known = array_keys(get_plugins());
            $cache = array_intersect_key($cache, array_flip($known));
            update_option(self::OPTION_SCAN, $cache, false);
        }

        return $rows;
    }

    /**
     * PHP files under a directory that mention the Abilities API (relative
     * paths, vendor and node_modules skipped, capped).
     *
     * @return list<string>
     */
    public static function filesReferencing(string $dir): array
    {
        $dir = rtrim(wp_normalize_path($dir), '/');
        if (!is_dir($dir)) {
            return [];
        }
        $hits = [];
        $seen = 0;
        try {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveCallbackFilterIterator(
                    new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                    static function (\SplFileInfo $f): bool {
                        $n = $f->getFilename();
                        return !($f->isDir() && in_array($n, ['node_modules', 'vendor', 'tests', 'test', '.git'], true));
                    }
                )
            );
            foreach ($it as $f) {
                if (++$seen > self::MAX_FILES) {
                    break;
                }
                if (!$f instanceof \SplFileInfo || !$f->isFile() || substr($f->getFilename(), -4) !== '.php' || $f->getSize() > self::MAX_FILE_BYTES) {
                    continue;
                }
                $text = @file_get_contents($f->getPathname());
                if ($text === false) {
                    continue;
                }
                foreach (self::NEEDLES as $needle) {
                    if (strpos($text, $needle) !== false) {
                        $hits[] = substr(wp_normalize_path($f->getPathname()), strlen($dir) + 1);
                        break;
                    }
                }
                if (count($hits) >= 40) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            return $hits;
        }

        return $hits;
    }

    public static function forgetScan(): void
    {
        delete_option(self::OPTION_SCAN);
    }

    /** Drop the per-request plugin directory maps (a plugin was just installed, or a test moved one). */
    public static function forgetPlugins(): void
    {
        self::$pluginsByDir = null;
        self::$realDirs = null;
    }

    // ------------------------------------------------------------ internals

    private static function callbackFile(\WP_Ability $ability): ?string
    {
        $cb = null;
        try {
            $ref = new \ReflectionClass($ability);
            foreach (['execute_callback', 'permission_callback'] as $prop) {
                if ($ref->hasProperty($prop)) {
                    $p = $ref->getProperty($prop);
                    $cb = $p->getValue($ability);
                    if ($cb !== null) {
                        break;
                    }
                }
            }
        } catch (\Throwable $e) {
            return null;
        }
        if ($cb === null) {
            return null;
        }

        try {
            if ($cb instanceof \Closure) {
                return (new \ReflectionFunction($cb))->getFileName() ?: null;
            }
            if (is_string($cb) && strpos($cb, '::') !== false) {
                [$class, $method] = explode('::', $cb, 2);
                return (new \ReflectionMethod($class, $method))->getFileName() ?: null;
            }
            if (is_string($cb) && function_exists($cb)) {
                return (new \ReflectionFunction($cb))->getFileName() ?: null;
            }
            if (is_array($cb) && count($cb) === 2) {
                return (new \ReflectionMethod($cb[0], $cb[1]))->getFileName() ?: null;
            }
            if (is_object($cb) && method_exists($cb, '__invoke')) {
                return (new \ReflectionMethod($cb, '__invoke'))->getFileName() ?: null;
            }
        } catch (\Throwable $e) {
            return null;
        }

        return null;
    }

    /** @return array<string,array{file:string,name:string,version:string}> */
    private static function pluginsByDir(): array
    {
        if (self::$pluginsByDir !== null) {
            return self::$pluginsByDir;
        }
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $out = [];
        foreach (get_plugins() as $file => $meta) {
            $dir = strpos($file, '/') !== false ? (string) strtok($file, '/') : $file;
            $out[$dir] = ['file' => $file, 'name' => (string) ($meta['Name'] ?? $dir), 'version' => (string) ($meta['Version'] ?? '')];
        }

        return self::$pluginsByDir = $out;
    }
}
