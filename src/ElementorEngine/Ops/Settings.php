<?php
/**
 * el_settings (02 §3.5, 03 §1): patch document settings on the draft
 * target: page settings (null deletes; the engine merges and saves the whole
 * object, Elementor's save_settings replaces), post title and page template.
 * Exceptions from Elementor's settings manager become el_ability_error.
 *
 * How the three parts land (Elementor 4.3.5):
 *  - page settings: the merged object is handed to Writer::write as the
 *    mutate result's `settings`; the writer saves it with
 *    `$target->save( [ 'settings' => $merged ] )` on the write target (the
 *    autosave for publish/private, 02 §3.5 step 5).
 *  - title and template ride in the same array as Elementor's own "special
 *    settings" `post_title` and `template` (core/settings/page/manager.php
 *    get_special_settings_names, Elementor 1.6-4.3.5). Document::save()
 *    passes them to the page settings manager's ajax_before_save_settings(),
 *    which writes post_title with wp_update_post() and `_wp_page_template`
 *    with update_metadata() on the post being saved (the autosave for a
 *    draft), then strips them before saving `_elementor_page_settings`.
 *    That is the editor's own path, so the draft carries the new title and
 *    template and live is untouched until el_publish.
 *  - Open spec point (reported to the coordinator): 04 §3 has el_publish
 *    carry only the draft's post title, so a draft template reaches live
 *    only once el_publish also sends the draft's `_wp_page_template` as the
 *    special setting `template`.
 *  - popup (triggers and timing of an Elementor Pro popup, PopupDisplay): Pro
 *    keeps them in their own meta on the main post, no draft, saved through
 *    Pro's popup document (save_display_settings_data, the call Pro's editor
 *    ajax makes). They are written after the page-settings part, under the
 *    same document mutex, once that part passed every check (locks, base_hash,
 *    draft state); a refusal of either part saves neither. On a publish/private
 *    popup the write carries el_wrote_live (key popup): it is live at once, and
 *    el_publish / el_discard do not touch it.
 *  - Title and template are compared against the post the writer saves on,
 *    read inside the writer's callback (under the mutex): the stale
 *    autosave for draft "adopt", see writeTargetId().
 *
 * @package WPOS\ElementorEngine\Ops
 */

namespace WPOS\ElementorEngine\Ops;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Concurrency\Mutex;
use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\Document\BaseHash;
use WPOS\ElementorEngine\Document\DocumentRef;
use WPOS\ElementorEngine\Document\DocumentResolver;
use WPOS\ElementorEngine\Driver\V3\Writer;
use WPOS\ElementorEngine\EngineError;
use WPOS\ElementorEngine\Result;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Settings
{
    /** The op name of the row el_settings reports for settings, title and template in write_result.ops. */
    public const OP = 'settings';

    /** The op name of the row for `popup` (triggers and timing). */
    public const OP_POPUP = 'popup';

    /**
     * Elementor's page "special settings": not stored in _elementor_page_settings
     * but applied to the post by ajax_before_save_settings()
     * (core/settings/page/manager.php get_special_settings_names, Elementor 4.3.5).
     */
    public const SPECIAL_KEYS = [
        'id', 'post_title', 'post_status', 'template', 'post_excerpt',
        'post_featured_image', 'menu_order', 'comment_status',
    ];

    /**
     * Setting maps keyed by setting name (`__globals__` binds a control to a kit
     * global, `__dynamic__` to a dynamic tag; core/base/document.php and
     * includes/base/controls-stack.php, Elementor 3.0-4.3.5). A patch merges
     * them key by key.
     */
    public const KEYED_MAPS = ['__globals__', '__dynamic__'];

    /** WordPress's page-template meta, read and written by Elementor's page settings manager (Elementor 4.3.5). */
    private const TEMPLATE_META = '_wp_page_template';

    public function __construct(
        private readonly Writer $writer = new Writer(),
        private readonly DocumentResolver $documents = new DocumentResolver(),
        private readonly PopupDisplay $popups = new PopupDisplay(),
        private readonly Mutex $mutex = new Mutex(),
    ) {
    }

    /**
     * @param array<string,mixed>|null $settings
     * @param array<string,mixed>|null $popup el_settings `popup` (PopupDisplay), popup documents only
     * @return array<string,mixed> write_result
     *
     * @see spec/elementor-engine/02-drivers.md §3.5
     * @see spec/elementor-engine/03-operations.md §4.2
     */
    public function patch(DocumentRef $doc, ?array $settings, ?string $title, ?string $template, WriteOptions $opts, ?array $popup = null): array
    {
        self::checkPatch($settings, $title, $template, $popup);
        if ($template !== null) {
            $this->checkTemplate($doc, $template);
        }
        if (PopupDisplay::isPopup($doc)) {
            PopupDisplay::refuseStraySettings($settings);
        }
        if ($popup === null) {
            return $this->patchPage($doc, $settings, $title, $template, $opts);
        }

        // Before anything is saved: a popup document Pro loaded, and a patch its registry accepts.
        $document = $this->popups->document($doc);
        $registry = $this->popups->registry($document);
        PopupDisplay::merge($this->popups->stored($document), $popup, $registry);
        $pagePart = $settings !== null || $title !== null || $template !== null;

        return $this->mutex->withLock($doc->postId, function () use ($doc, $settings, $title, $template, $opts, $popup, $document, $registry, $pagePart): array {
            // The page part runs every check of a write (and saves when it has something to save);
            // with only popup it is a noop that still refuses on locks, base_hash and draft state.
            $result = $this->patchPage($doc, $settings, $title, $template, $opts);
            $ops = $pagePart ? (array) ($result['ops'] ?? []) : [];

            $stored = $this->popups->stored($document);
            $merged = PopupDisplay::merge($stored, $popup, $registry);
            $changed = !PopupDisplay::same($stored, $merged);
            $outcome = $changed ? ($opts->dryRun ? 'dry_run' : 'saved') : 'noop';
            if ($changed && !$opts->dryRun) {
                $this->popups->save($document, $merged);
                if (in_array($doc->status, ['publish', 'private'], true)) {
                    $result['warnings'][] = Result::warning(ErrorCodes::EL_WROTE_LIVE, [], count($ops), null, self::OP_POPUP);
                }
            }
            $ops[] = Result::op(count($ops), self::OP_POPUP, $outcome, 'v3');
            $result['ops'] = $ops;
            $result['outcome'] = Result::outcomeOf($ops);
            $result['warnings'] = Result::dedupe($result['warnings'] ?? []);

            return $result;
        });
    }

    /**
     * Settings, title and template through the writer (02 §3.5).
     *
     * @param array<string,mixed>|null $settings
     * @return array<string,mixed> write_result
     */
    private function patchPage(DocumentRef $doc, ?array $settings, ?string $title, ?string $template, WriteOptions $opts): array
    {
        $dryRun = $opts->dryRun;

        // The title and template baselines are read inside the callback, so
        // under the writer's per-document mutex (04 §8), and from the post the
        // writer saves on: the stale autosave for draft "adopt", which
        // $doc->targetId (the main post while the draft is stale) is not.
        $mutate = function (array $tree, array $pageSettings, ?DocumentRef $target = null) use ($doc, $opts, $settings, $title, $template, $dryRun): array {
            $targetId = $target !== null
                ? ($opts->live() ? $target->postId : $target->targetId)
                : self::writeTargetId($this->documents->resolve($doc->postId, DocumentResolver::INTENT_WRITE, 'auto', !$doc->isElementor), $opts);

            return self::plan(
                $tree,
                $pageSettings,
                $settings,
                $title,
                $template,
                $this->currentTitle($targetId, $doc->title),
                $this->currentTemplate($targetId),
                $this->carriedTemplate($doc->postId, $targetId),
                $targetId,
                $dryRun
            );
        };

        // The writer keeps a draft save off the live template (Writer::liveTemplateGuarded()).
        try {
            return $this->writer->write($doc, $opts, $mutate);
        } catch (EngineError $e) {
            // A writer that wraps Elementor's exception keeps it as previous.
            $previous = $e->getPrevious();
            if ($e->errorCode() === ErrorCodes::EL_INTERNAL && !$e->isNotImplemented() && $previous !== null) {
                $mapped = self::elementorError($previous);
                if ($mapped !== null) {
                    throw $mapped;
                }
            }
            throw $e;
        } catch (\Exception $e) {
            $mapped = self::elementorError($e);
            if ($mapped !== null) {
                throw $mapped;
            }
            throw $e;
        }
    }

    // ------------------------------------------------------------------
    // Pure helpers (unit-tested without WordPress)
    // ------------------------------------------------------------------

    /**
     * Refuse what el_settings cannot write safely, before anything runs.
     *
     * Elementor's special settings may not be passed inside `settings`:
     * `post_title` and `template` have their own fields, `post_status` is
     * el_publish's job, and the others (`post_featured_image`, `post_excerpt`,
     * `menu_order`, `comment_status`, `id`) are post fields, not page settings;
     * `post_featured_image` would even bypass the draft: set_post_thumbnail()
     * on an autosave id goes through update_post_meta, which WordPress
     * redirects to the parent post (03 §4.4.3).
     *
     * @param array<string,mixed>|null $settings
     * @throws EngineError el_invalid_input
     */
    public static function checkPatch(?array $settings, ?string $title, ?string $template, ?array $popup = null): void
    {
        if ($settings === null && $title === null && $template === null && $popup === null) {
            throw EngineError::invalidInput('pass at least one of settings, title, template, popup');
        }
        if ($popup !== null) {
            PopupDisplay::checkShape($popup);
        }
        if ($settings === []) {
            throw EngineError::invalidInput('settings must name at least one key');
        }
        if ($title !== null && trim($title) === '') {
            // Elementor ignores an empty post_title (ajax_before_save_settings, Elementor 4.3.5).
            throw EngineError::invalidInput('title must not be empty');
        }
        if ($template !== null && trim($template) === '') {
            throw EngineError::invalidInput('template must not be empty');
        }
        foreach ((array) $settings as $key => $value) {
            $key = (string) $key;
            if (in_array($key, self::SPECIAL_KEYS, true)) {
                $where = match ($key) {
                    'post_title' => 'use the title field',
                    'template' => 'use the template field',
                    'post_status' => 'use el_publish',
                    default => 'el_settings does not write it',
                };
                throw EngineError::invalidInput("settings.{$key} is a post field, not a page setting ({$where})", ['key' => $key]);
            }
            if (in_array($key, self::KEYED_MAPS, true) && $value !== null && !is_array($value)) {
                throw EngineError::invalidInput("settings.{$key} must be an object keyed by setting name, or null", ['key' => $key]);
            }
            if (in_array($key, self::KEYED_MAPS, true) && is_array($value) && $value !== [] && array_is_list($value)) {
                throw EngineError::invalidInput("settings.{$key} must be an object keyed by setting name, or null", ['key' => $key]);
            }
        }
    }

    /**
     * Merge a patch into the current page settings: top-level keys replace,
     * `null` deletes; `__globals__` / `__dynamic__` merge key by key (a null
     * entry deletes that binding) and disappear when emptied. Values are never
     * coerced.
     *
     * @param array<string,mixed> $current
     * @param array<string,mixed> $patch
     * @return array<string,mixed>
     */
    public static function merge(array $current, array $patch): array
    {
        $out = $current;
        foreach ($patch as $key => $value) {
            $key = (string) $key;
            if ($value === null) {
                unset($out[$key]);
                continue;
            }
            if (in_array($key, self::KEYED_MAPS, true) && is_array($value)) {
                $map = isset($out[$key]) && is_array($out[$key]) ? $out[$key] : [];
                foreach ($value as $name => $binding) {
                    if ($binding === null) {
                        unset($map[$name]);
                    } else {
                        $map[$name] = $binding;
                    }
                }
                if ($map === []) {
                    unset($out[$key]);
                } else {
                    $out[$key] = $map;
                }
                continue;
            }
            $out[$key] = $value;
        }
        return $out;
    }

    /**
     * The settings array handed to the writer: the merged page settings plus
     * Elementor's special settings for title and template. When that array
     * would otherwise be empty (the patch deleted the last key), Elementor's
     * special `id` is added: Document::save() skips an empty `settings`
     * (`! empty( $data['settings'] )`, core/base/document.php, Elementor 4.3.5),
     * which would lose the deletion, while `id` is stripped before
     * save_settings_to_db() deletes the meta (core/settings/base/manager.php
     * save_settings, core/settings/page/manager.php save_settings_to_db,
     * Elementor 4.3.5).
     *
     * @param array<string,mixed> $merged
     * @return array<string,mixed>
     */
    public static function toSave(array $merged, ?string $title, ?string $template, int $targetId): array
    {
        $out = $merged;
        if ($title !== null) {
            $out['post_title'] = $title;
        }
        if ($template !== null) {
            $out['template'] = $template;
        }
        if ($out === []) {
            $out['id'] = $targetId;
        }
        return $out;
    }

    /**
     * The mutate result for Writer::write (02 §3.5 step 4): the tree is
     * unchanged; settings carry the merge and the special settings, or null
     * when nothing changes (outcome noop).
     *
     * @param list<array<string,mixed>> $tree
     * @param array<string,mixed> $pageSettings the write target's current page settings
     * @param array<string,mixed>|null $patch
     * @param string $currentTitle the write target's post title
     * @param string $currentTemplate the write target's `_wp_page_template` ('' when unset)
     * @param string|null $carriedTemplate the main post's template when the target has no `_wp_page_template` (see carriedTemplate()):
     *                                     the effective draft template, compared against and written with every save
     * @return array{tree:list<array<string,mixed>>,settings:array<string,mixed>|null,ops:list<array<string,mixed>>,refs:array<string,string>,warnings:list<array<string,mixed>>,changed:bool}
     */
    public static function plan(
        array $tree,
        array $pageSettings,
        ?array $patch,
        ?string $title,
        ?string $template,
        string $currentTitle,
        string $currentTemplate,
        ?string $carriedTemplate,
        int $targetId,
        bool $dryRun
    ): array {
        $merged = $patch === null ? $pageSettings : self::merge($pageSettings, $patch);
        $settingsChanged = !self::sameSettings($pageSettings, $merged);
        $titleChanged = $title !== null && $title !== $currentTitle;
        $effectiveTemplate = $carriedTemplate ?? self::normaliseTemplate($currentTemplate);
        $templateChanged = $template !== null && $template !== $effectiveTemplate;
        $changed = $settingsChanged || $titleChanged || $templateChanged;

        $saveTemplate = $templateChanged ? $template : $carriedTemplate;
        $settings = $changed ? self::toSave($merged, $titleChanged ? $title : null, $saveTemplate, $targetId) : null;

        return [
            'tree' => $tree,
            'settings' => $settings,
            'ops' => [Result::op(0, self::OP, $changed ? ($dryRun ? 'dry_run' : 'saved') : 'noop', 'v3')],
            'refs' => [],
            'warnings' => [],
            'changed' => $changed,
        ];
    }

    /**
     * Same page settings, ignoring key order (stored meta has no meaningful
     * order) and the empty-object vs empty-list difference (01 §5).
     *
     * @param array<string,mixed> $a
     * @param array<string,mixed> $b
     */
    public static function sameSettings(array $a, array $b): bool
    {
        $hash = new BaseHash();
        return $hash->canonicalJson($a) === $hash->canonicalJson($b);
    }

    /**
     * The post the writer saves page settings, title and template on, given
     * the document as re-resolved under the mutex: the main post for target
     * live; the stale autosave for draft "adopt" (Writer edits it, 01 §4.3);
     * else the resolved target (the live autosave, or the main post when
     * there is none yet or the stale one is reset: Elementor then creates the
     * autosave from the main post with get_autosave( 0, true ), copying its
     * title and `_wp_page_template`; core/base/document.php:611-635 and
     * includes/db.php:357 copy_elementor_meta, Elementor 4.3.5).
     */
    public static function writeTargetId(DocumentRef $fresh, WriteOptions $opts): int
    {
        if ($opts->live()) {
            return $fresh->postId;
        }
        if ($fresh->staleDraft && $fresh->autosaveId !== null && $opts->draft === WriteOptions::DRAFT_ADOPT) {
            return $fresh->autosaveId;
        }
        return $fresh->targetId;
    }

    /** An unset template is "default" (ajax_before_save_settings, core/settings/page/manager.php, Elementor 4.3.5). */
    public static function normaliseTemplate(string $template): string
    {
        return $template === '' ? 'default' : $template;
    }

    /**
     * An exception from Elementor's settings manager as el_ability_error
     * (02 §3.5), or null when $e did not come from it. The settings managers
     * throw plain \Exception with Elementor's Exceptions codes ("Invalid post.",
     * "Access denied.", the featured-image permission; core/settings/page/manager.php
     * ajax_before_save_settings, Elementor 4.3.5), so the origin is the file
     * under core/settings/.
     */
    public static function elementorError(\Throwable $e): ?EngineError
    {
        if ($e instanceof EngineError) {
            return null;
        }
        $file = str_replace('\\', '/', $e->getFile());
        if (!str_contains($file, '/core/settings/')) {
            return null;
        }
        $message = $e->getMessage();
        return new EngineError(ErrorCodes::EL_ABILITY_ERROR, [
            'elementor_message' => $message,
            'elementor' => ['code' => $e->getCode(), 'message' => $message],
        ], null, $e);
    }

    // ------------------------------------------------------------------
    // WordPress reads
    // ------------------------------------------------------------------

    /**
     * The template must be one WordPress offers for this post: "default" or a
     * key of the theme's page templates for the post type, which include
     * Elementor's own (elementor_canvas, elementor_header_footer, elementor_theme)
     * through the theme_{post_type}_templates filter when the document supports
     * WP page templates (modules/page-templates/module.php add_page_templates,
     * Elementor 2.0-4.3.5). Elementor writes `template` only when the theme API
     * supports CPT templates (Utils::is_cpt_custom_templates_supported,
     * includes/utils.php, Elementor 4.3.5); otherwise it would be dropped silently.
     *
     * @throws EngineError el_invalid_input
     */
    private function checkTemplate(DocumentRef $doc, string $template): void
    {
        if (!function_exists('wp_get_theme')) {
            return;
        }
        $theme = wp_get_theme();
        if (!method_exists($theme, 'get_post_templates')) {
            throw EngineError::invalidInput('this site does not support page templates', ['template' => $template]);
        }
        $post = get_post($doc->postId);
        $allowed = array_merge(['default'], array_map('strval', array_keys((array) $theme->get_page_templates($post, $doc->postType))));
        $allowed = array_values(array_unique($allowed));
        if (!in_array($template, $allowed, true)) {
            throw EngineError::invalidInput("template {$template} is not available for this document", [
                'template' => $template,
                'allowed' => $allowed,
            ]);
        }
    }

    /** The title on the write target (the draft's own title when there is one). */
    private function currentTitle(int $targetId, string $fallback): string
    {
        if (!function_exists('get_post')) {
            return $fallback;
        }
        $post = get_post($targetId);
        return $post instanceof \WP_Post ? (string) $post->post_title : $fallback;
    }

    /** The template on the write target; get_metadata reads a revision's own meta. */
    private function currentTemplate(int $targetId): string
    {
        if (!function_exists('get_metadata')) {
            return '';
        }
        return (string) get_metadata('post', $targetId, self::TEMPLATE_META, true);
    }

    /**
     * When the target is an autosave without `_wp_page_template` (one
     * WordPress created rather than Elementor, whose get_autosave copies it via
     * copy_elementor_meta, includes/db.php, Elementor 4.3.5), any settings save
     * would write "default" there (ajax_before_save_settings) and publish would
     * drop the live template. Return the main post's template to carry over.
     */
    private function carriedTemplate(int $postId, int $targetId): ?string
    {
        if ($targetId === $postId || !function_exists('metadata_exists')) {
            return null;
        }
        if (metadata_exists('post', $targetId, self::TEMPLATE_META)) {
            return null;
        }
        $main = (string) get_metadata('post', $postId, self::TEMPLATE_META, true);
        return $main === '' ? null : $main;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
