<?php

declare(strict_types=1);

namespace WposSeo\Bootstrap;

defined('ABSPATH') || exit;

use WposSeo\Adapter\Aioseo\AioseoAdapter;
use WposSeo\Adapter\Aioseo\WpAioseoPostGateway;
use WposSeo\Adapter\Null\NullAdapter;
use WposSeo\Adapter\RankMath\RankMathAdapter;
use WposSeo\Adapter\RankMath\WpMetaGateway as RankMathMetaGateway;
use WposSeo\Adapter\RankMath\WpRankMathEnvironment;
use WposSeo\Adapter\Yoast\WpMeta;
use WposSeo\Adapter\Yoast\YoastAdapter;
use WposSeo\Contracts\ProviderInfo;
use WposSeo\Contracts\ResultEnvelope;
use WposSeo\Contracts\SeoProviderAdapter;

/**
 * Picks the active {@see SeoProviderAdapter} at boot (CONTRACT §7 migration
 * ladder). Detection probes for an incumbent via its well-known runtime
 * marker:
 *
 *  - Yoast SEO     → constant WPSEO_VERSION / class WPSEO_Options
 *  - Rank Math     → class RankMath / constant RANK_MATH_VERSION
 *  - AIOSEO        → function aioseo() / constant AIOSEO_VERSION
 *
 * When an incumbent is detected, {@see active()} binds its REAL adapter over
 * the live WP-backed gateway ({@see WpMeta} for Yoast, {@see RankMathMetaGateway}
 * + {@see WpRankMathEnvironment} for Rank Math, {@see WpAioseoPostGateway} for
 * AIOSEO). With no incumbent present the site runs standalone on the
 * always-Takeover {@see NullAdapter}, which needs no gateway.
 *
 * {@see detectedProviderId()} returns the truthful incumbent id for telemetry /
 * the envelope meta (it matches active()->id() except in the standalone case,
 * where it is 'none').
 *
 * Tripwire: when constructed with an {@see AdapterDriftMonitor}, every resolve
 * reports the detected id so an adapter CHANGE between requests (standalone →
 * incumbent, or incumbent swap) raises the persistent drift flag
 * (USABILITY-FINDINGS #13). The monitor only writes options when the WP
 * functions exist, so detection stays side-effect-free in non-WP runtimes.
 */
final class AdapterDetector
{
    private ?SeoProviderAdapter $active = null;
    private ?string $detectedId = null;

    public function __construct(private readonly ?AdapterDriftMonitor $drift = null)
    {
    }

    /**
     * The adapter the container wires into the engine, tools and renderer path.
     */
    public function active(): SeoProviderAdapter
    {
        return $this->active ??= $this->resolve();
    }

    /**
     * The incumbent actually detected on the site (for meta.adapter / telemetry),
     * one of yoast|rankmath|aioseo|none. May differ from active()->id() while
     * incumbent gateways are unbuilt (then active() is the Null adapter).
     */
    public function detectedProviderId(): string
    {
        if ($this->detectedId === null) {
            $this->resolve();
        }

        return $this->detectedId ?? ResultEnvelope::ADAPTER_NONE;
    }

    /**
     * Map the detected incumbent id onto a ResultEnvelope::ADAPTER_* meta value.
     */
    public function envelopeAdapter(): string
    {
        return match ($this->detectedProviderId()) {
            'yoast' => ResultEnvelope::ADAPTER_YOAST,
            'rankmath' => ResultEnvelope::ADAPTER_RANKMATH,
            'aioseo' => ResultEnvelope::ADAPTER_AIOSEO,
            default => ResultEnvelope::ADAPTER_NONE,
        };
    }

    private function resolve(): SeoProviderAdapter
    {
        $this->detectedId = $this->probeIncumbent();

        // Tripwire: record the detected id; a change from the persisted value
        // raises the wpos_seo_adapter_drift flag (option writes are WP-guarded
        // inside the monitor).
        $this->drift?->observe($this->detectedId);

        // Bind the real incumbent adapter via its WP-backed gateway(s) when that
        // incumbent is active; otherwise run standalone (Null/Takeover).
        return match ($this->detectedId) {
            'yoast' => new YoastAdapter(new WpMeta()),
            'rankmath' => new RankMathAdapter(new RankMathMetaGateway(), new WpRankMathEnvironment()),
            'aioseo' => new AioseoAdapter(new WpAioseoPostGateway()),
            default => new NullAdapter(),
        };
    }

    private function probeIncumbent(): string
    {
        if (defined('WPSEO_VERSION') || class_exists('WPSEO_Options')) {
            return 'yoast';
        }
        if (class_exists('RankMath') || defined('RANK_MATH_VERSION')) {
            return 'rankmath';
        }
        if (function_exists('aioseo') || defined('AIOSEO_VERSION')) {
            return 'aioseo';
        }

        return ResultEnvelope::ADAPTER_NONE;
    }

    /**
     * The ProviderInfo for the active adapter (used by DiscoveryProvider).
     */
    public function activeProviderInfo(): ?ProviderInfo
    {
        return $this->active()->detect();
    }
}
