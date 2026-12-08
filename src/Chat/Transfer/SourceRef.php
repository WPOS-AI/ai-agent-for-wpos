<?php
/**
 * Which source row a local row came from — remembered, so a second run finds
 * the same row instead of guessing.
 *
 * A transfer that is killed part way (a host that reaps long workers, a
 * deploy, a fatal in somebody's activation hook) leaves its breadcrumb behind,
 * and the next attempt imports ON TOP of what landed rather than clearing it
 * again. That attempt used to find "the same post" by slug, then by title —
 * and both of those are guesses:
 *
 *   - an empty title is dropped by WP_Query as an unset argument, so a post
 *     with no title matched the NEWEST post of its type and overwrote it. Every
 *     untitled menu item on a re-run landed on the same row.
 *   - get_page_by_path() searches attachments alongside the type it is asked
 *     for, so a page called `hero` could be written over the image `hero`.
 *
 * The result was a second run that did not converge on the first: posts
 * merged into each other, menus lost their items, and the id map built from
 * those matches pointed the header at the wrong page.
 *
 * So every imported post and term is stamped with where it came from, and a
 * later run matches on that first. The stamp names the SOURCE SITE as well as
 * the id, because post 12 of one site and post 12 of another are different
 * posts, and a destination that is migrated into twice from two places must
 * not merge them.
 *
 * Pure: no database. The import does the reading and writing.
 *
 * @package WPOS
 */

namespace WPOS\Chat\Transfer;

defined('ABSPATH') || exit;

class SourceRef {

    /** Post meta and term meta key holding the stamp. Never exported — see
     *  Inventory::skippedPostMeta — so a site migrated twice carries only the
     *  stamp of its most recent source. */
    const META_KEY = '_wpos_source_id';

    /**
     * A short, stable name for the source site.
     *
     * Scheme and trailing slash ignored: the same site reached over http and
     * https, or with and without the slash, is the same source.
     */
    public static function siteHash(string $sourceUrl): string {
        $normal = strtolower(rtrim((string) preg_replace('#^https?://#i', '', trim($sourceUrl)), '/'));
        return substr(md5($normal), 0, 12);
    }

    /** `123@a1b2c3d4e5f6` — source id at source site. */
    public static function ref(string $sourceUrl, int $sourceId): string {
        return $sourceId . '@' . self::siteHash($sourceUrl);
    }

    /**
     * The source id in a stamp, when the stamp belongs to this source site.
     * 0 for anybody else's stamp or for something that is not a stamp.
     */
    public static function sourceIdFor(string $stamp, string $sourceUrl): int {
        if (!preg_match('/^(\d+)@([0-9a-f]{12})$/', $stamp, $m)) {
            return 0;
        }
        return $m[2] === self::siteHash($sourceUrl) ? (int) $m[1] : 0;
    }

    /**
     * How an arriving post may be matched to one already here, in order.
     *
     *   source   the stamp. Always first, always allowed: it is not a guess.
     *   slug     exact post_name within the exact post type. Not for menu
     *            items (WordPress names them by their own id, `123`, which on
     *            another install is unrelated) or attachments (a slug is a
     *            file name, and two images called `logo` are two images).
     *   title    exact title within the exact type, for the draft that has
     *            never had a slug. Never for an empty title, which WP_Query
     *            reads as "no title filter" and answers with the newest post of
     *            the type. Never for menu items or attachments, whose titles
     *            repeat on purpose ("Home", "image").
     *
     * @return array<int,string>
     */
    public static function matchStrategies(string $type, string $slug, string $title): array {
        $strategies = ['source'];

        if (in_array($type, ['nav_menu_item', 'attachment'], true)) {
            return $strategies;
        }
        if (trim($slug) !== '') {
            $strategies[] = 'slug';
        }
        if (trim($slug) === '' && trim($title) !== '') {
            $strategies[] = 'title';
        }
        return $strategies;
    }
}
