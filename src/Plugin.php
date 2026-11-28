<?php
/**
 * CookiePilot Main CookiePilot Class
 *
 * @package CookiePilot
 */

namespace CookiePilot\WordPress;

class Plugin {
    private $admin;
    private $frontend;

    /**
     * Initialize the plugin
     */
    public function init() {
        // Self-healing migration: move legacy secret options off autoload.
        Settings::maybe_migrate_autoload();

        // Initialize admin (always create instance for REST API routes)
        $this->admin = new Admin();
        $this->admin->init();

        // Initialize frontend
        $this->frontend = new Frontend();
        $this->frontend->init();

        // Pass the visitor's consent to PixelYourSite (no-op without it)
        $pixelyoursite = new PixelYourSite();
        $pixelyoursite->init();

        // Pass the visitor's consent to WP Consent API (Site Kit, WooCommerce...)
        $wp_consent_api = new WpConsentApi();
        $wp_consent_api->init();

        // One-time WordPress.org review request (admins only, after 14 days)
        $review_notice = new ReviewNotice();
        $review_notice->init();

        // Add settings link to plugins page
        add_filter('plugin_action_links_' . Config::get('baseName'), [$this, 'add_settings_link']);
    }

    /**
     * Load the plugin text domain for PHP-side translations.
     */
    public static function loadTextDomain() {
        load_plugin_textdomain(
            'cookiepilot',
            false,
            dirname(Config::get('baseName')) . '/languages'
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
    public static function boot(): void
    {
        (new self())->init();
    }

    public static function activate(): void
    {
        // Create default options. Secrets (tokens, agency token) use autoload='no' so
        // they never end up in the alloptions cache served on every page load.
        add_option('cookiepilot_mode', '', '', 'no');
        add_option('cookiepilot_access_token', '', '', 'no');
        add_option('cookiepilot_refresh_token', '', '', 'no');
        add_option('cookiepilot_domain_id', '', '', 'no');
        add_option('cookiepilot_api_key', '', '', 'no');
        add_option('cookiepilot_agency_token', '', '', 'no');
    }

    public static function uninstall(): void
    {
        // List of all options used by the plugin
        $options = [
            'cookiepilot_mode',
            'cookiepilot_access_token',
            'cookiepilot_refresh_token',
            'cookiepilot_domain_id',
            'cookiepilot_api_key',
            'cookiepilot_agency_token',
            'cookiepilot_user_email',
            'cookiepilot_organization_id',
            'cookiepilot_organization_name',
            'cookiepilot_pending_verification_email',
            'cookiepilot_autoload_migrated',
            'cookiepilot_banner_active_since',
        ];

        // Delete each option
        foreach ($options as $option) {
            delete_option($option);
        }

        // For multisite, clean up options from all sites
        if (is_multisite()) {
            $sites = get_sites(['fields' => 'ids']);
            foreach ($sites as $site_id) {
                switch_to_blog($site_id);
                foreach ($options as $option) {
                    delete_option($option);
                }
                restore_current_blog();
            }
        }

        // Review-request state is stored per administrator (network-wide user meta)
        delete_metadata('user', 0, 'cookiepilot_review_notice', '', true);

        // Clean up any transients
        delete_transient('cookiepilot_config_cache');

        // Clear any scheduled events
        wp_clear_scheduled_hook('cookiepilot_daily_cleanup');
    }

    public static function printRequirementsNotice(): void
    {
        if (!current_user_can('activate_plugins')) {
            return;
        }
        echo '<div class="notice notice-error"><p>'
            . esc_html__('CookiePilot requires PHP 8.0 or newer and WordPress 6.0 or newer.', 'cookiepilot')
            . '</p></div>';
    }

    /**
     * Append the plugin's source parameters to a link that leaves WordPress for
     * cookiepilot.io or the CookiePilot dashboard, so sign-ups can be attributed
     * to the plugin. The parameters name the plugin only — never the site or user.
     *
     * @param string $url     Destination URL.
     * @param string $content Optional placement label (utm_content).
     * @return string
     */
    public static function trackedUrl($url, $content = '') {
        $args = [
            'utm_source' => 'wordpress-plugin',
            'utm_medium' => 'plugin',
        ];
        if ($content !== '') {
            $args['utm_content'] = $content;
        }
        return add_query_arg($args, $url);
    }
}
