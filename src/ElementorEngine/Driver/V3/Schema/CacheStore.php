<?php
/**
 * Persistence behind SchemaCache: transients for the schemas, one
 * non-autoloaded option for the index of the keys this site has set (port of
 * V3 Abilities src/TransientKeys.php). Behind an interface so SchemaCache is
 * unit-testable without WordPress.
 *
 * @package WPOS\ElementorEngine\Driver\V3\Schema
 */

namespace WPOS\ElementorEngine\Driver\V3\Schema;

defined('ABSPATH') || exit;

interface CacheStore
{
    /** @return mixed the stored value, or false when absent or expired */
    public function read(string $key);

    /** @param mixed $value */
    public function write(string $key, $value, int $ttl): void;

    public function delete(string $key): void;

    /** @return array<string,mixed> the stored index, [] when none */
    public function readIndex(): array;

    /** @param array<string,mixed> $index */
    public function writeIndex(array $index): void;
}
