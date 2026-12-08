<?php
/**
 * The atomic widget registry of an edition that has no atomic widgets.
 *
 * Never compiles, registers, writes or reads anything. Widgets stay classic
 * Elementor widgets (`ewb_<name>`), which every edition supports.
 *
 * @package WPOS
 */

namespace WPOS\Widget;

defined('ABSPATH') || exit;

final class NullAtomicRegistry implements AtomicRegistryContract
{
    public const REASON = 'Native Elementor V4 (atomic) WPOS widgets are not available in this edition of the plugin. Widgets work as classic Elementor widgets.';

    public function available(): bool
    {
        return false;
    }

    public function availability(): array
    {
        return [
            'available' => false,
            'enabled'   => false,
            'elementor' => false,
            'reasons'   => [self::REASON],
            'edition'   => false,
        ];
    }

    public function enabled(): bool
    {
        return false;
    }

    public function registerAll($widgetsManager, array $definitions, bool $definitionsTrusted = true): void
    {
    }

    public function registerCompoundAll($elementsManager, array $definitions, bool $definitionsTrusted = true): void
    {
    }

    public function forgetChecked(): void
    {
    }

    public function status(string $name): ?array
    {
        return null;
    }

    public function manifest(): array
    {
        return [];
    }

    public function compilerHealth(): array
    {
        return [
            'status'     => 'disabled',
            'enabled'    => false,
            'available'  => false,
            'output_dir' => null,
            'message'    => null,
        ];
    }
}
