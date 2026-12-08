<?php

declare(strict_types=1);

namespace WposSeo\Tools\Framework;

defined('ABSPATH') || exit;

use WposSeo\Contracts\SeoProviderAdapter;
use WposSeo\Contracts\StateProjectorInterface;
use WposSeo\Contracts\ToolInterface;
use WposSeo\Tools\Read\SeoGetTool;

/**
 * Constructs the one read tool with a live caller (seo.get) from their data
 * dependencies, wiring the shared Gate / EnvelopeFactory / RateLimiter / Clock
 * into each. The factory is the single assembly point M3 exposes; integration
 * (C7) supplies the real implementations of each interface, while tests supply
 * fakes.
 */
final class ReadToolFactory
{
    public function __construct(
        private readonly Gate $gate,
        private readonly EnvelopeFactory $envelopes,
        private readonly RateLimiter $rateLimiter,
        private readonly Clock $clock,
        private readonly StateProjectorInterface $projector,
        private readonly ?SeoProviderAdapter $adapter = null,
    ) {
    }

    /**
     * @return list<ToolInterface>
     */
    public function all(): array
    {
        return [
            new SeoGetTool($this->gate, $this->envelopes, $this->rateLimiter, $this->clock, $this->projector, $this->adapter),
        ];
    }

    /**
     * Register all read tools into a dispatcher.
     */
    public function registerInto(ToolDispatcher $dispatcher): void
    {
        $dispatcher->registerAll($this->all());
    }
}
