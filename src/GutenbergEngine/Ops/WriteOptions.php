<?php
/**
 * The write flags the document write tools share (03 §4.2; contracts
 * gb_apply, gb_build, gb_push, gb_convert, gb_settings, gb_create):
 * base_hash, target, draft, dry_run, verify, allow_html, drop_unknown, force.
 *
 * Built from an input OpParser already validated, so values are in range.
 *
 * @package WPOS\GutenbergEngine\Ops
 */

namespace WPOS\GutenbergEngine\Ops;

defined('ABSPATH') || exit;

final class WriteOptions
{
    public const TARGET_AUTO = 'auto';
    public const TARGET_LIVE = 'live';
    public const DRAFT_ADOPT = 'adopt';
    public const DRAFT_RESET = 'reset';

    public function __construct(
        public readonly ?string $baseHash = null,
        public readonly string $target = self::TARGET_AUTO,
        public readonly ?string $draft = null,
        public readonly bool $dryRun = false,
        public readonly bool $verify = false,
        public readonly bool $allowHtml = false,
        public readonly bool $dropUnknown = false,
        public readonly bool $force = false,
    ) {
    }

    /** @param array<string,mixed> $input a validated tool input */
    public static function fromInput(array $input): self
    {
        return new self(
            isset($input['base_hash']) ? (string) $input['base_hash'] : null,
            ($input['target'] ?? self::TARGET_AUTO) === self::TARGET_LIVE ? self::TARGET_LIVE : self::TARGET_AUTO,
            isset($input['draft']) ? (string) $input['draft'] : null,
            !empty($input['dry_run']),
            !empty($input['verify']),
            !empty($input['allow_html']),
            !empty($input['drop_unknown']),
            !empty($input['force']),
        );
    }

    public function live(): bool
    {
        return $this->target === self::TARGET_LIVE;
    }
}
