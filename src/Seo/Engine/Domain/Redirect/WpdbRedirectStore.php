<?php

declare(strict_types=1);

namespace WposSeo\Domain\Redirect;

defined('ABSPATH') || exit;

use WposSeo\Contracts\Provenance;
use WposSeo\Contracts\Redirect;
use WposSeo\Contracts\RedirectStoreInterface;
use WposSeo\Contracts\SubjectUrn;
use DateTimeImmutable;
use DateTimeZone;

/**
 * wpdb-backed persistence for the redirect domain table `{prefix}wpos_seo_redirects`
 * (CONTRACT §2/§7). Backs the redirect.* tools (M8).
 *
 * Satisfies RedirectStoreContractTest:
 *  - upsert() inserts a new row (assigning redirect_id) and deactivates any
 *    previously-active redirect for the same source_urn (replace semantics).
 *  - findBySource() returns the active redirect for a source, or null.
 *  - delete() removes a redirect by id; subsequent lookups miss.
 *  - all() enumerates every (active and inactive) redirect for export.
 *
 * The class never assumes WordPress globals are present: it accepts the wpdb
 * handle by constructor injection, which keeps it unit-testable while binding to
 * the same surface (`$wpdb`) the plugin exposes at runtime.
 *
 * @phpstan-type WpdbLike object{prefix: string}
 */
final class WpdbRedirectStore implements RedirectStoreInterface
{
    /**
     * The wpdb instance. Typed as object so this file does not require the
     * WordPress runtime to be loaded for static analysis; at runtime it is the
     * global \wpdb.
     */
    private object $wpdb;

    private string $table;

    /**
     * @param object|null $wpdb wpdb handle; defaults to the global $wpdb.
     */
    public function __construct(?object $wpdb = null)
    {
        if ($wpdb === null) {
            /** @var object $globalWpdb */
            $globalWpdb = $GLOBALS['wpdb'];
            $wpdb = $globalWpdb;
        }
        $this->wpdb = $wpdb;
        /** @var string $prefix */
        $prefix = $this->wpdb->prefix;
        $this->table = $prefix . 'wpos_seo_redirects';
    }

    public function upsert(Redirect $redirect): Redirect
    {
        // Replace semantics: deactivate any currently-active redirect for the
        // same source before inserting the new active row. Soft-deactivation
        // keeps history available to all()/export while findBySource() returns
        // only the freshly-inserted row.
        $this->deactivateActiveForSource($redirect->source);

        $createdAt = $redirect->createdAt ?? $this->now();

        /** @phpstan-ignore-next-line wpdb provided by WP runtime */
        $this->wpdb->insert(
            $this->table,
            [
                'source_urn' => $redirect->source->toString(),
                'target' => $redirect->target,
                'status_code' => $redirect->statusCode,
                'is_regex' => $redirect->isRegex ? 1 : 0,
                'is_active' => $redirect->isActive ? 1 : 0,
                'provenance' => $this->encodeJson($redirect->provenance->toArray()),
                'created_at' => $createdAt,
            ],
            ['%s', '%s', '%d', '%d', '%d', '%s', '%s'],
        );

        /** @var int $insertId */
        $insertId = (int) $this->wpdb->insert_id;

        return $redirect->withId($insertId, $createdAt);
    }

    public function findBySource(SubjectUrn $source): ?Redirect
    {
        /** @phpstan-ignore-next-line wpdb provided by WP runtime */
        $sql = $this->wpdb->prepare(
            "SELECT * FROM {$this->table} WHERE source_urn = %s AND is_active = 1 ORDER BY redirect_id DESC LIMIT 1",
            $source->toString(),
        );

        /** @var array<string, mixed>|null $row */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql was built by $wpdb->prepare() just above.
        $row = $this->wpdb->get_row($sql, ARRAY_A);
        if ($row === null) {
            return null;
        }

        return $this->hydrate($row);
    }

    public function delete(int $redirectId): bool
    {
        /** @phpstan-ignore-next-line wpdb provided by WP runtime */
        $affected = $this->wpdb->delete(
            $this->table,
            ['redirect_id' => $redirectId],
            ['%d'],
        );

        return is_int($affected) ? $affected > 0 : (bool) $affected;
    }

    /**
     * @return list<Redirect>
     */
    public function all(): array
    {
        /** @phpstan-ignore-next-line wpdb provided by WP runtime */
        $rows = $this->wpdb->get_results(
            "SELECT * FROM {$this->table} ORDER BY redirect_id ASC",
            ARRAY_A,
        );

        if (!is_array($rows)) {
            // @codeCoverageIgnoreStart
            // DB-error guard: non-array only on a query error (never in a healthy DB).
            return [];
            // @codeCoverageIgnoreEnd
        }

        $out = [];
        foreach ($rows as $row) {
            /** @var array<string, mixed> $row */
            $out[] = $this->hydrate($row);
        }

        return $out;
    }

    /**
     * Only the rows the template_redirect handler should evaluate: active rows,
     * ordered so literal matches are cheap and regex rows are tried last.
     *
     * @return list<Redirect>
     */
    public function allActive(): array
    {
        /** @phpstan-ignore-next-line wpdb provided by WP runtime */
        $rows = $this->wpdb->get_results(
            "SELECT * FROM {$this->table} WHERE is_active = 1 ORDER BY is_regex ASC, redirect_id ASC",
            ARRAY_A,
        );

        if (!is_array($rows)) {
            // @codeCoverageIgnoreStart
            // DB-error guard: non-array only on a query error (never in a healthy DB).
            return [];
            // @codeCoverageIgnoreEnd
        }

        $out = [];
        foreach ($rows as $row) {
            /** @var array<string, mixed> $row */
            $out[] = $this->hydrate($row);
        }

        return $out;
    }

    private function deactivateActiveForSource(SubjectUrn $source): void
    {
        /** @phpstan-ignore-next-line wpdb provided by WP runtime */
        $this->wpdb->update(
            $this->table,
            ['is_active' => 0],
            ['source_urn' => $source->toString(), 'is_active' => 1],
            ['%d'],
            ['%s', '%d'],
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): Redirect
    {
        $provenanceRaw = $row['provenance'] ?? null;
        if (is_string($provenanceRaw)) {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($provenanceRaw, true) ?: [];
            // @codeCoverageIgnoreStart
            // The provenance column always stores a JSON string, so the array /
            // null branches below are unreachable on a real read.
        } elseif (is_array($provenanceRaw)) {
            $decoded = $provenanceRaw;
        } else {
            $decoded = [];
        }
        // @codeCoverageIgnoreEnd

        return new Redirect(
            source: SubjectUrn::parse((string) $row['source_urn']),
            target: (string) $row['target'],
            provenance: Provenance::fromArray($decoded),
            statusCode: (int) ($row['status_code'] ?? 301),
            isRegex: (bool) ($row['is_regex'] ?? 0),
            isActive: (bool) ($row['is_active'] ?? 1),
            createdAt: isset($row['created_at']) ? (string) $row['created_at'] : null,
            redirectId: isset($row['redirect_id']) ? (int) $row['redirect_id'] : null,
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function encodeJson(array $data): string
    {
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $json === false ? '{}' : $json;
    }

    private function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
    }
}
