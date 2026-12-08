<?php
/**
 * Simple Dependency Injection Container
 *
 * @package WPOS
 */

namespace WPOS\Core;

defined('ABSPATH') || exit;

use Closure;
use Exception;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal developer errors (unregistered service, bad migration file); messages hold no user input, are logged, never printed as HTML.

/**
 * Container class for dependency injection
 */
class Container {

    /**
     * Service factories
     */
    private array $factories = [];

    /**
     * Resolved singleton instances
     */
    private array $instances = [];

    /**
     * Register a singleton service
     *
     * @param string $class Class name or identifier
     * @param Closure $factory Factory function to create the instance
     */
    public function singleton(string $class, Closure $factory): void {
        $this->factories[$class] = $factory;
    }

    /**
     * Register a factory service (new instance each time)
     *
     * @param string $class Class name or identifier
     * @param Closure $factory Factory function to create the instance
     */
    public function factory(string $class, Closure $factory): void {
        $this->factories[$class] = [
            'factory' => $factory,
            'singleton' => false,
        ];
    }

    /**
     * Get a service from the container
     *
     * @param string $class Class name or identifier
     * @return object
     * @throws Exception If service is not registered
     */
    public function get(string $class): object {
        // Return cached singleton instance if available
        if (isset($this->instances[$class])) {
            return $this->instances[$class];
        }

        // Check if service is registered
        if (!isset($this->factories[$class])) {
            throw new Exception(
                sprintf('Service "%s" is not registered in the container.', $class)
            );
        }

        $factory = $this->factories[$class];

        // Handle factory services (non-singleton)
        if (is_array($factory) && isset($factory['singleton']) && $factory['singleton'] === false) {
            return $factory['factory']();
        }

        // Create and cache singleton instance
        $instance = $factory();
        $this->instances[$class] = $instance;

        return $instance;
    }

    /**
     * Check if a service is registered
     *
     * @param string $class Class name or identifier
     * @return bool
     */
    public function has(string $class): bool {
        return isset($this->factories[$class]) || isset($this->instances[$class]);
    }

    /**
     * Remove a service from the container
     *
     * @param string $class Class name or identifier
     */
    public function remove(string $class): void {
        unset($this->factories[$class], $this->instances[$class]);
    }

    /**
     * Reset all services (useful for testing)
     */
    public function reset(): void {
        $this->factories = [];
        $this->instances = [];
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
