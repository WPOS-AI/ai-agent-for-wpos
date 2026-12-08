<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

use InvalidArgumentException;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

/**
 * Lossless robots directive (CONTRACT §3) — the canonical superset replacing
 * the three incompatible incumbent encodings (Yoast tri-state int, Rank Math
 * serialized array, AIOSEO robots_default gate). Adapters down-encode via
 * SeoProviderAdapter::encodeRobots().
 */
final class RobotsDirective
{
    /** @var list<string> the closed set of advanced directives */
    public const ADVANCED = [
        'noimageindex',
        'noarchive',
        'nosnippet',
        'nositelinkssearchbox',
        'notranslate',
        'noodp',
    ];

    public const PREVIEW_NONE = 'none';
    public const PREVIEW_STANDARD = 'standard';
    public const PREVIEW_LARGE = 'large';

    /** @var list<string> valid max_image_preview enum values */
    public const IMAGE_PREVIEWS = [self::PREVIEW_NONE, self::PREVIEW_STANDARD, self::PREVIEW_LARGE];

    /**
     * @param bool|null    $index            null = inherit
     * @param bool|null    $follow           null = inherit
     * @param list<string> $advanced         subset of self::ADVANCED
     * @param int|null     $maxSnippet       -1 unlimited, 0 none, N chars
     * @param string|null  $maxImagePreview  none|standard|large|null
     * @param int|null     $maxVideoPreview  seconds; -1 unlimited
     */
    public function __construct(
        public readonly ?bool $index = null,
        public readonly ?bool $follow = null,
        public readonly array $advanced = [],
        public readonly ?int $maxSnippet = null,
        public readonly ?string $maxImagePreview = null,
        public readonly ?int $maxVideoPreview = null,
    ) {
        foreach ($advanced as $a) {
            if (!in_array($a, self::ADVANCED, true)) {
                throw new InvalidArgumentException('Unknown robots advanced directive "' . (string) $a . '".');
            }
        }
        if ($maxImagePreview !== null && !in_array($maxImagePreview, self::IMAGE_PREVIEWS, true)) {
            throw new InvalidArgumentException('Invalid max_image_preview "' . $maxImagePreview . '".');
        }
    }

    /**
     * @param array{
     *     index?: bool|null,
     *     follow?: bool|null,
     *     advanced?: list<string>,
     *     max_snippet?: int|null,
     *     max_image_preview?: string|null,
     *     max_video_preview?: int|null
     * } $data
     */
    public static function fromArray(array $data): self
    {
        $advanced = $data['advanced'] ?? [];
        if (!is_array($advanced)) {
            throw new InvalidArgumentException('robots.advanced must be an array.');
        }

        return new self(
            index: array_key_exists('index', $data) ? self::asNullableBool($data['index']) : null,
            follow: array_key_exists('follow', $data) ? self::asNullableBool($data['follow']) : null,
            advanced: array_values($advanced),
            maxSnippet: self::asNullableInt($data['max_snippet'] ?? null),
            maxImagePreview: $data['max_image_preview'] ?? null,
            maxVideoPreview: self::asNullableInt($data['max_video_preview'] ?? null),
        );
    }

    /**
     * @return array{
     *     index: bool|null,
     *     follow: bool|null,
     *     advanced: list<string>,
     *     max_snippet: int|null,
     *     max_image_preview: string|null,
     *     max_video_preview: int|null
     * }
     */
    public function toArray(): array
    {
        return [
            'index' => $this->index,
            'follow' => $this->follow,
            'advanced' => $this->advanced,
            'max_snippet' => $this->maxSnippet,
            'max_image_preview' => $this->maxImagePreview,
            'max_video_preview' => $this->maxVideoPreview,
        ];
    }

    private static function asNullableBool(mixed $v): ?bool
    {
        return $v === null ? null : (bool) $v;
    }

    private static function asNullableInt(mixed $v): ?int
    {
        return $v === null ? null : (int) $v;
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
