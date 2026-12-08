<?php

declare(strict_types=1);

namespace WposSeo\Adapter\Yoast;

defined('ABSPATH') || exit;

use WposSeo\Contracts\AdapterCaps;
use WposSeo\Contracts\CanonicalSeoState;
use WposSeo\Contracts\ChangeSet;
use WposSeo\Contracts\ChangeSetItem;
use WposSeo\Contracts\FieldId;
use WposSeo\Contracts\FieldIntent;
use WposSeo\Contracts\ProviderInfo;
use WposSeo\Contracts\RobotsDirective;
use WposSeo\Contracts\SeoProviderAdapter;
use WposSeo\Contracts\SubjectUrn;
use WposSeo\Contracts\WriteResult;

/**
 * Yoast SEO adapter (CONTRACT §7; verified against Yoast 27.9).
 *
 * Truth = `_yoast_wpseo_*` post meta. The `{prefix}yoast_indexable` table is a
 * render-cache rebuilt by Indexable_Post_Meta_Watcher at shutdown for meta
 * changes; this adapter writes ONLY the post meta and asks the gateway to
 * evict/rebuild the indexable on invalidate().
 *
 * Edge cases implemented verbatim:
 *  - robots is a tri-state int (0 inherit / 1 noindex / 2 index); a value equal
 *    to the Yoast default DELETES the meta row, so `op=inherit` (and the
 *    inherit branch of robots) deletes (see {@see YoastRobotsCodec}).
 *  - `op=clear` on a scalar field deletes its meta key (revert to default).
 *  - takeoverRender() removes the `call_wpseo_head` callback from `wp_head` at
 *    priority 1 — a bare remove_action on `wpseo_head` would be a NO-OP because
 *    `wpseo_head` is Yoast's OWN action fired inside `call_wpseo_head` — and
 *    filters `wpseo_json_ld_output` to an empty array.
 *  - twitter_card_type and noindex_rss are GLOBAL options with no per-post key;
 *    they are reported lossy and never written per-post.
 *  - can_schema = false.
 *
 * Only post subjects are backed by post meta. Term SEO lives in the serialized
 * `wpseo_taxonomy_meta` option and other subject kinds have no per-post store;
 * for those read() returns an empty state and write() reports them lossy.
 */
final class YoastAdapter implements SeoProviderAdapter
{
    public const ID = 'yoast';
    public const SUPPORTED_RANGE = '27.9';

    /** Yoast's wp_head callback, registered at priority 1 on the `wp_head` hook. */
    public const HEAD_HOOK = 'wp_head';
    public const HEAD_CALLBACK_METHOD = 'call_wpseo_head';
    public const HEAD_PRIORITY = 1;

    public const JSON_LD_FILTER = 'wpseo_json_ld_output';

    private bool $headTakenOver = false;

    public function __construct(
        private readonly WpMetaGateway $wp,
        private readonly ?ProviderInfo $providerInfo = null,
    ) {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function detect(): ?ProviderInfo
    {
        if ($this->providerInfo !== null) {
            return $this->providerInfo;
        }

        // No injected info and no booted Yoast surface ⇒ not active.
        if (!function_exists('YoastSEO') && !defined('WPSEO_VERSION')) {
            return null;
        }

        $version = defined('WPSEO_VERSION') ? (string) constant('WPSEO_VERSION') : self::SUPPORTED_RANGE;

        return new ProviderInfo(
            id: self::ID,
            name: 'Yoast SEO',
            version: $version,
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

        foreach (FieldId::cases() as $field) {
            if (!YoastFieldMap::isDirectScalar($field)) {
                continue;
            }
            $key = YoastFieldMap::metaKeyFor($field);
            if ($key === null || !$this->wp->postMetaExists($postId, $key)) {
                continue;
            }
            $raw = $this->wp->getPostMeta($postId, $key);
            if ($raw === '' || $raw === null) {
                continue;
            }
            $fields[$field->value] = $this->normalizeScalarRead($field, $raw);
        }

        $robots = $this->readRobots($postId);
        if ($robots !== null) {
            $fields[FieldId::Robots->value] = $robots;
        }

        $hashes = [];
        foreach ($fields as $wire => $value) {
            $hashes[$wire] = self::hashValue($value);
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
        $postId = $this->postIdOrNull($subject);
        if ($postId === null) {
            // No per-post store for this subject kind: every requested field is
            // lossy (nothing is persisted). Still report ok=true (no failure),
            // mirroring a write that touched zero rows.
            $lossy = array_map(static fn (ChangeSetItem $i): FieldId => $i->fieldId, $changeSet->items);

            return WriteResult::success([], $lossy);
        }

        $written = [];
        $lossy = [];

        foreach ($changeSet->items as $item) {
            $field = $item->fieldId;

            if (YoastFieldMap::isLossy($field)) {
                $lossy[] = $field;
                continue;
            }

            if ($field === FieldId::Robots) {
                $this->writeRobots($postId, $item->intent);
                $written[] = $field;
                continue;
            }

            if (!YoastFieldMap::isDirectScalar($field)) {
                // @codeCoverageIgnoreStart
                // Defensive: unreachable for SEO fields — every meta FieldId is
                // robots, in YoastFieldMap LOSSY, or a direct scalar.
                $lossy[] = $field;
                continue;
                // @codeCoverageIgnoreEnd
            }

            $this->writeScalar($postId, $field, $item->intent);
            $written[] = $field;
        }

        $this->invalidate($subject);

        return WriteResult::success($written, $lossy);
    }

    public function invalidate(SubjectUrn $subject): void
    {
        $postId = $this->postIdOrNull($subject);
        if ($postId === null) {
            return;
        }
        $this->wp->evictIndexable($postId);
    }

    public function encodeRobots(RobotsDirective $robots): mixed
    {
        // Native Yoast encoding: the per-key write plan (tri-state int +
        // nofollow int + adv CSV), each entry carrying a set/delete op so the
        // caller fans out update/delete-post-meta and preserves delete-on-default.
        return YoastRobotsCodec::encode($robots);
    }

    public function rendersHead(): bool
    {
        // Yoast owns the head until we take it over.
        return !$this->headTakenOver;
    }

    public function takeoverRender(): void
    {
        // CRITICAL: the head is emitted by Front_End_Integration::call_wpseo_head,
        // hooked on `wp_head` at priority 1. `wpseo_head` is Yoast's OWN action
        // fired from INSIDE call_wpseo_head, so remove_action('wpseo_head', …)
        // is a NO-OP. We must remove the call_wpseo_head callback from `wp_head`.
        $callback = $this->resolveHeadCallback();
        if ($callback !== null) {
            $this->wp->removeAction(self::HEAD_HOOK, $callback, self::HEAD_PRIORITY);
        }

        // Suppress Yoast's JSON-LD graph as well.
        $this->wp->addFilter(self::JSON_LD_FILTER, '__return_empty_array', PHP_INT_MAX);

        $this->headTakenOver = true;
    }

    public function capabilities(): AdapterCaps
    {
        return new AdapterCaps(
            canRead: true,
            canWrite: true,
            canSchema: false,
            canInvalidate: true,
            rendersHead: $this->rendersHead(),
            lossyFields: YoastFieldMap::lossyFields(),
        );
    }

    // ---------------------------------------------------------------------
    // Internals
    // ---------------------------------------------------------------------

    /**
     * Resolve the live `[Front_End_Integration, 'call_wpseo_head']` callable so
     * the exact registered callback can be removed. Falls back to a method-name
     * shape when the container is unavailable (still removable by WP when the
     * class+method match the registration).
     *
     * @return callable|array{0: object|string, 1: string}|null
     */
    private function resolveHeadCallback(): callable|array|null
    {
        $class = 'Yoast\\WP\\SEO\\Integrations\\Front_End_Integration';

        if (function_exists('YoastSEO')) {
            try {
                $integration = YoastSEO()->classes->get($class);
                if (is_object($integration)) {
                    return [$integration, self::HEAD_CALLBACK_METHOD];
                }
                // @codeCoverageIgnoreStart
            } catch (\Throwable) {
                // Defensive: Yoast's DI container throwing on a known class id is
                // not reproducible without corrupting the live container.
                // fall through
            }
                // @codeCoverageIgnoreEnd
        }

        // Fall back to the class-name+method shape. WordPress's remove_action
        // matches a registered callback by class+method identity, so this removes
        // call_wpseo_head from wp_head even when the live integration instance
        // cannot be fetched from the container. The FQN is a known constant, so
        // this never depends on the class being autoloadable in-process.
        return [$class, self::HEAD_CALLBACK_METHOD];
    }

    private function readRobots(int $postId): ?RobotsDirective
    {
        $hasNoindex = $this->wp->postMetaExists($postId, YoastFieldMap::KEY_ROBOTS_NOINDEX);
        $hasNofollow = $this->wp->postMetaExists($postId, YoastFieldMap::KEY_ROBOTS_NOFOLLOW);
        $hasAdv = $this->wp->postMetaExists($postId, YoastFieldMap::KEY_ROBOTS_ADV);

        if (!$hasNoindex && !$hasNofollow && !$hasAdv) {
            return null;
        }

        $noindexRaw = $hasNoindex ? $this->wp->getPostMeta($postId, YoastFieldMap::KEY_ROBOTS_NOINDEX) : null;
        $nofollowRaw = $hasNofollow ? $this->wp->getPostMeta($postId, YoastFieldMap::KEY_ROBOTS_NOFOLLOW) : null;
        $advRaw = $hasAdv ? $this->wp->getPostMeta($postId, YoastFieldMap::KEY_ROBOTS_ADV) : null;

        return YoastRobotsCodec::decode(
            self::asIntOrStringOrNull($noindexRaw),
            self::asIntOrStringOrNull($nofollowRaw),
            is_string($advRaw) ? $advRaw : null,
        );
    }

    private function writeRobots(int $postId, FieldIntent $intent): void
    {
        // clear and inherit both mean "revert to Yoast default" ⇒ delete all
        // three robots rows (the codec's delete-on-default for a fully-null
        // directive yields the same effect, but clear/inherit short-circuit).
        if ($intent->isClear() || $intent->isInherit()) {
            $this->wp->deletePostMeta($postId, YoastFieldMap::KEY_ROBOTS_NOINDEX);
            $this->wp->deletePostMeta($postId, YoastFieldMap::KEY_ROBOTS_NOFOLLOW);
            $this->wp->deletePostMeta($postId, YoastFieldMap::KEY_ROBOTS_ADV);

            return;
        }

        $directive = $intent->value;
        if (!$directive instanceof RobotsDirective) {
            $directive = RobotsDirective::fromArray(is_array($directive) ? $directive : []);
        }

        $plan = YoastRobotsCodec::encode($directive);
        $this->applyKeyPlan($postId, YoastFieldMap::KEY_ROBOTS_NOINDEX, $plan['noindex']);
        $this->applyKeyPlan($postId, YoastFieldMap::KEY_ROBOTS_NOFOLLOW, $plan['nofollow']);
        $this->applyKeyPlan($postId, YoastFieldMap::KEY_ROBOTS_ADV, $plan['adv']);
    }

    /**
     * @param array{op: 'set', value: mixed}|array{op: 'delete'} $entry
     */
    private function applyKeyPlan(int $postId, string $key, array $entry): void
    {
        if ($entry['op'] === 'set') {
            $this->wp->updatePostMeta($postId, $key, $entry['value']);

            return;
        }
        $this->wp->deletePostMeta($postId, $key);
    }

    private function writeScalar(int $postId, FieldId $field, FieldIntent $intent): void
    {
        $key = YoastFieldMap::metaKeyFor($field);
        if ($key === null) {
            // @codeCoverageIgnoreStart
            // Defensive: writeScalar is only invoked for direct-scalar fields,
            // which always have a meta key.
            return;
            // @codeCoverageIgnoreEnd
        }

        // clear / inherit ⇒ delete the meta row (revert to Yoast default).
        if ($intent->isClear() || $intent->isInherit()) {
            $this->wp->deletePostMeta($postId, $key);

            return;
        }

        $value = $this->normalizeScalarWrite($field, $intent->value);

        // An explicit set to an empty string still deletes — Yoast treats an
        // empty override as "no override" (delete-on-default semantics).
        if ($value === '') {
            $this->wp->deletePostMeta($postId, $key);

            return;
        }

        $this->wp->updatePostMeta($postId, $key, $value);
    }

    private function normalizeScalarWrite(FieldId $field, mixed $value): mixed
    {
        if ($field === FieldId::Priority) {
            // Yoast stores sitemap-prio as a numeric string.
            return is_numeric($value) ? (string) (float) $value : '';
        }

        return is_string($value) ? $value : (is_scalar($value) ? (string) $value : '');
    }

    private function normalizeScalarRead(FieldId $field, mixed $raw): mixed
    {
        if ($field === FieldId::Priority) {
            return is_numeric($raw) ? (float) $raw : $raw;
        }

        return $raw;
    }

    private function postIdOrNull(SubjectUrn $subject): ?int
    {
        if ($subject->kind !== SubjectUrn::KIND_POST) {
            return null;
        }
        $id = $subject->parts[0] ?? null;

        return ($id !== null && ctype_digit($id)) ? (int) $id : null;
    }

    private static function asIntOrStringOrNull(mixed $v): int|string|null
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_int($v)) {
            // @codeCoverageIgnoreStart
            // Defensive: WP post meta always reads back as a string, never an int.
            return $v;
            // @codeCoverageIgnoreEnd
        }

        return is_scalar($v) ? (string) $v : null;
    }

    private static function hashValue(mixed $value): string
    {
        $normalized = $value instanceof RobotsDirective ? $value->toArray() : $value;

        return hash('sha256', json_encode($normalized, JSON_UNESCAPED_SLASHES) ?: '');
    }
}
