<?php

declare(strict_types=1);

namespace WposSeo\Adapter\Null;

defined('ABSPATH') || exit;

use WposSeo\Contracts\AdapterCaps;
use WposSeo\Contracts\CanonicalSeoState;
use WposSeo\Contracts\ChangeSet;
use WposSeo\Contracts\ProviderInfo;
use WposSeo\Contracts\RobotsDirective;
use WposSeo\Contracts\SeoProviderAdapter;
use WposSeo\Contracts\SubjectUrn;
use WposSeo\Contracts\WriteResult;

/**
 * The standalone (no-incumbent) adapter (CONTRACT §7).
 *
 * WPOS SEO owns the truth (the fact journal) and the <head> render outright;
 * there is no third-party SEO plugin to mirror to or suppress. Consequently the
 * Null adapter is ALWAYS in Takeover — `rendersHead()` is false from the start
 * (no incumbent owns the head) and `takeoverRender()` is a no-op confirmation.
 *
 * read()/write() are intentionally inert mirrors: the Null adapter never holds
 * incumbent truth, so it reports an empty CanonicalSeoState and acknowledges
 * writes without persisting anything of its own (the journal + state projection
 * are the source of truth, owned by the engine, not by this adapter). This keeps
 * the SeoProviderAdapter contract total while making the standalone case a true
 * no-op mirror.
 *
 * Lossless by construction: there is no native encoding to down-encode into, so
 * `encodeRobots()` returns the canonical array form and `lossyFields` is empty.
 */
final class NullAdapter implements SeoProviderAdapter
{
    public const ID = 'null';

    /** Whether WPOS SEO has been wired to emit the head for the standalone case. */
    private bool $headTakenOver = true;

    public function id(): string
    {
        return self::ID;
    }

    /**
     * The Null adapter is always "detected": standalone operation is the
     * default. There is no incumbent version to gate, so supported_range is
     * null and the migration mode is permanently Takeover.
     */
    public function detect(): ?ProviderInfo
    {
        return new ProviderInfo(
            id: self::ID,
            name: 'WPOS SEO (standalone)',
            version: '1.0.0',
            supportedRange: null,
            migrationMode: ProviderInfo::MIGRATION_TAKEOVER,
            isActive: true,
        );
    }

    /**
     * The Null adapter holds no incumbent truth: it always reports an empty
     * canonical state. The engine's state projection (replayed from the fact
     * journal) is the real source of truth in standalone mode.
     */
    public function read(SubjectUrn $subject): CanonicalSeoState
    {
        return new CanonicalSeoState(
            subject: $subject,
            fields: [],
            valueHashes: [],
            streamVersion: 0,
        );
    }

    /**
     * No incumbent mirror exists, so every write succeeds losslessly without
     * persisting anything outside the journal. We still report the requested
     * fields as written so callers see a consistent WriteResult.
     */
    public function write(SubjectUrn $subject, ChangeSet $changeSet): WriteResult
    {
        $written = [];
        foreach ($changeSet->items as $item) {
            // Inherit means "leave untouched": nothing to mirror, nothing written.
            if ($item->intent->isInherit()) {
                continue;
            }
            $written[] = $item->fieldId;
        }

        return WriteResult::success($written);
    }

    /**
     * No incumbent render/meta cache exists to evict in standalone mode.
     */
    public function invalidate(SubjectUrn $subject): void
    {
        // Intentionally a no-op: there is no incumbent cache.
    }

    /**
     * Lossless passthrough — the canonical array form is the native encoding for
     * the standalone renderer (M6), which consumes RobotsDirective directly.
     *
     * @return array{
     *     index: bool|null,
     *     follow: bool|null,
     *     advanced: list<string>,
     *     max_snippet: int|null,
     *     max_image_preview: string|null,
     *     max_video_preview: int|null
     * }
     */
    public function encodeRobots(RobotsDirective $robots): mixed
    {
        return $robots->toArray();
    }

    /**
     * In standalone mode no incumbent ever owns the head: WPOS SEO renders it.
     * From the adapter's vantage point the incumbent (which does not exist) does
     * not render the head, so this is always false.
     */
    public function rendersHead(): bool
    {
        return false;
    }

    /**
     * Always-Takeover: there is nothing to suppress. This simply records that
     * WPOS SEO owns head emission (idempotent confirmation).
     */
    public function takeoverRender(): void
    {
        $this->headTakenOver = true;
    }

    public function capabilities(): AdapterCaps
    {
        return new AdapterCaps(
            canRead: true,
            canWrite: true,
            canSchema: true,
            canInvalidate: true,
            rendersHead: false,
            lossyFields: [],
        );
    }
}
