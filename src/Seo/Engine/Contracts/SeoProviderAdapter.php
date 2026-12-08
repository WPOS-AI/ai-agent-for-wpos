<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * The incumbent-SEO-plugin adapter (CONTRACT §7). One implementation per
 * incumbent (Yoast / Rank Math / AIOSEO) plus a Null adapter for standalone
 * (always Takeover) operation.
 *
 * Contract highlights (asserted by SeoProviderAdapterContractTest against
 * FakeAdapter — the verified incumbent edge cases are M5a/b/c acceptance
 * criteria, not kernel ones):
 *  - id() ∈ {yoast, rankmath, aioseo, null}.
 *  - read() returns a CanonicalSeoState; adapters that mutate-on-read (AIOSEO)
 *    MUST read-twice-equal before snapshotting.
 *  - write() returns a WriteResult listing written + lossy fields.
 *  - encodeRobots() down-encodes a canonical RobotsDirective to the native
 *    representation (mixed: int / array / option set).
 *  - takeoverRender() suppresses the incumbent head (Yoast: remove the
 *    call_wpseo_head action at priority 1, not the wpseo_head no-op).
 */
interface SeoProviderAdapter
{
    /** 'yoast'|'rankmath'|'aioseo'|'null' */
    public function id(): string;

    /** Null when the incumbent is not active. */
    public function detect(): ?ProviderInfo;

    public function read(SubjectUrn $subject): CanonicalSeoState;

    public function write(SubjectUrn $subject, ChangeSet $changeSet): WriteResult;

    /** Evict any incumbent render/meta cache for the subject. */
    public function invalidate(SubjectUrn $subject): void;

    /** Down-encode a canonical robots directive to the native encoding. */
    public function encodeRobots(RobotsDirective $robots): mixed;

    /** Whether the incumbent currently owns the <head> output. */
    public function rendersHead(): bool;

    /** Suppress the incumbent head so WPOS SEO can render (Takeover). */
    public function takeoverRender(): void;

    public function capabilities(): AdapterCaps;
}
