<?php

declare(strict_types=1);

namespace WposSeo\Adapter\RankMath;

defined('ABSPATH') || exit;

use WposSeo\Contracts\AdapterCaps;
use WposSeo\Contracts\CanonicalSeoState;
use WposSeo\Contracts\ChangeSet;
use WposSeo\Contracts\ChangeSetItem;
use WposSeo\Contracts\FieldId;
use WposSeo\Contracts\ProviderInfo;
use WposSeo\Contracts\RobotsDirective;
use WposSeo\Contracts\SeoProviderAdapter;
use WposSeo\Contracts\SubjectUrn;
use WposSeo\Contracts\WriteResult;

/**
 * Rank Math 1.0.272 adapter (CONTRACT §7).
 *
 * Verified incumbent facts implemented here (M5a acceptance criteria):
 *  - Truth is plain `rank_math_*` post meta — there is NO SEO cache table, so
 *    capabilities()->canInvalidate is FALSE at the persistence layer.
 *  - robots stored as a serialized PHP list under `rank_math_robots`
 *    (+ `rank_math_advanced_robots` for the max-* directives) — RankMathRobotsCodec.
 *  - focus_keyword is a CSV; the FIRST entry is the primary focus keyphrase and
 *    entries 2..n are additional keyphrases (both map to the one meta key).
 *  - schema lives in separate `rank_math_schema_*` meta rows persisted by
 *    meta_id via update_metadata_by_mid (MetaGateway::updateMetaByMid / addMeta).
 *  - invalidate() clears Rank Math's in-request statics (Post::$objects /
 *    Meta::$objects) via reflection (RankMathStaticEvictor); reads bypass
 *    Post::get() by going straight through get_post_meta (MetaGateway::getMeta)
 *    so a same-request verify after a write sees the new value.
 *  - encodeRobots() + takeoverRender() route through the `rank_math/frontend/*`
 *    filters (WpRankMathEnvironment::suppressHead()).
 *
 * Only the `post` subject kind is mirrorable to Rank Math (Rank Math stores its
 * SEO data in post meta); other subject kinds read as empty and write as a
 * no-op (nothing to mirror), leaving the journal as the source of truth.
 */
final class RankMathAdapter implements SeoProviderAdapter
{
    public const ID = 'rankmath';
    public const SUPPORTED_RANGE = '1.0.272';

    private readonly RankMathRobotsCodec $robotsCodec;

    public function __construct(
        private readonly MetaGateway $meta,
        private readonly RankMathEnvironment $environment,
        private readonly RankMathStaticEvictor $evictor = new RankMathStaticEvictor(),
        ?RankMathRobotsCodec $robotsCodec = null,
    ) {
        $this->robotsCodec = $robotsCodec ?? new RankMathRobotsCodec();
    }

    public function id(): string
    {
        return self::ID;
    }

    public function detect(): ?ProviderInfo
    {
        if (!$this->environment->isActive()) {
            return null;
        }

        return new ProviderInfo(
            id: self::ID,
            name: 'Rank Math SEO',
            version: $this->environment->version() ?? self::SUPPORTED_RANGE,
            supportedRange: self::SUPPORTED_RANGE,
            migrationMode: ProviderInfo::MIGRATION_SHADOW,
            isActive: true,
        );
    }

    public function read(SubjectUrn $subject): CanonicalSeoState
    {
        $postId = $this->postIdOrNull($subject);
        if ($postId === null) {
            return new CanonicalSeoState(subject: $subject);
        }

        $fields = [];

        // Simple 1:1 string fields.
        foreach (RankMathFieldMap::SIMPLE as $wire => $metaKey) {
            $value = $this->meta->getMeta($postId, $metaKey);
            if ($value !== null && $value !== '') {
                $fields[$wire] = is_string($value) ? $value : (string) $value;
            }
        }

        // focus_keyword CSV -> focus_keyphrase (1st) + additional_keyphrases (rest).
        $csv = $this->meta->getMeta($postId, RankMathFieldMap::META_FOCUS_KEYWORD);
        if (is_string($csv) && $csv !== '') {
            $keywords = array_values(array_filter(
                array_map('trim', explode(',', $csv)),
                static fn (string $k): bool => $k !== '',
            ));
            if ($keywords !== []) {
                $fields[FieldId::FocusKeyphrase->value] = $keywords[0];
                $additional = array_slice($keywords, 1);
                if ($additional !== []) {
                    $fields[FieldId::AdditionalKeyphrases->value] = $additional;
                }
            }
        }

        // robots (+ advanced robots).
        $robotsList = $this->meta->getMeta($postId, RankMathRobotsCodec::META_ROBOTS);
        $advancedRobots = $this->meta->getMeta($postId, RankMathRobotsCodec::META_ADVANCED_ROBOTS);
        if (is_array($robotsList) || is_array($advancedRobots)) {
            $fields[FieldId::Robots->value] = $this->robotsCodec->decode($robotsList, $advancedRobots);
        }

        // schema_type from rank_math_rich_snippet.
        $richSnippet = $this->meta->getMeta($postId, RankMathFieldMap::META_RICH_SNIPPET);
        if (is_string($richSnippet) && $richSnippet !== '' && $richSnippet !== 'off') {
            $fields[FieldId::SchemaType->value] = $richSnippet;
        }

        return new CanonicalSeoState(
            subject: $subject,
            fields: $fields,
            valueHashes: $this->hashFields($fields),
            streamVersion: 0,
        );
    }

    public function write(SubjectUrn $subject, ChangeSet $changeSet): WriteResult
    {
        $postId = $this->postIdOrNull($subject);
        if ($postId === null) {
            // Not a post subject: nothing to mirror to Rank Math. Report the
            // non-inherit items as "written" (the journal already holds truth).
            $written = [];
            foreach ($changeSet->items as $item) {
                if (!$item->intent->isInherit()) {
                    $written[] = $item->fieldId;
                }
            }

            return WriteResult::success($written);
        }

        $written = [];
        $lossy = [];

        // focus_keyword is split across two canonical fields; resolve the merged
        // CSV from the changeset (falling back to the current stored split).
        $focusItem = $this->findItem($changeSet, FieldId::FocusKeyphrase);
        $additionalItem = $this->findItem($changeSet, FieldId::AdditionalKeyphrases);
        if ($focusItem !== null || $additionalItem !== null) {
            $this->writeFocusKeywords($postId, $focusItem, $additionalItem, $written);
        }

        foreach ($changeSet->items as $item) {
            $field = $item->fieldId;

            // Already handled above.
            if ($field === FieldId::FocusKeyphrase || $field === FieldId::AdditionalKeyphrases) {
                continue;
            }

            if (RankMathFieldMap::isLossy($field)) {
                // No native per-post storage in Rank Math 1.0.272: surface as lossy.
                $lossy[] = $field;
                $written[] = $field;
                continue;
            }

            if ($field === FieldId::Robots) {
                $this->writeRobots($postId, $item);
                $written[] = $field;
                continue;
            }

            if ($field === FieldId::SchemaType) {
                $this->writeSimple($postId, RankMathFieldMap::META_RICH_SNIPPET, $item);
                $written[] = $field;
                continue;
            }

            if ($field === FieldId::SchemaTypeOptions) {
                $this->writeSchemaOptions($postId, $item);
                $written[] = $field;
                continue;
            }

            $metaKey = RankMathFieldMap::metaKeyFor($field);
            if ($metaKey === null) {
                // @codeCoverageIgnoreStart
                // Defensive: unreachable in practice — every meta FieldId is
                // special-cased above, in RankMathFieldMap::SIMPLE, or in LOSSY.
                $lossy[] = $field;
                $written[] = $field;
                continue;
                // @codeCoverageIgnoreEnd
            }

            $this->writeSimple($postId, $metaKey, $item);
            $written[] = $field;
        }

        // A write makes any in-request memoised Rank Math meta stale.
        $this->invalidate($subject);

        return WriteResult::success($written, $lossy);
    }

    public function invalidate(SubjectUrn $subject): void
    {
        // No SEO cache table exists; the only thing to evict is Rank Math's
        // in-request statics so a same-request read observes fresh meta.
        $this->evictor->evictAll();
    }

    /**
     * Down-encode robots to Rank Math's native split representation. The adapter
     * persists both halves; encodeRobots() exposes the same structure for
     * callers (e.g. render/parity) that need the native form.
     *
     * @return array{robots: list<string>, advanced_robots: array<string, int|string>, lossy: list<string>}
     */
    public function encodeRobots(RobotsDirective $robots): mixed
    {
        return $this->robotsCodec->encode($robots);
    }

    public function rendersHead(): bool
    {
        // Rank Math owns the head until we suppress it (Takeover).
        return !$this->environment->headSuppressed();
    }

    public function takeoverRender(): void
    {
        $this->environment->suppressHead();
    }

    public function capabilities(): AdapterCaps
    {
        return new AdapterCaps(
            canRead: true,
            canWrite: true,
            // Rank Math's free schema is limited; WPOS SEO writes schema via the
            // rank_math_schema_* meta rows, so we report schema-capable.
            canSchema: true,
            // No SEO cache table — nothing to invalidate at the persistence layer.
            canInvalidate: false,
            rendersHead: !$this->environment->headSuppressed(),
            // Fields Rank Math 1.0.272 cannot store losslessly per post
            // (noindex_rss, priority, change_freq, EEAT). The robots
            // nositelinkssearchbox token is also unrepresentable, surfaced as a
            // per-write WriteResult::lossy entry by RankMathRobotsCodec.
            lossyFields: RankMathFieldMap::lossyFields(),
        );
    }

    // ---- internals -------------------------------------------------------

    private function findItem(ChangeSet $changeSet, FieldId $field): ?ChangeSetItem
    {
        foreach ($changeSet->items as $item) {
            if ($item->fieldId === $field) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Persist the focus_keyword CSV from the (primary, additional) split.
     * The primary keyphrase is always the FIRST CSV entry.
     *
     * @param list<FieldId> $written
     */
    private function writeFocusKeywords(
        int $postId,
        ?ChangeSetItem $focus,
        ?ChangeSetItem $additional,
        array &$written,
    ): void {
        // Resolve effective primary + additional, honouring intent.
        $current = $this->currentFocusSplit($postId);

        $primary = $current['primary'];
        if ($focus !== null) {
            $primary = match (true) {
                $focus->intent->isSet() => (string) $focus->intent->value,
                default => '', // clear/inherit drop the primary
            };
            $written[] = FieldId::FocusKeyphrase;
        }

        $extra = $current['additional'];
        if ($additional !== null) {
            $extra = match (true) {
                $additional->intent->isSet() => $this->asStringList($additional->intent->value),
                default => [],
            };
            $written[] = FieldId::AdditionalKeyphrases;
        }

        $parts = [];
        if ($primary !== '') {
            $parts[] = $primary;
        }
        foreach ($extra as $kw) {
            if ($kw !== '') {
                $parts[] = $kw;
            }
        }

        if ($parts === []) {
            $this->meta->deleteMeta($postId, RankMathFieldMap::META_FOCUS_KEYWORD);

            return;
        }

        $this->meta->updateMeta($postId, RankMathFieldMap::META_FOCUS_KEYWORD, implode(', ', $parts));
    }

    /**
     * @return array{primary: string, additional: list<string>}
     */
    private function currentFocusSplit(int $postId): array
    {
        $csv = $this->meta->getMeta($postId, RankMathFieldMap::META_FOCUS_KEYWORD);
        if (!is_string($csv) || $csv === '') {
            return ['primary' => '', 'additional' => []];
        }
        $keywords = array_values(array_filter(
            array_map('trim', explode(',', $csv)),
            static fn (string $k): bool => $k !== '',
        ));

        return [
            'primary' => $keywords[0] ?? '',
            'additional' => array_slice($keywords, 1),
        ];
    }

    private function writeRobots(int $postId, ChangeSetItem $item): void
    {
        if (!$item->intent->isSet()) {
            // clear/inherit: drop both robots meta rows.
            $this->meta->deleteMeta($postId, RankMathRobotsCodec::META_ROBOTS);
            $this->meta->deleteMeta($postId, RankMathRobotsCodec::META_ADVANCED_ROBOTS);

            return;
        }

        $value = $item->intent->value;
        $directive = $value instanceof RobotsDirective
            ? $value
            : RobotsDirective::fromArray(is_array($value) ? $value : []);

        $encoded = $this->robotsCodec->encode($directive);

        if ($encoded['robots'] === []) {
            $this->meta->deleteMeta($postId, RankMathRobotsCodec::META_ROBOTS);
        } else {
            $this->meta->updateMeta($postId, RankMathRobotsCodec::META_ROBOTS, $encoded['robots']);
        }

        if ($encoded['advanced_robots'] === []) {
            $this->meta->deleteMeta($postId, RankMathRobotsCodec::META_ADVANCED_ROBOTS);
        } else {
            $this->meta->updateMeta($postId, RankMathRobotsCodec::META_ADVANCED_ROBOTS, $encoded['advanced_robots']);
        }
    }

    /**
     * Persist a schema-options payload into the `rank_math_schema_*` meta rows.
     *
     * Rank Math stores each schema entry as its own meta row keyed
     * `rank_math_schema_{Type}`. We address existing rows by meta_id via
     * update_metadata_by_mid and add new ones with addMeta — exactly the
     * persistence path Rank Math uses.
     */
    private function writeSchemaOptions(int $postId, ChangeSetItem $item): void
    {
        if (!$item->intent->isSet()) {
            // clear/inherit: nothing to write (the engine's journal still holds
            // the cleared intent; we leave existing rows for the caller's
            // explicit per-type removal flow).
            return;
        }

        $value = $item->intent->value;
        if (!is_array($value)) {
            return;
        }

        // Each entry: type => options-array. Rank Math stores one meta row per
        // schema type under `rank_math_schema_{Type}`, addressed by meta_id.
        // Update the first existing row in place via update_metadata_by_mid;
        // otherwise add a fresh row.
        foreach ($value as $type => $options) {
            $key = RankMathFieldMap::META_SCHEMA_PREFIX . (string) $type;
            $payload = is_array($options) ? $options : ['@type' => (string) $type];

            $rows = $this->meta->getMetaRows($postId, $key);
            if ($rows !== []) {
                $mid = array_key_first($rows);
                $this->meta->updateMetaByMid((int) $mid, $payload, $key);
            } else {
                $this->meta->addMeta($postId, $key, $payload);
            }
        }
    }

    private function writeSimple(int $postId, string $metaKey, ChangeSetItem $item): void
    {
        if ($item->intent->isSet()) {
            $this->meta->updateMeta($postId, $metaKey, $item->intent->value);

            return;
        }

        // clear/inherit: delete the meta row so Rank Math falls back to default.
        $this->meta->deleteMeta($postId, $metaKey);
    }

    /**
     * @return list<string>
     */
    private function asStringList(mixed $value): array
    {
        if (is_array($value)) {
            return array_values(array_map('strval', $value));
        }
        if (is_string($value) && $value !== '') {
            return [$value];
        }

        return [];
    }

    private function postIdOrNull(SubjectUrn $subject): ?int
    {
        if ($subject->kind !== SubjectUrn::KIND_POST) {
            return null;
        }
        $id = $subject->parts[0] ?? null;

        return is_string($id) && ctype_digit($id) ? (int) $id : null;
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, string>
     */
    private function hashFields(array $fields): array
    {
        $hashes = [];
        foreach ($fields as $key => $value) {
            $normalized = $value instanceof RobotsDirective ? $value->toArray() : $value;
            $hashes[$key] = hash('sha256', json_encode($normalized, JSON_UNESCAPED_SLASHES) ?: '');
        }

        return $hashes;
    }
}
