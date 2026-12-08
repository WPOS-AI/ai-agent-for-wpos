<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * Who/why/how a fact came to be (CONTRACT §3). Stored as JSON on every
 * `wpos_seo_facts` row and on `wpos_seo_redirects`. L4 requires full provenance on
 * every fact.
 */
final class Provenance
{
    public const KIND_HUMAN = 'human';
    public const KIND_AGENT = 'agent';
    public const KIND_SYSTEM = 'system';
    public const KIND_IMPORT = 'import';

    /** @var list<string> */
    public const ACTOR_KINDS = [self::KIND_HUMAN, self::KIND_AGENT, self::KIND_SYSTEM, self::KIND_IMPORT];

    /**
     * @param string      $actorKind  one of ACTOR_KINDS
     * @param string      $actorId    stable actor identifier
     * @param string|null $tool       MCP tool / ability id that produced the fact
     * @param string|null $runId      ULID correlation id
     * @param string|null $planId     signed plan id, when applied via a plan
     * @param string|null $reason     agents SHOULD provide
     * @param int         $confidence 0–100 (human/system default 100)
     * @param string|null $source     e.g. 'gsc' | 'audit:low-ctr' | 'yoast'
     */
    public function __construct(
        public readonly string $actorKind,
        public readonly string $actorId,
        public readonly ?string $tool = null,
        public readonly ?string $runId = null,
        public readonly ?string $planId = null,
        public readonly ?string $reason = null,
        public readonly int $confidence = 100,
        public readonly ?string $source = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            actorKind: (string) ($data['actor_kind'] ?? self::KIND_SYSTEM),
            actorId: (string) ($data['actor_id'] ?? ''),
            tool: isset($data['tool']) ? (string) $data['tool'] : null,
            runId: isset($data['run_id']) ? (string) $data['run_id'] : null,
            planId: isset($data['plan_id']) ? (string) $data['plan_id'] : null,
            reason: isset($data['reason']) ? (string) $data['reason'] : null,
            confidence: isset($data['confidence']) ? (int) $data['confidence'] : 100,
            source: isset($data['source']) ? (string) $data['source'] : null,
        );
    }

    /**
     * @return array{
     *     actor_kind: string, actor_id: string, tool: string|null, run_id: string|null,
     *     plan_id: string|null, reason: string|null, confidence: int, source: string|null
     * }
     */
    public function toArray(): array
    {
        return [
            'actor_kind' => $this->actorKind,
            'actor_id' => $this->actorId,
            'tool' => $this->tool,
            'run_id' => $this->runId,
            'plan_id' => $this->planId,
            'reason' => $this->reason,
            'confidence' => $this->confidence,
            'source' => $this->source,
        ];
    }
}
