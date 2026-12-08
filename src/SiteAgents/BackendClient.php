<?php

namespace WPOS\SiteAgents;

defined('ABSPATH') || exit;

use WPOS\Chat\Security;
use WPOS\Chat\Settings;

/**
 * Owner calls to the backend's /api/site-agents/v1/manage routes, authenticated
 * with this site's licence key. Used by the admin tab (AdminApi) and WP-CLI.
 * The licence key and any BYOK key travel server to server only.
 */
final class BackendClient
{
    /** @return array{ok:bool,status:int,data:array,error:string} */
    public static function request(string $method, string $path, ?array $body = null, int $timeout = 30): array
    {
        $license = Security::getSiteLicenseKey() ?: Security::getLicenseKey();
        if ($license === '') {
            return ['ok' => false, 'status' => 0, 'data' => [], 'error' => 'not_licensed'];
        }
        $response = wp_remote_request(untrailingslashit(Settings::getApiUrl()) . '/api/site-agents/v1' . $path, [
            'method'  => $method,
            'timeout' => $timeout,
            'headers' => ['Content-Type' => 'application/json', 'X-WPOS-License-Key' => $license],
            'body'    => $body === null ? null : wp_json_encode($body),
        ]);
        if (is_wp_error($response)) {
            return ['ok' => false, 'status' => 0, 'data' => [], 'error' => 'backend_unreachable'];
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);
        $data = is_array($data) ? $data : [];
        return [
            'ok'     => $status >= 200 && $status < 300,
            'status' => $status,
            'data'   => $data,
            'error'  => $status >= 400 ? (string) ($data['error'] ?? 'http_' . $status) : '',
        ];
    }

    public static function siteId(): string
    {
        return (string) get_option('wpos_site_id', '');
    }
}
