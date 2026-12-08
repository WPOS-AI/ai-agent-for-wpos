/**
 * Pins the visual-tool ALLOWLIST behind "Preview follows the agent's edits".
 *
 * Default is not visual: a tool the list does not name must never outline or
 * refresh the preview. Snippets, code files, options and settings are the
 * explicit exclusions from the ticket, because a preview that reacts to them
 * is the disturbance the feature exists to avoid.
 */
import { afterEach, describe, expect, it } from 'vitest';
import {
  classifyVisualEdit,
  completionPageTarget,
  resolveCompletionPage,
  lastSitePageUrl,
  lastEditedPageId,
  pickedPageUrl,
  getFollowEditsEnabled,
  isVisualTool,
  pickedSelectors,
  setFollowEditsEnabled,
  widgetSelector,
} from './visualEdits';

describe('what counts as a visual edit', () => {
  it('targets the Elementor element by data-id when the tool names one', () => {
    expect(classifyVisualEdit('mcp__wp-mcp__remove_element', { page_id: 42, element_id: 'a1b2c3' })).toEqual({
      scope: 'page',
      pageId: 42,
      selector: '[data-id="a1b2c3"]',
      swapSelector: '[data-elementor-id="42"]',
      label: undefined,
    });
  });

  it('falls back to the page (no outline) when there is no element id', () => {
    const edit = classifyVisualEdit('mcp__wp-mcp__add_element', { page_id: '7', widget_type: 'heading' });
    expect(edit).toMatchObject({ scope: 'page', pageId: 7, label: 'heading' });
    expect(edit?.selector).toBeUndefined();
  });

  it('points a widget edit at every wrapper that widget renders under', () => {
    const edit = classifyVisualEdit(
      'mcp__ewb-widgets__update_widget_css',
      { widget_id: 12 },
      (id) => (id === 12 ? 'pricing_table' : undefined),
    );
    expect(edit).toEqual({
      scope: 'widget',
      selector: '[data-widget_type="ewb_pricing_table.default"], .wp-block-wpos-pricing-table, .wp-block-wpcursor-ewb-pricing-table',
      label: 'pricing_table',
    });
  });

  it('reloads for a widget it cannot name rather than guessing', () => {
    expect(classifyVisualEdit('mcp__ewb-widgets__patch_widget_html', { widget_id: 99 })).toEqual({ scope: 'global', widgetId: 99 });
  });

  it('treats header/footer and theme changes as site-wide', () => {
    expect(classifyVisualEdit('mcp__wp-mcp__site_set_header', {})).toEqual({ scope: 'global' });
    expect(classifyVisualEdit('mcp__ewb-themes__update_theme_tokens', {})).toEqual({ scope: 'global' });
  });

  it.each([
    ['mcp__ewb-snippets__create_snippet'],
    ['mcp__ewb-snippets__toggle_snippet'],
    ['mcp__ewb-snippets__update_snippet'],
    ['mcp__wp-mcp__update_option'],
    ['mcp__wp-mcp__set_options'],
    ['mcp__workspace__write_file'],
    ['Write'],
    ['Edit'],
    ['Bash'],
    ['mcp__wp-mcp__get_page'],
    ['mcp__wp-mcp__get_page_elements'],
    ['mcp__wp-mcp__wp_upload_media'],
    ['mcp__ewb-widgets__create_widget'],
    ['mcp__some-new-server__update_everything'],
  ])('%s is not visual', (name) => {
    expect(isVisualTool(name, { page_id: 1, element_id: 'abc' })).toBe(false);
  });

  it('counts post meta only when it is the Elementor layout', () => {
    expect(isVisualTool('mcp__wp-mcp__update_post_meta', { post_id: 3, meta_key: '_elementor_data' })).toBe(true);
    expect(isVisualTool('mcp__wp-mcp__update_post_meta', { post_id: 3, meta_key: '_yoast_wpseo_title' })).toBe(false);
  });

  it('ignores page updates that do not change the rendered body', () => {
    expect(isVisualTool('mcp__wp-mcp__update_page', { page_id: 3, status: 'draft' })).toBe(false);
    expect(isVisualTool('mcp__wp-mcp__update_page', { page_id: 3, content: '<p>x</p>' })).toBe(true);
  });

  it('refuses an element id that is not safe inside a selector', () => {
    const edit = classifyVisualEdit('mcp__wp-mcp__remove_element', { page_id: 1, element_id: '"] , body [x="' });
    expect(edit?.selector).toBeUndefined();
    expect(widgetSelector('bad name"')).toBeUndefined();
  });
});

describe('elements the person picked', () => {
  it('reads every selector line from the element reference blocks', () => {
    const text = 'make these blue\n\n[Element Reference 1 of 2]\nselector: .hero h1\ntag: h1\n\n[Element Reference 2 of 2]\nselector: #cta\ntag: a';
    expect(pickedSelectors(text)).toEqual(['.hero h1', '#cta']);
  });

  it('ignores a message with no element reference, even if it says "selector:"', () => {
    expect(pickedSelectors('selector: body — what does this do?')).toEqual([]);
    expect(pickedSelectors(undefined)).toEqual([]);
  });
});

describe('the follow-edits preference', () => {
  afterEach(() => localStorage.clear());

  it('is on by default and remembers being turned off', () => {
    expect(getFollowEditsEnabled()).toBe(true);
    setFollowEditsEnabled(false);
    expect(getFollowEditsEnabled()).toBe(false);
    setFollowEditsEnabled(true);
    expect(getFollowEditsEnabled()).toBe(true);
  });
});

describe('split and role-scoped MCP server names', () => {
  /* What the gateway actually serves on a real site. Matching only the bare
     wp-mcp / ewb-widgets names meant no edit was ever visual there. */
  it('treats wp-mcp-core / -extras / -editor as wp-mcp', () => {
    for (const server of ['wp-mcp-core', 'wp-mcp-extras', 'wp-mcp-editor']) {
      expect(classifyVisualEdit(`mcp__${server}__remove_element`, { page_id: 42, element_id: 'a1b2c3' }))
        .toMatchObject({ scope: 'page', pageId: 42, selector: '[data-id="a1b2c3"]' });
    }
    expect(classifyVisualEdit('mcp__wp-mcp-core__site_set_header', {})).toEqual({ scope: 'global' });
  });

  it('treats ewb-widgets-core / -extras as ewb-widgets', () => {
    for (const server of ['ewb-widgets-core', 'ewb-widgets-extras']) {
      expect(classifyVisualEdit(`mcp__${server}__update_widget_css`, { widget_name: 'spud_simple' }))
        .toMatchObject({ scope: 'widget', label: 'spud_simple' });
    }
  });

  it('still ignores unrelated servers', () => {
    expect(classifyVisualEdit('mcp__ewb-snippets__update_snippet', {})).toBeNull();
  });
});

describe('file-first sync tools', () => {
  it('treats a named sync_widgets as a widget edit on those widgets', () => {
    expect(classifyVisualEdit('mcp__ewb-widgets-core__sync_widgets', { widgets: ['spud_simple'] }))
      .toMatchObject({ scope: 'widget', label: 'spud_simple', selector: expect.stringContaining('ewb_spud_simple') });
  });

  it('treats an unnamed sync_widgets / sync_snippets as a page-level edit', () => {
    expect(classifyVisualEdit('mcp__ewb-widgets__sync_widgets', {})).toEqual({ scope: 'page' });
    expect(classifyVisualEdit('mcp__ewb-snippets__sync_snippets', {})).toEqual({ scope: 'page' });
    expect(classifyVisualEdit('mcp__ewb-snippets-once__sync_snippets', {})).toEqual({ scope: 'page' });
  });

  it('treats theme / template / component syncs as site-wide', () => {
    expect(classifyVisualEdit('mcp__ewb-themes__sync_themes', {})).toEqual({ scope: 'global' });
    expect(classifyVisualEdit('mcp__ewb-templates__sync_templates', {})).toEqual({ scope: 'global' });
    expect(classifyVisualEdit('mcp__ewb-components__sync_components', {})).toEqual({ scope: 'global' });
  });

  it('ignores dry runs and other snippet tools', () => {
    expect(classifyVisualEdit('mcp__ewb-snippets__sync_snippets', { dry_run: true })).toBeNull();
    expect(classifyVisualEdit('mcp__ewb-widgets__sync_widgets', { dry_run: true })).toBeNull();
    expect(classifyVisualEdit('mcp__ewb-snippets__update_snippet', {})).toBeNull();
  });
});

describe('the page the latest run edited', () => {
  const tool = (name: string, input: Record<string, unknown>, status = 'success') => ({ name, input, status });
  it('returns the last page a successful edit in the latest run named', () => {
    expect(lastEditedPageId([
      { role: 'user' },
      { role: 'assistant', tools: [tool('mcp__wp-mcp-core__remove_element', { page_id: 9, element_id: 'a1' })] },
      { role: 'assistant', tools: [tool('mcp__wp-mcp-core__update_page', { page_id: 12, content: 'x' })] },
    ])).toBe(12);
  });
  it('ignores earlier runs, failed edits and edits that name no page', () => {
    expect(lastEditedPageId([
      { role: 'assistant', tools: [tool('mcp__wp-mcp__update_page', { page_id: 3, content: 'x' })] },
      { role: 'user' },
      { role: 'assistant', tools: [
        tool('mcp__wp-mcp__update_page', { page_id: 7, content: 'x' }, 'error'),
        tool('mcp__ewb-snippets__sync_snippets', {}),
      ] },
    ])).toBeUndefined();
  });
});

describe('the page an element was picked on', () => {
  it('reads the page line of the element reference', () => {
    expect(pickedPageUrl('make it red\n[Element Reference]\nselector: h1\npage: https://x.test/services/')).toBe('https://x.test/services/');
  });
  it('is undefined without an element reference or page line', () => {
    expect(pickedPageUrl('page: https://x.test/')).toBeUndefined();
    expect(pickedPageUrl('hi\n[Element Reference]\nselector: h1')).toBeUndefined();
  });
});

describe('where the preview goes when a task completes', () => {
  const ok = (name: string, input: Record<string, unknown>) => ({ name, input, status: 'success' });
  const ask = '[Element Reference]\nselector: .row\npage: http://x.test/golden/';
  it('prefers the last page an edit named', () => {
    expect(completionPageTarget([
      { role: 'user', content: ask },
      { role: 'assistant', tools: [ok('mcp__wp-mcp-core__update_page', { page_id: 12, content: 'x' })] },
    ])).toEqual({ pageId: 12 });
  });
  it('falls back to the picked element\'s page for a widget edit', () => {
    expect(completionPageTarget([
      { role: 'user', content: ask },
      { role: 'assistant', tools: [ok('mcp__ewb-widgets-core__update_widget_css', { widget_name: 'spud' })] },
    ])).toEqual({ url: 'http://x.test/golden/' });
  });
  it('is undefined when the run did no page work', () => {
    expect(completionPageTarget([
      { role: 'user', content: ask },
      { role: 'assistant', tools: [ok('mcp__ewb-snippets__update_snippet', {})] },
    ])).toBeUndefined();
    expect(completionPageTarget([
      { role: 'user', content: 'restyle the theme' },
      { role: 'assistant', tools: [ok('mcp__ewb-widgets__update_widget_css', { widget_name: 'spud' })] },
    ])).toBeUndefined();
  });
});

describe('the page the agent\'s reply points at', () => {
  const ok = (name: string, input: Record<string, unknown>) => ({ name, input, status: 'success' });
  const site = 'http://localhost:8890';
  it('opens the site page the reply mentions after a widget edit with no picked element', () => {
    expect(completionPageTarget([
      { role: 'user', content: 'change colro to yellow' },
      { role: 'assistant', content: 'Done. Please refresh http://localhost:8890/simple-widget/ to check.', tools: [ok('mcp__ewb-widgets-core__replace_in_widget_template', { widget_id: 44 })] },
    ], site)).toEqual({ url: 'http://localhost:8890/simple-widget/' });
  });
  it('skips admin / REST / asset links and other sites', () => {
    expect(lastSitePageUrl('see http://localhost:8890/golden/ then http://localhost:8890/wp-admin/x and https://other.test/a', site))
      .toBe('http://localhost:8890/golden/');
    expect(lastSitePageUrl('http://localhost:8890/wp-json/wp/v2/pages', site)).toBeUndefined();
  });
});

describe('resolveCompletionPage — which page the preview shows when a run ends', () => {
  const site = 'http://localhost:8890';
  const ok = (name: string, input: Record<string, unknown>) => ({ name, input, status: 'success' });
  const home = { url: `${site}/`, pageId: 5, title: 'Home', reloadKey: 2 };
  const pages = [
    { id: 5, url: `${site}/`, title: 'Home' },
    { id: 9, url: `${site}/about/`, title: 'About' },
  ];
  const editPage = (id: number) => [
    { role: 'user', content: 'change the heading on the about page' },
    { role: 'assistant', tools: [ok('mcp__wp-mcp__remove_element', { page_id: id, element_id: 'abc' })] },
  ];

  it('switches to another page the run edited while the Preview was on screen', () => {
    expect(resolveCompletionPage({
      messages: editPage(9), siteUrl: site, shown: home, parked: null, pages, previewVisible: true,
    })).toEqual({ url: `${site}/about/`, pageId: 9, title: 'About', reloadKey: 0 });
  });

  it('beats a parked reload of the page that was on screen', () => {
    expect(resolveCompletionPage({
      messages: editPage(9), siteUrl: site, shown: home,
      parked: { ...home, reloadKey: 3 }, pages, previewVisible: true,
    })).toMatchObject({ url: `${site}/about/`, pageId: 9 });
  });

  it('falls back to ?page_id= for a page not in the list yet', () => {
    expect(resolveCompletionPage({
      messages: editPage(42), siteUrl: `${site}/`, shown: home, parked: null, pages, previewVisible: true,
    })).toEqual({ url: `${site}/?page_id=42`, pageId: 42, reloadKey: 0 });
  });

  it('keeps a parked different page a tool named explicitly', () => {
    const created = { url: `${site}/new-landing/`, pageId: 77, reloadKey: 0 };
    expect(resolveCompletionPage({
      messages: editPage(9), siteUrl: site, shown: home, parked: created, pages, previewVisible: true,
    })).toBe(created);
  });

  it('leaves a followed page alone when the edit was on the page shown', () => {
    expect(resolveCompletionPage({
      messages: editPage(5), siteUrl: site, shown: home, parked: null, pages, previewVisible: true,
    })).toBeNull();
  });

  it('matches the shown page by URL when its id is unknown', () => {
    expect(resolveCompletionPage({
      messages: editPage(5), siteUrl: site, shown: { url: `${site}` }, parked: null, pages, previewVisible: true,
    })).toBeNull();
  });

  it('reloads the shown page when the Preview is hidden and nothing was parked', () => {
    expect(resolveCompletionPage({
      messages: editPage(5), siteUrl: site, shown: home, parked: null, pages, previewVisible: false,
    })).toEqual({ ...home, reloadKey: 3 });
  });

  it('widget edit after browsing to another page in the preview: reloads THAT page, not the original', () => {
    const simple = { url: `${site}/golden-spud-simple/`, pageId: 7, reloadKey: 1 };
    const widgetEdit = [
      { role: 'user', content: 'chage colro to red\n[Element Reference]\nselector: h1' },
      { role: 'assistant', tools: [ok('mcp__ewb-widgets__replace_in_widget_template', { widget_id: 41 })] },
    ];
    expect(resolveCompletionPage({
      messages: widgetEdit, siteUrl: site, shown: simple, liveUrl: `${site}/`,
      parked: { ...simple, reloadKey: 2 }, pages, previewVisible: true,
    })).toMatchObject({ url: `${site}/`, pageId: 5, reloadKey: 2 });
  });

  it('returns to the edited page with a bumped reloadKey when the person browsed off it', () => {
    expect(resolveCompletionPage({
      messages: editPage(5), siteUrl: site, shown: home, liveUrl: `${site}/about/`,
      parked: null, pages, previewVisible: true,
    })).toMatchObject({ url: `${site}/`, pageId: 5, reloadKey: 3 });
  });

  it('does nothing when the run did no page work', () => {
    expect(resolveCompletionPage({
      messages: [{ role: 'user', content: 'hi' }, { role: 'assistant', content: 'hello' }],
      siteUrl: site, shown: home, parked: null, pages, previewVisible: true,
    })).toBeNull();
  });
});


describe('v2 consolidated surface (mcp__wpos__*)', () => {
  it('a widget save outlines that widget by name', () => {
    expect(classifyVisualEdit('mcp__wpos__widget_save', { name: 'hero_banner', html: '<p/>' })).toMatchObject({
      scope: 'widget', label: 'hero_banner',
    });
    expect(classifyVisualEdit('mcp__wpos-builder__widget_edit', { name: 'hero_banner', file: 'css', old: 'a', new: 'b' })?.selector)
      .toContain('ewb_hero_banner.default');
  });

  it('reads and dry runs never touch the preview', () => {
    for (const t of ['widget_open', 'widget_list', 'widget_diagnose', 'widget_render_test', 'snippet_list', 'snippet_run_once', 'wp_api_read', 'wp_api_search', 'wp_api_details', 'site_file_open', 'site_file_list']) {
      expect(classifyVisualEdit(`mcp__wpos__${t}`, { name: 'x' })).toBeNull();
    }
    expect(classifyVisualEdit('mcp__wpos__widget_save', { name: 'x', dry_run: true })).toBeNull();
  });

  it('wp_api_write is visual only for page or look-and-feel routes', () => {
    expect(classifyVisualEdit('mcp__wpos__wp_api_write', { method: 'POST', route: '/wp/v2/pages/12', body: {} })).toMatchObject({ scope: 'page', pageId: 12 });
    expect(classifyVisualEdit('mcp__wpos__wp_api_write', { method: 'PUT', route: '/wp/v2/template-parts/x' })).toEqual({ scope: 'global' });
    expect(classifyVisualEdit('mcp__wpos__wp_api_write', { method: 'POST', route: '/wc/v3/products', body: {} })).toBeNull();
    expect(classifyVisualEdit('mcp__wpos__wp_api_write', { method: 'POST', route: '/wp/v2/pages/12', dry_run: true })).toBeNull();
  });

  it('site files and placing a widget are visual', () => {
    expect(classifyVisualEdit('mcp__wpos__site_file_activate', { kind: 'theme', name: 'main' })).toEqual({ scope: 'global' });
    expect(classifyVisualEdit('mcp__wpos__widget_place', { action: 'add', name: 'w', page_id: 5 })).toMatchObject({ scope: 'page', pageId: 5 });
  });
});
