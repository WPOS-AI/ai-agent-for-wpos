<?php
/**
 * The Twig environment widget templates render in.
 *
 * It differs from Twig\Environment in exactly one respect: the runtime that
 * performs automatic HTML escaping. See HtmlEscaperRuntime for why, and
 * TwigEngine::createEnvironment() for the rest of the configuration.
 *
 * @package WPOS
 */

namespace WPOS\Template;

defined('ABSPATH') || exit;

use Twig\Environment;
use Twig\Runtime\EscaperRuntime;

class TwigEnvironment extends Environment {

    private ?HtmlEscaperRuntime $escaper = null;

    /**
     * Compiled templates fetch the escaper here (`$this->env->getRuntime(...)`),
     * so this is the one place that decides what escapes.
     *
     * @param string $class
     * @return object
     */
    public function getRuntime(string $class) {
        if ($class === EscaperRuntime::class) {
            return $this->escaper ??= new HtmlEscaperRuntime(parent::getRuntime($class));
        }

        return parent::getRuntime($class);
    }
}
