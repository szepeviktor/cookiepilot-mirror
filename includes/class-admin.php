<?php
/**
 * CookiePilot Admin Handler
 *
 * @package CookiePilot
 */

if (!defined('ABSPATH')) {
    exit;
}

class CookiePilot_Admin {
    private $api_client;

    public function __construct() {
        $this->api_client = new CookiePilot_API_Client();
    }

    /**
     * Initialize admin hooks
     */
    public function init() {
        // Admin-only hooks
        if (is_admin()) {
            add_action('admin_menu', [$this, 'add_admin_menu']);
            add_action('admin_enqueue_scripts', [$this, 'enqueue_scripts']);
            // Resolve the React app's JS translation file to a deterministic,
            // plugin-folder-independent filename (see filter_script_translation_file).
            add_filter('load_script_translation_file', [$this, 'filter_script_translation_file'], 10, 3);
        }

        // REST API routes - always register (needed for API calls from frontend)
        add_action('rest_api_init', [$this, 'register_rest_routes']);
    }

    /**
     * Add admin menu
     */
    public function add_admin_menu() {
        add_menu_page(
            __('CookiePilot', 'cookiepilot'),
            __('CookiePilot', 'cookiepilot'),
            'manage_options',
            'cookiepilot',
            [$this, 'render_admin_page'],
            'dashicons-shield',
            80
        );
    }

    /**
     * Enqueue admin scripts and styles
     *
     * @param string $hook Current admin page hook
     */
    public function enqueue_scripts($hook) {
        if ($hook !== 'toplevel_page_cookiepilot') {
            return;
        }

        // Admin styles
        wp_enqueue_style(
            'cookiepilot-admin',
            COOKIEPILOT_PLUGIN_URL . 'admin/css/admin.css',
            [],
            COOKIEPILOT_VERSION
        );

        // React admin app. Depends on wp-i18n so the bundle can call
        // wp.i18n.__() for its (English source) UI strings.
        wp_enqueue_script(
            'cookiepilot-admin',
            COOKIEPILOT_PLUGIN_URL . 'admin/js/admin.js',
            ['wp-element', 'wp-i18n'],
            COOKIEPILOT_VERSION,
            true
        );

        // Load translations for the React UI strings. WordPress injects
        // wp.i18n.setLocaleData() before the bundle runs, so __() resolves
        // Polish (and any community language) at runtime.
        wp_set_script_translations(
            'cookiepilot-admin',
            'cookiepilot',
            COOKIEPILOT_PLUGIN_DIR . 'languages'
        );

        // Pass data to JavaScript (for React app)
        $api_key = CookiePilot_Settings::get('api_key') ?: '';
        wp_localize_script('cookiepilot-admin', 'cookiepilotAdmin', [
            'apiUrl' => COOKIEPILOT_API_URL,
            'cdnUrl' => COOKIEPILOT_CDN_URL,
            'panelUrl' => COOKIEPILOT_PANEL_URL,
            'restUrl' => rest_url('cookiepilot/v1'),
            'nonce' => wp_create_nonce('wp_rest'),
            'pluginUrl' => COOKIEPILOT_PLUGIN_URL,
            'siteUrl' => home_url(),
            'siteHostname' => CookiePilot_Settings::get_site_hostname(),
            'adminUrl' => admin_url('admin.php?page=cookiepilot'),
            // Agency mode info
            'isAgencyMode' => CookiePilot_Settings::is_agency_mode(),
            'hasDomain' => CookiePilot_Settings::has_domain(),
            'domainId' => CookiePilot_Settings::get('domain_id'),
            'apiKeyPrefix' => substr($api_key, 0, 12) . '...',
            'organizationName' => CookiePilot_Settings::get('organization_name'),
            'pendingVerificationEmail' => CookiePilot_Settings::get('pending_verification_email'),
            // Integration diagnostics (consumed by the connection-status card).
            'hasApiKey' => !empty($api_key),
            // The front-end scripts inject on every non-admin request whenever an
            // API key is configured (see CookiePilot_Frontend::should_inject()).
            'frontendActive' => !empty($api_key),
            // WooCommerce context for the store integration panel.
            'woocommerce' => CookiePilot_WooCommerce::summary_for_api(),
        ]);
    }

    /**
     * Render admin page
     */
    public function render_admin_page() {
        $panel_url = cookiepilot_tracked_url(COOKIEPILOT_PANEL_URL, 'admin-fallback');
        $support_url = cookiepilot_tracked_url('https://cookiepilot.io/en/contact', 'admin-fallback');
        // Loading + fallback live inside the root; React replaces them on mount.
        // If the bundle fails to load/parse, the fallback stays visible instead of
        // a blank page, and <noscript> covers JS-disabled browsers.
        ?>
        <div id="cookiepilot-admin-root">
            <div class="cookiepilot-boot">
                <div class="cookiepilot-boot-spinner" aria-hidden="true"></div>
                <p><?php esc_html_e('Loading CookiePilot…', 'cookiepilot'); ?></p>
                <div class="cookiepilot-boot-fallback">
                    <p><?php esc_html_e('Taking longer than expected? The admin panel could not start.', 'cookiepilot'); ?></p>
                    <p>
                        <a href="<?php echo esc_url($panel_url); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Open the CookiePilot dashboard', 'cookiepilot'); ?></a>
                        &middot;
                        <a href="<?php echo esc_url($support_url); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Contact support', 'cookiepilot'); ?></a>
                    </p>
                </div>
            </div>
            <noscript>
                <div class="notice notice-warning">
                    <p><?php esc_html_e('CookiePilot requires JavaScript. Please enable it to manage your consent banner, or open the web dashboard.', 'cookiepilot'); ?></p>
                    <p><a href="<?php echo esc_url($panel_url); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html(COOKIEPILOT_PANEL_URL); ?></a></p>
                </div>
            </noscript>
        </div>
        <?php
    }

    /**
     * Resolve the JS translation file for the React admin app.
     *
     * By default wp_set_script_translations() looks for a file named
     * "{domain}-{locale}-{md5(relative_src)}.json". That md5 depends on the
     * plugin folder name, which is brittle for a bundled (non-translate.w.org)
     * translation. We override it to a stable, hand-maintained filename:
     * "cookiepilot-{locale}-cookiepilot-admin.json".
     *
     * @param string|false $file   Path to the translation file (or false).
     * @param string       $handle Script handle.
     * @param string       $domain Text domain.
     * @return string|false
     */
    public function filter_script_translation_file($file, $handle, $domain) {
        if ($handle !== 'cookiepilot-admin' || $domain !== 'cookiepilot') {
            return $file;
        }

        $locale = determine_locale();
        $candidate = COOKIEPILOT_PLUGIN_DIR . 'languages/cookiepilot-' . $locale . '-cookiepilot-admin.json';

        if (file_exists($candidate)) {
            return $candidate;
        }

        return $file;
    }

    /**
     * Register REST API routes
     */
    public function register_rest_routes() {
        // Get settings
        register_rest_route('cookiepilot/v1', '/settings', [
            'methods' => 'GET',
            'callback' => [$this, 'rest_get_settings'],
            'permission_callback' => [$this, 'check_admin_permission'],
        ]);

        // Login
        register_rest_route('cookiepilot/v1', '/login', [
            'methods' => 'POST',
            'callback' => [$this, 'rest_login'],
            'permission_callback' => [$this, 'check_admin_permission'],
        ]);

        // Register
        register_rest_route('cookiepilot/v1', '/register', [
            'methods' => 'POST',
            'callback' => [$this, 'rest_register'],
            'permission_callback' => [$this, 'check_admin_permission'],
        ]);

        // Logout
        register_rest_route('cookiepilot/v1', '/logout', [
            'methods' => 'POST',
            'callback' => [$this, 'rest_logout'],
            'permission_callback' => [$this, 'check_admin_permission'],
        ]);

        // Activate agency token
        register_rest_route('cookiepilot/v1', '/activate-token', [
            'methods' => 'POST',
            'callback' => [$this, 'rest_activate_token'],
            'permission_callback' => [$this, 'check_admin_permission'],
        ]);

        // Create domain
        register_rest_route('cookiepilot/v1', '/domains', [
            'methods' => 'POST',
            'callback' => [$this, 'rest_create_domain'],
            'permission_callback' => [$this, 'check_admin_permission'],
        ]);

        // Get domain config
        register_rest_route('cookiepilot/v1', '/domains/(?P<id>[a-zA-Z0-9-]+)', [
            'methods' => 'GET',
            'callback' => [$this, 'rest_get_domain'],
            'permission_callback' => [$this, 'check_admin_permission'],
        ]);

        // Update domain config
        register_rest_route('cookiepilot/v1', '/domains/(?P<id>[a-zA-Z0-9-]+)/config', [
            'methods' => 'PUT',
            'callback' => [$this, 'rest_update_config'],
            'permission_callback' => [$this, 'check_admin_permission'],
        ]);

        // Get subscription
        register_rest_route('cookiepilot/v1', '/billing/subscription', [
            'methods' => 'GET',
            'callback' => [$this, 'rest_get_subscription'],
            'permission_callback' => [$this, 'check_admin_permission'],
        ]);

        // Get checkout URL
        register_rest_route('cookiepilot/v1', '/billing/checkout', [
            'methods' => 'POST',
            'callback' => [$this, 'rest_get_checkout'],
            'permission_callback' => [$this, 'check_admin_permission'],
        ]);

        // Get portal URL
        register_rest_route('cookiepilot/v1', '/billing/portal', [
            'methods' => 'POST',
            'callback' => [$this, 'rest_get_portal'],
            'permission_callback' => [$this, 'check_admin_permission'],
        ]);

        // Save settings (sync from React app)
        register_rest_route('cookiepilot/v1', '/save-settings', [
            'methods' => 'POST',
            'callback' => [$this, 'rest_save_settings'],
            'permission_callback' => [$this, 'check_admin_permission'],
            'args' => [
                'mode' => [
                    'type' => 'string',
                    'enum' => ['normal', 'agency'],
                    'sanitize_callback' => 'sanitize_text_field',
                ],
                'accessToken' => [
                    'type' => 'string',
                    'validate_callback' => [$this, 'validate_jwt_param'],
                ],
                'refreshToken' => [
                    'type' => 'string',
                    'validate_callback' => [$this, 'validate_jwt_param'],
                ],
                'domainId' => [
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                    'validate_callback' => [$this, 'validate_id_param'],
                ],
                'apiKey' => [
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                    'validate_callback' => [$this, 'validate_api_key_param'],
                ],
                'userEmail' => [
                    'type' => 'string',
                    'format' => 'email',
                    'sanitize_callback' => 'sanitize_email',
                ],
                'organizationName' => [
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                ],
            ],
        ]);

        // Verify email (public endpoint - user not logged in yet)
        register_rest_route('cookiepilot/v1', '/verify-email', [
            'methods' => 'POST',
            'callback' => [$this, 'rest_verify_email'],
            'permission_callback' => [$this, 'check_admin_permission'],
        ]);

        // Resend verification email
        register_rest_route('cookiepilot/v1', '/resend-verification', [
            'methods' => 'POST',
            'callback' => [$this, 'rest_resend_verification'],
            'permission_callback' => [$this, 'check_admin_permission'],
        ]);

        // Agency mode endpoints (use API key, no domain ID needed)
        register_rest_route('cookiepilot/v1', '/agency/domain', [
            'methods' => 'GET',
            'callback' => [$this, 'rest_agency_get_domain'],
            'permission_callback' => [$this, 'check_admin_permission'],
        ]);

        register_rest_route('cookiepilot/v1', '/agency/domain/config', [
            'methods' => 'PUT',
            'callback' => [$this, 'rest_agency_update_config'],
            'permission_callback' => [$this, 'check_admin_permission'],
        ]);
    }

    /**
     * Check admin permission
     *
     * @return bool
     */
    public function check_admin_permission() {
        return current_user_can('manage_options');
    }

    /**
     * Validate a JWT-shaped parameter (header.payload.signature, base64url).
     * Empty is allowed — save-settings only writes fields that are present.
     *
     * @param mixed $value Incoming value.
     * @return bool
     */
    public function validate_jwt_param($value) {
        if ($value === '' || $value === null) {
            return true;
        }
        return is_string($value)
            && (bool) preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $value);
    }

    /**
     * Validate an opaque id (domain id): empty, or short alphanumeric/dash.
     *
     * @param mixed $value Incoming value.
     * @return bool
     */
    public function validate_id_param($value) {
        if ($value === '' || $value === null) {
            return true;
        }
        return is_string($value) && (bool) preg_match('/^[A-Za-z0-9_-]{1,64}$/', $value);
    }

    /**
     * Validate an API key: empty, or printable token of sane length.
     *
     * @param mixed $value Incoming value.
     * @return bool
     */
    public function validate_api_key_param($value) {
        if ($value === '' || $value === null) {
            return true;
        }
        return is_string($value) && (bool) preg_match('/^[A-Za-z0-9_]{8,128}$/', $value);
    }

    /**
     * REST: Get settings
     */
    public function rest_get_settings() {
        return rest_ensure_response([
            'success' => true,
            'data' => CookiePilot_Settings::get_all_for_api(),
        ]);
    }

    /**
     * REST: Login
     */
    public function rest_login(WP_REST_Request $request) {
        $email = sanitize_email($request->get_param('email'));
        $password = $request->get_param('password');

        if (empty($email) || empty($password)) {
            return new WP_Error('invalid_params', 'Email and password are required', ['status' => 400]);
        }

        $result = $this->api_client->login($email, $password);

        if (is_wp_error($result)) {
            return $result;
        }

        if (isset($result['data'])) {
            CookiePilot_Settings::set('mode', 'normal');
            CookiePilot_Settings::set('access_token', $result['data']['accessToken']);
            CookiePilot_Settings::set('refresh_token', $result['data']['refreshToken']);
            CookiePilot_Settings::set('user_email', $result['data']['user']['email']);
            CookiePilot_Settings::set('organization_name', $result['data']['user']['organizationName']);
        }

        return rest_ensure_response([
            'success' => true,
            'data' => $result['data'] ?? $result,
        ]);
    }

    /**
     * REST: Register
     */
    public function rest_register(WP_REST_Request $request) {
        $email = sanitize_email($request->get_param('email'));
        $password = $request->get_param('password');
        $name = sanitize_text_field($request->get_param('name'));
        $organization_name = sanitize_text_field($request->get_param('organizationName'));

        if (empty($email) || empty($password) || empty($name)) {
            return new WP_Error('invalid_params', 'All fields are required', ['status' => 400]);
        }

        // Use site name as default organization name
        if (empty($organization_name)) {
            $organization_name = get_bloginfo('name');
        }

        // Build WP admin URL for verification link
        $wp_admin_url = admin_url('admin.php?page=cookiepilot');

        $result = $this->api_client->register($email, $password, $name, $organization_name, $wp_admin_url);

        if (is_wp_error($result)) {
            return $result;
        }

        // Check if email verification is required (no tokens returned)
        if (isset($result['data']['requiresVerification']) && $result['data']['requiresVerification']) {
            // Store email for resend functionality
            CookiePilot_Settings::set('pending_verification_email', $email);
            CookiePilot_Settings::set('organization_name', $organization_name);

            return rest_ensure_response([
                'success' => true,
                'data' => [
                    'requiresVerification' => true,
                    'email' => $result['data']['user']['email'],
                    'message' => $result['data']['message'] ?? 'verification_email_sent',
                ],
            ]);
        }

        // Legacy: if tokens are returned (email already verified or verification disabled)
        if (isset($result['data']['accessToken'])) {
            CookiePilot_Settings::set('mode', 'normal');
            CookiePilot_Settings::set('access_token', $result['data']['accessToken']);
            CookiePilot_Settings::set('refresh_token', $result['data']['refreshToken']);
            CookiePilot_Settings::set('user_email', $result['data']['user']['email']);
            CookiePilot_Settings::set('organization_name', $organization_name);
        }

        return rest_ensure_response([
            'success' => true,
            'data' => $result['data'] ?? $result,
        ]);
    }

    /**
     * REST: Verify email
     */
    public function rest_verify_email(WP_REST_Request $request) {
        $token = sanitize_text_field($request->get_param('token'));

        if (empty($token)) {
            return new WP_Error('invalid_params', 'Token is required', ['status' => 400]);
        }

        $result = $this->api_client->verify_email($token);

        if (is_wp_error($result)) {
            return $result;
        }

        // If verification successful, save tokens and login the user
        if (isset($result['data']['accessToken'])) {
            CookiePilot_Settings::set('mode', 'normal');
            CookiePilot_Settings::set('access_token', $result['data']['accessToken']);
            CookiePilot_Settings::set('refresh_token', $result['data']['refreshToken']);
            CookiePilot_Settings::set('user_email', $result['data']['user']['email']);
            if (isset($result['data']['user']['organizationName'])) {
                CookiePilot_Settings::set('organization_name', $result['data']['user']['organizationName']);
            }
            // Clear pending verification email
            CookiePilot_Settings::delete('pending_verification_email');
        }

        return rest_ensure_response([
            'success' => true,
            'data' => $result['data'] ?? $result,
        ]);
    }

    /**
     * REST: Resend verification email
     */
    public function rest_resend_verification(WP_REST_Request $request) {
        $email = sanitize_email($request->get_param('email'));

        if (empty($email)) {
            // Try to use stored pending email
            $email = CookiePilot_Settings::get('pending_verification_email');
        }

        if (empty($email)) {
            return new WP_Error('invalid_params', 'Email is required', ['status' => 400]);
        }

        // Build WP admin URL for verification link
        $wp_admin_url = admin_url('admin.php?page=cookiepilot');

        $result = $this->api_client->resend_verification($email, $wp_admin_url);

        if (is_wp_error($result)) {
            return $result;
        }

        return rest_ensure_response([
            'success' => true,
            'data' => $result['data'] ?? $result,
        ]);
    }

    /**
     * REST: Logout
     */
    public function rest_logout() {
        CookiePilot_Settings::clear_all();

        return rest_ensure_response([
            'success' => true,
        ]);
    }

    /**
     * REST: Activate agency token
     */
    public function rest_activate_token(WP_REST_Request $request) {
        $token = sanitize_text_field($request->get_param('token'));

        if (empty($token)) {
            return new WP_Error('invalid_params', 'Token is required', ['status' => 400]);
        }

        $hostname = CookiePilot_Settings::get_site_hostname();
        $result = $this->api_client->activate_agency_token($token, $hostname);

        if (is_wp_error($result)) {
            return $result;
        }

        if (isset($result['data'])) {
            CookiePilot_Settings::set('mode', 'agency');
            CookiePilot_Settings::set('agency_token', $token);
            CookiePilot_Settings::set('domain_id', $result['data']['domain']['id']);
            CookiePilot_Settings::set('api_key', $result['data']['domain']['apiKey']);
            if (isset($result['data']['agencyName'])) {
                CookiePilot_Settings::set('organization_name', $result['data']['agencyName']);
            }
        }

        return rest_ensure_response([
            'success' => true,
            'data' => $result['data'] ?? $result,
        ]);
    }

    /**
     * REST: Create domain
     */
    public function rest_create_domain(WP_REST_Request $request) {
        $hostname = CookiePilot_Settings::get_site_hostname();
        $result = $this->api_client->create_domain($hostname);

        if (is_wp_error($result)) {
            return $result;
        }

        if (isset($result['data'])) {
            CookiePilot_Settings::set('domain_id', $result['data']['id']);
            CookiePilot_Settings::set('api_key', $result['data']['apiKey']);
        }

        return rest_ensure_response([
            'success' => true,
            'data' => $result['data'] ?? $result,
        ]);
    }

    /**
     * REST: Get domain
     */
    public function rest_get_domain(WP_REST_Request $request) {
        $domain_id = $request->get_param('id');
        $result = $this->api_client->get_domain($domain_id);

        if (is_wp_error($result)) {
            return $result;
        }

        return rest_ensure_response([
            'success' => true,
            'data' => $result['data'] ?? $result,
        ]);
    }

    /**
     * REST: Update config
     */
    public function rest_update_config(WP_REST_Request $request) {
        $domain_id = $request->get_param('id');
        $config = $request->get_json_params();

        // Remove id from config
        unset($config['id']);

        $result = $this->api_client->update_config($domain_id, $config);

        if (is_wp_error($result)) {
            return $result;
        }

        return rest_ensure_response([
            'success' => true,
            'data' => $result['data'] ?? $result,
        ]);
    }

    /**
     * REST: Get domain for agency mode (uses API key, no domain ID needed)
     */
    public function rest_agency_get_domain(WP_REST_Request $request) {
        if (!CookiePilot_Settings::is_agency_mode()) {
            return new WP_Error('not_agency_mode', 'Not in agency mode', ['status' => 400]);
        }

        $result = $this->api_client->get_agency_domain();

        if (is_wp_error($result)) {
            return $result;
        }

        return rest_ensure_response([
            'success' => true,
            'data' => $result['data'] ?? $result,
        ]);
    }

    /**
     * REST: Update config for agency mode (uses API key, no domain ID needed)
     */
    public function rest_agency_update_config(WP_REST_Request $request) {
        if (!CookiePilot_Settings::is_agency_mode()) {
            return new WP_Error('not_agency_mode', 'Not in agency mode', ['status' => 400]);
        }

        $config = $request->get_json_params();

        $result = $this->api_client->update_agency_config($config);

        if (is_wp_error($result)) {
            return $result;
        }

        return rest_ensure_response([
            'success' => true,
            'data' => $result['data'] ?? $result,
        ]);
    }

    /**
     * REST: Get subscription
     */
    public function rest_get_subscription() {
        $result = $this->api_client->get_subscription();

        if (is_wp_error($result)) {
            return $result;
        }

        return rest_ensure_response([
            'success' => true,
            'data' => $result['data'] ?? $result,
        ]);
    }

    /**
     * REST: Get checkout URL
     */
    public function rest_get_checkout(WP_REST_Request $request) {
        $plan = sanitize_text_field($request->get_param('plan'));
        $interval = sanitize_text_field($request->get_param('interval'));

        $result = $this->api_client->get_checkout_url($plan, $interval);

        if (is_wp_error($result)) {
            return $result;
        }

        return rest_ensure_response([
            'success' => true,
            'data' => $result['data'] ?? $result,
        ]);
    }

    /**
     * REST: Get portal URL
     */
    public function rest_get_portal() {
        $result = $this->api_client->get_portal_url();

        if (is_wp_error($result)) {
            return $result;
        }

        return rest_ensure_response([
            'success' => true,
            'data' => $result['data'] ?? $result,
        ]);
    }

    /**
     * REST: Save settings (sync from React app)
     */
    public function rest_save_settings(WP_REST_Request $request) {
        $mode = sanitize_text_field($request->get_param('mode'));
        $access_token = sanitize_text_field($request->get_param('accessToken'));
        $refresh_token = sanitize_text_field($request->get_param('refreshToken'));
        $domain_id = sanitize_text_field($request->get_param('domainId'));
        $api_key = sanitize_text_field($request->get_param('apiKey'));
        $user_email = sanitize_email($request->get_param('userEmail'));
        $organization_name = sanitize_text_field($request->get_param('organizationName'));

        // Save provided settings
        if (!empty($mode)) {
            CookiePilot_Settings::set('mode', $mode);
        }
        if (!empty($access_token)) {
            CookiePilot_Settings::set('access_token', $access_token);
        }
        if (!empty($refresh_token)) {
            CookiePilot_Settings::set('refresh_token', $refresh_token);
        }
        if (!empty($domain_id)) {
            CookiePilot_Settings::set('domain_id', $domain_id);
        }
        if (!empty($api_key)) {
            CookiePilot_Settings::set('api_key', $api_key);
        }
        if (!empty($user_email)) {
            CookiePilot_Settings::set('user_email', $user_email);
        }
        if (!empty($organization_name)) {
            CookiePilot_Settings::set('organization_name', $organization_name);
        }

        return rest_ensure_response([
            'success' => true,
            'data' => CookiePilot_Settings::get_all_for_api(),
        ]);
    }
}
