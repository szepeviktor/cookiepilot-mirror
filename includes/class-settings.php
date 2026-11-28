<?php
/**
 * CookiePilot Settings Handler
 *
 * @package CookiePilot
 */

if (!defined('ABSPATH')) {
    exit;
}

class CookiePilot_Settings {
    const OPTION_PREFIX = 'cookiepilot_';

    /**
     * Keys that hold secrets or per-session state. They are stored with
     * autoload='no' so WordPress never loads them into the alloptions cache
     * that is read on every front-end request.
     *
     * @var string[]
     */
    const PRIVATE_KEYS = [
        'mode',
        'access_token',
        'refresh_token',
        'domain_id',
        'api_key',
        'agency_token',
        'pending_verification_email',
    ];

    /**
     * Get option value
     *
     * @param string $key Option key (without prefix)
     * @param mixed $default Default value
     * @return mixed
     */
    public static function get($key, $default = '') {
        return get_option(self::OPTION_PREFIX . $key, $default);
    }

    /**
     * Set option value
     *
     * @param string $key Option key (without prefix)
     * @param mixed $value Value to store
     * @return bool
     */
    public static function set($key, $value) {
        // Secrets are written non-autoloaded; update_option also flips autoload
        // on any pre-existing (legacy autoload='yes') row, so this self-heals.
        if (in_array($key, self::PRIVATE_KEYS, true)) {
            return update_option(self::OPTION_PREFIX . $key, $value, false);
        }
        return update_option(self::OPTION_PREFIX . $key, $value);
    }

    /**
     * One-time migration: flip legacy secret options to autoload='no'.
     *
     * Installs created before this change stored tokens with autoload='yes'.
     * Re-saving each existing secret through set() rewrites it non-autoloaded.
     * Guarded by a flag option so it runs only once.
     */
    public static function maybe_migrate_autoload() {
        if (get_option(self::OPTION_PREFIX . 'autoload_migrated')) {
            return;
        }
        foreach (self::PRIVATE_KEYS as $key) {
            $name = self::OPTION_PREFIX . $key;
            if (get_option($name, null) === null) {
                continue;
            }
            // WP 6.6+: flip autoload directly. update_option() short-circuits when
            // the value is unchanged (e.g. empty token rows) and would leave the
            // legacy autoload flag in place, so prefer the dedicated helper.
            if (function_exists('wp_set_option_autoload')) {
                wp_set_option_autoload($name, false);
            } else {
                self::set($key, get_option($name));
            }
        }
        add_option(self::OPTION_PREFIX . 'autoload_migrated', '1', '', 'no');
    }

    /**
     * Delete option
     *
     * @param string $key Option key (without prefix)
     * @return bool
     */
    public static function delete($key) {
        return delete_option(self::OPTION_PREFIX . $key);
    }

    /**
     * Check if user is logged in to CookiePilot
     *
     * @return bool
     */
    public static function is_logged_in() {
        $access_token = self::get('access_token');
        return !empty($access_token);
    }

    /**
     * Check if using agency mode
     *
     * @return bool
     */
    public static function is_agency_mode() {
        return self::get('mode') === 'agency';
    }

    /**
     * Check if domain is configured
     *
     * @return bool
     */
    public static function has_domain() {
        $api_key = self::get('api_key');
        return !empty($api_key);
    }

    /**
     * Get current mode
     *
     * @return string 'normal', 'agency', or ''
     */
    public static function get_mode() {
        return self::get('mode', '');
    }

    /**
     * Clear all settings (logout)
     */
    public static function clear_all() {
        self::delete('mode');
        self::delete('access_token');
        self::delete('refresh_token');
        self::delete('domain_id');
        self::delete('api_key');
        self::delete('agency_token');
        self::delete('user_email');
        self::delete('organization_name');
        self::delete('pending_verification_email');
    }

    /**
     * Get site hostname
     *
     * @return string
     */
    public static function get_site_hostname() {
        $url = get_site_url();
        $parsed = wp_parse_url($url);
        return isset($parsed['host']) ? $parsed['host'] : '';
    }

    /**
     * Get all settings for REST API
     *
     * @return array
     */
    public static function get_all_for_api() {
        return [
            'mode' => self::get('mode'),
            'isLoggedIn' => self::is_logged_in(),
            'hasDomain' => self::has_domain(),
            'domainId' => self::get('domain_id'),
            'apiKey' => self::get('api_key'),
            'userEmail' => self::get('user_email'),
            'organizationName' => self::get('organization_name'),
            'siteHostname' => self::get_site_hostname(),
            'pendingVerificationEmail' => self::get('pending_verification_email'),
        ];
    }
}
