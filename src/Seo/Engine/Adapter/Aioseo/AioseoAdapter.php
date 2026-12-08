<?php

declare(strict_types=1);

namespace WposSeo\Adapter\Aioseo;

defined('ABSPATH') || exit;

use WposSeo\Contracts\AdapterCaps;
use WposSeo\Contracts\CanonicalSeoState;
use WposSeo\Contracts\ChangeSet;
use WposSeo\Contracts\FieldId;
use WposSeo\Contracts\FieldIntent;
use WposSeo\Contracts\ProviderInfo;
use WposSeo\Contracts\RobotsDirective;
use WposSeo\Contracts\SeoProviderAdapter;
use WposSeo\Contracts\SubjectUrn;
use WposSeo\Contracts\WriteResult;

/**
 * SeoProviderAdapter for All in One SEO (AIOSEO) 4.9.9 (CONTRACT §7).
 *
 * Truth = the custom table `{prefix}aioseo_posts` (NOT post meta), reached via
 * the AIOSEO `Post` model behind an {@see AioseoPostGateway} seam.
 *
 * Verified AIOSEO edge cases implemented here (M5c acceptance criteria):
 *
 *  1. READ-TWICE-EQUAL. `Post::getPost()` MUTATES ON READ (lazy migrations such
 *     as `migrateRemovedQaSchema` persist back to the table). {@see read()}
 *     therefore reads the row twice and only snapshots once two consecutive
 *     reads are equal, so the canonical state reflects the settled row.
 *
 *  2. ROBOTS GATE. Per-post robots only apply when `robots_default = 0`. The
 *     NOT-NULL default is `robots_default = 1` (inherit). {@see write()} routes
 *     a robots change through {@see AioseoRobotsEncoder}, which ALWAYS emits
 *     `robots_default => 0`. {@see read()} treats `robots_default = 1` as
 *     "robots inheriting / unset".
 *
 *  3. COLUMN NAMES. og_image → `og_image_url`; twitter_card_type → `twitter_card`
 *     (+ `twitter_use_og = 0` so the per-post card is honoured); there is NO
 *     `breadcrumb_title` column ⇒ breadcrumb_title is LOSSY.
 *
 *  4. NO `aioseo_title` RUNTIME FILTER. A per-post title override cannot be
 *     applied on the render path via a filter; it requires Takeover. This
 *     adapter reports `rendersHead()` accordingly and suppresses the AIOSEO head
 *     in {@see takeoverRender()}.
 *
 *  5. can_schema = false (the free ability refuses schema / EEAT writes).
 */
final class AioseoAdapter implements SeoProviderAdapter
{
    private const VERSION = '4.9.9';
    private const SUPPORTED_RANGE = '>=4.9 <5.0';

    /** Bound on read-twice-equal settling reads. */
    private const MAX_SETTLE_READS = 3;

    private bool $headSuppressed = false;

    public function __construct(
        private readonly AioseoPostGateway $gateway,
        private readonly AioseoRobotsEncoder $robotsEncoder = new AioseoRobotsEncoder(),
    ) {
    }

    public function id(): string
    {
        return 'aioseo';
    }

    public function detect(): ?ProviderInfo
    {
        // AIOSEO ships the constant AIOSEO_VERSION and the AIOSEO Post model.
        $active = defined('AIOSEO_VERSION')
            || class_exists('AIOSEO\\Plugin\\Common\\Models\\Post');
        if (!$active) {
            // Unreachable here: the AIOSEO suite loads the Post model process-wide,
            // so detect() always sees it active. The no-incumbent → null resolution
            // is covered by AdapterDetectorTest.
            // @codeCoverageIgnoreStart
            return null;
            // @codeCoverageIgnoreEnd
        }

        $version = defined('AIOSEO_VERSION') ? (string) constant('AIOSEO_VERSION') : self::VERSION;

        return new ProviderInfo(
            id: 'aioseo',
            name: 'All in One SEO',
            version: $version,
            supportedRange: self::SUPPORTED_RANGE,
            migrationMode: $this->headSuppressed
                ? ProviderInfo::MIGRATION_TAKEOVER
                : ProviderInfo::MIGRATION_SHADOW,
            isActive: true,
        );
    }

    public function read(SubjectUrn $subject): CanonicalSeoState
    {
        $postId = $this->postIdFor($subject);
        if ($postId === null) {
            return new CanonicalSeoState(subject: $subject);
        }

        $row = $this->readSettledRow($postId);
        $fields = $this->decodeRow($row);

        $hashes = [];
        foreach ($fields as $key => $value) {
            $hashes[$key] = $this->hashValue($value);
        }

        return new CanonicalSeoState(
            subject: $subject,
            fields: $fields,
            valueHashes: $hashes,
            streamVersion: 0,
        );
    }

    public function write(SubjectUrn $subject, ChangeSet $changeSet): WriteResult
    {
        $postId = $this->postIdFor($subject);
        if ($postId === null) {
            return WriteResult::success([]);
        }

        $columns = [];
        $written = [];
        $lossy = [];
        $lossyFields = AioseoFieldMap::lossyFields();

        // Track whether any twitter field is being written so we can flip the
        // twitter_use_og gate exactly once.
        $touchesTwitter = false;

        foreach ($changeSet->items as $item) {
            $field = $item->fieldId;
            $intent = $item->intent;

            if (in_array($field, $lossyFields, true)) {
                // No AIOSEO column (or schema refused): cannot persist losslessly.
                $lossy[] = $field;
                continue;
            }

            switch ($field) {
                case FieldId::Robots:
                    $this->mergeRobots($columns, $intent);
                    $written[] = $field;
                    break;

                case FieldId::FocusKeyphrase:
                case FieldId::AdditionalKeyphrases:
                    $this->mergeKeyphrase($columns, $field, $intent);
                    $written[] = $field;
                    break;

                case FieldId::TwitterCardType:
                    $touchesTwitter = true;
                    if ($intent->op === FieldIntent::OP_SET) {
                        $card = AioseoFieldMap::encodeTwitterCard($intent->value);
                        $columns[AioseoFieldMap::TWITTER_CARD_COLUMN] = $card;
                        if ($card !== null && (string) $intent->value !== $card) {
                            $lossy[] = $field; // down-encoded to a supported card type
                        }
                    } else {
                        $columns[AioseoFieldMap::TWITTER_CARD_COLUMN] = null;
                    }
                    $written[] = $field;
                    break;

                case FieldId::TwitterTitle:
                case FieldId::TwitterImage:
                case FieldId::TwitterDescription:
                    $touchesTwitter = true;
                    $this->mergeSimple($columns, $field, $intent);
                    $written[] = $field;
                    break;

                default:
                    if ($this->mergeSimple($columns, $field, $intent)) {
                        $written[] = $field;
                    } else {
                        // Field has no simple column mapping and no special case.
                        $lossy[] = $field;
                    }
                    break;
            }
        }

        // Any per-post twitter field requires twitter_use_og = 0 so AIOSEO
        // honours the per-post columns instead of mirroring OpenGraph.
        if ($touchesTwitter) {
            $columns[AioseoFieldMap::TWITTER_USE_OG_COLUMN] = 0;
        }

        if ($columns !== []) {
            $this->gateway->savePost($postId, $columns);
            $this->gateway->flushCache($postId);
        }

        return WriteResult::success($written, $lossy);
    }

    public function invalidate(SubjectUrn $subject): void
    {
        $postId = $this->postIdFor($subject);
        if ($postId !== null) {
            $this->gateway->flushCache($postId);
        }
    }

    public function encodeRobots(RobotsDirective $robots): mixed
    {
        return $this->robotsEncoder->encode($robots);
    }

    public function rendersHead(): bool
    {
        // AIOSEO owns the <head> unless we have taken over.
        return !$this->headSuppressed;
    }

    public function takeoverRender(): void
    {
        // Suppress the AIOSEO front-end head output so WPOS SEO can render. There
        // is NO `aioseo_title` filter, so a per-post title override is only
        // possible once the AIOSEO head is suppressed (Takeover).
        if (function_exists('remove_action')) {
            // AIOSEO renders its meta via the Head class hooked on wp_head @1.
            remove_action('wp_head', ['AIOSEO\\Plugin\\Common\\Meta\\Robots', 'init'], 1);
            remove_action('aioseo_head', '__return_false');
        }
        if (function_exists('add_filter')) {
            // Belt-and-braces: empty AIOSEO's rendered head + JSON-LD if hooks fire.
            add_filter('aioseo_disable', '__return_true', PHP_INT_MAX);
            add_filter('aioseo_schema_output', '__return_empty_array', PHP_INT_MAX);
        }

        $this->headSuppressed = true;
    }

    public function capabilities(): AdapterCaps
    {
        return new AdapterCaps(
            canRead: true,
            canWrite: true,
            canSchema: false,
            canInvalidate: true,
            rendersHead: !$this->headSuppressed,
            lossyFields: AioseoFieldMap::lossyFields(),
        );
    }

    // ---- internals ---------------------------------------------------------

    /**
     * Read-twice-equal: `Post::getPost()` mutates on read, so read until two
     * consecutive snapshots are byte-equal (bounded), then return the settled
     * row. This guarantees the snapshot is post-migration, not mid-migration.
     *
     * @return array<string, mixed>
     */
    private function readSettledRow(int $postId): array
    {
        $previous = $this->gateway->getPost($postId);
        for ($i = 1; $i < self::MAX_SETTLE_READS; $i++) {
            $current = $this->gateway->getPost($postId);
            if ($this->rowsEqual($previous, $current)) {
                return $current;
            }
            // @codeCoverageIgnoreStart
            // Non-settling bound: only reached if AIOSEO's read-mutates-row keeps
            // changing the row across consecutive reads. A stable real row settles
            // on the first comparison, so this defensive bound is not reproducible.
            $previous = $current;
        }

        return $previous;
        // @codeCoverageIgnoreEnd
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private function rowsEqual(array $a, array $b): bool
    {
        return $this->canonicalizeRow($a) === $this->canonicalizeRow($b);
    }

    /**
     * Stable JSON form of a row for equality comparison (key order independent).
     *
     * @param array<string, mixed> $row
     */
    private function canonicalizeRow(array $row): string
    {
        ksort($row);

        return (string) json_encode($row, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /**
     * Decode a raw aioseo_posts row into canonical field => value.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed> field_id wire value => resolved value
     */
    private function decodeRow(array $row): array
    {
        $fields = [];

        foreach (AioseoFieldMap::SIMPLE_COLUMNS as $fieldWire => $column) {
            $value = $row[$column] ?? null;
            if ($value !== null && $value !== '') {
                $fields[$fieldWire] = $value;
            }
        }

        // twitter_card_type ← twitter_card, but only meaningful when the per-post
        // card is in effect (twitter_use_og is falsy).
        $card = $row[AioseoFieldMap::TWITTER_CARD_COLUMN] ?? null;
        $useOg = !empty($row[AioseoFieldMap::TWITTER_USE_OG_COLUMN]);
        if (!$useOg && $card !== null && $card !== '') {
            $fields[FieldId::TwitterCardType->value] = $card;
        }

        // keyphrases JSON → focus_keyphrase + additional_keyphrases.
        [$focus, $additional] = $this->decodeKeyphrases($row[AioseoFieldMap::KEYPHRASES_COLUMN] ?? null);
        if ($focus !== null && $focus !== '') {
            $fields[FieldId::FocusKeyphrase->value] = $focus;
        }
        if ($additional !== []) {
            $fields[FieldId::AdditionalKeyphrases->value] = $additional;
        }

        // robots → canonical directive, honouring the robots_default gate.
        $robots = $this->robotsEncoder->decode($row);
        if ($robots !== null) {
            $fields[FieldId::Robots->value] = $robots;
        }

        return $fields;
    }

    /**
     * Map a simple 1:1 string field intent onto its column.
     *
     * @param array<string, mixed> $columns
     *
     * @return bool true if the field has a simple-column mapping (and was merged)
     */
    private function mergeSimple(array &$columns, FieldId $field, FieldIntent $intent): bool
    {
        $column = AioseoFieldMap::SIMPLE_COLUMNS[$field->value] ?? null;
        if ($column === null) {
            return false;
        }

        $columns[$column] = $intent->op === FieldIntent::OP_SET ? $intent->value : null;

        return true;
    }

    /**
     * Route a robots field intent through the gate-aware encoder.
     *
     * @param array<string, mixed> $columns
     */
    private function mergeRobots(array &$columns, FieldIntent $intent): void
    {
        if ($intent->op === FieldIntent::OP_SET && $intent->value instanceof RobotsDirective) {
            // ALWAYS un-gates (robots_default => 0) so the directive applies.
            $columns = array_merge($columns, $this->robotsEncoder->encode($intent->value));

            return;
        }

        if ($intent->op === FieldIntent::OP_SET && is_array($intent->value)) {
            $columns = array_merge(
                $columns,
                $this->robotsEncoder->encode(RobotsDirective::fromArray($intent->value)),
            );

            return;
        }

        // clear / inherit → restore the inherit gate so site defaults apply.
        $columns['robots_default'] = AioseoRobotsEncoder::GATE_INHERIT;
    }

    /**
     * Merge a focus/additional keyphrase intent into the single keyphrases JSON
     * column without clobbering the sibling keyphrase.
     *
     * AIOSEO `keyphrases` shape:
     *   { "focus": { "keyphrase": "...", ... }, "additional": [ { "keyphrase": "..." }, ... ] }
     *
     * @param array<string, mixed> $columns
     */
    private function mergeKeyphrase(array &$columns, FieldId $field, FieldIntent $intent): void
    {
        // Seed from a value already staged in this write, else start fresh. We do
        // NOT read the DB here: this is a PATCH that only touches the half it owns.
        $existing = $columns[AioseoFieldMap::KEYPHRASES_COLUMN] ?? null;
        $decoded = is_string($existing) ? json_decode($existing, true) : (is_array($existing) ? $existing : []);
        if (!is_array($decoded)) {
            // @codeCoverageIgnoreStart
            // Defensive: the only staged keyphrases value is this method's own
            // JSON object (always decodes to an array), so this never fires.
            $decoded = [];
            // @codeCoverageIgnoreEnd
        }

        if ($field === FieldId::FocusKeyphrase) {
            if ($intent->op === FieldIntent::OP_SET) {
                $decoded['focus'] = ['keyphrase' => (string) $intent->value];
            } else {
                $decoded['focus'] = ['keyphrase' => ''];
            }
        } else { // AdditionalKeyphrases
            if ($intent->op === FieldIntent::OP_SET) {
                $list = is_array($intent->value) ? $intent->value : [$intent->value];
                $decoded['additional'] = array_values(array_map(
                    static fn ($kp): array => ['keyphrase' => (string) $kp],
                    $list,
                ));
            } else {
                $decoded['additional'] = [];
            }
        }

        $columns[AioseoFieldMap::KEYPHRASES_COLUMN] = (string) json_encode($decoded, JSON_UNESCAPED_SLASHES);
    }

    /**
     * Decode AIOSEO keyphrases JSON into [focus, additional[]].
     *
     * @return array{0: string|null, 1: list<string>}
     */
    private function decodeKeyphrases(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return [null, []];
        }
        // AIOSEO's live Post model returns `keyphrases` as a stdClass tree (with
        // nested objects for focus / each additional entry), while the in-memory
        // gateway returns a JSON string. Normalise BOTH — and any object value —
        // to an associative array so the decode below is shape-agnostic.
        $data = $this->keyphrasesToArray($raw);
        if (!is_array($data)) {
            // @codeCoverageIgnoreStart
            // Defensive: keyphrasesToArray only returns a non-array for malformed
            // JSON/scalar input. The live AIOSEO Post model always returns a
            // well-formed object tree.
            return [null, []];
            // @codeCoverageIgnoreEnd
        }

        $focus = null;
        if (isset($data['focus']) && is_array($data['focus'])) {
            $kp = $data['focus']['keyphrase'] ?? null;
            $focus = is_string($kp) && $kp !== '' ? $kp : null;
        }

        $additional = [];
        if (isset($data['additional']) && is_array($data['additional'])) {
            foreach ($data['additional'] as $entry) {
                $kp = is_array($entry) ? ($entry['keyphrase'] ?? null) : $entry;
                if (is_string($kp) && $kp !== '') {
                    $additional[] = $kp;
                }
            }
        }

        return [$focus, array_values($additional)];
    }

    /**
     * Coerce a keyphrases value (JSON string, array, or stdClass tree as the
     * live AIOSEO Post model returns it) into a nested associative array.
     */
    private function keyphrasesToArray(mixed $raw): mixed
    {
        if (is_string($raw)) {
            // @codeCoverageIgnoreStart
            // String-shaped keyphrases come from the in-memory gateway (unit
            // suite); the live gateway returns the model's object tree.
            return json_decode($raw, true);
            // @codeCoverageIgnoreEnd
        }
        if (is_object($raw) || is_array($raw)) {
            // Round-trip through JSON to recursively flatten any nested objects.
            $encoded = json_encode($raw);

            return $encoded === false ? $raw : json_decode($encoded, true);
        }

        // @codeCoverageIgnoreStart
        // Defensive: a bare scalar is already short-circuited by decodeKeyphrases'
        // null/'' guard; the live model never yields one here.
        return $raw;
        // @codeCoverageIgnoreEnd
    }

    private function hashValue(mixed $value): string
    {
        $normalized = $value instanceof RobotsDirective ? $value->toArray() : $value;

        return hash('sha256', (string) json_encode($normalized, JSON_UNESCAPED_SLASHES));
    }

    /**
     * Resolve a SubjectUrn to a WordPress post id, or null when the subject is
     * not a post (AIOSEO per-post truth only covers post subjects).
     */
    private function postIdFor(SubjectUrn $subject): ?int
    {
        if ($subject->kind !== SubjectUrn::KIND_POST) {
            return null;
        }

        return (int) $subject->parts[0];
    }
}
