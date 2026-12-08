<?php

declare(strict_types=1);

namespace WPOS\Seo;

defined('ABSPATH') || exit;

use WPOS\Abilities\McpExposure;
use WPOS\Verify\RenderVerifier;

/**
 * WordPress Abilities exposed by the SEO layer:
 *
 *  - wpos/seo-rollback  undo a journaled SEO write by the `engine_run_id` the write
 *                       returned (the live caller of TransactionEngine::rollback).
 *  - wpos/verify-render post-write render check (generalised SeoCanaryVerifier):
 *                       capture a page, write, compare; or check one page for
 *                       duplicate head tags. Fails closed.
 */
final class SeoAbilities
{
    public const CATEGORY = 'wpos-seo';

    public static function init(): void
    {
        add_action('wp_abilities_api_categories_init', [self::class, 'registerCategory']);
        add_action('wp_abilities_api_init', [self::class, 'register']);
    }

    public static function registerCategory(): void
    {
        if (function_exists('wp_register_ability_category')) {
            wp_register_ability_category(self::CATEGORY, [
                'label' => 'WPOS SEO',
                'description' => 'Undo SEO writes and verify what a page really renders after a change.',
            ]);
        }
    }

    public static function register(): void
    {
        if (!function_exists('wp_register_ability')) {
            return;
        }

        wp_register_ability('wpos/seo-rollback', [
            'label' => 'Undo an SEO write',
            'description' => 'Undo a previous SEO metadata write using the engine_run_id returned by update_seo_metadata (POST /seo/metadata/{id}). Restores the previous title/description/canonical/robots/OG/Twitter values, in the SEO plugin too if Yoast/Rank Math/AIOSEO is installed. Schema, scores and redirects are not undone.',
            'category' => self::CATEGORY,
            'input_schema' => [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['run_id'],
                'properties' => [
                    'run_id' => ['type' => 'string', 'description' => 'engine_run_id from the write response.'],
                    'reason' => ['type' => 'string', 'maxLength' => 300],
                ],
            ],
            // Same bar as wpos/undo-restore: a rollback rewrites live SEO data.
            'permission_callback' => [self::class, 'canRollback'],
            'execute_callback' => [self::class, 'rollback'],
            'meta' => ['show_in_rest' => true, 'mcp' => ['public' => McpExposure::isPublic()], 'annotations' => ['readonly' => false, 'destructive' => true, 'idempotent' => false]],
        ]);

        wp_register_ability('wpos/verify-render', [
            'label' => 'Verify what a page renders',
            'description' => 'Black-box check of the PUBLIC page after a content or SEO write. mode=capture: record the pages now (returns snapshot_id). Make the change. mode=compare with the snapshot_id: re-fetch and report regressions (title/canonical/meta/JSON-LD lost or changed, duplicate tags introduced, h1 lost, body shrank, expected text missing). mode=check: one-shot, flags duplicate title/canonical/meta/JSON-LD on the pages now. Same-site URLs only. verdict is ok, regression or inconclusive; inconclusive (fetch error, non-200, not html) means NOT verified: treat it as a failure.',
            'category' => self::CATEGORY,
            'input_schema' => [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['mode'],
                'properties' => [
                    'mode' => ['type' => 'string', 'enum' => ['capture', 'compare', 'check']],
                    'urls' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 10, 'description' => 'Absolute same-site URLs (capture, check).'],
                    'snapshot_id' => ['type' => 'string', 'description' => 'From capture (compare).'],
                    'expect_contains' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Text that must be on the page (compare, check).'],
                    'expect_absent' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Text that must not be on the page (compare, check).'],
                ],
            ],
            'permission_callback' => static fn(): bool => current_user_can('edit_posts'),
            'execute_callback' => [self::class, 'verifyRender'],
            'meta' => ['show_in_rest' => true, 'mcp' => ['public' => McpExposure::isPublic()], 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);
    }

    /** Rolling back rewrites live SEO data: administrators only (same bar as wpos/undo-restore). */
    public static function canRollback(): bool
    {
        return current_user_can('manage_options');
    }

    /** @param array<string,mixed>|null $input */
    public static function rollback($input = null)
    {
        $input = is_array($input) ? $input : [];
        $engine = new SeoEngineProvider();
        $attr = $engine->writeAttribution(null, 'ability:wpos/seo-rollback');
        $reason = isset($input['reason']) && is_string($input['reason']) && $input['reason'] !== ''
            ? sanitize_text_field($input['reason'])
            : 'rollback by ' . $attr['actor']->actorId;
        $res = $engine->rollbackRun((string) ($input['run_id'] ?? ''), $reason, $attr['actor']);
        if (!$res['ok']) {
            return new \WP_Error('seo_rollback_failed', (string) $res['error'], ['status' => 409]);
        }

        return ['ok' => true] + $res['data'];
    }

    /** @param array<string,mixed>|null $input */
    public static function verifyRender($input = null)
    {
        $input = is_array($input) ? $input : [];
        $verifier = new RenderVerifier();
        $urls = array_values(array_filter((array) ($input['urls'] ?? []), 'is_string'));
        $expect = [
            'expect_contains' => array_values(array_filter((array) ($input['expect_contains'] ?? []), 'is_string')),
            'expect_absent' => array_values(array_filter((array) ($input['expect_absent'] ?? []), 'is_string')),
        ];
        switch ((string) ($input['mode'] ?? '')) {
            case 'capture':
                return $verifier->capture($urls);
            case 'compare':
                return $verifier->compare((string) ($input['snapshot_id'] ?? ''), $expect);
            case 'check':
                return $verifier->check($urls, $expect);
        }

        return new \WP_Error('invalid_mode', 'mode must be capture, compare or check', ['status' => 400]);
    }
}
