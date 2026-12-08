<?php
/**
 * gutenberg_validate_blocks (EWB #668, spec §4.7): would the block editor accept these blocks?
 *
 * Validity ("This block contains unexpected or invalid content") is decided only by the editor's JavaScript
 * (wp-includes/js/dist/blocks.js validateBlock(): isEquivalentHTML(originalContent, getSaveContent()), 7.1.5),
 * so PHP alone cannot say "valid". This answers:
 *
 * - `lints`: BlockLint over the merged schema (unknown blocks, parent violations, sourced attributes in the
 *   comment JSON, type mismatches, dynamic blocks with HTML, unverified schemas). Always.
 * - the editor's verdict when there is one. While the Gutenberg Engine flag is on, gb_validate's L2 (the
 *   site's own editor runtime, Validate\EditorBridge) is used: a stored verdict for the document's current
 *   base_hash is `valid`/`invalid`; without one an editor job is issued, which the runtime host runs while an
 *   administrator has wp-admin open (Validate\RuntimeHost), and the next call reads its verdict. Structural
 *   (L0) problems the engine finds are reported as lints too.
 * - otherwise `status: "unverified"`, `checked_by: "lint_only"`, and what to do next. The headless editor
 *   probe (spec phase 3) is not part of this change.
 *
 * Result: {success, status: valid|invalid|unverified, checked_by: editor_runtime|lint_only, blocks: [{path, name,
 * valid, unknown, issues}], lints, editor: {status, ...}, schema: {snapshot, fingerprint}, message}.
 *
 * report() is pure (tests/Unit/Gutenberg/BlockValidationTest.php).
 *
 * @package WPOS\Gutenberg
 */

namespace WPOS\Gutenberg;

defined('ABSPATH') || exit;

final class BlockValidation
{
    /** At most this many rows in `blocks`. */
    public const MAX_BLOCK_ROWS = 500;

    /**
     * Build the result.
     *
     * @param list<array<string,mixed>> $parsed parse_blocks() of the content checked
     * @param array<string,array<string,mixed>> $schema merged schema rows by name
     * @param array<string,mixed> $editor {status: pass|fail|queued|unavailable|not_available|dry_run, invalid?: array<path,string>, problems?: list, reason?}
     * @param array<string,mixed> $schemaInfo {snapshot: {...}, fingerprint}
     * @return array<string,mixed>
     */
    public static function report(array $parsed, array $schema, array $editor, array $schemaInfo): array
    {
        $lints = BlockLint::lint($parsed, $schema);
        foreach ((array) ($editor['problems'] ?? []) as $p) {
            if (is_array($p) && ($p['level'] ?? null) !== 'l2') {
                $lints[] = ['code' => (string) ($p['code'] ?? 'gb_problem'), 'path' => isset($p['path']) ? (string) $p['path'] : null, 'name' => $p['name'] ?? null, 'message' => (string) ($p['message'] ?? '')];
            }
        }
        $invalid = is_array($editor['invalid'] ?? null) ? $editor['invalid'] : [];
        $unknown = [];
        foreach ($lints as $l) {
            if ($l['code'] === 'unknown_block' && $l['path'] !== null) {
                $unknown[$l['path']] = true;
            }
        }

        $verdict = (string) ($editor['status'] ?? 'not_available');
        $checked = in_array($verdict, ['pass', 'fail'], true);
        $rows = [];
        self::rows($parsed, '', $checked, $invalid, $unknown, $rows);

        if ($verdict === 'fail' || ($checked && $invalid !== [])) {
            $status = 'invalid';
        } elseif ($verdict === 'pass') {
            $status = 'valid';
        } else {
            $status = 'unverified';
        }

        return [
            'success' => true,
            'status' => $status,
            'checked_by' => $checked ? 'editor_runtime' : 'lint_only',
            'blocks' => array_slice($rows, 0, self::MAX_BLOCK_ROWS),
            'lints' => $lints,
            'editor' => array_diff_key($editor, ['problems' => true, 'invalid' => true]),
            'schema' => $schemaInfo,
            'message' => self::message($status, $verdict, $lints, $parsed),
        ];
    }

    /**
     * @param list<array<string,mixed>> $blocks
     * @param array<string,string> $invalid path => editor message
     * @param array<string,true> $unknown
     * @param list<array<string,mixed>> $rows
     */
    private static function rows(array $blocks, string $prefix, bool $checked, array $invalid, array $unknown, array &$rows): void
    {
        $i = 0;
        foreach ($blocks as $b) {
            $name = $b['blockName'] ?? null;
            if (!is_string($name) || $name === '') {
                continue;
            }
            $path = $prefix === '' ? (string) $i : $prefix . '.' . $i;
            $i++;
            $rows[] = [
                'path' => $path,
                'name' => $name,
                'valid' => $checked ? !isset($invalid[$path]) : null,
                'unknown' => isset($unknown[$path]),
                'issues' => isset($invalid[$path]) ? [mb_substr((string) $invalid[$path], 0, 1000)] : [],
            ];
            if (is_array($b['innerBlocks'] ?? null) && $b['innerBlocks'] !== []) {
                self::rows($b['innerBlocks'], $path, $checked, $invalid, $unknown, $rows);
            }
        }
    }

    /**
     * @param list<array<string,mixed>> $lints
     * @param list<array<string,mixed>> $parsed
     */
    private static function message(string $status, string $verdict, array $lints, array $parsed): string
    {
        if ($status === 'valid') {
            return 'The block editor accepts every block.';
        }
        if ($status === 'invalid') {
            return 'The block editor finds blocks invalid (see blocks[].issues): rebuild them from sample_markup (gutenberg_list_block_types name=…, include_children=true), write again and validate again. Do not tell the user the page is done.';
        }
        $third = BlockLint::thirdPartyNames($parsed);
        $parts = ['Not verified in the block editor'];
        $parts[] = match ($verdict) {
            'queued' => ': an editor check was queued; it runs while an administrator has wp-admin open. Call gutenberg_validate_blocks(id) again in a minute.',
            'dry_run' => ': the editor check runs on saved content only. Write the blocks, then call gutenberg_validate_blocks(id).',
            'unavailable' => ': the editor runtime is unavailable on this site.',
            default => ': this site has no editor check available yet (the Gutenberg engine is off).',
        };
        $text = implode('', $parts);
        if ($lints !== []) {
            $text .= ' Fix the lints first.';
        }
        if ($third !== []) {
            $text .= ' Third-party blocks (' . implode(', ', array_slice($third, 0, 10)) . ') can only be confirmed by opening the page in the editor: tell the user the page is unverified rather than done.';
        }
        return $text;
    }
}
