<?php

namespace WPOS\SiteAgents;

defined('ABSPATH') || exit;

/**
 * "Sales from chat": results that came out of a conversation, reported to WPOS.
 *
 * The widget keeps the visitor's current conversation in a first-party cookie
 * (wpos_sa_conv = "<agent_id>|<conversation_id>", 30 days). When the visitor
 * then buys or enrols, the result is linked to that conversation:
 *
 *   WooCommerce  the order gets the conversation when it is created; it is
 *                reported once it is paid/processing (value = order total).
 *   LifterLMS    an enrolment while the cookie is set.
 *   Skills       a confirmed action that worked (enrol, book, RSVP) reports
 *                itself with the conversation it came from.
 *   Anything     do_action('wpos_site_agents_conversion', $kind, $ref, $value,
 *                $currency, $conversationId = null) from any plugin.
 *
 * Reports are signed like content sync; WPOS keeps one per (site, kind, ref).
 */
final class Conversions
{
    public const COOKIE = 'wpos_sa_conv';

    public static function init(): void
    {
        add_action('wpos_site_agents_conversion', [self::class, 'report'], 10, 5);

        // WooCommerce: link at creation (classic + block checkout), report when paid.
        add_action('woocommerce_checkout_update_order_meta', [self::class, 'linkOrder']);
        add_action('woocommerce_store_api_checkout_update_order_meta', [self::class, 'linkOrder']);
        foreach (['woocommerce_order_status_processing', 'woocommerce_order_status_completed', 'woocommerce_payment_complete'] as $hook) {
            add_action($hook, [self::class, 'orderPaid']);
        }
        // LifterLMS enrolments made by the visitor in their own browser.
        add_action('llms_user_enrolled_in_course', static function ($userId, $courseId) {
            do_action('wpos_site_agents_conversion', 'enrolment', 'course:' . (int) $courseId . ':user:' . (int) $userId, 0, null, null);
        }, 10, 2);
    }

    /** The visitor's conversation from the cookie, if it is one of this site's agents. */
    public static function fromCookie(): ?array
    {
        $raw = isset($_COOKIE[self::COOKIE]) ? sanitize_text_field(wp_unslash((string) $_COOKIE[self::COOKIE])) : '';
        if (!preg_match('/^(agent_[0-9a-f-]{36})\|(saconv_[0-9a-f-]{36})$/', $raw, $m) || !SiteAgents::agentLocal($m[1])) {
            return null;
        }
        return ['agent_id' => $m[1], 'conversation_id' => $m[2]];
    }

    /** @param int|\WC_Order $order */
    public static function linkOrder($order): void
    {
        $order = is_object($order) ? $order : wc_get_order((int) $order);
        $conv = self::fromCookie();
        if (!$order || !$conv || $order->get_meta('_wpos_sa_conversation')) {
            return;
        }
        $order->update_meta_data('_wpos_sa_conversation', $conv['conversation_id']);
        $order->update_meta_data('_wpos_sa_agent', $conv['agent_id']);
        $order->save_meta_data();
    }

    public static function orderPaid($orderId): void
    {
        $order = wc_get_order((int) $orderId);
        if (!$order || !$order->get_meta('_wpos_sa_conversation') || $order->get_meta('_wpos_sa_reported')) {
            return;
        }
        $ok = self::send('order', 'order:' . $order->get_id(), (float) $order->get_total(), $order->get_currency(), (string) $order->get_meta('_wpos_sa_conversation'));
        if ($ok) {
            $order->update_meta_data('_wpos_sa_reported', time());
            $order->save_meta_data();
        }
    }

    /** Hook target: any plugin can report a result linked to a chat. */
    public static function report($kind, $ref, $value = 0, $currency = null, $conversationId = null): void
    {
        $conversationId = is_string($conversationId) && preg_match('/^saconv_[0-9a-f-]{36}$/', $conversationId) ? $conversationId : (self::fromCookie()['conversation_id'] ?? null);
        if ($conversationId) {
            self::send((string) $kind, (string) $ref, (float) $value, $currency ? (string) $currency : null, $conversationId);
        }
    }

    private static function send(string $kind, string $ref, float $value, ?string $currency, string $conversationId): bool
    {
        $res = SiteAgents::signedPost('/conversion', [
            'conversation_id' => $conversationId,
            'kind'            => $kind,
            'ref'             => $ref,
            'value'           => round($value, 2),
            'currency'        => $currency ? strtoupper($currency) : null,
        ]);
        return $res['ok'];
    }
}
