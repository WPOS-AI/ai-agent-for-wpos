/**
 * The utility stylesheet the front end ships to AI-generated widgets.
 *
 * WHY THIS EXISTS
 * The front end used to load https://cdn.tailwindcss.com on every page. That
 * CDN build is not a stylesheet — it is the Tailwind compiler, ~400KB of
 * JavaScript that reads the DOM and generates CSS in the browser on every page
 * load. Tailwind says so itself, in the console, on every one of our customers'
 * sites: "cdn.tailwindcss.com should not be used in production." It also made
 * every page of every customer site depend on a third-party host being up.
 *
 * It could not simply be deleted. The live agent prompt (backend
 * prompts/general/v16.md, "UI LIBRARIES (PRE-LOADED)") tells the model these
 * classes are already on the page and to use them, so every widget the AI has
 * ever written may rely on them. This config reproduces exactly what that
 * prompt promises, compiled ahead of time, so the contract holds with no CDN
 * and no compiler in the browser.
 *
 * WHAT IS IN IT — mirror of the prompt's list, and nothing else:
 *   layout      flex, grid, mx-auto, gap-*, p-*, m-*
 *   typography  text-{size}, font-*, leading-*, tracking-*
 *   effects     shadow-*, rounded-*, opacity-*, hover:scale-*, transition-*
 *   responsive  sm: md: lg: xl:
 *   animations  animate-spin, animate-pulse, animate-bounce
 *
 * WHAT IS DELIBERATELY NOT IN IT
 *   `container` (and sm:/md:/lg:/xl:container). The prompt lists it, so it is
 *   still served, but from assets/frontend/css/widget-layout.css: this sheet
 *   only loads on pages whose markup uses one of its classes (PG-016), while
 *   the layout container must be there on every page a widget renders on.
 *
 *   Colours. The same prompt forbids them — "DO NOT use Tailwind color classes
 *   (bg-blue-500, text-gray-900) - they bypass theme!" — because widget colour
 *   has to come from the theme's CSS variables or it stops following the theme.
 *   Shipping the palette would make the forbidden thing work, which is how it
 *   would quietly become the thing everybody does. Leaving it out costs ~60% of
 *   the file size and keeps the theme system meaning something.
 *
 *   Preflight, for the same reason chat.css scopes it (ReactChatPage.php:149):
 *   it is written against `*` and bare element names, so on a customer's site
 *   it would reset THEIR theme, not just our widgets.
 *
 * WHY A SAFELIST RATHER THAN `content`
 * Tailwind normally scans source files and emits only the classes it finds.
 * There are no source files to scan: widget markup is written by the model,
 * stored in wp_wpcursor_ewb_widgets, and can use any combination at any time —
 * including one authored after this file was built. So the set is enumerated
 * instead. 197KB minified, 37.7KB gzipped, cached by the browser, versus a
 * 400KB compiler that re-runs on every page load.
 *
 * REBUILD:  npm run build:widget-css   (from chat-react/)
 * OUTPUT:   assets/frontend/css/widget-utilities.css — committed, like chat.js
 */
module.exports = {
  // Nothing to scan; see the header. The safelist IS the content.
  content: [],
  safelist: [
    // ---- Display and layout ------------------------------------------------
    { pattern: /^(flex|inline-flex|grid|inline-grid|block|inline-block|inline|hidden|table|contents|flow-root)$/, variants: ['sm', 'md', 'lg', 'xl'] },
    // `container` lives in widget-layout.css (see the header).
    { pattern: /^(mx-auto|my-auto)$/, variants: ['sm', 'md', 'lg', 'xl'] },
    { pattern: /^(flex|grid)-(row|row-reverse|col|col-reverse|wrap|wrap-reverse|nowrap|1|auto|initial|none|cols-(1|2|3|4|5|6|7|8|9|10|11|12|none)|rows-(1|2|3|4|5|6|none))$/, variants: ['sm', 'md', 'lg', 'xl'] },
    { pattern: /^(items|justify|content|self|place-items|place-content)-(start|end|center|between|around|evenly|stretch|baseline|auto)$/, variants: ['sm', 'md', 'lg', 'xl'] },
    { pattern: /^(col|row)-(span|start|end)-(1|2|3|4|5|6|7|8|9|10|11|12|full|auto)$/, variants: ['sm', 'md', 'lg', 'xl'] },

    // ---- Spacing -----------------------------------------------------------
    { pattern: /^(p|pt|pr|pb|pl|px|py|m|mt|mr|mb|ml|mx|my|gap|gap-x|gap-y|space-x|space-y)-(0|px|0\.5|1|1\.5|2|2\.5|3|3\.5|4|5|6|7|8|9|10|11|12|14|16|20|24|28|32|36|40|44|48|56|64|72|80|96|auto)$/, variants: ['sm', 'md', 'lg', 'xl'] },

    // ---- Sizing ------------------------------------------------------------
    { pattern: /^(w|h|min-w|min-h|max-w|max-h)-(0|px|1|2|3|4|5|6|8|10|12|16|20|24|32|40|48|56|64|72|80|96|auto|full|screen|min|max|fit|prose|none|xs|sm|md|lg|xl|2xl|3xl|4xl|5xl|6xl|7xl|1\/2|1\/3|2\/3|1\/4|3\/4)$/, variants: ['sm', 'md', 'lg', 'xl'] },

    // ---- Typography (sizes and weights only — colour is the theme's) -------
    { pattern: /^text-(xs|sm|base|lg|xl|2xl|3xl|4xl|5xl|6xl|7xl|8xl|9xl|left|center|right|justify)$/, variants: ['sm', 'md', 'lg', 'xl'] },
    { pattern: /^(font|leading|tracking)-(thin|extralight|light|normal|medium|semibold|bold|extrabold|black|none|tight|snug|relaxed|loose|tighter|wide|wider|widest|3|4|5|6|7|8|9|10)$/, variants: ['sm', 'md', 'lg', 'xl'] },

    // ---- Effects -----------------------------------------------------------
    { pattern: /^(shadow|rounded)(-(sm|md|lg|xl|2xl|3xl|full|none|inner|t|r|b|l|tl|tr|br|bl))?$/, variants: ['sm', 'md', 'lg', 'xl', 'hover'] },
    { pattern: /^opacity-(0|5|10|20|25|30|40|50|60|70|75|80|90|95|100)$/, variants: ['sm', 'md', 'lg', 'xl', 'hover'] },

    // ---- Transitions and transforms (the prompt's `hover:scale-105`) -------
    { pattern: /^(transition|transition-(all|colors|opacity|shadow|transform))$/, variants: ['hover'] },
    { pattern: /^duration-(75|100|150|200|300|500|700|1000)$/ },
    { pattern: /^ease-(linear|in|out|in-out)$/ },
    { pattern: /^(scale|rotate|translate-x|translate-y)-(0|50|75|90|95|100|105|110|125|150|1|2|3|6|12|45|90|180)$/, variants: ['hover', 'focus'] },

    // ---- Animations --------------------------------------------------------
    { pattern: /^animate-(none|spin|ping|pulse|bounce)$/ },

    // ---- Position and overflow --------------------------------------------
    { pattern: /^(relative|absolute|fixed|sticky|static)$/, variants: ['sm', 'md', 'lg', 'xl'] },
    { pattern: /^(overflow|object)-(auto|hidden|visible|scroll|contain|cover|fill|none|scale-down)$/ },
  ],
  corePlugins: {
    // See the header: Preflight is written against `*` and bare element names,
    // so on a customer's site it resets THEIR theme, not our widgets.
    preflight: false,
  },
};
