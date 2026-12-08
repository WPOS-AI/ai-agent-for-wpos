<?php
/**
 * One plugin that can put abilities on the Abilities API, and how its gate opens.
 *
 * The API standardises how a plugin describes what it can do. It does not
 * standardise how a plugin decides to switch that on: ACF hides it behind a
 * code-only setting, Ultimate Addons behind an option, Elementor gates its
 * V4 abilities on an experiment, Akismet needs an API key. A provider is the
 * WPOS-side adapter for one of those: detect the plugin, read its gate, and
 * open it in the way that plugin expects, early enough to count.
 *
 * Two ways to open a gate, because plugins differ:
 *  - `apply` runs on every request at `plugins_loaded` priority 0 (before any
 *    plugin reaches `init`): filters, settings that are read at runtime.
 *  - `persist` runs once, when the owner flips the switch: options the plugin
 *    reads itself (an experiment state, a settings array). It may return a
 *    WP_Error when the plugin refuses.
 *
 * @package WPOS\Abilities\Providers
 */

namespace WPOS\Abilities\Providers;

defined('ABSPATH') || exit;

final class Provider
{
    /** @var callable|null */
    private $gatedFn;
    /** @var callable|null */
    private $applyFn;
    /** @var callable|null */
    private $persistFn;

    /**
     * @param list<string> $pluginFiles Plugin basenames that ship this provider (free and pro variants).
     * @param list<string> $namespaces Ability namespaces it registers.
     * @param string $gate One sentence: what stands between install and registration ('' when nothing).
     * @param callable|null $gatedFn fn(): ?bool — true gated, false open, null unknown.
     * @param callable|null $applyFn fn(): void — runs at plugins_loaded when the owner enabled it.
     * @param callable|null $persistFn fn(bool $enable): ?\WP_Error — one-time change when the switch flips.
     */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly array $pluginFiles,
        public readonly array $namespaces,
        public readonly string $gate,
        public readonly ?string $docsUrl = null,
        ?callable $gatedFn = null,
        ?callable $applyFn = null,
        ?callable $persistFn = null,
        public readonly string $note = ''
    ) {
        $this->gatedFn = $gatedFn;
        $this->applyFn = $applyFn;
        $this->persistFn = $persistFn;
    }

    /** Which of its plugin files is active, or null. */
    public function activeFile(): ?string
    {
        if (!function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        foreach ($this->pluginFiles as $file) {
            if (is_plugin_active($file)) {
                return $file;
            }
        }

        return null;
    }

    public function active(): bool
    {
        return $this->activeFile() !== null;
    }

    /** Can WPOS open this gate at all? */
    public function openable(): bool
    {
        return $this->applyFn !== null || $this->persistFn !== null;
    }

    public function gated(): ?bool
    {
        if ($this->gatedFn === null) {
            return $this->gate === '' ? false : null;
        }
        try {
            $v = ($this->gatedFn)();
        } catch (\Throwable $e) {
            return null;
        }

        return $v === null ? null : (bool) $v;
    }

    public function apply(): void
    {
        if ($this->applyFn !== null) {
            ($this->applyFn)();
        }
    }

    public function persist(bool $enable): ?\WP_Error
    {
        if ($this->persistFn === null) {
            return null;
        }
        $result = ($this->persistFn)($enable);

        return $result instanceof \WP_Error ? $result : null;
    }

    /** @return array<string,mixed> */
    public function describe(): array
    {
        $file = $this->activeFile();

        return [
            'id'           => $this->id,
            'label'        => $this->label,
            'plugin_files' => $this->pluginFiles,
            'active_file'  => $file,
            'active'       => $file !== null,
            'namespaces'   => $this->namespaces,
            'gate'         => $this->gate,
            'gated'        => $file !== null ? $this->gated() : null,
            'openable'     => $this->openable(),
            'docs_url'     => $this->docsUrl,
            'note'         => $this->note,
        ];
    }
}
