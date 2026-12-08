<?php
/**
 * GENERATED from spec/elementor-engine/contracts/errors.json by
 * spec/elementor-engine/tools/gen-php.php. Do not edit: change the contract
 * and regenerate. tests/Unit/ElementorEngine/Contract/GeneratedContractsTest.php
 * fails when this file is stale.
 *
 * @package WPOS\ElementorEngine\Contract
 */

namespace WPOS\ElementorEngine\Contract;

defined('ABSPATH') || exit;

final class ErrorCodes
{
    public const VERSION = 1;

    public const EL_ELEMENTOR_INACTIVE = 'el_elementor_inactive';
    public const EL_NOT_FOUND = 'el_not_found';
    public const EL_FORBIDDEN = 'el_forbidden';
    public const EL_NOT_ELEMENTOR = 'el_not_elementor';
    public const EL_UNKNOWN_TYPE = 'el_unknown_type';
    public const EL_BAD_NODE = 'el_bad_node';
    public const EL_BAD_NESTING = 'el_bad_nesting';
    public const EL_DUPLICATE_ID = 'el_duplicate_id';
    public const EL_INVALID_INPUT = 'el_invalid_input';
    public const EL_ELEMENT_NOT_FOUND = 'el_element_not_found';
    public const EL_GLOBAL_WIDGET = 'el_global_widget';
    public const EL_UNKNOWN_NODE = 'el_unknown_node';
    public const EL_CONFLICT = 'el_conflict';
    public const EL_LOCKED = 'el_locked';
    public const EL_BUSY = 'el_busy';
    public const EL_V4_UNAVAILABLE = 'el_v4_unavailable';
    public const EL_V4_INVALID = 'el_v4_invalid';
    public const EL_DRAFT_STALE = 'el_draft_stale';
    public const EL_DRAFT_EXISTS = 'el_draft_exists';
    public const EL_CORRUPT_DATA = 'el_corrupt_data';
    public const EL_TOO_LARGE = 'el_too_large';
    public const EL_ABILITY_ERROR = 'el_ability_error';
    public const EL_INTERNAL = 'el_internal';
    public const EL_SETTING_UNKNOWN = 'el_setting_unknown';
    public const EL_SETTING_TYPE = 'el_setting_type';
    public const EL_GLOBAL_MISSING = 'el_global_missing';
    public const EL_HTML_FILTERED = 'el_html_filtered';
    public const EL_WROTE_LIVE = 'el_wrote_live';
    public const EL_NOT_RENDERED = 'el_not_rendered';
    public const EL_DRY_RUN_SHALLOW = 'el_dry_run_shallow';
    public const EL_DRAFT_ADOPTED = 'el_draft_adopted';
    public const EL_SITE_CSS_CLEARED = 'el_site_css_cleared';
    public const EL_BYPASSED_DRAFT = 'el_bypassed_draft';
    public const EL_DEPRECATED = 'el_deprecated';
    public const EL_UNKNOWN_DROPPED = 'el_unknown_dropped';

    /**
     * Every code: kind (error|warning|both), HTTP status (null for warnings),
     * retryable, message and hint templates ({placeholder} filled from data).
     *
     * @var array<string,array{kind:string,status:?int,retryable:bool,message:string,hint:?string}>
     */
    public const ALL = [
        'el_elementor_inactive' => [
            'kind' => 'error',
            'status' => 409,
            'retryable' => false,
            'message' => 'Elementor is not active on this site.',
            'hint' => 'Install and activate Elementor, or build the page with the block editor tools.',
        ],
        'el_not_found' => [
            'kind' => 'error',
            'status' => 404,
            'retryable' => false,
            'message' => 'Document {post_id} was not found.',
            'hint' => 'List documents with el_documents.',
        ],
        'el_forbidden' => [
            'kind' => 'error',
            'status' => 403,
            'retryable' => false,
            'message' => 'The acting user may not do this on document {post_id}.',
            'hint' => null,
        ],
        'el_not_elementor' => [
            'kind' => 'error',
            'status' => 409,
            'retryable' => false,
            'message' => 'Post {post_id} is not an Elementor document.',
            'hint' => 'Start the ops with {"op":"convert","from":"content"}, or create a new document with el_create.',
        ],
        'el_unknown_type' => [
            'kind' => 'error',
            'status' => 422,
            'retryable' => false,
            'message' => 'Element type "{type}" is not registered on this site.',
            'hint' => 'List available types with el_widgets.',
        ],
        'el_bad_node' => [
            'kind' => 'error',
            'status' => 422,
            'retryable' => false,
            'message' => 'Node {ref_or_index} is inconsistent: {reason}.',
            'hint' => 'Layout types (section, column, container, e-flexbox, e-div-block) use elType; widgets use elType "widget" plus widgetType.',
        ],
        'el_bad_nesting' => [
            'kind' => 'error',
            'status' => 422,
            'retryable' => false,
            'message' => '"{child}" cannot be placed inside "{parent}".',
            'hint' => 'Columns live in sections; widgets cannot hold children (nested widgets such as tabs hold containers); the document root takes any element type except widgets and columns.',
        ],
        'el_duplicate_id' => [
            'kind' => 'error',
            'status' => 422,
            'retryable' => false,
            'message' => 'Element id {id} appears more than once.',
            'hint' => 'Omit ids on new nodes; the engine mints them.',
        ],
        'el_invalid_input' => [
            'kind' => 'error',
            'status' => 400,
            'retryable' => false,
            'message' => 'Invalid input: {reason}.',
            'hint' => null,
        ],
        'el_element_not_found' => [
            'kind' => 'error',
            'status' => 404,
            'retryable' => false,
            'message' => 'Element {id} is not in document {post_id}.',
            'hint' => 'Read the current ids with el_get.',
        ],
        'el_global_widget' => [
            'kind' => 'error',
            'status' => 422,
            'retryable' => false,
            'message' => 'Element {id} is an instance of Elementor Pro global widget {template_id}: it renders the global\'s settings, and Pro saves them back over any change to the instance.',
            'hint' => 'To change every instance, edit the global widget\'s own document (el_apply on post {template_id}); to change only this one, unlink it first with {"op": "unlink", "id": "{id}"} (wpos el unlink), which turns it into a regular widget with the global\'s settings.',
        ],
        'el_unknown_node' => [
            'kind' => 'both',
            'status' => 422,
            'retryable' => false,
            'message' => 'Document {post_id} holds elements this site cannot load ({ids}); Elementor would delete them on save.',
            'hint' => 'Reactivate the plugin that provides them (or turn the Atomic Editor on for V4 content), or pass drop_unknown:true to save without them.',
        ],
        'el_conflict' => [
            'kind' => 'error',
            'status' => 409,
            'retryable' => true,
            'message' => 'Document {post_id} changed since base_hash {base_hash}.',
            'hint' => 'Re-read (or pull) and apply the change again, or pass force:true to overwrite.',
        ],
        'el_locked' => [
            'kind' => 'error',
            'status' => 409,
            'retryable' => true,
            'message' => 'Document {post_id} is being edited by {who}.',
            'hint' => 'Ask the person to save or close the Elementor editor. force:true overrides it for V3 writes, publish and discard, never for V4 set ops.',
        ],
        'el_busy' => [
            'kind' => 'error',
            'status' => 409,
            'retryable' => true,
            'message' => 'Another write to document {post_id} is in progress.',
            'hint' => 'Retry in a moment.',
        ],
        'el_v4_unavailable' => [
            'kind' => 'error',
            'status' => 409,
            'retryable' => false,
            'message' => 'V4 (atomic) elements are not available on this site: {reason}.',
            'hint' => 'See el_status v4.blockers for what is missing (Elementor 4.3 or later with its MCP module, the Atomic Editor turned on, or an ability this access rung cannot reach). Meanwhile use V3 widgets and the typed el_* tools.',
        ],
        'el_v4_invalid' => [
            'kind' => 'error',
            'status' => 422,
            'retryable' => false,
            'message' => 'V4 element {id} failed Elementor\'s validation: {details}.',
            'hint' => 'Check the widget\'s schema with el_schema.',
        ],
        'el_draft_stale' => [
            'kind' => 'error',
            'status' => 409,
            'retryable' => false,
            'message' => 'Your draft of document {post_id} is older than the live page, so Elementor no longer shows it.',
            'hint' => 'Send draft:"adopt" to keep editing it, draft:"reset" to start again from live, or discard it with el_discard.',
        ],
        'el_draft_exists' => [
            'kind' => 'error',
            'status' => 409,
            'retryable' => false,
            'message' => 'Document {post_id} has an unpublished draft; writing straight to live would leave it out of date.',
            'hint' => 'Write to the draft (target auto) and publish, or discard the draft first.',
        ],
        'el_corrupt_data' => [
            'kind' => 'error',
            'status' => 409,
            'retryable' => false,
            'message' => 'The element data stored for document {post_id} cannot be decoded ({reason}); the engine neither reads nor replaces it.',
            'hint' => 'Restore an earlier state with wpos el undo (or an Elementor revision), discard a corrupt draft with el_discard, or replace the whole tree on purpose with el_push force:true.',
        ],
        'el_too_large' => [
            'kind' => 'error',
            'status' => 413,
            'retryable' => false,
            'message' => '{what} is over the limit of {limit}.',
            'hint' => 'Split the batch, or read a subtree with element_id/depth.',
        ],
        'el_ability_error' => [
            'kind' => 'error',
            'status' => 422,
            'retryable' => false,
            'message' => 'Elementor refused: {elementor_message}',
            'hint' => 'Elementor\'s own code and message are in error.data.elementor.',
        ],
        'el_internal' => [
            'kind' => 'error',
            'status' => 500,
            'retryable' => true,
            'message' => 'The engine failed unexpectedly; nothing was saved.',
            'hint' => null,
        ],
        'el_setting_unknown' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'Setting "{key}" is not a control of {type}; saved as given.',
            'hint' => 'See el_schema for the widget\'s settings.',
        ],
        'el_setting_type' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'Setting "{key}" of {type} expects {expected}; saved as given.',
            'hint' => null,
        ],
        'el_global_missing' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'Global "{global}" used by {id} does not exist in the kit.',
            'hint' => 'See el_kit_get.',
        ],
        'el_html_filtered' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'HTML in "{key}" of {id} was filtered because the acting user cannot post unfiltered HTML.',
            'hint' => null,
        ],
        'el_wrote_live' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'The change was saved straight to the live page.',
            'hint' => 'Undo with wpos el undo.',
        ],
        'el_not_rendered' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'Element {id} ({type}) is saved but did not render.',
            'hint' => 'Elementor skips unknown or misplaced elements; check type and nesting.',
        ],
        'el_dry_run_shallow' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'Op {i} was only checked against the input schema; Elementor has no dry run for it.',
            'hint' => null,
        ],
        'el_draft_adopted' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'An existing unsaved Elementor draft of this user was adopted; the change was added to it.',
            'hint' => 'Review it in the Elementor editor or with el_diff before publishing.',
        ],
        'el_site_css_cleared' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'Elementor cleared the CSS cache of the whole site after this change (kit settings, global classes or variables, or a V4 element save); pages regenerate their CSS on the next visit.',
            'hint' => null,
        ],
        'el_bypassed_draft' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'Ability {ability} saved or published the live document directly, outside the draft.',
            'hint' => 'Undo with wpos el undo if this was not intended.',
        ],
        'el_deprecated' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => '{tool} is deprecated; use {replacement}.',
            'hint' => null,
        ],
        'el_unknown_dropped' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'Elements {ids} could not be loaded and were dropped by the save.',
            'hint' => 'Undo with wpos el undo to get them back.',
        ],
    ];
}
