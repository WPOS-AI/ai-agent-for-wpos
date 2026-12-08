<?php
/**
 * Sends a template request to the right builder. Elementor is never routed: for a request that names no builder, or names Elementor,
 * every method here answers null and Templates\Api runs the code it always ran. Another builder is reached only through its registered
 * adapter, and only while multi-builder support is on (BuilderRegistry). A builder that is not available is refused, never
 * answered by Elementor's code.
 *
 * @package WPOS
 */

namespace WPOS\Templates\Builders;

use WPOS\Templates\Builders\Divi\DiviTemplateAdapter;
use WPOS\Templates\Builders\Divi\Exporter as DiviExporter;
use WPOS\Templates\Builders\Divi\Importer as DiviImporter;
use WPOS\Templates\Builders\Divi\Plan as DiviPlan;
use WPOS\Templates\Builders\Gutenberg\Exporter as GutenbergExporter;
use WPOS\Templates\Builders\Gutenberg\GutenbergAdapter;
use WPOS\Templates\Builders\Gutenberg\Importer as GutenbergImporter;
use WPOS\Templates\Builders\Gutenberg\Plan as GutenbergPlan;

if (!defined('ABSPATH')) {
    exit;
}

final class Router {

    /** The builders this plugin ships an adapter for, registered once (they stay unusable until the flag is on). */
    private static bool $booted = false;

    public static function boot(): void {
        if (self::$booted) {
            return;
        }
        self::$booted = true;
        BuilderRegistry::register(new GutenbergAdapter());
        BuilderRegistry::register(new DiviTemplateAdapter());
    }

    /** The builder a request names: '' when it names none (Elementor's own path). @param mixed $value */
    public static function named($value): string {
        $s = is_string($value) ? strtolower(trim($value)) : '';
        return $s === BuilderRegistry::ELEMENTOR ? '' : $s;
    }

    /** The WPOS backend says, in a header, that templates of another builder are on for this request (its own flag is on). */
    private static function optIn(\WP_REST_Request $request): void {
        if (trim((string) $request->get_header('X-WPOS-Template-Builders')) === '1') {
            BuilderRegistry::allowForThisRequest();
        }
    }

    private static function unavailable(): \WP_Error {
        return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_TEMPLATE_BUILDER_UNAVAILABLE, __('Templates for this builder are not available yet.', 'ai-agent-for-wpos'), ['status' => 409]);
    }

    /**
     * POST /templates/snapshot: a snapshot of another builder, or null for Elementor's own code.
     *
     * @return \WP_REST_Response|\WP_Error|null
     */
    public static function build(\WP_REST_Request $request) {
        self::optIn($request);
        $builder = self::named($request->get_param('builder'));
        if ($builder === '') {
            return null;
        }
        self::boot();
        $adapter = BuilderRegistry::adapter($builder);
        if ($adapter instanceof DiviTemplateAdapter) {
            $result = DiviExporter::build();
            return is_wp_error($result) ? $result : new \WP_REST_Response($result, 200);
        }
        if ($adapter === null || !($adapter instanceof GutenbergAdapter)) {
            return self::unavailable();
        }
        $result = GutenbergExporter::build();
        return is_wp_error($result) ? $result : new \WP_REST_Response($result, 200);
    }

    /**
     * POST /templates/apply: the import of another builder's template, or null for Elementor's own code. The builder is named by the
     * X-Template-Builder header; the archive's own manifest is checked again by the reader, so a wrong header cannot make one
     * builder's reader accept another's file.
     *
     * @param mixed $rawOptions the decoded X-Apply-Options
     * @return \WP_REST_Response|\WP_Error|null
     */
    public static function apply(\WP_REST_Request $request, string $body, string $mode, $rawOptions, string $jobKey) {
        self::optIn($request);
        $builder = self::named($request->get_header('X-Template-Builder'));
        if ($builder === '') {
            return null;
        }
        self::boot();
        $adapter = BuilderRegistry::adapter($builder);
        if ($adapter instanceof DiviTemplateAdapter) {
            $result = DiviImporter::handle($body, $mode, DiviPlan::options($rawOptions), $jobKey);
            return is_wp_error($result) ? $result : new \WP_REST_Response($result, 200);
        }
        if ($adapter === null || !($adapter instanceof GutenbergAdapter)) {
            return self::unavailable();
        }
        $result = GutenbergImporter::handle($body, $mode, GutenbergPlan::options($rawOptions), $jobKey);
        return is_wp_error($result) ? $result : new \WP_REST_Response($result, 200);
    }
}
