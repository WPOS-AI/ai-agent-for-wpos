<?php
namespace WPOS\BuilderBridge\Bridge;

defined('ABSPATH') || exit;

use WPOS\BuilderBridge\Builders\BuilderInterface;
use WPOS\BuilderBridge\Builders\DiviAdapter;

/**
 * Detects which page builder is installed and used on a given post.
 */
class BuilderDetector {

    /** @return BuilderInterface[] All adapters */
    public static function allAdapters(): array {
        return [
            new DiviAdapter(),
        ];
    }

    /**
     * Detect which builder is used on a specific post.
     * Returns the first matching adapter, or null if no builder detected.
     */
    public static function forPost( int $postId ): ?BuilderInterface {
        foreach ( self::allAdapters() as $adapter ) {
            if ( $adapter->detect() && $adapter->isBuilderUsed( $postId ) ) {
                return $adapter;
            }
        }
        return null;
    }

    /**
     * Return slugs of all builders that are installed on this WordPress site,
     * regardless of whether any specific post uses them.
     */
    public static function installedBuilders(): array {
        $installed = [];
        foreach ( self::allAdapters() as $adapter ) {
            if ( $adapter->detect() ) {
                $installed[] = $adapter->getSlug();
            }
        }
        return $installed;
    }
}
