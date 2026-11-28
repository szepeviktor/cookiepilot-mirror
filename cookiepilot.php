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

declare(strict_types=1);

namespace CookiePilot\WordPress;

// Prevent direct execution.
if (!defined('ABSPATH')) {
    exit;
}

if (wp_installing()) {
    return;
}

// Allow a site-wide autoloader before loading the bundled autoloader.
if (!class_exists(Config::class) && is_file(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

if (Config::isInitialized()) {
    add_action('admin_notices', static function (): void {
        error_log('CookiePilot double activation. Please remove all but one copies. ' . __FILE__);
        if (!current_user_can('activate_plugins')) {
            return;
        }
        printf(
            '<div class="notice notice-warning"><p>%s<br><code>%s</code></p></div>',
            esc_html__('CookiePilot already installed! Please deactivate all but one copies.', 'cookiepilot'),
            esc_html(__FILE__)
        );
    }, 0, 0);
    return;
}

Config::init([
    'version' => '1.7.0',
    'filePath' => __FILE__,
    'baseName' => plugin_basename(__FILE__),
    'slug' => 'cookiepilot',
    'apiUrl' => defined('COOKIEPILOT_API_URL') ? \COOKIEPILOT_API_URL : (getenv('COOKIEPILOT_API_URL') ?: 'https://api.cookiepilot.io'),
    'cdnUrl' => defined('COOKIEPILOT_CDN_URL') ? \COOKIEPILOT_CDN_URL : (getenv('COOKIEPILOT_CDN_URL') ?: 'https://cdn.cookiepilot.io'),
    'panelUrl' => defined('COOKIEPILOT_PANEL_URL') ? \COOKIEPILOT_PANEL_URL : (getenv('COOKIEPILOT_PANEL_URL') ?: 'https://app.cookiepilot.io'),
]);

add_action('init', [Plugin::class, 'loadTextDomain'], 10, 0);

if ((new Requirements())->php('8.0')->wp('6.0')->met()) {
    register_activation_hook(__FILE__, [Plugin::class, 'activate']);
    register_uninstall_hook(__FILE__, [Plugin::class, 'uninstall']);
    add_action('plugins_loaded', [Plugin::class, 'boot'], 10, 0);
} else {
    unset($_GET['activate']);
    add_action('admin_notices', [Plugin::class, 'printRequirementsNotice'], 0, 0);
    require_once \ABSPATH . 'wp-admin/includes/plugin.php';
    deactivate_plugins([Config::get('baseName')], true);
}
