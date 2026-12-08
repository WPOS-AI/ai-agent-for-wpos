<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * A redirect row (CONTRACT §2 `wpos_seo_redirects`). Redirects live in their own
 * table — they are NOT facts. `redirectId` is null until persisted.
 */
final class Redirect
{
    /**
     * @param SubjectUrn  $source     source_urn (aseo:subject:url:…)
     * @param string      $target     target URL (≤2048)
     * @param int         $statusCode HTTP redirect status (default 301)
     * @param bool        $isRegex
     * @param bool        $isActive
     * @param Provenance  $provenance
     * @param string|null $createdAt  DATETIME(6) ISO string; null until persisted
     * @param int|null    $redirectId AUTO_INCREMENT pk; null until persisted
     */
    public function __construct(
        public readonly SubjectUrn $source,
        public readonly string $target,
        public readonly Provenance $provenance,
        public readonly int $statusCode = 301,
        public readonly bool $isRegex = false,
        public readonly bool $isActive = true,
        public readonly ?string $createdAt = null,
        public readonly ?int $redirectId = null,
    ) {
    }

    public function withId(int $redirectId, string $createdAt): self
    {
        return new self(
            source: $this->source,
            target: $this->target,
            provenance: $this->provenance,
            statusCode: $this->statusCode,
            isRegex: $this->isRegex,
            isActive: $this->isActive,
            createdAt: $createdAt,
            redirectId: $redirectId,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'redirect_id' => $this->redirectId,
            'source_urn' => $this->source->toString(),
            'target' => $this->target,
            'status_code' => $this->statusCode,
            'is_regex' => $this->isRegex,
            'is_active' => $this->isActive,
            'provenance' => $this->provenance->toArray(),
            'created_at' => $this->createdAt,
        ];
    }
}
