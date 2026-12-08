<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * The result of SeoProviderAdapter::detect() (CONTRACT §7). Null detect = the
 * incumbent is not active (callers raise ADAPTER_NOT_DETECTED).
 *
 * `supportedRange` is the version constraint the adapter was verified against
 * (e.g. Yoast "27.9", Rank Math "1.0.272", AIOSEO "4.9.9"); a `version` outside
 * it raises PLUGIN_VERSION_UNSUPPORTED.
 */
final class ProviderInfo
{
    public const MIGRATION_SHADOW = 'shadow';
    public const MIGRATION_TAKEOVER = 'takeover';
    public const MIGRATION_DECOMMISSION = 'decommission';

    /**
     * @param string      $id             'yoast'|'rankmath'|'aioseo'|'null'
     * @param string      $name           human-readable plugin name
     * @param string      $version        detected incumbent version
     * @param string|null $supportedRange verified version constraint
     * @param string      $migrationMode  shadow|takeover|decommission
     * @param bool        $isActive
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $version,
        public readonly ?string $supportedRange = null,
        public readonly string $migrationMode = self::MIGRATION_SHADOW,
        public readonly bool $isActive = true,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'version' => $this->version,
            'supported_range' => $this->supportedRange,
            'migration_mode' => $this->migrationMode,
            'is_active' => $this->isActive,
        ];
    }
}
