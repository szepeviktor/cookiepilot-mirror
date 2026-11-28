<?php
/**
 * CookiePilot consent cookie reader
 *
 * The banner stores the visitor's decision as JSON in the cookiepilot_consent
 * cookie. Every server-side bridge (PixelYourSite, WP Consent API) reads it
 * through this class, so they cannot disagree about what the visitor chose.
 *
 * @package CookiePilot
 */

if (!defined('ABSPATH')) {
    exit;
}

class CookiePilot_Consent {
    /** Optional categories the banner asks about ("necessary" is always on). */
    const CATEGORIES = ['analytics', 'marketing', 'preferences'];

    /**
     * Name of the CookiePilot consent cookie (same default as the widget and
     * the Consent Mode stub).
     *
     * @return string
     */
    public static function cookie_name() {
        /**
         * Name of the cookie in which the CookiePilot banner stores the decision.
         * Change it only if you changed "Cookie name" in the banner settings.
         *
         * @param string $name Cookie name.
         */
        $name = (string) apply_filters('cookiepilot_consent_cookie_name', 'cookiepilot_consent');

        // Cookie-name characters only; the JS side escapes it for its RegExp.
        return preg_replace('/[^A-Za-z0-9_.\-]/', '', $name);
    }

    /**
     * Parse the CookiePilot cookie on this request. Called by many filters
     * per request, so the result is memoised per raw cookie value.
     *
     * @return array{decided:bool,consent:array{analytics:bool,marketing:bool,preferences:bool}}
     */
    private static function parse() {
        static $cache_raw = null;
        static $cache = null;

        $result = ['decided' => false, 'consent' => array_fill_keys(self::CATEGORIES, false)];
        // PHP turns "." in incoming cookie names into "_".
        $key = str_replace('.', '_', self::cookie_name());

        if ($key === '' || empty($_COOKIE[$key]) || !is_string($_COOKIE[$key])) {
            return $result;
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- decoded as JSON and reduced to booleans below.
        $raw = wp_unslash($_COOKIE[$key]);
        if ($cache !== null && $cache_raw === $raw) {
            return $cache;
        }

        $data = json_decode($raw, true);
        if (is_array($data)) {
            $result['decided'] = true;
            foreach (self::CATEGORIES as $category) {
                $result['consent'][$category] = !empty($data[$category]);
            }
        }

        $cache_raw = $raw;
        $cache = $result;

        return $result;
    }

    /**
     * The visitor's decision from the CookiePilot cookie on this request.
     * Without a (readable) cookie every category is false.
     *
     * @return array{analytics:bool,marketing:bool,preferences:bool}
     */
    public static function get() {
        return self::parse()['consent'];
    }

    /**
     * Has the visitor made a decision (readable CookiePilot cookie)?
     *
     * @return bool
     */
    public static function has_decision() {
        return self::parse()['decided'];
    }

    /**
     * Has the visitor accepted the given category?
     *
     * @param string $category analytics|marketing|preferences
     * @return bool
     */
    public static function has($category) {
        $consent = self::get();
        return !empty($consent[$category]);
    }
}
