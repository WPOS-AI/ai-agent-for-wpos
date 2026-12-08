<?php

declare(strict_types=1);

namespace WposSeo\Render;

defined('ABSPATH') || exit;

use WposSeo\Contracts\CanonicalSeoState;
use WposSeo\Contracts\FieldId;
use WposSeo\Contracts\RenderedHead;
use WposSeo\Contracts\RendererInterface;
use WposSeo\Contracts\RobotsDirective;

/**
 * Pure head renderer (CONTRACT §7 render; BUILD M6).
 *
 * render() is a pure, deterministic function of CanonicalSeoState → RenderedHead.
 * Same input MUST yield byte-equal output so render_hash drives render-parity
 * verification (TransactionEngine VERIFY). No side effects, no globals, no clock,
 * no randomness.
 *
 * Emitted head (sentinel-fenced) in a fixed, canonical order:
 *   <title>                          ← title
 *   <meta name="description">        ← description
 *   <link rel="canonical">           ← canonical
 *   <meta name="robots">             ← robots (RobotsDirective → google directive string)
 *   <meta property="og:title">       ← og_title
 *   <meta property="og:description"> ← og_description
 *   <meta property="og:image">       ← og_image
 *   <meta name="twitter:card">       ← twitter_card_type
 *   <meta name="twitter:title">      ← twitter_title
 *   <meta name="twitter:description">← twitter_description
 *   <meta name="twitter:image">      ← twitter_image
 *   <script type="application/ld+json"> ← JSON-LD (schema_type[/_options] + eeat_*)
 *
 * Fields that are absent / inheriting (not present in the state field map) emit
 * nothing. Empty-string values are treated as inheriting and emit nothing, so
 * the head never carries empty tags.
 *
 * render_hash = sha256 of the full rendered head bytes (sentinels included).
 * doc_hash    = sha256 over the source state value_hashes in deterministic key
 *               order — lets a stored projection detect staleness without a
 *               re-render.
 */
final class Renderer implements RendererInterface
{
    public function render(CanonicalSeoState $state): RenderedHead
    {
        $lines = [];

        foreach ($this->headLines($state) as $line) {
            $lines[] = $line;
        }

        $jsonLd = $this->renderJsonLd($state);

        $inner = implode("\n", $lines);

        // Fence the visible head. The JSON-LD script lives inside the fence too
        // so the whole WPOS SEO contribution is replaceable as one block.
        $body = $inner;
        if ($jsonLd !== null) {
            $script = '<script type="application/ld+json">' . $jsonLd . '</script>';
            $body = $body === '' ? $script : $body . "\n" . $script;
        }

        $html = RenderedHead::BEGIN_SENTINEL
            . "\n" . $body . "\n"
            . RenderedHead::END_SENTINEL;

        return new RenderedHead(
            subject: $state->subject,
            renderHtml: $html,
            jsonLd: $jsonLd,
            renderHash: hash('sha256', $html),
            docHash: $this->docHash($state),
        );
    }

    /**
     * Emit the visible head tags in canonical order. Generator so callers keep
     * a stable, deterministic ordering regardless of the field map's key order.
     *
     * @return iterable<string>
     */
    private function headLines(CanonicalSeoState $state): iterable
    {
        $title = $this->stringField($state, FieldId::Title);
        if ($title !== null) {
            yield '<title>' . $this->esc($title) . '</title>';
        }

        $description = $this->stringField($state, FieldId::Description);
        if ($description !== null) {
            yield $this->metaName('description', $description);
        }

        $canonical = $this->stringField($state, FieldId::Canonical);
        if ($canonical !== null) {
            yield '<link rel="canonical" href="' . $this->esc($canonical) . '">';
        }

        $robots = $this->robotsContent($state);
        if ($robots !== null) {
            yield $this->metaName('robots', $robots);
        }

        $ogTitle = $this->stringField($state, FieldId::OgTitle);
        if ($ogTitle !== null) {
            yield $this->metaProperty('og:title', $ogTitle);
        }

        $ogDescription = $this->stringField($state, FieldId::OgDescription);
        if ($ogDescription !== null) {
            yield $this->metaProperty('og:description', $ogDescription);
        }

        $ogImage = $this->stringField($state, FieldId::OgImage);
        if ($ogImage !== null) {
            yield $this->metaProperty('og:image', $ogImage);
        }

        $twitterCard = $this->stringField($state, FieldId::TwitterCardType);
        if ($twitterCard !== null) {
            yield $this->metaName('twitter:card', $twitterCard);
        }

        $twitterTitle = $this->stringField($state, FieldId::TwitterTitle);
        if ($twitterTitle !== null) {
            yield $this->metaName('twitter:title', $twitterTitle);
        }

        $twitterDescription = $this->stringField($state, FieldId::TwitterDescription);
        if ($twitterDescription !== null) {
            yield $this->metaName('twitter:description', $twitterDescription);
        }

        $twitterImage = $this->stringField($state, FieldId::TwitterImage);
        if ($twitterImage !== null) {
            yield $this->metaName('twitter:image', $twitterImage);
        }
    }

    /**
     * Read a field as a non-empty trimmed string, or null when the field is
     * absent / inheriting / empty.
     */
    private function stringField(CanonicalSeoState $state, FieldId $field): ?string
    {
        if (!$state->has($field)) {
            return null;
        }
        $value = $state->get($field);
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * Build the `robots` meta content from a RobotsDirective, or null when the
     * field is absent or carries no effective directive.
     *
     * Order of tokens is fixed: index/follow first, then advanced (in the
     * canonical ADVANCED order), then max-* directives.
     */
    private function robotsContent(CanonicalSeoState $state): ?string
    {
        if (!$state->has(FieldId::Robots)) {
            return null;
        }
        $value = $state->get(FieldId::Robots);

        if (is_array($value)) {
            $value = RobotsDirective::fromArray($value);
        }
        if (!$value instanceof RobotsDirective) {
            return null;
        }

        $tokens = [];

        if ($value->index !== null) {
            $tokens[] = $value->index ? 'index' : 'noindex';
        }
        if ($value->follow !== null) {
            $tokens[] = $value->follow ? 'follow' : 'nofollow';
        }

        // Emit advanced directives in the canonical closed-set order for
        // determinism, regardless of the order they were stored in.
        foreach (RobotsDirective::ADVANCED as $directive) {
            if (in_array($directive, $value->advanced, true)) {
                $tokens[] = $directive;
            }
        }

        if ($value->maxSnippet !== null) {
            $tokens[] = 'max-snippet:' . $value->maxSnippet;
        }
        if ($value->maxImagePreview !== null) {
            $tokens[] = 'max-image-preview:' . $value->maxImagePreview;
        }
        if ($value->maxVideoPreview !== null) {
            $tokens[] = 'max-video-preview:' . $value->maxVideoPreview;
        }

        if ($tokens === []) {
            return null;
        }

        return implode(', ', $tokens);
    }

    /**
     * Build a stable, compact JSON-LD document from the schema/EEAT fields, or
     * null when no schema type is set.
     */
    private function renderJsonLd(CanonicalSeoState $state): ?string
    {
        $schemaType = $this->stringField($state, FieldId::SchemaType);
        if ($schemaType === null) {
            return null;
        }

        // Build with a fixed key order so output is byte-stable. ksort is not
        // used because we want @context/@type first by convention.
        $doc = [
            '@context' => 'https://schema.org',
            '@type' => $schemaType,
        ];

        $author = $this->stringField($state, FieldId::EeatAuthor);
        if ($author !== null) {
            $doc['author'] = [
                '@type' => 'Person',
                'name' => $author,
            ];
        }

        $updated = $this->stringField($state, FieldId::EeatUpdated);
        if ($updated !== null) {
            $doc['dateModified'] = $updated;
        }

        // schema_type_options is an opaque associative bag; merge deterministically.
        if ($state->has(FieldId::SchemaTypeOptions)) {
            $options = $state->get(FieldId::SchemaTypeOptions);
            if (is_array($options) && $options !== []) {
                ksort($options);
                foreach ($options as $key => $val) {
                    if (is_string($key) && !array_key_exists($key, $doc)) {
                        $doc[$key] = $val;
                    }
                }
            }
        }

        $encoded = json_encode(
            $doc,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_THROW_ON_ERROR
        );

        return $encoded;
    }

    /**
     * Aggregate the source value_hashes into a single doc_hash. Deterministic:
     * keys are sorted so the digest is independent of map insertion order.
     */
    private function docHash(CanonicalSeoState $state): string
    {
        $hashes = $state->valueHashes;
        ksort($hashes);

        return hash('sha256', json_encode($hashes, JSON_UNESCAPED_SLASHES) ?: '');
    }

    private function metaName(string $name, string $content): string
    {
        return '<meta name="' . $this->esc($name) . '" content="' . $this->esc($content) . '">';
    }

    private function metaProperty(string $property, string $content): string
    {
        return '<meta property="' . $this->esc($property) . '" content="' . $this->esc($content) . '">';
    }

    /**
     * HTML-attribute-safe escaping. Deterministic and lossless for hashing.
     */
    private function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
