<?php
/**
 * Widget Diff Service
 *
 * Handles efficient diff-based updates for widget templates.
 * Implements best practices from Cursor and Claude Code editors.
 *
 * @package WPOS\Services
 */

namespace WPOS\Services;

defined('ABSPATH') || exit;

use SebastianBergmann\Diff\Differ;
use SebastianBergmann\Diff\Output\UnifiedDiffOutputBuilder;
use SebastianBergmann\Diff\Parser as DiffParser;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

class WidgetDiffService
{
    private Differ $differ;
    private DiffParser $parser;

    public function __construct()
    {
        $builder = new UnifiedDiffOutputBuilder(
            "--- Original\n+++ Modified\n",
            true // Add line numbers
        );
        $this->differ = new Differ($builder);
        $this->parser = new DiffParser();
    }

    /**
     * Generate diff between old and new content
     *
     * @param string $old Old content
     * @param string $new New content
     * @return array Diff data with metadata
     */
    public function generateDiff(string $old, string $new): array
    {
        if ($old === $new) {
            return [
                'has_changes' => false,
                'diff' => '',
                'stats' => [
                    'additions' => 0,
                    'deletions' => 0,
                    'changes' => 0,
                    'old_size' => strlen($old),
                    'new_size' => strlen($new)
                ]
            ];
        }

        $diff = $this->differ->diff($old, $new);
        $stats = $this->analyzeDiff($diff);

        return [
            'has_changes' => true,
            'diff' => $diff,
            'stats' => array_merge($stats, [
                'old_size' => strlen($old),
                'new_size' => strlen($new),
                'size_delta' => strlen($new) - strlen($old)
            ])
        ];
    }

    /**
     * Apply a unified diff patch to content
     *
     * Uses a custom patch applicator instead of sebastian/diff parser
     * which is designed for generating diffs, not applying them.
     *
     * Strict on purpose (M-patch): a patch that "succeeds" without doing
     * exactly what it says is worse than one that fails, because the caller
     * believes the widget changed.
     *   - every hunk's body must contain exactly the number of old/new lines
     *     its `@@ -a,b +c,d @@` header declares (a truncated or over-long hunk
     *     used to be applied partially);
     *   - hunks must be in order and must not overlap;
     *   - a patch with no hunks, or one that leaves the content unchanged, is
     *     an error (both used to "succeed" as a no-op);
     *   - CRLF is normalised on both sides, so a template saved with Windows
     *     line endings can be patched with an LF diff, and comes back CRLF.
     *
     * @param string $original Original content
     * @param string $patch Unified diff patch
     * @return string Modified content
     * @throws \Exception If patch cannot be applied
     */
    public function applyPatch(string $original, string $patch): string
    {
        if (trim($patch) === '') {
            throw new \Exception('Patch is empty');
        }

        $crlf = str_contains($original, "\r\n");
        $original = str_replace("\r\n", "\n", $original);
        $patch = str_replace("\r\n", "\n", $patch);

        $hunks = $this->parseHunks($patch);

        $lines = $original === '' ? [] : explode("\n", $original);
        $total = count($lines);
        $result = [];
        $lineIndex = 0; // Current position in the original (0-based)

        // The first content of an empty template. The bundled generator
        // (generateDiff()) writes that insertion as "@@ -1,0 +1,n @@", GNU diff
        // as "-0,0"; both mean "at the start", and the result ends with a
        // newline, as it always did here (the diff cannot say otherwise).
        $intoEmpty = $total === 0 && count($hunks) === 1
            && $hunks[0]['oldCount'] === 0 && $hunks[0]['oldStart'] <= 1;

        foreach ($hunks as $hunk) {
            // "-N,0" is an insertion AFTER line N; otherwise the hunk starts AT line N.
            $target = $hunk['oldCount'] === 0 ? $hunk['oldStart'] : $hunk['oldStart'] - 1;
            if ($intoEmpty) {
                $target = 0;
            }

            if ($target < $lineIndex) {
                throw new \Exception(sprintf(
                    'Hunk "%s" overlaps the previous hunk or is out of order (hunks must be in ascending line order)',
                    $hunk['header']
                ));
            }
            if ($target > $total) {
                throw new \Exception(sprintf(
                    'Hunk "%s" starts beyond the end of the file (file has %d lines)',
                    $hunk['header'],
                    $total
                ));
            }

            // Copy unchanged lines before this hunk
            while ($lineIndex < $target) {
                $result[] = $lines[$lineIndex];
                $lineIndex++;
            }

            foreach ($hunk['lines'] as [$type, $content]) {
                if ($type === '+') {
                    $result[] = $content;
                    continue;
                }

                if ($lineIndex >= $total) {
                    throw new \Exception(sprintf(
                        $type === ' '
                            ? 'Patch extends beyond end of file (expected line %d, file has %d lines)'
                            : 'Patch attempts to remove line %d, but file only has %d lines',
                        $lineIndex + 1,
                        $total
                    ));
                }

                $originalLine = $lines[$lineIndex];
                if ($originalLine !== $content) {
                    if ($type === ' ') {
                        throw new \Exception(sprintf(
                            "Patch context mismatch at line %d:\nExpected: '%s'\nActual:   '%s'\n\nThis usually means the patch was generated from a different version of the file. Please regenerate the patch from the current content.",
                            $lineIndex + 1,
                            $content,
                            $originalLine
                        ));
                    }
                    throw new \Exception(sprintf(
                        "Patch removal mismatch at line %d:\nExpected to remove: '%s'\nActual line:        '%s'\n\nPatch cannot be applied safely.",
                        $lineIndex + 1,
                        $content,
                        $originalLine
                    ));
                }

                if ($type === ' ') {
                    $result[] = $originalLine;
                }
                $lineIndex++;
            }
        }

        // Copy remaining unchanged lines after all hunks
        while ($lineIndex < $total) {
            $result[] = $lines[$lineIndex];
            $lineIndex++;
        }

        if ($intoEmpty) {
            $result[] = '';
        }

        $patched = implode("\n", $result);

        if ($patched === $original) {
            throw new \Exception('Patch made no changes: applying it leaves the content identical (it only contains context lines, or removes and re-adds the same text)');
        }

        return $crlf ? str_replace("\n", "\r\n", $patched) : $patched;
    }

    /**
     * Parse a unified diff into hunks, strictly.
     *
     * Header lines (---, +++, diff, index) before the first hunk are skipped;
     * any other text there is an error, as is a patch with no hunk at all.
     * A hunk's body is read by the counts its header declares, and must agree
     * with them exactly. A completely empty body line stands for a blank
     * context line (editors strip the single trailing space).
     *
     * @param string $patch Patch with LF line endings
     * @return array<int, array{header:string, oldStart:int, oldCount:int, newStart:int, newCount:int, lines:array<int, array{0:string,1:string}>}>
     * @throws \Exception On any malformed hunk
     */
    private function parseHunks(string $patch): array
    {
        $lines = explode("\n", $patch);
        if (end($lines) === '') {
            array_pop($lines);
        }
        $count = count($lines);
        $i = 0;

        // Preamble: file headers only
        while ($i < $count && !str_starts_with($lines[$i], '@@')) {
            $line = $lines[$i];
            if (trim($line) !== '' && !preg_match('/^(---|\+\+\+|diff |index |Index: |={3,})/', $line)) {
                throw new \Exception(sprintf(
                    'Unexpected text before the first hunk: "%s" (a patch is optional "---"/"+++" headers followed by "@@ -a,b +c,d @@" hunks)',
                    mb_strimwidth($line, 0, 80, '...')
                ));
            }
            $i++;
        }

        $hunks = [];
        while ($i < $count) {
            $header = $lines[$i];
            if (!preg_match('/^@@ -(\d+)(?:,(\d+))? \+(\d+)(?:,(\d+))? @@/', $header, $m)) {
                throw new \Exception("Invalid hunk header: {$header}");
            }

            $oldCount = ($m[2] ?? '') !== '' ? (int) $m[2] : 1;
            $newCount = ($m[4] ?? '') !== '' ? (int) $m[4] : 1;
            if ($oldCount === 0 && $newCount === 0) {
                throw new \Exception("Hunk has no lines: {$header}");
            }

            $i++;
            $body = [];
            $old = 0;
            $new = 0;

            while ($old < $oldCount || $new < $newCount) {
                if ($i >= $count || str_starts_with($lines[$i], '@@')) {
                    throw new \Exception(sprintf(
                        'Hunk "%s" is truncated: its header declares %d old / %d new lines but the body has only %d / %d. Fix the counts in the header, or regenerate the patch.',
                        $header,
                        $oldCount,
                        $newCount,
                        $old,
                        $new
                    ));
                }

                $line = $lines[$i];
                if ($line !== '' && $line[0] === '\\') { // "\ No newline at end of file"
                    $i++;
                    continue;
                }

                $type = $line === '' ? ' ' : $line[0];
                $text = $line === '' ? '' : substr($line, 1);

                if ($type !== ' ' && $type !== '-' && $type !== '+') {
                    throw new \Exception(sprintf(
                        'Malformed patch line in hunk "%s": "%s" (every hunk line must start with " ", "-" or "+")',
                        $header,
                        mb_strimwidth($line, 0, 80, '...')
                    ));
                }

                if (($type !== '+' && $old >= $oldCount) || ($type !== '-' && $new >= $newCount)) {
                    throw new \Exception(sprintf(
                        'Hunk "%s" has more lines than its header declares (%d old / %d new). Fix the counts in the header, or regenerate the patch.',
                        $header,
                        $oldCount,
                        $newCount
                    ));
                }

                if ($type !== '+') {
                    $old++;
                }
                if ($type !== '-') {
                    $new++;
                }
                $body[] = [$type, $text];
                $i++;
            }

            // Only "\ No newline" markers may trail the body; a leftover +/-/space
            // line means the header undercounts, and applying the rest would be a guess.
            while ($i < $count && !str_starts_with($lines[$i], '@@')) {
                $rest = $lines[$i];
                if ($rest !== '' && $rest[0] !== '\\') {
                    throw new \Exception(sprintf(
                        'Hunk "%s" has more lines than its header declares (%d old / %d new). Fix the counts in the header, or regenerate the patch.',
                        $header,
                        $oldCount,
                        $newCount
                    ));
                }
                $i++;
            }

            $hunks[] = [
                'header' => $header,
                'oldStart' => (int) $m[1],
                'oldCount' => $oldCount,
                'newStart' => (int) $m[3],
                'newCount' => $newCount,
                'lines' => $body,
            ];
        }

        if ($hunks === []) {
            throw new \Exception('Patch contains no hunks (expected a "@@ -a,b +c,d @@" header)');
        }

        return $hunks;
    }

    /**
     * Validate that a patch can be safely applied
     *
     * @param string $original Original content
     * @param string $patch Patch to validate
     * @return array Validation result
     */
    public function validatePatch(string $original, string $patch): array
    {
        try {
            $result = $this->applyPatch($original, $patch);

            return [
                'valid' => true,
                'preview' => substr($result, 0, 500),
                'size' => strlen($result)
            ];
        } catch (\Exception $e) {
            return [
                'valid' => false,
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * Analyze diff and extract statistics
     *
     * @param string $diff Unified diff output
     * @return array Statistics
     */
    private function analyzeDiff(string $diff): array
    {
        $lines = explode("\n", $diff);
        $additions = 0;
        $deletions = 0;

        foreach ($lines as $line) {
            if (empty($line)) continue;

            $firstChar = $line[0];
            if ($firstChar === '+' && !str_starts_with($line, '+++')) {
                $additions++;
            } elseif ($firstChar === '-' && !str_starts_with($line, '---')) {
                $deletions++;
            }
        }

        return [
            'additions' => $additions,
            'deletions' => $deletions,
            'changes' => $additions + $deletions
        ];
    }

    /**
     * Generate a human-readable summary of changes
     *
     * @param array $stats Diff statistics
     * @return string Summary text
     */
    public function generateSummary(array $stats): string
    {
        $parts = [];

        if ($stats['additions'] > 0) {
            $parts[] = "+{$stats['additions']} lines";
        }

        if ($stats['deletions'] > 0) {
            $parts[] = "-{$stats['deletions']} lines";
        }

        if (empty($parts)) {
            return "No changes";
        }

        $summary = implode(', ', $parts);

        if (isset($stats['size_delta'])) {
            $delta = $stats['size_delta'];
            if ($delta > 0) {
                $summary .= " (+{$delta} bytes)";
            } elseif ($delta < 0) {
                $summary .= " ({$delta} bytes)";
            }
        }

        return $summary;
    }

    /**
     * Split diff into hunks for progressive rendering
     *
     * @param string $diff Unified diff
     * @return array Array of hunks with metadata
     */
    public function splitIntoHunks(string $diff): array
    {
        $hunks = [];
        $currentHunk = [];
        $lines = explode("\n", $diff);

        foreach ($lines as $line) {
            if (str_starts_with($line, '@@')) {
                if (!empty($currentHunk)) {
                    $hunks[] = [
                        'header' => $currentHunk[0],
                        'lines' => array_slice($currentHunk, 1)
                    ];
                }
                $currentHunk = [$line];
            } else {
                $currentHunk[] = $line;
            }
        }

        if (!empty($currentHunk)) {
            $hunks[] = [
                'header' => $currentHunk[0] ?? '',
                'lines' => array_slice($currentHunk, 1)
            ];
        }

        return $hunks;
    }

    /**
     * Check if content needs updating (not just whitespace changes)
     *
     * @param string $old Old content
     * @param string $new New content
     * @return bool True if substantial changes exist
     */
    public function hasSubstantialChanges(string $old, string $new): bool
    {
        // Normalize whitespace for comparison
        $oldNormalized = preg_replace('/\s+/', ' ', trim($old));
        $newNormalized = preg_replace('/\s+/', ' ', trim($new));

        return $oldNormalized !== $newNormalized;
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
