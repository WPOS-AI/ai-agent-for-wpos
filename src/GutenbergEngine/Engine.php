<?php
/**
 * The entry point of the WPOS Gutenberg Engine (spec/gutenberg-engine/00 §3):
 * every door (REST wpcursor-ewb/v2/gb/*, site MCP gb_*, the Abilities API
 * wpos/gb-*, and through the gateway `wpos gb`) calls run(); doors only
 * translate transport.
 *
 * run( $tool, $input ):
 *  1. unknown tool → gb_invalid_input
 *  2. request size (Limits, gb_too_large)
 *  3. the engine flag wpos_gb_engine, except for gb_status (gb_disabled, 03 §1.1)
 *  4. contract validation + cross-field rules (OpParser, gb_invalid_input)
 *  5. batch size (Limits::BATCH_FIELDS, gb_too_large)
 *  6. resolve the document for single-document tools (DocumentResolver, 01 §1)
 *  7. dispatch to the operation's component
 * Anything that is not an EngineError becomes gb_internal (nothing was saved:
 * components only save at their last step).
 *
 * The flag is the option wpos_gb_engine, passed through the filter of the
 * same name; default off. While it is off only gb_status answers (and is
 * listed on MCP), reporting engine.enabled false.
 *
 * @package WPOS\GutenbergEngine
 */

namespace WPOS\GutenbergEngine;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Catalog\BlockRegistry;
use WPOS\GutenbergEngine\Catalog\Patterns;
use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Contract\ToolContracts;
use WPOS\GutenbergEngine\Document\BlockDiff;
use WPOS\GutenbergEngine\Document\DocumentRef;
use WPOS\GutenbergEngine\Document\DocumentResolver;
use WPOS\GutenbergEngine\Document\Listing;
use WPOS\GutenbergEngine\Document\ReadShapes;
use WPOS\GutenbergEngine\Kit\GlobalStyles;
use WPOS\GutenbergEngine\Kit\KitOps;
use WPOS\GutenbergEngine\Ops\ApplyExecutor;
use WPOS\GutenbergEngine\Ops\Build;
use WPOS\GutenbergEngine\Ops\Convert;
use WPOS\GutenbergEngine\Ops\Create;
use WPOS\GutenbergEngine\Ops\OpParser;
use WPOS\GutenbergEngine\Ops\Push;
use WPOS\GutenbergEngine\Ops\Settings;
use WPOS\GutenbergEngine\Ops\Validate;
use WPOS\GutenbergEngine\Ops\WriteOptions;
use WPOS\GutenbergEngine\Site\SitePlan;
use WPOS\GutenbergEngine\Theme\ChildTheme;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Engine
{
    /** The engine flag: option and filter (06 §3). */
    public const FLAG = 'wpos_gb_engine';

    /** Engine version reported by gb_status (engine.version). */
    public const VERSION = '0.1.0';

    /** The 24 operations in 03 §1 order. */
    public const TOOLS = [
        'gb_status', 'gb_documents', 'gb_get', 'gb_blocks', 'gb_schema', 'gb_patterns', 'gb_diff', 'gb_validate',
        'gb_verify', 'gb_kit_get', 'gb_create', 'gb_apply', 'gb_build', 'gb_push', 'gb_convert', 'gb_settings',
        'gb_kit', 'gb_media', 'gb_site', 'gb_publish', 'gb_discard', 'gb_preview', 'gb_theme', 'gb_ability',
    ];

    /** Answers while the flag is off (03 §1.1). */
    public const ALWAYS_ON = ['gb_status'];

    /**
     * Tools that act on one document given as `doc`: how it is resolved
     * (01 §1, §5). gb_validate, gb_convert and gb_preview resolve only when
     * `doc` is given; gb_diff not for "kit".
     */
    private const DOCUMENT_TOOLS = [
        'gb_get' => DocumentResolver::INTENT_READ,
        'gb_diff' => DocumentResolver::INTENT_READ,
        'gb_validate' => DocumentResolver::INTENT_READ,
        'gb_verify' => DocumentResolver::INTENT_READ,
        'gb_apply' => DocumentResolver::INTENT_WRITE,
        'gb_build' => DocumentResolver::INTENT_WRITE,
        'gb_push' => DocumentResolver::INTENT_WRITE,
        'gb_settings' => DocumentResolver::INTENT_WRITE,
        'gb_convert' => DocumentResolver::INTENT_READ,
        'gb_preview' => DocumentResolver::INTENT_READ,
    ];

    private OpParser $parser;
    private Limits $limits;
    private Status $status;

    /** @var array<string,\Closure(array<string,mixed>, ?DocumentRef): array<string,mixed>> */
    private array $handlers;

    /** @var \Closure(string, string, string, bool): DocumentRef */
    private \Closure $resolve;

    /** @var \Closure(): bool */
    private \Closure $enabled;

    /**
     * @param array<string,\Closure> $handlers overrides by tool name (tests); fn(array $input, ?DocumentRef $doc): array
     * @param \Closure|null $resolve override of document resolution (tests); fn(string $doc, string $intent, string $source, bool $allowElementor): DocumentRef
     * @param \Closure|null $enabled override of the engine flag (tests); fn(): bool
     */
    public function __construct(
        ?OpParser $parser = null,
        ?Limits $limits = null,
        ?Status $status = null,
        array $handlers = [],
        ?\Closure $resolve = null,
        ?\Closure $enabled = null,
    ) {
        $this->parser = $parser ?? new OpParser();
        $this->limits = $limits ?? new Limits();
        $this->enabled = $enabled ?? static fn (): bool => self::enabled();
        $this->status = $status ?? new Status($this->limits, $this->enabled);
        $this->handlers = $handlers + $this->defaultHandlers();
        $resolver = null;
        $this->resolve = $resolve ?? static function (string $doc, string $intent, string $source, bool $allowElementor) use (&$resolver): DocumentRef {
            $resolver ??= new DocumentResolver();
            return $resolver->resolve($doc, $intent, $source, $allowElementor);
        };
    }

    /**
     * The engine flag: option wpos_gb_engine through the filter of the same
     * name, default off. Without WordPress (unit tier) it is off.
     */
    public static function enabled(): bool
    {
        if (!function_exists('get_option')) {
            return false;
        }
        $on = (bool) get_option(self::FLAG, false);
        return function_exists('apply_filters') ? (bool) apply_filters(self::FLAG, $on) : $on;
    }

    /**
     * Run one operation.
     *
     * @param array<string,mixed> $input the tool input as decoded JSON (objects as arrays)
     * @return array<string,mixed> the tool result (contracts/tools/<tool>.json output_schema)
     * @throws EngineError every refusal (07)
     *
     * @see spec/gutenberg-engine/00-overview.md §3
     */
    public function run(string $tool, array $input): array
    {
        try {
            if (!in_array($tool, self::TOOLS, true) || ToolContracts::tool($tool) === null) {
                throw EngineError::invalidInput("unknown operation \"{$tool}\"");
            }
            $this->limits->checkRequestBytes(Limits::jsonBytes($input));

            if (!in_array($tool, self::ALWAYS_ON, true) && !($this->enabled)()) {
                throw new EngineError(ErrorCodes::GB_DISABLED);
            }

            $parsed = $this->parser->parse($tool, $input);

            if (isset(Limits::BATCH_FIELDS[$tool])) {
                $batch = $parsed[Limits::BATCH_FIELDS[$tool]] ?? null;
                if (is_array($batch) && array_is_list($batch)) {
                    $this->limits->checkOps(count($batch), $tool);
                }
            }

            $doc = null;
            $ref = $parsed['doc'] ?? null;
            if (isset(self::DOCUMENT_TOOLS[$tool]) && is_string($ref) && $ref !== 'kit') {
                $intent = self::DOCUMENT_TOOLS[$tool];
                if ($tool === 'gb_convert' && ($parsed['into'] ?? 'new') === 'same') {
                    $intent = DocumentResolver::INTENT_WRITE;
                }
                $doc = ($this->resolve)(
                    $ref,
                    $intent,
                    (string) ($parsed['source'] ?? 'auto'),
                    // Elementor documents are readable; only gb_convert from=elementor writes them (01 §1.1, 04 §11.4).
                    $tool === 'gb_convert' && ($parsed['from'] ?? null) === 'elementor'
                );
            }

            return ($this->handlers[$tool])($parsed, $doc);
        } catch (EngineError $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new EngineError(ErrorCodes::GB_INTERNAL, ['exception' => get_class($e)], null, $e);
        }
    }

    /**
     * The component call behind each tool (WORKPLAN.md § GB-FOUND, fixed
     * interfaces). Components are built on first use, so a request builds
     * only what its operation needs.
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
        $blocks = $once(static fn () => new BlockRegistry());
        $patterns = $once(static fn () => new Patterns());
        $diff = $once(static fn () => new BlockDiff());
        $validate = $once(static fn () => new Validate());
        $verify = $once(static fn () => new Verify());
        $styles = $once(static fn () => new GlobalStyles());
        $create = $once(static fn () => new Create());
        $apply = $once(static fn () => new ApplyExecutor());
        $build = $once(static fn () => new Build());
        $push = $once(static fn () => new Push());
        $convert = $once(static fn () => new Convert());
        $settings = $once(static fn () => new Settings());
        $kit = $once(static fn () => new KitOps());
        $media = $once(static fn () => new Media());
        $site = $once(static fn () => new SitePlan());
        $publish = $once(static fn () => new Publish());
        $discard = $once(static fn () => new Discard());
        $preview = $once(static fn () => new Preview());
        $ability = $once(static fn () => new Ability());
        $theme = $once(static fn () => new ChildTheme());
        $status = $this->status;

        return [
            'gb_status' => static fn (array $in, ?DocumentRef $doc): array => $status->report(),
            'gb_documents' => static fn (array $in, ?DocumentRef $doc): array => $listing()->list($in),
            'gb_get' => static fn (array $in, ?DocumentRef $doc): array => $reads()->get($doc, $in),
            'gb_blocks' => static fn (array $in, ?DocumentRef $doc): array => $blocks()->blocks($in),
            'gb_schema' => static fn (array $in, ?DocumentRef $doc): array => $blocks()->schema((string) $in['block']),
            'gb_patterns' => static fn (array $in, ?DocumentRef $doc): array => $patterns()->list($in),
            'gb_diff' => static fn (array $in, ?DocumentRef $doc): array => $doc === null
                ? $diff()->kitDiff((int) $in['max_changes'])
                : $diff()->diff($doc, (int) $in['max_changes']),
            'gb_validate' => static fn (array $in, ?DocumentRef $doc): array => $validate()->validate($doc, $in),
            'gb_verify' => static fn (array $in, ?DocumentRef $doc): array => $verify()->verify($doc, (string) $in['mode']),
            'gb_kit_get' => static fn (array $in, ?DocumentRef $doc): array => $styles()->get((string) $in['part'], (string) $in['layer'], isset($in['detail']) ? (string) $in['detail'] : null),
            'gb_create' => static fn (array $in, ?DocumentRef $doc): array => $create()->create($in, WriteOptions::fromInput($in)),
            'gb_apply' => static fn (array $in, ?DocumentRef $doc): array => $apply()->apply($doc, $in['ops'], WriteOptions::fromInput($in)),
            'gb_build' => static fn (array $in, ?DocumentRef $doc): array => $build()->build($doc, $in, WriteOptions::fromInput($in)),
            'gb_push' => static fn (array $in, ?DocumentRef $doc): array => $push()->push(
                $doc,
                array_key_exists('blocks', $in) ? (array) $in['blocks'] : null,
                array_key_exists('markup', $in) ? (string) $in['markup'] : null,
                WriteOptions::fromInput($in)
            ),
            'gb_convert' => static fn (array $in, ?DocumentRef $doc): array => $convert()->convert($doc, $in, WriteOptions::fromInput($in)),
            'gb_settings' => static fn (array $in, ?DocumentRef $doc): array => $settings()->patch($doc, $in, WriteOptions::fromInput($in)),
            'gb_kit' => static fn (array $in, ?DocumentRef $doc): array => $kit()->apply(
                $in['ops'],
                isset($in['kit_hash']) ? (string) $in['kit_hash'] : null,
                isset($in['draft']) ? (string) $in['draft'] : null,
                !empty($in['dry_run'])
            ),
            'gb_media' => static fn (array $in, ?DocumentRef $doc): array => $media()->sideload($in['items'], (bool) ($in['dedupe'] ?? true)),
            'gb_site' => static fn (array $in, ?DocumentRef $doc): array => $site()->apply((array) $in['plan'], !empty($in['dry_run']), !empty($in['allow_html']), !empty($in['verify'])),
            'gb_publish' => static fn (array $in, ?DocumentRef $doc): array => $publish()->publish(
                $in['items'] ?? null,
                isset($in['site']) ? (string) $in['site'] : null,
                (array) ($in['base_hashes'] ?? []),
                (string) $in['status'],
                !empty($in['force'])
            ),
            'gb_discard' => static fn (array $in, ?DocumentRef $doc): array => $discard()->discard(
                $in['items'] ?? null,
                isset($in['site']) ? (string) $in['site'] : null,
                (string) $in['what'],
                (array) ($in['base_hashes'] ?? []),
                !empty($in['force'])
            ),
            'gb_preview' => static fn (array $in, ?DocumentRef $doc): array => $preview()->mint(
                $doc,
                isset($in['path']) ? (string) $in['path'] : null,
                $in['include'],
                (int) $in['ttl'],
                !empty($in['allow_private'])
            ),
            'gb_theme' => static fn (array $in, ?DocumentRef $doc): array => $theme()->run($in),
            'gb_ability' => static fn (array $in, ?DocumentRef $doc): array => $ability()->run((string) $in['ability'], $in['input'] ?? null),
        ];
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
