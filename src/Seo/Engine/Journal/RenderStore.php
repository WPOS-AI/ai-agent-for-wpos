<?php

declare(strict_types=1);

namespace WposSeo\Journal;

defined('ABSPATH') || exit;

use WposSeo\Contracts\RenderedHead;
use WposSeo\Contracts\RenderStoreInterface;
use WposSeo\Contracts\Schema;
use WposSeo\Contracts\SubjectUrn;

/**
 * `$wpdb`-backed `wpos_seo_render` frozen-head store (CONTRACT §2; satisfies
 * RenderStoreContractTest).
 *
 * One head row per subject (PRIMARY KEY subject_urn): put() upserts, get()
 * round-trips, forget() drops the head (e.g. on takeover handoff back to an
 * incumbent renderer).
 */
final class RenderStore implements RenderStoreInterface
{
    private readonly string $table;

    public function __construct(private readonly object $wpdb)
    {
        $this->table = $wpdb->prefix . Schema::TABLE_RENDER;
    }

    public function get(SubjectUrn $subject): ?RenderedHead
    {
        $sql = $this->wpdb->prepare(
            "SELECT * FROM {$this->table} WHERE subject_urn = %s LIMIT 1",
            $subject->toString(),
        );

        /** @var array<string, mixed>|null $row */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql was built by $wpdb->prepare() just above.
        $row = $this->wpdb->get_row($sql, ARRAY_A);
        if (!is_array($row)) {
            return null;
        }

        return new RenderedHead(
            subject: $subject,
            renderHtml: (string) $row['render_html'],
            jsonLd: $row['json_ld'] !== null ? (string) $row['json_ld'] : null,
            renderHash: (string) $row['render_hash'],
            docHash: (string) $row['doc_hash'],
        );
    }

    public function put(RenderedHead $head): void
    {
        $urn = $head->subject->toString();

        $data = [
            'subject_urn' => $urn,
            'render_html' => $head->renderHtml,
            'json_ld' => $head->jsonLd,
            'render_hash' => $head->renderHash,
            'doc_hash' => $head->docHash,
            'rendered_at' => $this->now(),
        ];

        $formats = ['%s', '%s', '%s', '%s', '%s', '%s'];

        if ($this->exists($urn)) {
            $update = $data;
            unset($update['subject_urn']);

            $this->wpdb->update(
                $this->table,
                $update,
                ['subject_urn' => $urn],
                ['%s', '%s', '%s', '%s', '%s'],
                ['%s'],
            );

            return;
        }

        $this->wpdb->insert($this->table, $data, $formats);
    }

    public function forget(SubjectUrn $subject): void
    {
        $this->wpdb->delete(
            $this->table,
            ['subject_urn' => $subject->toString()],
            ['%s'],
        );
    }

    private function exists(string $urn): bool
    {
        $sql = $this->wpdb->prepare(
            "SELECT 1 FROM {$this->table} WHERE subject_urn = %s LIMIT 1",
            $urn,
        );

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql was built by $wpdb->prepare() just above.
        return $this->wpdb->get_var($sql) !== null;
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
    }
}
