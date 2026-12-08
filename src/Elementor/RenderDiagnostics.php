<?php
/**
 * Who a render-time fault is reported to, and how often.
 *
 * Two places tell a page that one of its widgets produced nothing —
 * `WidgetBase::renderError()` for a widget that failed while rendering, and
 * `MissingWidgetNotice` for one this install could not build at all. Both face
 * the same two questions, and both used to answer them badly.
 *
 * WHO. An HTML comment is invisible on screen and entirely visible in
 * view-source. A visitor who opens it has no use for the plugin's name, a
 * widget slug and the value of a database column, and every person who does
 * have a use for them is either signed in with edit rights or running with
 * debug on.
 *
 * HOW OFTEN. These faults do not clear themselves: a widget the migration did
 * not bring across stays missing until somebody notices. Logging on every
 * render therefore writes a line per page view, indefinitely, all describing
 * one fault — the log stops being a signal and becomes the thing filling the
 * disk. Once an hour per fault says the same thing and keeps saying it.
 *
 * @package WPOS
 */

namespace WPOS\Elementor;

if (!defined('ABSPATH')) {
    exit;
}

class RenderDiagnostics {

    /** How long one fault stays quiet after it has been logged. */
    private const LOG_EVERY = HOUR_IN_SECONDS;

    /** Faults already logged in THIS request, so a page holding one broken
     *  widget ten times writes one line rather than ten — the transient below
     *  is not re-read between them. */
    private static array $loggedThisRequest = [];

    /**
     * True when the person looking at this page is someone who can act on it.
     *
     * `edit_posts` rather than `manage_options`: an editor who finds a page
     * rendering nothing is exactly who goes looking in the source for why.
     */
    public static function operatorIsLooking(): bool {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            return true;
        }

        return function_exists('current_user_can') && current_user_can('edit_posts');
    }

    /**
     * True at most once an hour for a given fault.
     *
     * @param string $key names the fault, not the page — the same missing
     *                    widget on forty pages is one thing wrong.
     */
    public static function shouldLog(string $key): bool {
        if (isset(self::$loggedThisRequest[$key])) {
            return false;
        }
        self::$loggedThisRequest[$key] = true;

        /* A site with no persistent object cache stores this as a row; one
           write an hour per fault is the point of the exercise. */
        $transient = 'wpc_ewb_rdiag_' . md5($key);

        if (get_transient($transient)) {
            return false;
        }

        set_transient($transient, 1, self::LOG_EVERY);

        return true;
    }
}
