<?php
/**
 * A PHP generator of core static block markup (02 §3): a pure function
 * (name, attrs, inner slot count) → the html save() would produce, with
 * `<!--wpos:inner-->` marking each inner-block slot (02 §2.1). It reads no
 * site state other than what Markup/Supports is given.
 *
 * Fixed by GB-FOUND; implemented by Text (GB-GEN-TEXT), Layout
 * (GB-GEN-LAYOUT) and Media (GB-GEN-MEDIA). Whether a generator may be used on
 * a site is Markup/Fingerprint's decision, not the generator's.
 *
 * @package WPOS\GutenbergEngine\Markup\Core
 */

namespace WPOS\GutenbergEngine\Markup\Core;

defined('ABSPATH') || exit;

interface Generator
{
    /** The marker of one inner-block slot in generated html (02 §2.1). */
    public const INNER = '<!--wpos:inner-->';

    /** @return list<string> the block names this generator writes (02 §3 table) */
    public function blocks(): array;

    /**
     * The stored markup of one block, without its delimiters.
     *
     * @param array<string,mixed> $attrs all attributes, sourced ones included (01 §2.2)
     * @param int $innerSlots number of inner blocks
     */
    public function save(string $name, array $attrs, int $innerSlots): string;
}
