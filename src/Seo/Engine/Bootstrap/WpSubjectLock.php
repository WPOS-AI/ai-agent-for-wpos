<?php

declare(strict_types=1);

namespace WposSeo\Bootstrap;

defined('ABSPATH') || exit;

use WposSeo\Contracts\SubjectUrn;
use WposSeo\Transaction\SubjectLock;

/**
 * Production {@see SubjectLock} backed by MySQL advisory locks
 * (`GET_LOCK('wpos_seo_'||sha1(urn), $timeout)` / `RELEASE_LOCK(...)`), exactly as
 * CONTRACT §6 specifies. Serializes concurrent applies to the same subject
 * stream across requests; the structural UNIQUE(subject_urn, stream_version)
 * constraint remains the hard correctness guard.
 *
 * Integration-owned wiring of the M2 NullSubjectLock seam: M2 ships the
 * single-process NullSubjectLock and an injectable interface; this class is the
 * cross-request implementation injected by the Container.
 */
final class WpSubjectLock implements SubjectLock
{
    /**
     * @param object $wpdb the WordPress `$wpdb` global.
     */
    public function __construct(private readonly object $wpdb)
    {
    }

    public function acquire(SubjectUrn $subject, int $timeoutSeconds = 5): bool
    {
        $sql = $this->wpdb->prepare('SELECT GET_LOCK(%s, %d)', $this->lockName($subject), $timeoutSeconds);

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql was built by $wpdb->prepare() just above.
        return (int) $this->wpdb->get_var($sql) === 1;
    }

    public function release(SubjectUrn $subject): void
    {
        $sql = $this->wpdb->prepare('SELECT RELEASE_LOCK(%s)', $this->lockName($subject));
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql was built by $wpdb->prepare() just above.
        $this->wpdb->get_var($sql);
    }

    private function lockName(SubjectUrn $subject): string
    {
        // MySQL lock names are limited to 64 chars; 'wpos_seo_' + sha1 (40) = 49.
        return 'wpos_seo_' . sha1($subject->toString());
    }
}
