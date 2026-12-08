=== AI Agent for WPOS ===
Contributors: wposai
Tags: ai, ai agent, ai website builder, page builder, mcp
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 2.7.256
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Chat with an AI agent that builds and edits pages in Elementor or Gutenberg, plus a free SEO engine, undo and a visitor chat. Needs a WPOS account.

== Description ==

AI Agent for WPOS adds a chat screen to wp-admin. You describe what you want, and the agent does the work on your site: it builds pages and sections, edits existing content, sets up SEO, and checks the result. It works with the block editor (Gutenberg) and with Elementor, and it writes native content for each one, so you can keep editing pages by hand afterwards.

The plugin is the WordPress side of the WPOS service (https://wpos.ai). The AI runs on WPOS servers, not on your site. To use the chat and agent you connect the plugin to a WPOS account, and AI usage is counted in WPOS credits. Several features run entirely on your site and work without an account; they are listed below.

**How it works**

1. Install the plugin and open **WPOS** in the admin menu.
2. Connect your WPOS account. The plugin creates an access key for this site and registers it with the WPOS service, so the agent can read and change this site while you chat with it.
3. Ask for what you need, for example "add a pricing section with three plans to the home page" or "write meta descriptions for my service pages". The agent shows each change it makes.
4. Review the result. Every change the agent makes can be undone from the chat.

**Features that need a WPOS account**

* **AI chat and agent.** Builds, edits and reviews pages, posts, templates, menus and media. Usage is metered in WPOS credits.
* **Gutenberg building engine.** Creates pages as standard blocks and validates them against your site's own block editor, so the blocks open cleanly in the editor.
* **Elementor building engine.** Creates pages as Elementor sections, containers and widgets that you can keep editing in Elementor.
* **Site Agent.** An optional chat widget for your visitors that answers questions from your published content and can collect leads. It runs on the WPOS service.
* **Content migration.** Copies posts, pages, media, terms and options from another WordPress site that also runs this plugin. Plugins and themes are not copied; the migration lists the ones you need to install yourself.
* **Design import.** Optionally import from Figma or Google Stitch with your own API key.
* **Use your site from Claude, ChatGPT, Cursor or another AI app (MCP).** As well as the chat in wp-admin, you can add the WPOS MCP server to any AI app that supports the Model Context Protocol and work on your site from there. Copy the server URL from **WPOS → Settings → AI clients**, paste it into the app, and sign in with your WPOS account's email and a 6-digit code we email you. You choose which sites the app may use and whether it may only read, edit content, or have full access. The MCP server runs on the WPOS service and reaches your site through the same connection as the chat; tool calls use WPOS credits.

**Features that work without an account**

* **SEO engine.** Titles and meta descriptions, Open Graph tags, XML sitemaps, robots.txt, llms.txt, schema markup and redirects. It runs on your site and is free, with no licence needed.
* **Undo.** A history of changes made through the plugin, with one-click restore.
* **Design system.** Colours, fonts and spacing tokens that pages built by the agent share.
* **JS and CSS snippets.** Add, enable, disable and delete small JavaScript and CSS snippets. The plugin does not run PHP snippets.
* **Read-only diagnostics.** Site health, error log and database schema views that help you, or the agent, find problems. They never change your site.

**Optional: use your site's abilities from other AI tools without WPOS**

WordPress 6.9 added the Abilities API. This plugin registers its actions as abilities. If you install the official MCP Adapter plugin and turn the option on in the plugin's settings, AI clients that speak the Model Context Protocol (MCP) can use those abilities directly on your site, without the WPOS service. This is off by default.

**What this plugin does not do**

* It never runs PHP code sent by the WPOS service or written by the agent.
* It does not edit plugin or theme files and does not install plugins or themes.
* It does not update itself. Updates come from WordPress.org.
* It does not load fonts, scripts or styles from third-party servers in wp-admin; they ship with the plugin.

== Installation ==

1. In wp-admin, go to **Plugins → Add New**, search for "AI Agent for WPOS", then click **Install Now** and **Activate**.
   Or upload the `ai-agent-for-wpos` folder to `/wp-content/plugins/` and activate it on the **Plugins** screen.
2. Open **WPOS** in the admin menu.
3. To use the AI chat, type your email address and click **Send code**. WPOS emails you a 6-digit code; type it in and the site is connected. If the email has no WPOS account yet, one is created for you; there is no password to choose. If you already have a WPOS licence key, click **Have a license key? Connect another way** instead.
4. Optional: open **Settings** in the plugin to turn on usage analytics, IndexNow, the Site Agent or the MCP Adapter integration. All of them are off by default.

The SEO engine, undo, snippets and diagnostics are available right after activation, without connecting an account.

Requirements: WordPress 6.9 or later and PHP 8.1 or later. Elementor is optional.

== Frequently Asked Questions ==

= Do I need an account? =

For the AI chat, the agent, the Site Agent and content migration, yes: they run on the WPOS service and need a WPOS account. The SEO engine, undo, the design system, JS/CSS snippets and diagnostics work on your site without an account.

= How do I sign in? =

Open **WPOS** in wp-admin, type your email address and click **Send code**. You get an email with a 6-digit code that is valid for 10 minutes. Type it in and you are connected. A new email address gets a free WPOS account automatically; an existing one is signed in and this site is added to that account. Nothing is sent to WPOS until you click **Send code**. You can set a password later at https://app.wpos.ai if you want to use the WPOS dashboard.

= What does it cost? =

The plugin is free. AI work done through the WPOS service uses WPOS credits. A new account starts with 10,000 credits, with no card. After that you can buy credit packs; purchased packs never expire. Details: https://wpos.ai/wordpress-plugin/ and https://wpos.ai/pricing/. The SEO engine and the other local features never use credits.

= Is my content sent anywhere? =

Only when you use a feature that needs the WPOS service. When you chat with the agent, your prompts and the site content the agent reads or writes for that task are sent to the WPOS service, which processes them with AI model providers. If you enable the Site Agent, your published content is sent to WPOS so the agent can answer visitors. Usage analytics are off unless you turn them on. The full list of services, what is sent and when, is in the "External services" section below.

= Can I undo changes? =

Yes. Each change the agent makes is recorded, and you can restore the previous version from the chat or from the undo history. Undo works on changes made through this plugin; it is not a full site backup.

= Does it work without Elementor? =

Yes. Without Elementor the agent builds with the block editor (Gutenberg). If Elementor is active, the agent can build with either one; tell it which you prefer.

= Does it run code on my site? =

The free plugin never executes PHP sent by the WPOS service or written by the agent. It does not install plugins or themes and does not change plugin or theme files. The agent changes your site only through WordPress functions: posts, pages, blocks, Elementor data, media, menus, settings and the JS/CSS snippets you can see and switch off in the Snippets screen.

= How do I delete all data? =

1. In the plugin's **Settings**, turn on **Remove all WPOS data when the plugin is deleted**. You can also add `define( 'WPOS_REMOVE_DATA_ON_UNINSTALL', true );` to `wp-config.php`.
2. Deactivate and delete the plugin from the **Plugins** screen.

This removes the plugin's options, tables, post meta, stored keys, Site Agent leads and uploaded files from your site, and removes the site from your WPOS account. To delete data held by the WPOS service (your account, chat history and Site Agent conversations), delete the site or your account in the WPOS dashboard, or contact WPOS support at https://wpos.ai/contact-us/.

= Can I use Claude, ChatGPT or Cursor instead of the built-in chat? =

Yes. Open **WPOS → Settings → AI clients** and copy the MCP server URL. In Claude, add it as a custom connector; in ChatGPT, create a connector in developer mode; in Cursor, add it as an MCP server. The app opens a WPOS sign-in page: enter your WPOS account's email and the 6-digit code we email you, then choose the sites and the level of access. Tool calls use your WPOS credits, the same as the chat. To disconnect, remove WPOS from the app or revoke the connection in your WPOS dashboard.

= Can I use my own AI provider key? =

No. AI requests go through the WPOS service. You can add your own Figma or Google Stitch key for design import.

= Where is the source code? =

The PHP code in this plugin is not compiled. The chat screen is a React app that is compiled and minified into `assets/chat-react/`. Its human-readable source is available as follows.

The full TypeScript/React source of the chat app, with its build configuration, is in a public repository: https://github.com/wpos-ai/ai-agent-for-wpos [TO CONFIRM: owner to create the public repo]

To rebuild it:

1. Install Node.js 20 or later.
2. Clone the repository and, in its `chat-react/` folder, run `npm ci`.
3. Run `npm run build`. The output is written to `assets/chat-react/`.

The same build also produces `assets/frontend/css/widget-utilities.css` (`npm run build:widget-css`). The code editor in wp-admin is Monaco Editor (MIT licence, https://github.com/microsoft/monaco-editor), shipped in its published minified form.

= Which third-party libraries are bundled? =

All bundled libraries are GPL-compatible. React comes from WordPress itself, not from this plugin.

* `assets/chat-react/`: cherry-markdown, PDF.js, MCP UI client (Apache-2.0); DOMPurify (MPL-2.0 or Apache-2.0); highlight.js (BSD-3-Clause); marked, jsPDF, jsPDF-AutoTable, html2canvas, PostHog JS, MCP SDK, fix-webm-duration (MIT); Lucide (ISC). Sources are on npm under these names.
* `assets/monaco-editor-0.55.1/`: Monaco Editor (MIT), licence included.
* `assets/fonts/`: SIL Open Font License 1.1, licence included.
* `vendor/`: Composer packages under MIT, BSD-3-Clause or Apache-2.0, each with its licence file.

= What about privacy and cookies? =

* **Off by default.** Usage analytics, IndexNow, the Site Agent, voice, Turnstile and the MCP Adapter integration are all off until an administrator turns them on.
* **Personal data export and erasure.** The plugin registers with WordPress's own privacy tools (**Tools → Export Personal Data** and **Tools → Erase Personal Data**). Exporting by email address returns the Site Agent leads stored on your site for that person. Erasing deletes those leads and also asks the WPOS service to delete that visitor's Site Agent conversations.
* **Cookies.** The Site Agent sets the first-party `wpos_sa_conv` cookie for 30 days, only after a visitor starts a chat (see "External services", section 4). The plugin sets no other front-end cookies.
* **Suggested privacy policy text.** If you enable the Site Agent, tell your visitors that chat messages and their IP address are processed by WPOS (and by ElevenLabs if they use voice), and that a 30-day cookie links a chat to a later order.

== Screenshots ==

1. The chat screen: describe a page and the agent builds it, showing each step.
2. A page built with the Elementor engine, open in the Elementor editor for further editing.
3. A page built with the Gutenberg engine, open in the block editor.
4. The SEO engine: titles, meta, sitemaps and schema for a post.
5. The Site Agent chat widget answering a visitor on the front end.

== Changelog ==

= 2.7.256 =
* First release on WordPress.org.
* AI chat and agent for Elementor and the block editor, connected to a WPOS account.
* SEO engine, undo, design system, JS/CSS snippets and read-only diagnostics that work without an account.
* Site Agent visitor chat (optional, off until you enable it).
* Content migration of posts, media, terms and options.
* Optional MCP Adapter integration for the WordPress Abilities API.

== Upgrade Notice ==

= 2.7.256 =
First release on WordPress.org.

== External services ==

This plugin is a client for the WPOS service. Its AI features do not work without a WPOS account. Nothing below is contacted until you connect an account or turn the feature on, except where stated.

WPOS Terms of Service: https://wpos.ai/legal/terms-of-service/
WPOS Privacy Policy: https://wpos.ai/legal/privacy-policy/

= 1. WPOS API (api.wpcursor.com) =

The WPOS backend. The address is https://api.wpcursor.com (WPOS's API domain).

* **Signing in with your email.** When you type your email address and click Send code, the plugin sends that email address and the site URL to WPOS, which emails you a one-time code. When you type the code, the plugin sends the email address, the code, the site URL, site title, WordPress and plugin versions, the plugin edition and its feature list, the WordPress user ID of the person signing in, and a random install ID. WPOS creates a free account for a new email address, or signs in the existing one, and connects this site to it. Nothing is sent before you click Send code.
* **Connecting an account and keeping it valid.** When you connect, and again in the background when the site's signed licence token needs refreshing, the plugin sends: your licence key, the site URL, site title, WordPress and plugin versions, the WordPress user ID of the person connecting, and a random install ID. When you deactivate the plugin, it tells the service the site is inactive.
* **Site access key.** On connecting, the plugin creates an access key for this site and sends it to WPOS. The WPOS service uses it to call this site's REST API and abilities while you work with the agent. You can revoke it at any time by disconnecting the site in the plugin's settings.
* **Your own integration keys.** If you save a Figma, Google Stitch, WooCommerce REST, Monday or Shutterstock key in the plugin, it is stored encrypted on your site and also sent to WPOS, so the agent can use those services for you. Removing the key deletes it from both.
* **Chat.** When you open the chat and send a message, the plugin requests a connection token (sending your WordPress user ID, email address and display name) and then sends your prompts, files you attach, and the site content the agent reads or writes for that task. The WPOS service processes this with third-party AI model providers; see the WPOS privacy policy for the list.
* **Account information.** While the chat screen is open, the plugin loads your plan, credit balance, team permissions and product announcements. While you are on one of the plugin's own admin screens it also re-checks the licence status (licence key and site URL) at most once a minute, to learn which WPOS features your plan includes. Other wp-admin screens make no request.
* **Optional connectors.** If you connect apps such as Google (Search Console, Analytics), Jotform, Shutterstock or a hosting provider, the connection is made and stored by the WPOS service.
* **PageSpeed test.** When you run a speed test, the page URL is sent to WPOS, which tests it with Google PageSpeed Insights.
* **Content migration.** When you migrate a site, the migration key and the content being copied (posts, media, terms, options) pass through the WPOS service between the two sites.
* **Site Agent (if you create one).** Your published posts and pages of the types you choose are sent to WPOS once you create an agent and whenever they change, so the agent can answer from them. See section 4 for visitor traffic.

= 2. WPOS chat connection (wss://api.wpcursor.com/ws) =

A WebSocket to the same service, opened when a logged-in administrator opens the chat screen. It carries the conversation: your messages, the agent's replies, and the requests the agent makes to your site and their results (which include the content being edited). It is closed when you leave the chat screen.

= 3. WPOS server browser (render verification) =

To check its work, the WPOS service runs a headless browser that visits your site from WPOS servers:

* **Public pages** it built or changed, as a logged-out visitor, to verify how they render.
* **Unpublished drafts**, through a signed preview link that shows one post, as a logged-out visitor, for up to 15 minutes. The link is not a login and grants no permissions.
* **The block editor check page** `wp-admin/admin-post.php?action=wpos_gb_runtime` with a signed, single-use token. This page loads your site's own block editor scripts with no logged-in user, so the service can confirm that generated blocks are valid. It saves nothing and grants nothing beyond that one page load.

This happens only while you are using the agent on a connected site. The requests come from WPOS servers, not from your visitors.

= 4. Site Agent visitor chat (WPOS service, if you enable it) =

The Site Agent is off until you create and publish an agent. When it is on, the chat button is added to your pages and the widget loads only when a visitor opens it. From then on the visitor's browser talks to the WPOS API (https://api.wpcursor.com/api/site-agents/v1) directly. It sends the visitor's messages, the page they are on, a session token, and any details they choose to give (for example a name, email or phone number for a callback). As with any web request, the WPOS service receives the visitor's IP address. Conversation transcripts are kept by WPOS for the retention period you set. Leads are stored on your site as a private post type.

By default the plugin protects the chat with a proof-of-work check in the visitor's browser that contacts no third party.

**Attribution cookie.** When a visitor starts a chat, the widget sets a first-party cookie named `wpos_sa_conv` that holds the agent ID and conversation ID, for 30 days. It is used only to link a later order on your site to the chat that led to it. No third party can read it.

**Lead webhook.** If you enter a webhook URL, each new lead is sent to that URL. You choose the destination.

Terms and privacy: the WPOS links above.

= 5. ElevenLabs (voice, if you enable it for a Site Agent) =

Voice conversations are off by default. If you turn voice on for an agent and a visitor clicks the talk button and allows microphone access, the visitor's browser streams their speech to ElevenLabs (wss://api.elevenlabs.io) for real-time speech-to-text, using a single-use token issued by WPOS. The agent's spoken replies are generated by ElevenLabs through the WPOS service. No audio is sent unless the visitor starts voice.

ElevenLabs Terms: https://elevenlabs.io/terms-of-use
ElevenLabs Privacy Policy: https://elevenlabs.io/privacy-policy

= 6. Cloudflare Turnstile (only if you configure it) =

If you choose Turnstile as the Site Agent's bot check and enter your own Turnstile site key and secret, the visitor's browser loads the Turnstile script from challenges.cloudflare.com when a chat starts, and your site sends the resulting token and the visitor's IP address to Cloudflare to verify it.

Cloudflare Terms: https://www.cloudflare.com/website-terms/
Cloudflare Privacy Policy: https://www.cloudflare.com/privacypolicy/
Turnstile Privacy Addendum: https://www.cloudflare.com/turnstile-privacy-policy/

= 7. PostHog (usage analytics, off by default) =

Only if an administrator turns on usage analytics in the plugin's settings. The chat screen then sends product usage events and error reports to PostHog (us.i.posthog.com): interface events, error messages, the plugin version, the site URL and the email address of your WPOS account. With analytics on, the plugin also sends a one-time activation and deactivation event (plugin, WordPress and PHP versions, and the site URL) to the WPOS API. Nothing is sent while analytics are off.

PostHog Terms: https://posthog.com/terms
PostHog Privacy Policy: https://posthog.com/privacy

= 8. IndexNow (off by default) =

Only if you turn on IndexNow in the SEO settings. When a public post is published or updated, your site sends its URL, your site's host name and a site key to api.indexnow.org, which shares it with participating search engines (such as Bing and Yandex) so they can recrawl the page.

IndexNow Terms: https://www.indexnow.org/terms
IndexNow FAQ: https://www.indexnow.org/faq

= 9. Figma and Google Stitch (only with your own key) =

If you save a Figma personal access token, the plugin sends it to the Figma API (api.figma.com) to check it, and the agent uses it to read the designs you ask it to import.
If you save a Google Stitch API key, the plugin sends it to Google's Stitch service (stitch.googleapis.com) to check it, and the agent uses it to read your Stitch projects.
Both keys are also passed to WPOS (see section 1).

Figma Terms: https://www.figma.com/legal/tos/
Figma Privacy Policy: https://www.figma.com/legal/privacy/
Google Terms: https://policies.google.com/terms
Google Privacy Policy: https://policies.google.com/privacy

= 10. Google Fonts (only where a design uses them) =

The plugin does not load Google Fonts in wp-admin. On the front end, Google Fonts are requested from fonts.googleapis.com and fonts.gstatic.com only when:

* a page design the agent generated, or a template you apply, uses a Google font.

The visitor's browser then sends its IP address to Google when it loads the font. You can instead use **Self-host fonts**: your server downloads the font files from Google once and serves them from your own site, after which visitors no longer contact Google.

Google Fonts privacy FAQ: https://developers.google.com/fonts/faq/privacy
Google Privacy Policy: https://policies.google.com/privacy

= 11. WPOS hosted MCP server (https://api.wpcursor.com/api/connect/mcp) =

Used only if you connect an AI app (Claude, ChatGPT, Cursor or another MCP client) to WPOS from **Settings → AI clients**. The plugin itself only shows the URL; the AI app talks to the WPOS service.

* **Signing in.** The AI app opens a WPOS sign-in page. The email address you type is sent to WPOS, which emails you a 6-digit code. Nothing is sent from your site for this step.
* **While the app works.** Each time the app calls a tool, the WPOS service calls this site's MCP endpoint (`/wp-json/wpcursor-ewb/v1/mcp`) with the site access key from section 1, limited to the access you chose (read, edit content or full). The tool's arguments go to your site and its result (which can include site content) goes back through WPOS to the AI app and its provider (for example Anthropic, OpenAI or Cursor), under that provider's own terms.
* **Credits.** WPOS counts tool calls against your account's credits on its own servers. The plugin does not meter or limit anything locally.
* **Stopping it.** Remove WPOS from the AI app, or revoke the connection in the WPOS dashboard. Disconnecting the site in the plugin's settings also stops all access.
