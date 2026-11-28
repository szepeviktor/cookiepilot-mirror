<?php
/**
 * Plugin Name: CookiePilot
 * Description: GDPR-compliant cookie consent management with full customization and Google Consent Mode v2 support.
 * Version: 1.7.0
 * Author: CookiePilot
 * Author URI: https://cookiepilot.io
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: cookiepilot
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 8.0
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Plugin constants
define('COOKIEPILOT_VERSION', '1.7.0');
define('COOKIEPILOT_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('COOKIEPILOT_PLUGIN_URL', plugin_dir_url(__FILE__));
if (!defined('COOKIEPILOT_API_URL')) {
    define('COOKIEPILOT_API_URL', getenv('COOKIEPILOT_API_URL') ?: 'https://api.cookiepilot.io');
}
if (!defined('COOKIEPILOT_CDN_URL')) {
    define('COOKIEPILOT_CDN_URL', getenv('COOKIEPILOT_CDN_URL') ?: 'https://cdn.cookiepilot.io');
}
// Admin panel (web dashboard) URL — used for "open dashboard" links in the plugin UI.
if (!defined('COOKIEPILOT_PANEL_URL')) {
    define('COOKIEPILOT_PANEL_URL', getenv('COOKIEPILOT_PANEL_URL') ?: 'https://app.cookiepilot.io');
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
function cookiepilot_tracked_url($url, $content = '') {
    $args = [
        'utm_source' => 'wordpress-plugin',
        'utm_medium' => 'plugin',
    ];
    if ($content !== '') {
        $args['utm_content'] = $content;
    }
    return add_query_arg($args, $url);
}

// Load plugin classes
require_once COOKIEPILOT_PLUGIN_DIR . 'includes/class-cookiepilot.php';
require_once COOKIEPILOT_PLUGIN_DIR . 'includes/class-settings.php';
require_once COOKIEPILOT_PLUGIN_DIR . 'includes/class-woocommerce.php';
require_once COOKIEPILOT_PLUGIN_DIR . 'includes/class-consent.php';
require_once COOKIEPILOT_PLUGIN_DIR . 'includes/class-pixelyoursite.php';
require_once COOKIEPILOT_PLUGIN_DIR . 'includes/class-wp-consent-api.php';
require_once COOKIEPILOT_PLUGIN_DIR . 'includes/class-api-client.php';
require_once COOKIEPILOT_PLUGIN_DIR . 'includes/class-admin.php';
require_once COOKIEPILOT_PLUGIN_DIR . 'includes/class-frontend.php';
require_once COOKIEPILOT_PLUGIN_DIR . 'includes/class-review-notice.php';

// Initialize plugin
function cookiepilot_init() {
    $plugin = new CookiePilot();
    $plugin->init();
}
add_action('plugins_loaded', 'cookiepilot_init');

// Activation hook
register_activation_hook(__FILE__, 'cookiepilot_activate');
function cookiepilot_activate() {
    // Create default options. Secrets (tokens, agency token) use autoload='no' so
    // they never end up in the alloptions cache served on every page load.
    add_option('cookiepilot_mode', '', '', 'no');
    add_option('cookiepilot_access_token', '', '', 'no');
    add_option('cookiepilot_refresh_token', '', '', 'no');
    add_option('cookiepilot_domain_id', '', '', 'no');
    add_option('cookiepilot_api_key', '', '', 'no');
    add_option('cookiepilot_agency_token', '', '', 'no');
}

// Deactivation hook
register_deactivation_hook(__FILE__, 'cookiepilot_deactivate');
function cookiepilot_deactivate() {
    // Cleanup if needed
}

// Uninstall hook (in separate uninstall.php for security)
