<?php
/**
 * JSON-LD Schema Graph Generator
 *
 * Generates connected JSON-LD schema markup with @graph array.
 * Supports: WebSite, WebPage, Organization, Person, Article, BlogPosting, Breadcrumb, FAQ.
 *
 * @package WPOS\Seo
 */

namespace WPOS\Seo;

defined('ABSPATH') || exit;

use WPOS\Database\SeoRepository;

class SchemaGenerator
{
    /** Bump when the generated graph changes meaning; stale STAMPED graphs are rebuilt on request. */
    public const SCHEMA_VERSION = 2;
    /** Provenance stamp: {v: generator version, h: hash of the graph as generated}. */
    public const META_STAMP = '_wpos_seo_schema_gen';
    /** One-slot backup of the graph an explicit regenerate replaced. */
    public const META_PREVIOUS = '_wpos_seo_schema_prev';

    /** Stamp value for a hand/agent-authored graph ({@see self::markHandAuthored()}). */
    public const HAND_MARKER = ['v' => 0, 'h' => '', 'hand' => 1];

    private SeoRepository $repository;

    public function __construct()
    {
        $this->repository = new SeoRepository();
    }

    /**
     * Read a post's SEO row. When the WPOS SEO engine is authoritative, source it
     * from the journal + SeoSideStore (readLegacyShape) so schema_graph survives
     * legacy-table retirement (C2.4) — otherwise retiring wp_wpos_seo_*
     * would silently drop hand/AI-authored @graph and regenerate from scratch.
     * Falls back to the legacy row when the engine is off or has no shape.
     *
     * @return array<string, mixed>|null
     */
    private function readMeta(int $postId): ?array
    {
        // Gate on rendersHead() (wpos_seo), NOT isEnabled() (shadow OR wpos_seo):
        // in shadow the legacy frontend still renders and the phase is documented
        // zero-impact, so we must NOT add a per-pageview engine dispatch or source
        // JSON-LD from the journal there. Only once the engine owns rendering does
        // the journal become the read source. (Battalion HIGH.)
        $engine = new SeoEngineProvider();
        if ($engine->rendersHead()) {
            // Legacy-deprecation D-B1: the SIDE_FIELDS (schema_graph/schema_type/scores)
            // are journaled into SeoSideStore on every write, so read them from the
            // ENGINE SIDE (empty legacy fallback) — a canary-flipped site's side store
            // is proven complete. No legacy-table read here anymore; the legacy row is
            // only consulted in the shadow/legacy branch below (removed in C2.4).
            $shaped = $engine->readLegacyShape($postId, 'post', []);
            if (is_array($shaped)) {
                return $shaped;
            }
            if ($engine->isLegacyRetired()) {
                // D1: legacy metadata table retired/dropped — the engine is the sole
                // schema source, so "nothing journaled" is genuinely empty. Never fall
                // through to the legacy table (it would error every retired pageview).
                return [];
            }
        }
        return $this->repository->getMetadata($postId, 'post');
    }

    /**
     * Generate the complete schema graph for a post, rendering its content.
     *
     * HEAVY: renders the post's blocks (as an anonymous visitor) and refreshes the
     * stored facts. Admin / REST / cron paths only; the public front end uses
     * {@see self::generateFromStoredFacts()} and never renders.
     */
    public function generateForPost(\WP_Post $post): array
    {
        $analysis = RenderedContent::analyse($post);

        return $this->buildGraph($post, $analysis['facts']);
    }

    /**
     * The same graph from the compact facts stored in post meta (no render). Without
     * stored facts: word count from the raw post_content and Q&A only from explicit
     * signals in it; a background refresh is scheduled so the next view has facts.
     */
    public function generateFromStoredFacts(\WP_Post $post): array
    {
        return $this->buildGraph($post, $this->frontEndFacts($post));
    }

    /**
     * The compact facts for the front end (no render). Without stored facts: word
     * count from the raw post_content and Q&A only from explicit signals in it; a
     * background refresh is scheduled so the next view has facts.
     *
     * @return array<string,mixed>
     */
    private function frontEndFacts(\WP_Post $post): array
    {
        $facts = RenderedContent::storedFacts($post);
        if ($facts === null) {
            $raw = substr((string) $post->post_content, 0, RenderedContent::MAX_BYTES);
            $facts = [
                'words' => ContentFacts::wordCount(ContentFacts::text($raw)),
                'faq' => ContentFacts::faqItems($raw),
                'faq_gated' => ContentFacts::faqItems($raw, true),
            ];
            if ($post->post_status === 'publish') {
                RenderedContent::enqueue((int) $post->ID);
            }
        }

        return $facts;
    }

    /**
     * @param array<string,mixed> $facts words, faq, faq_gated (see RenderedContent)
     */
    private function buildGraph(\WP_Post $post, array $facts): array
    {
        $settings = $this->getSettings();
        $meta = $this->readMeta($post->ID);

        $graph = [];

        // WebSite piece (always present)
        $graph[] = $this->generateWebSite($settings);

        // Organization piece
        $graph[] = $this->generateOrganization($settings);

        // WebPage piece
        $graph[] = $this->generateWebPage($post, $meta, $settings);

        // Article/BlogPosting piece (for posts)
        if ($post->post_type === 'post') {
            $graph[] = $this->generateArticle($post, $meta, $settings, (int) ($facts['words'] ?? 0));
        }

        // Author/Person piece
        $author = get_userdata($post->post_author);
        if ($author) {
            $graph[] = $this->generatePerson($author);
        }

        // Breadcrumb piece
        $graph[] = $this->generateBreadcrumb($post);

        // FAQ piece
        $faq = $this->detectedFaq($post, $meta, $facts);
        if ($faq !== null) {
            $graph[] = $faq;
        }

        return $graph;
    }

    /**
     * The FAQPage node for the FAQ detected in the page, or null. OPT-IN: explicit
     * Q&A signals (WPOS FAQ widget, schema.org Question microdata) emit FAQPage on
     * their own; generic details/accordion/"question"-class markup and the heading
     * heuristic only when schema_type is explicitly 'FAQPage'. Never inferred from a
     * generic accordion.
     *
     * @param array<string,mixed>|null $meta
     * @param array<string,mixed> $facts
     * @return array<string,mixed>|null
     */
    private function detectedFaq(\WP_Post $post, ?array $meta, array $facts): ?array
    {
        $schemaType = $meta['schema_type'] ?? '';
        $faqItems = $facts['faq'] ?? [];
        if ($schemaType === 'FAQPage' && is_array($facts['faq_gated'] ?? null)) {
            $faqItems = $facts['faq_gated'];
        }

        return !empty($faqItems) && is_array($faqItems) ? $this->generateFaq($post, $faqItems) : null;
    }

    /**
     * PG-028: a stored graph is served as authored, so a page whose stored graph has
     * no FAQPage never got one, and later FAQ edits never reached it. When the stored
     * graph has no FAQPage node and the page has a detected FAQ, append the generated
     * FAQPage to the SERVED graph only (stored data is never rewritten). A stored
     * FAQPage of any provenance (hand-written or ours) is left exactly as it is, and
     * nothing is added when another node already uses the FAQ's @id.
     *
     * @param list<array<string,mixed>>|array<int|string,mixed> $stored
     * @param array<string,mixed>|null $detectedFaq
     * @return array<int|string,mixed>
     */
    public static function withDetectedFaq(array $stored, ?array $detectedFaq): array
    {
        if ($detectedFaq === null || $stored === [] || !array_is_list($stored) || self::faqNodes($stored) !== []) {
            return $stored;
        }
        $id = $detectedFaq['@id'] ?? null;
        foreach ($stored as $node) {
            if (is_array($node) && $id !== null && ($node['@id'] ?? null) === $id) {
                return $stored;
            }
        }
        $stored[] = $detectedFaq;

        return $stored;
    }

    /**
     * Record that THIS generator produced $graph (post meta, so it survives legacy-table
     * retirement and never pollutes the JSON-LD). The stamp carries the generator
     * version and a hash of the graph as stored, so a later edit by any path, even
     * one that forgets to clear the stamp, makes the stamp stop matching.
     *
     * @param array<int|string,mixed> $graph
     */
    public static function stampGenerated(int $postId, array $graph): void
    {
        if (function_exists('update_post_meta')) {
            update_post_meta($postId, self::META_STAMP, wp_slash((string) wp_json_encode([
                'v' => self::SCHEMA_VERSION,
                'h' => self::graphHash($graph),
            ])));
        }
    }

    /**
     * Mark the stored graph as hand/agent-authored. The stamp is REPLACED by a
     * hand marker, never deleted: "no stamp at all" must only ever mean "saved
     * before provenance stamping existed" (see {@see self::isStoredGraphGenerated()}),
     * otherwise a hand-edited graph that happens to have the generator's shape would
     * later be taken for legacy generator output and regenerated. The marker has
     * version 0 and an empty hash, so it never matches a graph and is never stale.
     *
     * @param list<array<string,mixed>> $generatedFaq the graph's FAQPage node(s) when
     *        they are byte-identical to our generated FAQ (see {@see self::isStoredFaqGenerated()})
     */
    public static function markHandAuthored(int $postId, array $generatedFaq = []): void
    {
        $marker = self::HAND_MARKER;
        if ($generatedFaq !== []) {
            // The graph was edited, but its FAQPage node(s) are still exactly ours
            // (an agent round-tripped the graph to change another field): remember
            // their hash so a regenerate refreshes that FAQ instead of keeping it as
            // hand-written. Any later change to the FAQ stops the hash matching.
            $marker['faq'] = self::graphHash(array_values($generatedFaq));
        }
        if (function_exists('update_post_meta')) {
            update_post_meta($postId, self::META_STAMP, wp_slash((string) wp_json_encode($marker)));
        }
    }

    /**
     * The FAQPage node(s) of a graph, in order.
     *
     * @param mixed $graph
     * @return list<array<string,mixed>>
     */
    public static function faqNodes($graph): array
    {
        $out = [];
        foreach (is_array($graph) ? $graph : [] as $node) {
            if (!is_array($node)) {
                continue;
            }
            $type = $node['@type'] ?? null;
            if ($type === 'FAQPage' || (is_array($type) && in_array('FAQPage', $type, true))) {
                $out[] = $node;
            }
        }

        return $out;
    }

    /**
     * Do two lists of FAQPage nodes serialise identically (same JSON after the
     * storage round trip)?
     *
     * @param list<array<string,mixed>> $a
     * @param list<array<string,mixed>> $b
     */
    public static function sameFaqNodes(array $a, array $b): bool
    {
        return hash_equals(self::graphHash($a), self::graphHash($b));
    }

    /**
     * Is the stored graph's FAQPage this generator's output? True when the whole
     * graph is ({@see self::isStoredGraphGenerated()}), or when the graph is
     * hand-marked but its FAQ node(s) still hash to the generated FAQ recorded by
     * {@see self::markHandAuthored()} (only another field was edited). Used to decide
     * whether a regenerate may refresh the FAQ or must keep it as hand-written.
     *
     * @param mixed $graph
     */
    public function isStoredFaqGenerated(\WP_Post $post, $graph, bool $knownGenerated = false): bool
    {
        if ($this->isStoredGraphGenerated($post, $graph, $knownGenerated)) {
            return true;
        }
        $faq = self::faqNodes($graph);
        if ($faq === [] || !function_exists('get_post_meta')) {
            return false;
        }
        $raw = get_post_meta((int) $post->ID, self::META_STAMP, true);
        $stamp = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($stamp) || empty($stamp['hand']) || !is_string($stamp['faq'] ?? null) || $stamp['faq'] === '') {
            return false;
        }

        return hash_equals($stamp['faq'], self::graphHash($faq));
    }

    /** Does the post carry the hand-authored marker ({@see self::markHandAuthored()})? */
    public static function isHandAuthored(int $postId): bool
    {
        if (!function_exists('get_post_meta')) {
            return false;
        }
        $raw = get_post_meta($postId, self::META_STAMP, true);
        $stamp = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

        return is_array($stamp) && !empty($stamp['hand']);
    }

    /**
     * @param array<int|string,mixed> $graph
     */
    private static function graphHash(array $graph): string
    {
        // Round-trip so the hash is the same for the array we just built and the one
        // read back from storage.
        $norm = json_decode((string) wp_json_encode($graph), true);

        return sha1((string) wp_json_encode($norm));
    }

    /**
     * @return array{v:int,h:string}|null
     */
    private static function readStamp(int $postId): ?array
    {
        if (!function_exists('get_post_meta')) {
            return null;
        }
        $raw = get_post_meta($postId, self::META_STAMP, true);
        $stamp = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

        if (!is_array($stamp) || !isset($stamp['v'], $stamp['h']) || !empty($stamp['hand']) || $stamp['h'] === '') {
            return null; // missing, malformed, or the hand-authored marker: never "ours"
        }

        return ['v' => (int) $stamp['v'], 'h' => (string) $stamp['h']];
    }

    /**
     * A stored graph is stale only when it carries OUR provenance stamp from an older
     * generator version AND still hashes to what we stamped (nobody edited it since).
     * An unstamped graph is hand/agent-authored (or predates stamping): never stale,
     * never touched by a read. Pre-stamp generated graphs are migrated only by the
     * explicit opt-in action ({@see self::looksLikeGeneratorOutput()}).
     *
     * @param mixed $graph
     */
    public function isStaleGeneratedGraph(int $postId, $graph): bool
    {
        if (empty($graph) || !is_array($graph)) {
            return false;
        }
        $stamp = self::readStamp($postId);
        if ($stamp === null || $stamp['v'] >= self::SCHEMA_VERSION) {
            return false;
        }

        return hash_equals($stamp['h'], self::graphHash($graph));
    }

    /**
     * Is $graph exactly what THIS generator stamped for the post (any version, never
     * edited since)? False for unstamped or hand/agent-edited graphs.
     *
     * @param mixed $graph
     */
    public function isUneditedGeneratedGraph(int $postId, $graph): bool
    {
        if (empty($graph) || !is_array($graph)) {
            return false;
        }
        $stamp = self::readStamp($postId);

        return $stamp !== null && hash_equals($stamp['h'], self::graphHash($graph));
    }

    /**
     * PG-028: a regenerate must not silently drop or overwrite a hand-written FAQPage.
     * Given the stored graph and a freshly generated one, keep the stored FAQPage
     * node(s) when the stored graph is hand/agent-authored ($storedIsGenerated false):
     *  - generated graph has no FAQPage: the stored node is carried over, with a
     *    warning that FAQ markup must match visible content and should be removed;
     *    $replaceFaq drops it (it stays in the backup slot);
     *  - generated graph has one too: the stored node wins unless $replaceFaq.
     * A graph this generator produced and nobody edited (stamped, or unstamped legacy
     * output, see {@see self::isStoredGraphGenerated()}) is simply replaced.
     *
     * @param mixed $stored
     * @param array<int,array<string,mixed>> $generated
     * @return array{graph: array<int,array<string,mixed>>, faq: string, preserved_hand_written: bool, warnings: list<string>}
     *         faq: none | generated | kept_stored | replaced_stored | removed_stored
     */
    public static function mergeStoredFaq($stored, array $generated, bool $storedIsGenerated, bool $replaceFaq = false): array
    {
        $isFaq = static function ($node): bool {
            if (!is_array($node)) {
                return false;
            }
            $type = $node['@type'] ?? null;

            return $type === 'FAQPage' || (is_array($type) && in_array('FAQPage', $type, true));
        };
        $storedFaq = is_array($stored) ? array_values(array_filter($stored, $isFaq)) : [];
        $generatedHasFaq = (bool) array_filter($generated, $isFaq);
        $out = ['graph' => $generated, 'faq' => $generatedHasFaq ? 'generated' : 'none', 'preserved_hand_written' => false, 'warnings' => []];
        if ($storedFaq === [] || $storedIsGenerated) {
            return $out;
        }
        if (!$generatedHasFaq) {
            if ($replaceFaq) {
                $out['faq'] = 'removed_stored';
                $out['warnings'][] = 'A hand-written FAQPage was removed because no FAQ was detected in the rendered page (previous graph kept in the backup slot).';

                return $out;
            }
            $out['graph'] = array_merge($generated, $storedFaq);
            $out['faq'] = 'kept_stored';
            $out['preserved_hand_written'] = true;
            $out['warnings'][] = 'The stored schema has a hand-written FAQPage but no FAQ was detected in the rendered page. It was kept, but FAQ markup must match visible content (Google), so it should be removed: pass replace_faq=true to drop it, or add the FAQ back to the page.';

            return $out;
        }
        if (!$replaceFaq) {
            $out['graph'] = array_merge(array_values(array_filter($generated, static fn ($n) => !$isFaq($n))), $storedFaq);
            $out['faq'] = 'kept_stored';
            $out['preserved_hand_written'] = true;
            $out['warnings'][] = 'The stored schema had a hand-written FAQPage; it was kept instead of the FAQ detected in the page. Pass replace_faq=true to use the detected FAQ.';

            return $out;
        }
        $out['faq'] = 'replaced_stored';
        $out['warnings'][] = 'A hand-written FAQPage was replaced by the FAQ detected in the page (previous graph kept in the backup slot).';

        return $out;
    }

    /**
     * Was the stored graph produced by this generator and never edited since? True
     * when it carries our stamp and still hashes to it, or when it is UNSTAMPED and
     * has the generator's exact shape (legacy output saved before stamping existed,
     * including the old heuristic trailing #faq FAQPage; hand edits since then carry
     * the hand marker, so "unstamped" means pre-stamping only). $knownGenerated lets a
     * caller that already established this (the regenerate-generated migration) say
     * so. A stamped graph whose hash no longer matches was edited: not generated.
     *
     * @param mixed $graph
     */
    public function isStoredGraphGenerated(\WP_Post $post, $graph, bool $knownGenerated = false): bool
    {
        if (empty($graph) || !is_array($graph)) {
            return false;
        }
        if ($knownGenerated || $this->isUneditedGeneratedGraph((int) $post->ID, $graph)) {
            return true;
        }

        return !self::hasStamp((int) $post->ID) && $this->looksLikeGeneratorOutput($post, $graph);
    }

    private static function hasStamp(int $postId): bool
    {
        return function_exists('metadata_exists') ? metadata_exists('post', $postId, self::META_STAMP) : self::readStamp($postId) !== null;
    }

    /**
     * Does an UNSTAMPED stored graph have the exact shape this generator emits: the
     * generated @id sequence for this post and, per node, only keys the generator
     * knows? Anything extra (a hand-added property or node), reordered, or missing
     * means it was authored by hand and must not be migrated. Values are not
     * compared: this is a signature, not proof, so the migration action defaults to
     * a dry run and keeps the replaced graph in {@see self::META_PREVIOUS}.
     *
     * @param mixed $graph
     */
    public function looksLikeGeneratorOutput(\WP_Post $post, $graph): bool
    {
        if (empty($graph) || !is_array($graph) || !array_is_list($graph)) {
            return false;
        }
        $home = home_url('/');
        $link = (string) get_permalink($post);
        $expected = [$home . '#website', $home . '#organization', $link . '#webpage'];
        if ($post->post_type === 'post') {
            $expected[] = $link . '#article';
        }
        $hasAuthor = function_exists('get_userdata') && get_userdata($post->post_author);
        if ($hasAuthor) {
            $expected[] = $home . '#/schema/person/' . $post->post_author;
        }
        $expected[] = $link . '#breadcrumb';

        return self::matchesGeneratorShape($graph, $expected, $link . '#faq');
    }

    /**
     * Pure part of {@see self::looksLikeGeneratorOutput()}: $graph has exactly the
     * $expectedIds @id sequence (plus an optional trailing $faqId FAQPage node, the
     * pre-stamp heuristic auto-FAQ) and only keys the generator writes.
     *
     * @param mixed $graph
     * @param list<string> $expectedIds
     */
    public static function matchesGeneratorShape($graph, array $expectedIds, string $faqId): bool
    {
        if (empty($graph) || !is_array($graph) || !array_is_list($graph)) {
            return false;
        }
        $expected = $expectedIds;
        $ids = [];
        foreach ($graph as $node) {
            if (!is_array($node) || !is_string($node['@id'] ?? null) || !is_string($node['@type'] ?? null)) {
                return false;
            }
            $ids[] = $node['@id'];
        }
        // Optional trailing FAQPage node.
        if (count($ids) === count($expected) + 1 && end($ids) === $faqId) {
            array_pop($ids);
        }
        if ($ids !== $expected) {
            return false;
        }

        $known = [
            '@type', '@id', 'url', 'name', 'description', 'publisher', 'potentialAction', 'isPartOf', 'datePublished',
            'dateModified', 'primaryImageOfPage', 'image', 'thumbnailUrl', 'breadcrumb', 'inLanguage', 'author', 'headline',
            'mainEntityOfPage', 'wordCount', 'articleSection', 'keywords', 'logo', 'sameAs', 'itemListElement', 'mainEntity',
            'contactPoint', 'telephone', 'email', 'address',
        ];
        foreach ($graph as $node) {
            foreach (array_keys($node) as $key) {
                if (!in_array($key, $known, true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Generate the full JSON-LD output string. Front-end safe: never renders.
     */
    public function getJsonLd(\WP_Post $post): string
    {
        $meta = $this->readMeta($post->ID);

        // Use the stored schema graph. Only a graph carrying OUR stamp from an older
        // generator is rebuilt (in memory, from the stored facts; never persisted
        // here). Unstamped graphs are hand-authored and served exactly as stored.
        $graph = $meta['schema_graph'] ?? null;

        if (empty($graph) || $this->isStaleGeneratedGraph((int) $post->ID, $graph)) {
            $graph = $this->generateFromStoredFacts($post);
        } elseif (is_array($graph) && self::faqNodes($graph) === []) {
            // PG-028: the stored graph has no FAQPage; serve the page's detected FAQ
            // with it so FAQ edits show up without touching the stored graph.
            $graph = self::withDetectedFaq($graph, $this->detectedFaq($post, $meta, $this->frontEndFacts($post)));
        }

        $schema = [
            '@context' => 'https://schema.org',
            '@graph' => $graph,
        ];

        return wp_json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_PRETTY_PRINT);
    }

    /**
     * Generate the full JSON-LD for archives, home, etc.
     *
     * @param array{url?: string, name?: string, description?: string} $page
     *        CollectionPage values for an archive with its own SEO (PG-030);
     *        missing ones fall back to the paged archive link and document title.
     */
    public function getJsonLdForContext(string $type = 'WebPage', array $page = []): string
    {
        $settings = $this->getSettings();
        $graph = [];

        $graph[] = $this->generateWebSite($settings);
        $graph[] = $this->generateOrganization($settings);

        if ($type === 'CollectionPage' && is_archive()) {
            $url = (string) ($page['url'] ?? '') !== '' ? (string) $page['url'] : get_pagenum_link();
            $node = [
                '@type' => 'CollectionPage',
                '@id' => $url . '#webpage',
                'url' => $url,
                'name' => (string) ($page['name'] ?? '') !== '' ? (string) $page['name'] : wp_get_document_title(),
                'isPartOf' => ['@id' => home_url('/') . '#website'],
            ];
            if ((string) ($page['description'] ?? '') !== '') {
                $node['description'] = (string) $page['description'];
            }
            $graph[] = $node;
        }

        $schema = [
            '@context' => 'https://schema.org',
            '@graph' => $graph,
        ];

        return wp_json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
    }

    // ========================================================================
    // Schema Pieces
    // ========================================================================

    private function generateWebSite(array $settings): array
    {
        return [
            '@type' => 'WebSite',
            '@id' => home_url('/') . '#website',
            'url' => home_url('/'),
            'name' => ContentFacts::decode((string) get_bloginfo('name')),
            'description' => ContentFacts::decode((string) get_bloginfo('description')),
            'publisher' => ['@id' => home_url('/') . '#organization'],
            'potentialAction' => [
                [
                    '@type' => 'SearchAction',
                    'target' => [
                        '@type' => 'EntryPoint',
                        'urlTemplate' => home_url('/?s={search_term_string}'),
                    ],
                    'query-input' => 'required name=search_term_string',
                ],
            ],
        ];
    }

    private function generateOrganization(array $settings): array
    {
        $org = [
            '@type' => $settings['organization_type'] ?: 'Organization',
            '@id' => home_url('/') . '#organization',
            'name' => ContentFacts::decode((string) ($settings['organization_name'] ?: get_bloginfo('name'))),
            'url' => home_url('/'),
        ];

        if (!empty($settings['organization_logo'])) {
            $org['logo'] = [
                '@type' => 'ImageObject',
                '@id' => home_url('/') . '#logo',
                'url' => $settings['organization_logo'],
                'contentUrl' => $settings['organization_logo'],
            ];
            $org['image'] = ['@id' => home_url('/') . '#logo'];
        }

        return $org;
    }

    private function generateWebPage(\WP_Post $post, ?array $meta, array $settings): array
    {
        $page = [
            '@type' => 'WebPage',
            '@id' => get_permalink($post) . '#webpage',
            'url' => get_permalink($post),
            'name' => ContentFacts::decode((string) (($meta['meta_title'] ?? '') !== '' ? $meta['meta_title'] : $post->post_title)),
            'isPartOf' => ['@id' => home_url('/') . '#website'],
            'datePublished' => get_the_date('c', $post),
            'dateModified' => get_the_modified_date('c', $post),
        ];

        if (!empty($meta['meta_description'])) {
            $page['description'] = ContentFacts::decode((string) $meta['meta_description']);
        }

        if (has_post_thumbnail($post)) {
            $page['primaryImageOfPage'] = [
                '@type' => 'ImageObject',
                'url' => get_the_post_thumbnail_url($post, 'full'),
            ];
        }

        $page['breadcrumb'] = ['@id' => get_permalink($post) . '#breadcrumb'];

        return $page;
    }

    private function generateArticle(\WP_Post $post, ?array $meta, array $settings, int $words): array
    {
        $article = [
            '@type' => 'Article',
            '@id' => get_permalink($post) . '#article',
            'isPartOf' => ['@id' => get_permalink($post) . '#webpage'],
            'author' => ['@id' => home_url('/') . '#/schema/person/' . $post->post_author],
            // The post's own title: meta_title is the <title> tag text and carries the
            // site suffix ("... | WPOS"). schema.org caps headline at 110 characters.
            'headline' => mb_substr(ContentFacts::decode((string) $post->post_title), 0, 110),
            'datePublished' => get_the_date('c', $post),
            'dateModified' => get_the_modified_date('c', $post),
            'mainEntityOfPage' => ['@id' => get_permalink($post) . '#webpage'],
            'wordCount' => $words,
            'publisher' => ['@id' => home_url('/') . '#organization'],
        ];

        if (has_post_thumbnail($post)) {
            $thumbnailId = get_post_thumbnail_id($post);
            $imageData = wp_get_attachment_image_src($thumbnailId, 'full');
            if ($imageData) {
                $article['image'] = [
                    '@type' => 'ImageObject',
                    'url' => $imageData[0],
                    'width' => $imageData[1],
                    'height' => $imageData[2],
                ];
            }
        }

        // Categories as articleSection
        $categories = get_the_category($post->ID);
        if (!empty($categories)) {
            $article['articleSection'] = array_map(fn($cat) => ContentFacts::decode((string) $cat->name), $categories);
        }

        // Tags as keywords
        $tags = get_the_tags($post->ID);
        if (!empty($tags)) {
            $article['keywords'] = array_map(fn($tag) => ContentFacts::decode((string) $tag->name), $tags);
        }

        return $article;
    }

    private function generatePerson(\WP_User $author): array
    {
        $person = [
            '@type' => 'Person',
            '@id' => home_url('/') . '#/schema/person/' . $author->ID,
            'name' => ContentFacts::decode((string) $author->display_name),
        ];

        $authorUrl = get_author_posts_url($author->ID);
        if ($authorUrl) {
            $person['url'] = $authorUrl;
        }

        $avatar = get_avatar_url($author->ID, ['size' => 96]);
        if ($avatar) {
            $person['image'] = [
                '@type' => 'ImageObject',
                'url' => $avatar,
            ];
        }

        // sameAs links from user meta
        $sameAs = [];
        $website = get_user_meta($author->ID, 'url', true);
        if ($website) {
            $sameAs[] = $website;
        }
        if (!empty($sameAs)) {
            $person['sameAs'] = $sameAs;
        }

        return $person;
    }

    private function generateBreadcrumb(\WP_Post $post): array
    {
        $items = [];
        $position = 1;

        // Home
        $items[] = [
            '@type' => 'ListItem',
            'position' => $position++,
            'name' => __('Home', 'ai-agent-for-wpos'),
            'item' => home_url('/'),
        ];

        // Category (for posts)
        if ($post->post_type === 'post') {
            $categories = get_the_category($post->ID);
            if (!empty($categories)) {
                $cat = $categories[0];
                $items[] = [
                    '@type' => 'ListItem',
                    'position' => $position++,
                    'name' => ContentFacts::decode((string) $cat->name),
                    'item' => get_category_link($cat->term_id),
                ];
            }
        }

        // Parent pages (for pages)
        if ($post->post_type === 'page' && $post->post_parent) {
            $ancestors = get_post_ancestors($post);
            $ancestors = array_reverse($ancestors);
            foreach ($ancestors as $ancestorId) {
                $ancestor = get_post($ancestorId);
                if ($ancestor) {
                    $items[] = [
                        '@type' => 'ListItem',
                        'position' => $position++,
                        'name' => ContentFacts::decode((string) $ancestor->post_title),
                        'item' => get_permalink($ancestor),
                    ];
                }
            }
        }

        // Current page
        $items[] = [
            '@type' => 'ListItem',
            'position' => $position,
            'name' => ContentFacts::decode((string) $post->post_title),
        ];

        return [
            '@type' => 'BreadcrumbList',
            '@id' => get_permalink($post) . '#breadcrumb',
            'itemListElement' => $items,
        ];
    }

    private function generateFaq(\WP_Post $post, array $faqItems): array
    {
        $mainEntity = [];

        foreach ($faqItems as $item) {
            $mainEntity[] = [
                '@type' => 'Question',
                'name' => $item['question'],
                'acceptedAnswer' => [
                    '@type' => 'Answer',
                    'text' => $item['answer'],
                ],
            ];
        }

        return [
            '@type' => 'FAQPage',
            '@id' => get_permalink($post) . '#faq',
            'mainEntity' => $mainEntity,
        ];
    }

    private function getSettings(): array
    {
        $defaults = [
            'organization_name' => get_bloginfo('name'),
            'organization_logo' => '',
            'organization_type' => 'Organization',
        ];

        $stored = get_option('wpos_seo_settings', []);
        return wp_parse_args($stored, $defaults);
    }
}
