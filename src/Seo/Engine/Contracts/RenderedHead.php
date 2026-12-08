<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * The output of a pure render (CONTRACT §2 render table / §7). The renderer
 * produces sentinel-fenced HTML (<!-- aseo:begin --> … <!-- aseo:end -->) plus
 * optional JSON-LD, and the hashes that drive render-parity verification.
 *
 * `renderHash` = hash of the rendered head bytes. `docHash` = aggregate of the
 * source state value_hashes (lets a projection detect staleness without a
 * re-render).
 */
final class RenderedHead
{
    public const BEGIN_SENTINEL = '<!-- aseo:begin -->';
    public const END_SENTINEL = '<!-- aseo:end -->';

    public function __construct(
        public readonly SubjectUrn $subject,
        public readonly string $renderHtml,
        public readonly ?string $jsonLd,
        public readonly string $renderHash,
        public readonly string $docHash,
    ) {
    }

    /**
     * @return array{
     *     subject_urn: string, render_html: string, json_ld: string|null,
     *     render_hash: string, doc_hash: string
     * }
     */
    public function toArray(): array
    {
        return [
            'subject_urn' => $this->subject->toString(),
            'render_html' => $this->renderHtml,
            'json_ld' => $this->jsonLd,
            'render_hash' => $this->renderHash,
            'doc_hash' => $this->docHash,
        ];
    }
}
