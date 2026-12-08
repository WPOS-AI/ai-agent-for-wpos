<?php
/**
 * Delete switched-off PHP snippets whose code can't be read (PG-100).
 *
 * After an encryption key change, a snippet nobody re-saved stays under the
 * old key. Active ones are flagged and re-saved; switched-off ones (finished
 * one-time fixes, retired features) usually just need to go. This lists them,
 * and with --apply deletes them and their revisions. Active snippets are
 * never touched, and each one is re-checked just before it is deleted.
 *
 *   wp wpos-snippets delete-unreadable            # list what would be deleted
 *   wp wpos-snippets delete-unreadable --apply    # delete them
 *
 * To keep one instead, re-save its exact code (POST
 * /wpcursor-ewb/v2/snippets/<id>/restore-code, or a normal save with the same
 * code): its sha256 must match the stored code_hash.
 *
 * @package WPOS\Snippet
 */

namespace WPOS\Snippet;

defined('ABSPATH') || exit;

use WPOS\Database\SnippetRepository;

final class UnreadableSnippetsCommand {

    /**
     * Delete switched-off PHP snippets whose code the current key can't read.
     *
     * Lists them; nothing is deleted without --apply.
     *
     * ## OPTIONS
     *
     * [--apply]
     * : Delete them (and their revisions).
     *
     * @when after_wp_load
     *
     * @param array<int,string>    $args
     * @param array<string,string> $assoc
     */
    public function __invoke($args, $assoc): void {
        $result = (new SnippetRepository())->deleteUnreadableInactive(empty($assoc['apply']));

        if ($result['snippets'] === []) {
            \WP_CLI::success('No unreadable switched-off snippets found.');
            return;
        }
        foreach ($result['snippets'] as $s) {
            \WP_CLI::log(sprintf('#%d %s (%s)', $s['id'], $s['name'], $s['title']));
        }
        if ($result['dry_run']) {
            \WP_CLI::log(sprintf('Dry run: %d snippet(s) would be deleted. Re-run with --apply.', count($result['snippets'])));
            return;
        }
        \WP_CLI::success(sprintf('Deleted %d snippet(s).', count($result['deleted'])));
    }
}
