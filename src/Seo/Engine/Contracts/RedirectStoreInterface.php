<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * Persistence for the redirect domain `wpos_seo_redirects` (CONTRACT §2/§7).
 * Backs the redirect.* tools (M8).
 *
 * Contract (asserted by RedirectStoreContractTest):
 *  - upsert() inserts a new redirect (assigns redirect_id) or replaces the
 *    active redirect for the same source_urn.
 *  - findBySource() returns the active redirect for a source urn, or null.
 *  - delete() deactivates/removes a redirect by id; subsequent lookups miss.
 *  - all() enumerates redirects for export.
 */
interface RedirectStoreInterface
{
    /**
     * Insert or replace a redirect. Returns the persisted Redirect (with id).
     */
    public function upsert(Redirect $redirect): Redirect;

    public function findBySource(SubjectUrn $source): ?Redirect;

    public function delete(int $redirectId): bool;

    /**
     * @return list<Redirect>
     */
    public function all(): array;
}
