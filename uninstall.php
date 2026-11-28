<?php
/**
 * CookiePilot Uninstall
 *
 * Fired when the plugin is uninstalled.
 * Cleans up all plugin data from the database.
 *
 * @package CookiePilot
 * @since 1.0.0
 */

// If uninstall not called from WordPress, exit.
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

/**
 * Remove all plugin options from the database.
 */
function cookiepilot_uninstall_cleanup() {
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

// Run cleanup
cookiepilot_uninstall_cleanup();
