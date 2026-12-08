<?php

declare(strict_types=1);

namespace WposSeo\Domain\Schema;

defined('ABSPATH') || exit;

/**
 * The versioned registry of built-in {@see SchemaNode}s — one per supported
 * schema.org @type (SPEC §2.2a / §3 schema.upsert).
 *
 * The supported set matches the schema.upsert input enum:
 *   Article, BlogPosting, Product, Event, JobPosting, VideoObject,
 *   LocalBusiness, FAQPage, HowTo, Person, Review
 * plus nested helper nodes referenced by `node`/`node[]` properties
 *   (Person, Organization, Offer, PostalAddress, Question, Answer,
 *    HowToStep, AggregateRating).
 *
 * The registry version tracks the X-Schema-Version header. Custom nodes may be
 * registered at runtime via {@see register()}; built-ins are loaded lazily.
 */
final class SchemaNodeRegistry
{
    public const VERSION = 1;

    /** Schema types directly upsertable via schema.upsert (SPEC §3 enum). */
    public const UPSERTABLE_TYPES = [
        'Article',
        'BlogPosting',
        'Product',
        'Event',
        'JobPosting',
        'VideoObject',
        'LocalBusiness',
        'FAQPage',
        'HowTo',
        'Person',
        'Review',
    ];

    /** @var array<string, SchemaNode> schema_type => node */
    private array $nodes = [];

    public function __construct()
    {
        foreach (self::builtinNodes() as $node) {
            $this->nodes[$node->schemaType] = $node;
        }
    }

    public function has(string $schemaType): bool
    {
        return isset($this->nodes[$schemaType]);
    }

    public function get(string $schemaType): ?SchemaNode
    {
        return $this->nodes[$schemaType] ?? null;
    }

    /**
     * Register or override a node (e.g. a site-specific custom type).
     */
    public function register(SchemaNode $node): void
    {
        $this->nodes[$node->schemaType] = $node;
    }

    /**
     * @return list<string> all registered schema types
     */
    public function types(): array
    {
        return array_keys($this->nodes);
    }

    /**
     * Whether a type may be the top-level subject of a schema.upsert.
     */
    public function isUpsertable(string $schemaType): bool
    {
        return in_array($schemaType, self::UPSERTABLE_TYPES, true);
    }

    /**
     * @return list<SchemaNode>
     */
    private static function builtinNodes(): array
    {
        $s = SchemaProperty::TYPE_STRING;
        $url = SchemaProperty::TYPE_URL;
        $num = SchemaProperty::TYPE_NUMBER;
        $date = SchemaProperty::TYPE_DATE;
        $bool = SchemaProperty::TYPE_BOOLEAN;
        $node = SchemaProperty::TYPE_NODE;
        $nodes = SchemaProperty::TYPE_NODE_LIST;

        $prop = static fn (string $type): SchemaProperty => new SchemaProperty($type);
        $ref = static fn (string $type, string $nodeRef): SchemaProperty => new SchemaProperty($type, $nodeRef);

        return [
            // ---- Nested helper nodes ----
            new SchemaNode('Person', [
                'name' => $prop($s),
                'url' => $prop($url),
                'image' => $prop($url),
                'jobTitle' => $prop($s),
                'sameAs' => $prop($url),
                'description' => $prop($s),
            ], ['name']),

            new SchemaNode('Organization', [
                'name' => $prop($s),
                'url' => $prop($url),
                'logo' => $prop($url),
                'sameAs' => $prop($url),
            ], ['name']),

            new SchemaNode('PostalAddress', [
                'streetAddress' => $prop($s),
                'addressLocality' => $prop($s),
                'addressRegion' => $prop($s),
                'postalCode' => $prop($s),
                'addressCountry' => $prop($s),
            ]),

            new SchemaNode('Offer', [
                'price' => $prop($num),
                'priceCurrency' => $prop($s),
                'availability' => $prop($s),
                'url' => $prop($url),
                'priceValidUntil' => $prop($date),
            ], ['price', 'priceCurrency']),

            new SchemaNode('AggregateRating', [
                'ratingValue' => $prop($num),
                'reviewCount' => $prop($num),
                'bestRating' => $prop($num),
                'worstRating' => $prop($num),
            ], ['ratingValue']),

            new SchemaNode('Question', [
                'name' => $prop($s),
                'acceptedAnswer' => $ref($node, 'Answer'),
            ], ['name', 'acceptedAnswer']),

            new SchemaNode('Answer', [
                'text' => $prop($s),
            ], ['text']),

            new SchemaNode('HowToStep', [
                'name' => $prop($s),
                'text' => $prop($s),
                'url' => $prop($url),
                'image' => $prop($url),
            ], ['text']),

            new SchemaNode('Place', [
                'name' => $prop($s),
                'address' => $ref($node, 'PostalAddress'),
            ]),

            // ---- Top-level upsertable nodes ----
            new SchemaNode('Article', [
                'headline' => $prop($s),
                'description' => $prop($s),
                'image' => $prop($url),
                'author' => $ref($node, 'Person'),
                'publisher' => $ref($node, 'Organization'),
                'datePublished' => $prop($date),
                'dateModified' => $prop($date),
                'mainEntityOfPage' => $prop($url),
            ], ['headline']),

            new SchemaNode('BlogPosting', [
                'headline' => $prop($s),
                'description' => $prop($s),
                'image' => $prop($url),
                'author' => $ref($node, 'Person'),
                'publisher' => $ref($node, 'Organization'),
                'datePublished' => $prop($date),
                'dateModified' => $prop($date),
                'mainEntityOfPage' => $prop($url),
            ], ['headline']),

            new SchemaNode('Product', [
                'name' => $prop($s),
                'description' => $prop($s),
                'image' => $prop($url),
                'sku' => $prop($s),
                'brand' => $ref($node, 'Organization'),
                'offers' => $ref($node, 'Offer'),
                'aggregateRating' => $ref($node, 'AggregateRating'),
            ], ['name']),

            new SchemaNode('Event', [
                'name' => $prop($s),
                'description' => $prop($s),
                'startDate' => $prop($date),
                'endDate' => $prop($date),
                'eventStatus' => $prop($s),
                'eventAttendanceMode' => $prop($s),
                'location' => $ref($node, 'Place'),
                'image' => $prop($url),
                'offers' => $ref($node, 'Offer'),
                'organizer' => $ref($node, 'Organization'),
            ], ['name', 'startDate']),

            new SchemaNode('JobPosting', [
                'title' => $prop($s),
                'description' => $prop($s),
                'datePosted' => $prop($date),
                'validThrough' => $prop($date),
                'employmentType' => $prop($s),
                'hiringOrganization' => $ref($node, 'Organization'),
                'jobLocation' => $ref($node, 'Place'),
                'baseSalary' => $prop($num),
            ], ['title', 'description', 'datePosted', 'hiringOrganization']),

            new SchemaNode('VideoObject', [
                'name' => $prop($s),
                'description' => $prop($s),
                'thumbnailUrl' => $prop($url),
                'uploadDate' => $prop($date),
                'contentUrl' => $prop($url),
                'embedUrl' => $prop($url),
                'duration' => $prop($s),
            ], ['name', 'description', 'thumbnailUrl', 'uploadDate']),

            new SchemaNode('LocalBusiness', [
                'name' => $prop($s),
                'description' => $prop($s),
                'image' => $prop($url),
                'url' => $prop($url),
                'telephone' => $prop($s),
                'priceRange' => $prop($s),
                'address' => $ref($node, 'PostalAddress'),
                'aggregateRating' => $ref($node, 'AggregateRating'),
            ], ['name']),

            new SchemaNode('FAQPage', [
                'mainEntity' => $ref($nodes, 'Question'),
            ], ['mainEntity']),

            new SchemaNode('HowTo', [
                'name' => $prop($s),
                'description' => $prop($s),
                'totalTime' => $prop($s),
                'step' => $ref($nodes, 'HowToStep'),
                'image' => $prop($url),
            ], ['name', 'step']),

            new SchemaNode('Review', [
                'reviewBody' => $prop($s),
                'author' => $ref($node, 'Person'),
                'datePublished' => $prop($date),
                'reviewRating' => $ref($node, 'AggregateRating'),
                'itemReviewed' => $prop($s),
            ], ['author']),
        ];
    }
}
