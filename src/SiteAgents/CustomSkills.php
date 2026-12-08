<?php

namespace WPOS\SiteAgents;

defined('ABSPATH') || exit;

use WPOS\Core\LegacyProtocol;

/**
 * Skills as data: what WPOS (or the owner) connects without writing code.
 *
 * A custom skill is a list of tools, each pointing at something the site
 * already has:
 *
 *   ability  a WordPress ability (read-only ones only)
 *   rest     a GET route of the site's REST API (any plugin's)
 *   query    a post type: search it, return chosen fields/meta/terms
 *   page     a page of this site, read exactly as the visitor would see it
 *   form     a form on a page (enrol, book, RSVP, sign up), submitted as the
 *            visitor: the page's own hidden fields and nonces, their login
 *   browser  a REST call made BY THE VISITOR'S BROWSER (same site, their
 *            cookies): what lives in their session, e.g. the shop cart. The
 *            site never runs it; the widget does, and shows the result.
 *            Checkout, payment and order routes are refused: the assistant
 *            fills carts, people pay.
 *   navigate a button that takes the visitor to a page of the site
 *
 * Tools that change something (form, a writing ability, a POST/PUT/PATCH/
 * DELETE route) are "confirm" tools: the assistant can only propose them; the
 * visitor sees exactly what will happen on a card and their click runs it. The
 * site refuses such a call unless it carries the id of that confirmed action.
 *
 * Every tool runs AS THE VISITOR: the user id from the verified visitor token,
 * or logged out. Never as the owner. So each plugin's own permission checks,
 * enrolment rules and membership walls decide what comes back. On top of that:
 * owner-pinned arguments ("fixed") the model cannot change, the visitor's own
 * id injected only where the skill says ("self_arg"), an optional allow-list of
 * returned fields, and secrets stripped from everything else.
 *
 * Stored in the option wpos_site_agents_custom_skills; registered into
 * Skills through the same filter third-party plugins use.
 */
final class CustomSkills
{
    private const OPTION = 'wpos_site_agents_custom_skills';
    public const KINDS = ['ability', 'rest', 'query', 'page', 'form', 'browser', 'navigate'];
    /** Kinds the widget carries out in the visitor's browser (never on the server). */
    public const CLIENT_KINDS = ['browser', 'navigate'];
    /** Never callable from the browser by an assistant: money moves on the store's own checkout. */
    private const FORBIDDEN_BROWSER = '#(checkout|payment|/pay\b|/orders?\b|batch)#i';
    private const REST_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];
    private const SECRET_KEY = '/(^|_)(e?mail|pass(word)?|user_pass|token|secret|api_?key|key_?hash|hash|nonce|session|ip(_address)?|card|iban|ssn)$/i';
    private const SKIP_KEY = '/^(_links|_embedded|_wp_attached_file)$/';

    public static function init(): void
    {
        add_filter('wpos_site_agents_skills', [self::class, 'register'], 20);
    }

    /** @return array<string,array> stored definitions, keyed by skill id */
    public static function stored(): array
    {
        $all = get_option(self::OPTION, []);
        return is_array($all) ? $all : [];
    }

    public static function register(array $skills): array
    {
        foreach (self::stored() as $id => $def) {
            if (isset($skills[$id])) {
                continue; // a plugin's own skill wins over a stored one with the same id
            }
            $tools = [];
            foreach ((array) ($def['tools'] ?? []) as $name => $tool) {
                $tools[$name] = [
                    'description'   => $tool['description'],
                    'input_schema'  => self::schema($tool),
                    'confirm'       => !empty($tool['confirm']),
                    'confirm_title' => $tool['confirm_title'] ?? '',
                    'arg_labels'    => array_map(static fn($a) => (string) ($a['label'] ?? ''), $tool['args']),
                    'client'        => in_array($tool['kind'], self::CLIENT_KINDS, true) ? self::clientSpec($tool) : null,
                    'run'           => static fn(array $args, array $ctx) => self::run($tool, $args, $ctx),
                ];
            }
            $skills[$id] = [
                'label'              => $def['label'],
                'description'        => $def['description'],
                'prompt'             => $def['prompt'] ?: null,
                'private_post_types' => $def['private_post_types'],
                'custom'             => true,
                'tools'              => $tools,
            ];
        }
        return $skills;
    }

    /**
     * Validate and store a skill. Returns the clean definition or an error that
     * says exactly what to fix (the caller is usually a model).
     *
     * @return array|\WP_Error
     */
    public static function save(array $in)
    {
        $id = (string) ($in['id'] ?? '');
        if (!preg_match('/^[a-z][a-z0-9_-]{1,39}$/', $id)) {
            return self::error('id is 2-40 characters: lowercase letters, digits, - and _, starting with a letter.');
        }
        if (isset(Skills::all()[$id]) && empty(Skills::all()[$id]['custom'])) {
            return self::error("\"{$id}\" is a built-in skill. Pick another id.");
        }
        $tools = [];
        foreach ((array) ($in['tools'] ?? []) as $i => $tool) {
            $name = (string) ($tool['name'] ?? (is_string($i) ? $i : ''));
            $clean = self::cleanTool($name, is_array($tool) ? $tool : []);
            if (is_wp_error($clean)) {
                return $clean;
            }
            $tools[$name] = $clean;
        }
        foreach ($tools as $name => $tool) {
            if ($tool['confirm'] && $tool['confirm_title'] === '') {
                return self::error("Tool {$name} changes something, so it needs a confirm_title: one line the visitor confirms, e.g. \"Book {service} on {date}\".");
            }
        }
        if (!$tools || count($tools) > 12) {
            return self::error('A skill has 1 to 12 tools.');
        }
        $def = [
            'id'                 => $id,
            'label'              => mb_substr(sanitize_text_field((string) ($in['label'] ?? $id)), 0, 80),
            'description'        => mb_substr(sanitize_textarea_field((string) ($in['description'] ?? '')), 0, 400),
            'prompt'             => mb_substr(sanitize_textarea_field((string) ($in['prompt'] ?? '')), 0, 800),
            'private_post_types' => array_values(array_filter(array_map('sanitize_key', (array) ($in['private_post_types'] ?? [])), 'post_type_exists')),
            'tools'              => $tools,
            'updated_at'         => time(),
        ];
        $all = self::stored();
        $all[$id] = $def;
        update_option(self::OPTION, $all, false);
        return $def;
    }

    public static function delete(string $id): bool
    {
        $all = self::stored();
        if (!isset($all[$id])) {
            return false;
        }
        unset($all[$id]);
        update_option(self::OPTION, $all, false);
        return true;
    }

    /** @return array|\WP_Error */
    private static function cleanTool(string $name, array $t)
    {
        if (!preg_match('/^[a-z][a-z0-9_]{2,47}$/', $name)) {
            return self::error("Tool name \"{$name}\" must be 3-48 characters: lowercase letters, digits and _, starting with a letter.");
        }
        // Names of the assistant's built-in tools; a skill cannot take them over.
        if (in_array($name, ['search_site', 'find_products', 'propose_contact', 'search_content', 'submit_contact', 'search_products'], true)) {
            return self::error("Tool name \"{$name}\" is taken by a built-in tool. Pick another, e.g. \"shop_{$name}\".");
        }
        $kind = (string) ($t['kind'] ?? '');
        if (!in_array($kind, self::KINDS, true)) {
            return self::error("Tool {$name}: kind is one of " . implode(', ', self::KINDS) . '.');
        }
        $description = trim(sanitize_textarea_field((string) ($t['description'] ?? '')));
        if (mb_strlen($description) < 15) {
            return self::error("Tool {$name}: write a description (at least 15 characters) that tells the assistant when to use it.");
        }
        $clean = [
            'kind'           => $kind,
            'description'    => mb_substr($description, 0, 600),
            'args'           => [],
            'fixed'          => is_array($t['fixed'] ?? null) ? self::scalarTree($t['fixed']) : [],
            'self_arg'       => preg_match('/^[a-z_][a-z0-9_]{0,40}$/i', (string) ($t['self_arg'] ?? '')) ? (string) $t['self_arg'] : '',
            'requires_login' => !empty($t['requires_login']) || !empty($t['self_arg']),
            'returns'        => array_values(array_filter(array_map(static fn($p) => preg_replace('/[^A-Za-z0-9_.*-]/', '', (string) $p), (array) ($t['returns'] ?? [])))),
        ];
        foreach ((array) ($t['args'] ?? []) as $argName => $spec) {
            if (!preg_match('/^[a-z_][a-z0-9_]{0,40}$/i', (string) $argName) || $argName === $clean['self_arg'] || array_key_exists($argName, $clean['fixed'])) {
                continue; // pinned and self arguments are never the model's to set
            }
            $type = in_array($spec['type'] ?? 'string', ['string', 'integer', 'number', 'boolean'], true) ? $spec['type'] : 'string';
            $clean['args'][$argName] = array_filter([
                'type'        => $type,
                'label'       => mb_substr(sanitize_text_field((string) ($spec['label'] ?? '')), 0, 60),
                'description' => mb_substr(sanitize_text_field((string) ($spec['description'] ?? '')), 0, 200),
                'enum'        => isset($spec['enum']) && is_array($spec['enum']) ? array_slice(array_map('strval', $spec['enum']), 0, 30) : null,
                'required'    => !empty($spec['required']) ?: null,
            ], static fn($v) => $v !== null && $v !== '');
        }

        $clean['confirm'] = false;
        $clean['confirm_title'] = mb_substr(sanitize_text_field((string) ($t['confirm_title'] ?? '')), 0, 120);
        switch ($kind) {
            case 'ability':
                $ability = function_exists('wp_get_ability') ? wp_get_ability((string) ($t['ability'] ?? '')) : null;
                if (!$ability) {
                    return self::error("Tool {$name}: no ability called \"" . ($t['ability'] ?? '') . '". Use discover-site to list them.');
                }
                if (empty($ability->get_meta()['annotations']['readonly'])) {
                    if (!empty($ability->get_meta()['annotations']['destructive'])) {
                        return self::error("Tool {$name}: {$ability->get_name()} is marked destructive. Visitors cannot run destructive abilities.");
                    }
                    $clean['confirm'] = true; // it changes data: the visitor confirms each time
                }
                if (str_starts_with($ability->get_name(), 'wpos-site-agents/')) {
                    return self::error("Tool {$name}: the agent's own owner abilities cannot be given to visitors.");
                }
                $clean['ability'] = $ability->get_name();
                break;
            case 'rest':
                $route = '/' . ltrim((string) ($t['route'] ?? ''), '/');
                if (!preg_match('#^/[A-Za-z0-9_\-./{}]+$#', $route) || preg_match(self::reservedRoutes(['wp-abilities', 'mcp']), $route)) {
                    return self::error("Tool {$name}: route must be a site REST route like /tribe/events/v1/events (WPOS's own routes are not allowed).");
                }
                $clean['route'] = $route;
                $clean['method'] = in_array(strtoupper((string) ($t['method'] ?? 'GET')), self::REST_METHODS, true) ? strtoupper((string) ($t['method'] ?? 'GET')) : 'GET';
                $clean['confirm'] = $clean['method'] !== 'GET';
                // A server-side call runs as the visitor's account but not in their
                // browser: for a guest it would act on a cart they never see.
                if (preg_match('#(^|/)(cart|carts|basket|wishlist|session)(/|$)#i', $route)) {
                    return self::error("Tool {$name}: {$route} works on the shopper's session (their cart lives in their browser, especially for guests). Use kind \"browser\" so their own browser makes the call and sees the result; GET routes work there too (e.g. view the cart with a ui summary).");
                }
                break;
            case 'query':
                $type = sanitize_key((string) ($t['post_type'] ?? ''));
                $object = get_post_type_object($type);
                if (!$object || !$object->public) {
                    return self::error("Tool {$name}: \"{$type}\" is not a public post type.");
                }
                $clean['post_type'] = $type;
                $clean['fields'] = array_values(array_filter((array) ($t['fields'] ?? []), static fn($f) => is_string($f) && preg_match('/^(title|url|excerpt|content|date|author|price|image|(meta|tax):[A-Za-z0-9_\-]{1,64})$/', $f))) ?: ['title', 'url', 'excerpt'];
                $clean['access'] = in_array($t['access'] ?? 'public', ['public', 'own'], true) ? $t['access'] : 'public';
                $clean['limit'] = max(1, min(10, (int) ($t['limit'] ?? 5)));
                if ($clean['access'] === 'own') {
                    $clean['requires_login'] = true;
                }
                if (!isset($clean['args']['search'])) {
                    $clean['args']['search'] = ['type' => 'string', 'description' => 'Words to look for'];
                }
                break;
            case 'form':
                // fixed.url (or an url arg) = the page with the form; form_match picks
                // the form; "fields" maps argument names to the form's input names.
                if (!isset($clean['args']['url']) && empty($clean['fixed']['url'])) {
                    return self::error("Tool {$name}: give the page with the form as fixed.url (a path like /course/x/) or an url argument.");
                }
                $clean['form_match'] = mb_substr(sanitize_text_field((string) ($t['form_match'] ?? '')), 0, 80);
                // Text the page shows when it worked (else: the form is no longer offered).
                $clean['success_text'] = mb_substr(sanitize_text_field((string) ($t['success_text'] ?? '')), 0, 120);
                $clean['field_map'] = [];
                foreach ((array) ($t['field_map'] ?? []) as $arg => $input) {
                    if (preg_match('/^[a-z_][a-z0-9_]{0,40}$/i', (string) $arg) && preg_match('/^[A-Za-z0-9_\-\[\]]{1,80}$/', (string) $input)) {
                        $clean['field_map'][(string) $arg] = (string) $input;
                    }
                }
                $clean['confirm'] = true;
                if (!$clean['confirm_title']) {
                    return self::error("Tool {$name}: forms change things, so give a confirm_title the visitor will see on the card, e.g. \"Enrol in {course}\".");
                }
                break;
            case 'page':
                if (!isset($clean['args']['url']) && empty($clean['fixed']['url'])) {
                    $clean['args']['url'] = ['type' => 'string', 'description' => 'A page of this website (full URL or path); omit for the page the visitor is on'];
                }
                break;
            case 'browser':
                $route = '/' . ltrim((string) ($t['route'] ?? ''), '/');
                if (!preg_match('#^/[A-Za-z0-9_\-./{}]+$#', $route) || preg_match(self::reservedRoutes(['wp-abilities', 'mcp', 'wp/v2/users']), $route)) {
                    return self::error("Tool {$name}: route must be one of this site's REST routes, like /wc/store/v1/cart/add-item.");
                }
                if (preg_match(self::FORBIDDEN_BROWSER, $route)) {
                    return self::error("Tool {$name}: checkout, payment and order routes are not allowed. The assistant can fill the cart and point to checkout; the visitor places the order.");
                }
                $clean['route'] = $route;
                $clean['method'] = in_array(strtoupper((string) ($t['method'] ?? 'POST')), self::REST_METHODS, true) ? strtoupper((string) ($t['method'] ?? 'POST')) : 'POST';
                $clean['body'] = is_array($t['body'] ?? null) ? self::scalarTree($t['body']) : [];
                // Some APIs want a token from a first GET (WooCommerce Store API: "Nonce").
                $nonce = is_array($t['nonce'] ?? null) ? $t['nonce'] : [];
                $clean['nonce'] = !empty($nonce['from']) && preg_match('#^/[A-Za-z0-9_\-./]+$#', (string) $nonce['from']) && preg_match('/^[A-Za-z][A-Za-z0-9-]{0,40}$/', (string) ($nonce['header'] ?? ''))
                    ? ['from' => (string) $nonce['from'], 'header' => (string) $nonce['header']] : null;
                $clean['ui'] = self::cleanUi(is_array($t['ui'] ?? null) ? $t['ui'] : []);
                // GET never needs a confirm. Changes do, unless the skill marks them
                // reversible (cart add/remove, coupons): visible, undoable, no money moves.
                $clean['confirm'] = $clean['method'] !== 'GET' && empty($t['reversible']);
                $clean['reversible'] = !empty($t['reversible']);
                break;
            case 'navigate':
                if (!isset($clean['args']['url']) && empty($clean['fixed']['url'])) {
                    return self::error("Tool {$name}: give the page as fixed.url (e.g. /checkout/) or an url argument (with an enum of allowed pages).");
                }
                $clean['button'] = mb_substr(sanitize_text_field((string) ($t['button'] ?? 'Open')), 0, 40);
                break;
        }
        return $clean;
    }

    /** JSON schema the model sees: only the arguments it may set. */
    private static function schema(array $tool): array
    {
        $props = [];
        $required = [];
        foreach ($tool['args'] as $name => $spec) {
            $props[$name] = array_diff_key($spec, ['required' => 1]);
            if (!empty($spec['required'])) {
                $required[] = $name;
            }
        }
        return array_filter(['type' => 'object', 'properties' => $props ?: new \stdClass(), 'required' => $required ?: null, 'additionalProperties' => false], static fn($v) => $v !== null);
    }

    // ---- Run ------------------------------------------------------------------------------

    /** Run one tool for the visitor in $ctx. Also used by try-skill-tool. */
    public static function run(array $tool, array $args, array $ctx): array
    {
        $userId = max(0, (int) ($ctx['user_id'] ?? 0));
        $dryRun = !empty($ctx['dry_run']);
        if (in_array($tool['kind'], self::CLIENT_KINDS, true)) {
            // Carried out by the visitor's browser; the server only describes it.
            return $dryRun ? ['ok' => true, 'dry_run' => true, 'in_browser' => self::clientSpec($tool), 'with' => array_intersect_key($args, $tool['args']) + $tool['fixed']]
                : ['ok' => false, 'code' => 'browser_only', 'message' => 'This runs in the visitor\'s browser.'];
        }
        if (!empty($tool['confirm']) && empty($ctx['confirmed_action']) && !$dryRun) {
            return ['ok' => false, 'code' => 'needs_confirmation', 'message' => 'This changes something, so the visitor has to confirm it first.'];
        }
        if ($tool['requires_login'] && $userId === 0) {
            return ['ok' => false, 'code' => 'login_required', 'message' => 'The visitor must be logged in to the site for this.'];
        }
        // Only declared arguments, checked against their declared type and
        // allowed values (the model is told them; the site enforces them).
        foreach ($tool['args'] as $name => $spec) {
            if (!array_key_exists($name, $args)) {
                if (!empty($spec['required'])) {
                    return ['ok' => false, 'code' => 'invalid_args', 'message' => "Missing {$name}."];
                }
                continue;
            }
            $v = $args[$name];
            $typeOk = match ($spec['type'] ?? 'string') {
                'integer' => is_int($v) || (is_string($v) && ctype_digit($v)),
                'number'  => is_numeric($v),
                'boolean' => is_bool($v),
                default   => is_scalar($v),
            };
            if (!$typeOk || (isset($spec['enum']) && !in_array((string) $v, $spec['enum'], true))) {
                return ['ok' => false, 'code' => 'invalid_args', 'message' => isset($spec['enum']) ? "{$name} must be one of: " . implode(', ', $spec['enum']) : "{$name} has the wrong type."];
            }
        }
        // Then pinned ones, then the visitor's own id.
        $input = array_intersect_key($args, $tool['args']);
        $input = array_merge($input, $tool['fixed']);
        if ($tool['self_arg'] !== '') {
            $input[$tool['self_arg']] = $userId;
        }

        if ($dryRun && !empty($tool['confirm'])) {
            if ($tool['kind'] === 'form') {
                [$values, $mapped] = self::formValues($tool, $input);
                $res = VisitorView::submitForm((string) ($input['url'] ?? ''), $userId, $tool['form_match'], $values, false, $mapped);
                return $res + ['note' => 'Dry run: the form was found and filled for this visitor, nothing was submitted.'];
            }
            return ['ok' => true, 'dry_run' => true, 'would_call' => $tool['kind'] === 'rest' ? ($tool['method'] . ' ' . $tool['route']) : $tool['ability'], 'with' => $input, 'as' => $userId ? 'user ' . $userId : 'logged out'];
        }
        $previous = get_current_user_id();
        wp_set_current_user($userId);
        try {
            switch ($tool['kind']) {
                case 'ability': $out = self::runAbility($tool, $input); break;
                case 'rest':    $out = self::runRest($tool, $input); break;
                case 'query':   $out = self::runQuery($tool, $input, $userId); break;
                case 'page':    $out = self::runPage($input, $ctx, $userId); break;
                case 'form':    $out = self::runForm($tool, $input, $userId, $ctx); break;
                default:        $out = ['ok' => false, 'code' => 'unknown_kind'];
            }
        } catch (\Throwable $e) {
            $out = ['ok' => false, 'code' => 'tool_failed', 'message' => 'The site could not answer that.'];
        } finally {
            wp_set_current_user($previous);
        }
        if (!empty($out['ok']) && array_key_exists('data', $out)) {
            $out['data'] = $tool['returns'] ? self::pick($out['data'], $tool['returns']) : self::scrub($out['data']);
        }
        return $out;
    }

    private static function runAbility(array $tool, array $input): array
    {
        $ability = wp_get_ability($tool['ability']);
        $notes = $ability ? (array) ($ability->get_meta()['annotations'] ?? []) : [];
        // Read-only abilities, or writing ones saved as confirm tools (Skills::run has
        // already required the visitor's confirmation); never destructive ones.
        if (!$ability || (empty($notes['readonly']) && (empty($tool['confirm']) || !empty($notes['destructive'])))) {
            return ['ok' => false, 'code' => 'unavailable'];
        }
        $result = $ability->execute($input ?: null); // checks the visitor's permission itself
        if (is_wp_error($result)) {
            $denied = in_array($result->get_error_code(), ['ability_invalid_permissions', 'rest_forbidden'], true) || str_contains($result->get_error_code(), 'permission');
            return ['ok' => false, 'code' => $denied ? 'not_allowed' : 'failed', 'message' => $denied ? 'This visitor is not allowed to see that.' : $result->get_error_message()];
        }
        return ['ok' => true, 'data' => $result];
    }

    private static function runRest(array $tool, array $input): array
    {
        $route = preg_replace_callback('/\{([a-z_][a-z0-9_]*)\}/i', static function ($m) use (&$input) {
            $value = $input[$m[1]] ?? '';
            unset($input[$m[1]]);
            return rawurlencode((string) $value);
        }, $tool['route']);
        $method = $tool['method'] ?? 'GET';
        $request = new \WP_REST_Request($method, $route);
        if ($method === 'GET') {
            $request->set_query_params(array_map(static fn($v) => is_bool($v) ? ($v ? 'true' : 'false') : $v, $input));
        } else {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($input));
            $request->set_body_params($input);
        }
        $response = rest_do_request($request); // the route's permission_callback sees the visitor
        $status = $response->get_status();
        if ($status === 401 || $status === 403) {
            return ['ok' => false, 'code' => 'not_allowed', 'message' => 'This visitor is not allowed to see that.'];
        }
        if ($response->is_error() || $status >= 400) {
            return ['ok' => false, 'code' => 'failed', 'status' => $status];
        }
        return ['ok' => true, 'data' => rest_get_server()->response_to_data($response, false)];
    }

    /** What the widget needs to carry out a browser/navigate tool. Args are filled in by the backend. */
    private static function clientSpec(array $tool): array
    {
        if ($tool['kind'] === 'navigate') {
            $url = (string) ($tool['fixed']['url'] ?? '{url}');
            // A full URL of this site becomes a path (the widget only opens this site).
            if ($url !== '{url}' && str_starts_with($url, 'http') && wp_parse_url($url, PHP_URL_HOST) === wp_parse_url(home_url(), PHP_URL_HOST)) {
                $url = wp_make_link_relative($url) ?: '/';
            }
            return ['kind' => 'navigate', 'url' => $url, 'button' => $tool['button'] ?? 'Open'];
        }
        return [
            'kind'   => 'browser',
            'method' => $tool['method'],
            'route'  => $tool['route'],
            'body'   => (object) $tool['body'],
            'fixed'  => (object) $tool['fixed'],
            'nonce'  => $tool['nonce'],
            'ui'     => $tool['ui'],
        ];
    }

    /** How the widget shows a browser result: a summary (cart) and/or a short note. */
    private static function cleanUi(array $ui): array
    {
        $path = static fn($v) => is_string($v) && preg_match('/^[A-Za-z0-9_.]{1,80}$/', $v) ? $v : null;
        return array_filter([
            'note'       => isset($ui['note']) ? mb_substr(sanitize_text_field((string) $ui['note']), 0, 120) : null,
            'count'      => $path($ui['count'] ?? null),
            'total'      => $path($ui['total'] ?? null),
            'minor_unit' => $path($ui['minor_unit'] ?? null),
            'prefix'     => $path($ui['prefix'] ?? null),
            'link'       => isset($ui['link']) && str_starts_with((string) $ui['link'], '/') ? mb_substr((string) $ui['link'], 0, 200) : null,
            'link_label' => isset($ui['link_label']) ? mb_substr(sanitize_text_field((string) $ui['link_label']), 0, 30) : null,
            // Fields of the result the assistant should know next turn (e.g. cart item keys):
            // dot-paths, "*" for each item of a list. Sent back by the visitor's browser.
            'report'     => array_values(array_filter(array_slice((array) ($ui['report'] ?? []), 0, 6), static fn($v) => is_string($v) && preg_match('/^[A-Za-z0-9_.*]{1,80}$/', $v))) ?: null,
        ], static fn($v) => $v !== null);
    }

    /** Submit the form as the visitor (VisitorView::submitForm). */
    private static function runForm(array $tool, array $input, int $userId, array $ctx = []): array
    {
        $url = (string) ($input['url'] ?? $tool['fixed']['url'] ?? '');
        [$values, $mapped] = self::formValues($tool, $input);
        $res = VisitorView::submitForm($url, $userId, $tool['form_match'], $values, true, $mapped, (string) ($tool['success_text'] ?? ''));
        if (!$res['ok']) {
            return ['ok' => false, 'code' => $res['code'] ?? 'failed', 'message' => $res['message'] ?? 'The site did not accept that.'];
        }
        if (!empty($ctx['conversation_id'])) {
            do_action('wpos_site_agents_conversion', 'action', ($ctx['confirmed_action'] ?? '') ?: ('form:' . md5($url . microtime())), 0, null, $ctx['conversation_id']);
        }
        return ['ok' => true, 'message' => $res['message'] ?: 'Done.', 'landed_on' => $res['redirect'] ?? ''];
    }

    /**
     * Mapped arguments (field_map) always go to their form field. Others only
     * fill a field of the same name if the form has one, so a card-only
     * argument (e.g. the course title) never reaches the form.
     *
     * @return array{0:array,1:array} [values, mapped]
     */
    private static function formValues(array $tool, array $input): array
    {
        $values = [];
        $mapped = [];
        foreach ($input as $arg => $value) {
            if ($arg === 'url') {
                continue;
            }
            if (isset($tool['field_map'][$arg])) {
                $mapped[$tool['field_map'][$arg]] = $value;
            } else {
                $values[$arg] = $value;
            }
        }
        return [$values, $mapped];
    }

    private static function runQuery(array $tool, array $input, int $userId): array
    {
        $q = new \WP_Query([
            'post_type'           => $tool['post_type'],
            'post_status'         => 'publish',
            's'                   => mb_substr(trim((string) ($input['search'] ?? '')), 0, 200),
            'author'              => $tool['access'] === 'own' ? $userId : '',
            'has_password'        => false,
            'posts_per_page'      => $tool['limit'],
            'no_found_rows'       => true,
            'ignore_sticky_posts' => true,
        ]);
        $items = [];
        $sources = [];
        foreach ($q->posts as $post) {
            if ($tool['access'] === 'public' && !Skills::isPublic($post)) {
                continue;
            }
            // Body text is read as the visitor sees the page (plugins hide
            // members-only or lesson text there), except for their own posts.
            $text = null;
            if ($tool['access'] !== 'own' && array_intersect(['excerpt', 'content'], $tool['fields'])) {
                $view = VisitorView::works() ? VisitorView::fetch((string) get_permalink($post), $userId) : ['ok' => false];
                if ($view['ok'] && !empty($view['locked'])) {
                    continue;
                }
                if (!$view['ok']) {
                    continue; // cannot check what this visitor is shown: leave it out
                }
                $text = (string) $view['text'];
            }
            $item = [];
            foreach ($tool['fields'] as $field) {
                $item[$field] = $text !== null && in_array($field, ['excerpt', 'content'], true)
                    ? mb_substr($text, 0, $field === 'excerpt' ? 600 : 4000)
                    : self::field($post, $field);
            }
            $items[] = $item;
            $sources[] = ['title' => html_entity_decode(get_the_title($post), ENT_QUOTES), 'url' => get_permalink($post)];
        }
        // Anything with a title and link can be shown as cards in the chat.
        $cards = array_map(static fn($i, $src) => ['title' => $src['title'], 'url' => $src['url'], 'image' => $i['image'] ?? null, 'price' => $i['price'] ?? null, 'subtitle' => isset($i['excerpt']) ? mb_substr((string) $i['excerpt'], 0, 90) : null], $items, $sources);
        return ['ok' => true, 'data' => $items, 'sources' => $sources, 'cards' => $cards, 'note' => $items ? null : 'Nothing matches.'];
    }

    private static function field(\WP_Post $post, string $field)
    {
        switch ($field) {
            case 'title':   return html_entity_decode(get_the_title($post), ENT_QUOTES);
            case 'url':     return get_permalink($post);
            case 'excerpt': return mb_substr(SiteAgents::plainText($post), 0, 600);
            case 'content': return mb_substr(SiteAgents::plainText($post), 0, 4000);
            case 'date':    return get_the_date('Y-m-d', $post);
            case 'author':  return get_the_author_meta('display_name', (int) $post->post_author);
            case 'price':   return function_exists('wc_get_product') && ($p = wc_get_product($post->ID)) ? html_entity_decode(wp_strip_all_tags(wc_price((float) $p->get_price())), ENT_QUOTES) : null;
            case 'image':   return get_the_post_thumbnail_url($post, 'medium') ?: null;
        }
        [$type, $key] = explode(':', $field, 2);
        if ($type === 'tax') {
            $terms = get_the_terms($post, $key);
            return is_array($terms) ? wp_list_pluck($terms, 'name') : [];
        }
        // Any meta key the skill names on purpose, never one that looks like a secret.
        if (preg_match(self::SECRET_KEY, ltrim($key, '_'))) {
            return null;
        }
        $value = get_post_meta($post->ID, $key, true);
        return is_scalar($value) ? mb_substr((string) $value, 0, 500) : self::scrub($value);
    }

    /** Read a page of this site exactly as the visitor would see it (VisitorView). */
    private static function runPage(array $input, array $ctx, int $userId): array
    {
        $url = trim((string) ($input['url'] ?? '')) ?: (string) ($ctx['page_url'] ?? '');
        $view = VisitorView::fetch($url, $userId);
        if (!$view['ok']) {
            return ['ok' => false, 'code' => $view['code'], 'message' => $view['code'] === 'invalid_url' ? 'Only pages of this website can be read.' : 'The site could not read its own page.'];
        }
        if ($view['locked']) {
            return ['ok' => true, 'locked' => true, 'note' => 'This visitor cannot open that page (they are sent elsewhere or refused, usually because they do not have access). Do not describe its content.', 'redirects_to' => $view['redirect']];
        }
        return ['ok' => true, 'title' => $view['title'], 'url' => $view['url'], 'content' => mb_substr($view['text'], 0, 8000), 'sources' => [['title' => $view['title'], 'url' => $view['url']]]];
    }

    // ---- Output shaping ---------------------------------------------------------------------

    /** Keep only the listed paths ("title", "lessons.*.title"). */
    private static function pick($data, array $paths)
    {
        $out = [];
        foreach ($paths as $path) {
            self::copyPath($data, explode('.', $path), $out);
        }
        return self::scrub($out);
    }

    private static function copyPath($src, array $parts, &$dst): void
    {
        if (!$parts) {
            $dst = $src;
            return;
        }
        $key = array_shift($parts);
        if (is_object($src)) {
            $src = (array) $src;
        }
        if (!is_array($src)) {
            return;
        }
        if ($key === '*') {
            foreach ($src as $k => $v) {
                $dst[$k] = $dst[$k] ?? [];
                self::copyPath($v, $parts, $dst[$k]);
            }
            return;
        }
        if (array_key_exists($key, $src)) {
            $dst[$key] = $dst[$key] ?? null;
            self::copyPath($src[$key], $parts, $dst[$key]);
        }
    }

    /** Drop secrets and link noise, cap sizes: a visitor-facing answer never needs them. */
    public static function scrub($data, int $depth = 0)
    {
        if (is_object($data)) {
            $data = (array) $data;
        }
        if (is_string($data)) {
            return mb_substr($data, 0, 3000);
        }
        if (!is_array($data) || $depth > 6) {
            return is_array($data) ? null : $data;
        }
        $out = [];
        $n = 0;
        foreach ($data as $k => $v) {
            if (is_string($k) && (preg_match(self::SECRET_KEY, $k) || preg_match(self::SKIP_KEY, $k))) {
                continue;
            }
            if (++$n > 25) {
                break;
            }
            $out[$k] = self::scrub($v, $depth + 1);
        }
        return $out;
    }

    private static function scalarTree(array $a): array
    {
        $out = [];
        foreach ($a as $k => $v) {
            if (is_scalar($v) || $v === null) {
                $out[(string) $k] = $v;
            } elseif (is_array($v)) {
                $out[(string) $k] = self::scalarTree($v);
            }
        }
        return $out;
    }

    private static function error(string $message): \WP_Error
    {
        return new \WP_Error('invalid_skill', $message, ['status' => 400]);
    }

    /**
     * Regex matching a route under one of the plugin's own REST namespaces
     * (LegacyProtocol::ROOTS) or one of $extra, which a skill may not call.
     *
     * @param list<string> $extra further route roots, e.g. 'mcp' or 'wp/v2/users'
     */
    private static function reservedRoutes(array $extra): string
    {
        $roots = array_map(static fn (string $r): string => preg_quote($r, '#'), array_merge(LegacyProtocol::ROOTS, $extra));

        return '#^/(' . implode('|', $roots) . ')(/|$)#';
    }
}
