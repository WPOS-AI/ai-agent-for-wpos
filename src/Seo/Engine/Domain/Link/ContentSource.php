<?php

declare(strict_types=1);

namespace WposSeo\Domain\Link;

defined('ABSPATH') || exit;

use WposSeo\Contracts\SubjectUrn;

/**
 * Read/write abstraction over the corpus of linkable content (in WordPress:
 * the `wp_posts` table reached through `get_post()` / `wp_update_post()`).
 *
 * M8.link depends ONLY on this interface so the service is unit-testable
 * without a WordPress runtime. The integration layer (Phase 3) supplies a
 * concrete `wpdb`-backed implementation; tests supply an in-memory fake.
 *
 * Contract:
 *  - subjects() enumerates every indexable subject (post/page/CPT/term landing)
 *    that participates in the internal link graph.
 *  - content() returns the raw, editable HTML/block markup for a subject, or
 *    null when the subject has no editable content (e.g. an archive).
 *  - permalink() / title() are display helpers used to build suggestions.
 *  - isPublished() / isNoindex() feed orphan + audit logic (a noindex target
 *    being linked prominently is an audit issue).
 *  - resolveUrl() maps an absolute or root-relative href back to the SubjectUrn
 *    it addresses, or null when the href is external / unresolvable. This is the
 *    crux of graph construction: links are stored in content as URLs, the graph
 *    is keyed by SubjectUrn.
 *  - save() persists edited content for a subject and returns true on success.
 */
interface ContentSource
{
    /**
     * @return list<SubjectUrn> every subject participating in the link graph
     */
    public function subjects(): array;

    public function content(SubjectUrn $subject): ?string;

    public function permalink(SubjectUrn $subject): ?string;

    public function title(SubjectUrn $subject): ?string;

    public function isPublished(SubjectUrn $subject): bool;

    public function isNoindex(SubjectUrn $subject): bool;

    /**
     * Map an href found in content back to the subject it targets, or null when
     * the link is external / cannot be resolved to a known subject.
     */
    public function resolveUrl(string $href): ?SubjectUrn;

    /**
     * Persist edited content for a subject.
     */
    public function save(SubjectUrn $subject, string $content): bool;
}
