<?php

namespace WPOS\SiteAgents;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Bot protection for starting a chat session (the only way to get a visitor
 * token, so every chat, tool call and lead sits behind it).
 *
 *  - proof_of_work (default): the browser finds a number whose SHA-256 with a
 *    signed challenge starts with N zero bits (~0.3 s on a phone, nothing to
 *    click, no third party). Cheap for a visitor, costly at bot scale.
 *  - turnstile: Cloudflare Turnstile, when the owner adds a site key and secret
 *    (the secret stays on this site).
 *  - off.
 *
 * Logged-in users are already checked by WordPress (REST nonce), and a renewal
 * that carries a valid earlier token skips the check.
 */
class BotGuard
{
    public const OPTION = 'wpos_site_agents_bot_guard';
    public const MODES = ['proof_of_work', 'turnstile', 'off'];
    private const BITS = 16;
    private const TTL = 300;

    /** @return array{mode:string,turnstile_site_key:string,turnstile_secret:string} */
    public static function settings(): array
    {
        $s = get_option(self::OPTION, []);
        $s = is_array($s) ? $s : [];
        $mode = in_array($s['mode'] ?? '', self::MODES, true) ? $s['mode'] : 'proof_of_work';
        $site = (string) ($s['turnstile_site_key'] ?? '');
        $secret = (string) ($s['turnstile_secret'] ?? '');
        if ($mode === 'turnstile' && ($site === '' || $secret === '')) {
            $mode = 'proof_of_work'; // never "off" by accident
        }
        return ['mode' => $mode, 'turnstile_site_key' => $site, 'turnstile_secret' => $secret];
    }

    /** What the owner sees (never the secret). */
    public static function view(): array
    {
        $s = self::settings();
        return ['mode' => $s['mode'], 'turnstile_site_key' => $s['turnstile_site_key'], 'turnstile_secret_set' => $s['turnstile_secret'] !== ''];
    }

    /** @return true|\WP_Error */
    public static function save(array $in)
    {
        $s = get_option(self::OPTION, []);
        $s = is_array($s) ? $s : [];
        if (isset($in['mode'])) {
            if (!in_array($in['mode'], self::MODES, true)) {
                return new \WP_Error('invalid_mode', 'Bot protection is proof_of_work, turnstile or off.', ['status' => 400]);
            }
            $s['mode'] = $in['mode'];
        }
        if (array_key_exists('turnstile_site_key', $in)) {
            $s['turnstile_site_key'] = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $in['turnstile_site_key']);
        }
        if (array_key_exists('turnstile_secret', $in) && (string) $in['turnstile_secret'] !== '') {
            $s['turnstile_secret'] = preg_replace('/[^A-Za-z0-9_.-]/', '', (string) $in['turnstile_secret']);
        }
        if (($s['mode'] ?? '') === 'turnstile' && (empty($s['turnstile_site_key']) || empty($s['turnstile_secret']))) {
            return new \WP_Error('turnstile_keys', 'Turnstile needs both the site key and the secret key from Cloudflare.', ['status' => 400]);
        }
        update_option(self::OPTION, $s, false);
        return true;
    }

    /** For the widget/experience config: what the browser must do before a session. */
    public static function clientConfig(): array
    {
        $s = self::settings();
        if (is_user_logged_in() || $s['mode'] === 'off') {
            return ['mode' => 'none'];
        }
        return $s['mode'] === 'turnstile' ? ['mode' => 'turnstile', 'site_key' => $s['turnstile_site_key']] : ['mode' => 'proof_of_work'];
    }

    /**
     * Check a session request. Null when it may go on; otherwise the response to
     * send (a challenge to solve, or a refusal).
     *
     * @return \WP_REST_Response|\WP_Error|null
     */
    public static function check(\WP_REST_Request $request, bool $renewal)
    {
        $s = self::settings();
        if ($renewal || $s['mode'] === 'off' || is_user_logged_in()) {
            return null;
        }
        if ($s['mode'] === 'turnstile') {
            $token = (string) $request->get_param('turnstile');
            if ($token === '' || !self::turnstileOk($token, $s['turnstile_secret'])) {
                return new \WP_Error('bot_check', 'Please complete the check to chat.', ['status' => 403, 'bot_check' => ['mode' => 'turnstile', 'site_key' => $s['turnstile_site_key']]]);
            }
            return null;
        }
        $pow = $request->get_param('pow');
        if (is_array($pow) && self::powOk((string) ($pow['challenge'] ?? ''), (string) ($pow['solution'] ?? ''))) {
            return null;
        }
        // 200 with a challenge instead of a token (an error status would show as a
        // red console error on every customer site, for every new visitor).
        $res = new \WP_REST_Response(['code' => 'bot_check', 'bot_check' => ['mode' => 'proof_of_work', 'challenge' => self::challenge(), 'bits' => self::BITS]], 200);
        $res->header('Cache-Control', 'no-store');
        return $res;
    }

    /** A signed, short-lived challenge: "<ts>.<random>.<sig>". */
    public static function challenge(): string
    {
        $body = time() . '.' . bin2hex(random_bytes(12));
        return $body . '.' . substr(hash_hmac('sha256', $body, wp_salt('nonce') . '|wpos-sa-pow'), 0, 32);
    }

    public static function powOk(string $challenge, string $solution): bool
    {
        if (!preg_match('/^(\d{10})\.([a-f0-9]{24})\.([a-f0-9]{32})$/', $challenge, $m) || !preg_match('/^\d{1,12}$/', $solution)) {
            return false;
        }
        $body = $m[1] . '.' . $m[2];
        if (!hash_equals(substr(hash_hmac('sha256', $body, wp_salt('nonce') . '|wpos-sa-pow'), 0, 32), $m[3])) {
            return false;
        }
        if ((int) $m[1] < time() - self::TTL || (int) $m[1] > time() + 30) {
            return false;
        }
        if (!self::leadingZeroBits(hash('sha256', $challenge . ':' . $solution, true), self::BITS)) {
            return false;
        }
        // Each solved challenge starts one session only. add_option is an atomic
        // INSERT, so parallel requests with the same solution cannot all pass.
        if (!add_option('wpos_sa_pow_' . $m[2], (string) time(), '', false)) {
            return false;
        }
        if (wp_rand(1, 50) === 1) {
            self::purgeUsed();
        }
        return true;
    }

    /** Forget used challenges once they are past their window (they could not be replayed anyway). */
    public static function purgeUsed(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d",
            $wpdb->esc_like('wpos_sa_pow_') . '%',
            time() - self::TTL - 60
        ));
    }

    public static function leadingZeroBits(string $hash, int $bits): bool
    {
        $full = intdiv($bits, 8);
        for ($i = 0; $i < $full; $i++) {
            if (ord($hash[$i]) !== 0) {
                return false;
            }
        }
        $rest = $bits % 8;
        return $rest === 0 || (ord($hash[$full]) >> (8 - $rest)) === 0;
    }

    private static function turnstileOk(string $token, string $secret): bool
    {
        // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- server-side Turnstile token verification (opt-in), not a remote asset.
        $res = wp_remote_post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
            'timeout' => 8,
            'body'    => ['secret' => $secret, 'response' => substr($token, 0, 2048), 'remoteip' => (string) ($_SERVER['REMOTE_ADDR'] ?? '')],
        ]);
        if (is_wp_error($res)) {
            return false;
        }
        $data = json_decode((string) wp_remote_retrieve_body($res), true);
        return is_array($data) && !empty($data['success']);
    }
}
