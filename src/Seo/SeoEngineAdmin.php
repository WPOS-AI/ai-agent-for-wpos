<?php

declare(strict_types=1);

namespace WPOS\Seo;

defined('ABSPATH') || exit;

/**
 * A minimal wp-admin control (Settings → WPOS SEO Engine) for a site admin to
 * enable the WPOS SEO engine or roll back to the legacy SEO — the human-facing
 * counterpart to the agent/REST enable paths.
 *
 * The Enable flow is guarded: a fresh site goes straight to `wpos_seo` (nothing
 * to migrate); a site with existing SEO data runs shadow → migrate → verify →
 * canary and only STAYS on `wpos_seo` if the render canary passes byte-for-byte
 * (otherwise it auto-rolls-back and the admin is told, with the SEO unchanged).
 */
final class SeoEngineAdmin
{
    private const ACTION = 'wpos_seo_engine';
    private const NONCE = 'wpos_seo_engine_nonce';

    public function register(): void
    {
        \add_action('admin_menu', [$this, 'menu']);
        \add_action('admin_post_' . self::ACTION, [$this, 'handle']);
    }

    public function menu(): void
    {
        \add_submenu_page(
            'options-general.php',
            'WPOS SEO Engine',
            'WPOS SEO Engine',
            'manage_options',
            'wpos-seo-engine',
            [$this, 'render']
        );
    }

    public function render(): void
    {
        if (!\current_user_can('manage_options')) {
            return;
        }

        $engine = new SeoEngineProvider();
        $state = $engine->state();
        $result = isset($_GET['wpos_seo_result']) ? \sanitize_text_field(\wp_unslash($_GET['wpos_seo_result'])) : '';

        echo '<div class="wrap"><h1>WPOS SEO Engine</h1>';
        if ($result !== '') {
            echo '<div class="notice notice-info is-dismissible"><p>' . \esc_html($result) . '</p></div>';
        }

        echo '<p><strong>Current state:</strong> <code>' . \esc_html($state) . '</code></p>';
        if ($state === SeoEngineProvider::STATE_WPOS_SEO) {
            echo '<p>WPOS SEO is <strong>rendering</strong> your site\'s SEO.</p>';
        } elseif ($state === SeoEngineProvider::STATE_SHADOW) {
            echo '<p>WPOS SEO is shadowing (building its data); the legacy SEO still renders.</p>';
        } else {
            echo '<p>The legacy SEO is rendering. WPOS SEO is off.</p>';
        }

        if ($state !== SeoEngineProvider::STATE_WPOS_SEO) {
            self::opForm('enable', 'Enable WPOS SEO', 'primary');
        }
        if ($state !== SeoEngineProvider::STATE_LEGACY) {
            self::opForm('rollback', 'Roll back to legacy', 'secondary');
        }

        echo '<p class="description">Enabling on a site with existing SEO first migrates it and runs a render check; if the switch would change what your pages emit, it is reverted automatically and left as-is.</p>';
        echo '</div>';
    }

    /** One state-change form: a nonce'd POST to admin-post.php with the op and a submit button. */
    private static function opForm(string $op, string $label, string $type): void
    {
        echo '<form method="post" action="' . \esc_url(\admin_url('admin-post.php')) . '" style="display:inline;margin-right:8px">'
            . '<input type="hidden" name="action" value="' . \esc_attr(self::ACTION) . '">';
        \wp_nonce_field(self::ACTION, self::NONCE, true, true);
        echo '<input type="hidden" name="op" value="' . \esc_attr($op) . '">';
        \submit_button($label, $type, 'submit', false);
        echo '</form>';
    }

    public function handle(): void
    {
        if (!\current_user_can('manage_options') || !\check_admin_referer(self::ACTION, self::NONCE)) {
            \wp_die('Not allowed');
        }

        $op = isset($_POST['op']) ? \sanitize_text_field(\wp_unslash($_POST['op'])) : '';
        $engine = new SeoEngineProvider();
        $result = 'No change.';

        if ($op === 'rollback') {
            // setState refuses to leave wpos_seo while legacy is retired (the engine-only
            // writes never reached the legacy renderer). Report the real outcome instead
            // of a false success, and tell the admin how to proceed.
            if ($engine->setState(SeoEngineProvider::STATE_LEGACY)) {
                $result = 'Rolled back to the legacy SEO.';
            } else {
                $result = 'Roll back refused: legacy SEO has been retired on this site, so the engine is the sole SEO authority. Legacy must be re-armed (which backfills it from the engine) before a rollback is safe.';
            }
        } elseif ($op === 'enable') {
            $result = $this->enable($engine);
        }

        \wp_safe_redirect(\add_query_arg(
            'wpos_seo_result',
            \rawurlencode($result),
            \admin_url('options-general.php?page=wpos-seo-engine')
        ));
        exit;
    }

    /**
     * Guarded enable — fresh site straight to wpos_seo; else shadow→migrate→verify→canary.
     * Public so the `/seo/engine/enable` REST route ({@see \WPOS\Rest\SeoEndpoints})
     * can drive the same orchestration for the React Settings panel's button.
     */
    public function enable(SeoEngineProvider $engine): string
    {
        return $this->enableOutcome($engine)['message'];
    }

    /**
     * enable(), plus whether it was refused because the engine's tables are
     * missing — the REST route answers that case with a 409 instead of a 200.
     *
     * @return array{refused: bool, message: string}
     */
    public function enableOutcome(SeoEngineProvider $engine): array
    {
        $engine->migrate();

        // Never switch onto the engine without its storage (#1885): on a host where
        // a table can't be created, shadow's dual-writes and the importer's journal
        // writes would be silently dropped. Same guard as the activation auto-enable.
        $refusal = $engine->storageRefusal();
        if ($refusal !== '') {
            return ['refused' => true, 'message' => $refusal];
        }

        return ['refused' => false, 'message' => $this->enableWithStorage($engine)];
    }

    private function enableWithStorage(SeoEngineProvider $engine): string
    {
        if (SeoEngineProvider::isFreshInstall()) {
            $engine->setState(SeoEngineProvider::STATE_WPOS_SEO);
            return 'Enabled WPOS SEO — the engine now renders your SEO (fresh site, nothing to migrate).';
        }

        $engine->setState(SeoEngineProvider::STATE_SHADOW);
        (new EwbSeoImporter($engine))->import(true);

        $parity = (new SeoParityVerifier($engine))->verify();
        if (empty($parity['ready'])) {
            return sprintf(
                'Held in shadow — parity not ready (%s/%s checked, %s failed). Your SEO is unchanged.',
                (string) ($parity['passed'] ?? '?'),
                (string) ($parity['checked'] ?? '?'),
                (string) ($parity['failed'] ?? '?')
            );
        }

        $canary = (new SeoCanaryVerifier($engine))->run();
        $outcome = (string) ($canary['outcome'] ?? 'unknown');
        if ($outcome === 'passed') {
            return 'Enabled WPOS SEO — migrated your SEO and the render canary verified it byte-for-byte.';
        }

        return sprintf(
            'Not switched on — the render canary returned "%s", so WPOS SEO was reverted and your SEO is unchanged.',
            $outcome
        );
    }
}
