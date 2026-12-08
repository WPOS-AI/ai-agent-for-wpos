<?php

declare(strict_types=1);

namespace WposSeo;

defined('ABSPATH') || exit;

use WposSeo\Bootstrap\AdapterDetector;
use WposSeo\Bootstrap\AdapterDriftMonitor;
use WposSeo\Bootstrap\EngineSchemaService;
use WposSeo\Bootstrap\OptionApprovalService;
use WposSeo\Bootstrap\WpContentSource;
use WposSeo\Bootstrap\TransientPlanStore;
use WposSeo\Bootstrap\WpSelectorResolver;
use WposSeo\Bootstrap\WpSubjectLock;
use WposSeo\Contracts\ResultEnvelope;
use WposSeo\Contracts\SeoProviderAdapter;
use WposSeo\Domain\Redirect\WpdbRedirectStore;
use WposSeo\Domain\Schema\SchemaGraphService;
use WposSeo\Journal\FactRepository;
use WposSeo\Journal\Migrations;
use WposSeo\Journal\RenderStore;
use WposSeo\Journal\StateProjector;
use WposSeo\Render\Renderer;
use WposSeo\Tools\Control\ApplyTool;
use WposSeo\Tools\Control\ApproveTool;
use WposSeo\Tools\Control\PlanTool;
use WposSeo\Tools\Control\RejectTool;
use WposSeo\Tools\Control\RollbackTool;
use WposSeo\Tools\Control\VerifyTool;
use WposSeo\Tools\Framework\Clock as ToolClock;
use WposSeo\Tools\Framework\EnvelopeFactory;
use WposSeo\Tools\Framework\Gate;
use WposSeo\Tools\Framework\RateLimiter;
use WposSeo\Tools\Framework\ReadToolFactory;
use WposSeo\Tools\Framework\SystemClock;
use WposSeo\Tools\Framework\ToolDispatcher;
use WposSeo\Tools\Write\RedirectUpsertTool;
use WposSeo\Tools\Write\SchemaUpsertTool;
use WposSeo\Tools\Write\SeoUpdateTool;
use WposSeo\Transaction\TransactionEngine;

/**
 * The composition root (BUILD C7). The ONE place fakes are replaced by the real
 * implementations found on disk and the kernel interfaces are bound to exactly
 * one concrete each.
 *
 * Construction is lazy and memoized: each accessor builds its object once. The
 * container takes the WordPress $wpdb (the journal/projection/redirect stores
 * and the WP subject-lock need it) and the HMAC plan-signing secret. Nothing
 * here touches WordPress hooks — {@see Plugin} registers those against the
 * objects this container produces.
 *
 * Wiring map (kernel interface → concrete):
 *   FactRepositoryInterface   → Journal\FactRepository
 *   StateProjectorInterface   → Journal\StateProjector
 *   RenderStoreInterface      → Journal\RenderStore
 *   RendererInterface         → Render\Renderer
 *   RedirectStoreInterface    → Domain\Redirect\WpdbRedirectStore
 *   SeoProviderAdapter        → AdapterDetector::active() (real incumbent
 *                               adapter when detected; Null standalone)
 *   TransactionEngineInterface→ Transaction\TransactionEngine (+ TransientPlanStore,
 *                               WpSelectorResolver, WpSubjectLock)
 *   GateInterface             → Tools\Framework\Gate
 *   DiscoveryProviderInterface→ Discovery\DiscoveryProvider
 *
 * M3 read ports (Tools\Framework\*Interface) and M4 write/control service ports
 * are ALL satisfied by real src/Bootstrap bridges over the M8 domain services:
 * link.apply/links.report/link.suggest/link.audit ride LinkService over a live
 * WP post ContentSource, schema.upsert and content.optimize write through the
 * transaction engine (journaled facts), gsc.ingest/gsc.metrics share one
 * option-backed metrics store, and indexnow.ping submits via the WP HTTP
 * client. The NullXxxService / EmptyXxx classes remain only as unit-test
 * fallbacks and are no longer bound here.
 */
final class Container
{
    private object $wpdb;
    private string $secret;

    private ?FactRepository $facts = null;
    private ?StateProjector $projector = null;
    private ?RenderStore $renderStore = null;
    private ?Renderer $renderer = null;
    private ?WpdbRedirectStore $redirects = null;
    private ?AdapterDetector $adapterDetector = null;
    private ?AdapterDriftMonitor $driftMonitor = null;
    private ?TransactionEngine $engine = null;
    private ?OptionApprovalService $approvals = null;
    private ?Gate $gate = null;
    private ?EnvelopeFactory $envelopes = null;
    private ?RateLimiter $rateLimiter = null;
    private ?ToolClock $clock = null;
    private ?ToolDispatcher $dispatcher = null;
    private ?Migrations $migrations = null;
    private ?WpContentSource $linkContentSource = null;

    public function __construct(object $wpdb, string $secret)
    {
        $this->wpdb = $wpdb;
        $this->secret = $secret;
    }

    // ---- Journal (M1) -----------------------------------------------------

    public function facts(): FactRepository
    {
        return $this->facts ??= new FactRepository($this->wpdb);
    }

    public function projector(): StateProjector
    {
        return $this->projector ??= new StateProjector($this->wpdb);
    }

    public function renderStore(): RenderStore
    {
        return $this->renderStore ??= new RenderStore($this->wpdb);
    }

    public function migrations(): Migrations
    {
        return $this->migrations ??= new Migrations($this->wpdb);
    }

    // ---- Render (M6) ------------------------------------------------------

    public function renderer(): Renderer
    {
        return $this->renderer ??= new Renderer();
    }

    // ---- Redirect domain (M8) --------------------------------------------

    public function redirectStore(): WpdbRedirectStore
    {
        return $this->redirects ??= new WpdbRedirectStore($this->wpdb);
    }

    // ---- Adapter (M5) -----------------------------------------------------

    public function adapterDetector(): AdapterDetector
    {
        return $this->adapterDetector ??= new AdapterDetector($this->driftMonitor());
    }

    /**
     * The adapter-drift tripwire (USABILITY-FINDINGS #13): fed by the detector
     * on resolve, read by the dispatcher (envelope warnings) + adapter.detect
     * (drift data), cleared by a successful whole-site push-sync.
     */
    public function driftMonitor(): AdapterDriftMonitor
    {
        return $this->driftMonitor ??= new AdapterDriftMonitor($this->wpdb);
    }

    public function adapter(): SeoProviderAdapter
    {
        return $this->adapterDetector()->active();
    }

    // ---- Transaction engine (M2) -----------------------------------------

    public function engine(): TransactionEngine
    {
        return $this->engine ??= new TransactionEngine(
            $this->facts(),
            $this->projector(),
            $this->renderer(),
            $this->renderStore(),
            $this->secret,
            $this->adapter(),
            null,                               // Clock — engine default SystemClock
            new WpSelectorResolver(),           // seam 3d: WP_Query-backed query/all
            null,                               // RunIdGenerator — engine default
            new WpSubjectLock($this->wpdb),     // GET_LOCK advisory lock
            new TransientPlanStore(),           // seam 3c: persistent plan→apply
            $this->approvals(),                 // BUG 1 fix: honor approve() at apply
            $this->linkContentSource(),         // ContentSink: rollback writes restored
                                                // FieldId::Content back into wp_posts
        );
    }

    /** Shared approval store: write side (approve/reject tools) + read side (engine). */
    public function approvals(): OptionApprovalService
    {
        return $this->approvals ??= new OptionApprovalService();
    }

    // ---- Tools framework (M3) --------------------------------------------

    public function clock(): ToolClock
    {
        return $this->clock ??= new SystemClock();
    }

    public function gate(): Gate
    {
        return $this->gate ??= new Gate();
    }

    public function rateLimiter(): RateLimiter
    {
        return $this->rateLimiter ??= new RateLimiter();
    }

    public function envelopes(): EnvelopeFactory
    {
        return $this->envelopes ??= new EnvelopeFactory(
            '0.2.0',
            $this->adapterDetector()->envelopeAdapter(),
            ResultEnvelope::L3,
        );
    }

    // ---- Content sink (rollback restores FieldId::Content into wp_posts) --

    /** ONE WP-post content source per request (the engine's ContentSink). */
    public function linkContentSource(): WpContentSource
    {
        return $this->linkContentSource ??= new WpContentSource();
    }

    public function readToolFactory(): ReadToolFactory
    {
        return new ReadToolFactory(
            $this->gate(),
            $this->envelopes(),
            $this->rateLimiter(),
            $this->clock(),
            $this->projector(),
            $this->adapter(),
        );
    }

    // ---- Tool dispatcher: only the tools with a live caller ---------------
    //
    // seo-get, seo-update, schema-upsert, redirect-upsert (+ plan/apply/verify,
    // approve/reject) and rollback (wired to REST + the wpos/seo-rollback
    // ability). The other 25 engine tools had no caller (see wave/seo REPORT).

    public function dispatcher(): ToolDispatcher
    {
        if ($this->dispatcher !== null) {
            return $this->dispatcher;
        }

        // The drift monitor rides the dispatcher (the one choke point every
        // transport funnels through) so a pending adapter drift stamps its
        // warning onto EVERY tool envelope.
        $dispatcher = new ToolDispatcher($this->envelopes(), $this->clock(), $this->driftMonitor());

        $this->readToolFactory()->registerInto($dispatcher);

        $engine = $this->engine();
        $approvals = $this->approvals(); // same instance the engine reads at apply
        $dispatcher->registerAll([
            new SeoUpdateTool($engine),
            new RedirectUpsertTool($this->redirectStore()),
            new SchemaUpsertTool(new EngineSchemaService(SchemaGraphService::create(), $engine)),
            new PlanTool($engine),
            new ApplyTool($engine),
            new VerifyTool($engine),
            new RollbackTool($engine),
            new ApproveTool($approvals),
            new RejectTool($approvals),
        ]);

        return $this->dispatcher = $dispatcher;
    }
}
