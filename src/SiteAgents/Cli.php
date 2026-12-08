<?php

namespace WPOS\SiteAgents;

defined('ABSPATH') || exit;


/**
 * wp wpos-agents — manage this site's Site Agent from the command line.
 *
 * Until the user-app screens land, this is how an agent is created, synced and
 * given a BYOK key. Every call uses the site's licence key against the
 * backend's /api/site-agents/v1/manage routes.
 */
final class Cli
{
    /**
     * Create (or update) the agent, show it on the site and read the site.
     *
     * ## OPTIONS
     * [--template=<template>]       receptionist | leads | faq. Default receptionist.
     * [--name=<name>]               Shown in the chat header.
     * [--business=<business>]       Business name. Default: the site title.
     * [--instructions=<text>]       What the owner wants from it.
     * [--widget-api-url=<url>]      Backend URL as seen from browsers (local Docker only).
     * [--lead-email=<email>]        Where leads go. Default: the site admin email.
     */
    public function setup(array $args, array $assoc): void
    {
        if (!empty($assoc['widget-api-url'])) {
            SiteAgents::saveSettings(['widget_api_url' => esc_url_raw($assoc['widget-api-url'])]);
        }
        $in = array_filter([
            'template'      => $assoc['template'] ?? null,
            'name'          => $assoc['name'] ?? null,
            'business_name' => $assoc['business'] ?? null,
            'instructions'  => $assoc['instructions'] ?? null,
            'lead_email'    => $assoc['lead-email'] ?? null,
        ], static fn($v) => $v !== null);
        $state = $this->ok(ReceptionistService::setup($in));
        \WP_CLI::success(sprintf('%s is live and knows %d pages.', $state['agent']['name'] ?? 'The agent', $state['usage']['knowledge']['documents'] ?? 0));
    }

    /** Push every published page/post/product to the agent's search index. */
    public function sync(array $args, array $assoc): void
    {
        $res = SiteAgents::syncAll();
        if (!$res['ok']) {
            \WP_CLI::error('Sync failed.');
        }
        \WP_CLI::success(sprintf('Synced %d items (%d queued). Index: %s', $res['sent'], $res['queued'], wp_json_encode($res['stats'])));
    }

    /** Agent, AI supply, this month, knowledge and leads. */
    public function status(array $args, array $assoc): void
    {
        \WP_CLI::line(wp_json_encode(ReceptionistService::state(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Change the agent (same fields as the wpos-site-agents/update ability).
     *
     * ## OPTIONS
     * --patch=<json>   e.g. {"greeting":"Hi!","take_leads":true,"supply_mode":"auto","monthly_cap_usd":10}
     *                  (not --json: WP-CLI rewrites --json to --format=json)
     */
    public function update(array $args, array $assoc): void
    {
        $patch = json_decode((string) ($assoc['patch'] ?? ''), true);
        if (!is_array($patch)) {
            \WP_CLI::error('--patch must be a JSON object');
        }
        $state = $this->ok(ReceptionistService::update($patch));
        \WP_CLI::line(wp_json_encode($state['agent'], JSON_PRETTY_PRINT));
    }

    /**
     * Ask the agent a question as a visitor would.
     *
     * ## OPTIONS
     * <message>
     */
    public function ask(array $args): void
    {
        \WP_CLI::line(wp_json_encode($this->ok(ReceptionistService::test($args[0])), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Bring your own model key (paid plans).
     *
     * ## OPTIONS
     * --provider=<provider>        anthropic | openai | google | openrouter
     * --fast-model=<model>
     * [--smart-model=<model>]
     * [--scope=<scope>]            site (default) | account (all of this account's sites)
     *
     * The key is read from the WPOS_BYOK_KEY environment variable so it never
     * lands in shell history.
     */
    public function set_key(array $args, array $assoc): void
    {
        $key = (string) getenv('WPOS_BYOK_KEY');
        if ($key === '') {
            \WP_CLI::error('Set WPOS_BYOK_KEY in the environment.');
        }
        $res = $this->api('PUT', '/manage/sites/' . $this->siteId() . '/keys', [
            'provider'    => $assoc['provider'] ?? '',
            'api_key'     => $key,
            'fast_model'  => $assoc['fast-model'] ?? '',
            'smart_model' => $assoc['smart-model'] ?? null,
            'scope'       => $assoc['scope'] ?? 'site',
        ]);
        \WP_CLI::line(wp_json_encode($res, JSON_PRETTY_PRINT));
    }

    /** List BYOK keys (last 4 characters only). */
    public function keys(array $args, array $assoc): void
    {
        \WP_CLI::line(wp_json_encode($this->api('GET', '/manage/sites/' . $this->siteId() . '/keys'), JSON_PRETTY_PRINT));
    }

    /**
     * Remove a BYOK key.
     *
     * ## OPTIONS
     * <key_id>
     */
    public function remove_key(array $args, array $assoc): void
    {
        \WP_CLI::line(wp_json_encode($this->api('DELETE', '/manage/sites/' . $this->siteId() . '/keys/' . rawurlencode($args[0])), JSON_PRETTY_PRINT));
    }

    public function enable(): void
    {
        SiteAgents::saveSettings(['enabled' => true]);
        \WP_CLI::success('Widget enabled.');
    }

    public function disable(): void
    {
        SiteAgents::saveSettings(['enabled' => false]);
        \WP_CLI::success('Widget disabled.');
    }

    /** Unwrap a service result or stop with its message. */
    private function ok($result): array
    {
        if (is_wp_error($result)) {
            \WP_CLI::error($result->get_error_message() . ' (' . $result->get_error_code() . ')');
        }
        return $result;
    }

    private function siteId(): string
    {
        $siteId = BackendClient::siteId();
        if ($siteId === '') {
            \WP_CLI::error('This site is not connected to WPOS.');
        }
        return $siteId;
    }

    private function api(string $method, string $path, ?array $body = null): array
    {
        $res = BackendClient::request($method, $path, $body, 45);
        if (!$res['ok']) {
            \WP_CLI::error("HTTP {$res['status']}: " . ($res['error'] ?: 'request failed') . ' ' . wp_json_encode($res['data']));
        }
        return $res['data'];
    }
}
