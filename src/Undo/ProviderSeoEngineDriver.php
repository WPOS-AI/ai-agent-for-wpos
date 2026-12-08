<?php
/**
 * SeoEngineDriver backed by the real SeoEngineProvider.
 *
 * @package WPOS\Undo
 */

declare(strict_types=1);

namespace WPOS\Undo;

defined('ABSPATH') || exit;

final class ProviderSeoEngineDriver implements SeoEngineDriver
{
    private ?\WPOS\Seo\SeoEngineProvider $provider = null;

    private function provider(): \WPOS\Seo\SeoEngineProvider
    {
        return $this->provider ??= new \WPOS\Seo\SeoEngineProvider();
    }

    public function journals(): bool
    {
        try {
            return $this->provider()->journalsWrites();
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function fields(int $postId): ?array
    {
        try {
            $urn = \WposSeo\Contracts\SubjectUrn::forPost($postId)->toString();
            $get = $this->provider()->dispatch('agentseo-v1/seo-get', ['subject_urn' => $urn]);
            if (!$get->ok || !is_array($get->data['fields'] ?? null)) {
                return null;
            }
            return $get->data['fields'];
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function rollback(string $engineRunId, string $reason): array
    {
        $res = $this->provider()->rollbackRun($engineRunId, $reason);
        return [
            'ok' => (bool) $res['ok'],
            'error' => $res['error'] ?? null,
            'rollback_run_id' => is_string($res['data']['rollback_run_id'] ?? null) ? $res['data']['rollback_run_id'] : null,
        ];
    }
}
