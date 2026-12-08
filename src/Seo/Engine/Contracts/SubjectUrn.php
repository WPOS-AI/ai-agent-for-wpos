<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

use InvalidArgumentException;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

/**
 * Stable, slug-rename-proof addressing for an SEO subject (CONTRACT §3).
 *
 * Grammar (prefix "aseo:subject:"):
 *   post/{id}
 *   term/{id}
 *   user/{id}
 *   archive:post_type/{slug}
 *   archive:taxonomy/{slug}/{id}
 *   special:(home|404|search|author|blog)
 *   url:{abs-uri}
 *
 * The full URN string is ≤191 chars (matches the VARCHAR(191) column width).
 */
final class SubjectUrn
{
    public const PREFIX = 'aseo:subject:';
    public const MAX_LENGTH = 191;

    public const KIND_POST = 'post';
    public const KIND_TERM = 'term';
    public const KIND_USER = 'user';
    public const KIND_ARCHIVE_POST_TYPE = 'archive:post_type';
    public const KIND_ARCHIVE_TAXONOMY = 'archive:taxonomy';
    public const KIND_SPECIAL = 'special';
    public const KIND_URL = 'url';

    /** @var list<string> */
    public const SPECIAL_SLUGS = ['home', '404', 'search', 'author', 'blog'];

    /**
     * @param string       $kind  one of the KIND_* constants
     * @param list<string> $parts identifier segments after the kind (e.g. ['12'] or ['category','5'])
     */
    private function __construct(
        public readonly string $kind,
        public readonly array $parts,
        private readonly string $canonical,
    ) {
    }

    /**
     * Parse a wire URN string into a validated SubjectUrn.
     *
     * @throws InvalidArgumentException on any grammar violation; callers
     *         translate this into a SUBJECT_UNRESOLVABLE AgentError.
     */
    public static function parse(string $urn): self
    {
        if (strlen($urn) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('SubjectUrn exceeds ' . self::MAX_LENGTH . ' chars.');
        }
        if (!str_starts_with($urn, self::PREFIX)) {
            throw new InvalidArgumentException('SubjectUrn must start with "' . self::PREFIX . '".');
        }

        $body = substr($urn, strlen(self::PREFIX));
        if ($body === '') {
            throw new InvalidArgumentException('SubjectUrn body is empty.');
        }

        // url:{abs-uri} — the remainder is an opaque absolute URI (may itself contain slashes/colons).
        if (str_starts_with($body, 'url:')) {
            $uri = substr($body, 4);
            if ($uri === '' || !self::looksAbsoluteUri($uri)) {
                throw new InvalidArgumentException('SubjectUrn url: must carry an absolute URI.');
            }

            return new self(self::KIND_URL, [$uri], $urn);
        }

        // special:(home|404|search|author|blog)
        if (str_starts_with($body, 'special:')) {
            $slug = substr($body, strlen('special:'));
            if (!in_array($slug, self::SPECIAL_SLUGS, true)) {
                throw new InvalidArgumentException('Unknown special subject "' . $slug . '".');
            }

            return new self(self::KIND_SPECIAL, [$slug], $urn);
        }

        // archive:post_type/{slug}
        if (str_starts_with($body, 'archive:post_type/')) {
            $slug = substr($body, strlen('archive:post_type/'));
            if ($slug === '' || str_contains($slug, '/')) {
                throw new InvalidArgumentException('archive:post_type requires a single slug segment.');
            }

            return new self(self::KIND_ARCHIVE_POST_TYPE, [$slug], $urn);
        }

        // archive:taxonomy/{slug}/{id}
        if (str_starts_with($body, 'archive:taxonomy/')) {
            $rest = substr($body, strlen('archive:taxonomy/'));
            $segs = explode('/', $rest);
            if (count($segs) !== 2 || $segs[0] === '' || !self::isIntId($segs[1])) {
                throw new InvalidArgumentException('archive:taxonomy requires {slug}/{int id}.');
            }

            return new self(self::KIND_ARCHIVE_TAXONOMY, [$segs[0], $segs[1]], $urn);
        }

        // post/{id} | term/{id} | user/{id}
        $segs = explode('/', $body);
        if (count($segs) === 2 && in_array($segs[0], [self::KIND_POST, self::KIND_TERM, self::KIND_USER], true)) {
            if (!self::isIntId($segs[1])) {
                throw new InvalidArgumentException($segs[0] . ' requires an integer id.');
            }

            return new self($segs[0], [$segs[1]], $urn);
        }

        throw new InvalidArgumentException('Unrecognized SubjectUrn grammar: "' . $urn . '".');
    }

    /**
     * Validate without throwing.
     */
    public static function isValid(string $urn): bool
    {
        try {
            self::parse($urn);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    public static function forPost(int $id): self
    {
        return self::parse(self::PREFIX . self::KIND_POST . '/' . $id);
    }

    public static function forTerm(int $id): self
    {
        return self::parse(self::PREFIX . self::KIND_TERM . '/' . $id);
    }

    public static function forUrl(string $absoluteUri): self
    {
        return self::parse(self::PREFIX . 'url:' . $absoluteUri);
    }

    public function toString(): string
    {
        return $this->canonical;
    }

    public function __toString(): string
    {
        return $this->canonical;
    }

    public function equals(self $other): bool
    {
        return $this->canonical === $other->canonical;
    }

    private static function isIntId(string $s): bool
    {
        return $s !== '' && ctype_digit($s);
    }

    private static function looksAbsoluteUri(string $s): bool
    {
        // Absolute URI: has a scheme followed by "://" (http, https, etc.).
        return (bool) preg_match('#^[a-z][a-z0-9+.\-]*://#i', $s);
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
