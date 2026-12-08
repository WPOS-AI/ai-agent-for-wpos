<?php
/**
 * What each core block's JS save() returns (02 §4 `save`): "markup" (a static block), "none" (no stored
 * markup: save() returns null or the block has no save, and it is server-rendered) or "inner_only"
 * (save() returns only InnerBlocks.Content, e.g. core/navigation, core/post-template).
 *
 * WORKPLAN gap 53 / P3-INT 4: RECORDS holds one record per WordPress release of the oracle matrix
 * (tests/oracle/versions.json), each made by running every block's save() from that release's own
 * wp-includes/js/dist/block-library.js (and widgets.js for core/legacy-widget, core/widget-group) headlessly
 * (spec/gutenberg-engine/tools/wp-runtime/core-save.cjs → reference/wp-<version>-core-save.json; generated into
 * this file by tests/oracle/gen-records.php; CoreSaveTest and OracleRecordsTest keep them equal). BLOCKS is the
 * default record (WORDPRESS). Each kind is tied to the block's fingerprint (02 §4, the reference convention
 * of WORKPLAN gap 52). The record used is the one of the site's wp-block-library version (the JS it runs);
 * on another build (the Gutenberg plugin) or without WordPress, a fingerprint is answered only when every
 * release recorded with it agrees. A type registered with another fingerprint has no record, so callers fall
 * back to the materializer, whose runtime reports save() itself (02 §5.4).
 *
 * Not "render_callback means dynamic" (02 §4): core/image has a render callback and saves markup; core/html
 * has none and saves nothing in 7.1.5 (its `content` is a `role: local` attribute, block-library.js save25).
 *
 * Owner: GB-SUPPORTS / GB-GEN-* (P3-M). Read by GB-WRITER for the dynamic path; GB-CATALOG should read it
 * for `save` / `markup_path`.
 *
 * @package WPOS\GutenbergEngine\Markup
 */

namespace WPOS\GutenbergEngine\Markup;

defined('ABSPATH') || exit;

final class CoreSave
{
    public const MARKUP = 'markup';
    public const NONE = 'none';
    public const INNER_ONLY = 'inner_only';

    // BEGIN generated records (tests/oracle/gen-records.php; do not edit by hand)
    /** The default record: the WordPress release used without a site (tests/oracle/versions.json `default`). */
    public const WORDPRESS = '7.1.5';

    /** Its wp-block-library script version (wp-includes/assets/script-loader-packages.php). */
    public const BLOCK_LIBRARY = '826956a445520f55109c';

    /** @var array<string, array{block_library: string, blocks: array<string, array{0: string, 1: string}>}> WordPress => [block library, block name => [kind, fingerprint]] */
    public const RECORDS = [
        '6.9.12' => ['block_library' => '07add85f4907907a52e0', 'blocks' => [
            'core/accordion' => ['markup', 'caaa2eaf2dc0eac1'],
            'core/accordion-heading' => ['markup', '3bc1b87356485558'],
            'core/accordion-item' => ['markup', '2a1fd802c74d9544'],
            'core/accordion-panel' => ['markup', '09d52647ccbe7078'],
            'core/archives' => ['none', '5347c9d248304979'],
            'core/audio' => ['markup', '975ece146491a4fe'],
            'core/avatar' => ['none', '51e85adf756799a2'],
            'core/block' => ['none', '444da73371cd8100'],
            'core/button' => ['markup', '07f32d1f643e6179'],
            'core/buttons' => ['markup', '8ff69f03701ece32'],
            'core/calendar' => ['none', 'f7ba78045ec558fb'],
            'core/categories' => ['none', 'bdf6e8a2c9818caa'],
            'core/code' => ['markup', '60ed3b03cfa8e784'],
            'core/column' => ['markup', '80fcfbc78f70d641'],
            'core/columns' => ['markup', '96a9fda78c64f886'],
            'core/comment-author-name' => ['none', '8249109d386baa38'],
            'core/comment-content' => ['none', '7765162ec2c8482c'],
            'core/comment-date' => ['none', 'ae687879e705e111'],
            'core/comment-edit-link' => ['none', 'c19b4a75f0ad64e0'],
            'core/comment-reply-link' => ['none', '96f661cee1f0e96c'],
            'core/comment-template' => ['inner_only', '5ebb9aa529dd428b'],
            'core/comments' => ['markup', '4340d60fbc837c99'],
            'core/comments-pagination' => ['inner_only', '840de73e69b0217e'],
            'core/comments-pagination-next' => ['none', 'fd2b2cfcd30f6ee3'],
            'core/comments-pagination-numbers' => ['none', '411564b6bb3585e3'],
            'core/comments-pagination-previous' => ['none', 'fd2b2cfcd30f6ee3'],
            'core/comments-title' => ['none', '30b51d1cb86d682f'],
            'core/cover' => ['markup', '3fc2de8d353659e1'],
            'core/details' => ['markup', '3e9bc822cf0b9689'],
            'core/embed' => ['markup', 'c77ed3a33fa980df'],
            'core/file' => ['markup', 'fe6dd7bcf52c58bd'],
            'core/footnotes' => ['none', 'dc2decab80cd3dff'],
            'core/gallery' => ['markup', '2213b52a6c293a94'],
            'core/group' => ['markup', '3f7b71ed6afd767f'],
            'core/heading' => ['markup', '1eeb6883e8e21c78'],
            'core/home-link' => ['inner_only', 'e7a3f0a266d0b557'],
            'core/html' => ['markup', '065e29b191e3db4c'],
            'core/image' => ['markup', 'fdf7bec77c24629c'],
            'core/latest-comments' => ['none', '5064030ec95de4a3'],
            'core/latest-posts' => ['none', 'a72fbe753ebbe4aa'],
            'core/legacy-widget' => ['none', '5461e9467bcaa55f'],
            'core/list' => ['markup', '048f9b25eeda395f'],
            'core/list-item' => ['markup', 'da554f15f59a77f4'],
            'core/loginout' => ['none', 'a1619cfd2c7ffc7e'],
            'core/math' => ['markup', 'b6b8d94e2563bd4d'],
            'core/media-text' => ['markup', '8a8a7d56d1db7632'],
            'core/missing' => ['markup', '816dace9ba387714'],
            'core/more' => ['markup', '71e3948c58f72d1a'],
            'core/navigation' => ['inner_only', 'b694b894f8c0c1be'],
            'core/navigation-link' => ['inner_only', 'c599c978a6e8c8bd'],
            'core/navigation-submenu' => ['inner_only', '33386eaf563f7ce3'],
            'core/nextpage' => ['markup', 'a6a933d658dd9981'],
            'core/page-list' => ['none', '75989f551fc6edfd'],
            'core/page-list-item' => ['none', 'daed6a6afbf10cd3'],
            'core/paragraph' => ['markup', '4d44e6473054ea5c'],
            'core/pattern' => ['none', 'c827d30903a5759a'],
            'core/post-author' => ['none', 'd4a0c30c8913bf49'],
            'core/post-author-biography' => ['none', '49a2370540e67526'],
            'core/post-author-name' => ['none', 'bc6fb24763d6c203'],
            'core/post-comments-count' => ['none', 'd8d0074b50437d30'],
            'core/post-comments-form' => ['none', 'fc81f0cb85ae3931'],
            'core/post-comments-link' => ['none', '566e7a4705f92ebc'],
            'core/post-content' => ['none', '1cfb0ae0291e0677'],
            'core/post-date' => ['none', '8a295ad791a273d2'],
            'core/post-excerpt' => ['none', '8a8c1a0ab907b5e2'],
            'core/post-featured-image' => ['none', 'dfb2393503c4cb31'],
            'core/post-navigation-link' => ['none', '02a6539a2fbf02ae'],
            'core/post-template' => ['inner_only', '7963807c2e5e5f9d'],
            'core/post-terms' => ['none', 'a01d561f98af773a'],
            'core/post-time-to-read' => ['none', '9a1b8a952ddc86ef'],
            'core/post-title' => ['none', '2c2765ad2a830e80'],
            'core/preformatted' => ['markup', '0b817471ec49a279'],
            'core/pullquote' => ['markup', 'd1d5f9761b7542aa'],
            'core/query' => ['markup', '93e39c598994bea2'],
            'core/query-no-results' => ['inner_only', 'b3df3763bf875b0f'],
            'core/query-pagination' => ['inner_only', '9aa68efaa89230a2'],
            'core/query-pagination-next' => ['none', 'e9acff24d712e68b'],
            'core/query-pagination-numbers' => ['none', '4314721a4e2fe021'],
            'core/query-pagination-previous' => ['none', 'e9acff24d712e68b'],
            'core/query-title' => ['none', '5a03d182a498bdd0'],
            'core/query-total' => ['none', '45b3d605d47ce117'],
            'core/quote' => ['markup', 'aa50497286ea68e5'],
            'core/read-more' => ['none', 'd7652bdb5932785b'],
            'core/rss' => ['none', '1555d3bae2d6949e'],
            'core/search' => ['none', '8d16d778989948a3'],
            'core/separator' => ['markup', '17e2342157a4c717'],
            'core/shortcode' => ['markup', 'df2d6d638438377f'],
            'core/site-logo' => ['none', '3f71774337b75dda'],
            'core/site-tagline' => ['none', '71bc1dcf3b461cd2'],
            'core/site-title' => ['none', '22d371c98a29f610'],
            'core/social-link' => ['none', 'd80a3624eedd8ab2'],
            'core/social-links' => ['markup', '160fa6b75166a31f'],
            'core/spacer' => ['markup', '72ddaf05b060b7ad'],
            'core/table' => ['markup', '9f823b39b1e4cbf3'],
            'core/tag-cloud' => ['none', '7e28857689470b71'],
            'core/template-part' => ['none', '0b4ef41b3dfff78a'],
            'core/term-count' => ['none', '746ed89828aa394a'],
            'core/term-description' => ['none', '44f87fe31b4044b2'],
            'core/term-name' => ['none', 'eca0bb2e2115f759'],
            'core/term-template' => ['inner_only', '38742fe5731a0794'],
            'core/terms-query' => ['markup', 'dd7e1b6d8c904b8a'],
            'core/text-columns' => ['markup', '6d162becc4ae65d7'],
            'core/verse' => ['markup', 'dd4d96dacf8c8f83'],
            'core/video' => ['markup', 'ca5cee71db30f44a'],
            'core/widget-group' => ['markup', '73a90f69b01f29a7'],
        ]],
        '7.0.9' => ['block_library' => '2284246f3f0c77743e04', 'blocks' => [
            'core/accordion' => ['markup', 'e1914a602c89c01b'],
            'core/accordion-heading' => ['markup', '3bc1b87356485558'],
            'core/accordion-item' => ['markup', '2a1fd802c74d9544'],
            'core/accordion-panel' => ['markup', 'e37c080be9384c3f'],
            'core/archives' => ['none', 'eb5766223b802048'],
            'core/audio' => ['markup', '975ece146491a4fe'],
            'core/avatar' => ['none', '9c7826c5663a099f'],
            'core/block' => ['none', '8c37f8a38c2a6b88'],
            'core/breadcrumbs' => ['none', '505807ffb9f8303e'],
            'core/button' => ['markup', '14ddc3974fd2f36f'],
            'core/buttons' => ['markup', '8959407629778384'],
            'core/calendar' => ['none', '5adf35cdea88886e'],
            'core/categories' => ['none', '5caff63cc9424be0'],
            'core/code' => ['markup', '60ed3b03cfa8e784'],
            'core/column' => ['markup', '80fcfbc78f70d641'],
            'core/columns' => ['markup', '96a9fda78c64f886'],
            'core/comment-author-name' => ['none', '1ae24bfba65598d1'],
            'core/comment-content' => ['none', '74d71831043f8196'],
            'core/comment-date' => ['none', 'e630d3e5bffeec8c'],
            'core/comment-edit-link' => ['none', '87842c8f39121a9f'],
            'core/comment-reply-link' => ['none', 'b70545e495157621'],
            'core/comment-template' => ['inner_only', 'bbfbdaa12a7045eb'],
            'core/comments' => ['markup', '506f87af45587bde'],
            'core/comments-pagination' => ['inner_only', '6bbec6be6a274a49'],
            'core/comments-pagination-next' => ['none', '76279aa962dae1c2'],
            'core/comments-pagination-numbers' => ['none', '6b6ddc9ccccb4e64'],
            'core/comments-pagination-previous' => ['none', '76279aa962dae1c2'],
            'core/comments-title' => ['none', '35edef7ad3b369f7'],
            'core/cover' => ['markup', '3fc2de8d353659e1'],
            'core/details' => ['markup', '3e9bc822cf0b9689'],
            'core/embed' => ['markup', '9f1a4ca5777d7301'],
            'core/file' => ['markup', 'fe6dd7bcf52c58bd'],
            'core/footnotes' => ['none', 'e2754ebbbff9d2ed'],
            'core/gallery' => ['markup', 'd6a68883b413fc1c'],
            'core/group' => ['markup', '3f7b71ed6afd767f'],
            'core/heading' => ['markup', '66b3c44a779d7fc6'],
            'core/home-link' => ['inner_only', '5266e06b668d16d3'],
            'core/html' => ['markup', 'd64cdf96131d6a65'],
            'core/icon' => ['none', '91fdd343a15e80d3'],
            'core/image' => ['markup', 'd4d7138525a152d8'],
            'core/latest-comments' => ['none', 'a0ed2b6cb1670fdd'],
            'core/latest-posts' => ['none', '3e4a61e34f2ad1d2'],
            'core/legacy-widget' => ['none', '5461e9467bcaa55f'],
            'core/list' => ['markup', 'ba486c06eaf6c83c'],
            'core/list-item' => ['markup', 'da554f15f59a77f4'],
            'core/loginout' => ['none', '7954c829cf45f2d0'],
            'core/math' => ['markup', '0eb3fbcd9015e874'],
            'core/media-text' => ['markup', '8a8a7d56d1db7632'],
            'core/missing' => ['markup', 'a2db5ef086c87913'],
            'core/more' => ['markup', '24c18c6749c0066d'],
            'core/navigation' => ['inner_only', '9720349ee2d36bb2'],
            'core/navigation-link' => ['inner_only', '5db793226a50aa1c'],
            'core/navigation-overlay-close' => ['none', '0302725c905ef7c0'],
            'core/navigation-submenu' => ['inner_only', '9ef9d79a518495d1'],
            'core/nextpage' => ['markup', '5031438235e6aaa2'],
            'core/page-list' => ['none', 'c2066f79eee09685'],
            'core/page-list-item' => ['none', '5a74305b8cd0d4de'],
            'core/paragraph' => ['markup', 'c99468c7733fe4df'],
            'core/pattern' => ['none', 'c827d30903a5759a'],
            'core/post-author' => ['none', '37461531d0d23c3a'],
            'core/post-author-biography' => ['none', '14269fc36ddec08e'],
            'core/post-author-name' => ['none', '7b5f4556c7db8035'],
            'core/post-comments-count' => ['none', '04d2dc470f40cc04'],
            'core/post-comments-form' => ['none', 'a5f14145059f4681'],
            'core/post-comments-link' => ['none', '123cd269296df575'],
            'core/post-content' => ['none', '117410c71bd5bcf4'],
            'core/post-date' => ['none', 'd306e10fbb24da95'],
            'core/post-excerpt' => ['none', 'b27aa04a6054430e'],
            'core/post-featured-image' => ['none', '9c2b01e2c6b1592b'],
            'core/post-navigation-link' => ['none', 'fcea258c3399248f'],
            'core/post-template' => ['inner_only', 'f1583d8548da1921'],
            'core/post-terms' => ['none', '263a2ed9b7550fe5'],
            'core/post-time-to-read' => ['none', '9affade8d5919c7f'],
            'core/post-title' => ['none', 'a67a080213c3b059'],
            'core/preformatted' => ['markup', '0b817471ec49a279'],
            'core/pullquote' => ['markup', 'd1d5f9761b7542aa'],
            'core/query' => ['markup', 'c1d1fdc87417efe5'],
            'core/query-no-results' => ['inner_only', '0931cedc7ff7a2df'],
            'core/query-pagination' => ['inner_only', '60dcf2eaac069da1'],
            'core/query-pagination-next' => ['none', '7c7c9f1573514e37'],
            'core/query-pagination-numbers' => ['none', 'fbe4eb850fefd133'],
            'core/query-pagination-previous' => ['none', '7c7c9f1573514e37'],
            'core/query-title' => ['none', '2934f2c17cdf020b'],
            'core/query-total' => ['none', 'b11af0061f9c644a'],
            'core/quote' => ['markup', 'aa50497286ea68e5'],
            'core/read-more' => ['none', '350097e13d9e2d67'],
            'core/rss' => ['none', '1afa9a50d9bc958f'],
            'core/search' => ['none', '1418e18b3d11a5e1'],
            'core/separator' => ['markup', '17e2342157a4c717'],
            'core/shortcode' => ['markup', '328dd1c387bb1eaf'],
            'core/site-logo' => ['none', '84f1bcd397fec305'],
            'core/site-tagline' => ['none', 'f6934b985a674dfe'],
            'core/site-title' => ['none', 'a7d307131430e2b1'],
            'core/social-link' => ['none', 'fa5ddc760ea6dcb8'],
            'core/social-links' => ['markup', 'df272721ecad1ee7'],
            'core/spacer' => ['markup', '72ddaf05b060b7ad'],
            'core/table' => ['markup', '9f823b39b1e4cbf3'],
            'core/tag-cloud' => ['none', '962fb9fc1769e452'],
            'core/template-part' => ['none', '0b4ef41b3dfff78a'],
            'core/term-count' => ['none', '91bfcb9d319bfb56'],
            'core/term-description' => ['none', 'ac4c31d74ef3b4a2'],
            'core/term-name' => ['none', '9fdaaee150da9c68'],
            'core/term-template' => ['inner_only', '5a95538e7d42c35f'],
            'core/terms-query' => ['markup', '698010c286732455'],
            'core/text-columns' => ['markup', '6d162becc4ae65d7'],
            'core/verse' => ['markup', '1cb95ad69f9e8a93'],
            'core/video' => ['markup', 'ca5cee71db30f44a'],
            'core/widget-group' => ['markup', '73a90f69b01f29a7'],
        ]],
        '7.1.5' => ['block_library' => '826956a445520f55109c', 'blocks' => [
            'core/accordion' => ['markup', 'c20c998377c22894'],
            'core/accordion-heading' => ['markup', '3bc1b87356485558'],
            'core/accordion-item' => ['markup', '5fdae0e6f594bc46'],
            'core/accordion-panel' => ['markup', 'e37c080be9384c3f'],
            'core/archives' => ['none', 'eb5766223b802048'],
            'core/audio' => ['markup', '975ece146491a4fe'],
            'core/avatar' => ['none', '9c7826c5663a099f'],
            'core/block' => ['none', '8c37f8a38c2a6b88'],
            'core/breadcrumbs' => ['none', '505807ffb9f8303e'],
            'core/button' => ['markup', '93e4d02d0940988a'],
            'core/buttons' => ['markup', '8959407629778384'],
            'core/calendar' => ['none', '5adf35cdea88886e'],
            'core/categories' => ['none', '5caff63cc9424be0'],
            'core/code' => ['markup', '60ed3b03cfa8e784'],
            'core/column' => ['markup', '80fcfbc78f70d641'],
            'core/columns' => ['markup', '96a9fda78c64f886'],
            'core/comment-author-name' => ['none', '1ae24bfba65598d1'],
            'core/comment-content' => ['none', '74d71831043f8196'],
            'core/comment-date' => ['none', 'e630d3e5bffeec8c'],
            'core/comment-edit-link' => ['none', '87842c8f39121a9f'],
            'core/comment-reply-link' => ['none', 'b70545e495157621'],
            'core/comment-template' => ['inner_only', 'bbfbdaa12a7045eb'],
            'core/comments' => ['markup', '506f87af45587bde'],
            'core/comments-pagination' => ['inner_only', '6bbec6be6a274a49'],
            'core/comments-pagination-next' => ['none', '76279aa962dae1c2'],
            'core/comments-pagination-numbers' => ['none', '6b6ddc9ccccb4e64'],
            'core/comments-pagination-previous' => ['none', '76279aa962dae1c2'],
            'core/comments-title' => ['none', '35edef7ad3b369f7'],
            'core/cover' => ['markup', '3315225502413276'],
            'core/details' => ['markup', '3e9bc822cf0b9689'],
            'core/embed' => ['markup', '9f1a4ca5777d7301'],
            'core/file' => ['markup', 'fe6dd7bcf52c58bd'],
            'core/footnotes' => ['none', 'e2754ebbbff9d2ed'],
            'core/freeform' => ['markup', 'c0278c9711b27c29'],
            'core/gallery' => ['markup', '1c0d52ed55f6ca59'],
            'core/group' => ['markup', '5882407e76f1979d'],
            'core/heading' => ['markup', '66b3c44a779d7fc6'],
            'core/home-link' => ['inner_only', 'ae7600a627538ea4'],
            'core/html' => ['none', '2bf51b52ff2bbf30'],
            'core/icon' => ['none', '604509b016991c2e'],
            'core/image' => ['markup', '31c98617edb1d899'],
            'core/latest-comments' => ['none', 'a0ed2b6cb1670fdd'],
            'core/latest-posts' => ['none', '5d797fef5d26071a'],
            'core/legacy-widget' => ['none', '5461e9467bcaa55f'],
            'core/list' => ['markup', 'ba486c06eaf6c83c'],
            'core/list-item' => ['markup', 'a72fdf540de39d4b'],
            'core/loginout' => ['none', '7954c829cf45f2d0'],
            'core/math' => ['markup', '0eb3fbcd9015e874'],
            'core/media-text' => ['markup', '8a8a7d56d1db7632'],
            'core/missing' => ['markup', 'a2db5ef086c87913'],
            'core/more' => ['markup', '24c18c6749c0066d'],
            'core/navigation' => ['inner_only', '9720349ee2d36bb2'],
            'core/navigation-link' => ['inner_only', '4b1e6e7c10323766'],
            'core/navigation-overlay-close' => ['none', '0302725c905ef7c0'],
            'core/navigation-submenu' => ['inner_only', '9ef9d79a518495d1'],
            'core/nextpage' => ['markup', '5031438235e6aaa2'],
            'core/page-list' => ['none', 'c2066f79eee09685'],
            'core/page-list-item' => ['none', '5a74305b8cd0d4de'],
            'core/paragraph' => ['markup', 'c99468c7733fe4df'],
            'core/pattern' => ['none', 'c827d30903a5759a'],
            'core/playlist' => ['markup', '2e87f09774f4938c'],
            'core/playlist-track' => ['none', '7fa7a145760d7fa5'],
            'core/post-author' => ['none', '37461531d0d23c3a'],
            'core/post-author-biography' => ['none', '14269fc36ddec08e'],
            'core/post-author-name' => ['none', '7b5f4556c7db8035'],
            'core/post-comments-count' => ['none', '04d2dc470f40cc04'],
            'core/post-comments-form' => ['none', 'a5f14145059f4681'],
            'core/post-comments-link' => ['none', '123cd269296df575'],
            'core/post-content' => ['none', '3e33edaa446b186e'],
            'core/post-date' => ['none', '6aded3851639bdde'],
            'core/post-excerpt' => ['none', '0ebffe9ac8d7774b'],
            'core/post-featured-image' => ['none', '3d6c720b1512da38'],
            'core/post-navigation-link' => ['none', '2b268fa2672c5aa5'],
            'core/post-template' => ['inner_only', 'f1583d8548da1921'],
            'core/post-terms' => ['none', '263a2ed9b7550fe5'],
            'core/post-time-to-read' => ['none', '9affade8d5919c7f'],
            'core/post-title' => ['none', '4bf6dd8e6237278f'],
            'core/preformatted' => ['markup', '0b817471ec49a279'],
            'core/pullquote' => ['markup', '4a0d93efae4c0ff2'],
            'core/query' => ['markup', 'fa527463c13368b5'],
            'core/query-no-results' => ['inner_only', '0931cedc7ff7a2df'],
            'core/query-pagination' => ['inner_only', '60dcf2eaac069da1'],
            'core/query-pagination-next' => ['none', '7c7c9f1573514e37'],
            'core/query-pagination-numbers' => ['none', 'fbe4eb850fefd133'],
            'core/query-pagination-previous' => ['none', '7c7c9f1573514e37'],
            'core/query-title' => ['none', '76a703a137333b23'],
            'core/query-total' => ['none', 'b11af0061f9c644a'],
            'core/quote' => ['markup', 'ae30f96555be86ef'],
            'core/read-more' => ['none', '350097e13d9e2d67'],
            'core/rss' => ['none', '1afa9a50d9bc958f'],
            'core/search' => ['none', 'd9dad7721b35e953'],
            'core/separator' => ['markup', '17e2342157a4c717'],
            'core/shortcode' => ['markup', '328dd1c387bb1eaf'],
            'core/site-logo' => ['none', '84f1bcd397fec305'],
            'core/site-tagline' => ['none', '6d27057900bc4dc5'],
            'core/site-title' => ['none', '895caf0408c0ec16'],
            'core/social-link' => ['none', 'fa5ddc760ea6dcb8'],
            'core/social-links' => ['markup', 'df272721ecad1ee7'],
            'core/spacer' => ['markup', '72ddaf05b060b7ad'],
            'core/tab-list' => ['markup', '120b3c415861245d'],
            'core/tab-panel' => ['markup', '9f6b771e51f6339f'],
            'core/tab-panels' => ['markup', '1f2a48503c8684e0'],
            'core/table' => ['markup', '9f823b39b1e4cbf3'],
            'core/tabs' => ['markup', 'bdbcd5a7f5f98f32'],
            'core/tag-cloud' => ['none', '962fb9fc1769e452'],
            'core/template-part' => ['none', '0b4ef41b3dfff78a'],
            'core/term-count' => ['none', '91bfcb9d319bfb56'],
            'core/term-description' => ['none', 'ac4c31d74ef3b4a2'],
            'core/term-name' => ['none', 'ae4cd38a33baf3a0'],
            'core/term-template' => ['inner_only', '5a95538e7d42c35f'],
            'core/terms-query' => ['markup', '698010c286732455'],
            'core/text-columns' => ['markup', '6d162becc4ae65d7'],
            'core/verse' => ['markup', '29f2740aea7cb5ba'],
            'core/video' => ['markup', '08db5881f0cc80bc'],
            'core/widget-group' => ['markup', '73a90f69b01f29a7'],
        ]],
        '7.2' => ['block_library' => '21ec80a559ec3c6c5bf3', 'blocks' => [
            'core/accordion' => ['markup', '760e9b365735d5e0'],
            'core/accordion-heading' => ['markup', 'f8fcabeaa97f0957'],
            'core/accordion-item' => ['markup', 'bc2956a3aa747fdb'],
            'core/accordion-panel' => ['markup', '94bd3a9d876b690c'],
            'core/archives' => ['none', '5eae943ec3513f77'],
            'core/audio' => ['markup', '63ee55f048840475'],
            'core/avatar' => ['none', '4354b47e4a05ab76'],
            'core/block' => ['none', 'ed2fcbcfbf436ee1'],
            'core/breadcrumbs' => ['none', '5e4c7cdd47af9a60'],
            'core/button' => ['markup', '07d99fc868438d42'],
            'core/buttons' => ['markup', '13ebaf75095f2d4d'],
            'core/calendar' => ['none', '5adf35cdea88886e'],
            'core/categories' => ['none', '96860657ecbde6ec'],
            'core/code' => ['markup', '3f37b0d89a4bdc05'],
            'core/column' => ['markup', '35de89e3fbb29c10'],
            'core/columns' => ['markup', '172f1f1d612b0953'],
            'core/comment-author-name' => ['none', 'ce74432966171b47'],
            'core/comment-content' => ['none', 'a703d24dfb9557bb'],
            'core/comment-date' => ['none', 'da66039af1bd6aef'],
            'core/comment-edit-link' => ['none', '3a9a5449c47452b4'],
            'core/comment-reply-link' => ['none', '207d33aa0d3a5779'],
            'core/comment-template' => ['inner_only', 'bbfbdaa12a7045eb'],
            'core/comments' => ['markup', 'b55c003e9b7ee37c'],
            'core/comments-pagination' => ['inner_only', '0c579fc5e3c18e23'],
            'core/comments-pagination-next' => ['none', 'bbc4959b154906b4'],
            'core/comments-pagination-numbers' => ['none', '409244d962ecf98e'],
            'core/comments-pagination-previous' => ['none', 'e7e0de4c31d24c4d'],
            'core/comments-title' => ['none', 'c2428cadce43abd2'],
            'core/cover' => ['markup', '1d6a1be0fd16d9f9'],
            'core/details' => ['markup', '668217f4acd22cb7'],
            'core/embed' => ['markup', 'c60c59c3af89c063'],
            'core/file' => ['markup', '4d1b3296a5df65b3'],
            'core/footnotes' => ['none', '9d5e21f2e7a5dcee'],
            'core/freeform' => ['markup', 'c0278c9711b27c29'],
            'core/gallery' => ['markup', '01685132760c305a'],
            'core/group' => ['markup', 'a5f9a1f13277c626'],
            'core/heading' => ['markup', 'ae98d8bb2389b342'],
            'core/home-link' => ['inner_only', '7390010399da3ceb'],
            'core/html' => ['none', '2bf51b52ff2bbf30'],
            'core/icon' => ['none', '8cb36ef181eae565'],
            'core/image' => ['markup', '31c98617edb1d899'],
            'core/latest-comments' => ['none', '2d98c484774eaea7'],
            'core/latest-posts' => ['none', '40b2d208f8d60361'],
            'core/legacy-widget' => ['none', '5461e9467bcaa55f'],
            'core/list' => ['markup', 'd9df26f6a6e89b7e'],
            'core/list-item' => ['markup', '6854d2db4bdc8505'],
            'core/loginout' => ['none', 'f819419ae356fb42'],
            'core/math' => ['markup', '05c3798a3fcd5e24'],
            'core/media-text' => ['markup', '73004a13b61d1d41'],
            'core/missing' => ['markup', 'a2db5ef086c87913'],
            'core/more' => ['markup', '24c18c6749c0066d'],
            'core/navigation' => ['inner_only', 'b4d1f45d0ac28522'],
            'core/navigation-link' => ['inner_only', '4b1e6e7c10323766'],
            'core/navigation-overlay-close' => ['none', '6388d6a3d352e419'],
            'core/navigation-submenu' => ['inner_only', '8c912b4a9789359e'],
            'core/nextpage' => ['markup', '5031438235e6aaa2'],
            'core/page-list' => ['none', 'aa9f0cbfa3f099ad'],
            'core/page-list-item' => ['none', '9577bdaf41043e26'],
            'core/paragraph' => ['markup', '3a7dbea509a6703e'],
            'core/pattern' => ['none', 'c827d30903a5759a'],
            'core/playlist' => ['markup', 'fdd9a1d6fef28f47'],
            'core/playlist-track' => ['none', '1a33c9ba46734611'],
            'core/post-author' => ['none', '37461531d0d23c3a'],
            'core/post-author-biography' => ['none', '2b74e59e0cd84da1'],
            'core/post-author-name' => ['none', 'b01501f74481ef81'],
            'core/post-comments-count' => ['none', '9786386e3b07349c'],
            'core/post-comments-form' => ['none', '1041b5dc912d8ea0'],
            'core/post-comments-link' => ['none', '123cd269296df575'],
            'core/post-content' => ['none', 'b377ad63d370eee0'],
            'core/post-date' => ['none', '305f373ed5f0f6fa'],
            'core/post-excerpt' => ['none', '17fedf02e0b5d693'],
            'core/post-featured-image' => ['none', '681d9ffaa7176267'],
            'core/post-navigation-link' => ['none', '23cf10a9f09faf37'],
            'core/post-template' => ['inner_only', 'dbc3ca0ffa0e3cb6'],
            'core/post-terms' => ['none', 'a77acea024553f8f'],
            'core/post-time-to-read' => ['none', '3e59db6a67bdcb1c'],
            'core/post-title' => ['none', '6ee156a305985c23'],
            'core/preformatted' => ['markup', 'a514351529bdc13c'],
            'core/pullquote' => ['markup', 'e01bf7f1d9757b90'],
            'core/query' => ['markup', 'ae322be4597d6a61'],
            'core/query-no-results' => ['inner_only', '73a425bbca52d0a4'],
            'core/query-pagination' => ['inner_only', '93a89da28c64725c'],
            'core/query-pagination-next' => ['none', 'afec763b8230246c'],
            'core/query-pagination-numbers' => ['none', '8bad493601dfa992'],
            'core/query-pagination-previous' => ['none', 'afec763b8230246c'],
            'core/query-title' => ['none', 'c78a9780de8910c6'],
            'core/query-total' => ['none', '7b900bc7f2d16903'],
            'core/quote' => ['markup', '0f2ed4614d905b2c'],
            'core/read-more' => ['none', '9ec566e5bcf93ed2'],
            'core/rss' => ['none', 'be6c4d7bff07dfa9'],
            'core/search' => ['none', '6a96c63e73544fee'],
            'core/separator' => ['markup', '17e2342157a4c717'],
            'core/shortcode' => ['markup', '328dd1c387bb1eaf'],
            'core/site-logo' => ['none', '84f1bcd397fec305'],
            'core/site-tagline' => ['none', 'b5f5c645e8a4fa4c'],
            'core/site-title' => ['none', '3d7759201a2256d6'],
            'core/social-link' => ['none', 'fa5ddc760ea6dcb8'],
            'core/social-links' => ['markup', '45a863c6b1efb966'],
            'core/spacer' => ['markup', '72ddaf05b060b7ad'],
            'core/tab-list' => ['markup', '22413936d5d5fcd1'],
            'core/tab-panel' => ['markup', '725ef251fe120e55'],
            'core/tab-panels' => ['markup', '7b14f3e3fc4da25f'],
            'core/table' => ['markup', '84e592c6de25e045'],
            'core/tabs' => ['markup', '45b9703e6c48a485'],
            'core/tag-cloud' => ['none', '6f78a2b757a3501b'],
            'core/template-part' => ['none', '0b4ef41b3dfff78a'],
            'core/term-count' => ['none', 'ede02300852924e9'],
            'core/term-description' => ['none', '6d268575d745694f'],
            'core/term-name' => ['none', '314fd7426e2bc5e4'],
            'core/term-template' => ['inner_only', 'f9af321af84ccd24'],
            'core/terms-query' => ['markup', '7e06cbdd141d7657'],
            'core/text-columns' => ['markup', '6d162becc4ae65d7'],
            'core/verse' => ['markup', '5c3687a13ddb5c12'],
            'core/video' => ['markup', 'd1843644844430b7'],
            'core/widget-group' => ['markup', '73a90f69b01f29a7'],
        ]],
    ];
    // END generated records

    /** @var array<string, array{0: string, 1: string}> block name => [kind, fingerprint], the default record (WORDPRESS) */
    public const BLOCKS = self::RECORDS[self::WORDPRESS]['blocks'];

    /**
     * The save kind of a core block, from the record of the running site's release (see row()); null for
     * blocks without a record (third-party blocks, a changed core block, or another editor build whose
     * records disagree for this fingerprint).
     *
     * @param string|null $blockLibrary the wp-block-library version to pick the record by; null: the site's
     *                                   (Fingerprint::blockLibraryVersion())
     */
    public static function save(string $block, ?string $fingerprint = null, ?string $blockLibrary = null): ?string
    {
        $row = self::row($block, $fingerprint, $blockLibrary);
        return $row === null ? null : $row[0];
    }

    /**
     * Whether the block takes the dynamic markup path (02 §1 path 1): its save kind is none or inner_only.
     * False when there is no record (the block then goes through a generator or the materializer).
     */
    public static function isDynamic(string $block, ?string $fingerprint = null, ?string $blockLibrary = null): bool
    {
        $kind = self::save($block, $fingerprint, $blockLibrary);
        return $kind === self::NONE || $kind === self::INNER_ONLY;
    }

    /** The recorded fingerprint of a core block on the site's release (the default record elsewhere), or null. */
    public static function fingerprint(string $block, ?string $blockLibrary = null): ?string
    {
        return self::blocks($blockLibrary)[$block][1] ?? null;
    }

    /**
     * Recorded block names of one kind (the site's release, else the default record).
     *
     * @return list<string>
     */
    public static function blocksOf(string $kind, ?string $blockLibrary = null): array
    {
        $out = [];
        foreach (self::blocks($blockLibrary) as $name => $row) {
            if ($row[0] === $kind) {
                $out[] = $name;
            }
        }
        return $out;
    }

    /**
     * The WordPress release whose record matches the block library version (the site's when null), or null.
     */
    public static function release(?string $blockLibrary = null): ?string
    {
        return Fingerprint::release($blockLibrary ?? (new Fingerprint())->blockLibraryVersion(), self::RECORDS);
    }

    /** @return array<string, array{0: string, 1: string}> */
    private static function blocks(?string $blockLibrary): array
    {
        $release = self::release($blockLibrary);
        return self::RECORDS[$release ?? self::WORDPRESS]['blocks'];
    }

    /**
     * The record row of a block: on a site whose wp-block-library version is one recorded, that release's row
     * (null when $fingerprint is another); on another editor build (an unrecorded wp-block-library version, e.g.
     * the Gutenberg plugin) the rows of every release recorded with $fingerprint when they agree, else null.
     * Without WordPress (no block library version) or without a fingerprint, the default record's row.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function row(string $block, ?string $fingerprint, ?string $blockLibrary): ?array
    {
        $library = $blockLibrary ?? (new Fingerprint())->blockLibraryVersion();
        $release = self::release($library);
        if ($release !== null || $fingerprint === null || $library === '') {
            $row = self::RECORDS[$release ?? self::WORDPRESS]['blocks'][$block] ?? null;
            return $row === null || ($fingerprint !== null && $fingerprint !== $row[1]) ? null : $row;
        }
        $found = null;
        foreach (self::RECORDS as $record) {
            $row = $record['blocks'][$block] ?? null;
            if ($row === null || $row[1] !== $fingerprint) {
                continue;
            }
            if ($found !== null && $found !== $row) {
                return null;
            }
            $found = $row;
        }
        return $found;
    }
}
