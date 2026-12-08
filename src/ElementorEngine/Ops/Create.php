<?php
/**
 * el_create (03 §1, 02 §2): one code path for V3, V4 and empty documents
 * (Elementor's create-page ability is not used). Creates a page, post or
 * library template (template_type page|section|container), draft unless
 * status says otherwise, marks it built with Elementor, then saves
 * elements/settings through the Writer.
 *
 * Order, so a refused call leaves nothing behind (03 §4.1):
 *  1. plan the input (pure) and check capabilities: Elementor may edit the
 *     post type for this user, create_posts of the type, publish_posts for
 *     publish/private;
 *  2. prepare the tree (Tree::insert on an empty document: ids minted, `ref`
 *     mapped) and validate it with Writer::validate before any insert;
 *  3. dry_run stops here: nothing is inserted (see dryRunResult());
 *  4. insert the post as a draft with Elementor's Documents_Manager::create
 *     (edit mode builder, template type meta, library taxonomy, version);
 *  5. save elements/settings through Writer::write (the post is still a
 *     draft, so the main post is the target: no autosave, no el_wrote_live);
 *  6. move the post to the requested status (wp_update_post), so publish
 *     hooks see the finished content;
 *  7. re-resolve and answer with the document's final source and base_hash.
 * A failure after step 4 deletes the new post (wp_delete_post, force) and
 * rethrows, so nothing is left saved.
 *
 * base_hash, target and draft have no effect: a new document has no prior
 * state to compare, no live copy to protect and no draft (WORKPLAN
 * disagreement 7). verify, drop_unknown and force pass through to the Writer.
 *
 * @package WPOS\ElementorEngine\Ops
 */

namespace WPOS\ElementorEngine\Ops;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\Document\BaseHash;
use WPOS\ElementorEngine\Document\DocumentResolver;
use WPOS\ElementorEngine\Driver\V3\Nesting;
use WPOS\ElementorEngine\Driver\V3\Tree;
use WPOS\ElementorEngine\Driver\V3\Writer;
use WPOS\ElementorEngine\EngineError;
use WPOS\ElementorEngine\Result;
use WPOS\ElementorEngine\Verify;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Create
{
    /** el_create type → WordPress post type (library CPT: includes/template-library/sources/local.php Source_Local::CPT, Elementor 3.0-4.3.5). */
    public const POST_TYPES = ['page' => 'page', 'post' => 'post', 'template' => 'elementor_library'];

    /** el_create type → Elementor document type (core/documents-manager.php register_types 'wp-post'/'wp-page', Elementor 3.0-4.3.5). */
    public const DOC_TYPES = ['page' => 'wp-page', 'post' => 'wp-post'];

    /** Library template type when type=template omits template_type (Source_Local::on_save_post saves 'page', includes/template-library/sources/local.php:1215, Elementor 4.3.5). */
    public const DEFAULT_TEMPLATE_TYPE = 'page';

    /** Statuses that need the type's publish_posts capability (wp-includes/post.php, WordPress 6.x). */
    public const PUBLISHING_STATUSES = ['publish', 'private'];

    /** The status the post is inserted with; the requested status is applied after the content (step 6). */
    public const INSERT_STATUS = 'draft';

    /**
     * Page-settings keys that el_create carries as its own fields. Elementor's page settings manager turns
     * them into post fields (core/settings/page/manager.php ajax_before_save_settings, Elementor 3.0-4.3.5),
     * which would bypass the status and capability rules here. Allowed only when equal to the field.
     */
    public const FIELD_KEYS = ['post_status' => 'status', 'post_title' => 'title', 'template' => 'template'];

    /**
     * Only mints ids and maps refs (step 2): the ported backend with no nesting
     * check, so every validation runs in the Writer, in its order (unknown
     * types before nesting, 02 §3.2).
     */
    private readonly Tree $tree;

    public function __construct(
        private readonly DocumentResolver $documents = new DocumentResolver(),
        private readonly Writer $writer = new Writer(),
        ?Tree $tree = null,
        private readonly BaseHash $hash = new BaseHash(),
        private readonly Verify $verifier = new Verify(),
    ) {
        $this->tree = $tree ?? new Tree(new Nesting(), Tree::BACKEND_PORTED, null, static function (?array $parent, array $child): void {
        });
    }

    /**
     * @param array<string,mixed> $input validated el_create input
     * @return array<string,mixed> write_result (post_id of the new document)
     * @throws EngineError el_forbidden (edit_posts / publish_posts for the type), validation errors of the Writer
     *
     * @see spec/elementor-engine/03-operations.md §1
     */
    public function create(array $input, WriteOptions $opts): array
    {
        $plan = self::plan($input);
        $writeOpts = self::writerOptions($opts);

        $this->authorize($plan);
        $class = $this->documentClass($plan);
        if ($plan['template'] !== null) {
            $this->checkTemplate($plan, $class);
        }

        $prepared = $this->prepare($plan, $writeOpts);

        if ($opts->dryRun) {
            $source = DocumentResolver::sourceKind($plan['status'], 'auto', false);
            return self::dryRunResult(
                $source,
                $this->hash->compute($source, $plan['status'], $prepared['tree'], $plan['settings'] ?? []),
                $prepared['refs'],
                $prepared['warnings'],
            );
        }

        $postId = $this->insert($plan);
        try {
            $written = $this->fill($postId, $plan, $prepared, $writeOpts);
            $this->applyStatus($postId, $plan['status']);

            $doc = $this->documents->resolve($postId, DocumentResolver::INTENT_WRITE);
        } catch (\Throwable $e) {
            $this->rollback($postId);
            if ($e instanceof EngineError) {
                throw $e;
            }
            throw new EngineError(ErrorCodes::EL_INTERNAL, ['exception' => get_class($e)], null, $e);
        }

        // The post is created; verification never fails a saved write (04 §6), so it runs
        // after the rollback scope and a failure only leaves verify null.
        $verify = $written['verify'] ?? null;
        if ($verify === null && $writeOpts->verify) {
            try {
                $verify = $this->verifier->verify($doc);
                $written['warnings'] = array_merge($written['warnings'] ?? [], $this->verifier->warnings($verify));
            } catch (EngineError $e) {
                $verify = null;
            }
        }

        return self::finalResult($written, $postId, $doc->source, $this->documents->baseHash($doc), $verify, $doc->editUrl, self::runId());
    }

    // ------------------------------------------------------------------
    // Pure helpers (unit-tested without WordPress)
    // ------------------------------------------------------------------

    /**
     * The validated input → what to create.
     *
     * @param array<string,mixed> $input
     * @return array{type:string,post_type:string,doc_type:string,template_type:?string,status:string,title:string,template:?string,elements:list<array<string,mixed>>,settings:?array<string,mixed>}
     * @throws EngineError el_invalid_input
     */
    public static function plan(array $input): array
    {
        $type = (string) ($input['type'] ?? 'page');
        if (!isset(self::POST_TYPES[$type])) {
            throw EngineError::invalidInput("type must be page, post or template, not \"{$type}\"", ['path' => 'type']);
        }
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            throw EngineError::invalidInput('title must not be blank', ['path' => 'title']);
        }
        if (array_key_exists('template_type', $input) && $type !== 'template') {
            throw EngineError::invalidInput('template_type is only for type=template', ['path' => 'template_type']);
        }
        $templateType = $type === 'template' ? (string) ($input['template_type'] ?? self::DEFAULT_TEMPLATE_TYPE) : null;

        $template = isset($input['template']) ? trim((string) $input['template']) : null;
        if ($template === '') {
            throw EngineError::invalidInput('template must not be blank', ['path' => 'template']);
        }

        $settings = null;
        if (array_key_exists('settings', $input)) {
            $settings = self::cleanSettings((array) $input['settings']);
            $fields = ['status' => null, 'title' => $title, 'template' => $template];
            foreach (self::FIELD_KEYS as $key => $field) {
                if (!array_key_exists($key, $settings)) {
                    continue;
                }
                if ($fields[$field] === null || $settings[$key] !== $fields[$field]) {
                    throw EngineError::invalidInput("settings.{$key} is not allowed here; use the {$field} field", ['path' => 'settings.' . $key]);
                }
                unset($settings[$key]);
            }
            // The other post-field special settings Document::save() would apply to the post (the
            // writer refuses them too; refused here so a dry run answers the same, Writer::POST_FIELD_KEYS).
            foreach (Writer::POST_FIELD_KEYS as $key) {
                if (array_key_exists($key, $settings)) {
                    throw EngineError::invalidInput("settings.{$key} is one of Elementor's special settings, a post field rather than a page setting", ['path' => 'settings.' . $key]);
                }
            }
            if ($settings === []) {
                $settings = null;
            }
        }

        $elements = $input['elements'] ?? [];

        return [
            'type' => $type,
            'post_type' => self::POST_TYPES[$type],
            'doc_type' => $templateType ?? self::DOC_TYPES[$type],
            'template_type' => $templateType,
            'status' => (string) ($input['status'] ?? 'draft'),
            'title' => $title,
            'template' => $template,
            'elements' => is_array($elements) ? array_values($elements) : [],
            'settings' => $settings,
        ];
    }

    /**
     * Page settings for a new document: a null value deletes a key (02 §3.5), and a new
     * document has no keys to delete, so nulls are dropped.
     *
     * @param array<string,mixed> $settings
     * @return array<string,mixed>
     */
    public static function cleanSettings(array $settings): array
    {
        return array_filter($settings, static fn ($v): bool => $v !== null);
    }

    /**
     * The capabilities a create needs, from the post type's capability names
     * (get_post_type_object()->cap, wp-includes/post.php, WordPress 6.x).
     *
     * @return list<string>
     */
    public static function requiredCapabilities(string $status, string $createCap, string $publishCap): array
    {
        $caps = [$createCap];
        if (in_array($status, self::PUBLISHING_STATUSES, true) && $publishCap !== $createCap) {
            $caps[] = $publishCap;
        }
        return $caps;
    }

    /**
     * Whether a page template may be used: "default" always, else one of the
     * templates WordPress offers for the post type (keys of
     * WP_Theme::get_page_templates(), which Elementor extends with
     * elementor_canvas / elementor_header_footer / elementor_theme,
     * modules/page-templates/module.php add_page_templates, Elementor 2.0-4.3.5).
     *
     * @param array<string,string> $available
     */
    public static function templateAllowed(string $template, array $available): bool
    {
        return $template === 'default' || array_key_exists($template, $available);
    }

    /**
     * The options the Writer gets: no base_hash, target auto and no draft
     * decision (a new document has none of these states); dry_run off (the
     * dry run stops before the Writer); verify, drop_unknown and force kept.
     */
    public static function writerOptions(WriteOptions $opts): WriteOptions
    {
        return new WriteOptions(null, WriteOptions::TARGET_AUTO, null, false, $opts->verify, $opts->dropUnknown, $opts->force);
    }

    /**
     * The el_create result: the Writer's ops, refs and warnings with the
     * document's final source and base_hash (the status changed after the
     * Writer saved). Always `saved`: a document was created.
     *
     * @param array<string,mixed> $written a Result::write() array, or [] when nothing was written
     * @param array<string,mixed>|null $verify
     * @return array<string,mixed>
     */
    public static function finalResult(array $written, int $postId, string $source, string $baseHash, ?array $verify, ?string $editUrl, ?string $runId): array
    {
        $undo = $written['undo']['run_id'] ?? $runId;
        return Result::write(
            'saved',
            $postId,
            $source,
            $baseHash,
            $written['ops'] ?? [],
            $written['refs'] ?? [],
            $written['warnings'] ?? [],
            is_string($undo) ? $undo : null,
            $verify,
            $editUrl ?? (isset($written['edit_url']) ? (string) $written['edit_url'] : null),
        );
    }

    /**
     * The dry-run result. Nothing is inserted, so there is no post_id: the
     * write_result contract requires one, and this shape omits it (reported to
     * the coordinator). source and base_hash are what the document would have
     * right after creation; refs map to the ids that would be minted.
     *
     * @param array<string,string> $refs
     * @param list<array<string,mixed>> $warnings
     * @return array<string,mixed>
     */
    public static function dryRunResult(string $source, string $baseHash, array $refs, array $warnings): array
    {
        // Built by Result::write (same keys, order and warning dedupe) with a stand-in id, then post_id removed.
        $shape = Result::write('dry_run', 1, $source, $baseHash, [], $refs, $warnings);
        unset($shape['post_id']);
        return $shape;
    }

    // ------------------------------------------------------------------
    // WordPress / Elementor
    // ------------------------------------------------------------------

    /**
     * @param array<string,mixed> $plan
     * @throws EngineError el_invalid_input (post type not enabled for Elementor), el_forbidden
     */
    private function authorize(array $plan): void
    {
        $postType = (string) $plan['post_type'];
        $pto = get_post_type_object($postType);
        if (!$pto instanceof \WP_Post_Type) {
            throw EngineError::invalidInput("post type {$postType} is not registered on this site", ['path' => 'type']);
        }
        // Elementor support per post type: add_post_type_support( $cpt, 'elementor' ) from the elementor_cpt_support
        // option, and for the library CPT (includes/plugin.php, includes/template-library/sources/local.php, Elementor 3.0-4.3.5).
        if (!post_type_supports($postType, 'elementor')) {
            throw EngineError::invalidInput("post type {$postType} is not enabled for Elementor (Elementor > Settings > Post Types)", ['path' => 'type']);
        }
        foreach (self::requiredCapabilities((string) $plan['status'], (string) $pto->cap->create_posts, (string) $pto->cap->publish_posts) as $cap) {
            if (!current_user_can($cap)) {
                throw $this->forbidden($plan, $cap);
            }
        }
        // After the WordPress capabilities, so a missing one is named: User::is_current_user_can_edit_post_type
        // adds Elementor's role exclusion list (includes/user.php:173-189, Elementor 4.3.5; same since 1.x).
        // Document::save refuses silently without it (core/base/document.php:838, 4.3.5).
        if (method_exists('\Elementor\User', 'is_current_user_can_edit_post_type')
            && !\Elementor\User::is_current_user_can_edit_post_type($postType)) {
            throw $this->forbidden($plan, 'edit_with_elementor');
        }
    }

    /** @param array<string,mixed> $plan */
    private function forbidden(array $plan, string $capability): EngineError
    {
        return new EngineError(
            ErrorCodes::EL_FORBIDDEN,
            ['post_type' => $plan['post_type'], 'status' => $plan['status'], 'capability' => $capability],
            'The acting user may not create a {post_type} with status {status} (needs {capability}).'
        );
    }

    /**
     * The Elementor document class of the plan's type.
     *
     * @param array<string,mixed> $plan
     * @return class-string
     * @throws EngineError el_invalid_input when the type is not registered (e.g. container templates with containers off)
     */
    private function documentClass(array $plan): string
    {
        // Documents_Manager::get_document_type( $type, false ) (core/documents-manager.php:304, Elementor 2.0-4.3.5);
        // the library 'container' type registers only with the container experiment on (modules/library/module.php:56, 4.3.5).
        $class = \Elementor\Plugin::$instance->documents->get_document_type((string) $plan['doc_type'], false);
        if (!is_string($class) || $class === '' || !class_exists($class)) {
            $what = $plan['template_type'] !== null ? "template_type {$plan['template_type']}" : "document type {$plan['doc_type']}";
            throw EngineError::invalidInput("{$what} is not available on this site", ['path' => $plan['template_type'] !== null ? 'template_type' : 'type']);
        }
        return $class;
    }

    /**
     * Refuse a page template WordPress would silently replace with "default"
     * (wp_insert_post without $wp_error, wp-includes/post.php, WordPress 6.x).
     *
     * @param array<string,mixed> $plan
     * @param class-string $class
     */
    private function checkTemplate(array $plan, string $class): void
    {
        // Document property support_wp_page_templates (core/document-types/page-base.php:31,
        // modules/library/documents/page.php:34, Elementor 4.3.5): sections and containers have none.
        if (!$class::get_property('support_wp_page_templates')) {
            throw EngineError::invalidInput("template is not supported by {$plan['doc_type']} documents", ['path' => 'template']);
        }
        $available = wp_get_theme()->get_page_templates(null, (string) $plan['post_type']);
        $available = is_array($available) ? $available : [];
        if (!self::templateAllowed((string) $plan['template'], $available)) {
            $names = array_merge(['default'], array_map('strval', array_keys($available)));
            throw EngineError::invalidInput("template \"{$plan['template']}\" is not available; use one of: " . implode(', ', $names), ['path' => 'template']);
        }
    }

    /**
     * Ids minted, refs mapped and the tree validated before anything is inserted.
     *
     * @param array<string,mixed> $plan
     * @return array{tree:list<array<string,mixed>>,refs:array<string,string>,warnings:list<array<string,mixed>>}
     */
    private function prepare(array $plan, WriteOptions $writeOpts): array
    {
        if ($plan['elements'] === []) {
            return ['tree' => [], 'refs' => [], 'warnings' => []];
        }
        $inserted = $this->tree->insert([], $plan['elements'], new Placement(true, null, 'last'));
        $checked = $this->writer->validate([], $inserted['tree'], $writeOpts);

        return ['tree' => $inserted['tree'], 'refs' => $inserted['refs'], 'warnings' => $checked['warnings']];
    }

    /**
     * Step 4: the post, as a draft, through Elementor's own document factory.
     *
     * @param array<string,mixed> $plan
     */
    private function insert(array $plan): int
    {
        // wp_insert_post() unslashes its input (wp-includes/post.php, WordPress 6.x) and
        // Documents_Manager::create passes $post_data through unchanged, so slash it here.
        $postData = [
            'post_title' => wp_slash($plan['title']),
            'post_status' => self::INSERT_STATUS,
            'post_type' => $plan['post_type'],
        ];
        if ($plan['template'] !== null) {
            $postData['page_template'] = wp_slash($plan['template']);
        }
        try {
            // Documents_Manager::create( $type, $post_data ): wp_insert_post with meta _elementor_edit_mode builder
            // and _elementor_template_type, then Document::save( [] ) (template type, library taxonomy, version)
            // (core/documents-manager.php:376-429, Elementor 4.3.5; same since 2.0).
            $document = \Elementor\Plugin::$instance->documents->create((string) $plan['doc_type'], $postData);
        } catch (\Throwable $e) {
            throw new EngineError(ErrorCodes::EL_INTERNAL, ['exception' => get_class($e), 'step' => 'insert'], null, $e);
        }
        if (is_wp_error($document) || !is_object($document)) {
            throw new EngineError(ErrorCodes::EL_INTERNAL, ['step' => 'insert', 'reason' => is_wp_error($document) ? $document->get_error_message() : 'no document']);
        }
        // Document::get_main_id() (core/base/document.php, Elementor 2.0-4.3.5).
        $postId = (int) $document->get_main_id();
        if ($postId <= 0) {
            throw new EngineError(ErrorCodes::EL_INTERNAL, ['step' => 'insert', 'reason' => 'no post id']);
        }
        return $postId;
    }

    /**
     * Step 5: elements and settings through the Writer, on the new draft.
     *
     * @param array<string,mixed> $plan
     * @param array{tree:list<array<string,mixed>>,refs:array<string,string>,warnings:list<array<string,mixed>>} $prepared
     * @return array<string,mixed> the Writer's result, or [] when there was nothing to write
     */
    private function fill(int $postId, array $plan, array $prepared, WriteOptions $writeOpts): array
    {
        if ($prepared['tree'] === [] && $plan['settings'] === null) {
            return [];
        }
        $doc = $this->documents->resolve($postId, DocumentResolver::INTENT_WRITE);
        $tree = $prepared['tree'];
        $refs = $prepared['refs'];
        $settings = $plan['settings'];

        return $this->writer->write($doc, $writeOpts, static function (array $current, array $currentSettings) use ($tree, $refs, $settings): array {
            return [
                'tree' => $tree,
                'settings' => $settings === null ? null : array_merge($currentSettings, $settings),
                'ops' => [],
                'refs' => $refs,
                'warnings' => [],
                'changed' => true,
            ];
        });
    }

    /** Step 6: the requested status, after the content is in place. */
    private function applyStatus(int $postId, string $status): void
    {
        if ($status === self::INSERT_STATUS) {
            return;
        }
        $updated = wp_update_post(['ID' => $postId, 'post_status' => $status], true);
        if (is_wp_error($updated)) {
            throw new EngineError(ErrorCodes::EL_INTERNAL, ['step' => 'status', 'reason' => $updated->get_error_message()]);
        }
    }

    private function rollback(int $postId): void
    {
        try {
            wp_delete_post($postId, true);
        } catch (\Throwable $e) {
            // The original failure is what the caller needs; a failed cleanup must not hide it.
        }
    }

    /** The undo run this request records into (P0-5 UndoRecorder), for results that did not go through the Writer. */
    private static function runId(): ?string
    {
        return class_exists('\WPOS\Undo\UndoRecorder') ? \WPOS\Undo\UndoRecorder::currentRunId() : null;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
