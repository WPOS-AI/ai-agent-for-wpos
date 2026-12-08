<?php

declare(strict_types=1);

namespace WposSeo\Tools\Write\Service;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ActorContext;
use WposSeo\Contracts\SubjectUrn;

/**
 * Backend for agentseo.schema.upsert (CONTRACT §5; build module M8 Domain/Schema).
 *
 * M4 owns the TOOL; M8 supplies the concrete service. Implementations upsert a
 * JSON-LD schema block for a subject. When the active incumbent refuses schema
 * writes (free-tier gate, e.g. Yoast/AIOSEO can_schema:false) the service MUST
 * raise the kernel SCHEMA_REFUSED condition; the tool surfaces it.
 */
interface SchemaServiceInterface
{
    /**
     * Preview the schema upsert WITHOUT writing (mode=plan).
     *
     * @param array<string, mixed> $schema JSON-LD object (must carry @type)
     *
     * @return array<string, mixed>
     */
    public function previewUpsert(SubjectUrn $subject, string $schemaType, array $schema, ActorContext $ctx): array;

    /**
     * Upsert the schema block (mode=apply).
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    public function upsert(SubjectUrn $subject, string $schemaType, array $schema, ActorContext $ctx, ?string $eventUlid): array;
}
