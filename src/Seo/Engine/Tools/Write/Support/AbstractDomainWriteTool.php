<?php

declare(strict_types=1);

namespace WposSeo\Tools\Write\Support;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ActorContext;
use WposSeo\Contracts\ResultEnvelope;
use WposSeo\Contracts\ToolSpec;
use WposSeo\Tools\Control\Support\AbstractTool;
use WposSeo\Tools\Control\Support\InputParser;

/**
 * Base for write tools whose domain lives OUTSIDE the fact journal — redirects,
 * links, schema sidecars, GSC ingest, IndexNow, content optimization. These
 * delegate to a domain service/store interface rather than the transaction
 * engine, but still honour the universal write contract: default mode=plan,
 * accept event_ulid, gate on capabilities.
 *
 * The plan/apply split is expressed as two abstract hooks:
 *  - {@see preview()} computes the dry-run result for mode=plan (NO writes).
 *  - {@see commit()} performs the mutation for mode=apply / apply_and_verify.
 *
 * apply_and_verify falls back to apply for non-journal domains (there is no
 * render-hash parity to assert); subclasses MAY override {@see verify()}.
 */
abstract class AbstractDomainWriteTool extends AbstractTool
{
    public function __construct(
        ToolSpec $spec,
        protected readonly InputParser $parser = new InputParser(),
    ) {
        parent::__construct($spec);
    }

    /**
     * Dry-run: describe the effect WITHOUT writing. Returns the plan payload.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    abstract protected function preview(array $input, ActorContext $ctx): array;

    /**
     * Perform the mutation. Returns the result payload.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    abstract protected function commit(array $input, ActorContext $ctx, ?string $eventUlid): array;

    /**
     * @param array<string, mixed> $input
     */
    final protected function execute(array $input, ActorContext $ctx, float $started): ResultEnvelope
    {
        $mode = $this->parser->mode($input);
        $eventUlid = $this->parser->optionalEventUlid($input);

        if ($mode === ResultEnvelope::MODE_PLAN) {
            return $this->ok(
                ['mode' => ResultEnvelope::MODE_PLAN, 'preview' => $this->preview($input, $ctx)],
                $started,
                ResultEnvelope::MODE_PLAN,
            );
        }

        $result = $this->commit($input, $ctx, $eventUlid);

        return $this->ok($result, $started, $mode);
    }
}
