<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * Kernel seam for writing a subject's BODY CONTENT back to the CMS store
 * (wp_posts.post_content) — the write-side counterpart of the journalled
 * {@see FieldId::Content} facts.
 *
 * Why this addition to the frozen contracts is justified (integration v0.2,
 * USABILITY-FINDINGS #13 family / README backlog #6): {@see FieldId::Content}
 * facts (link.apply body edits) are reversible through the same
 * compensating-fact machinery as SEO meta, but the transaction engine could
 * previously only fan reverted values out to the {@see SeoProviderAdapter} —
 * which maps SEO *meta* only and must never receive body content. With no
 * content seam, rolling back a link.apply restored the journal but silently
 * left the live wp_posts row carrying the undone edit (journal/live
 * divergence). This one-method interface gives the engine a minimal frozen
 * port to push restored content through, preserving the discipline that M2
 * depends on kernel interfaces only and never imports sibling-module
 * concretes (BUILD C5).
 *
 * Implementations MUST be idempotent for the same (subject, content) pair and
 * MUST return false (not throw) when the subject has no writable content.
 */
interface ContentSinkInterface
{
    /**
     * Persist the given body content for the subject. True on success.
     */
    public function saveContent(SubjectUrn $subject, string $content): bool;
}
