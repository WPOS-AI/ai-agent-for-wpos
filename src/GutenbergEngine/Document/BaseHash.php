<?php
/**
 * Concurrency tokens of the Gutenberg engine: base_hash of a document source
 * (01 §7) and kit_hash of the staged kit (01 §6), both the first 16 hex
 * characters of a sha256 over canonical JSON from the shared core
 * (WPOS\Engine\Document\BaseHash::canonicalJson, the Elementor
 * engine's canonicalisation).
 *
 * Gutenberg hashes the stored content bytes, not a decoded tree, so a
 * byte-only change (a content filter) is a new state. The shared compute()
 * (Elementor's formula) is not used by this engine.
 *
 * @package WPOS\GutenbergEngine\Document
 */

namespace WPOS\GutenbergEngine\Document;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\EngineError;

final class BaseHash extends \WPOS\Engine\Document\BaseHash
{
    /** The settings keys base_hash covers, in 01 §7 order (missing keys hash as null). */
    public const SETTINGS_KEYS = ['title', 'slug', 'excerpt', 'template', 'featured_image', 'area', 'description', 'sync', 'pending'];

    public function __construct()
    {
        parent::__construct(EngineError::class);
    }

    /**
     * base_hash = sha256( kind | id | source | post_status | content | canonical_json(settings) )[0..16] (01 §7).
     *
     * @param string $content the source's stored post_content (a theme file's content for a theme-file template)
     * @param array<string,mixed> $settings values of SETTINGS_KEYS; other keys are ignored
     */
    public function document(string $kind, string $id, string $source, string $postStatus, string $content, array $settings): string
    {
        $picked = [];
        foreach (self::SETTINGS_KEYS as $k) {
            $picked[$k] = $settings[$k] ?? null;
        }
        $input = $kind . '|' . $id . '|' . $source . '|' . $postStatus . '|' . $content . '|' . $this->canonicalJson($picked);

        return substr(hash('sha256', $input), 0, self::LENGTH);
    }

    /**
     * kit_hash = sha256( "kit" | stylesheet | live post_content | canonical_json(staged layer or null) )[0..16] (01 §6).
     *
     * @param array<string,mixed>|null $staged the staged user layer, or null when nothing is staged
     */
    public function kit(string $stylesheet, string $livePostContent, ?array $staged): string
    {
        $input = 'kit|' . $stylesheet . '|' . $livePostContent . '|' . $this->canonicalJson($staged);

        return substr(hash('sha256', $input), 0, self::LENGTH);
    }
}
