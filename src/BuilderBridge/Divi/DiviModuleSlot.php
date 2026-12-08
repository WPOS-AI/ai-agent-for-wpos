<?php
/**
 * Parent of the pre-declared Divi 4 module slot classes (Stubs/DiviModuleSlotNNN).
 *
 * A slot class is a distinct class (Divi keeps per-class module state), but
 * it has no widget of its own: DiviModuleRegistry binds it to a widget's
 * shortcode slug through DiviModuleSlots before instantiating it. When Divi
 * instantiates the class itself with no args (partial-mode AJAX), the slug is
 * read from that binding, as the old per-widget WPC_SLUG constant was.
 *
 * Extends ET_Builder_Module (through WposDiviModule): load only when Divi is.
 */

namespace WPOS\BuilderBridge\Divi;

defined('ABSPATH') || exit;

abstract class DiviModuleSlot extends WposDiviModule
{
    public function __construct(array $args = [])
    {
        if (empty($args['slug'])) {
            $slug = DiviModuleSlots::slugFor(static::class);
            if ($slug !== null) {
                $args['slug'] = $slug;
            }
        }
        parent::__construct($args);
    }
}
