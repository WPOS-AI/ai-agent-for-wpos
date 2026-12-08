<?php

declare(strict_types=1);

namespace WposSeo\Tools\Write;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ActorContext;
use WposSeo\Contracts\ErrorCode;
use WposSeo\Contracts\Redirect;
use WposSeo\Contracts\RedirectStoreInterface;
use WposSeo\Tools\Control\Support\InputParser;
use WposSeo\Tools\Control\Support\ToolException;
use WposSeo\Tools\Write\Support\AbstractDomainWriteTool;
use WposSeo\Tools\Write\Support\SpecLocator;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

/**
 * agentseo.redirect.upsert — create or replace the active redirect for a
 * source URL.
 *
 * Use-when: adding/updating a single source→target redirect. Do-NOT-use-when:
 * importing many at once (use agentseo.redirect.import) or removing one (use
 * agentseo.redirect.delete).
 *
 * Redirects live in their own table (wpos_seo_redirects), not the fact journal, so
 * this delegates to {@see RedirectStoreInterface}.
 */
final class RedirectUpsertTool extends AbstractDomainWriteTool
{
    private const MAX_TARGET = 2048;

    public function __construct(
        private readonly RedirectStoreInterface $store,
        ?InputParser $parser = null,
    ) {
        parent::__construct(SpecLocator::byLabel('agentseo.redirect.upsert'), $parser ?? new InputParser());
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['source_urn', 'target'],
            'additionalProperties' => false,
            'properties' => [
                'source_urn' => ['type' => 'string', 'description' => 'aseo:subject:url:… source'],
                'target' => ['type' => 'string', 'maxLength' => self::MAX_TARGET],
                'status_code' => ['type' => 'integer', 'enum' => [301, 302, 307, 308, 410, 451], 'default' => 301],
                'is_regex' => ['type' => 'boolean', 'default' => false],
                'mode' => ['type' => 'string', 'enum' => ['plan', 'apply', 'apply_and_verify'], 'default' => 'plan'],
                'event_ulid' => ['type' => 'string'],
                'reason' => ['type' => 'string'],
            ],
        ];
    }

    protected function preview(array $input, ActorContext $ctx): array
    {
        $redirect = $this->build($input, $ctx);
        $existing = $this->store->findBySource($redirect->source);

        return [
            'action' => $existing === null ? 'create' : 'replace',
            'redirect' => $redirect->toArray(),
            'replaces' => $existing?->toArray(),
        ];
    }

    protected function commit(array $input, ActorContext $ctx, ?string $eventUlid): array
    {
        $persisted = $this->store->upsert($this->build($input, $ctx));

        return ['upserted' => $persisted->toArray()];
    }

    /**
     * @param array<string, mixed> $input
     */
    private function build(array $input, ActorContext $ctx): Redirect
    {
        $source = $this->parser->subjectUrn($input, 'source_urn');
        $target = $this->parser->requireString($input, 'target');
        if (strlen($target) > self::MAX_TARGET) {
            throw ToolException::of(
                ErrorCode::VALUE_TOO_LONG,
                'target exceeds ' . self::MAX_TARGET . ' chars.',
                ['max' => self::MAX_TARGET, 'actual' => strlen($target)],
            );
        }

        $status = $input['status_code'] ?? 301;
        if (!is_int($status)) {
            throw ToolException::of(ErrorCode::VALIDATION_ERROR, 'status_code must be an integer.');
        }

        $isRegex = ($input['is_regex'] ?? false) === true;
        $reason = $this->parser->optionalReason($input);

        return new Redirect(
            source: $source,
            target: $target,
            provenance: $ctx->toProvenance(reason: $reason, source: 'redirect.upsert'),
            statusCode: $status,
            isRegex: $isRegex,
        );
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
