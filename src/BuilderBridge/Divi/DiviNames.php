<?php
/**
 * How a widget is named in Divi content, without Divi loaded.
 *
 * WposDiviModule extends ET_Builder_Module, so nothing that may run on a
 * site without Divi can load it just to ask how a widget is spelled. This
 * class is that answer for both: the module's widgetNameToSafeName() and
 * WidgetUsage (which must find Divi placements before a widget is renamed).
 *
 * @package WPOS
 */

namespace WPOS\BuilderBridge\Divi;

defined('ABSPATH') || exit;

final class DiviNames
{
    /**
     * The safe name a widget's Divi module and block are minted from; see
     * WposDiviModule::widgetNameToSafeName() for why a leading `wpc_` goes.
     */
    public static function safeName(string $name): string
    {
        $safeName = \preg_replace('/[^a-z0-9_]/', '_', \strtolower($name));
        $safeName = \preg_replace('/_+/', '_', $safeName);
        $safeName = \trim($safeName, '_');
        if ($safeName === '') {
            return '';
        }
        if (\strncmp($safeName, 'wpc_', 4) === 0) {
            $safeName = \substr($safeName, 4);
        }
        return $safeName;
    }

    /** Divi 4 shortcode tag: `et_pb_wpc_<safeName>`; '' for a name with no safe form. */
    public static function shortcodeTag(string $name): string
    {
        $safeName = self::safeName($name);
        return $safeName === '' ? '' : 'et_pb_wpc_' . $safeName;
    }

    /** Divi 5 block name: `divi/wpc-<safe-name>` (DiviModuleRegistry::registerDivi5Blocks()). */
    public static function blockName(string $name): string
    {
        $safeName = self::safeName($name);
        return $safeName === '' ? '' : 'divi/wpc-' . \str_replace('_', '-', $safeName);
    }
}
