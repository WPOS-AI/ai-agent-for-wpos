<?php
/**
 * Widget Definition DTO
 *
 * @package WPOS
 */

namespace WPOS\Widget;

defined('ABSPATH') || exit;

/**
 * Data Transfer Object for widget configuration
 */
class WidgetDefinition {

    private int $id = 0;
    private string $name = '';
    private string $title = '';
    private string $icon = 'eicon-code';
    private string $htmlTemplate = '';
    private string $cssTemplate = '';
    private string $jsTemplate = '';
    private array $controls = [];
    private ?array $dataSourceConfig = null;
    private array $options = [];
    private array $metadata = [];
    private ?int $themeId = null;
    private bool $isActive = true;
    private ?string $createdAt = null;
    private ?string $updatedAt = null;

    /**
     * Create from database row
     *
     * @param array $row Database row
     * @return self
     */
    public static function fromDatabaseRow(array $row): self {
        $templates = self::asArray($row['templates'] ?? '{}') ?? [];
        $config = self::asArray($row['config'] ?? '{}') ?? [];

        $definition = new self();
        $definition->id = (int) ($row['id'] ?? 0);
        $definition->name = self::asString($row['name'] ?? '');
        $definition->title = self::asString($row['title'] ?? '');
        $definition->icon = self::asString($row['icon'] ?? 'eicon-code', 'eicon-code');
        $definition->htmlTemplate = self::asString($templates['html'] ?? '');
        $definition->cssTemplate = self::asString($templates['css'] ?? '');
        $definition->jsTemplate = self::asString($templates['js'] ?? '');
        // Handle double-encoded JSON or string controls, and any other shape
        // (int, bool, malformed JSON) by falling back to "no controls".
        $definition->controls = self::asControls($config['controls'] ?? []);
        $definition->dataSourceConfig = self::asArray($config['data_source'] ?? null);
        $definition->options = self::asArray($config['options'] ?? []) ?? [];
        $definition->themeId = isset($row['theme_id']) ? (int) $row['theme_id'] : null;
        $definition->isActive = (bool) ($row['is_active'] ?? true);
        $definition->createdAt = isset($row['created_at']) ? self::asString($row['created_at']) : null;
        $definition->updatedAt = isset($row['updated_at']) ? self::asString($row['updated_at']) : null;

        return $definition;
    }

    /**
     * Create from array (for programmatic registration)
     *
     * @param array $data Widget data
     * @return self
     */
    public static function fromArray(array $data): self {
        $templates = self::asArray($data['templates'] ?? []) ?? [];
        $config = self::asArray($data['config'] ?? null) ?? $data;

        $definition = new self();
        $definition->id = (int) ($data['id'] ?? 0);
        $definition->name = self::asString($data['name'] ?? '');
        $definition->title = self::asString($data['title'] ?? '');
        $definition->icon = self::asString($data['icon'] ?? 'eicon-code', 'eicon-code');
        $definition->htmlTemplate = self::asString($templates['html'] ?? '');
        $definition->cssTemplate = self::asString($templates['css'] ?? '');
        $definition->jsTemplate = self::asString($templates['js'] ?? '');
        $definition->controls = self::asControls($config['controls'] ?? $data['controls'] ?? []);
        $definition->dataSourceConfig = self::asArray($config['data_source'] ?? $data['data_source'] ?? null);
        $definition->options = self::asArray($config['options'] ?? $data['options'] ?? []) ?? [];
        $definition->themeId = isset($data['theme_id']) ? (int) $data['theme_id'] : null;
        $definition->isActive = (bool) ($data['is_active'] ?? true);

        return $definition;
    }

    /**
     * Coerce a stored value to an array, or null when it is not one.
     *
     * This is the single read choke point every builder registers widgets
     * through (Elementor, Gutenberg, patterns, Divi, REST). A row whose JSON
     * holds a string, number, bool or malformed value where an array belongs
     * must degrade to "absent" here rather than raise a TypeError on the typed
     * properties below and take down every request that lists widgets.
     * A JSON string holding an array (double-encoded) is decoded once.
     *
     * @param mixed $value Raw value
     * @return array|null
     */
    private static function asArray($value): ?array {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        return is_array($value) ? $value : null;
    }

    /**
     * Coerce a stored value to a string (arrays/objects/null become $default).
     *
     * @param mixed  $value   Raw value
     * @param string $default Fallback when the value is not scalar
     * @return string
     */
    private static function asString($value, string $default = ''): string {
        return is_scalar($value) ? (string) $value : $default;
    }

    /**
     * Coerce the controls list: must be an array of control arrays.
     *
     * @param mixed $value Raw value
     * @return array
     */
    private static function asControls($value): array {
        return self::cleanControlList(self::asArray($value) ?? []);
    }

    /**
     * Keep only array entries of a control list, at every depth: a section's
     * (or tab's) nested `controls` and a repeater's `fields` are cleaned the
     * same way, and one that is not an array (a string, number, bool) becomes
     * empty. Consumers recurse into these with `array` parameters, so a scalar
     * left in place is a TypeError in whichever builder descends first.
     *
     * @param array $controls Raw control list
     * @return array
     */
    private static function cleanControlList(array $controls): array {
        $clean = [];
        foreach ($controls as $key => $control) {
            if (!is_array($control)) {
                continue;
            }
            $type = is_string($control['type'] ?? null) ? strtolower($control['type']) : '';
            if (($type === 'section' || $type === 'tab') && array_key_exists('controls', $control)) {
                $control['controls'] = is_array($control['controls']) ? self::cleanControlList($control['controls']) : [];
            }
            if ($type === 'repeater' && array_key_exists('fields', $control)) {
                $control['fields'] = is_array($control['fields']) ? self::cleanControlList($control['fields']) : [];
            }
            $clean[$key] = $control;
        }

        return array_is_list($controls) ? array_values($clean) : $clean;
    }

    /**
     * Convert to array
     *
     * @return array
     */
    public function toArray(): array {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'title' => $this->title,
            'icon' => $this->icon,
            'templates' => [
                'html' => $this->htmlTemplate,
                'css' => $this->cssTemplate,
                'js' => $this->jsTemplate,
            ],
            'config' => [
                'controls' => $this->controls,
                'data_source' => $this->dataSourceConfig,
                'options' => $this->options,
            ],
            'theme_id' => $this->themeId,
            'is_active' => $this->isActive,
        ];
    }

    // Getters

    public function getId(): int {
        return $this->id;
    }

    public function getName(): string {
        return $this->name;
    }

    public function getTitle(): string {
        return $this->title;
    }

    public function getIcon(): string {
        return $this->icon;
    }

    public function getHtmlTemplate(): string {
        return $this->htmlTemplate;
    }

    public function getCssTemplate(): string {
        return $this->cssTemplate;
    }

    public function getJsTemplate(): string {
        return $this->jsTemplate;
    }

    public function getControls(): array {
        return $this->controls;
    }

    public function getDataSourceConfig(): ?array {
        return $this->dataSourceConfig;
    }

    public function hasDataSource(): bool {
        return !empty($this->dataSourceConfig);
    }

    public function getOptions(): array {
        return $this->options;
    }

    public function getOption(string $key, $default = null) {
        return $this->options[$key] ?? $default;
    }

    public function getThemeId(): ?int {
        return $this->themeId;
    }

    public function isActive(): bool {
        return $this->isActive;
    }

    public function getCreatedAt(): ?string {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?string {
        return $this->updatedAt;
    }

    /**
     * Get templates as array (for MCP tools)
     *
     * @return array
     */
    public function getTemplates(): array {
        return [
            'html' => $this->htmlTemplate,
            'css' => $this->cssTemplate,
            'js' => $this->jsTemplate,
        ];
    }

    /**
     * Get config as array (for MCP tools)
     *
     * @return array
     */
    public function getConfig(): array {
        return [
            'controls' => $this->controls,
            'data_source' => $this->dataSourceConfig,
            'options' => $this->options,
        ];
    }

    // Setters (for fluid interface)

    public function setId(int $id): self {
        $this->id = $id;
        return $this;
    }

    public function setName(string $name): self {
        $this->name = $name;
        return $this;
    }

    public function setTitle(string $title): self {
        $this->title = $title;
        return $this;
    }

    public function setIcon(string $icon): self {
        $this->icon = $icon;
        return $this;
    }

    public function setHtmlTemplate(string $template): self {
        $this->htmlTemplate = $template;
        return $this;
    }

    public function setCssTemplate(string $template): self {
        $this->cssTemplate = $template;
        return $this;
    }

    public function setJsTemplate(string $template): self {
        $this->jsTemplate = $template;
        return $this;
    }

    public function setControls(array $controls): self {
        $this->controls = $controls;
        return $this;
    }

    public function setDataSourceConfig(?array $config): self {
        $this->dataSourceConfig = $config;
        return $this;
    }

    public function setOptions(array $options): self {
        $this->options = $options;
        return $this;
    }

    public function setOption(string $key, $value): self {
        $this->options[$key] = $value;
        return $this;
    }

    public function setThemeId(?int $themeId): self {
        $this->themeId = $themeId;
        return $this;
    }

    public function setActive(bool $active): self {
        $this->isActive = $active;
        return $this;
    }

    /**
     * Get all metadata
     *
     * @return array
     */
    public function getAllMetadata(): array {
        return $this->metadata;
    }

    /**
     * Get specific metadata value
     *
     * @param string $key Metadata key
     * @param mixed $default Default value if not found
     * @return mixed
     */
    public function getMetadata(string $key, $default = null) {
        return $this->metadata[$key] ?? $default;
    }

    /**
     * Set metadata
     *
     * @param array $metadata Metadata array
     * @return self
     */
    public function setMetadata(array $metadata): self {
        $this->metadata = $metadata;
        return $this;
    }

    /**
     * Set specific metadata value
     *
     * @param string $key Metadata key
     * @param mixed $value Metadata value
     * @return self
     */
    public function setMetadataValue(string $key, $value): self {
        $this->metadata[$key] = $value;
        return $this;
    }

    /**
     * Get the Elementor widget name (prefixed)
     *
     * @return string
     */
    public function getElementorName(): string {
        return 'ewb_' . $this->name;
    }

    /**
     * Get the dynamic class name for this widget
     *
     * @return string
     */
    public function getClassName(): string {
        return 'WPCEWB_Widget_' . self::classSuffix($this->name);
    }

    /**
     * The class-name suffix for a widget name, reversible by nameFromClassSuffix().
     *
     * The widget's name is recovered from its class name when Elementor
     * instantiates it (WidgetBase::loadDefinition), so the mapping has to
     * round-trip. PascalCase does not for a name with a digit after an
     * underscore ("card_2" -> "Card2" -> "card2") or a double underscore
     * ("a__b" -> "AB" -> "a_b"): those loaded no definition and registered as
     * "ewb_unknown" (H7).
     *
     * It also has to stay distinct when compared the way PHP compares class
     * names: without regard to case. "cardgrid" -> "Cardgrid" and "card_grid"
     * -> "CardGrid" are one class to PHP (and one stable class file on a
     * case-insensitive filesystem), so the second widget reused the first's
     * class and resolved to the first's name. PascalCase lower-cases to the
     * name with its underscores removed, which is unambiguous only for a name
     * that has none: such a name ([a-z0-9]+) keeps the PascalCase suffix
     * ("hero" -> "Hero"). Every other name gets "W_" + the name with each
     * character outside [a-z0-9] written as "_" and two lower-case hex digits
     * ("card_grid" -> "W_card_5fgrid"), which is its own lower-case form and
     * decodes one way. PascalCase suffixes never contain an underscore and
     * escaped ones always do, so the two forms cannot collide either.
     *
     * A class name is a runtime handle only (Elementor stores the widget's
     * get_name(), not its class), so a widget whose class name this changed
     * loses nothing; nameFromClassSuffix() still reads the older PascalCase
     * names.
     */
    public static function classSuffix(string $name): string {
        if (preg_match('/^[a-z0-9]+$/', $name)) {
            return ucfirst($name);
        }

        return 'W_' . preg_replace_callback('/[^a-z0-9]/', static function (array $m): string {
            return '_' . sprintf('%02x', ord($m[0]));
        }, $name);
    }

    /**
     * The widget name a class-name suffix (see classSuffix()) stands for.
     */
    public static function nameFromClassSuffix(string $suffix): string {
        if (str_starts_with($suffix, 'W_')) {
            return preg_replace_callback('/_([0-9a-f]{2})/', static function (array $m): string {
                return chr((int) hexdec($m[1]));
            }, substr($suffix, 2));
        }

        // PascalCase back to snake_case
        return strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $suffix));
    }
}
