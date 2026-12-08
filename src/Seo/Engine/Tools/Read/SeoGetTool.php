<?php

declare(strict_types=1);

namespace WposSeo\Tools\Read;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ActorContext;
use WposSeo\Contracts\FieldId;
use WposSeo\Contracts\StateProjectorInterface;
use WposSeo\Contracts\SeoProviderAdapter;
use WposSeo\Tools\Framework\AbstractReadTool;
use WposSeo\Tools\Framework\Clock;
use WposSeo\Tools\Framework\EnvelopeFactory;
use WposSeo\Tools\Framework\Gate;
use WposSeo\Tools\Framework\RateLimiter;

/**
 * agentseo.seo.get (CONTRACT §5, L1/L2 read).
 *
 * Returns the fully-resolved CanonicalSeoState for a subject plus its current
 * `stream_version` (the OCC token a subsequent seo.update passes as
 * `expected_version`). When WPOS SEO holds no fact for a field, the incumbent
 * adapter's value is surfaced as the effective value with provenance 'adapter'.
 *
 * Use-when: read the SEO fields of one subject, or get the expected_version
 * before planning an update.
 * Do-NOT-use-when: comparing a proposed change (use seo.diff) or reading many
 * subjects (resolve + loop).
 */
final class SeoGetTool extends AbstractReadTool
{
    public function __construct(
        Gate $gate,
        EnvelopeFactory $envelopes,
        RateLimiter $rateLimiter,
        Clock $clock,
        private readonly StateProjectorInterface $projector,
        private readonly ?SeoProviderAdapter $adapter = null,
    ) {
        parent::__construct($gate, $envelopes, $rateLimiter, $clock);
    }

    public function name(): string
    {
        return 'agentseo.seo.get';
    }

    public function abilityId(): string
    {
        return 'agentseo-v1/seo-get';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['subject_urn'],
            'properties' => [
                'subject_urn' => ['type' => 'string'],
                'fields' => [
                    'type' => 'array',
                    'items' => ['type' => 'string', 'enum' => FieldId::seoWire()],
                    'description' => 'Optional subset of field ids to return; omit for all.',
                ],
            ],
        ];
    }

    protected function fetch(array $input, ActorContext $ctx): mixed
    {
        $subject = $this->requireSubject($input);
        $state = $this->projector->project($subject);

        $requested = $this->requestedFields($input);

        $fields = [];
        $provenance = [];
        $effectiveSource = [];

        foreach (FieldId::cases() as $field) {
            if ($requested !== null && !in_array($field, $requested, true)) {
                continue;
            }

            if ($state->has($field)) {
                $value = $state->get($field);
                $fields[$field->value] = $this->normalize($value);
                $prov = $state->provenanceOf($field);
                $provenance[$field->value] = $prov?->toArray();
                $effectiveSource[$field->value] = 'agentseo';
                continue;
            }

            // Fall back to the incumbent's effective value (read-only).
            if ($this->adapter !== null) {
                $adapterValue = $this->adapterValue($subject, $field);
                if ($adapterValue !== null) {
                    $fields[$field->value] = $this->normalize($adapterValue);
                    $effectiveSource[$field->value] = $this->adapter->id();
                }
            }
        }

        return [
            'subject_urn' => $subject->toString(),
            'stream_version' => $state->streamVersion,
            'expected_version' => $state->streamVersion,
            'fields' => $fields,
            'provenance' => $provenance,
            'effective_source' => $effectiveSource,
        ];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return list<FieldId>|null null = all fields
     */
    private function requestedFields(array $input): ?array
    {
        $raw = $input['fields'] ?? null;
        if (!is_array($raw) || $raw === []) {
            return null;
        }
        $out = [];
        foreach ($raw as $value) {
            if (is_string($value)) {
                $field = FieldId::tryFromWire($value);
                if ($field !== null) {
                    $out[] = $field;
                }
            }
        }

        return $out === [] ? null : $out;
    }

    private function adapterValue(\WposSeo\Contracts\SubjectUrn $subject, FieldId $field): mixed
    {
        $adapter = $this->adapter;
        if ($adapter === null || !$adapter->capabilities()->canRead) {
            return null;
        }
        $state = $adapter->read($subject);

        return $state->has($field) ? $state->get($field) : null;
    }

    private function normalize(mixed $value): mixed
    {
        if ($value instanceof \WposSeo\Contracts\RobotsDirective) {
            return $value->toArray();
        }

        return $value;
    }
}
