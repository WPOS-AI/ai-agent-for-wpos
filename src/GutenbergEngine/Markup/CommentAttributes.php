<?php
/**
 * Block delimiter attributes as the editor writes them (P3-M gap 67). The editor serializes a block's comment
 * attributes with getCommentAttributes() (wp-includes/js/dist/blocks.js), which iterates the JS block type's
 * `attributes`: block.json's attributes in their order, then those the block-editor hooks add through the
 * `blocks.registerBlockType` filter (border and colour presets, typography, fitText, align, lock, anchor,
 * className, style, metadata), in the order the filters ran. createBlock() keeps only attributes the JS type
 * registers, so an attribute the server registers but the editor does not (e.g. `fontFamily` on core/embed
 * through a server-only support) never reaches a delimiter the editor writes.
 *
 * RECORDS holds one record per WordPress release of the oracle matrix (tests/oracle/versions.json), each of
 * that release's JavaScript (spec/gutenberg-engine/tools/wp-runtime/core-attributes.cjs →
 * reference/wp-<version>-core-attributes.json, generated into this file by tests/oracle/gen-records.php;
 * CommentAttributesTest and OracleRecordsTest keep them equal), each row tied to the block's reference
 * fingerprint like Markup\CoreSave, and picked the same way (the site's wp-block-library version; the JS
 * attribute order changes between releases for unchanged block.json files, since the block-editor hooks add
 * attributes). BLOCKS is the default record (WORDPRESS). order() is applied by the writer to the delimiter
 * attributes of the blocks it makes (Writer::KEY_MAKE); untouched blocks keep their bytes (Tree).
 *
 * Attributes outside the record are kept after the recorded ones in their given order when no core block
 * registers that name in JS (a plugin may add it to core blocks in both registries), and dropped when the
 * name is a core attribute the editor does not register for this block. A block without a record, or with
 * another fingerprint, keeps its attributes as given.
 *
 * Owner: GB-SUPPORTS (P3-M), with GB-WRITER; per-release records GB-ORACLE-CI. Pure except the site's block library
 * version (Markup\Fingerprint::blockLibraryVersion()).
 *
 * @package WPOS\GutenbergEngine\Markup
 */

namespace WPOS\GutenbergEngine\Markup;

defined('ABSPATH') || exit;

final class CommentAttributes
{
    // BEGIN generated records (tests/oracle/gen-records.php; do not edit by hand)
    /** The default record: the WordPress release used without a site (tests/oracle/versions.json `default`). */
    public const WORDPRESS = '7.1.5';

    /** Its wp-block-library script version (wp-includes/assets/script-loader-packages.php). */
    public const BLOCK_LIBRARY = '826956a445520f55109c';

    /** @var array<string, array{block_library: string, blocks: array<string, array{0: string, 1: list<string>}>}> WordPress => [block library, block name => [fingerprint, JS attribute names in order]] */
    public const RECORDS = [
        '6.9.12' => ['block_library' => '07add85f4907907a52e0', 'blocks' => [
            'core/accordion' => ['caaa2eaf2dc0eac1', ['iconPosition', 'showIcon', 'autoclose', 'headingLevel', 'levelOptions', 'align', 'lock', 'anchor', 'ariaLabel', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/accordion-heading' => ['3bc1b87356485558', ['openByDefault', 'title', 'level', 'iconPosition', 'showIcon', 'lock', 'anchor', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/accordion-item' => ['2a1fd802c74d9544', ['openByDefault', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/accordion-panel' => ['09d52647ccbe7078', ['templateLock', 'openByDefault', 'isSelected', 'lock', 'allowedBlocks', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/archives' => ['5347c9d248304979', ['displayAsDropdown', 'showLabel', 'showPostCounts', 'type', 'align', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/audio' => ['975ece146491a4fe', ['blob', 'src', 'caption', 'id', 'autoplay', 'loop', 'preload', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/avatar' => ['51e85adf756799a2', ['userId', 'size', 'isLink', 'linkTarget', 'align', 'lock', 'className', 'borderColor', 'style', 'metadata']],
            'core/block' => ['444da73371cd8100', ['ref', 'content', 'lock', 'metadata']],
            'core/button' => ['07f32d1f643e6179', ['tagName', 'type', 'textAlign', 'url', 'title', 'text', 'linkTarget', 'rel', 'placeholder', 'backgroundColor', 'textColor', 'gradient', 'width', 'lock', 'anchor', 'className', 'borderColor', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/buttons' => ['8ff69f03701ece32', ['align', 'lock', 'anchor', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/calendar' => ['f7ba78045ec558fb', ['month', 'year', 'align', 'lock', 'className', 'backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/categories' => ['bdf6e8a2c9818caa', ['taxonomy', 'displayAsDropdown', 'showHierarchy', 'showPostCounts', 'showOnlyTopLevel', 'showEmpty', 'label', 'showLabel', 'align', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/code' => ['60ed3b03cfa8e784', ['content', 'align', 'lock', 'anchor', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/column' => ['80fcfbc78f70d641', ['verticalAlignment', 'width', 'templateLock', 'lock', 'allowedBlocks', 'anchor', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/columns' => ['96a9fda78c64f886', ['verticalAlignment', 'isStackedOnMobile', 'templateLock', 'align', 'lock', 'anchor', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/comment-author-name' => ['8249109d386baa38', ['isLink', 'linkTarget', 'textAlign', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/comment-content' => ['7765162ec2c8482c', ['textAlign', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/comment-date' => ['ae687879e705e111', ['format', 'isLink', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/comment-edit-link' => ['c19b4a75f0ad64e0', ['linkTarget', 'textAlign', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/comment-reply-link' => ['96f661cee1f0e96c', ['textAlign', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/comment-template' => ['5ebb9aa529dd428b', ['align', 'lock', 'className', 'borderColor', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/comments' => ['4340d60fbc837c99', ['tagName', 'legacy', 'align', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/comments-pagination' => ['840de73e69b0217e', ['paginationArrow', 'align', 'lock', 'className', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/comments-pagination-next' => ['fd2b2cfcd30f6ee3', ['label', 'lock', 'className', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/comments-pagination-numbers' => ['411564b6bb3585e3', ['lock', 'className', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/comments-pagination-previous' => ['fd2b2cfcd30f6ee3', ['label', 'lock', 'className', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/comments-title' => ['30b51d1cb86d682f', ['textAlign', 'showPostTitle', 'showCommentsCount', 'level', 'levelOptions', 'align', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/cover' => ['3fc2de8d353659e1', ['url', 'useFeaturedImage', 'id', 'alt', 'hasParallax', 'isRepeated', 'dimRatio', 'overlayColor', 'customOverlayColor', 'isUserOverlayColor', 'backgroundType', 'focalPoint', 'minHeight', 'minHeightUnit', 'gradient', 'customGradient', 'contentPosition', 'isDark', 'templateLock', 'tagName', 'sizeSlug', 'poster', 'align', 'lock', 'allowedBlocks', 'anchor', 'className', 'borderColor', 'backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/details' => ['3e9bc822cf0b9689', ['showContent', 'summary', 'name', 'placeholder', 'align', 'lock', 'allowedBlocks', 'anchor', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/embed' => ['c77ed3a33fa980df', ['url', 'caption', 'type', 'providerNameSlug', 'allowResponsive', 'responsive', 'previewable', 'align', 'lock', 'className', 'style', 'metadata']],
            'core/file' => ['fe6dd7bcf52c58bd', ['id', 'blob', 'href', 'fileId', 'fileName', 'textLinkHref', 'textLinkTarget', 'showDownloadButton', 'downloadButtonText', 'displayPreview', 'previewHeight', 'align', 'lock', 'anchor', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'style', 'metadata']],
            'core/footnotes' => ['dc2decab80cd3dff', ['lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/gallery' => ['2213b52a6c293a94', ['images', 'ids', 'shortCodeTransforms', 'columns', 'caption', 'imageCrop', 'randomOrder', 'fixedHeight', 'linkTarget', 'linkTo', 'sizeSlug', 'allowResize', 'aspectRatio', 'align', 'lock', 'anchor', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'style', 'layout', 'metadata']],
            'core/group' => ['3f7b71ed6afd767f', ['tagName', 'templateLock', 'align', 'lock', 'allowedBlocks', 'anchor', 'ariaLabel', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'settings', 'layout', 'metadata']],
            'core/heading' => ['1eeb6883e8e21c78', ['textAlign', 'content', 'level', 'levelOptions', 'placeholder', 'align', 'lock', 'anchor', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'fitText', 'style', 'metadata']],
            'core/home-link' => ['e7a3f0a266d0b557', ['label', 'lock', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/html' => ['065e29b191e3db4c', ['content', 'lock', 'metadata']],
            'core/image' => ['fdf7bec77c24629c', ['blob', 'url', 'alt', 'caption', 'lightbox', 'title', 'href', 'rel', 'linkClass', 'id', 'width', 'height', 'aspectRatio', 'scale', 'sizeSlug', 'linkDestination', 'linkTarget', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/latest-comments' => ['5064030ec95de4a3', ['commentsToShow', 'displayAvatar', 'displayDate', 'displayExcerpt', 'align', 'lock', 'className', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/latest-posts' => ['a72fbe753ebbe4aa', ['categories', 'selectedAuthor', 'postsToShow', 'displayPostContent', 'displayPostContentRadio', 'excerptLength', 'displayAuthor', 'displayPostDate', 'postLayout', 'columns', 'order', 'orderBy', 'displayFeaturedImage', 'featuredImageAlign', 'featuredImageSizeSlug', 'featuredImageSizeWidth', 'featuredImageSizeHeight', 'addLinkToFeaturedImage', 'align', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/legacy-widget' => ['5461e9467bcaa55f', ['id', 'idBase', 'instance', 'lock', 'className', 'metadata']],
            'core/list' => ['048f9b25eeda395f', ['ordered', 'values', 'type', 'start', 'reversed', 'placeholder', 'lock', 'anchor', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/list-item' => ['da554f15f59a77f4', ['placeholder', 'content', 'lock', 'anchor', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/loginout' => ['a1619cfd2c7ffc7e', ['displayLoginAsForm', 'redirectToCurrent', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/math' => ['b6b8d94e2563bd4d', ['latex', 'mathML', 'lock', 'className', 'metadata']],
            'core/media-text' => ['8a8a7d56d1db7632', ['align', 'mediaAlt', 'mediaPosition', 'mediaId', 'mediaUrl', 'mediaLink', 'linkDestination', 'linkTarget', 'href', 'rel', 'linkClass', 'mediaType', 'mediaWidth', 'mediaSizeSlug', 'isStackedOnMobile', 'verticalAlignment', 'imageFill', 'focalPoint', 'useFeaturedImage', 'lock', 'allowedBlocks', 'anchor', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/missing' => ['816dace9ba387714', ['originalName', 'originalUndelimitedContent', 'originalContent', 'lock', 'metadata']],
            'core/more' => ['71e3948c58f72d1a', ['customText', 'noTeaser', 'lock', 'metadata']],
            'core/navigation' => ['b694b894f8c0c1be', ['ref', 'textColor', 'customTextColor', 'rgbTextColor', 'backgroundColor', 'customBackgroundColor', 'rgbBackgroundColor', 'showSubmenuIcon', 'openSubmenusOnClick', 'overlayMenu', 'icon', 'hasIcon', '__unstableLocation', 'overlayBackgroundColor', 'customOverlayBackgroundColor', 'overlayTextColor', 'customOverlayTextColor', 'maxNestingLevel', 'templateLock', 'align', 'lock', 'ariaLabel', 'className', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/navigation-link' => ['c599c978a6e8c8bd', ['label', 'type', 'description', 'rel', 'id', 'opensInNewTab', 'url', 'title', 'kind', 'isTopLevelLink', 'lock', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/navigation-submenu' => ['33386eaf563f7ce3', ['label', 'type', 'description', 'rel', 'id', 'opensInNewTab', 'url', 'title', 'kind', 'isTopLevelItem', 'lock', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/nextpage' => ['a6a933d658dd9981', ['lock', 'metadata']],
            'core/page-list' => ['75989f551fc6edfd', ['parentPageID', 'isNested', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/page-list-item' => ['daed6a6afbf10cd3', ['id', 'label', 'title', 'link', 'hasChildren', 'lock', 'className', 'metadata']],
            'core/paragraph' => ['4d44e6473054ea5c', ['align', 'content', 'dropCap', 'placeholder', 'direction', 'lock', 'anchor', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'fitText', 'style', 'metadata']],
            'core/pattern' => ['c827d30903a5759a', ['slug', 'lock', 'className', 'metadata']],
            'core/post-author' => ['d4a0c30c8913bf49', ['textAlign', 'avatarSize', 'showAvatar', 'showBio', 'byline', 'isLink', 'linkTarget', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/post-author-biography' => ['49a2370540e67526', ['textAlign', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/post-author-name' => ['bc6fb24763d6c203', ['textAlign', 'isLink', 'linkTarget', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/post-comments-count' => ['d8d0074b50437d30', ['textAlign', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/post-comments-form' => ['fc81f0cb85ae3931', ['textAlign', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontSize', 'style', 'metadata']],
            'core/post-comments-link' => ['566e7a4705f92ebc', ['textAlign', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/post-content' => ['1cfb0ae0291e0677', ['tagName', 'align', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/post-date' => ['8a295ad791a273d2', ['datetime', 'textAlign', 'format', 'isLink', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/post-excerpt' => ['8a8c1a0ab907b5e2', ['textAlign', 'moreText', 'showMoreOnNewLine', 'excerptLength', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/post-featured-image' => ['dfb2393503c4cb31', ['isLink', 'aspectRatio', 'width', 'height', 'scale', 'sizeSlug', 'rel', 'linkTarget', 'overlayColor', 'customOverlayColor', 'dimRatio', 'gradient', 'customGradient', 'useFirstImageFromPost', 'align', 'lock', 'className', 'borderColor', 'style', 'metadata']],
            'core/post-navigation-link' => ['02a6539a2fbf02ae', ['textAlign', 'type', 'label', 'showTitle', 'linkLabel', 'arrow', 'taxonomy', 'lock', 'className', 'backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/post-template' => ['7963807c2e5e5f9d', ['align', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/post-terms' => ['a01d561f98af773a', ['term', 'textAlign', 'separator', 'prefix', 'suffix', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/post-time-to-read' => ['9a1b8a952ddc86ef', ['textAlign', 'displayAsRange', 'displayMode', 'averageReadingSpeed', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/post-title' => ['2c2765ad2a830e80', ['textAlign', 'level', 'levelOptions', 'isLink', 'rel', 'linkTarget', 'align', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/preformatted' => ['0b817471ec49a279', ['content', 'lock', 'anchor', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/pullquote' => ['d1d5f9761b7542aa', ['value', 'citation', 'textAlign', 'align', 'lock', 'anchor', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/query' => ['93e39c598994bea2', ['queryId', 'query', 'tagName', 'namespace', 'enhancedPagination', 'align', 'lock', 'className', 'layout', 'metadata']],
            'core/query-no-results' => ['b3df3763bf875b0f', ['align', 'lock', 'className', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/query-pagination' => ['9aa68efaa89230a2', ['paginationArrow', 'showLabel', 'align', 'lock', 'className', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/query-pagination-next' => ['e9acff24d712e68b', ['label', 'lock', 'className', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/query-pagination-numbers' => ['4314721a4e2fe021', ['midSize', 'lock', 'className', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/query-pagination-previous' => ['e9acff24d712e68b', ['label', 'lock', 'className', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/query-title' => ['5a03d182a498bdd0', ['type', 'textAlign', 'level', 'levelOptions', 'showPrefix', 'showSearchTerm', 'align', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/query-total' => ['45b3d605d47ce117', ['displayType', 'align', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/quote' => ['aa50497286ea68e5', ['value', 'citation', 'textAlign', 'align', 'lock', 'allowedBlocks', 'anchor', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/read-more' => ['d7652bdb5932785b', ['content', 'linkTarget', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/rss' => ['1555d3bae2d6949e', ['columns', 'blockLayout', 'feedURL', 'itemsToShow', 'displayExcerpt', 'displayAuthor', 'displayDate', 'excerptLength', 'openInNewTab', 'rel', 'align', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'style', 'metadata']],
            'core/search' => ['8d16d778989948a3', ['label', 'showLabel', 'placeholder', 'width', 'widthUnit', 'buttonText', 'buttonPosition', 'buttonUseIcon', 'query', 'isSearchFieldHidden', 'align', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/separator' => ['17e2342157a4c717', ['opacity', 'tagName', 'align', 'lock', 'anchor', 'className', 'backgroundColor', 'textColor', 'gradient', 'style', 'metadata']],
            'core/shortcode' => ['df2d6d638438377f', ['text', 'lock', 'metadata']],
            'core/site-logo' => ['3f71774337b75dda', ['width', 'isLink', 'linkTarget', 'shouldSyncIcon', 'align', 'lock', 'className', 'style', 'metadata']],
            'core/site-tagline' => ['71bc1dcf3b461cd2', ['textAlign', 'level', 'levelOptions', 'align', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/site-title' => ['22d371c98a29f610', ['level', 'levelOptions', 'textAlign', 'isLink', 'linkTarget', 'align', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/social-link' => ['d80a3624eedd8ab2', ['url', 'service', 'label', 'rel', 'lock', 'className', 'metadata']],
            'core/social-links' => ['160fa6b75166a31f', ['iconColor', 'customIconColor', 'iconColorValue', 'iconBackgroundColor', 'customIconBackgroundColor', 'iconBackgroundColorValue', 'openInNewTab', 'showLabels', 'size', 'align', 'lock', 'anchor', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'style', 'layout', 'metadata']],
            'core/spacer' => ['72ddaf05b060b7ad', ['height', 'width', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/table' => ['9f823b39b1e4cbf3', ['hasFixedLayout', 'caption', 'head', 'body', 'foot', 'align', 'lock', 'anchor', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/tag-cloud' => ['7e28857689470b71', ['numberOfTags', 'taxonomy', 'showTagCounts', 'smallestFontSize', 'largestFontSize', 'align', 'lock', 'className', 'borderColor', 'fontFamily', 'style', 'metadata']],
            'core/template-part' => ['0b4ef41b3dfff78a', ['slug', 'theme', 'tagName', 'area', 'align', 'lock', 'className', 'metadata']],
            'core/term-count' => ['746ed89828aa394a', ['bracketType', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/term-description' => ['44f87fe31b4044b2', ['textAlign', 'align', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/term-name' => ['eca0bb2e2115f759', ['textAlign', 'level', 'isLink', 'align', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/term-template' => ['38742fe5731a0794', ['align', 'lock', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/terms-query' => ['dd7e1b6d8c904b8a', ['termQuery', 'tagName', 'align', 'lock', 'className', 'layout', 'metadata']],
            'core/text-columns' => ['6d162becc4ae65d7', ['content', 'columns', 'width', 'lock', 'className', 'metadata']],
            'core/verse' => ['dd4d96dacf8c8f83', ['content', 'textAlign', 'lock', 'anchor', 'className', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/video' => ['ca5cee71db30f44a', ['autoplay', 'caption', 'controls', 'id', 'loop', 'muted', 'poster', 'preload', 'blob', 'src', 'playsInline', 'tracks', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/widget-group' => ['73a90f69b01f29a7', ['title', 'lock', 'className', 'metadata']],
        ]],
        '7.0.9' => ['block_library' => '2284246f3f0c77743e04', 'blocks' => [
            'core/accordion' => ['e1914a602c89c01b', ['iconPosition', 'showIcon', 'autoclose', 'headingLevel', 'levelOptions', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'ariaLabel', 'className', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/accordion-heading' => ['3bc1b87356485558', ['openByDefault', 'title', 'level', 'iconPosition', 'showIcon', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/accordion-item' => ['2a1fd802c74d9544', ['openByDefault', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'className', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/accordion-panel' => ['e37c080be9384c3f', ['templateLock', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'allowedBlocks', 'className', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/archives' => ['eb5766223b802048', ['displayAsDropdown', 'showLabel', 'showPostCounts', 'type', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/audio' => ['975ece146491a4fe', ['blob', 'src', 'caption', 'id', 'autoplay', 'loop', 'preload', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/avatar' => ['9c7826c5663a099f', ['userId', 'size', 'isLink', 'linkTarget', 'borderColor', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/block' => ['8c37f8a38c2a6b88', ['ref', 'content', 'lock', 'metadata']],
            'core/breadcrumbs' => ['505807ffb9f8303e', ['prefersTaxonomy', 'separator', 'showHomeItem', 'showCurrentItem', 'showOnHomePage', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/button' => ['14ddc3974fd2f36f', ['tagName', 'type', 'url', 'title', 'text', 'linkTarget', 'rel', 'placeholder', 'backgroundColor', 'textColor', 'gradient', 'width', 'borderColor', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/buttons' => ['8959407629778384', ['borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/calendar' => ['5adf35cdea88886e', ['month', 'year', 'backgroundColor', 'textColor', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/categories' => ['5caff63cc9424be0', ['taxonomy', 'displayAsDropdown', 'showHierarchy', 'showPostCounts', 'showOnlyTopLevel', 'showEmpty', 'label', 'showLabel', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/code' => ['60ed3b03cfa8e784', ['content', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/column' => ['80fcfbc78f70d641', ['verticalAlignment', 'width', 'templateLock', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'allowedBlocks', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/columns' => ['96a9fda78c64f886', ['verticalAlignment', 'isStackedOnMobile', 'templateLock', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/comment-author-name' => ['1ae24bfba65598d1', ['isLink', 'linkTarget', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/comment-content' => ['74d71831043f8196', ['borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/comment-date' => ['e630d3e5bffeec8c', ['format', 'isLink', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/comment-edit-link' => ['87842c8f39121a9f', ['linkTarget', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/comment-reply-link' => ['b70545e495157621', ['borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/comment-template' => ['bbfbdaa12a7045eb', ['borderColor', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/comments' => ['506f87af45587bde', ['tagName', 'legacy', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/comments-pagination' => ['6bbec6be6a274a49', ['paginationArrow', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/comments-pagination-next' => ['76279aa962dae1c2', ['label', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/comments-pagination-numbers' => ['6b6ddc9ccccb4e64', ['backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/comments-pagination-previous' => ['76279aa962dae1c2', ['label', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/comments-title' => ['35edef7ad3b369f7', ['showPostTitle', 'showCommentsCount', 'level', 'levelOptions', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/cover' => ['3fc2de8d353659e1', ['url', 'useFeaturedImage', 'id', 'alt', 'hasParallax', 'isRepeated', 'dimRatio', 'overlayColor', 'customOverlayColor', 'isUserOverlayColor', 'backgroundType', 'focalPoint', 'minHeight', 'minHeightUnit', 'gradient', 'customGradient', 'contentPosition', 'isDark', 'templateLock', 'tagName', 'sizeSlug', 'poster', 'borderColor', 'backgroundColor', 'textColor', 'align', 'lock', 'allowedBlocks', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/details' => ['3e9bc822cf0b9689', ['showContent', 'summary', 'name', 'placeholder', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'allowedBlocks', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/embed' => ['9f1a4ca5777d7301', ['url', 'caption', 'type', 'providerNameSlug', 'allowResponsive', 'responsive', 'previewable', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/file' => ['fe6dd7bcf52c58bd', ['id', 'blob', 'href', 'fileId', 'fileName', 'textLinkHref', 'textLinkTarget', 'showDownloadButton', 'downloadButtonText', 'displayPreview', 'previewHeight', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/footnotes' => ['e2754ebbbff9d2ed', ['borderColor', 'backgroundColor', 'textColor', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/gallery' => ['d6a68883b413fc1c', ['images', 'ids', 'navigationButtonType', 'shortCodeTransforms', 'columns', 'caption', 'imageCrop', 'randomOrder', 'fixedHeight', 'linkTarget', 'linkTo', 'sizeSlug', 'allowResize', 'aspectRatio', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'style', 'layout', 'metadata']],
            'core/group' => ['3f7b71ed6afd767f', ['tagName', 'templateLock', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'allowedBlocks', 'anchor', 'ariaLabel', 'className', 'fontFamily', 'fontSize', 'style', 'settings', 'layout', 'metadata']],
            'core/heading' => ['66b3c44a779d7fc6', ['content', 'level', 'levelOptions', 'placeholder', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'fitText', 'style', 'metadata']],
            'core/home-link' => ['5266e06b668d16d3', ['label', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/html' => ['d64cdf96131d6a65', ['content', 'lock', 'metadata']],
            'core/icon' => ['91fdd343a15e80d3', ['icon', 'borderColor', 'backgroundColor', 'textColor', 'align', 'lock', 'anchor', 'ariaLabel', 'className', 'style', 'metadata']],
            'core/image' => ['d4d7138525a152d8', ['blob', 'url', 'alt', 'caption', 'lightbox', 'title', 'href', 'rel', 'linkClass', 'id', 'width', 'height', 'aspectRatio', 'scale', 'focalPoint', 'sizeSlug', 'linkDestination', 'linkTarget', 'borderColor', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/latest-comments' => ['a0ed2b6cb1670fdd', ['commentsToShow', 'displayAvatar', 'displayDate', 'displayContent', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/latest-posts' => ['3e4a61e34f2ad1d2', ['categories', 'selectedAuthor', 'postsToShow', 'displayPostContent', 'displayPostContentRadio', 'excerptLength', 'displayAuthor', 'displayPostDate', 'postLayout', 'columns', 'order', 'orderBy', 'displayFeaturedImage', 'featuredImageAlign', 'featuredImageSizeSlug', 'featuredImageSizeWidth', 'featuredImageSizeHeight', 'addLinkToFeaturedImage', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/legacy-widget' => ['5461e9467bcaa55f', ['id', 'idBase', 'instance', 'lock', 'className', 'style', 'metadata']],
            'core/list' => ['ba486c06eaf6c83c', ['ordered', 'values', 'type', 'start', 'reversed', 'placeholder', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/list-item' => ['da554f15f59a77f4', ['placeholder', 'content', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/loginout' => ['7954c829cf45f2d0', ['displayLoginAsForm', 'redirectToCurrent', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/math' => ['0eb3fbcd9015e874', ['latex', 'mathML', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontSize', 'style', 'metadata']],
            'core/media-text' => ['8a8a7d56d1db7632', ['align', 'mediaAlt', 'mediaPosition', 'mediaId', 'mediaUrl', 'mediaLink', 'linkDestination', 'linkTarget', 'href', 'rel', 'linkClass', 'mediaType', 'mediaWidth', 'mediaSizeSlug', 'isStackedOnMobile', 'verticalAlignment', 'imageFill', 'focalPoint', 'useFeaturedImage', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'allowedBlocks', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/missing' => ['a2db5ef086c87913', ['originalName', 'originalUndelimitedContent', 'originalContent', 'lock', 'metadata']],
            'core/more' => ['24c18c6749c0066d', ['customText', 'noTeaser', 'lock', 'metadata']],
            'core/navigation' => ['9720349ee2d36bb2', ['ref', 'textColor', 'customTextColor', 'rgbTextColor', 'backgroundColor', 'customBackgroundColor', 'rgbBackgroundColor', 'showSubmenuIcon', 'submenuVisibility', 'overlayMenu', 'overlay', 'icon', 'hasIcon', '__unstableLocation', 'overlayBackgroundColor', 'customOverlayBackgroundColor', 'overlayTextColor', 'customOverlayTextColor', 'maxNestingLevel', 'templateLock', 'align', 'lock', 'anchor', 'ariaLabel', 'className', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/navigation-link' => ['5db793226a50aa1c', ['label', 'type', 'description', 'rel', 'id', 'opensInNewTab', 'url', 'title', 'kind', 'isTopLevelLink', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/navigation-overlay-close' => ['0302725c905ef7c0', ['displayMode', 'text', 'backgroundColor', 'textColor', 'lock', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/navigation-submenu' => ['9ef9d79a518495d1', ['label', 'type', 'description', 'rel', 'id', 'opensInNewTab', 'url', 'title', 'kind', 'isTopLevelItem', 'isParentSubmenu', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/nextpage' => ['5031438235e6aaa2', ['lock', 'metadata']],
            'core/page-list' => ['c2066f79eee09685', ['parentPageID', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/page-list-item' => ['5a74305b8cd0d4de', ['id', 'label', 'title', 'link', 'hasChildren', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/paragraph' => ['c99468c7733fe4df', ['content', 'dropCap', 'placeholder', 'direction', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'fitText', 'style', 'metadata']],
            'core/pattern' => ['c827d30903a5759a', ['slug', 'lock', 'className', 'style', 'metadata']],
            'core/post-author' => ['37461531d0d23c3a', ['textAlign', 'avatarSize', 'showAvatar', 'showBio', 'byline', 'isLink', 'linkTarget', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/post-author-biography' => ['14269fc36ddec08e', ['borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/post-author-name' => ['7b5f4556c7db8035', ['isLink', 'linkTarget', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/post-comments-count' => ['04d2dc470f40cc04', ['borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/post-comments-form' => ['a5f14145059f4681', ['borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontSize', 'style', 'metadata']],
            'core/post-comments-link' => ['123cd269296df575', ['borderColor', 'backgroundColor', 'textColor', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/post-content' => ['117410c71bd5bcf4', ['tagName', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/post-date' => ['d306e10fbb24da95', ['datetime', 'textAlign', 'format', 'isLink', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/post-excerpt' => ['b27aa04a6054430e', ['textAlign', 'moreText', 'showMoreOnNewLine', 'excerptLength', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/post-featured-image' => ['9c2b01e2c6b1592b', ['isLink', 'aspectRatio', 'width', 'height', 'scale', 'sizeSlug', 'rel', 'linkTarget', 'overlayColor', 'customOverlayColor', 'dimRatio', 'gradient', 'customGradient', 'useFirstImageFromPost', 'borderColor', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/post-navigation-link' => ['fcea258c3399248f', ['textAlign', 'type', 'label', 'showTitle', 'linkLabel', 'arrow', 'taxonomy', 'backgroundColor', 'textColor', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/post-template' => ['f1583d8548da1921', ['borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/post-terms' => ['263a2ed9b7550fe5', ['term', 'separator', 'prefix', 'suffix', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/post-time-to-read' => ['9affade8d5919c7f', ['displayAsRange', 'displayMode', 'averageReadingSpeed', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/post-title' => ['a67a080213c3b059', ['textAlign', 'level', 'levelOptions', 'isLink', 'rel', 'linkTarget', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/preformatted' => ['0b817471ec49a279', ['content', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/pullquote' => ['d1d5f9761b7542aa', ['value', 'citation', 'textAlign', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/query' => ['c1d1fdc87417efe5', ['queryId', 'query', 'tagName', 'namespace', 'enhancedPagination', 'align', 'lock', 'anchor', 'className', 'style', 'layout', 'metadata']],
            'core/query-no-results' => ['0931cedc7ff7a2df', ['backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/query-pagination' => ['60dcf2eaac069da1', ['paginationArrow', 'showLabel', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/query-pagination-next' => ['7c7c9f1573514e37', ['label', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/query-pagination-numbers' => ['fbe4eb850fefd133', ['midSize', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/query-pagination-previous' => ['7c7c9f1573514e37', ['label', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/query-title' => ['2934f2c17cdf020b', ['type', 'textAlign', 'level', 'levelOptions', 'showPrefix', 'showSearchTerm', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/query-total' => ['b11af0061f9c644a', ['displayType', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/quote' => ['aa50497286ea68e5', ['value', 'citation', 'textAlign', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'allowedBlocks', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/read-more' => ['350097e13d9e2d67', ['content', 'linkTarget', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/rss' => ['1afa9a50d9bc958f', ['columns', 'blockLayout', 'feedURL', 'itemsToShow', 'displayExcerpt', 'displayAuthor', 'displayDate', 'excerptLength', 'openInNewTab', 'rel', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/search' => ['1418e18b3d11a5e1', ['label', 'showLabel', 'placeholder', 'width', 'widthUnit', 'buttonText', 'buttonPosition', 'buttonUseIcon', 'query', 'isSearchFieldHidden', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/separator' => ['17e2342157a4c717', ['opacity', 'tagName', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/shortcode' => ['328dd1c387bb1eaf', ['text', 'lock', 'metadata']],
            'core/site-logo' => ['84f1bcd397fec305', ['width', 'isLink', 'linkTarget', 'shouldSyncIcon', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/site-tagline' => ['f6934b985a674dfe', ['textAlign', 'level', 'levelOptions', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/site-title' => ['a7d307131430e2b1', ['level', 'levelOptions', 'textAlign', 'isLink', 'linkTarget', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/social-link' => ['fa5ddc760ea6dcb8', ['url', 'service', 'label', 'rel', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/social-links' => ['df272721ecad1ee7', ['iconColor', 'customIconColor', 'iconColorValue', 'iconBackgroundColor', 'customIconBackgroundColor', 'iconBackgroundColorValue', 'openInNewTab', 'showLabels', 'size', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'style', 'layout', 'metadata']],
            'core/spacer' => ['72ddaf05b060b7ad', ['height', 'width', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/table' => ['9f823b39b1e4cbf3', ['hasFixedLayout', 'caption', 'head', 'body', 'foot', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/tag-cloud' => ['962fb9fc1769e452', ['numberOfTags', 'taxonomy', 'showTagCounts', 'smallestFontSize', 'largestFontSize', 'borderColor', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'style', 'metadata']],
            'core/template-part' => ['0b4ef41b3dfff78a', ['slug', 'theme', 'tagName', 'area', 'align', 'lock', 'className', 'style', 'metadata']],
            'core/term-count' => ['91bfcb9d319bfb56', ['bracketType', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/term-description' => ['ac4c31d74ef3b4a2', ['borderColor', 'backgroundColor', 'textColor', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/term-name' => ['9fdaaee150da9c68', ['textAlign', 'level', 'isLink', 'levelOptions', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/term-template' => ['5a95538e7d42c35f', ['borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'layout', 'metadata']],
            'core/terms-query' => ['698010c286732455', ['termQuery', 'tagName', 'align', 'lock', 'anchor', 'className', 'style', 'layout', 'metadata']],
            'core/text-columns' => ['6d162becc4ae65d7', ['content', 'columns', 'width', 'lock', 'className', 'style', 'metadata']],
            'core/verse' => ['1cb95ad69f9e8a93', ['content', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'lock', 'anchor', 'className', 'fontFamily', 'fontSize', 'style', 'metadata']],
            'core/video' => ['ca5cee71db30f44a', ['autoplay', 'caption', 'controls', 'id', 'loop', 'muted', 'poster', 'preload', 'blob', 'src', 'playsInline', 'tracks', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/widget-group' => ['73a90f69b01f29a7', ['title', 'lock', 'className', 'style', 'metadata']],
        ]],
        '7.1.5' => ['block_library' => '826956a445520f55109c', 'blocks' => [
            'core/accordion' => ['c20c998377c22894', ['iconPosition', 'showIcon', 'autoclose', 'headingLevel', 'levelOptions', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'ariaLabel', 'className', 'style', 'layout', 'metadata']],
            'core/accordion-heading' => ['3bc1b87356485558', ['openByDefault', 'title', 'level', 'iconPosition', 'showIcon', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/accordion-item' => ['5fdae0e6f594bc46', ['openByDefault', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'className', 'style', 'layout', 'metadata']],
            'core/accordion-panel' => ['e37c080be9384c3f', ['templateLock', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'allowedBlocks', 'className', 'style', 'layout', 'metadata']],
            'core/archives' => ['eb5766223b802048', ['displayAsDropdown', 'showLabel', 'showPostCounts', 'type', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/audio' => ['975ece146491a4fe', ['blob', 'src', 'caption', 'id', 'autoplay', 'loop', 'preload', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/avatar' => ['9c7826c5663a099f', ['userId', 'size', 'isLink', 'linkTarget', 'borderColor', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/block' => ['8c37f8a38c2a6b88', ['ref', 'content', 'lock', 'metadata']],
            'core/breadcrumbs' => ['505807ffb9f8303e', ['prefersTaxonomy', 'separator', 'showHomeItem', 'showCurrentItem', 'showOnHomePage', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/button' => ['93e4d02d0940988a', ['tagName', 'type', 'url', 'title', 'text', 'linkTarget', 'rel', 'placeholder', 'backgroundColor', 'textColor', 'gradient', 'borderColor', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/buttons' => ['8959407629778384', ['borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'layout', 'metadata']],
            'core/calendar' => ['5adf35cdea88886e', ['month', 'year', 'backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/categories' => ['5caff63cc9424be0', ['taxonomy', 'displayAsDropdown', 'showHierarchy', 'showPostCounts', 'showOnlyTopLevel', 'showEmpty', 'label', 'showLabel', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/code' => ['60ed3b03cfa8e784', ['content', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/column' => ['80fcfbc78f70d641', ['verticalAlignment', 'width', 'templateLock', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'allowedBlocks', 'anchor', 'className', 'style', 'layout', 'metadata']],
            'core/columns' => ['96a9fda78c64f886', ['verticalAlignment', 'isStackedOnMobile', 'templateLock', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'layout', 'metadata']],
            'core/comment-author-name' => ['1ae24bfba65598d1', ['isLink', 'linkTarget', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/comment-content' => ['74d71831043f8196', ['borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/comment-date' => ['e630d3e5bffeec8c', ['format', 'isLink', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/comment-edit-link' => ['87842c8f39121a9f', ['linkTarget', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/comment-reply-link' => ['b70545e495157621', ['borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/comment-template' => ['bbfbdaa12a7045eb', ['borderColor', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/comments' => ['506f87af45587bde', ['tagName', 'legacy', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/comments-pagination' => ['6bbec6be6a274a49', ['paginationArrow', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'layout', 'metadata']],
            'core/comments-pagination-next' => ['76279aa962dae1c2', ['label', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/comments-pagination-numbers' => ['6b6ddc9ccccb4e64', ['backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/comments-pagination-previous' => ['76279aa962dae1c2', ['label', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/comments-title' => ['35edef7ad3b369f7', ['showPostTitle', 'showCommentsCount', 'level', 'levelOptions', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/cover' => ['3315225502413276', ['url', 'useFeaturedImage', 'id', 'alt', 'hasParallax', 'isRepeated', 'dimRatio', 'overlayColor', 'customOverlayColor', 'isUserOverlayColor', 'backgroundType', 'focalPoint', 'minHeight', 'minHeightUnit', 'gradient', 'customGradient', 'contentPosition', 'isDark', 'templateLock', 'tagName', 'sizeSlug', 'poster', 'allowedVideoProviders', 'borderColor', 'backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'align', 'lock', 'allowedBlocks', 'anchor', 'className', 'style', 'layout', 'metadata']],
            'core/details' => ['3e9bc822cf0b9689', ['showContent', 'summary', 'name', 'placeholder', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'allowedBlocks', 'anchor', 'className', 'style', 'layout', 'metadata']],
            'core/embed' => ['9f1a4ca5777d7301', ['url', 'caption', 'type', 'providerNameSlug', 'allowResponsive', 'responsive', 'previewable', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/file' => ['fe6dd7bcf52c58bd', ['id', 'blob', 'href', 'fileId', 'fileName', 'textLinkHref', 'textLinkTarget', 'showDownloadButton', 'downloadButtonText', 'displayPreview', 'previewHeight', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/footnotes' => ['e2754ebbbff9d2ed', ['borderColor', 'backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/freeform' => ['c0278c9711b27c29', ['content', 'lock', 'metadata']],
            'core/gallery' => ['1c0d52ed55f6ca59', ['images', 'ids', 'dynamicContent', 'navigationButtonType', 'shortCodeTransforms', 'columns', 'caption', 'imageCrop', 'randomOrder', 'fixedHeight', 'linkTarget', 'linkTo', 'sizeSlug', 'allowResize', 'aspectRatio', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'style', 'layout', 'metadata']],
            'core/group' => ['5882407e76f1979d', ['tagName', 'templateLock', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'allowedBlocks', 'anchor', 'ariaLabel', 'className', 'style', 'settings', 'layout', 'metadata']],
            'core/heading' => ['66b3c44a779d7fc6', ['content', 'level', 'levelOptions', 'placeholder', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'fitText', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/home-link' => ['ae7600a627538ea4', ['label', 'opensInNewTab', 'description', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/html' => ['2bf51b52ff2bbf30', ['content', 'lock', 'metadata']],
            'core/icon' => ['604509b016991c2e', ['icon', 'flipHorizontal', 'flipVertical', 'rotation', 'borderColor', 'backgroundColor', 'textColor', 'align', 'lock', 'anchor', 'ariaLabel', 'className', 'style', 'metadata']],
            'core/image' => ['31c98617edb1d899', ['blob', 'url', 'alt', 'caption', 'lightbox', 'title', 'href', 'rel', 'linkClass', 'id', 'width', 'height', 'aspectRatio', 'scale', 'focalPoint', 'sizeSlug', 'linkDestination', 'linkTarget', 'isDecorative', 'borderColor', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/latest-comments' => ['a0ed2b6cb1670fdd', ['commentsToShow', 'displayAvatar', 'displayDate', 'displayContent', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/latest-posts' => ['5d797fef5d26071a', ['categories', 'selectedAuthor', 'postsToShow', 'displayPostContent', 'displayPostContentRadio', 'excerptLength', 'displayAuthor', 'displayPostDate', 'order', 'orderBy', 'displayFeaturedImage', 'featuredImageAlign', 'featuredImageSizeSlug', 'featuredImageSizeWidth', 'featuredImageSizeHeight', 'addLinkToFeaturedImage', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'layout', 'metadata']],
            'core/legacy-widget' => ['5461e9467bcaa55f', ['id', 'idBase', 'instance', 'lock', 'className', 'style', 'metadata']],
            'core/list' => ['ba486c06eaf6c83c', ['ordered', 'values', 'type', 'start', 'reversed', 'placeholder', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/list-item' => ['a72fdf540de39d4b', ['placeholder', 'content', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/loginout' => ['7954c829cf45f2d0', ['displayLoginAsForm', 'redirectToCurrent', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/math' => ['0eb3fbcd9015e874', ['latex', 'mathML', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/media-text' => ['8a8a7d56d1db7632', ['align', 'mediaAlt', 'mediaPosition', 'mediaId', 'mediaUrl', 'mediaLink', 'linkDestination', 'linkTarget', 'href', 'rel', 'linkClass', 'mediaType', 'mediaWidth', 'mediaSizeSlug', 'isStackedOnMobile', 'verticalAlignment', 'imageFill', 'focalPoint', 'useFeaturedImage', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'allowedBlocks', 'anchor', 'className', 'style', 'metadata']],
            'core/missing' => ['a2db5ef086c87913', ['originalName', 'originalUndelimitedContent', 'originalContent', 'lock', 'metadata']],
            'core/more' => ['24c18c6749c0066d', ['customText', 'noTeaser', 'lock', 'metadata']],
            'core/navigation' => ['9720349ee2d36bb2', ['ref', 'textColor', 'customTextColor', 'rgbTextColor', 'backgroundColor', 'customBackgroundColor', 'rgbBackgroundColor', 'showSubmenuIcon', 'submenuVisibility', 'overlayMenu', 'overlay', 'icon', 'hasIcon', '__unstableLocation', 'overlayBackgroundColor', 'customOverlayBackgroundColor', 'overlayTextColor', 'customOverlayTextColor', 'maxNestingLevel', 'templateLock', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'ariaLabel', 'className', 'style', 'layout', 'metadata']],
            'core/navigation-link' => ['4b1e6e7c10323766', ['label', 'type', 'description', 'rel', 'id', 'opensInNewTab', 'url', 'title', 'kind', 'isTopLevelLink', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/navigation-overlay-close' => ['0302725c905ef7c0', ['displayMode', 'text', 'backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'lock', 'className', 'style', 'metadata']],
            'core/navigation-submenu' => ['9ef9d79a518495d1', ['label', 'type', 'description', 'rel', 'id', 'opensInNewTab', 'url', 'title', 'kind', 'isTopLevelItem', 'isParentSubmenu', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/nextpage' => ['5031438235e6aaa2', ['lock', 'metadata']],
            'core/page-list' => ['c2066f79eee09685', ['parentPageID', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/page-list-item' => ['5a74305b8cd0d4de', ['id', 'label', 'title', 'link', 'hasChildren', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/paragraph' => ['c99468c7733fe4df', ['content', 'dropCap', 'placeholder', 'direction', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'fitText', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/pattern' => ['c827d30903a5759a', ['slug', 'lock', 'className', 'style', 'metadata']],
            'core/playlist' => ['2e87f09774f4938c', ['type', 'order', 'showTracklist', 'showImages', 'showPlayButtonArtwork', 'showArtists', 'showNumbers', 'showTrackLength', 'waveformStyle', 'waveformColor', 'waveformGradient', 'waveformBackgroundColor', 'waveformBackgroundGradient', 'caption', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/playlist-track' => ['7fa7a145760d7fa5', ['blob', 'id', 'src', 'type', 'album', 'artist', 'image', 'imageAlt', 'length', 'title', 'lock', 'className', 'style', 'metadata']],
            'core/post-author' => ['37461531d0d23c3a', ['textAlign', 'avatarSize', 'showAvatar', 'showBio', 'byline', 'isLink', 'linkTarget', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/post-author-biography' => ['14269fc36ddec08e', ['borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/post-author-name' => ['7b5f4556c7db8035', ['isLink', 'linkTarget', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/post-comments-count' => ['04d2dc470f40cc04', ['borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/post-comments-form' => ['a5f14145059f4681', ['borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/post-comments-link' => ['123cd269296df575', ['borderColor', 'backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/post-content' => ['3e33edaa446b186e', ['tagName', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'layout', 'metadata']],
            'core/post-date' => ['6aded3851639bdde', ['datetime', 'format', 'isLink', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/post-excerpt' => ['0ebffe9ac8d7774b', ['moreText', 'showMoreOnNewLine', 'excerptLength', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/post-featured-image' => ['3d6c720b1512da38', ['isLink', 'aspectRatio', 'width', 'height', 'scale', 'sizeSlug', 'rel', 'linkTarget', 'overlayColor', 'customOverlayColor', 'dimRatio', 'gradient', 'customGradient', 'useFirstImageFromPost', 'borderColor', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/post-navigation-link' => ['2b268fa2672c5aa5', ['type', 'label', 'showTitle', 'linkLabel', 'arrow', 'taxonomy', 'backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/post-template' => ['f1583d8548da1921', ['borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'layout', 'metadata']],
            'core/post-terms' => ['263a2ed9b7550fe5', ['term', 'separator', 'prefix', 'suffix', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/post-time-to-read' => ['9affade8d5919c7f', ['displayAsRange', 'displayMode', 'averageReadingSpeed', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/post-title' => ['4bf6dd8e6237278f', ['level', 'levelOptions', 'isLink', 'rel', 'linkTarget', 'placeholder', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/preformatted' => ['0b817471ec49a279', ['content', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/pullquote' => ['4a0d93efae4c0ff2', ['value', 'citation', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/query' => ['fa527463c13368b5', ['queryId', 'query', 'tagName', 'namespace', 'enhancedPagination', 'align', 'lock', 'anchor', 'className', 'style', 'layout', 'metadata']],
            'core/query-no-results' => ['0931cedc7ff7a2df', ['backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/query-pagination' => ['60dcf2eaac069da1', ['paginationArrow', 'showLabel', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'layout', 'metadata']],
            'core/query-pagination-next' => ['7c7c9f1573514e37', ['label', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/query-pagination-numbers' => ['fbe4eb850fefd133', ['midSize', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/query-pagination-previous' => ['7c7c9f1573514e37', ['label', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/query-title' => ['76a703a137333b23', ['type', 'level', 'levelOptions', 'showPrefix', 'showSearchTerm', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/query-total' => ['b11af0061f9c644a', ['displayType', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/quote' => ['ae30f96555be86ef', ['value', 'citation', 'textAlign', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'allowedBlocks', 'anchor', 'className', 'style', 'layout', 'metadata']],
            'core/read-more' => ['350097e13d9e2d67', ['content', 'linkTarget', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/rss' => ['1afa9a50d9bc958f', ['columns', 'blockLayout', 'feedURL', 'itemsToShow', 'displayExcerpt', 'displayAuthor', 'displayDate', 'excerptLength', 'openInNewTab', 'rel', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/search' => ['d9dad7721b35e953', ['label', 'showLabel', 'placeholder', 'width', 'widthUnit', 'buttonText', 'buttonPosition', 'buttonUseIcon', 'query', 'tagName', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/separator' => ['17e2342157a4c717', ['opacity', 'tagName', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/shortcode' => ['328dd1c387bb1eaf', ['text', 'lock', 'metadata']],
            'core/site-logo' => ['84f1bcd397fec305', ['width', 'isLink', 'linkTarget', 'shouldSyncIcon', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/site-tagline' => ['6d27057900bc4dc5', ['level', 'levelOptions', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/site-title' => ['895caf0408c0ec16', ['level', 'levelOptions', 'isLink', 'linkTarget', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/social-link' => ['fa5ddc760ea6dcb8', ['url', 'service', 'label', 'rel', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/social-links' => ['df272721ecad1ee7', ['iconColor', 'customIconColor', 'iconColorValue', 'iconBackgroundColor', 'customIconBackgroundColor', 'iconBackgroundColorValue', 'openInNewTab', 'showLabels', 'size', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'style', 'layout', 'metadata']],
            'core/spacer' => ['72ddaf05b060b7ad', ['height', 'width', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/tab-list' => ['120b3c415861245d', ['tabs', 'borderColor', 'backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'lock', 'ariaLabel', 'className', 'style', 'layout', 'metadata']],
            'core/tab-panel' => ['9f6b771e51f6339f', ['label', 'backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'layout', 'metadata']],
            'core/tab-panels' => ['1f2a48503c8684e0', ['borderColor', 'backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'lock', 'className', 'style', 'metadata']],
            'core/table' => ['9f823b39b1e4cbf3', ['hasFixedLayout', 'caption', 'head', 'body', 'foot', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/tabs' => ['bdbcd5a7f5f98f32', ['activeTabIndex', 'editorActiveTabIndex', 'backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'layout', 'metadata']],
            'core/tag-cloud' => ['962fb9fc1769e452', ['numberOfTags', 'taxonomy', 'showTagCounts', 'smallestFontSize', 'largestFontSize', 'borderColor', 'fontFamily', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/template-part' => ['0b4ef41b3dfff78a', ['slug', 'theme', 'tagName', 'area', 'align', 'lock', 'className', 'style', 'metadata']],
            'core/term-count' => ['91bfcb9d319bfb56', ['bracketType', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/term-description' => ['ac4c31d74ef3b4a2', ['borderColor', 'backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/term-name' => ['ae4cd38a33baf3a0', ['level', 'isLink', 'levelOptions', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/term-template' => ['5a95538e7d42c35f', ['borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'layout', 'metadata']],
            'core/terms-query' => ['698010c286732455', ['termQuery', 'tagName', 'align', 'lock', 'anchor', 'className', 'style', 'layout', 'metadata']],
            'core/text-columns' => ['6d162becc4ae65d7', ['content', 'columns', 'width', 'lock', 'className', 'style', 'metadata']],
            'core/verse' => ['29f2740aea7cb5ba', ['content', 'borderColor', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/video' => ['08db5881f0cc80bc', ['autoplay', 'caption', 'controls', 'id', 'loop', 'muted', 'poster', 'preload', 'blob', 'src', 'width', 'height', 'playsInline', 'tracks', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/widget-group' => ['73a90f69b01f29a7', ['title', 'lock', 'className', 'style', 'metadata']],
        ]],
        '7.2' => ['block_library' => '21ec80a559ec3c6c5bf3', 'blocks' => [
            'core/accordion' => ['760e9b365735d5e0', ['iconPosition', 'showIcon', 'autoclose', 'headingLevel', 'levelOptions', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'ariaLabel', 'className', 'borderColor', 'style', 'layout', 'metadata']],
            'core/accordion-heading' => ['f8fcabeaa97f0957', ['openByDefault', 'title', 'level', 'iconPosition', 'showIcon', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/accordion-item' => ['bc2956a3aa747fdb', ['openByDefault', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'className', 'borderColor', 'style', 'layout', 'metadata']],
            'core/accordion-panel' => ['94bd3a9d876b690c', ['templateLock', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'allowedBlocks', 'className', 'borderColor', 'style', 'layout', 'metadata']],
            'core/archives' => ['5eae943ec3513f77', ['displayAsDropdown', 'showLabel', 'showPostCounts', 'type', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/audio' => ['63ee55f048840475', ['blob', 'src', 'caption', 'id', 'autoplay', 'loop', 'preload', 'backgroundColor', 'textColor', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/avatar' => ['4354b47e4a05ab76', ['userId', 'size', 'isLink', 'linkTarget', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/block' => ['ed2fcbcfbf436ee1', ['ref', 'content', 'lock', 'metadata']],
            'core/breadcrumbs' => ['5e4c7cdd47af9a60', ['prefersTaxonomy', 'separator', 'showHomeItem', 'showCurrentItem', 'showOnHomePage', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/button' => ['07d99fc868438d42', ['tagName', 'type', 'url', 'title', 'text', 'linkTarget', 'rel', 'placeholder', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/buttons' => ['13ebaf75095f2d4d', ['backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'layout', 'metadata']],
            'core/calendar' => ['5adf35cdea88886e', ['month', 'year', 'backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/categories' => ['96860657ecbde6ec', ['taxonomy', 'displayAsDropdown', 'showHierarchy', 'showPostCounts', 'showOnlyTopLevel', 'showEmpty', 'label', 'showLabel', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/code' => ['3f37b0d89a4bdc05', ['content', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/column' => ['35de89e3fbb29c10', ['verticalAlignment', 'width', 'templateLock', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'allowedBlocks', 'anchor', 'className', 'borderColor', 'style', 'layout', 'metadata']],
            'core/columns' => ['172f1f1d612b0953', ['verticalAlignment', 'isStackedOnMobile', 'templateLock', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'layout', 'metadata']],
            'core/comment-author-name' => ['ce74432966171b47', ['isLink', 'linkTarget', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/comment-content' => ['a703d24dfb9557bb', ['backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/comment-date' => ['da66039af1bd6aef', ['format', 'isLink', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/comment-edit-link' => ['3a9a5449c47452b4', ['linkTarget', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/comment-reply-link' => ['207d33aa0d3a5779', ['backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/comment-template' => ['bbfbdaa12a7045eb', ['fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/comments' => ['b55c003e9b7ee37c', ['tagName', 'legacy', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/comments-pagination' => ['0c579fc5e3c18e23', ['paginationArrow', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'layout', 'metadata']],
            'core/comments-pagination-next' => ['bbc4959b154906b4', ['label', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/comments-pagination-numbers' => ['409244d962ecf98e', ['backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/comments-pagination-previous' => ['e7e0de4c31d24c4d', ['label', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/comments-title' => ['c2428cadce43abd2', ['showPostTitle', 'showCommentsCount', 'level', 'levelOptions', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/cover' => ['1d6a1be0fd16d9f9', ['url', 'useFeaturedImage', 'id', 'alt', 'hasParallax', 'isRepeated', 'dimRatio', 'overlayColor', 'customOverlayColor', 'isUserOverlayColor', 'backgroundType', 'focalPoint', 'minHeight', 'minHeightUnit', 'gradient', 'customGradient', 'contentPosition', 'isDark', 'templateLock', 'tagName', 'sizeSlug', 'poster', 'allowedVideoProviders', 'backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'align', 'lock', 'allowedBlocks', 'anchor', 'className', 'borderColor', 'style', 'layout', 'metadata']],
            'core/details' => ['668217f4acd22cb7', ['showContent', 'summary', 'name', 'placeholder', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'allowedBlocks', 'anchor', 'className', 'borderColor', 'style', 'layout', 'metadata']],
            'core/embed' => ['c60c59c3af89c063', ['url', 'caption', 'type', 'providerNameSlug', 'allowResponsive', 'responsive', 'previewable', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/file' => ['4d1b3296a5df65b3', ['id', 'blob', 'href', 'fileId', 'fileName', 'textLinkHref', 'textLinkTarget', 'showDownloadButton', 'downloadButtonText', 'displayPreview', 'previewHeight', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/footnotes' => ['9d5e21f2e7a5dcee', ['backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/freeform' => ['c0278c9711b27c29', ['content', 'lock', 'metadata']],
            'core/gallery' => ['01685132760c305a', ['images', 'ids', 'dynamicContent', 'navigationButtonType', 'shortCodeTransforms', 'columns', 'caption', 'imageCrop', 'randomOrder', 'fixedHeight', 'linkTarget', 'linkTo', 'sizeSlug', 'allowResize', 'aspectRatio', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'layout', 'metadata']],
            'core/group' => ['a5f9a1f13277c626', ['tagName', 'templateLock', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'allowedBlocks', 'anchor', 'ariaLabel', 'className', 'borderColor', 'style', 'settings', 'layout', 'metadata']],
            'core/heading' => ['ae98d8bb2389b342', ['content', 'level', 'levelOptions', 'placeholder', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'fitText', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'textShadow', 'metadata']],
            'core/home-link' => ['7390010399da3ceb', ['label', 'opensInNewTab', 'description', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/html' => ['2bf51b52ff2bbf30', ['content', 'lock', 'metadata']],
            'core/icon' => ['8cb36ef181eae565', ['icon', 'flipHorizontal', 'flipVertical', 'rotation', 'backgroundColor', 'textColor', 'align', 'lock', 'anchor', 'ariaLabel', 'className', 'borderColor', 'style', 'metadata']],
            'core/image' => ['31c98617edb1d899', ['blob', 'url', 'alt', 'caption', 'lightbox', 'title', 'href', 'rel', 'linkClass', 'id', 'width', 'height', 'aspectRatio', 'scale', 'focalPoint', 'sizeSlug', 'linkDestination', 'linkTarget', 'isDecorative', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/latest-comments' => ['2d98c484774eaea7', ['commentsToShow', 'displayAvatar', 'displayDate', 'displayContent', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/latest-posts' => ['40b2d208f8d60361', ['categories', 'selectedAuthor', 'postsToShow', 'displayPostContent', 'displayPostContentRadio', 'excerptLength', 'displayAuthor', 'displayPostDate', 'order', 'orderBy', 'displayFeaturedImage', 'featuredImageAlign', 'featuredImageSizeSlug', 'featuredImageSizeWidth', 'featuredImageSizeHeight', 'addLinkToFeaturedImage', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'layout', 'metadata']],
            'core/legacy-widget' => ['5461e9467bcaa55f', ['id', 'idBase', 'instance', 'lock', 'className', 'style', 'metadata']],
            'core/list' => ['d9df26f6a6e89b7e', ['ordered', 'values', 'type', 'start', 'reversed', 'placeholder', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/list-item' => ['6854d2db4bdc8505', ['placeholder', 'content', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/loginout' => ['f819419ae356fb42', ['displayLoginAsForm', 'redirectToCurrent', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/math' => ['05c3798a3fcd5e24', ['latex', 'mathML', 'backgroundColor', 'textColor', 'gradient', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/media-text' => ['73004a13b61d1d41', ['align', 'mediaAlt', 'mediaPosition', 'mediaId', 'mediaUrl', 'mediaLink', 'linkDestination', 'linkTarget', 'href', 'rel', 'linkClass', 'mediaType', 'mediaWidth', 'mediaSizeSlug', 'isStackedOnMobile', 'verticalAlignment', 'imageFill', 'focalPoint', 'useFeaturedImage', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'allowedBlocks', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/missing' => ['a2db5ef086c87913', ['originalName', 'originalUndelimitedContent', 'originalContent', 'lock', 'metadata']],
            'core/more' => ['24c18c6749c0066d', ['customText', 'noTeaser', 'lock', 'metadata']],
            'core/navigation' => ['b4d1f45d0ac28522', ['ref', 'textColor', 'customTextColor', 'rgbTextColor', 'backgroundColor', 'customBackgroundColor', 'rgbBackgroundColor', 'showSubmenuIcon', 'submenuVisibility', 'overlayMenu', 'overlay', 'icon', 'hasIcon', '__unstableLocation', 'overlayBackgroundColor', 'customOverlayBackgroundColor', 'overlayTextColor', 'customOverlayTextColor', 'maxNestingLevel', 'templateLock', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'ariaLabel', 'className', 'style', 'layout', 'metadata']],
            'core/navigation-link' => ['4b1e6e7c10323766', ['label', 'type', 'description', 'rel', 'id', 'opensInNewTab', 'url', 'title', 'kind', 'isTopLevelLink', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/navigation-overlay-close' => ['6388d6a3d352e419', ['displayMode', 'text', 'backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'lock', 'className', 'borderColor', 'style', 'metadata']],
            'core/navigation-submenu' => ['8c912b4a9789359e', ['label', 'type', 'description', 'rel', 'id', 'opensInNewTab', 'url', 'title', 'kind', 'isTopLevelItem', 'isParentSubmenu', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/nextpage' => ['5031438235e6aaa2', ['lock', 'metadata']],
            'core/page-list' => ['aa9f0cbfa3f099ad', ['parentPageID', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/page-list-item' => ['9577bdaf41043e26', ['id', 'label', 'title', 'link', 'hasChildren', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/paragraph' => ['3a7dbea509a6703e', ['content', 'dropCap', 'placeholder', 'direction', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'fitText', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'textShadow', 'metadata']],
            'core/pattern' => ['c827d30903a5759a', ['slug', 'lock', 'className', 'style', 'metadata']],
            'core/playlist' => ['fdd9a1d6fef28f47', ['type', 'order', 'showTracklist', 'showImages', 'showPlayButtonArtwork', 'showArtists', 'showNumbers', 'showTrackLength', 'waveformStyle', 'waveformColor', 'waveformGradient', 'waveformBackgroundColor', 'waveformBackgroundGradient', 'caption', 'backgroundColor', 'textColor', 'gradient', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/playlist-track' => ['1a33c9ba46734611', ['blob', 'id', 'src', 'type', 'album', 'artist', 'image', 'imageAlt', 'length', 'title', 'lock', 'className', 'style', 'metadata']],
            'core/post-author' => ['37461531d0d23c3a', ['textAlign', 'avatarSize', 'showAvatar', 'showBio', 'byline', 'isLink', 'linkTarget', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/post-author-biography' => ['2b74e59e0cd84da1', ['backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/post-author-name' => ['b01501f74481ef81', ['isLink', 'linkTarget', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/post-comments-count' => ['9786386e3b07349c', ['backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/post-comments-form' => ['1041b5dc912d8ea0', ['backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/post-comments-link' => ['123cd269296df575', ['backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/post-content' => ['b377ad63d370eee0', ['tagName', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'layout', 'metadata']],
            'core/post-date' => ['305f373ed5f0f6fa', ['datetime', 'format', 'isLink', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/post-excerpt' => ['17fedf02e0b5d693', ['moreText', 'showMoreOnNewLine', 'excerptLength', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/post-featured-image' => ['681d9ffaa7176267', ['isLink', 'aspectRatio', 'width', 'height', 'scale', 'sizeSlug', 'rel', 'linkTarget', 'overlayColor', 'customOverlayColor', 'dimRatio', 'gradient', 'customGradient', 'useFirstImageFromPost', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/post-navigation-link' => ['23cf10a9f09faf37', ['type', 'label', 'showTitle', 'linkLabel', 'arrow', 'taxonomy', 'backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/post-template' => ['dbc3ca0ffa0e3cb6', ['backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'layout', 'metadata']],
            'core/post-terms' => ['a77acea024553f8f', ['term', 'separator', 'prefix', 'suffix', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/post-time-to-read' => ['3e59db6a67bdcb1c', ['displayAsRange', 'displayMode', 'averageReadingSpeed', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/post-title' => ['6ee156a305985c23', ['level', 'levelOptions', 'isLink', 'rel', 'linkTarget', 'placeholder', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'fitText', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/preformatted' => ['a514351529bdc13c', ['content', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/pullquote' => ['e01bf7f1d9757b90', ['value', 'citation', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/query' => ['ae322be4597d6a61', ['queryId', 'query', 'tagName', 'namespace', 'enhancedPagination', 'align', 'lock', 'anchor', 'className', 'style', 'layout', 'metadata']],
            'core/query-no-results' => ['73a425bbca52d0a4', ['backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/query-pagination' => ['93a89da28c64725c', ['paginationArrow', 'showLabel', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'layout', 'metadata']],
            'core/query-pagination-next' => ['afec763b8230246c', ['label', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/query-pagination-numbers' => ['8bad493601dfa992', ['midSize', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/query-pagination-previous' => ['afec763b8230246c', ['label', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/query-title' => ['c78a9780de8910c6', ['type', 'level', 'levelOptions', 'showPrefix', 'showSearchTerm', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/query-total' => ['7b900bc7f2d16903', ['displayType', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/quote' => ['0f2ed4614d905b2c', ['value', 'citation', 'textAlign', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'allowedBlocks', 'anchor', 'className', 'borderColor', 'style', 'layout', 'metadata']],
            'core/read-more' => ['9ec566e5bcf93ed2', ['content', 'linkTarget', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/rss' => ['be6c4d7bff07dfa9', ['columns', 'blockLayout', 'feedURL', 'itemsToShow', 'displayExcerpt', 'displayAuthor', 'displayDate', 'excerptLength', 'openInNewTab', 'rel', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/search' => ['6a96c63e73544fee', ['label', 'showLabel', 'placeholder', 'width', 'widthUnit', 'buttonText', 'buttonPosition', 'buttonUseIcon', 'query', 'tagName', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/separator' => ['17e2342157a4c717', ['opacity', 'tagName', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/shortcode' => ['328dd1c387bb1eaf', ['text', 'lock', 'metadata']],
            'core/site-logo' => ['84f1bcd397fec305', ['width', 'isLink', 'linkTarget', 'shouldSyncIcon', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/site-tagline' => ['b5f5c645e8a4fa4c', ['level', 'levelOptions', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'fitText', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/site-title' => ['3d7759201a2256d6', ['level', 'levelOptions', 'isLink', 'linkTarget', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'fitText', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/social-link' => ['fa5ddc760ea6dcb8', ['url', 'service', 'label', 'rel', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/social-links' => ['45a863c6b1efb966', ['iconColor', 'customIconColor', 'iconColorValue', 'iconBackgroundColor', 'customIconBackgroundColor', 'iconBackgroundColorValue', 'openInNewTab', 'showLabels', 'size', 'backgroundColor', 'textColor', 'gradient', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'layout', 'metadata']],
            'core/spacer' => ['72ddaf05b060b7ad', ['height', 'width', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/tab-list' => ['22413936d5d5fcd1', ['tabs', 'backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'lock', 'ariaLabel', 'className', 'borderColor', 'style', 'layout', 'metadata']],
            'core/tab-panel' => ['725ef251fe120e55', ['label', 'backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'layout', 'metadata']],
            'core/tab-panels' => ['7b14f3e3fc4da25f', ['backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'lock', 'className', 'borderColor', 'style', 'metadata']],
            'core/table' => ['84e592c6de25e045', ['hasFixedLayout', 'caption', 'head', 'body', 'foot', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/tabs' => ['45b9703e6c48a485', ['activeTabIndex', 'editorActiveTabIndex', 'backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'layout', 'metadata']],
            'core/tag-cloud' => ['6f78a2b757a3501b', ['numberOfTags', 'taxonomy', 'showTagCounts', 'smallestFontSize', 'largestFontSize', 'backgroundColor', 'textColor', 'fontFamily', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/template-part' => ['0b4ef41b3dfff78a', ['slug', 'theme', 'tagName', 'area', 'align', 'lock', 'className', 'style', 'metadata']],
            'core/term-count' => ['ede02300852924e9', ['bracketType', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/term-description' => ['6d268575d745694f', ['backgroundColor', 'textColor', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/term-name' => ['314fd7426e2bc5e4', ['level', 'isLink', 'levelOptions', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/term-template' => ['f9af321af84ccd24', ['backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'align', 'lock', 'anchor', 'className', 'borderColor', 'style', 'layout', 'metadata']],
            'core/terms-query' => ['7e06cbdd141d7657', ['termQuery', 'tagName', 'align', 'lock', 'anchor', 'className', 'style', 'layout', 'metadata']],
            'core/text-columns' => ['6d162becc4ae65d7', ['content', 'columns', 'width', 'lock', 'className', 'style', 'metadata']],
            'core/verse' => ['5c3687a13ddb5c12', ['content', 'backgroundColor', 'textColor', 'gradient', 'fontFamily', 'fontSize', 'fitText', 'lock', 'anchor', 'className', 'borderColor', 'style', 'metadata']],
            'core/video' => ['d1843644844430b7', ['autoplay', 'caption', 'controls', 'id', 'loop', 'muted', 'poster', 'preload', 'blob', 'src', 'width', 'height', 'playsInline', 'tracks', 'align', 'lock', 'anchor', 'className', 'style', 'metadata']],
            'core/widget-group' => ['73a90f69b01f29a7', ['title', 'lock', 'className', 'style', 'metadata']],
        ]],
    ];
    // END generated records

    /** @var array<string, array{0: string, 1: list<string>}> block name => [fingerprint, JS attribute names in order], the default record (WORDPRESS) */
    public const BLOCKS = self::RECORDS[self::WORDPRESS]['blocks'];

    /** @var array<string, array<string,true>> per release: every attribute name a recorded core block registers in JS */
    private static array $coreNames = [];

    /**
     * The JS attribute names of a core block in serialization order, from the record of the running site's
     * release (like Markup\CoreSave: by wp-block-library version; on another build, only when every release
     * recorded with $fingerprint agrees; without WordPress, the default record): when $fingerprint is given, only if it is the recorded one; null
     * otherwise.
     *
     * @param string|null $blockLibrary the wp-block-library version to pick the record by; null: the site's
     * @return list<string>|null
     */
    public static function attributes(string $block, ?string $fingerprint = null, ?string $blockLibrary = null): ?array
    {
        $found = self::row($block, $fingerprint, $blockLibrary);
        return $found === null ? null : $found[0][1];
    }

    /**
     * $attrs (delimiter attributes) in the editor's order, without the core attributes the editor's type
     * does not register (see the class comment). $dropped receives the names dropped.
     *
     * @param array<string,mixed> $attrs
     * @param list<string>|null $dropped
     * @return array<string,mixed>
     */
    public static function order(string $block, array $attrs, ?string $fingerprint = null, ?array &$dropped = null, ?string $blockLibrary = null): array
    {
        $dropped = [];
        $found = self::row($block, $fingerprint, $blockLibrary);
        if ($found === null || $attrs === []) {
            return $attrs;
        }
        [[, $keys], $releases] = $found;
        $out = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $attrs)) {
                $out[$key] = $attrs[$key];
            }
        }
        $core = [];
        foreach ($releases as $release) {
            $core += self::coreNames($release);
        }
        foreach ($attrs as $key => $value) {
            if (array_key_exists($key, $out)) {
                continue;
            }
            if (isset($core[(string) $key])) {
                $dropped[] = (string) $key;
                continue;
            }
            $out[$key] = $value;
        }
        return $out;
    }

    /**
     * The record row of a block and the releases it comes from (see attributes()).
     *
     * @return array{0: array{0: string, 1: list<string>}, 1: list<string>}|null
     */
    private static function row(string $block, ?string $fingerprint, ?string $blockLibrary): ?array
    {
        $library = $blockLibrary ?? (new Fingerprint())->blockLibraryVersion();
        $release = Fingerprint::release($library, self::RECORDS);
        if ($release !== null || $fingerprint === null || $library === '') {
            $release ??= self::WORDPRESS;
            $row = self::RECORDS[$release]['blocks'][$block] ?? null;
            return $row === null || ($fingerprint !== null && $fingerprint !== $row[0]) ? null : [$row, [$release]];
        }
        $found = null;
        $releases = [];
        foreach (self::RECORDS as $wordpress => $record) {
            $row = $record['blocks'][$block] ?? null;
            if ($row === null || $row[0] !== $fingerprint) {
                continue;
            }
            if ($found !== null && $found !== $row) {
                return null;
            }
            $found = $row;
            $releases[] = (string) $wordpress;
        }
        return $found === null ? null : [$found, $releases];
    }

    /** @return array<string,true> */
    private static function coreNames(string $release): array
    {
        if (!isset(self::$coreNames[$release])) {
            self::$coreNames[$release] = [];
            foreach (self::RECORDS[$release]['blocks'] as $row) {
                foreach ($row[1] as $key) {
                    self::$coreNames[$release][$key] = true;
                }
            }
        }
        return self::$coreNames[$release];
    }
}
