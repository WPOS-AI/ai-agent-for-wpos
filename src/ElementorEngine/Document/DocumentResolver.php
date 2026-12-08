<?php
/**
 * Resolves a post id to a DocumentRef: revision/autosave → parent, the
 * acting user's draft state (live, stale, adopted), the source a read uses
 * and the target a write goes to (01 §1, §4; 03 §4.1).
 *
 * Also the single place that reads a source's elements and page settings,
 * so every reader and writer sees the same data for the same DocumentRef.
 *
 * Elements and page settings are read straight from post meta (as
 * Elementor's own Document::get_json_meta does, core/base/document.php,
 * Elementor 4.3.5) and never from Elementor's in-request document cache, so
 * a read after a write in the same request sees the write.
 *
 * Stored element data that cannot be decoded (not JSON, or not a list of
 * element objects) is refused with el_corrupt_data instead of being read as
 * an empty tree, so no write can replace a page it could not read (01 §1,
 * 03 §4.1). Elementor itself reads such data as empty (get_json_meta) and
 * would show the live elements for a corrupt draft; the engine does not.
 *
 * @package WPOS\ElementorEngine\Document
 */

namespace WPOS\ElementorEngine\Document;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class DocumentResolver
{
    public const INTENT_READ = 'read';
    public const INTENT_WRITE = 'write';

    /** Post meta marking a draft the engine wrote: {run_id, at} (01 §4.2). */
    public const DRAFT_META = '_wpos_el_draft';

    /** Elementor's element data meta (core/base/document.php ELEMENTOR_DATA_META_KEY, Elementor 3.0-4.3.5). */
    public const DATA_META = '_elementor_data';

    /** Elementor's page settings meta (core/settings/page/manager.php META_KEY, Elementor 3.0-4.3.5). */
    public const SETTINGS_META = '_elementor_page_settings';

    /** Elementor's "built with Elementor" meta (core/base/document.php BUILT_WITH_ELEMENTOR_META_KEY, Elementor 3.0-4.3.5). */
    public const EDIT_MODE_META = '_elementor_edit_mode';

    /** The pseudo-node base_hash hashes for corrupt element data (01 §5): never a real node key. */
    public const CORRUPT_HASH_KEY = '_wpos_el_corrupt';

    /** Statuses whose edits go to the acting user's draft (01 §4.1; core/utils/document/document-mutator.php resolve_autosave_target, Elementor 4.3.5). */
    public const DRAFT_STATUSES = ['publish', 'private'];

    public function __construct(private readonly BaseHash $hash = new BaseHash())
    {
    }

    /**
     * Resolve a document for one operation.
     *
     * - read: source auto → the acting user's live draft for publish/private,
     *   else live/unpublished; source live → the main post (01 §4.1, §6).
     *   Non-Elementor posts resolve (isElementor false) so reads can say so.
     * - write: el_not_elementor unless $allowNonElementor (el_create, convert; 03 §4.1).
     *   The ref describes the document's current state exactly as a source-auto
     *   read does (same source, target and base_hash), so a base_hash taken
     *   from a read compares equal; where the write lands (the draft for
     *   publish/private, DocumentRef::editsInDraft) is the writer's rule.
     *   A stale draft resolves to source live with staleDraft true; the writer
     *   refuses with el_draft_stale unless the caller adopts or resets (01 §4.3).
     *
     * @param string $source auto | live
     * @throws EngineError el_not_found, el_forbidden (edit_post), el_not_elementor
     *
     * @see spec/elementor-engine/01-document-model.md §1, §4
     */
    public function resolve(int $postId, string $intent = self::INTENT_READ, string $source = 'auto', bool $allowNonElementor = false): DocumentRef
    {
        if ($postId <= 0) {
            throw new EngineError(ErrorCodes::EL_NOT_FOUND, ['post_id' => $postId]);
        }
        $mainId = $this->parentOf($postId);
        $post = get_post($mainId);
        if (!$post instanceof \WP_Post || $post->post_type === 'revision' || $post->post_status === 'auto-draft') {
            throw new EngineError(ErrorCodes::EL_NOT_FOUND, ['post_id' => $postId]);
        }
        if (!current_user_can('edit_post', $mainId)) {
            throw new EngineError(ErrorCodes::EL_FORBIDDEN, ['post_id' => $mainId, 'capability' => 'edit_post']);
        }

        $document = $this->elementorDocument($mainId);
        // A document exists and is_built_with_elementor() (01 §1; core/base/document.php, Elementor 3.0-4.3.5).
        $isElementor = $document !== null
            ? (bool) $document->is_built_with_elementor()
            : (bool) get_post_meta($mainId, self::EDIT_MODE_META, true);

        $status = (string) $post->post_status;
        $state = $this->draftState($mainId, get_current_user_id());
        $inDraftModel = in_array($status, self::DRAFT_STATUSES, true);
        $hasDraft = $inDraftModel && $state['live'];

        // A published/private post converted in its draft (el_apply convert, 03 §4.4 rule 3) is an
        // Elementor document for the user whose live draft is marked builder; the main post is
        // marked only when el_publish promotes that draft. Read by the autosave's own id.
        if (!$isElementor && $hasDraft && $state['autosave_id'] !== null) {
            $isElementor = get_post_meta((int) $state['autosave_id'], self::EDIT_MODE_META, true) === 'builder';
        }

        if ($intent === self::INTENT_WRITE && !$isElementor && !$allowNonElementor) {
            throw new EngineError(ErrorCodes::EL_NOT_ELEMENTOR, ['post_id' => $mainId]);
        }
        $staleDraft = $inDraftModel && $state['stale'];

        $kind = self::sourceKind($status, $source, $hasDraft);
        $targetId = $kind === DocumentRef::SOURCE_DRAFT && $state['autosave_id'] !== null ? $state['autosave_id'] : $mainId;

        $docType = null;
        $editUrl = null;
        if ($document !== null && $isElementor) {
            // Document::get_name() / get_edit_url() (core/base/document.php, Elementor 3.0-4.3.5).
            $docType = (string) $document->get_name();
            $editUrl = (string) $document->get_edit_url();
        }
        $permalink = get_permalink($mainId);

        return new DocumentRef(
            $mainId,
            (string) $post->post_type,
            $status,
            (string) $post->post_title,
            $docType !== '' ? $docType : null,
            $kind,
            $targetId,
            $state['autosave_id'],
            $hasDraft,
            $staleDraft,
            $state['ours'],
            $isElementor,
            $this->lockHolder($mainId),
            $editUrl !== '' ? $editUrl : null,
            is_string($permalink) && $permalink !== '' ? $permalink : null,
        );
    }

    /** A revision or autosave id → its parent; any other id unchanged (01 §1). */
    public function parentOf(int $postId): int
    {
        // Autosaves are revisions too (wp-includes/revision.php); Document::get_main_id does the same
        // (core/base/document.php, Elementor 3.0-4.3.5).
        $parent = wp_is_post_revision($postId);

        return is_int($parent) && $parent > 0 ? $parent : $postId;
    }

    /**
     * The acting user's draft of $postId (01 §4.3): autosave id or null,
     * live (newer than the main post, Elementor's strict >), stale, ours (_wpos_el_draft).
     *
     * @return array{autosave_id:?int,live:bool,stale:bool,ours:bool}
     */
    public function draftState(int $postId, int $userId): array
    {
        $none = ['autosave_id' => null, 'live' => false, 'stale' => false, 'ours' => false];
        if ($postId <= 0 || $userId <= 0) {
            return $none;
        }
        $main = get_post($postId);
        if (!$main instanceof \WP_Post) {
            return $none;
        }

        global $wpdb;
        // Elementor's own lookup of a user's autosave, without its date condition so that a stale one
        // is found too (includes/utils.php get_post_autosave, Elementor 3.0-4.3.5).
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT ID, post_modified_gmt FROM {$wpdb->posts} WHERE post_parent = %d AND post_name LIKE %s AND post_author = %d AND post_type = 'revision' ORDER BY post_modified_gmt DESC, ID DESC LIMIT 1",
            $postId,
            $wpdb->esc_like($postId . '-autosave') . '%',
            $userId
        ));
        if (!is_object($row)) {
            return $none;
        }

        $autosaveId = (int) $row->ID;
        $live = self::isLiveDraft((string) $row->post_modified_gmt, (string) $main->post_modified_gmt);
        // Read by the autosave's own id: get_post_meta does not redirect revisions to the parent.
        $marker = get_post_meta($autosaveId, self::DRAFT_META, true);

        return [
            'autosave_id' => $autosaveId,
            'live' => $live,
            'stale' => !$live,
            'ours' => !empty($marker),
        ];
    }

    /**
     * Native element JSON of the document the source points at ($doc->targetId).
     *
     * Stored data that cannot be decoded is el_corrupt_data (01 §1): the
     * source's own data, or, for a draft without elements, the main post's
     * data it falls back to. $corruptAsEmpty reads it as an empty tree
     * instead; only for a caller that does not write what it read (a
     * listing) or that replaces the whole tree on purpose (el_push force).
     *
     * @return list<array<string,mixed>>
     * @throws EngineError el_corrupt_data
     * @see spec/elementor-engine/01-document-model.md §2
     */
    public function elements(DocumentRef $doc, bool $corruptAsEmpty = false): array
    {
        $read = $this->readElements($doc);
        if ($read['corrupt'] !== null && !$corruptAsEmpty) {
            throw new EngineError(ErrorCodes::EL_CORRUPT_DATA, $this->corruptData($doc, $read['corrupt']));
        }
        return $read['elements'];
    }

    /**
     * Why the source's element data cannot be decoded, as el_corrupt_data's
     * error.data ({post_id, stored_on, source, reason}), or null when it can.
     *
     * @return array{post_id:int,stored_on:int,source:string,reason:string}|null
     */
    public function corruption(DocumentRef $doc): ?array
    {
        $read = $this->readElements($doc);

        return $read['corrupt'] !== null ? $this->corruptData($doc, $read['corrupt']) : null;
    }

    /**
     * Elementor page settings (_elementor_page_settings) of $doc->targetId.
     *
     * @return array<string,mixed>
     */
    public function pageSettings(DocumentRef $doc): array
    {
        // Page settings are stored as an array in post meta (core/settings/page/manager.php, Elementor 3.0-4.3.5).
        return self::decodeSettings(get_post_meta($doc->targetId, self::SETTINGS_META, true));
    }

    /**
     * base_hash of the source (01 §5), from elements() and pageSettings().
     *
     * Never el_corrupt_data: corrupt data hashes as one pseudo-node holding
     * the sha256 of the stored bytes, so the hash differs from an empty
     * document's and changes when the data does, and el_discard / el_publish
     * can still report the state they leave (01 §5).
     */
    public function baseHash(DocumentRef $doc): string
    {
        $read = $this->readElements($doc);
        $tree = $read['corrupt'] === null
            ? $read['elements']
            : [[self::CORRUPT_HASH_KEY => $read['corrupt']['stored_on'] . ':' . $read['corrupt']['digest']]];

        return $this->hash->compute($doc->source, $doc->status, $tree, $this->pageSettings($doc));
    }

    // ------------------------------------------------------------------
    // Pure helpers (unit-tested without WordPress)
    // ------------------------------------------------------------------

    /**
     * Elementor's live-draft test: the autosave's post_modified_gmt is strictly
     * newer than the main post's (includes/utils.php get_post_autosave, a SQL
     * `post_modified_gmt > %s` on 'Y-m-d H:i:s' strings, Elementor 3.0-4.3.5).
     */
    public static function isLiveDraft(string $autosaveModifiedGmt, string $mainModifiedGmt): bool
    {
        return strcmp($autosaveModifiedGmt, $mainModifiedGmt) > 0;
    }

    /**
     * The source kind of 01 §4.1: draft when publish/private and the acting
     * user has a live draft (unless live was asked for), live for other
     * publish/private documents, unpublished for every other status.
     */
    public static function sourceKind(string $status, string $source, bool $hasLiveDraft): string
    {
        if (!in_array($status, self::DRAFT_STATUSES, true)) {
            return DocumentRef::SOURCE_UNPUBLISHED;
        }
        if ($source !== DocumentRef::SOURCE_LIVE && $hasLiveDraft) {
            return DocumentRef::SOURCE_DRAFT;
        }

        return DocumentRef::SOURCE_LIVE;
    }

    /**
     * Stored _elementor_data → list of nodes. A JSON string is decoded (the
     * stored form), an array is taken as is. Empty meta is an empty tree, as
     * Document::get_json_meta treats it; so is data that cannot be decoded
     * (elementsCorruption() says which), for callers that only look for
     * where something was saved. Document reads use elements(), which
     * refuses corrupt data.
     *
     * @param mixed $raw
     * @return list<array<string,mixed>>
     */
    public static function decodeElements($raw): array
    {
        if (self::elementsCorruption($raw) !== null) {
            return [];
        }
        if (is_string($raw)) {
            $raw = $raw !== '' ? json_decode($raw, true) : [];
        }

        return is_array($raw) ? array_values($raw) : [];
    }

    /**
     * Why stored _elementor_data cannot be decoded into a list of element
     * objects, or null when it can (01 §1).
     *
     * Empty is not corrupt: no meta, '' and every JSON value PHP's empty()
     * holds (null, false, 0, "", "0", [] and {}) read as an empty tree, as
     * Document::get_json_meta does (`if ( empty( $meta ) ) $meta = [];`,
     * core/base/document.php:1041-1053, Elementor 3.0-4.3.5). Corrupt is a
     * string that is not JSON, any other non-empty value that is not a list,
     * or a list with an entry that is not an object; Elementor reads the
     * first as empty and would save over it.
     *
     * @param mixed $raw
     */
    public static function elementsCorruption($raw): ?string
    {
        if (is_string($raw)) {
            if ($raw === '') {
                return null;
            }
            $raw = json_decode($raw, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return 'not valid JSON: ' . json_last_error_msg();
            }
        }
        if (empty($raw)) {
            return null;
        }
        if (!is_array($raw) || !array_is_list($raw)) {
            return 'not a list of elements';
        }
        foreach ($raw as $i => $node) {
            if (!is_array($node) || ($node !== [] && array_is_list($node))) {
                return "element {$i} is not an object";
            }
        }

        return null;
    }

    /**
     * Stored _elementor_page_settings → settings map. A JSON string is
     * decoded defensively; anything that is not a key/value map is empty.
     *
     * @param mixed $raw
     * @return array<string,mixed>
     */
    public static function decodeSettings($raw): array
    {
        if (is_string($raw) && $raw !== '') {
            $raw = json_decode($raw, true);
        }
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            return [];
        }

        return $raw;
    }

    /**
     * The user holding a WordPress post lock, from `_edit_lock` = "time:user"
     * (wp-admin/includes/post.php wp_check_post_lock). Unlike that function
     * the acting user's own lock is reported too; whether a lock refuses is
     * Concurrency\Locks' decision (04 §7).
     */
    public static function parseLock(string $meta, int $now, int $window): ?int
    {
        $parts = explode(':', $meta);
        if (count($parts) !== 2) {
            return null;
        }
        $time = (int) $parts[0];
        $user = (int) $parts[1];
        if ($time <= 0 || $user <= 0 || $time <= $now - $window) {
            return null;
        }

        return $user;
    }

    // ------------------------------------------------------------------

    /**
     * The source's elements as elements() returns them, or why they cannot be
     * read: the post holding the corrupt data, the reason, a digest of the bytes.
     *
     * @return array{elements:list<array<string,mixed>>,corrupt:array{stored_on:int,reason:string,digest:string}|null}
     */
    private function readElements(DocumentRef $doc): array
    {
        // Document::get_json_meta( '_elementor_data' ) (core/base/document.php, Elementor 3.0-4.3.5).
        $read = self::readStored($doc->targetId);
        if ($read['corrupt'] === null && $read['elements'] === [] && $doc->source === DocumentRef::SOURCE_DRAFT && $doc->targetId !== $doc->postId) {
            // Document::get_elements_data( STATUS_DRAFT ) uses the main post's elements when the
            // autosave's are empty (core/base/document.php:1162-1166, Elementor 4.3.5), so the
            // editor shows live content there; read what Elementor shows (01 §4).
            $read = self::readStored($doc->postId);
        }

        return $read;
    }

    /**
     * One post's stored element data (read by the post's own id: get_post_meta
     * does not redirect an autosave to its parent).
     *
     * @return array{elements:list<array<string,mixed>>,corrupt:array{stored_on:int,reason:string,digest:string}|null}
     */
    private static function readStored(int $postId): array
    {
        $raw = get_post_meta($postId, self::DATA_META, true);
        $reason = self::elementsCorruption($raw);
        if ($reason === null) {
            return ['elements' => self::decodeElements($raw), 'corrupt' => null];
        }

        return [
            'elements' => [],
            'corrupt' => [
                'stored_on' => $postId,
                'reason' => $reason,
                'digest' => hash('sha256', is_string($raw) ? $raw : serialize($raw)),
            ],
        ];
    }

    /**
     * @param array{stored_on:int,reason:string,digest:string} $corrupt
     * @return array{post_id:int,stored_on:int,source:string,reason:string}
     */
    private function corruptData(DocumentRef $doc, array $corrupt): array
    {
        return [
            'post_id' => $doc->postId,
            'stored_on' => $corrupt['stored_on'],
            'source' => $doc->source,
            'reason' => $corrupt['reason'],
        ];
    }

    /** Elementor's document object for a main post id, or null. */
    private function elementorDocument(int $postId): ?object
    {
        if (!class_exists('\Elementor\Plugin') || !isset(\Elementor\Plugin::$instance->documents)) {
            return null;
        }
        // Plugin::$instance->documents->get( $id ) (core/documents-manager.php, Elementor 3.0-4.3.5);
        // not from cache, so the meta read now is the meta used.
        try {
            $document = \Elementor\Plugin::$instance->documents->get($postId, false);
        } catch (\Throwable $e) {
            return null;
        }

        return is_object($document) ? $document : null;
    }

    private function lockHolder(int $postId): ?int
    {
        $meta = get_post_meta($postId, '_edit_lock', true);
        if (!is_string($meta) || $meta === '') {
            return null;
        }
        // Same window as wp_check_post_lock (wp-admin/includes/post.php).
        $window = (int) apply_filters('wp_check_post_lock_window', 150);
        $user = self::parseLock($meta, time(), $window);

        return $user !== null && get_userdata($user) !== false ? $user : null;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
