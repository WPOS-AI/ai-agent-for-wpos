<?php

declare(strict_types=1);

namespace WposSeo\Tools\Framework;

defined('ABSPATH') || exit;

use WposSeo\Contracts\SubjectUrn;

/**
 * Read-side data port for agentseo.audit.query (CONTRACT §5 read group).
 *
 * The frozen kernel defines no audit interface — the audit backend lives in M8
 * (CONTRACT §9 differentiators) behind M4 write tools. The READ side is M3's, so
 * M3 defines this minimal port and consumes it. NOT a kernel interface; an
 * interface-change request is filed to promote it into Contracts. M8 supplies
 * the real implementation at integration; M3 tests use a fake.
 */
interface AuditProviderInterface
{
    /**
     * @param array<string, mixed> $filters arbitrary query filters (severity, category, …)
     *
     * @return list<array<string, mixed>> findings: {check_id, severity, message, field_id?, …}
     */
    public function query(SubjectUrn $subject, array $filters = [], int $limit = 100): array;
}
