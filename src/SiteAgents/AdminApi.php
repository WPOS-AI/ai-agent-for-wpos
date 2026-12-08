<?php

namespace WPOS\SiteAgents;

defined('ABSPATH') || exit;

use WPOS\Chat\Security;

/**
 * REST for the Site Agents panel (wpcursor/v1/site-agent*). Thin: every
 * route is a ReceptionistService call, the same one the abilities make.
 *
 *   GET    /site-agent                           state()
 *   POST   /site-agent/setup                     setup()
 *   PATCH  /site-agent                           update()
 *   POST   /site-agent/sync                      resync()
 *   POST   /site-agent/preview-session           a visitor token for the panel's live test chat
 *   GET    /site-agent/conversations             conversations()
 *   GET    /site-agent/conversations/<id>        conversation()
 *   GET    /site-agent/leads                     leads()
 *   PATCH  /site-agent/leads/<id>                updateLead()
 *   PUT    /site-agent/keys                      saveKey()    (panel only, never an ability)
 *   DELETE /site-agent/keys/<id>                 deleteKey()
 *
 * Agent-scoped routes take ?agent=<id> (default: the main assistant).
 *
 *   GET    /site-agent/agents                    agents()
 *   DELETE /site-agent/agents/<id>               deleteAgent()
 *   GET    /site-agent/skills                    skills catalog + saved skills
 *   PUT    /site-agent/skills                    saveSkill()
 *   DELETE /site-agent/skills/<id>               deleteSkill()
 *   POST   /site-agent/skills/try                trySkillTool()
 *   GET    /site-agent/discover                  Discovery (focus, namespace, post_type)
 *
 * Administrators only. The licence key never reaches the browser; an AI key
 * passes through once on its way to the backend's encrypted store.
 */
final class AdminApi
{
    private const NS = \WPOS\Core\LegacyProtocol::NS_V1;

    public static function init(): void
    {
        add_action('rest_api_init', [self::class, 'registerRoutes']);
    }

    public static function registerRoutes(): void
    {
        $admin = [self::class, 'permission'];
        $routes = [
            ['/site-agent', 'GET', static fn() => ReceptionistService::state()],
            ['/site-agent', 'PATCH', static fn(\WP_REST_Request $r) => ReceptionistService::update(self::body($r))],
            ['/site-agent/setup', 'POST', static fn(\WP_REST_Request $r) => ReceptionistService::setup(self::body($r))],
            ['/site-agent/sync', 'POST', static function () {
                $res = ReceptionistService::resync();
                return is_wp_error($res) ? $res : ReceptionistService::state();
            }],
            ['/site-agent/preview-session', 'POST', static fn(\WP_REST_Request $r) => self::previewSession(self::body($r))],
            ['/site-agent/users', 'GET', [self::class, 'users']],
            ['/site-agent/voices', 'GET', static fn() => ReceptionistService::voices()],
            ['/site-agent/bot-guard', 'GET', static fn() => BotGuard::view()],
            ['/site-agent/bot-guard', 'PUT', static function (\WP_REST_Request $r) {
                $ok = BotGuard::save(self::body($r));
                return is_wp_error($ok) ? $ok : BotGuard::view();
            }],
            ['/site-agent/conversations', 'GET', static fn(\WP_REST_Request $r) => ReceptionistService::conversations((int) ($r->get_param('limit') ?: 30), $r->get_param('before') ?: null)],
            ['/site-agent/conversations/(?P<id>saconv_[0-9a-f-]{36})', 'GET', static fn(\WP_REST_Request $r) => ReceptionistService::conversation((string) $r['id'])],
            ['/site-agent/leads', 'GET', static fn(\WP_REST_Request $r) => ReceptionistService::leads([
                'status' => $r->get_param('status'), 'kind' => $r->get_param('kind'), 'limit' => $r->get_param('limit') ?: 50,
            ])],
            ['/site-agent/leads/(?P<id>\d+)', 'PATCH', static fn(\WP_REST_Request $r) => ReceptionistService::updateLead((int) $r['id'], self::body($r))],
            ['/site-agent/webhook-test', 'POST', static fn() => LeadRouting::test()],
            ['/site-agent/agents', 'GET', static fn() => ['agents' => ReceptionistService::agents()]],
            ['/site-agent/agents/(?P<id>agent_[0-9a-f-]{36})', 'DELETE', static function (\WP_REST_Request $r) {
                ReceptionistService::using((string) $r['id']);
                return ReceptionistService::deleteAgent();
            }],
            ['/site-agent/skills', 'GET', static fn() => ['skills' => Skills::catalog(), 'saved' => array_values(CustomSkills::stored())]],
            ['/site-agent/skills', 'PUT', static fn(\WP_REST_Request $r) => ReceptionistService::saveSkill(self::body($r))],
            ['/site-agent/skills/(?P<id>[a-z][a-z0-9_-]{1,39})', 'DELETE', static fn(\WP_REST_Request $r) => ReceptionistService::deleteSkill((string) $r['id'])],
            ['/site-agent/skills/try', 'POST', static function (\WP_REST_Request $r) {
                $b = self::body($r);
                return ReceptionistService::trySkillTool((string) ($b['tool'] ?? ''), (is_array($b['args'] ?? null) ? $b['args'] : []) + ['_page_url' => (string) ($b['page_url'] ?? '')], (int) ($b['as_user_id'] ?? 0), !empty($b['execute']));
            }],
            ['/site-agent/discover', 'GET', static function (\WP_REST_Request $r) {
                switch ((string) $r->get_param('focus')) {
                    case 'abilities': return Discovery::abilities((string) $r->get_param('namespace'));
                    case 'rest':      return Discovery::rest((string) $r->get_param('namespace'));
                    case 'content':   return Discovery::content((string) $r->get_param('post_type'));
                }
                return Discovery::overview();
            }],
            ['/site-agent/blocks', 'GET', static fn() => ExperienceKit::catalog() + ['presets' => ExperienceKit::presets()]],
            ['/site-agent/experiences', 'GET', static fn() => ['experiences' => array_values(array_map(static fn($e) => $e + ['preview_url' => Experiences::previewUrl($e['id']), 'placed' => Experiences::isPlaced($e), 'tools' => Experiences::toolsFor($e['agent_id'])], Experiences::all()))]],
            ['/site-agent/experiences', 'PUT', static function (\WP_REST_Request $r) {
                $e = Experiences::save(self::body($r));
                return is_wp_error($e) ? $e : $e + ['preview_url' => Experiences::previewUrl($e['id'])];
            }],
            ['/site-agent/experiences/(?P<id>[a-z0-9][a-z0-9_-]{1,47})', 'DELETE', static fn(\WP_REST_Request $r) => Experiences::delete((string) $r['id']) ? ['deleted' => (string) $r['id']] : new \WP_Error('not_found', 'No experience with that id.', ['status' => 404])],
            ['/site-agent/experiences/(?P<id>[a-z0-9][a-z0-9_-]{1,47})/page', 'POST', static fn(\WP_REST_Request $r) => Experiences::createPage((string) $r['id'], (string) (self::body($r)['title'] ?? 'AI experience'), (string) (self::body($r)['status'] ?? 'draft'))],
            ['/site-agent/checks/run', 'POST', static fn() => ReceptionistService::runChecks()],
            ['/site-agent/erase', 'POST', static fn(\WP_REST_Request $r) => Privacy::erase(self::body($r))],
            ['/site-agent/digest', 'POST', static fn(\WP_REST_Request $r) => !empty(self::body($r)['send']) ? LeadRouting::sendDigest(true) : LeadRouting::digest()],
            ['/site-agent/keys', 'PUT', static function (\WP_REST_Request $r) {
                $res = ReceptionistService::saveKey(self::body($r));
                return is_wp_error($res) ? $res : array_merge($res, ['state' => ReceptionistService::state()]);
            }],
            ['/site-agent/keys/(?P<id>sakey_[0-9a-f-]{36})', 'DELETE', static fn(\WP_REST_Request $r) => ReceptionistService::deleteKey((string) $r['id'])],
        ];
        foreach ($routes as [$path, $method, $callback]) {
            register_rest_route(self::NS, $path, [
                'methods'             => $method,
                'callback'            => static function (\WP_REST_Request $r) use ($callback) {
                    $agent = (string) $r->get_param('agent');
                    ReceptionistService::using(preg_match('/^agent_[0-9a-f-]{36}$/', $agent) ? $agent : null);
                    try {
                        $result = $callback($r);
                    } finally {
                        ReceptionistService::using(null);
                    }
                    if (is_wp_error($result)) {
                        // Keep the sentence; the panel shows it as is.
                        $data = $result->get_error_data();
                        return new \WP_REST_Response(['code' => $result->get_error_code(), 'message' => $result->get_error_message()], (int) ($data['status'] ?? 400));
                    }
                    return new \WP_REST_Response($result);
                },
                'permission_callback' => $admin,
            ]);
        }
    }

    /** Administrators, and never a client browsing behind a handover. */
    public static function permission(\WP_REST_Request $request)
    {
        $allowed = Security::restPermissionCallback($request);
        if ($allowed !== true) {
            return $allowed;
        }
        return Security::isHandoffMode()
            ? new \WP_Error('rest_forbidden', 'Not available on this site.', ['status' => 403])
            : true;
    }

    /**
     * A visitor token for the panel's test chat; works while the widget is hidden.
     * as_user_id: chat as that user (0 = logged out) to see exactly what they get.
     * Administrators only (this route), who can see all of it anyway; actions in
     * test chats are never carried out (the backend dry-runs them).
     */
    public static function previewSession(array $body = [])
    {
        $agent = ReceptionistService::agent();
        if (!is_array($agent)) {
            return new \WP_Error('no_receptionist', 'Set up the agent first.', ['status' => 404]);
        }
        $as = array_key_exists('as_user_id', $body) && $body['as_user_id'] !== null ? max(0, (int) $body['as_user_id']) : null;
        $bad = ReceptionistService::checkTestUser((int) $as);
        if ($bad) {
            return $bad;
        }
        $token = SiteAgents::mintToken($agent['id'], null, $as, true);
        if ($token === '') {
            return new \WP_Error('not_connected', 'Reconnect this site to WPOS.', ['status' => 409]);
        }
        return ['token' => $token, 'agent_id' => $agent['id'], 'api_base' => SiteAgents::widgetApiUrl()];
    }

    /** People to test as: search by name, login or email. */
    public static function users(\WP_REST_Request $request): array
    {
        $search = trim((string) $request->get_param('search'));
        $users = get_users(array_filter([
            'search'         => $search !== '' ? '*' . $search . '*' : null,
            'search_columns' => ['user_login', 'user_email', 'display_name'],
            'number'         => 10,
            'orderby'        => 'display_name',
        ]));
        return ['users' => array_map(static fn(\WP_User $u) => [
            'id'    => $u->ID,
            'name'  => $u->display_name,
            'login' => $u->user_login,
            'roles' => array_values(array_map(static fn($r) => translate_user_role(wp_roles()->roles[$r]['name'] ?? $r), $u->roles)),
        ], $users)];
    }

    private static function body(\WP_REST_Request $request): array
    {
        $body = $request->get_json_params();
        return is_array($body) ? $body : [];
    }
}
