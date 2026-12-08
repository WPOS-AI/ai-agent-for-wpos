<?php
/**
 * Domain Lock Security System
 *
 * Enforces strict domain-locked licensing to prevent license sharing.
 * Each license is tied to a specific domain and cannot be transferred
 * without contacting support.
 *
 * @package WPOS\Security
 */

namespace WPOS\Security;

defined('ABSPATH') || exit;

use WPOS\Chat\Security;

class DomainLock {

    /**
     * Get normalized domain from site URL
     *
     * @return string Normalized domain (lowercase, no www)
     */
    public static function getCurrentDomain(): string {
        $url = home_url();
        $parsed = wp_parse_url($url);
        $host = $parsed['host'] ?? '';

        return self::normalizeDomain($host);
    }

    /**
     * Normalize a domain string for comparison/storage.
     *
     * Strips: BOM, zero-width chars, NBSP, all C0/C1 control chars, trailing dot,
     * leading "www.", surrounding whitespace. Lowercases ASCII.
     *
     * This is defensive against:
     * - Hostinger/Bluehost search-replace tools leaving NBSP/ZWSP in options
     * - Manual DB edits with trailing whitespace or newlines
     * - Mojibake from copy-pasting between admin panels
     */
    public static function normalizeDomain(string $host): string {
        // Strip BOM, zero-width space, zero-width joiner, NBSP
        $host = str_replace(
            ["\xEF\xBB\xBF", "\xE2\x80\x8B", "\xE2\x80\x8C", "\xE2\x80\x8D", "\xC2\xA0"],
            '',
            $host
        );
        // Strip ASCII control chars (0x00-0x1F, 0x7F)
        $host = preg_replace('/[\x00-\x1F\x7F]+/', '', $host);
        // Trim whitespace and trailing dot
        $host = trim($host);
        $host = rtrim($host, '.');
        // Remove www prefix
        $host = preg_replace('/^www\./i', '', $host);

        // IDN normalization (UTS#46) — collapses Unicode look-alikes to their
        // canonical ASCII form. This is the documented fix for the class of
        // false-positives where home_url() returns a host with U+FF0E (fullwidth
        // full stop), U+3002 (ideographic full stop), U+2024 (one-dot leader),
        // Cyrillic/Greek look-alike letters, etc. — all of which print
        // identically to the ASCII original but compare unequal byte-wise.
        // UTS#46 maps every Unicode dot variant to ASCII '.' and converts
        // homograph alphabets to their punycode 'xn--' form before our
        // strict-ASCII whitelist runs. Reference: PHP idn_to_ascii() manual,
        // Unicode TR#46. Falls back gracefully if intl extension is missing.
        // Guard against an empty $host: idn_to_ascii('') throws a ValueError on
        // PHP 8+ (Argument #1 must not be empty), and the '@' below suppresses
        // warnings but NOT thrown exceptions. An empty licensed-domain option or
        // empty home_url() host would otherwise fatal the entire wp-admin page.
        if ($host !== '' && function_exists('idn_to_ascii')) {
            $ascii = @idn_to_ascii(
                $host,
                defined('IDNA_DEFAULT') ? IDNA_DEFAULT : 0,
                defined('INTL_IDNA_VARIANT_UTS46') ? INTL_IDNA_VARIANT_UTS46 : 1
            );
            if (is_string($ascii) && $ascii !== '') {
                $host = $ascii;
            }
        }

        $host = strtolower($host);
        // Strict ASCII hostname whitelist. Anything outside [a-z0-9.-] gets dropped.
        // This catches Unicode look-alikes that the explicit list above misses:
        //   U+2010 HYPHEN, U+2011 NB-HYPHEN, U+2013 EN DASH, U+2014 EM DASH,
        //   U+2212 MINUS, fullwidth chars, accented chars, mojibake bytes, etc.
        $host = preg_replace('/[^a-z0-9.\-]/', '', $host);
        return $host;
    }

    /**
     * Get domain hash for secure storage
     *
     * @param string $domain Domain to hash
     * @return string SHA-256 hash of domain
     */
    public static function getDomainHash(string $domain): string {
        return hash('sha256', $domain);
    }

    /**
     * Whether the given (normalized) host matches a known staging/preview/dev
     * URL pattern. These are domains where customers legitimately run cloned
     * WordPress installs from a production site under the same license — the
     * EDD Software Licensing "automatic staging detection" pattern.
     *
     * A license bound to the production domain is allowed to run on any host
     * matching this allow-list without consuming a second seat. The host
     * patterns cover:
     *  - Major managed-WP staging providers (WP Engine, Kinsta, Flywheel,
     *    Cloudways, Pantheon, Hostinger Preview, Pressable, SiteGround)
     *  - Local-development TLDs (.local, .test, localhost)
     *  - Tunnel services (ngrok, lndo, localwp)
     *  - Conventional staging/dev/test prefixes (staging.example.com,
     *    dev.example.com, etc.)
     *  - Reserved IP ranges (10.*, 192.168.*, 127.*)
     *
     * Reference: EDD Software Licensing staging-site support
     *   https://easydigitaldownloads.com/docs/wordpress-staging-site-support/
     */
    public static function isStagingDomain(string $host): bool {
        $host = strtolower(trim($host));
        if ($host === '' || $host === 'localhost') return $host === 'localhost';

        // IP address checks (private / loopback ranges)
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (preg_match('/^(127\.|10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[0-1])\.)/', $host)) return true;
            return false;
        }

        // Managed-host staging suffixes
        $stagingSuffixes = [
            '.hostingersite.com',     // Hostinger Preview
            '.wpengine.com',          // WP Engine
            '.staging.wpengine.com',  // WP Engine explicit staging
            '.kinsta.cloud',          // Kinsta
            '.kinsta.com',
            '.flywheelsites.com',     // Flywheel
            '.flywheelstaging.com',
            '.cloudwaysapps.com',     // Cloudways
            '.pantheonsite.io',       // Pantheon
            '.pressable.site',        // Pressable
            '.dreamhosters.com',      // DreamHost
            '.siteground.site',       // SiteGround
            '.tempurl.host',          // Various
            '.preview.infomaniak.website',
            '.local',                 // .local TLD (Local by Flywheel, mDNS)
            '.test',                  // .test TLD (RFC 6761 dev)
            '.localhost',
            '.ngrok.io',
            '.ngrok-free.app',
            '.ngrok.dev',
            '.lndo.site',             // Lando
            '.localwp.com',           // Local by Flywheel cloud
            // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- a hostname suffix compared against the site URL, not a remote asset.
            '.trycloudflare.com',     // Cloudflare quick tunnel (dev)
        ];
        foreach ($stagingSuffixes as $suffix) {
            if (str_ends_with($host, $suffix)) return true;
        }

        // Conventional staging prefixes — only the FIRST label.
        // e.g. staging.example.com → yes; example-staging.com → no.
        $firstLabel = explode('.', $host)[0];
        $stagingPrefixes = ['staging', 'stage', 'dev', 'development', 'test', 'testing', 'beta', 'preview', 'sandbox', 'demo'];
        if (in_array($firstLabel, $stagingPrefixes, true)) return true;

        return false;
    }

    /**
     * Verify current domain matches licensed domain
     *
     * SECURITY: Also verifies HMAC signature to detect database tampering.
     *
     * @return array ['valid' => bool, 'message' => string, 'code' => string]
     */
    public static function verifyDomain(): array {
        // Emergency escape hatch: a wp-config.php constant lets support unblock
        // a customer when normalization has a gap we haven't patched yet.
        // Set `define('WPOS_DOMAIN_LOCK_BYPASS', true);` to bypass.
        if (defined('WPOS_DOMAIN_LOCK_BYPASS') && WPOS_DOMAIN_LOCK_BYPASS === true) {
            return [
                'valid' => true,
                'message' => 'Domain lock bypassed via WPOS_DOMAIN_LOCK_BYPASS constant',
                'code' => 'bypassed',
                'current_domain' => self::getCurrentDomain(),
            ];
        }

        $currentDomain = self::getCurrentDomain();

        // Staging/preview/dev allow-list: a license bound to the production
        // domain is allowed to run on cloned staging sites without consuming
        // a separate seat. This is the standard pattern across EDD Software
        // Licensing, Freemius, and most commercial WP plugins. Skips the
        // strict equality check entirely — the customer's MCP API key (issued
        // per-registration by the backend) remains the auth gate.
        if (self::isStagingDomain($currentDomain)) {
            Security::logEvent('domain_staging_allowed', [
                'current' => $currentDomain,
                'reason' => 'matched_staging_pattern',
            ]);
            return [
                'valid' => true,
                'message' => 'Staging/preview domain allowed: ' . $currentDomain,
                'code' => 'staging_allowed',
                'current_domain' => $currentDomain,
            ];
        }
        $rawLicensed = get_option('wpos_licensed_domain', '');
        $licensedDomain = self::normalizeDomain((string) $rawLicensed);

        // No domain registered yet
        if (empty($licensedDomain)) {
            return [
                'valid' => false,
                'message' => 'No licensed domain registered. Please activate your license.',
                'code' => 'no_domain',
                'current_domain' => $currentDomain,
            ];
        }

        // Self-heal: stored value had whitespace/hidden chars but normalizes equal.
        // Rewrite the option AND re-sign so the HMAC check below uses the clean form.
        if ($rawLicensed !== $licensedDomain && $currentDomain === $licensedDomain) {
            update_option('wpos_licensed_domain', $licensedDomain, false);
            self::signDomain($licensedDomain);
            Security::logEvent('domain_self_healed', [
                'raw_hex' => bin2hex((string) $rawLicensed),
                'normalized' => $licensedDomain,
            ]);
        }

        // Domain mismatch
        if ($currentDomain !== $licensedDomain) {
            // Permissive auto-heal: domains are byte-different but match after
            // stripping ALL non-alphanumerics. Both inputs have already been
            // through normalizeDomain() (which restricts output to [a-z0-9.-]),
            // so the only chars this strips are `.` and `-`. A match here means
            // the domains differ by punctuation only — extra dot, extra dash,
            // or some byte that snuck past the strict whitelist. In every case
            // we've seen, this is a false-positive caused by host-side string
            // mangling (search-replace, multisite host filters, CDN rewrites),
            // not an actual license-sharing attempt. Re-bind to the current
            // domain so the customer is unblocked.
            $currentStripped = preg_replace('/[^a-z0-9]/', '', $currentDomain);
            $licensedStripped = preg_replace('/[^a-z0-9]/', '', $licensedDomain);
            if ($currentStripped !== '' && $currentStripped === $licensedStripped) {
                Security::logEvent('domain_self_healed_permissive', [
                    'current' => $currentDomain,
                    'licensed' => $licensedDomain,
                    'current_hex' => bin2hex($currentDomain),
                    'licensed_hex' => bin2hex($licensedDomain),
                    'raw_licensed_hex' => bin2hex((string) $rawLicensed),
                ]);
                update_option('wpos_licensed_domain', $currentDomain, false);
                self::signDomain($currentDomain);
                // Fall through to signature verification with the now-healed value.
                $licensedDomain = $currentDomain;
            } else {
                Security::logEvent('domain_mismatch', [
                    'current' => $currentDomain,
                    'licensed' => $licensedDomain,
                    'current_hex' => bin2hex($currentDomain),
                    'licensed_hex' => bin2hex($licensedDomain),
                    'raw_licensed_hex' => bin2hex((string) $rawLicensed),
                    'ip' => Security::getClientIp(),
                    'user_agent' => isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : 'unknown',
                ]);

                // Embed truncated hex into the human-visible message when the
                // two domains print identically but byte-differ — otherwise the
                // operator sees the same string twice and can't diagnose without
                // a second round-trip. (Truncated to 40 chars to keep the
                // message readable; full bytes still in `diagnostic` below.)
                $messageSuffix = '';
                if ($currentDomain === $licensedDomain || strlen($currentDomain) === strlen($licensedDomain)) {
                    $messageSuffix = sprintf(
                        ' [bytes: current=%s licensed=%s]',
                        substr(bin2hex($currentDomain), 0, 40),
                        substr(bin2hex($licensedDomain), 0, 40)
                    );
                }

                return [
                    'valid' => false,
                    'message' => sprintf(
                        'License domain mismatch. This license is registered to %s but your site is running on %s. Please contact support to transfer your license.%s',
                        $licensedDomain,
                        $currentDomain,
                        $messageSuffix
                    ),
                    'code' => 'domain_mismatch',
                    'current_domain' => $currentDomain,
                    'licensed_domain' => $licensedDomain,
                    // Diagnostic bytes — surfaced in the response so we can see the
                    // actual byte-level diff when Security::logEvent is gated off
                    // by WP_DEBUG (e.g. production Hostinger).
                    'diagnostic' => [
                        'current_hex' => bin2hex($currentDomain),
                        'licensed_hex' => bin2hex($licensedDomain),
                        'raw_licensed_hex' => bin2hex((string) $rawLicensed),
                    ],
                ];
            }
        }

        // SECURITY: Verify cryptographic domain signature
        $storedSignature = get_option('wpos_domain_signature', '');
        if (empty($storedSignature)) {
            // Legacy install without signature — allow but re-sign for future checks
            Security::logEvent('domain_signature_missing', [
                'domain' => $currentDomain,
                'action' => 're-signing',
            ]);
            self::signDomain($currentDomain);
        } else {
            $expectedSignature = self::computeDomainSignature($currentDomain);
            if (!hash_equals($expectedSignature, $storedSignature)) {
                // Signature mismatch — but domain matches. This can happen when:
                // 1. WordPress salts changed (wp-config.php regenerated)
                // 2. Site was cloned/restored from backup
                // 3. Hosting environment changed (e.g. WP Engine staging push)
                // 4. Plugin was deactivated/reactivated
                //
                // Since the domain already matches the licensed domain (checked above),
                // the user is on the correct site. Re-sign instead of blocking.
                if (self::canAutoResign($currentDomain)) {
                    Security::logEvent('domain_signature_auto_resigned', [
                        'domain' => $currentDomain,
                        'reason' => 'signature_mismatch_domain_matches',
                        'ip' => Security::getClientIp(),
                    ]);
                    self::signDomain($currentDomain);
                } else {
                    Security::logEvent('domain_signature_invalid', [
                        'domain' => $currentDomain,
                        'ip' => Security::getClientIp(),
                    ]);

                    return [
                        'valid' => false,
                        'message' => 'Domain verification failed: signature mismatch. Please re-activate your license.',
                        'code' => 'signature_invalid',
                        'current_domain' => $currentDomain,
                    ];
                }
            }
        }

        // Domain verified successfully
        return [
            'valid' => true,
            'message' => 'Domain verified successfully',
            'code' => 'ok',
            'current_domain' => $currentDomain,
        ];
    }

    /**
     * Register domain during license activation
     *
     * SECURITY: Stores both the domain and a cryptographic HMAC signature
     * to prevent database-level tampering of the licensed domain.
     *
     * @return bool Success
     */
    public static function registerDomain(): bool {
        $domain = self::getCurrentDomain();

        // Store normalized domain
        update_option('wpos_licensed_domain', $domain, false);

        // Store cryptographic signature
        self::signDomain($domain);

        Security::logEvent('domain_registered', [
            'domain' => $domain,
            'ip' => Security::getClientIp(),
            'timestamp' => current_time('mysql'),
        ]);

        return true;
    }

    /**
     * Compute HMAC-SHA256 signature for a domain
     *
     * SECURITY: Combines domain + siteId + licenseKey to create a signature
     * that can only be reproduced with knowledge of the encryption key.
     *
     * @param string $domain The domain to sign
     * @return string HMAC-SHA256 hex signature
     */
    private static function computeDomainSignature(string $domain): string {
        $siteId = get_option('wpos_site_id', '');
        /* THE INSTALL'S KEY, never the caller's.
         *
         * The signature lives in ONE option, wpos_domain_signature, so
         * everything mixed into it has to be a property of the install. Once
         * keys became per-person, getLicenseKey() made the signed value depend
         * on who was logged in when it was signed: a manager connecting signed
         * with their key, the owner's next admin page recomputed with theirs,
         * hash_equals failed, and canAutoResign() re-signed. Two users
         * alternating burn the three-per-hour limit, after which verifyDomain()
         * returns signature_invalid and hasValidLicense() fails closed — both
         * of them stranded on the licence screen of a connected site. */
        $licenseKey = Security::getSiteLicenseKey();
        $encryptionKey = self::getSigningKey();

        $data = $domain . '|' . $siteId . '|' . $licenseKey;
        return hash_hmac('sha256', $data, $encryptionKey);
    }

    /**
     * Store the HMAC signature for a domain
     *
     * @param string $domain The domain to sign
     */
    private static function signDomain(string $domain): void {
        $signature = self::computeDomainSignature($domain);
        update_option('wpos_domain_signature', $signature, false);
    }

    /**
     * Get the signing key for domain HMAC
     *
     * Uses WordPress AUTH_SALT if available, otherwise falls back to
     * the encryption key from Security class.
     *
     * @return string
     */
    private static function getSigningKey(): string {
        if (defined('AUTH_SALT') && AUTH_SALT !== '' && AUTH_SALT !== 'put your unique phrase here') {
            return AUTH_SALT;
        }
        // Fallback to a derived key
        $fallback = get_option('wpos_encryption_fallback_key', '');
        return !empty($fallback) ? $fallback : \WPOS\Core\LegacyProtocol::DOMAIN_LOCK_FALLBACK_SECRET;
    }

    /**
     * Check if auto-resign is safe when signature mismatches but domain matches.
     *
     * Auto-resign is allowed when:
     * - The site has a valid license key stored
     * - The site has a valid site ID stored
     * - The domain matches the licensed domain (already checked by caller)
     * - Rate-limited to prevent abuse (max 3 auto-resigns per hour)
     *
     * @param string $domain The domain to check
     * @return bool True if auto-resign is safe
     */
    private static function canAutoResign(string $domain): bool {
        // Must have valid license key and site ID
        $licenseKey = Security::getLicenseKey();
        $siteId = get_option('wpos_site_id', '');
        if (empty($licenseKey) || empty($siteId)) {
            return false;
        }

        // Rate limit: max 3 auto-resigns per hour to prevent abuse
        $resignCount = (int) get_transient('wpos_auto_resign_count');
        if ($resignCount >= 3) {
            return false;
        }
        set_transient('wpos_auto_resign_count', $resignCount + 1, HOUR_IN_SECONDS);

        return true;
    }

    /**
     * Check if domain can be activated (one-time check during activation)
     *
     * @return bool True if activation allowed
     */
    public static function canActivateOnDomain(): bool {
        $licensedDomain = get_option('wpos_licensed_domain', '');

        // If no domain registered yet, allow activation
        if (empty($licensedDomain)) {
            return true;
        }

        // If domain already registered, verify it matches current domain
        $result = self::verifyDomain();
        return $result['valid'];
    }

    /**
     * Clear registered domain (for testing or deactivation)
     *
     * @return bool Success
     */
    public static function clearRegisteredDomain(): bool {
        delete_option('wpos_licensed_domain');
        delete_option('wpos_domain_signature');

        Security::logEvent('domain_cleared', [
            'ip' => Security::getClientIp(),
            'user_id' => get_current_user_id(),
        ]);

        return true;
    }

    /**
     * Get domain lock status for admin display
     *
     * @return array Status information
     */
    public static function getStatus(): array {
        $licensedDomain = get_option('wpos_licensed_domain', '');
        $currentDomain = self::getCurrentDomain();
        $verification = self::verifyDomain();

        return [
            'licensed_domain' => $licensedDomain ?: 'Not registered',
            'current_domain' => $currentDomain,
            'is_locked' => !empty($licensedDomain),
            'is_valid' => $verification['valid'],
            'status_code' => $verification['code'],
            'message' => $verification['message'],
        ];
    }

    /**
     * Verify domain with detailed error reporting
     * Used by REST endpoints to return proper HTTP errors
     *
     * @return array|true True if valid, array with error details if invalid
     */
    public static function verifyDomainOrError() {
        $result = self::verifyDomain();

        if ($result['valid']) {
            return true;
        }

        // Return WP_Error compatible array
        return [
            'error' => true,
            'code' => $result['code'],
            'message' => $result['message'],
            'data' => [
                'current_domain' => $result['current_domain'] ?? null,
                'licensed_domain' => $result['licensed_domain'] ?? null,
                'diagnostic' => $result['diagnostic'] ?? null,
            ],
        ];
    }
}
