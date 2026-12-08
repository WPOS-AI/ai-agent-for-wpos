<?php

namespace WPOS\SiteAgents;

defined('ABSPATH') || exit;

/**
 * Where leads go after the agent collects them, beyond the site's own
 * lead list and the instant email:
 *
 *  - Webhook: every new lead is POSTed as JSON to the owner's URL (Zapier, Make,
 *    n8n, HubSpot/Pipedrive forms, a CRM). Signed: X-WPOS-Signature is
 *    "sha256=" + HMAC-SHA256(secret, raw body), X-WPOS-Event names the event.
 *    Sent from WP-Cron right after the lead is stored, so a slow endpoint never
 *    delays the visitor; 3 attempts with backoff; the last result is kept for
 *    the panel.
 *  - Weekly digest: a Monday-morning email with the week's leads by status,
 *    questions the site couldn't answer and the conversation count.
 */
final class LeadRouting
{
    private const OPTION = 'wpos_site_agents_routing';
    private const SEND_HOOK = 'wpos_site_agents_webhook';
    private const DIGEST_HOOK = 'wpos_site_agents_digest';

    public static function init(): void
    {
        add_action('wpos_site_agents_lead_created', [self::class, 'onLead'], 10, 2);
        add_action(self::SEND_HOOK, [self::class, 'deliver'], 10, 2);
        add_action(self::DIGEST_HOOK, [self::class, 'sendDigest']);
        add_action('init', [self::class, 'scheduleDigest']);
    }

    /** @return array{webhook_url:string,secret:string,digest:bool,last:array|null} */
    public static function settings(): array
    {
        $s = get_option(self::OPTION, []);
        $s = is_array($s) ? $s : [];
        if (empty($s['secret'])) {
            $s['secret'] = 'whsec_' . bin2hex(random_bytes(20));
            update_option(self::OPTION, $s, false);
        }
        return [
            'webhook_url' => (string) ($s['webhook_url'] ?? ''),
            'secret'      => (string) $s['secret'],
            'digest'      => !array_key_exists('digest', $s) || !empty($s['digest']),
            'last'        => is_array($s['last'] ?? null) ? $s['last'] : null,
        ];
    }

    /** What the panel and agents may see (the secret only as a hint). */
    public static function publicView(): array
    {
        $s = self::settings();
        return [
            'webhook_url'   => $s['webhook_url'],
            'secret_hint'   => substr($s['secret'], 0, 6) . '…' . substr($s['secret'], -4),
            'weekly_digest' => $s['digest'],
            'last_delivery' => $s['last'],
        ];
    }

    /** @return true|\WP_Error */
    public static function save(array $in)
    {
        $s = get_option(self::OPTION, []);
        $s = is_array($s) ? $s : [];
        if (array_key_exists('lead_webhook_url', $in)) {
            $url = trim((string) $in['lead_webhook_url']);
            // Format only here; where it may point (no private/internal hosts) is
            // enforced on every send by wp_safe_remote_post.
            if ($url !== '' && (!filter_var($url, FILTER_VALIDATE_URL) || wp_parse_url($url, PHP_URL_SCHEME) !== 'https' || mb_strlen($url) > 500)) {
                return new \WP_Error('invalid_webhook', 'The webhook must be an https:// URL.', ['status' => 400]);
            }
            $s['webhook_url'] = $url;
        }
        if (array_key_exists('weekly_digest', $in)) {
            $s['digest'] = (bool) $in['weekly_digest'];
        }
        if (!empty($in['rotate_webhook_secret'])) {
            $s['secret'] = 'whsec_' . bin2hex(random_bytes(20));
        }
        update_option(self::OPTION, $s, false);
        return true;
    }

    // ---- Webhook ---------------------------------------------------------------------

    public static function onLead(int $leadId, array $lead): void
    {
        if (self::settings()['webhook_url'] === '') {
            return;
        }
        wp_schedule_single_event(time(), self::SEND_HOOK, [$leadId, 1]);
        spawn_cron();
    }

    public static function payload(int $leadId, string $event = 'lead.created'): array
    {
        $p = get_post($leadId);
        return [
            'event'   => $event,
            'sent_at' => gmdate('c'),
            'site'    => ['name' => wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES), 'url' => home_url('/')],
            'lead'    => $p ? [
                'id'              => $p->ID,
                'kind'            => (string) get_post_meta($p->ID, '_wpos_lead_kind', true),
                'name'            => (string) preg_replace('/^[^:]+:\s*/', '', $p->post_title),
                'email'           => (string) get_post_meta($p->ID, '_wpos_lead_email', true),
                'phone'           => (string) get_post_meta($p->ID, '_wpos_lead_phone', true),
                'message'         => wp_strip_all_tags($p->post_content),
                'status'          => (string) get_post_meta($p->ID, '_wpos_lead_status', true) ?: 'new',
                'conversation_id' => (string) get_post_meta($p->ID, '_wpos_lead_conversation', true),
                'created_at'      => get_post_time('c', true, $p),
                'admin_url'       => admin_url('post.php?post=' . $p->ID . '&action=edit'),
            ] : null,
        ];
    }

    /** One delivery attempt; reschedules itself (1 min, then 10 min) on failure. */
    public static function deliver(int $leadId, int $attempt = 1): array
    {
        $s = self::settings();
        if ($s['webhook_url'] === '') {
            return ['ok' => false, 'status' => 0, 'error' => 'no_webhook'];
        }
        $result = self::post($s, self::payload($leadId, $leadId > 0 ? 'lead.created' : 'test'));
        $result['attempt'] = $attempt;
        $result['at'] = time();
        $stored = get_option(self::OPTION, []);
        $stored['last'] = $result;
        update_option(self::OPTION, $stored, false);
        if (!$result['ok'] && $leadId > 0 && $attempt < 3) {
            wp_schedule_single_event(time() + ($attempt === 1 ? 60 : 600), self::SEND_HOOK, [$leadId, $attempt + 1]);
        }
        return $result;
    }

    /** Send a sample lead now so the owner can map fields in Zapier/Make. */
    public static function test(): array
    {
        $s = self::settings();
        if ($s['webhook_url'] === '') {
            return ['ok' => false, 'status' => 0, 'error' => 'Add a webhook URL first.'];
        }
        $payload = self::payload(0, 'test');
        $payload['lead'] = [
            'id' => 0, 'kind' => 'callback', 'name' => 'Test Visitor', 'email' => 'test@example.com', 'phone' => '07700 900000',
            'message' => 'This is a test lead from your WPOS site agent.', 'status' => 'new', 'conversation_id' => '', 'created_at' => gmdate('c'), 'admin_url' => '',
        ];
        $result = self::post($s, $payload);
        $stored = get_option(self::OPTION, []);
        $stored['last'] = $result + ['at' => time(), 'test' => true];
        update_option(self::OPTION, $stored, false);
        return $result;
    }

    private static function post(array $s, array $payload): array
    {
        $body = (string) wp_json_encode($payload);
        $res = wp_safe_remote_post($s['webhook_url'], [
            'timeout'     => 8,
            'redirection' => 0,
            'headers'     => [
                'Content-Type'     => 'application/json',
                'User-Agent'       => 'WPOS-Receptionist/1',
                'X-WPOS-Event'     => (string) $payload['event'],
                'X-WPOS-Signature' => 'sha256=' . hash_hmac('sha256', $body, $s['secret']),
            ],
            'body'        => $body,
        ]);
        if (is_wp_error($res)) {
            return ['ok' => false, 'status' => 0, 'error' => $res->get_error_message()];
        }
        $code = (int) wp_remote_retrieve_response_code($res);
        return ['ok' => $code >= 200 && $code < 300, 'status' => $code, 'error' => $code >= 300 ? 'HTTP ' . $code : ''];
    }

    // ---- Weekly digest ------------------------------------------------------------------

    public static function scheduleDigest(): void
    {
        if (!wp_next_scheduled(self::DIGEST_HOOK)) {
            $next = strtotime('next monday 08:00', current_time('timestamp')) - (int) (get_option('gmt_offset') * HOUR_IN_SECONDS);
            wp_schedule_event($next, 'weekly', self::DIGEST_HOOK);
        }
    }

    /** The digest as subject + text (also used by the ability to preview it). */
    public static function digest(): array
    {
        $since = gmdate('Y-m-d', time() - 7 * DAY_IN_SECONDS);
        $leads = ReceptionistService::leads(['since' => $since, 'limit' => 50]);
        $byStatus = array_fill_keys(ReceptionistService::LEAD_STATUSES, 0);
        foreach ($leads['leads'] as $l) {
            $byStatus[$l['status']] = ($byStatus[$l['status']] ?? 0) + 1;
        }
        $unanswered = ReceptionistService::unanswered();
        $questions = is_wp_error($unanswered) ? [] : array_slice($unanswered['questions'], 0, 5);
        $state = ReceptionistService::state();
        $agentName = $state['agent']['name'] ?? 'Your site agent';
        $site = wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);

        $lines = [
            sprintf('%s — your week at %s', $agentName, $site),
            '',
            sprintf('Conversations this month: %d', (int) ($state['usage']['month']['conversations'] ?? 0)),
            sprintf('New leads this week: %d (new %d, contacted %d, won %d, lost %d)', $leads['total'], $byStatus['new'], $byStatus['contacted'], $byStatus['won'], $byStatus['lost']),
            '',
        ];
        foreach (array_slice($leads['leads'], 0, 10) as $l) {
            $lines[] = sprintf('• %s [%s] %s %s', $l['title'], $l['status'], $l['email'], $l['phone']);
        }
        if ($questions) {
            $lines[] = '';
            $lines[] = 'Questions your site could not answer (add the answer to a page and the agent will know it):';
            foreach ($questions as $q) {
                $lines[] = '• "' . $q['question'] . '"';
            }
        }
        $lines[] = '';
        $lines[] = 'Open Site Agents: ' . admin_url('admin.php?page=wpos&panel=receptionist');
        $lines[] = 'Or ask WPOS: "summarise this week\'s agent leads".';

        return ['subject' => sprintf('[%s] %s: %d new leads this week', $site, $agentName, $leads['total']), 'body' => implode("\n", $lines), 'leads' => $leads['total']];
    }

    public static function sendDigest(bool $force = false): array
    {
        // No agent: nothing to report, and no routing settings written on sites that never use this.
        if (!$force && (SiteAgents::settings()['agent_id'] === '' || !self::settings()['digest'])) {
            return ['sent' => false, 'reason' => 'off'];
        }
        $d = self::digest();
        $to = SiteAgents::settings()['notify_email'] ?: (string) get_option('admin_email');
        $sent = wp_mail($to, $d['subject'], $d['body']);
        return ['sent' => (bool) $sent, 'to' => $to, 'subject' => $d['subject']];
    }
}
