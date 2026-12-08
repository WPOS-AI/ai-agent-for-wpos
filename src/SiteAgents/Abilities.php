<?php

namespace WPOS\SiteAgents;

defined('ABSPATH') || exit;

use WPOS\Abilities\McpExposure;

/**
 * The site's AI assistants (receptionist, tutor, …) as WordPress abilities
 * (wpos-site-agents/*). Most act on one assistant: pass `agent` (an id from
 * list-agents) or leave it out for the main one. Skills are connected here too:
 * discover-site → save-skill → try-skill-tool → update {skills}.
 *
 * Registering them as abilities is what makes the agent AI-native: the
 * WPOS chat agent (backend wp-abilities server), the site MCP endpoint
 * (ability_wpos-site-agents_* tools) and owners' own agents all get the same
 * operations the panel has, with the same rules (ReceptionistService).
 *
 * Reads are readonly (read scope). Changes need an administrator. Adding an AI
 * provider key is deliberately not an ability: a key pasted into a chat would
 * be stored in that chat's transcript. Agents can switch the AI supply mode,
 * and point the owner to the Site Agents panel to add a key.
 */
final class Abilities
{
    public const CATEGORY = 'wpos-site-agents';
    private static bool $registered = false;
    private static bool $full = true;
    private const ENTRY = ['get-status', 'setup', 'list-agents'];

    public static function init(): void
    {
        add_action('wp_abilities_api_categories_init', [self::class, 'registerCategory']);
        add_action('wp_abilities_api_init', [self::class, 'register']);
    }

    public static function registerCategory(): void
    {
        if (function_exists('wp_register_ability_category')) {
            wp_register_ability_category(self::CATEGORY, [
                'label'       => 'WPOS Site Agents',
                'description' => 'The AI assistants that talk to this site\'s visitors (receptionist, tutor, anything): create them, connect them to the site\'s plugins and data, change and test them, read their conversations and manage leads.',
            ]);
        }
    }

    public static function register(): void
    {
        if (self::$registered || !function_exists('wp_register_ability')) {
            return;
        }
        self::$registered = true;
        // A site with no agent yet only gets the way in (status, set one up), so
        // every connected site's tool list stays small until it uses Site Agents.
        self::$full = SiteAgents::agents() !== [];

        $none = ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false];
        $settings = [
            'name'                => ['type' => 'string', 'maxLength' => 80, 'description' => 'Name shown in the chat header, e.g. "Sunny".'],
            'business_name'       => ['type' => 'string', 'maxLength' => 120],
            'greeting'            => ['type' => 'string', 'maxLength' => 300, 'description' => 'First message visitors see.'],
            'instructions'        => ['type' => 'string', 'maxLength' => 4000, 'description' => 'What the owner wants from the agent, in plain words (tone, priorities, what to collect). Facts must live on the site\'s pages, not here.'],
            'accent_color'        => ['type' => 'string', 'pattern' => '^#[0-9a-fA-F]{6}$'],
            'take_leads'          => ['type' => 'boolean', 'description' => 'Collect contact details for leads and callbacks (the visitor confirms before sending).'],
            'pass_to_team'        => ['type' => 'boolean', 'description' => 'Offer to send questions it cannot answer to the team.'],
            'product_finder'      => ['type' => 'boolean', 'description' => 'WooCommerce shops: find products with LIVE price, sale and per-option stock, shown to visitors as cards with Add to cart buttons.'],
            'lead_email'          => ['type' => 'string', 'description' => 'Where lead emails go. Empty = the site admin email.'],
            'show_on_site'        => ['type' => 'boolean', 'description' => 'Show the chat button to visitors.'],
            'supply_mode'         => ['type' => 'string', 'enum' => ['auto', 'wpos', 'byok'], 'description' => 'Who pays for the AI: auto (own key if connected, else WPOS credits), wpos (WPOS credits), byok (only the owner\'s own key; paid plans).'],
            'monthly_cap_usd'     => ['type' => 'number', 'minimum' => 0, 'maximum' => 10000, 'description' => 'Monthly AI spending limit in USD, for credits and own keys.'],
            'fallback_to_credits' => ['type' => 'boolean', 'description' => 'Can only be switched OFF here. Switching it on (paying WPOS credits when the owner\'s key fails) is the owner\'s decision in the panel.'],
            'retention_days'      => ['type' => 'integer', 'minimum' => 1, 'maximum' => 365, 'description' => 'Delete conversation transcripts after this many days (default 30).'],
            'disclosure'          => ['type' => 'string', 'minLength' => 12, 'maxLength' => 240, 'description' => 'The line telling visitors they are talking to an AI. Can be reworded or translated, not removed (EU AI Act).'],
            'lead_webhook_url'    => ['type' => 'string', 'description' => 'https URL that receives every new lead as signed JSON (Zapier/Make catch hook, n8n, a CRM). Empty removes it. Use wpos-site-agents/test-webhook after setting it.'],
            'weekly_digest'       => ['type' => 'boolean', 'description' => 'Email the owner a Monday summary: leads by status, unanswered questions, conversations.'],
            'checks'              => ['type' => 'array', 'maxItems' => 20, 'description' => 'Quality checks: golden questions and what a right answer must (not) contain, e.g. {"question":"How much is a boiler service?","must_include":["£99"]}. Replaces the whole list. Base them on facts from the site\'s pages. Run them with wpos-site-agents/run-checks.',
                'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['question'], 'properties' => [
                    'question'         => ['type' => 'string', 'maxLength' => 300],
                    'must_include'     => ['type' => 'array', 'maxItems' => 6, 'items' => ['type' => 'string', 'maxLength' => 120]],
                    'must_not_include' => ['type' => 'array', 'maxItems' => 6, 'items' => ['type' => 'string', 'maxLength' => 120]],
                ]]],
            'skills'              => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Skill ids switched on for this assistant (see list-skills). Replaces the list. A skill gives it tools on this site, e.g. a course skill for a tutor.'],
            'show_on'             => ['type' => 'string', 'enum' => ['everywhere', 'selected'], 'description' => 'Where the chat button appears: everywhere, or only on post_types / post_ids. A page shows one assistant: the most specific one that fits.'],
            'post_types'          => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'With show_on=selected: e.g. ["course","lesson"].'],
            'post_ids'            => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'With show_on=selected: specific pages.'],
            'audience'            => ['type' => 'string', 'description' => 'Who can chat: everyone, logged_in, or role:<role> (e.g. role:student). Page access is the site\'s own: people who cannot open a lesson are sent away from it before the chat shows.'],
            'reply_length'        => ['type' => 'string', 'enum' => ['short', 'normal', 'long'], 'description' => 'short suits a receptionist; normal or long suits a tutor that explains.'],
            'voice'               => ['type' => 'object', 'additionalProperties' => false, 'description' => 'Voice: visitors talk to the agent and hear it answer (needs an ElevenLabs key, which only the owner adds in the panel). Pick voice_id from list-voices. Only the fields given change.', 'properties' => [
                'enabled'         => ['type' => 'boolean'],
                'voice_id'        => ['type' => 'string', 'pattern' => '^[A-Za-z0-9]{8,40}$'],
                'voice_name'      => ['type' => 'string', 'maxLength' => 60],
                'quality'         => ['type' => 'string', 'enum' => ['fast', 'expressive'], 'description' => 'fast: quickest replies (recommended); expressive: richer voice, a little slower.'],
                'speed'           => ['type' => 'number', 'minimum' => 0.7, 'maximum' => 1.2],
                'stability'       => ['type' => 'number', 'minimum' => 0, 'maximum' => 1, 'description' => 'Lower = more expressive, higher = steadier.'],
                'language'        => ['type' => 'string', 'pattern' => '^([a-z]{2,3})?$', 'description' => 'Main language visitors speak (ISO 639-1, e.g. en); empty = detect.'],
                'button_label'    => ['type' => 'string', 'maxLength' => 30],
                'spoken_greeting' => ['type' => 'string', 'maxLength' => 240, 'description' => 'What the agent says when a call opens; one short sentence.'],
            ]],
            'theme'               => self::themeSchema(),
            'link_domains'        => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'string', 'maxLength' => 253], 'description' => 'Hosts the chat may show as clickable links, e.g. ["cal.com","app.example.com"] (subdomains included; this site\'s own pages always link). Other https links appear as plain text. [] = any https link. Replaces the list; it applies to every assistant on the site.'],
            'custom_css'          => ['type' => ['string', 'null'], 'maxLength' => 8000, 'description' => 'Extra CSS for the chat widget, for anything theme does not cover. It runs inside the widget only (Shadow DOM) and cannot affect the site. Classes: .launch (button), .launch.label, .panel, .head, .av (avatar), .ttl, .sub, .badge, .disc, .log, .m.bot, .m.me, .sugs, .sug, .src a, .card, .btn, .inp textarea, .inp button, .foot. CSS variables: --a accent, --hb/--ht header, --pb panel, --tx text, --bb/--bt bot bubble, --ut user text, --r radius, --fs font size, --ff font. @import and external url() are removed. Send the whole stylesheet; null or "" removes it.'],
        ];

        self::add('get-status', [
            'label'       => 'Get site agent status',
            'description' => 'Everything about one of this site\'s site agents: whether it exists and is live, its settings, who pays for the AI right now, this month\'s conversations, outcomes, cost and unanswered questions, how many pages it has read, and lead counts. Call this first.',
            'input'       => $none,
            'readonly'    => true,
            'run'         => static fn() => self::statusView(ReceptionistService::state()),
        ]);

        self::add('setup', [
            'label'       => 'Set up the agent',
            'description' => 'Create an AI assistant for this site (or update the current one), show it to visitors and have it read every published page. new=true adds another one next to the existing ones (up to 5). template: receptionist (answers, takes leads and callbacks, hands over), tutor (teaches signed-in learners and explains at length; connect it to the course plugin with skills and set where it shows), faq (answers only), leads (collects enquiries), custom (blank; write instructions and pick skills). Any setting from wpos-site-agents/update can be passed too.',
            'input'       => ['type' => 'object', 'additionalProperties' => false, 'properties' => array_merge([
                'template' => ['type' => 'string', 'enum' => ReceptionistService::TEMPLATES],
                'new'      => ['type' => 'boolean', 'description' => 'Add a new assistant instead of changing the current one.'],
            ], $settings)],
            'run'         => static fn(array $in) => self::guardMoney($in) ?? self::statusView(ReceptionistService::setup(self::inheritMoney($in))),
        ]);

        self::add('update', [
            'label'       => 'Change the agent',
            'description' => 'Change any site agent setting, including its complete look (theme: position, size, fonts, every colour, launcher, avatar, subtitle, starter questions, branding; custom_css for anything else). Only the fields given are changed. To change what it knows (prices, hours, services), edit the site\'s pages instead: it re-reads them automatically within a minute. AI provider keys can only be added by the owner in the Site Agents panel.',
            'input'       => ['type' => 'object', 'additionalProperties' => false, 'properties' => array_merge($settings, [
                'status' => ['type' => 'string', 'enum' => ['live', 'paused'], 'description' => 'paused stops it answering anywhere, including tests.'],
            ])],
            'run'         => static fn(array $in) => self::guardMoney($in) ?? self::statusView(ReceptionistService::update($in)),
        ]);

        self::add('test', [
            'label'       => 'Ask the agent a question',
            'description' => 'Ask an assistant a question exactly as a visitor would, and get its answer, the pages it used and any lead it would collect. Use it to check a change worked. Works while hidden from visitors. Tests never send leads. Pass conversation_id from a previous test to continue it; as_user_id and page_url to test as a particular person (a student) on a particular page (a lesson).',
            'input'       => ['type' => 'object', 'additionalProperties' => false, 'required' => ['message'], 'properties' => [
                'message'         => ['type' => 'string', 'maxLength' => 2000],
                'conversation_id' => ['type' => 'string'],
                'as_user_id'      => ['type' => 'integer', 'minimum' => 0, 'description' => 'Chat as this user (e.g. a student) to see exactly what they get; 0 = a logged-out visitor. Leave out to chat as yourself.'],
                'page_url'        => ['type' => 'string', 'description' => 'Behave as if the visitor were on this page of the site (e.g. a lesson).'],
            ]],
            'run'         => static fn(array $in) => ReceptionistService::test((string) $in['message'], $in['conversation_id'] ?? null, isset($in['as_user_id']) ? (int) $in['as_user_id'] : null, (string) ($in['page_url'] ?? '')),
        ]);

        self::add('resync', [
            'label'       => 'Re-read the site',
            'description' => 'Make the agent read every published page, post and product again now. Normally not needed: edits are picked up automatically.',
            'input'       => $none,
            'run'         => static fn() => ReceptionistService::resync(),
        ]);

        self::add('bot-protection', [
            'label'       => 'Bot protection',
            'description' => 'The check before any chat starts on this site (all assistants): proof_of_work (invisible, default), turnstile (Cloudflare; the owner adds its keys in the panel) or off. Leave mode out to read the current setting. Turning it off is only for testing.',
            'input'       => ['type' => 'object', 'additionalProperties' => false, 'properties' => [
                'mode' => ['type' => 'string', 'enum' => BotGuard::MODES],
            ]],
            'scoped'      => false,
            'run'         => static function (array $in) {
                if (isset($in['mode'])) {
                    $ok = BotGuard::save(['mode' => $in['mode']]);
                    if (is_wp_error($ok)) {
                        return $ok;
                    }
                }
                return BotGuard::view();
            },
        ]);

        self::add('list-leads', [
            'label'       => 'List leads',
            'description' => 'Leads, callback requests and messages the agent collected, newest first, with contact details, status and notes.',
            'input'       => ['type' => 'object', 'additionalProperties' => false, 'properties' => [
                'status' => ['type' => 'string', 'enum' => ReceptionistService::LEAD_STATUSES],
                'kind'   => ['type' => 'string', 'enum' => ['lead', 'callback', 'handoff', 'message']],
                'since'  => ['type' => 'string', 'description' => 'Only leads after this date (YYYY-MM-DD).'],
                'limit'  => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
            ]],
            'readonly'    => true,
            'scoped'      => false,
            'run'         => static fn(array $in) => ReceptionistService::leads($in),
        ]);

        self::add('update-lead', [
            'label'       => 'Update a lead',
            'description' => 'Set a lead\'s status (new, contacted, won, lost) and/or add a note.',
            'input'       => ['type' => 'object', 'additionalProperties' => false, 'required' => ['lead_id'], 'properties' => [
                'lead_id' => ['type' => 'integer'],
                'status'  => ['type' => 'string', 'enum' => ReceptionistService::LEAD_STATUSES],
                'note'    => ['type' => 'string', 'maxLength' => 2000],
            ]],
            'scoped'      => false,
            'run'         => static fn(array $in) => ReceptionistService::updateLead((int) $in['lead_id'], $in),
        ]);

        self::add('list-conversations', [
            'label'       => 'List conversations',
            'description' => 'Recent visitor conversations, newest first: outcome (answered, lead, handoff, unanswered), first question, page, message count. is_test marks owner tests.',
            'input'       => ['type' => 'object', 'additionalProperties' => false, 'properties' => [
                'limit'  => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                'before' => ['type' => 'string', 'description' => 'Paging: last_message_at of the oldest row already seen.'],
            ]],
            'readonly'    => true,
            'run'         => static fn(array $in) => ReceptionistService::conversations((int) ($in['limit'] ?? 30), $in['before'] ?? null),
        ]);

        self::add('get-conversation', [
            'label'       => 'Read a conversation',
            'description' => 'The full transcript of one conversation, with the pages cited and any lead it proposed or sent.',
            'input'       => ['type' => 'object', 'additionalProperties' => false, 'required' => ['conversation_id'], 'properties' => [
                'conversation_id' => ['type' => 'string'],
            ]],
            'readonly'    => true,
            'run'         => static fn(array $in) => ReceptionistService::conversation((string) $in['conversation_id']),
        ]);

        self::add('run-checks', [
            'label'       => 'Run quality checks',
            'description' => 'Ask the agent every quality-check question as a visitor would and grade the answers (must include / must not include / no price that is not on the site). Returns pass, fail or error per question with reasons. error means it could not be asked (e.g. the AI key\'s free-tier rate limit), not that the answer was wrong: wait a minute and run again, never change instructions or pages because of an error. Use after changing instructions or site content.',
            'input'       => $none,
            'run'         => static fn() => ReceptionistService::runChecks(),
        ]);

        self::add('test-webhook', [
            'label'       => 'Send a test lead to the webhook',
            'description' => 'Send a sample lead to the configured lead webhook (signed like a real one) and report the response, so field mapping in Zapier/Make/a CRM can be checked.',
            'input'       => $none,
            'scoped'      => false,
            'run'         => static fn() => LeadRouting::test(),
        ]);

        self::add('weekly-digest', [
            'label'       => 'Weekly digest',
            'description' => 'The owner\'s weekly summary (leads by status, unanswered questions, conversations). send=false returns it as text to read or summarise; send=true emails it to the lead email now.',
            'input'       => ['type' => 'object', 'additionalProperties' => false, 'properties' => ['send' => ['type' => 'boolean']]],
            'scoped'      => false,
            'run'         => static fn(array $in) => !empty($in['send']) ? LeadRouting::sendDigest(true) : LeadRouting::digest(),
        ]);

        wp_register_ability(self::CATEGORY . '/erase-visitor-data', [
            'label'               => 'Erase a visitor\'s data',
            'description'         => 'Right to erasure: delete everything the agent holds about one visitor — their leads on this site and their conversations on WPOS. Match by email, phone or conversation id. Cannot be undone; confirm with the owner first.',
            'category'            => self::CATEGORY,
            'input_schema'        => ['type' => 'object', 'additionalProperties' => false, 'default' => [], 'properties' => [
                'email' => ['type' => 'string'], 'phone' => ['type' => 'string'], 'conversation_id' => ['type' => 'string'],
            ]],
            'permission_callback' => static fn(): bool => current_user_can('manage_options'),
            'execute_callback'    => static fn($in = null) => Privacy::erase(is_array($in) ? $in : []),
            'meta'                => ['show_in_rest' => true, 'mcp' => ['public' => McpExposure::isPublic()], 'annotations' => ['readonly' => false, 'destructive' => true, 'idempotent' => true]],
        ]);

        self::add('list-agents', [
            'label'       => 'List the assistants',
            'description' => 'Every AI assistant on this site: id, name, template, live or paused, shown or hidden, skills, where it appears and for whom. Use the id as `agent` in the other abilities.',
            'input'       => $none,
            'readonly'    => true,
            'scoped'      => false,
            'run'         => static fn() => ['agents' => ReceptionistService::agents(), 'templates' => ReceptionistService::TEMPLATES],
        ]);

        self::add('delete-agent', [
            'label'       => 'Delete an assistant',
            'description' => 'Remove an assistant from the site: it stops answering everywhere. Its conversations and usage are kept on record. Ask the owner first.',
            'input'       => $none,
            'destructive' => true,
            'run'         => static fn() => ReceptionistService::deleteAgent(),
        ]);

        self::add('discover-site', [
            'label'       => 'Discover what assistants can connect to',
            'description' => 'What is on this site that an assistant could use: active plugins, skills already available, WordPress abilities (by namespace), REST API namespaces, and content types. Call with no focus for the overview, then focus=abilities|rest with namespace, or focus=content with post_type, before writing a skill with save-skill.',
            'input'       => ['type' => 'object', 'additionalProperties' => false, 'properties' => [
                'focus'     => ['type' => 'string', 'enum' => ['overview', 'abilities', 'rest', 'content']],
                'namespace' => ['type' => 'string', 'description' => 'For abilities (e.g. lifterlms) or rest (e.g. tribe/events/v1).'],
                'post_type' => ['type' => 'string', 'description' => 'For content.'],
            ]],
            'readonly'    => true,
            'scoped'      => false,
            'run'         => static function (array $in) {
                switch ($in['focus'] ?? 'overview') {
                    case 'abilities': return Discovery::abilities((string) ($in['namespace'] ?? ''));
                    case 'rest':      return Discovery::rest((string) ($in['namespace'] ?? ''));
                    case 'content':   return Discovery::content((string) ($in['post_type'] ?? ''));
                }
                return Discovery::overview();
            },
        ]);

        self::add('list-skills', [
            'label'       => 'List skills',
            'description' => 'Skills this site can give its assistants: built-in ones (from plugins) and ones saved with save-skill, with their tools and audiences, and whether each is available now. Saved skills include their full definition so they can be edited.',
            'input'       => $none,
            'readonly'    => true,
            'scoped'      => false,
            'run'         => static fn() => ['skills' => Skills::catalog(), 'saved' => array_values(CustomSkills::stored())],
        ]);

        self::add('save-skill', [
            'label'       => 'Connect a skill',
            'description' => 'Create or replace a skill: tools that let an assistant use something on this site, with no code. Each tool has a kind: '
                . 'ability (a read-only WordPress ability: "ability"), rest (a GET route of any plugin\'s REST API: "route", placeholders like {id} filled from args), '
                . 'query (search a post type: "post_type", "fields" from title|url|excerpt|content|date|author|price|meta:<key>|tax:<taxonomy>, "access" public|own, "limit"), '
                . 'page (read a page of this site exactly as the visitor sees it, including members-only and course pages: "url" arg or fixed), '
                . 'form (submit a form on the site AS THE VISITOR, for anything a visitor does by hand: enrol, book, RSVP, join a list; "fixed.url" = the page with the form, "form_match" = text in the form\'s id/class/action/button, "field_map" = {arg: input name}; the page\'s own hidden fields and nonces are used). '
                . 'browser (a REST call made BY THE VISITOR\'S OWN BROWSER on this site, for what lives in their session such as the shop cart: "route" e.g. /wc/store/v1/cart/add-item, "method", "body" with {arg} placeholders e.g. {"id":"{product_id}","quantity":"{quantity}"}, "nonce" {from: a GET route, header: e.g. "Nonce"} when the API needs one (WooCommerce Store API does: from /wc/store/v1/cart, header Nonce), "reversible": true for cart/coupon changes so they happen without a confirm card, "ui" {note: "Added {quantity}…", count/total/minor_unit/prefix: dot-paths in the response for a cart summary, link: "/checkout/", link_label: "Checkout", report: dot-paths the assistant needs next turn, e.g. ["items.*.key","items.*.name","items.*.quantity"] so it can change or remove items}; checkout, payment and order routes are refused: the assistant fills the cart, the visitor pays on the checkout page), '
                . 'navigate (a button to a page of the site: fixed.url or an url arg with an enum; "button" label). '
                . 'Tools that change something (form, a non-read-only ability, a rest tool with "method" POST/PUT/PATCH/DELETE, a browser tool that is not reversible) need a "confirm_title" (one line the visitor confirms, with {arg} placeholders, e.g. "Enrol in {course}") and give args a "label": the assistant can only propose them, the visitor confirms on a card, and only then it runs. Destructive abilities are never allowed. '
                . 'Every tool runs AS THE VISITOR (logged out, or their own login), so the plugin\'s own permissions decide what they get. '
                . '"args" = what the assistant may pass ({name: {type, description, enum, required}}); "fixed" = values pinned by you; "self_arg" = an argument that always gets the visitor\'s own user id (e.g. "student_id"), never the assistant\'s choice; "returns" = dot-paths to keep from the result (e.g. ["title","lessons.*.title"]); secrets are always stripped. '
                . 'private_post_types keeps content out of the public search index (lessons, member pages). Use discover-site first; test with try-skill-tool; then update {skills:[id]} on an assistant.',
            'input'       => ['type' => 'object', 'additionalProperties' => false, 'required' => ['id', 'tools'], 'properties' => [
                'id'                 => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_-]{1,39}$'],
                'label'              => ['type' => 'string', 'maxLength' => 80],
                'description'        => ['type' => 'string', 'maxLength' => 400],
                'prompt'             => ['type' => 'string', 'maxLength' => 800, 'description' => 'One or two rules for the assistant when this skill is on, e.g. "Only offer event dates the events tool returned."'],
                'private_post_types' => ['type' => 'array', 'items' => ['type' => 'string']],
                'tools'              => ['type' => 'array', 'minItems' => 1, 'maxItems' => 12, 'items' => ['type' => 'object', 'required' => ['name', 'kind', 'description'], 'properties' => [
                    'name'           => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]{2,47}$'],
                    'kind'           => ['type' => 'string', 'enum' => CustomSkills::KINDS],
                    'description'    => ['type' => 'string', 'description' => 'When the assistant should use it and what it returns.'],
                    'ability'        => ['type' => 'string'],
                    'route'          => ['type' => 'string'],
                    'post_type'      => ['type' => 'string'],
                    'fields'         => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'query: title|url|excerpt|content|date|author|price|image|meta:<key>|tax:<taxonomy>. With title and url (and image/price) results show as cards.'],
                    'access'         => ['type' => 'string', 'enum' => ['public', 'own']],
                    'limit'          => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
                    'args'           => ['type' => 'object'],
                    'fixed'          => ['type' => 'object'],
                    'self_arg'       => ['type' => 'string'],
                    'requires_login' => ['type' => 'boolean'],
                    'returns'        => ['type' => 'array', 'items' => ['type' => 'string']],
                    'method'         => ['type' => 'string', 'enum' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE']],
                    'form_match'     => ['type' => 'string'],
                    'success_text'   => ['type' => 'string', 'description' => 'form tools: text the result page shows when it worked. Without it, success means the form is no longer offered to the visitor.'],
                    'field_map'      => ['type' => 'object'],
                    'confirm_title'  => ['type' => 'string', 'maxLength' => 120],
                    'body'           => ['type' => 'object'],
                    'nonce'          => ['type' => 'object'],
                    'ui'             => ['type' => 'object'],
                    'reversible'     => ['type' => 'boolean'],
                    'button'         => ['type' => 'string', 'maxLength' => 40],
                ]]],
            ]],
            'scoped'      => false,
            'run'         => static fn(array $in) => ReceptionistService::saveSkill($in),
        ]);

        self::add('delete-skill', [
            'label'       => 'Delete a skill',
            'description' => 'Delete a saved skill and switch it off on every assistant.',
            'input'       => ['type' => 'object', 'additionalProperties' => false, 'required' => ['id'], 'properties' => ['id' => ['type' => 'string']]],
            'destructive' => true,
            'scoped'      => false,
            'run'         => static fn(array $in) => ReceptionistService::deleteSkill((string) $in['id']),
        ]);

        self::add('try-skill-tool', [
            'label'       => 'Try a skill tool',
            'description' => 'Run one skill tool exactly as a visitor would trigger it, and see the result the assistant would get: as_user_id 0 (logged out) or a real user id (e.g. a student). Always try both before switching a skill on, and check nothing private comes back for the logged-out case. page_url sets "the page the visitor is on".',
            'input'       => ['type' => 'object', 'additionalProperties' => false, 'required' => ['tool'], 'properties' => [
                'tool'       => ['type' => 'string'],
                'args'       => ['type' => 'object'],
                'as_user_id' => ['type' => 'integer', 'minimum' => 0],
                'page_url'   => ['type' => 'string'],
                'execute'    => ['type' => 'boolean', 'description' => 'For tools that change things (forms, bookings): false (default) is a dry run that finds and fills the form or shows the call without doing it. true really does it for that user. Only with the owner\'s go-ahead.'],
            ]],
            'scoped'      => false,
            'run'         => static fn(array $in) => ReceptionistService::trySkillTool((string) $in['tool'], (is_array($in['args'] ?? null) ? $in['args'] : []) + ['_page_url' => (string) ($in['page_url'] ?? '')], (int) ($in['as_user_id'] ?? 0), !empty($in['execute'])),
        ]);

        // ---- Experiences: building blocks → any shape --------------------------------
        $expView = static fn(array $e) => [
            'id' => $e['id'], 'name' => $e['name'], 'agent' => $e['agent_id'], 'placement' => $e['spec']['placement'], 'enabled' => $e['enabled'],
            'shortcode' => '[wpos_experience id="' . $e['id'] . '"]', 'preview_url' => Experiences::previewUrl($e['id']),
        ];
        self::add('list-blocks', [
            'label'       => 'List the building blocks',
            'description' => 'The blocks (layout, content, inputs, AI, data, buttons), actions, placements and prebuilt shapes for building visitor-facing AI experiences: a product-finder quiz, an AI search bar, a shopping concierge page, a guided form, or any shape. Read this before save-experience.',
            'input'       => $none,
            'readonly'    => true,
            'scoped'      => false,
            'run'         => static fn() => ExperienceKit::catalog() + ['presets' => ExperienceKit::presets()],
        ]);
        self::add('list-experiences', [
            'label'       => 'List experiences',
            'description' => 'The experiences built on this site, with where they show, their shortcode and a preview link.',
            'input'       => $none,
            'readonly'    => true,
            'scoped'      => false,
            'run'         => static fn() => ['experiences' => array_values(array_map($expView, Experiences::all()))],
        ]);
        self::add('get-experience', [
            'label'       => 'Get an experience',
            'description' => 'One experience with its full block tree (to change it, edit the tree and save-experience with the same id).',
            'input'       => ['type' => 'object', 'additionalProperties' => false, 'required' => ['id'], 'properties' => ['id' => ['type' => 'string']]],
            'readonly'    => true,
            'scoped'      => false,
            'run'         => static fn(array $in) => Experiences::get((string) $in['id']) ?? new \WP_Error('not_found', 'No experience with that id.', ['status' => 404]),
        ]);
        self::add('save-experience', [
            'label'       => 'Build an experience',
            'description' => 'Create or replace a visitor-facing AI experience. Start from a prebuilt shape ("preset" + "params", e.g. {"preset":"quiz","params":{"search_tool":"find_products","add_tool":"add_to_cart","cart_tool":"view_cart","questions":[…]}}) or give the whole block tree as "spec" ({"placement":"inline","values":{…},"root":{…}}, see list-blocks). Blocks can only use tools of the assistant\'s switched-on skills; mistakes come back with exactly what to fix. Then open preview_url to check it, and place it with place-experience, the block/Elementor widget, or the shortcode. Floating/sidebar/modal placements show on the pages chosen with show_on/post_types/post_ids.',
            'input'       => ['type' => 'object', 'additionalProperties' => false, 'properties' => [
                'id'         => ['type' => 'string', 'description' => 'Keep the same id to replace an experience.'],
                'name'       => ['type' => 'string', 'maxLength' => 80],
                'agent'      => ['type' => 'string', 'description' => 'Which assistant powers it (list-agents). Default: the main one.'],
                'preset'     => ['type' => 'string', 'enum' => array_keys(ExperienceKit::presets())],
                'params'     => ['type' => 'object'],
                'spec'       => ['type' => 'object'],
                'enabled'    => ['type' => 'boolean'],
                'show_on'    => ['type' => 'string', 'enum' => ['everywhere', 'selected']],
                'post_types' => ['type' => 'array', 'items' => ['type' => 'string']],
                'post_ids'   => ['type' => 'array', 'items' => ['type' => 'integer']],
            ]],
            'scoped'      => false,
            'run'         => static function (array $in) use ($expView) {
                $e = Experiences::save($in);
                return is_wp_error($e) ? $e : $expView($e) + ['next' => 'Open preview_url to check it (tests there never send or confirm anything), then place it.'];
            },
        ]);
        self::add('place-experience', [
            'label'       => 'Put an experience on a new page',
            'description' => 'Create a page that shows the experience (draft unless status is publish). For an existing page, add the shortcode or the WPOS block/Elementor widget instead.',
            'input'       => ['type' => 'object', 'additionalProperties' => false, 'required' => ['id', 'title'], 'properties' => [
                'id' => ['type' => 'string'], 'title' => ['type' => 'string', 'maxLength' => 120], 'status' => ['type' => 'string', 'enum' => ['draft', 'publish']],
            ]],
            'scoped'      => false,
            'run'         => static fn(array $in) => Experiences::createPage((string) $in['id'], (string) $in['title'], (string) ($in['status'] ?? 'draft')),
        ]);
        self::add('delete-experience', [
            'label'       => 'Delete an experience',
            'description' => 'Delete an experience. Pages that use its shortcode will show nothing in its place.',
            'input'       => ['type' => 'object', 'additionalProperties' => false, 'required' => ['id'], 'properties' => ['id' => ['type' => 'string']]],
            'destructive' => true,
            'scoped'      => false,
            'run'         => static fn(array $in) => Experiences::delete((string) $in['id']) ? ['deleted' => $in['id']] : new \WP_Error('not_found', 'No experience with that id.', ['status' => 404]),
        ]);

        self::add('list-voices', [
            'label'       => 'List voices',
            'description' => 'The voices the agent can speak with (ElevenLabs library): voice_id, name, gender, accent, age, description, use case and a preview URL. Pick one that fits the brand and set it with update {voice: {voice_id, voice_name, enabled: true}}.',
            'input'       => $none,
            'readonly'    => true,
            'run'         => static fn() => ReceptionistService::voices(),
        ]);

        self::add('list-unanswered', [
            'label'       => 'List unanswered questions',
            'description' => 'Questions visitors asked this month that the site had no answer for. Fix one by adding the answer to the right page (or an FAQ), then check it with wpos-site-agents/test.',
            'input'       => $none,
            'readonly'    => true,
            'run'         => static fn() => ReceptionistService::unanswered(),
        ]);

    }

    /** The widget's look, field by field. Mirrors backend theme.js, which validates and clamps each one. */
    private static function themeSchema(): array
    {
        $hex = ['type' => ['string', 'null'], 'pattern' => '^#[0-9a-fA-F]{6}$'];
        $color = static fn(string $what) => $hex + ['description' => $what];
        return [
            'type'        => 'object',
            'description' => 'How the chat widget looks to visitors. Only the fields given change; null resets a field to the default. Pair with wpos-site-agents/test and look at the site to check the result.',
            'additionalProperties' => false,
            'properties'  => [
                'position'         => ['type' => ['string', 'null'], 'enum' => ['right', 'left', null], 'description' => 'Corner of the screen.'],
                'offset_x'         => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 200, 'description' => 'Distance from the side, px.'],
                'offset_y'         => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 200, 'description' => 'Distance from the bottom, px.'],
                'width'            => ['type' => ['integer', 'null'], 'minimum' => 300, 'maximum' => 560],
                'height'           => ['type' => ['integer', 'null'], 'minimum' => 380, 'maximum' => 800],
                'radius'           => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 28, 'description' => 'Corner roundness, px.'],
                'font_family'      => ['type' => ['string', 'null'], 'maxLength' => 120, 'description' => 'A font stack, or "inherit" to use the site\'s font.'],
                'font_size'        => ['type' => ['integer', 'null'], 'minimum' => 12, 'maximum' => 18],
                'accent'           => $color('Buttons, visitor bubbles, links. Defaults to accent_color.'),
                'accent_text'      => $color('Text on accent-coloured buttons.'),
                'header_bg'        => $color('Header background. Defaults to the accent.'),
                'header_text'      => $color('Header text.'),
                'panel_bg'         => $color('Chat window background.'),
                'text'             => $color('Main text colour.'),
                'bot_bubble_bg'    => $color('Assistant message background.'),
                'bot_bubble_text'  => $color('Assistant message text.'),
                'user_bubble_text' => $color('Visitor message text.'),
                'launcher_bg'      => $color('Chat button background. Defaults to the accent.'),
                'launcher_text'    => $color('Chat button icon and label colour.'),
                'launcher_icon'    => ['type' => ['string', 'null'], 'enum' => ['chat', 'help', 'phone', 'spark', 'calendar', 'none', null], 'description' => 'Icon on the chat button (none = label only).'],
                'launcher_label'   => ['type' => ['string', 'null'], 'maxLength' => 40, 'description' => 'Text on the chat button, e.g. "Ask us anything". Empty = round icon button.'],
                'launcher_size'    => ['type' => ['integer', 'null'], 'minimum' => 44, 'maximum' => 76],
                'avatar_url'       => ['type' => ['string', 'null'], 'maxLength' => 500, 'description' => 'https image shown in the header (e.g. a media library URL).'],
                'subtitle'         => ['type' => ['string', 'null'], 'maxLength' => 80, 'description' => 'Small line under the name, e.g. "Replies in seconds".'],
                'placeholder'      => ['type' => ['string', 'null'], 'maxLength' => 80, 'description' => 'Placeholder in the message box.'],
                'suggestions'      => ['type' => ['array', 'null'], 'maxItems' => 4, 'items' => ['type' => 'string', 'maxLength' => 80], 'description' => 'Up to 4 starter questions shown as buttons.'],
                'show_branding'    => ['type' => ['boolean', 'null'], 'description' => 'Show "Powered by WPOS" (false = white-label).'],
            ],
        ];
    }

    /**
     * Who pays is the owner's call, made in the panel (like AI keys): an AI can
     * keep or lower spending, never switch on WPOS credits or raise the cap.
     */
    private static function guardMoney(array $in): ?\WP_Error
    {
        $agent = ReceptionistService::agent();
        $current = is_array($agent) ? $agent : null;
        $refuse = static fn(string $what) => new \WP_Error('owner_only', "{$what} is the owner's decision: ask them to change it in the Site Agents panel (AI provider). Nothing was changed.", ['status' => 403]);
        if (!empty($in['fallback_to_credits']) && !($current['fallback_to_credits'] ?? false)) {
            return $refuse('Paying with WPOS credits when their own AI key fails');
        }
        $mode = $in['supply_mode'] ?? null;
        $now = $current['supply_mode'] ?? 'auto';
        // wpos always uses credits; auto does when there is no own key. Only the owner moves towards credits.
        if (($mode === 'wpos' && $now !== 'wpos') || ($mode === 'auto' && $now === 'byok')) {
            return $refuse('Letting WPOS credits pay for the AI');
        }
        if (isset($in['monthly_cap_usd']) && (float) $in['monthly_cap_usd'] > (float) ($current['monthly_cap_usd'] ?? 25)) {
            return $refuse('Raising the monthly AI spending limit');
        }
        return null;
    }

    /**
     * A new assistant made here pays the way the main one does (same supply,
     * cap and fallback), so adding one never opens a way to WPOS credits the
     * owner had closed.
     */
    private static function inheritMoney(array $in): array
    {
        $main = empty($in['new']) ? null : ReceptionistService::agent();
        if (!is_array($main)) {
            return $in;
        }
        foreach (['supply_mode', 'monthly_cap_usd', 'fallback_to_credits'] as $k) {
            if (!array_key_exists($k, $in) && array_key_exists($k, $main)) {
                $in[$k] = $main[$k];
            }
        }
        return $in;
    }

    /** @param array{label:string,description:string,input:array,run:callable,readonly?:bool} $def */
    private static function add(string $slug, array $def): void
    {
        if (!self::$full && !in_array($slug, self::ENTRY, true)) {
            return;
        }
        $readonly = !empty($def['readonly']);
        $scoped = $def['scoped'] ?? true;
        $schema = $def['input'];
        if ($scoped) {
            $props = (array) ($schema['properties'] ?? []);
            $props['agent'] = ['type' => 'string', 'pattern' => '^agent_[0-9a-f-]{36}$', 'description' => 'Which assistant (id from list-agents). Leave out for the main one.'];
            $schema['properties'] = $props;
        }
        wp_register_ability(self::CATEGORY . '/' . $slug, [
            'label'               => $def['label'],
            'description'         => $def['description'],
            'category'            => self::CATEGORY,
            // default: agents often call an ability with no arguments at all
            // (null), which an object schema would otherwise reject.
            'input_schema'        => $schema + ['default' => []],
            'permission_callback' => static fn(): bool => current_user_can('manage_options'),
            'execute_callback'    => static function ($input = null) use ($def, $scoped) {
                $input = is_array($input) ? $input : (is_object($input) ? (array) $input : []);
                ReceptionistService::using($scoped ? ($input['agent'] ?? null) : null);
                unset($input['agent']);
                try {
                    return ($def['run'])($input);
                } finally {
                    ReceptionistService::using(null);
                }
            },
            'meta'                => [
                'show_in_rest' => true,
                'mcp'          => ['public' => McpExposure::isPublic()],
                'annotations'  => ['readonly' => $readonly, 'destructive' => !empty($def['destructive']), 'idempotent' => $readonly],
            ],
        ]);
    }

    /** state() trimmed to what an agent needs (no admin URLs, no key rows beyond provider/last4/status). */
    private static function statusView($state)
    {
        if (is_wp_error($state)) {
            return $state;
        }
        $usage = $state['usage'] ?? null;
        return [
            'connected'     => $state['connected'],
            'exists'        => $state['agent'] !== null,
            'receptionist'  => $state['agent'],
            'all_assistants' => $state['agents'] ?? [],
            'skills_on_site' => array_map(static fn($s) => ['id' => $s['id'], 'label' => $s['label'], 'available' => $s['available'], 'audiences' => array_column($s['audiences'], 'id')], $state['skills'] ?? []),
            'show_on_site'  => $state['show_on_site'],
            'lead_email'    => $state['lead_email'] ?: $state['admin_email'],
            'ai_now'        => $usage['supply'] ?? null,
            'this_month'    => $usage ? [
                'conversations'    => $usage['month']['conversations'] ?? 0,
                'outcomes'         => $usage['outcomes'] ?? null,
                'spent_usd'        => $usage['spent_usd'] ?? 0,
                'cap_usd'          => $usage['cap_usd'] ?? null,
                'wpos_credits'     => $usage['month']['creditsDebited'] ?? 0,
                'avg_reply_ms'     => $usage['month']['avgLatencyMs'] ?? null,
            ] : null,
            'unanswered'    => $usage['unanswered'] ?? [],
            'knowledge'     => $usage['knowledge'] ?? null,
            'own_keys'      => array_map(static fn($k) => ['provider' => $k['provider'], 'model' => $k['fast_model'], 'last4' => $k['key_last4'], 'status' => $k['status'], 'scope' => $k['site_id'] ? 'site' : 'all sites'], $state['keys']['keys'] ?? []),
            'own_key_allowed' => (bool) ($state['keys']['byok_allowed'] ?? false),
            'lead_counts'   => $state['lead_counts'],
            'shop'          => $state['shop'],
            'lead_routing'  => $state['routing'],
            'link_domains'  => $state['link_domains'] ?? [],
            'site_url'      => $state['site_url'],
            'error'         => $state['error'] ?: null,
        ];
    }
}
