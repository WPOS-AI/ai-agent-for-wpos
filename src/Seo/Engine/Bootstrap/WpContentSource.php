<?php

declare(strict_types=1);

namespace WposSeo\Bootstrap;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ContentSinkInterface;
use WposSeo\Contracts\SubjectUrn;
use WposSeo\Domain\Link\ContentSource;

/**
 * The live WordPress-backed {@see ContentSource} for the M8 link domain
 * (links.report / link.suggest / link.audit / link.apply). Reads and writes
 * genuine wp_posts rows through the WP APIs (get_post, get_permalink,
 * url_to_postid, wp_update_post).
 *
 * It also implements the kernel {@see ContentSinkInterface} (saveContent →
 * save) so the transaction engine can write rolled-back FieldId::Content
 * values straight back into wp_posts through the SAME code path link.apply
 * writes through — one content writer per request, no bridge class.
 *
 * Graph membership: {@see subjects()} enumerates published posts + pages via
 * get_posts, capped at {@see DEFAULT_MAX_SUBJECTS} (filterable via
 * `wpos_seo_link_graph_max_subjects`; the full query args via
 * `wpos_seo_link_graph_query_args`). The id set is memoized per request —
 * one instance backs one link-graph build.
 *
 * Reads/writes for a SPECIFIC subject (content/title/permalink/save) are NOT
 * restricted to the enumerated set, so link.apply works on any real post even
 * on very large sites where the graph is capped.
 *
 * Every method degrades to a safe null/false outside a WP runtime so the
 * container stays constructable in unit tests.
 */
final class WpContentSource implements ContentSource, ContentSinkInterface
{
    public const DEFAULT_MAX_SUBJECTS = 500;
    public const MAX_SUBJECTS_FILTER = 'wpos_seo_link_graph_max_subjects';
    public const QUERY_ARGS_FILTER = 'wpos_seo_link_graph_query_args';

    /** @var list<int>|null memoized enumerated post ids (one graph build per request) */
    private ?array $postIds = null;

    public function subjects(): array
    {
        return array_map(
            static fn (int $id): SubjectUrn => SubjectUrn::forPost($id),
            $this->postIds(),
        );
    }

    public function content(SubjectUrn $subject): ?string
    {
        $post = $this->post($subject);

        return $post !== null ? (string) $post->post_content : null;
    }

    public function permalink(SubjectUrn $subject): ?string
    {
        // A url: subject is its own permalink.
        if ($subject->kind === SubjectUrn::KIND_URL) {
            return $subject->parts[0];
        }

        $id = $this->postId($subject);
        if ($id === null || !function_exists('get_permalink')) {
            return null;
        }
        $link = \get_permalink($id);

        return is_string($link) && $link !== '' ? $link : null;
    }

    public function title(SubjectUrn $subject): ?string
    {
        $post = $this->post($subject);

        return $post !== null ? (string) $post->post_title : null;
    }

    public function isPublished(SubjectUrn $subject): bool
    {
        $post = $this->post($subject);

        return $post !== null && $post->post_status === 'publish';
    }

    public function isNoindex(SubjectUrn $subject): bool
    {
        // WPOS SEO owns no per-post noindex flag outside the journal; sites can
        // feed incumbent noindex state into the audit via this filter.
        if (function_exists('apply_filters')) {
            return (bool) \apply_filters('wpos_seo_link_subject_noindex', false, $subject->toString());
        }

        // non-WP fallback (apply_filters always present)
        return false; // @codeCoverageIgnore
    }

    public function resolveUrl(string $href): ?SubjectUrn
    {
        if (!function_exists('url_to_postid')) {
            // non-WP fallback (url_to_postid always present)
            return null; // @codeCoverageIgnore
        }

        $id = (int) \url_to_postid($href);
        if ($id > 0) {
            return SubjectUrn::forPost($id);
        }

        // Permalink fallback (plain permalinks / custom structures): match the
        // href against each enumerated subject's permalink.
        foreach ($this->postIds() as $postId) {
            $permalink = function_exists('get_permalink') ? \get_permalink($postId) : null;
            if (is_string($permalink) && untrailingslashit($permalink) === untrailingslashit($href)) {
                return SubjectUrn::forPost($postId);
            }
        }

        return null;
    }

    public function save(SubjectUrn $subject, string $content): bool
    {
        $id = $this->postId($subject);
        if ($id === null || !function_exists('wp_update_post')) {
            return false;
        }

        $result = \wp_update_post(['ID' => $id, 'post_content' => $content], true);

        return !\is_wp_error($result) && (int) $result > 0;
    }

    /**
     * Kernel {@see ContentSinkInterface} binding — the engine's rollback
     * write-back path delegates to the same wp_update_post save as link.apply.
     */
    public function saveContent(SubjectUrn $subject, string $content): bool
    {
        return $this->save($subject, $content);
    }

    /**
     * @return list<int>
     */
    private function postIds(): array
    {
        if ($this->postIds !== null) {
            return $this->postIds;
        }

        if (!function_exists('get_posts')) {
            // non-WP fallback (get_posts always present)
            return $this->postIds = []; // @codeCoverageIgnore
        }

        $max = self::DEFAULT_MAX_SUBJECTS;
        if (function_exists('apply_filters')) {
            $max = max(1, (int) \apply_filters(self::MAX_SUBJECTS_FILTER, $max));
        }

        $args = [
            'post_type' => ['post', 'page'],
            'post_status' => 'publish',
            'numberposts' => $max,
            'fields' => 'ids',
            'orderby' => 'ID',
            'order' => 'ASC',
            'no_found_rows' => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ];
        if (function_exists('apply_filters')) {
            $filtered = \apply_filters(self::QUERY_ARGS_FILTER, $args);
            if (is_array($filtered)) {
                $args = $filtered;
            }
        }

        $ids = \get_posts($args);

        return $this->postIds = array_values(array_map('intval', is_array($ids) ? $ids : []));
    }

    private function postId(SubjectUrn $subject): ?int
    {
        if ($subject->kind !== SubjectUrn::KIND_POST) {
            return null;
        }
        $id = (int) ($subject->parts[0] ?? 0);

        return $id > 0 ? $id : null;
    }

    private function post(SubjectUrn $subject): ?object
    {
        $id = $this->postId($subject);
        if ($id === null || !function_exists('get_post')) {
            return null;
        }

        return \get_post($id);
    }
}
