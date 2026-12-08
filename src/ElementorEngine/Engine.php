<?php
/**
 * The entry point of the WPOS Elementor Engine (00 §3): every door (REST
 * wpcursor-ewb/v2/el/*, site MCP el_*, and through the gateway `wpos el`)
 * calls run(); doors only translate transport.
 *
 * run( $tool, $input ):
 *  1. unknown tool → el_invalid_input
 *  2. request size (Limits, el_too_large)
 *  3. Elementor active, except for el_status (el_elementor_inactive)
 *  4. contract validation + cross-field rules (OpParser, el_invalid_input)
 *  5. batch size (Limits, el_too_large)
 *  6. resolve the document for post_id tools (DocumentResolver; 01 §1)
 *  7. dispatch to the operation's component
 * Anything that is not an EngineError becomes el_internal (nothing was
 * saved: components only save at their last step).
 *
 * @package WPOS\ElementorEngine
 */

namespace WPOS\ElementorEngine;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\Contract\ToolContracts;
use WPOS\ElementorEngine\Document\Diff;
use WPOS\ElementorEngine\Document\DocumentRef;
use WPOS\ElementorEngine\Document\DocumentResolver;
use WPOS\ElementorEngine\Document\Listing;
use WPOS\ElementorEngine\Document\ReadShapes;
use WPOS\ElementorEngine\Ops\ApplyExecutor;
use WPOS\ElementorEngine\Ops\Build;
use WPOS\ElementorEngine\Ops\Create;
use WPOS\ElementorEngine\Ops\OpParser;
use WPOS\ElementorEngine\Ops\Push;
use WPOS\ElementorEngine\Ops\Settings;
use WPOS\ElementorEngine\Ops\WriteOptions;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Engine
{
    /** The 18 operations in 03 §1 order. */
    public const TOOLS = [
        'el_status', 'el_documents', 'el_get', 'el_widgets', 'el_schema', 'el_diff', 'el_verify', 'el_kit_get',
        'el_create', 'el_apply', 'el_build', 'el_push', 'el_settings', 'el_publish', 'el_discard', 'el_preview',
        'el_kit', 'el_ability',
    ];

    /** Tools that act on one document: how it is resolved (01 §1, 03 §4.1). */
    private const DOCUMENT_TOOLS = [
        'el_get' => DocumentResolver::INTENT_READ,
        'el_diff' => DocumentResolver::INTENT_READ,
        'el_verify' => DocumentResolver::INTENT_READ,
        'el_apply' => DocumentResolver::INTENT_WRITE,
        'el_build' => DocumentResolver::INTENT_WRITE,
        'el_push' => DocumentResolver::INTENT_WRITE,
        'el_settings' => DocumentResolver::INTENT_WRITE,
        'el_publish' => DocumentResolver::INTENT_WRITE,
        'el_discard' => DocumentResolver::INTENT_WRITE,
        'el_preview' => DocumentResolver::INTENT_WRITE,
    ];

    /** Batch tools whose op count is a limit (06 §4). */
    private const BATCH_TOOLS = ['el_apply', 'el_kit'];

    private OpParser $parser;
    private Limits $limits;
    private Status $status;

    /** @var array<string,\Closure(array<string,mixed>, ?DocumentRef): array<string,mixed>> */
    private array $handlers;

    /** @var \Closure(int, string, string, bool): DocumentRef */
    private \Closure $resolve;

    /**
     * @param array<string,\Closure> $handlers overrides by tool name (tests); fn(array $input, ?DocumentRef $doc): array
     * @param \Closure|null $resolve override of document resolution (tests); fn(int $postId, string $intent, string $source, bool $allowNonElementor): DocumentRef
     * @param \Closure|null $elementorActive override of the Elementor gate (tests); fn(): bool
     */
    public function __construct(
        ?OpParser $parser = null,
        ?Limits $limits = null,
        ?Status $status = null,
        array $handlers = [],
        ?\Closure $resolve = null,
        private readonly ?\Closure $elementorActive = null,
    ) {
        $this->parser = $parser ?? new OpParser();
        $this->limits = $limits ?? new Limits();
        $this->status = $status ?? new Status(limits: $this->limits);
        $this->handlers = $handlers + $this->defaultHandlers();
        $resolver = null;
        $this->resolve = $resolve ?? function (int $postId, string $intent, string $source, bool $allowNonElementor) use (&$resolver): DocumentRef {
            $resolver ??= new DocumentResolver();
            return $resolver->resolve($postId, $intent, $source, $allowNonElementor);
        };
    }

    /**
     * Run one operation.
     *
     * @param array<string,mixed> $input the tool input as decoded JSON (objects as arrays)
     * @return array<string,mixed> the tool result (contracts/tools/<tool>.json output_schema)
     * @throws EngineError every refusal (07)
     *
     * @see spec/elementor-engine/00-overview.md §3
     */
    public function run(string $tool, array $input): array
    {
        try {
            if (!in_array($tool, self::TOOLS, true) || ToolContracts::tool($tool) === null) {
                throw EngineError::invalidInput("unknown operation \"{$tool}\"");
            }
            $this->limits->checkRequestBytes(Limits::jsonBytes($input));

            if ($tool !== 'el_status' && !$this->elementorActive()) {
                throw new EngineError(ErrorCodes::EL_ELEMENTOR_INACTIVE);
            }

            $parsed = $this->parser->parse($tool, $input);

            if (in_array($tool, self::BATCH_TOOLS, true)) {
                $this->limits->checkOps(count($parsed['ops']), $tool);
            }

            $doc = null;
            if (isset(self::DOCUMENT_TOOLS[$tool])) {
                $doc = ($this->resolve)(
                    (int) $parsed['post_id'],
                    self::DOCUMENT_TOOLS[$tool],
                    (string) ($parsed['source'] ?? 'auto'),
                    $tool === 'el_apply' && ($parsed['ops'][0]['op'] ?? null) === 'convert'
                );
            }

            return ($this->handlers[$tool])($parsed, $doc);
        } catch (EngineError $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new EngineError(ErrorCodes::EL_INTERNAL, ['exception' => get_class($e)], null, $e);
        }
    }

    /** Elementor gate (03 §4.1 el_elementor_inactive). */
    public function elementorActive(): bool
    {
        return $this->elementorActive !== null ? (bool) ($this->elementorActive)() : $this->status->elementorActive();
    }

    /**
     * The component call behind each tool. Components are built on first use,
     * so a request builds only what its operation needs.
     *
     * @return array<string,\Closure(array<string,mixed>, ?DocumentRef): array<string,mixed>>
     */
    private function defaultHandlers(): array
    {
        $once = static function (callable $make): \Closure {
            $instance = null;
            return static function () use (&$instance, $make) {
                return $instance ??= $make();
            };
        };
        $listing = $once(static fn () => new Listing());
        $reads = $once(static fn () => new ReadShapes());
        $catalog = $once(static fn () => new Catalog());
        $diff = $once(static fn () => new Diff());
        $verify = $once(static fn () => new Verify());
        $kit = $once(static fn () => new Kit());
        $create = $once(static fn () => new Create());
        $apply = $once(static fn () => new ApplyExecutor());
        $build = $once(static fn () => new Build());
        $push = $once(static fn () => new Push());
        $settings = $once(static fn () => new Settings());
        $publish = $once(static fn () => new Publish());
        $preview = $once(static fn () => new Preview());
        $ability = $once(static fn () => new Ability());
        $status = $this->status;

        return [
            'el_status' => static fn (array $in, ?DocumentRef $doc): array => $status->report(),
            'el_documents' => static fn (array $in, ?DocumentRef $doc): array => $listing()->list($in),
            'el_get' => static fn (array $in, ?DocumentRef $doc): array => $reads()->get($doc, $in),
            'el_widgets' => static fn (array $in, ?DocumentRef $doc): array => $catalog()->widgets(isset($in['version']) ? (int) $in['version'] : null, $in['search'] ?? null),
            'el_schema' => static fn (array $in, ?DocumentRef $doc): array => $catalog()->schema((string) $in['type']),
            'el_diff' => static fn (array $in, ?DocumentRef $doc): array => $diff()->diff($doc),
            'el_verify' => static fn (array $in, ?DocumentRef $doc): array => $verify()->verify($doc),
            'el_kit_get' => static fn (array $in, ?DocumentRef $doc): array => $kit()->get((string) ($in['part'] ?? 'all'), $in['tag'] ?? null),
            'el_create' => static fn (array $in, ?DocumentRef $doc): array => $create()->create($in, WriteOptions::fromInput($in)),
            'el_apply' => static fn (array $in, ?DocumentRef $doc): array => $apply()->apply($doc, $in['ops'], WriteOptions::fromInput($in)),
            'el_build' => static fn (array $in, ?DocumentRef $doc): array => $build()->build($doc, $in, WriteOptions::fromInput($in)),
            'el_push' => static fn (array $in, ?DocumentRef $doc): array => $push()->push($doc, $in['elements'], array_key_exists('settings', $in) ? (array) $in['settings'] : null, WriteOptions::fromInput($in)),
            'el_settings' => static fn (array $in, ?DocumentRef $doc): array => $settings()->patch(
                $doc,
                array_key_exists('settings', $in) ? (array) $in['settings'] : null,
                isset($in['title']) ? (string) $in['title'] : null,
                isset($in['template']) ? (string) $in['template'] : null,
                WriteOptions::fromInput($in),
                array_key_exists('popup', $in) ? (array) $in['popup'] : null
            ),
            'el_publish' => static fn (array $in, ?DocumentRef $doc): array => $publish()->publish($doc, (string) ($in['status'] ?? 'keep'), $in['base_hash'] ?? null, !empty($in['force'])),
            'el_discard' => static fn (array $in, ?DocumentRef $doc): array => $publish()->discard($doc, $in['base_hash'] ?? null, !empty($in['force'])),
            'el_preview' => static fn (array $in, ?DocumentRef $doc): array => $preview()->mint($doc, (int) ($in['ttl'] ?? 600), !empty($in['allow_private'])),
            'el_kit' => static fn (array $in, ?DocumentRef $doc): array => $kit()->apply($in['ops'], !empty($in['dry_run'])),
            'el_ability' => static fn (array $in, ?DocumentRef $doc): array => $ability()->run((string) $in['ability'], (array) $in['input']),
        ];
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
