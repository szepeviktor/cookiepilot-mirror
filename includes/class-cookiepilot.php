<?php
/**
 * CookiePilot Main Plugin Class
 *
 * @package CookiePilot
 */

if (!defined('ABSPATH')) {
    exit;
}

class CookiePilot {
    private $admin;
    private $frontend;

    /**
     * Initialize the plugin
     */
    public function init() {
        // Load PHP translations (admin menu, plugin action links, etc.).
        // JS/React strings are handled separately via wp_set_script_translations.
        add_action('init', [$this, 'load_textdomain']);

        // Self-healing migration: move legacy secret options off autoload.
        CookiePilot_Settings::maybe_migrate_autoload();

        // Initialize admin (always create instance for REST API routes)
        $this->admin = new CookiePilot_Admin();
        $this->admin->init();

        // Initialize frontend
        $this->frontend = new CookiePilot_Frontend();
        $this->frontend->init();

        // Pass the visitor's consent to PixelYourSite (no-op without it)
        $pixelyoursite = new CookiePilot_PixelYourSite();
        $pixelyoursite->init();

        // Pass the visitor's consent to WP Consent API (Site Kit, WooCommerce...)
        $wp_consent_api = new CookiePilot_WP_Consent_API();
        $wp_consent_api->init();

        // One-time WordPress.org review request (admins only, after 14 days)
        $review_notice = new CookiePilot_Review_Notice();
        $review_notice->init();

        // Add settings link to plugins page
        add_filter('plugin_action_links_' . plugin_basename(COOKIEPILOT_PLUGIN_DIR . 'cookiepilot.php'), [$this, 'add_settings_link']);
    }

    /**
     * Load the plugin text domain for PHP-side translations.
     */
    public function load_textdomain() {
        load_plugin_textdomain(
            'cookiepilot',
            false,
            dirname(plugin_basename(COOKIEPILOT_PLUGIN_DIR . 'cookiepilot.php')) . '/languages'
        );
    }

    /**
     * Add settings link to plugins page
     *
     * @param array $links Existing links
     * @return array Modified links
     */
    public function add_settings_link($links) {
        $settings_link = '<a href="' . admin_url('admin.php?page=cookiepilot') . '">' . __('Settings', 'cookiepilot') . '</a>';
        array_unshift($links, $settings_link);
        return $links;
    }
}
