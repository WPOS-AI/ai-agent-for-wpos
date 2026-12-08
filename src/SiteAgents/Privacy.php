<?php

namespace WPOS\SiteAgents;

defined('ABSPATH') || exit;

/**
 * GDPR for the agent, wired into WordPress's own privacy tools
 * (Tools → Export / Erase Personal Data), plus one call for agents and the panel.
 *
 * Personal data lives in two places: leads on this site (wpos_agent_lead) and
 * conversation transcripts on the WPOS backend. Erasing does both; exporting
 * returns the leads (transcripts expire under the retention setting).
 */
final class Privacy
{
    public static function init(): void
    {
        add_filter('wp_privacy_personal_data_exporters', static function (array $exporters): array {
            $exporters['wpos-receptionist'] = ['exporter_friendly_name' => __('Site Agents leads', 'ai-agent-for-wpos'), 'callback' => [self::class, 'export']];
            return $exporters;
        });
        add_filter('wp_privacy_personal_data_erasers', static function (array $erasers): array {
            $erasers['wpos-receptionist'] = ['eraser_friendly_name' => __('Site Agents leads and conversations', 'ai-agent-for-wpos'), 'callback' => [self::class, 'eraseForCore']];
            return $erasers;
        });
    }

    /** @return int[] lead ids matching an email or phone */
    private static function leadIds(?string $email, ?string $phone): array
    {
        $ids = [];
        if ($email) {
            $ids = array_merge($ids, get_posts(['post_type' => SiteAgents::LEAD_POST_TYPE, 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids',
                'meta_query' => [['key' => '_wpos_lead_email', 'value' => $email, 'compare' => '=']]]));
        }
        $digits = $phone ? preg_replace('/\D/', '', $phone) : '';
        if (strlen($digits) >= 6) {
            foreach (get_posts(['post_type' => SiteAgents::LEAD_POST_TYPE, 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids',
                'meta_query' => [['key' => '_wpos_lead_phone', 'compare' => 'EXISTS']]]) as $id) {
                if (str_contains(preg_replace('/\D/', '', (string) get_post_meta($id, '_wpos_lead_phone', true)), $digits)) {
                    $ids[] = $id;
                }
            }
        }
        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * Erase a visitor everywhere. Give an email, a phone number or a conversation id.
     *
     * @return array|\WP_Error {leads_deleted, conversations_deleted}
     */
    public static function erase(array $in)
    {
        $email = isset($in['email']) ? sanitize_email((string) $in['email']) : '';
        $phone = isset($in['phone']) ? (string) $in['phone'] : '';
        $conv = isset($in['conversation_id']) ? (string) $in['conversation_id'] : '';
        if ($email === '' && trim($phone) === '' && $conv === '') {
            return new \WP_Error('nothing_to_match', 'Give an email, a phone number or a conversation id.', ['status' => 400]);
        }
        $leads = self::leadIds($email ?: null, $phone ?: null);
        if ($conv !== '') {
            $leads = array_merge($leads, get_posts(['post_type' => SiteAgents::LEAD_POST_TYPE, 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids',
                'meta_query' => [['key' => '_wpos_lead_conversation', 'value' => $conv]]]));
        }
        $leads = array_values(array_unique(array_map('intval', $leads)));
        foreach ($leads as $id) {
            wp_delete_post($id, true);
        }

        $deletedConversations = 0;
        // Also after the last agent was deleted: its conversations stay on WPOS (archived).
        if ((SiteAgents::agents() || get_option(SiteAgents::EVER_OPTION)) && BackendClient::siteId() !== '') {
            // Every assistant on the site, retired ones too; and anything a
            // logged-in visitor (e.g. a student) said while signed in as this person.
            $user = $email ? get_user_by('email', $email) : false;
            $res = BackendClient::request('POST', '/manage/sites/' . BackendClient::siteId() . '/erase', array_filter([
                'email' => $email ?: null, 'phone' => $phone ?: null, 'conversation_id' => $conv ?: null,
                'wp_user_id' => $user ? (int) $user->ID : null,
            ]));
            if (!$res['ok']) {
                return new \WP_Error('backend_error', sprintf('Deleted %d leads on this site, but the conversations on WPOS could not be erased yet. Try again.', count($leads)), ['status' => 502]);
            }
            $deletedConversations = (int) ($res['data']['conversations_deleted'] ?? 0);
        }
        return ['leads_deleted' => count($leads), 'conversations_deleted' => $deletedConversations];
    }

    /** Tools → Export Personal Data. */
    public static function export(string $email, int $page = 1): array
    {
        $items = [];
        foreach (self::leadIds($email, null) as $id) {
            $p = get_post($id);
            $items[] = [
                'group_id'    => 'wpos-receptionist',
                'group_label' => __('Site Agents leads', 'ai-agent-for-wpos'),
                'item_id'     => 'wpos-lead-' . $id,
                'data'        => [
                    ['name' => __('Request', 'ai-agent-for-wpos'), 'value' => $p->post_title],
                    ['name' => __('Message', 'ai-agent-for-wpos'), 'value' => wp_strip_all_tags($p->post_content)],
                    ['name' => __('Email', 'ai-agent-for-wpos'), 'value' => (string) get_post_meta($id, '_wpos_lead_email', true)],
                    ['name' => __('Phone', 'ai-agent-for-wpos'), 'value' => (string) get_post_meta($id, '_wpos_lead_phone', true)],
                    ['name' => __('Date', 'ai-agent-for-wpos'), 'value' => get_the_date('c', $p)],
                ],
            ];
        }
        return ['data' => $items, 'done' => true];
    }

    /** Tools → Erase Personal Data. */
    public static function eraseForCore(string $email, int $page = 1): array
    {
        $r = self::erase(['email' => $email]);
        if (is_wp_error($r)) {
            return ['items_removed' => false, 'items_retained' => true, 'messages' => [$r->get_error_message()], 'done' => true];
        }
        $removed = ($r['leads_deleted'] + $r['conversations_deleted']) > 0;
        return [
            'items_removed'  => $removed,
            'items_retained' => false,
            /* translators: 1: number of leads, 2: number of conversations. */
            'messages'       => [sprintf(__('Site Agents: %1$d leads and %2$d conversations erased.', 'ai-agent-for-wpos'), $r['leads_deleted'], $r['conversations_deleted'])],
            'done'           => true,
        ];
    }
}
