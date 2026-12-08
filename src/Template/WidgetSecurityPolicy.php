<?php
/**
 * The widget Twig sandbox policy.
 *
 * Twig's own SecurityPolicy is final, so this wraps it. The one thing it adds is
 * that a UrlSetting (a url / image control value) may be printed and have its
 * keys read — `{{ settings.link }}`, `{{ settings.link.url }}`, `.id`,
 * `.is_external` — while every other object stays denied exactly as before.
 *
 * @package WPOS
 */

namespace WPOS\Template;

defined('ABSPATH') || exit;

use Twig\Sandbox\SecurityPolicy;
use Twig\Sandbox\SecurityPolicyInterface;

class WidgetSecurityPolicy implements SecurityPolicyInterface {

    private SecurityPolicy $inner;

    public function __construct(SecurityPolicy $inner) {
        $this->inner = $inner;
    }

    public function checkSecurity($tags, $filters, $functions): void {
        $this->inner->checkSecurity($tags, $filters, $functions);
    }

    public function checkMethodAllowed($obj, $method): void {
        if ($obj instanceof UrlSetting && strtolower((string) $method) === '__tostring') {
            return;
        }
        $this->inner->checkMethodAllowed($obj, $method);
    }

    public function checkPropertyAllowed($obj, $property): void {
        if ($obj instanceof UrlSetting) {
            return;
        }
        $this->inner->checkPropertyAllowed($obj, $property);
    }
}
