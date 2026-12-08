<?php
/**
 * Human-readable difference between two captured states, for conflict reports.
 *
 * Output is bounded (excerpts, counts) so a 2 MB Elementor tree does not end up
 * in a chat message.
 *
 * @package WPOS\Undo
 */

declare(strict_types=1);

namespace WPOS\Undo;

defined('ABSPATH') || exit;

final class UndoDiff
{
    private const EXCERPT = 160;

    /**
     * @param array<string,mixed>|null $now   what is there now
     * @param array<string,mixed>|null $prior what a restore would put back
     * @return array<string,mixed>
     */
    public static function describe(?array $now, ?array $prior): array
    {
        if ($now === null && $prior === null) {
            return ['changed' => false];
        }
        if ($now === null || $prior === null) {
            return [
                'changed' => true,
                'now'     => $now === null ? 'absent' : 'present',
                'restore' => $prior === null ? 'would delete it' : 'would recreate it',
            ];
        }
        // Post and term states wrap their columns in 'fields': report the columns themselves.
        if (array_keys($now) === ['fields'] && array_keys($prior) === ['fields']) {
            $now = (array) $now['fields'];
            $prior = (array) $prior['fields'];
        } elseif (self::isSeoEngineShape($now) && self::isSeoEngineShape($prior)) {
            // SEO engine state: engine fields plus the SEO plugin's own meta, flattened.
            $now = self::flattenSeo($now);
            $prior = self::flattenSeo($prior);
        }
        $out = ['changed' => false, 'fields' => []];
        $keys = array_unique(array_merge(array_keys($now), array_keys($prior)));
        foreach ($keys as $k) {
            $a = $now[$k] ?? null;
            $b = $prior[$k] ?? null;
            if ($a === $b) {
                continue;
            }
            $out['changed'] = true;
            if (is_array($a) || is_array($b)) {
                $out['fields'][$k] = self::describeArrays((array) $a, (array) $b);
            } else {
                $out['fields'][$k] = self::describeStrings((string) $a, (string) $b);
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $s */
    private static function isSeoEngineShape(array $s): bool
    {
        return isset($s['fields']) && array_diff(array_keys($s), ['fields', 'incumbent']) === [];
    }

    /** @param array<string,mixed> $s @return array<string,mixed> */
    private static function flattenSeo(array $s): array
    {
        $out = (array) $s['fields'];
        foreach ((array) ($s['incumbent'] ?? []) as $k => $v) {
            $out['seo_plugin:' . $k] = $v;
        }
        return $out;
    }

    /** @return array<string,mixed> */
    public static function describeStrings(string $now, string $prior): array
    {
        $at = 0;
        $max = min(strlen($now), strlen($prior));
        while ($at < $max && $now[$at] === $prior[$at]) {
            $at++;
        }
        $d = [
            'bytes_now'      => strlen($now),
            'bytes_restore'  => strlen($prior),
            'first_diff_at'  => $at,
            'now_excerpt'    => self::cut($now, $at),
            'restore_excerpt' => self::cut($prior, $at),
        ];
        $idsNow = self::elementIds($now);
        $idsPrior = self::elementIds($prior);
        if ($idsNow !== null && $idsPrior !== null) {
            $d['elementor_elements'] = [
                'now'                  => count($idsNow),
                'restore'              => count($idsPrior),
                'added_since_capture'  => count(array_diff($idsNow, $idsPrior)),
                'removed_since_capture' => count(array_diff($idsPrior, $idsNow)),
            ];
        }
        return $d;
    }

    /**
     * @param array<int|string,mixed> $a
     * @param array<int|string,mixed> $b
     * @return array<string,mixed>
     */
    private static function describeArrays(array $a, array $b): array
    {
        $d = [];
        foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $k) {
            $x = $a[$k] ?? null;
            $y = $b[$k] ?? null;
            if ($x === $y) {
                continue;
            }
            $d[(string) $k] = is_array($x) || is_array($y)
                ? ['changed' => true]
                : self::describeStrings((string) $x, (string) $y);
        }
        return ['changed' => $d !== [] ? array_keys($d) : true] + ($d !== [] && count($d) <= 8 ? ['detail' => $d] : []);
    }

    private static function cut(string $s, int $at): string
    {
        $start = max(0, $at - 40);
        $piece = substr($s, $start, self::EXCERPT);
        return ($start > 0 ? '...' : '') . $piece . (strlen($s) > $start + self::EXCERPT ? '...' : '');
    }

    /** @return list<string>|null ids of every element when $json is an Elementor tree */
    private static function elementIds(string $json): ?array
    {
        if ($json === '' || $json[0] !== '[') {
            return null;
        }
        $tree = json_decode($json, true);
        if (!is_array($tree)) {
            return null;
        }
        $ids = [];
        $walk = static function (array $nodes) use (&$walk, &$ids): void {
            foreach ($nodes as $n) {
                if (is_array($n) && isset($n['id'])) {
                    $ids[] = (string) $n['id'];
                    if (!empty($n['elements']) && is_array($n['elements'])) {
                        $walk($n['elements']);
                    }
                }
            }
        };
        $walk($tree);
        return $ids;
    }
}
