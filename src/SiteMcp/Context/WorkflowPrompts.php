<?php
/**
 * Workflow prompts: a task framed the WPOS way, with the right guides embedded.
 *
 * A client that supports prompts (Claude Code's /mcp__wpos__build_page, Cursor,
 * the Inspector) gets a ready message; the agent starts with the plan, the rules
 * and the site facts already in front of it.
 *
 * @package WPOS\SiteMcp\Context
 */

namespace WPOS\SiteMcp\Context;

defined('ABSPATH') || exit;

use Mcp\Capability\Attribute\CompletionProvider;
use Mcp\Capability\Attribute\McpPrompt;

final class WorkflowPrompts
{
    /**
     * @param string $brief What the page is for, who it is for, and what it must contain.
     * @param string $builder elementor, gutenberg, or auto (use the site's editor).
     * @param string $status draft or publish.
     */
    #[McpPrompt(name: 'build_page', description: 'Plan and build a new page the WPOS way: orient, choose the builder, reuse or create WPOS widgets, place sections in order, set SEO, verify, report.')]
    public function buildPage(
        string $brief,
        #[CompletionProvider(values: ['auto', 'elementor', 'gutenberg'])]
        string $builder = 'auto',
        #[CompletionProvider(values: ['draft', 'publish'])]
        string $status = 'draft'
    ): array {
        $editor = $builder === 'auto' ? SiteProfile::editor() : $builder;
        $guides = ['start-here', GuideLibrary::editorGuide($editor)];
        if ($editor === 'elementor') {
            $guides[] = 'wpos-widgets';
        }
        $guides[] = 'content-media';
        $guides[] = 'seo';

        $task = "Build a new page on this site.

Brief:
{$brief}

Builder: {$editor}. Final status: {$status}.

Do it in this order and do not skip steps:
1. Call wpos_site_profile. Note the theme, existing pages, menus, header/footer and the widget library.
2. Write the page outline in one message: sections top to bottom, each with its purpose and the copy it needs. Real copy, no placeholders, in the site's voice (read one or two published pages first).
3. For each section decide: existing WPOS widget (reuse, override settings), new WPOS widget (only if nothing fits; author it per the wpos-widgets guide and test-render it), or native block/widget.
4. Create the page as a draft, place sections in order, then set SEO title, description and schema type.
5. Verify: read the element tree or block list back, fetch the URL, and confirm every section renders. Fix before reporting.
6. Set the requested status. Report ids, URL, what you reused, what you created, and anything left open.";

        return self::frame($task, $guides);
    }

    /**
     * @param string $page Page id, slug or title.
     * @param string $change What should be different afterwards.
     */
    #[McpPrompt(name: 'edit_page', description: 'Change an existing page safely: find it, read its structure, make the smallest edit that satisfies the request, verify, report.')]
    public function editPage(string $page, string $change): array
    {
        $editor = SiteProfile::editor();
        $guides = ['start-here', GuideLibrary::editorGuide($editor), 'content-media'];
        $blockRead = GuideLibrary::blockGuide() === 'gutenberg-engine'
            ? 'gb_get on "post:<id>" (view outline, then tree for the path you change; edit with gb_apply on the draft, gb_publish only if the page should go live)'
            : 'gutenberg_get_page_blocks';

        $task = "Edit an existing page on this site.

Page: {$page}
Change requested:
{$change}

Order:
1. Find the page (wp_search_pages or wp_list_pages) and read it (wp_get_page). Confirm with yourself that it is the right one: title, URL, status.
2. Read its structure: el_get (view outline, then tree for the part you change) for an Elementor page, {$blockRead} otherwise. Quote the part you will change.
3. Make the smallest change that satisfies the request. Keep everything else byte-for-byte.
4. Read it back and confirm the change landed. If SEO fields depend on what changed (title, focus), update them.
5. Report what changed (before/after, ids) and what you deliberately left alone.";

        return self::frame($task, $guides);
    }

    /**
     * @param string $spec What the widget is, the copy it holds, which parts the owner must be able to edit, and where it will be used.
     */
    #[McpPrompt(name: 'create_widget', description: 'Author a reusable WPOS widget (Twig + scoped CSS + Elementor controls) from a spec, test-render it, and place it.')]
    public function createWidget(string $spec): array
    {
        $task = "Create a WPOS widget.

Spec:
{$spec}

Order:
1. wpos_list_widgets: if an existing widget already does this, adjust it instead and say so.
2. Design the controls first: every piece of copy, link, image and repeated item the owner should edit becomes a control with a real default. Group them in sections.
3. Write the Twig template reading settings.*, then the CSS with every selector under #{{ uc_id }}. Follow the wpos-widgets guide exactly: no raw filter, no \"{#\", newline after \"@media (…){\".
4. wpos_create_widget, then wpos_test_render_widget (or POST /wpcursor-ewb/v2/widgets/{id}/test-render) and read the output. Fix until it renders the defaults cleanly.
5. Place it with el_apply (one add of widgetType ewb_<name>) on the page named in the spec (or report the widget_type to use).
6. Report: widget id, name, elementor_type, the controls, and a one-line description of what it renders.";

        return self::frame($task, ['start-here', 'wpos-widgets', 'elementor-engine']);
    }

    /**
     * @param string $scope all, missing (only content without metadata), or a page/post id or slug.
     */
    #[McpPrompt(name: 'seo_pass', description: 'Run an SEO pass: dashboard, backlog, per-page metadata and analysis, redirects for changed slugs, before/after report.')]
    public function seoPass(string $scope = 'missing'): array
    {
        $task = "Run an SEO pass on this site. Scope: {$scope}.

Order:
1. seo_dashboard, then seo_list_metadata (missing_meta:true when scope is \"missing\"). List what you will touch and the approximate number of calls.
2. For each page or post: wp_get_page/wp_get_post, then seo_update_metadata with meta_title, meta_description, schema_type and og_* where missing. Titles 50–60 characters, descriptions 140–160, in the site's voice, never keyword stuffing.
3. seo_analyze_post on each; act only on recommendations that do not change the meaning of the content.
4. seo_list_redirects: add a 301 for every slug you changed or find broken.
5. Report a table: page, before score, after score, what changed. Then what you left alone and why.";

        return self::frame($task, ['start-here', 'seo', 'content-media']);
    }

    #[McpPrompt(name: 'site_audit', description: 'Read-only audit of the site: health, content inventory, SEO gaps, widget library, snippets, obvious risks. Produces a prioritised findings report; changes nothing.')]
    public function siteAudit(): array
    {
        $task = "Audit this site without changing anything.

Cover, in this order, using read-only tools: wpos_site_profile, wp_diagnostics, wp_log_tail (errors), seo_dashboard, wp_list_pages (status, builder, template), wpos_list_widgets, wp_list_snippets, wp_list_users (roles only), wp_list_options (search: \"autoload\" bloat via wp_db_query if allowed).

Report as prioritised findings (Critical / Should fix / Nice to have), each with: what, evidence (tool + value), the fix, and the estimated call count to apply it. Finish with the three things you would do first.";

        return self::frame($task, ['start-here', 'diagnostics', 'seo', 'safety-and-billing']);
    }

    /**
     * @param string $symptom What the user sees: the page, the error, when it started.
     */
    #[McpPrompt(name: 'fix_issue', description: 'Diagnose a reported problem from evidence (diagnostics, logs, render, database), apply the smallest fix, verify by reproducing, explain the cause.')]
    public function fixIssue(string $symptom): array
    {
        $task = "Diagnose and fix a problem on this site.

Symptom:
{$symptom}

Order:
1. Reproduce from the tools before touching anything: fetch the page or object, wp_diagnostics, wp_log_tail with a grep for the error class, test-render a widget if a section is blank.
2. State the cause in one sentence, with the evidence that proves it. If you cannot prove it, say what you would need.
3. Apply the smallest fix that addresses the cause. No unrelated clean-ups.
4. Reproduce again to confirm. Report cause, fix, verification, and anything the user should watch.";

        return self::frame($task, ['start-here', 'diagnostics', 'site-ops']);
    }

    /**
     * One user message: the task, then the guides it needs, then the site summary.
     *
     * @param list<string> $guides
     * @return list<array{role:string,content:string}>
     */
    private static function frame(string $task, array $guides): array
    {
        $parts = [$task];
        $parts[] = "\n---\nSite: " . SiteProfile::summary();
        foreach ($guides as $slug) {
            $text = GuideLibrary::read($slug);
            if ($text !== null) {
                $parts[] = "\n---\nGuide `{$slug}`:\n\n" . $text;
            }
        }

        return [
            ['role' => 'user', 'content' => implode("\n", $parts)],
        ];
    }
}
