<?php
/**
 * GENERATED from spec/gutenberg-engine/contracts/errors.json by
 * spec/gutenberg-engine/tools/gen-php.php. Do not edit: change the contract
 * and regenerate. tests/Unit/GutenbergEngine/Contract/GeneratedContractsTest.php
 * fails when this file is stale.
 *
 * @package WPOS\GutenbergEngine\Contract
 */

namespace WPOS\GutenbergEngine\Contract;

defined('ABSPATH') || exit;

final class ErrorCodes
{
    public const VERSION = 1;

    public const GB_DISABLED = 'gb_disabled';
    public const GB_NOT_FOUND = 'gb_not_found';
    public const GB_FORBIDDEN = 'gb_forbidden';
    public const GB_INVALID_INPUT = 'gb_invalid_input';
    public const GB_NOT_EDITABLE = 'gb_not_editable';
    public const GB_BLOCK_THEME_REQUIRED = 'gb_block_theme_required';
    public const GB_UNSUPPORTED_FEATURE = 'gb_unsupported_feature';
    public const GB_UNKNOWN_TYPE = 'gb_unknown_type';
    public const GB_BAD_NESTING = 'gb_bad_nesting';
    public const GB_MULTIPLE_FORBIDDEN = 'gb_multiple_forbidden';
    public const GB_BLOCK_LOCKED = 'gb_block_locked';
    public const GB_ATTR_INVALID = 'gb_attr_invalid';
    public const GB_MARKUP_MISMATCH = 'gb_markup_mismatch';
    public const GB_REPARSE_MISMATCH = 'gb_reparse_mismatch';
    public const GB_HTML_NOT_ALLOWED = 'gb_html_not_allowed';
    public const GB_BLOCK_NOT_FOUND = 'gb_block_not_found';
    public const GB_AMBIGUOUS_SELECTOR = 'gb_ambiguous_selector';
    public const GB_UNKNOWN_BLOCK = 'gb_unknown_block';
    public const GB_CONFLICT = 'gb_conflict';
    public const GB_LOCKED = 'gb_locked';
    public const GB_BUSY = 'gb_busy';
    public const GB_DRAFT_STALE = 'gb_draft_stale';
    public const GB_DRAFT_EXISTS = 'gb_draft_exists';
    public const GB_CORRUPT_DATA = 'gb_corrupt_data';
    public const GB_UNMATERIALIZED = 'gb_unmaterialized';
    public const GB_INVALID_BLOCK = 'gb_invalid_block';
    public const GB_RUNTIME_UNAVAILABLE = 'gb_runtime_unavailable';
    public const GB_BINDING_UNSUPPORTED = 'gb_binding_unsupported';
    public const GB_TRANSFORM_UNSUPPORTED = 'gb_transform_unsupported';
    public const GB_MEDIA_BLOCKED = 'gb_media_blocked';
    public const GB_MEDIA_ERROR = 'gb_media_error';
    public const GB_TOO_LARGE = 'gb_too_large';
    public const GB_ABILITY_ERROR = 'gb_ability_error';
    public const GB_THEME_CLASSIC = 'gb_theme_classic';
    public const GB_THEME_NOT_OWNED = 'gb_theme_not_owned';
    public const GB_THEME_FILE_EDIT_DISABLED = 'gb_theme_file_edit_disabled';
    public const GB_THEME_FS_UNAVAILABLE = 'gb_theme_fs_unavailable';
    public const GB_THEME_PENDING = 'gb_theme_pending';
    public const GB_THEME_EXISTS = 'gb_theme_exists';
    public const GB_INTERNAL = 'gb_internal';
    public const GB_HTML_BLOCK = 'gb_html_block';
    public const GB_RAW_VALUE = 'gb_raw_value';
    public const GB_PRESET_UNKNOWN = 'gb_preset_unknown';
    public const GB_SUPPORT_MISSING = 'gb_support_missing';
    public const GB_CUSTOM_CSS = 'gb_custom_css';
    public const GB_ATTR_UNKNOWN = 'gb_attr_unknown';
    public const GB_LAYOUT_MISMATCH = 'gb_layout_mismatch';
    public const GB_STILL_UNPUBLISHED = 'gb_still_unpublished';
    public const GB_HTML_FILTERED = 'gb_html_filtered';
    public const GB_CUSTOM_CSS_STRIPPED = 'gb_custom_css_stripped';
    public const GB_CONTENT_FILTERED = 'gb_content_filtered';
    public const GB_WROTE_LIVE = 'gb_wrote_live';
    public const GB_DRAFT_ADOPTED = 'gb_draft_adopted';
    public const GB_DRAFT_MATCHES_LIVE = 'gb_draft_matches_live';
    public const GB_NOT_RENDERED = 'gb_not_rendered';
    public const GB_NOT_EDITOR_VALIDATED = 'gb_not_editor_validated';
    public const GB_RUNTIME_UNREGISTERED = 'gb_runtime_unregistered';
    public const GB_MARKUP_MIGRATED = 'gb_markup_migrated';
    public const GB_FONT_INSTALLED = 'gb_font_installed';
    public const GB_CONVERT_UNMAPPED = 'gb_convert_unmapped';
    public const GB_CONVERT_TITLE_HEADING = 'gb_convert_title_heading';
    public const GB_SITE_EXISTING = 'gb_site_existing';
    public const GB_CONVERT_EMPTY_COLUMN = 'gb_convert_empty_column';
    public const GB_CONVERT_PAGE_TEMPLATE = 'gb_convert_page_template';
    public const GB_CONVERT_THEME_BUILDER = 'gb_convert_theme_builder';
    public const GB_BYPASSED_DRAFT = 'gb_bypassed_draft';
    public const GB_UNKNOWN_DROPPED = 'gb_unknown_dropped';
    public const GB_DEPRECATED = 'gb_deprecated';
    public const GB_THEME_KEPT_IN_DB = 'gb_theme_kept_in_db';
    public const GB_THEME_LOOK_CHANGED = 'gb_theme_look_changed';

    /**
     * Every code: kind (error|warning|both), HTTP status (null for warnings),
     * retryable, message and hint templates ({placeholder} filled from data).
     *
     * @var array<string,array{kind:string,status:?int,retryable:bool,message:string,hint:?string}>
     */
    public const ALL = [
        'gb_disabled' => [
            'kind' => 'error',
            'status' => 409,
            'retryable' => false,
            'message' => 'The Gutenberg engine is switched off on this site.',
            'hint' => 'An administrator turns it on with the wpos_gb_engine setting; until then only gb_status answers.',
        ],
        'gb_not_found' => [
            'kind' => 'error',
            'status' => 404,
            'retryable' => false,
            'message' => '{what} {id} was not found.',
            'hint' => 'List documents with gb_documents, patterns with gb_patterns.',
        ],
        'gb_forbidden' => [
            'kind' => 'error',
            'status' => 403,
            'retryable' => false,
            'message' => 'The acting user may not do this on {doc}.',
            'hint' => null,
        ],
        'gb_invalid_input' => [
            'kind' => 'error',
            'status' => 400,
            'retryable' => false,
            'message' => 'Invalid input: {reason}.',
            'hint' => null,
        ],
        'gb_not_editable' => [
            'kind' => 'error',
            'status' => 409,
            'retryable' => false,
            'message' => '{doc} cannot be edited as blocks: {reason}.',
            'hint' => 'Only post types with show_in_rest and editor support are block documents; convert classic content with gb_convert.',
        ],
        'gb_block_theme_required' => [
            'kind' => 'error',
            'status' => 409,
            'retryable' => false,
            'message' => '{kind} documents need a block theme (or a classic theme that declares {support}).',
            'hint' => 'Check gb_status wordpress.block_theme.',
        ],
        'gb_unsupported_feature' => [
            'kind' => 'error',
            'status' => 409,
            'retryable' => false,
            'message' => '{feature} is not available on this site.',
            'hint' => 'gb_status features lists what this WordPress version offers.',
        ],
        'gb_unknown_type' => [
            'kind' => 'error',
            'status' => 422,
            'retryable' => false,
            'message' => 'Block type "{name}" is not registered on this site.',
            'hint' => 'List block types with gb_blocks.',
        ],
        'gb_bad_nesting' => [
            'kind' => 'error',
            'status' => 422,
            'retryable' => false,
            'message' => '"{child}" cannot be placed inside "{parent}": {reason}.',
            'hint' => 'gb_schema lists parent, ancestor and allowedBlocks for each block.',
        ],
        'gb_multiple_forbidden' => [
            'kind' => 'error',
            'status' => 422,
            'retryable' => false,
            'message' => 'Block "{name}" may appear only once in a document.',
            'hint' => null,
        ],
        'gb_block_locked' => [
            'kind' => 'error',
            'status' => 409,
            'retryable' => false,
            'message' => 'Block {path} is locked against {action}.',
            'hint' => 'Unlock it with a lock op first, or pass force:true.',
        ],
        'gb_attr_invalid' => [
            'kind' => 'error',
            'status' => 422,
            'retryable' => false,
            'message' => 'Attribute "{key}" of {name} expects {expected}.',
            'hint' => 'See gb_schema for the block\'s attributes.',
        ],
        'gb_markup_mismatch' => [
            'kind' => 'error',
            'status' => 422,
            'retryable' => false,
            'message' => 'The markup given for {path} ({name}) does not match its attributes: {reason}.',
            'hint' => 'Leave html out and let the engine generate it.',
        ],
        'gb_reparse_mismatch' => [
            'kind' => 'error',
            'status' => 422,
            'retryable' => false,
            'message' => 'Nothing was saved: the content for {doc} does not parse back to the intended blocks ({reason}).',
            'hint' => 'This is the safety check of 03 §5 rule 2. Report the input; the document is unchanged.',
        ],
        'gb_html_not_allowed' => [
            'kind' => 'error',
            'status' => 422,
            'retryable' => false,
            'message' => 'core/html and core/freeform blocks are written only on request.',
            'hint' => 'Build the section from native blocks, or pass allow_html:true if the user asked for raw HTML.',
        ],
        'gb_block_not_found' => [
            'kind' => 'error',
            'status' => 404,
            'retryable' => false,
            'message' => 'Block {address} is not in {doc}.',
            'hint' => 'Read current paths and bids with gb_get.',
        ],
        'gb_ambiguous_selector' => [
            'kind' => 'error',
            'status' => 422,
            'retryable' => false,
            'message' => 'Selector {selector} matches {count} blocks in {doc}.',
            'hint' => 'Use a path or bid, or {block, nth}.',
        ],
        'gb_unknown_block' => [
            'kind' => 'both',
            'status' => 422,
            'retryable' => false,
            'message' => '{doc} holds blocks of types this site does not register ({names}); they are kept byte for byte.',
            'hint' => 'Reactivate the plugin that provides them. Removing them needs drop_unknown:true; they cannot be changed.',
        ],
        'gb_conflict' => [
            'kind' => 'error',
            'status' => 409,
            'retryable' => true,
            'message' => '{doc} changed since base_hash {base_hash}.',
            'hint' => 'Re-read (or pull) and apply the change again, or pass force:true to overwrite.',
        ],
        'gb_locked' => [
            'kind' => 'error',
            'status' => 409,
            'retryable' => true,
            'message' => '{doc} is being edited by {who}.',
            'hint' => 'Ask the person to save or close the editor, or pass force:true.',
        ],
        'gb_busy' => [
            'kind' => 'error',
            'status' => 409,
            'retryable' => true,
            'message' => 'Another write to {doc} is in progress.',
            'hint' => 'Retry in a moment.',
        ],
        'gb_draft_stale' => [
            'kind' => 'error',
            'status' => 409,
            'retryable' => false,
            'message' => 'Your draft of {doc} is older than the live version, so the editor no longer shows it.',
            'hint' => 'Send draft:"adopt" to keep editing it, draft:"reset" to start again from live, or discard it with gb_discard.',
        ],
        'gb_draft_exists' => [
            'kind' => 'error',
            'status' => 409,
            'retryable' => false,
            'message' => '{doc} has an unpublished draft; writing straight to live would leave it out of date.',
            'hint' => 'Write to the draft (target auto) and publish, or discard the draft first.',
        ],
        'gb_corrupt_data' => [
            'kind' => 'error',
            'status' => 409,
            'retryable' => false,
            'message' => 'The stored {what} cannot be decoded ({reason}); the engine neither reads nor replaces it.',
            'hint' => 'Restore an earlier state with wpos gb undo or a revision, or discard the staged kit with gb_discard.',
        ],
        'gb_unmaterialized' => [
            'kind' => 'both',
            'status' => 409,
            'retryable' => false,
            'message' => '{doc} has {count} blocks whose markup the editor runtime has not produced yet.',
            'hint' => 'Run the runtime job from the write result (wpos gb does it for you), or publish with force:true to ship them as they are.',
        ],
        'gb_invalid_block' => [
            'kind' => 'both',
            'status' => 409,
            'retryable' => false,
            'message' => 'The block editor reports {count} invalid blocks in {doc}.',
            'hint' => 'gb_validate mode:"editor" lists them; fix or migrate them, or publish with force:true.',
        ],
        'gb_runtime_unavailable' => [
            'kind' => 'both',
            'status' => 503,
            'retryable' => true,
            'message' => 'The editor runtime could not be used: {reason}.',
            'hint' => 'Core blocks still work through generators. Run the job from a session with a browser, or retry.',
        ],
        'gb_binding_unsupported' => [
            'kind' => 'error',
            'status' => 422,
            'retryable' => false,
            'message' => 'Attribute "{attr}" of {name} cannot be bound to "{source}".',
            'hint' => 'gb_schema lists bindable attributes; gb_status lists binding sources.',
        ],
        'gb_transform_unsupported' => [
            'kind' => 'error',
            'status' => 422,
            'retryable' => false,
            'message' => '{from} cannot be transformed into {to} by the engine.',
            'hint' => 'Supported transforms are listed in 03 §2.9; otherwise replace the block.',
        ],
        'gb_media_blocked' => [
            'kind' => 'error',
            'status' => 422,
            'retryable' => false,
            'message' => 'Media {url} could not be downloaded: this site blocks the request ({reason}).',
            'hint' => 'Retrying will not help: the site blocks outbound HTTP to this host (WP_HTTP_BLOCK_EXTERNAL, WP_ACCESSIBLE_HOSTS, or a private address). Upload the file to the media library and use its id, or ask the site owner to allow the host.',
        ],
        'gb_media_error' => [
            'kind' => 'error',
            'status' => 502,
            'retryable' => true,
            'message' => 'Media {url} could not be sideloaded: {reason}.',
            'hint' => null,
        ],
        'gb_too_large' => [
            'kind' => 'error',
            'status' => 413,
            'retryable' => false,
            'message' => '{what} is over the limit of {limit}.',
            'hint' => 'Split the batch, or read a subtree with path/depth.',
        ],
        'gb_ability_error' => [
            'kind' => 'error',
            'status' => 422,
            'retryable' => false,
            'message' => 'The ability refused: {ability_message}',
            'hint' => 'The ability\'s own code and message are in error.data.ability.',
        ],
        'gb_theme_classic' => [
            'kind' => 'error',
            'status' => 409,
            'retryable' => false,
            'message' => 'The active theme {theme} is a classic theme; theme files are written only for block themes.',
            'hint' => 'Templates, parts and global styles of block themes only; a classic theme keeps its PHP templates.',
        ],
        'gb_theme_not_owned' => [
            'kind' => 'error',
            'status' => 409,
            'retryable' => false,
            'message' => '{theme} is not a WPOS child theme ({reason}); the engine writes theme files only into one.',
            'hint' => 'Create one with gb_theme {"action": "create_child", "activate": true}. Parent, vendor and other child themes are never written.',
        ],
        'gb_theme_file_edit_disabled' => [
            'kind' => 'error',
            'status' => 409,
            'retryable' => false,
            'message' => 'Theme files cannot be written: {constant} is set on this site.',
            'hint' => 'The customisations keep working from the database. To move them into files the site owner lifts {constant} (wp-config.php), or exports them with the Template Library.',
        ],
        'gb_theme_fs_unavailable' => [
            'kind' => 'error',
            'status' => 409,
            'retryable' => false,
            'message' => 'Theme files cannot be written directly on this site ({reason}).',
            'hint' => 'The customisations keep working from the database. Ask the host to make wp-content/themes writable by the web server (filesystem method direct), or export with the Template Library.',
        ],
        'gb_theme_pending' => [
            'kind' => 'error',
            'status' => 409,
            'retryable' => false,
            'message' => '{count} engine drafts or staged changes are not live yet: {items}.',
            'hint' => 'Publish or discard them first (gb_publish / gb_discard), or pass skip_pending:true to leave those in the database untouched.',
        ],
        'gb_theme_exists' => [
            'kind' => 'error',
            'status' => 409,
            'retryable' => false,
            'message' => 'wp-content/themes/{slug} already exists and {reason}.',
            'hint' => 'Pass another slug; gb_theme never writes into a folder it did not create.',
        ],
        'gb_internal' => [
            'kind' => 'error',
            'status' => 500,
            'retryable' => true,
            'message' => 'The engine failed unexpectedly; nothing was saved.',
            'hint' => null,
        ],
        'gb_html_block' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => '{count} core/html or core/freeform blocks are in {doc}.',
            'hint' => 'Native blocks stay editable; use core/html only when asked.',
        ],
        'gb_raw_value' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => '{key} of {path} keeps the raw value {value}; suggested preset: "{preset}".',
            'hint' => 'Use var:preset|{type}|{preset}; define it with gb_kit first when gb_kit_get does not list it.',
        ],
        'gb_preset_unknown' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'Preset "{preset}" used by {path} is not defined in the kit.',
            'hint' => 'See gb_kit_get tokens.',
        ],
        'gb_support_missing' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => '{name} does not support {support}; the style was saved but will not be applied.',
            'hint' => 'gb_schema shows the block\'s supports.',
        ],
        'gb_custom_css' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'Custom CSS was written for {where}.',
            'hint' => 'Prefer tokens, block supports and section styles.',
        ],
        'gb_attr_unknown' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'Attribute "{key}" is not defined by {name}; the editor ignores it.',
            'hint' => null,
        ],
        'gb_layout_mismatch' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'Block {path} ({name}) has a constrained layout whose content-width text ({text}) sits beside wide or full blocks ({wide}), so their edges do not line up: give the text align "wide" or raise the layout contentSize.',
            'hint' => 'Give the heading and text align "wide" too, or raise the group\'s layout contentSize.',
        ],
        'gb_still_unpublished' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => '{doc} is still {status}: status "keep" (the default) does not publish it; pass status "publish" to make it live.',
            'hint' => 'gb_publish {items, status: "publish"}.',
        ],
        'gb_html_filtered' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'HTML in {path} was filtered because the acting user cannot post unfiltered HTML.',
            'hint' => null,
        ],
        'gb_custom_css_stripped' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'Custom CSS of {path} was removed because the acting user lacks the edit_css capability.',
            'hint' => null,
        ],
        'gb_content_filtered' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'A content filter changed the saved markup of {doc} without changing its blocks.',
            'hint' => null,
        ],
        'gb_wrote_live' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'The change was saved straight to the live version.',
            'hint' => 'Undo with wpos gb undo.',
        ],
        'gb_draft_adopted' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'An existing autosave of this user was adopted; the change was added to it.',
            'hint' => 'Review it with gb_diff before publishing.',
        ],
        'gb_draft_matches_live' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'The draft of {doc} now equals live, so WordPress removed it.',
            'hint' => null,
        ],
        'gb_not_rendered' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'Block {path} ({name}) is saved but did not render.',
            'hint' => 'Check type, nesting and visibility.',
        ],
        'gb_not_editor_validated' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => '{doc} was published without an editor validation of its {count} materialized or caller-supplied blocks.',
            'hint' => 'Run gb_validate mode:"editor" before gb_publish.',
        ],
        'gb_runtime_unregistered' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'Block "{name}" is not registered in the editor runtime; it was left unmaterialized.',
            'hint' => 'The plugin providing it may enqueue its editor script only on the real editor screen.',
        ],
        'gb_markup_migrated' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'The editor migrated stored markup of {count} blocks to the current version.',
            'hint' => null,
        ],
        'gb_font_installed' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'Font family "{slug}" was installed into the Font Library; it is live but used only once the kit references it.',
            'hint' => null,
        ],
        'gb_convert_unmapped' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => '{count} regions of the source could not be mapped to native blocks: {regions}.',
            'hint' => 'Pass allow_html:true to keep them as core/html, or rebuild them by hand.',
        ],
        'gb_convert_title_heading' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'The first heading "{heading}" repeats the title "{title}", so it was left out of the content: the theme shows the title.',
            'hint' => 'Insert it again with gb_apply if this page\'s template does not show the title.',
        ],
        'gb_site_existing' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'Plan item {ref} has the slug "{slug}" of the existing page {doc} ("{title}"), so the plan updates that page instead of creating one.',
            'hint' => 'Give the item another slug to create a new page; keep it only if updating that page is what the user wants.',
        ],
        'gb_convert_empty_column' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'A column of the source held only widgets that did not convert ({widgets}, {selector}); it was left out so the other columns share its width.',
            'hint' => 'Rebuild what it held (a form or map plugin block, or allow_html:true) and add it back with gb_apply.',
        ],
        'gb_convert_page_template' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'The page template "{from}" is Elementor\'s; the converted page uses "{to}" ({when}).',
            'hint' => 'Change it with gb_settings template; undo restores Elementor\'s.',
        ],
        'gb_convert_theme_builder' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'Elementor Pro theme-builder parts still apply to this page and keep loading Elementor\'s scripts and styles: {parts}.',
            'hint' => 'Once the block theme\'s header and footer replace them, ask the user, then retire each part: el_ability elementor/manage-site-parts {operations:[{action:"update", post_id, conditions:[]}]} (admin scope), or action "delete".',
        ],
        'gb_bypassed_draft' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'Ability {ability} changed live data directly, outside the draft model.',
            'hint' => 'Undo with wpos gb undo if this was not intended.',
        ],
        'gb_unknown_dropped' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'Blocks {names} were removed although this site cannot load them.',
            'hint' => 'Undo with wpos gb undo to get them back.',
        ],
        'gb_deprecated' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => '{tool} is deprecated; use {replacement}.',
            'hint' => null,
        ],
        'gb_theme_kept_in_db' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => '{what} stays in the database: {reason}.',
            'hint' => null,
        ],
        'gb_theme_look_changed' => [
            'kind' => 'warning',
            'status' => null,
            'retryable' => false,
            'message' => 'After the switch {count} of {total} look checks differ from before: {what}.',
            'hint' => 'Compare with gb_preview, or revert this turn to go back to the parent theme.',
        ],
    ];
}
