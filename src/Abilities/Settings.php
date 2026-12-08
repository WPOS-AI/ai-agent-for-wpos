<?php
/**
 * Which abilities the owner has switched off for agents.
 *
 * The Abilities API is a registry of what plugins can do; this is the
 * owner's say over which of those WPOS may drive. Two lists, both of
 * names: individual abilities and whole namespaces (groups). Missing means
 * enabled, so an ability a plugin adds tomorrow is available tomorrow and a
 * namespace switched off stays off for everything registered under it.
 *
 * Enforced in one place, AbilitiesBridge::run, so every caller (site MCP,
 * the backend agent, the Abilities page's own "try it") obeys it.
 *
 * @package WPOS\Abilities
 */

namespace WPOS\Abilities;

defined('ABSPATH') || exit;

final class Settings
{
    public const OPTION = 'wpos_abilities_settings';

    /**
     * @return array{disabled: list<string>, disabled_groups: list<string>, updated_at: int}
     */
    public static function read(): array
    {
        $raw = get_option(self::OPTION, []);
        $raw = is_array($raw) ? $raw : [];

        return [
            'disabled'        => self::names($raw['disabled'] ?? []),
            'disabled_groups' => self::names($raw['disabled_groups'] ?? []),
            'exposed'         => self::names($raw['exposed'] ?? []),
            'updated_at'      => (int) ($raw['updated_at'] ?? 0),
        ];
    }

    /**
     * Make an ability its author left unexposed callable by agents (or undo
     * that). Applied at registration time by Providers\Loader, so it takes
     * effect on the next request.
     */
    public static function setExposed(string $name, bool $exposed): void
    {
        $settings = self::read();
        $settings['exposed'] = array_values(array_diff($settings['exposed'], [$name]));
        if ($exposed) {
            $settings['exposed'][] = $name;
        }
        self::write($settings);
    }

    public static function isAbilityEnabled(string $name): bool
    {
        $settings = self::read();
        if (in_array($name, $settings['disabled'], true)) {
            return false;
        }

        return !in_array(self::namespaceOf($name), $settings['disabled_groups'], true);
    }

    public static function isGroupEnabled(string $namespace): bool
    {
        return !in_array($namespace, self::read()['disabled_groups'], true);
    }

    public static function setAbility(string $name, bool $enabled): void
    {
        $settings = self::read();
        $settings['disabled'] = array_values(array_diff($settings['disabled'], [$name]));
        if (!$enabled) {
            $settings['disabled'][] = $name;
        }
        self::write($settings);
    }

    public static function setGroup(string $namespace, bool $enabled): void
    {
        $settings = self::read();
        $settings['disabled_groups'] = array_values(array_diff($settings['disabled_groups'], [$namespace]));
        if (!$enabled) {
            $settings['disabled_groups'][] = $namespace;
        }
        self::write($settings);
    }

    public static function reset(): void
    {
        delete_option(self::OPTION);
    }

    public static function namespaceOf(string $name): string
    {
        return (string) strstr($name, '/', true);
    }

    /**
     * @param array{disabled: list<string>, disabled_groups: list<string>} $settings
     */
    private static function write(array $settings): void
    {
        update_option(self::OPTION, [
            'disabled'        => self::names($settings['disabled']),
            'disabled_groups' => self::names($settings['disabled_groups']),
            'exposed'         => self::names($settings['exposed'] ?? []),
            'updated_at'      => time(),
        ], false);
    }

    /**
     * @param mixed $list
     * @return list<string>
     */
    private static function names($list): array
    {
        if (!is_array($list)) {
            return [];
        }
        $out = [];
        foreach ($list as $item) {
            if (is_string($item) && $item !== '' && preg_match('/^[a-z0-9-]+(\/[a-z0-9-]+)?$/', $item)) {
                $out[$item] = true;
            }
        }

        return array_keys($out);
    }
}
