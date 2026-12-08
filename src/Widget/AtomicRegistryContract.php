<?php
/**
 * What the rest of the plugin may ask of the atomic (Elementor V4) widget
 * registry. Shipped in every edition.
 *
 * The full build answers with Atomic\AtomicRegistryAdapter over the compiler
 * (feature `atomic_widgets`). The WordPress.org edition does not ship the
 * compiler (it writes generated PHP into uploads), so it answers with
 * NullAtomicRegistry. Callers reach either through Widget\Atomic::registry()
 * and never name Atomic\AtomicRegistry directly.
 *
 * @package WPOS
 */

namespace WPOS\Widget;

defined('ABSPATH') || exit;

interface AtomicRegistryContract
{
    /** Whether atomic widgets can be compiled and registered on this site. */
    public function available(): bool;

    /**
     * available() with its reasons.
     *
     * @return array{available: bool, enabled: bool, elementor: bool, reasons: string[], edition?: bool}
     *         `edition` false means this edition of the plugin has no atomic widgets at all.
     */
    public function availability(): array;

    /** The site-level opt-in switch. */
    public function enabled(): bool;

    /**
     * @param \Elementor\Widgets_Manager $widgetsManager
     * @param WidgetDefinition[]         $definitions
     */
    public function registerAll($widgetsManager, array $definitions, bool $definitionsTrusted = true): void;

    /**
     * @param \Elementor\Elements_Manager $elementsManager
     * @param WidgetDefinition[]          $definitions
     */
    public function registerCompoundAll($elementsManager, array $definitions, bool $definitionsTrusted = true): void;

    /** Forget this request's record of which widgets were checked. */
    public function forgetChecked(): void;

    /**
     * One widget's compile status, or null when there is none to report.
     *
     * @return array<string,mixed>|null
     */
    public function status(string $name): ?array;

    /** @return array<string,array<string,mixed>> widget name => compile entry. */
    public function manifest(): array;

    /** @return array{status: string, enabled: bool, available: bool, output_dir: ?string, message: ?string} */
    public function compilerHealth(): array;
}
