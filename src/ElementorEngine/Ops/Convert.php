<?php
/**
 * el_apply {op: convert, from: content} (03 §2): turn a non-Elementor post
 * into an Elementor document, carrying its HTML into one text-editor widget
 * inside a container (or section + column when containers are off). Must be
 * the first op (OpParser enforces that).
 *
 * The layout is Elementor's own conversion (Document::convert_to_elementor,
 * get_container_elements_data / get_sections_elements_data, Elementor 4.3.5
 * core/base/document.php:111-140, :1182-1223) with two differences the spec
 * asks for: the HTML always goes into a text-editor widget (Elementor uses a
 * shortcode widget for a post that is exactly one shortcode; text-editor
 * runs shortcodes too), and ids are minted by the engine (01 §2) instead of
 * Utils::generate_random_string. An empty post converts to an empty tree, as
 * in Elementor.
 *
 * A post that still stores an earlier Elementor layout (`_elementor_data`, e.g.
 * one switched back to the WordPress editor) is to resume that layout instead,
 * as Elementor does: Document::get_elements_data converts only when the
 * document has no elements (Elementor 4.3.5 core/base/document.php:1139-1167),
 * and the editor marks the post built with Elementor on open
 * (core/editor/editor.php:112). The resumed nodes keep their ids (03 §2). The
 * resumed tree equals the stored one; the writer still saves it because it
 * counts the conversion of a non-Elementor post as a change
 * (Writer::lockedOn `$changed`, `|| !$fresh->isElementor`).
 *
 * @package WPOS\ElementorEngine\Ops
 */

namespace WPOS\ElementorEngine\Ops;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Document\DocumentRef;
use WPOS\ElementorEngine\Document\DocumentResolver;
use WPOS\ElementorEngine\Driver\V3\Tree;

final class Convert
{
    /** Elementor's _elementor_edit_mode value for a built document (core/base/document.php set_is_built_with_elementor, Elementor 3.0-4.3.5). */
    public const BUILDER = 'builder';

    /**
     * Whether convert resumes a stored earlier layout by default (see the class
     * doc). The `$resume` constructor flag stays as a unit seam.
     */
    public const RESUME = true;

    /**
     * @param \Closure|null $content test seam: fn(int $postId): string, the post's content; default get_post()->post_content
     * @param \Closure|null $stored test seam: fn(DocumentRef $doc): list<array>, the layout the post still stores;
     *        default DocumentResolver::elements, or none when only $content is given (a unit seam without WordPress)
     * @param bool $resume resume a stored earlier layout instead of building from content (default RESUME)
     */
    public function __construct(
        private readonly Tree $tree = new Tree(),
        private readonly ?\Closure $content = null,
        private readonly ?\Closure $stored = null,
        private readonly bool $resume = self::RESUME,
    ) {
    }

    /**
     * The initial tree for a post being converted (not saved here): the
     * layout built from its content (contentTree()); with $resume, the layout
     * the post still stores when it holds one (as Elementor does).
     *
     * @return list<array<string,mixed>>
     *
     * @see spec/elementor-engine/03-operations.md §2 (convert)
     */
    public function treeFromContent(DocumentRef $doc, bool $containers): array
    {
        self::expectDraft($doc->postId);
        if (!$this->resume) {
            return $this->contentTree($doc, $containers);
        }
        $stored = $this->storedLayout($doc);
        return $stored !== [] ? $stored : $this->contentTree($doc, $containers);
    }

    /**
     * The layout an earlier Elementor session left on the post, or [] when
     * there is none. Read as Elementor's editor reads a document
     * (Document::get_elements_data( STATUS_DRAFT ), Elementor 4.3.5
     * core/base/document.php:1139-1167): the acting user's live draft when it
     * has elements, else the main post (DocumentResolver::elements).
     *
     * @return list<array<string,mixed>>
     */
    public function storedLayout(DocumentRef $doc): array
    {
        if ($this->stored !== null) {
            return array_values(($this->stored)($doc));
        }
        if ($this->content !== null) {
            return [];
        }
        return (new DocumentResolver())->elements($doc);
    }

    /**
     * The tree built from the post's content (layout()), with engine-minted ids.
     *
     * @return list<array<string,mixed>>
     */
    public function contentTree(DocumentRef $doc, bool $containers): array
    {
        $html = $this->content !== null ? (string) ($this->content)($doc->postId) : self::postContent($doc->postId);
        $taken = [];
        $mint = function () use (&$taken): string {
            $id = $this->tree->mintId($taken);
            $taken[] = $id;
            return $id;
        };
        return self::layout($html, $containers, $mint);
    }

    /** Mark the post as built with Elementor (_elementor_edit_mode builder) before its first save. */
    public function markElementor(int $postId): void
    {
        if (class_exists('\Elementor\Plugin') && isset(\Elementor\Plugin::$instance->documents)) {
            // Documents_Manager::get( $post_id, false ) and Document::set_is_built_with_elementor( true ),
            // which writes _elementor_edit_mode = builder (Elementor 4.3.5 core/documents-manager.php,
            // core/base/document.php set_is_built_with_elementor; Elementor 3.0+).
            $document = \Elementor\Plugin::$instance->documents->get($postId, false);
            if (is_object($document) && method_exists($document, 'set_is_built_with_elementor')) {
                $document->set_is_built_with_elementor(true);
                return;
            }
        }
        // The same meta Elementor writes (never _elementor_data).
        update_post_meta($postId, DocumentResolver::EDIT_MODE_META, self::BUILDER);
    }

    /**
     * The converted tree for $html: [] when the content is empty, else one
     * container (or section > column) holding one text-editor widget whose
     * `editor` is the content as stored. Pure.
     *
     * @param callable(): string $mint a fresh element id per call
     * @return list<array<string,mixed>>
     */
    public static function layout(string $html, bool $containers, callable $mint): array
    {
        // Document::convert_to_elementor returns [] for empty post_content (Elementor 4.3.5
        // core/base/document.php:1185-1187); whitespace-only content renders nothing either.
        if (trim($html) === '') {
            return [];
        }
        $wrapperId = $mint();
        $columnId = $containers ? null : $mint();
        $widget = [
            'id' => $mint(),
            'elType' => 'widget',
            'widgetType' => 'text-editor',
            // text-editor keeps its HTML in `editor` (Elementor 4.3.5 core/base/document.php:1204-1207).
            'settings' => ['editor' => $html],
            'elements' => [],
        ];
        if ($containers) {
            // get_container_elements_data (Elementor 4.3.5 core/base/document.php:111-119).
            return [[
                'id' => $wrapperId,
                'elType' => 'container',
                'settings' => [],
                'elements' => [$widget],
                'isInner' => false,
            ]];
        }
        // get_sections_elements_data (Elementor 4.3.5 core/base/document.php:126-140); a full-width column.
        return [[
            'id' => $wrapperId,
            'elType' => 'section',
            'settings' => [],
            'elements' => [[
                'id' => (string) $columnId,
                'elType' => 'column',
                'settings' => ['_column_size' => 100],
                'elements' => [$widget],
                'isInner' => false,
            ]],
            'isInner' => false,
        ]];
    }

    /**
     * Whether new layouts use containers: Elementor's `container` experiment
     * (Elementor 3.6+), asked as Document::convert_to_elementor asks it
     * (Elementor 4.3.5 core/base/document.php:1220).
     */
    public static function containersActive(): bool
    {
        if (!class_exists('\Elementor\Plugin') || !isset(\Elementor\Plugin::$instance)) {
            return false;
        }
        $experiments = \Elementor\Plugin::$instance->experiments ?? null;
        return is_object($experiments) && method_exists($experiments, 'is_feature_active')
            && (bool) $experiments->is_feature_active('container');
    }

    /**
     * Tell the WPOS undo ledger that $postId is being converted (UndoRecorder::expectElementorDraft;
     * a no-op outside an undo run and where the ledger is not loaded). A published or private
     * post is converted in the acting user's draft and stays a non-Elementor post until
     * el_publish, so without this the ledger does not see the draft Elementor creates
     * (Document::get_autosave( 0, true ) -> wp_create_post_autosave, core/base/document.php:611-643,
     * Elementor 4.3.5) and a restore of the run would leave it behind.
     */
    private static function expectDraft(int $postId): void
    {
        $recorder = '\WPOS\Undo\UndoRecorder';
        if ($postId > 0 && class_exists($recorder) && method_exists($recorder, 'expectElementorDraft')) {
            $recorder::expectElementorDraft($postId);
        }
    }

    private static function postContent(int $postId): string
    {
        $post = get_post($postId);
        return $post instanceof \WP_Post ? (string) $post->post_content : '';
    }
}
