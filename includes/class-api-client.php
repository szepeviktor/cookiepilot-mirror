<?php
/**
 * CookiePilot API Client
 *
 * @package CookiePilot
 */

if (!defined('ABSPATH')) {
    exit;
}

class CookiePilot_API_Client {
    private $api_url;

    public function __construct() {
        $this->api_url = COOKIEPILOT_API_URL;
    }

    /**
     * Make API request
     *
     * @param string $method HTTP method
     * @param string $endpoint API endpoint
     * @param array $data Request data
     * @param bool $auth Include auth token
     * @return array|WP_Error
     */
    private function request($method, $endpoint, $data = [], $auth = false) {
        $url = $this->api_url . $endpoint;
        $headers = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];

        if ($auth) {
            // Check if we're in agency mode - use API key
            if (CookiePilot_Settings::is_agency_mode()) {
                $api_key = CookiePilot_Settings::get('api_key');
                if ($api_key) {
                    $headers['X-Api-Key'] = $api_key;
                }
            } else {
                // Normal mode - use access token
                $token = CookiePilot_Settings::get('access_token');
                if ($token) {
                    $headers['Authorization'] = 'Bearer ' . $token;
                }
            }
        }

        $args = [
            'method' => $method,
            'headers' => $headers,
            'timeout' => 30,
        ];

        if (!empty($data) && in_array($method, ['POST', 'PUT', 'PATCH'])) {
            $args['body'] = wp_json_encode($data);
        }

        $response = wp_remote_request($url, $args);

        if (is_wp_error($response)) {
            return $response;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $decoded = json_decode($body, true);

        // Handle 401 - try to refresh token (only in normal mode, not agency mode)
        if ($status_code === 401 && $auth && !CookiePilot_Settings::is_agency_mode()) {
            $refresh_result = $this->refresh_token();
            if (!is_wp_error($refresh_result)) {
                // Retry original request with new token
                $headers['Authorization'] = 'Bearer ' . CookiePilot_Settings::get('access_token');
                $args['headers'] = $headers;
                $response = wp_remote_request($url, $args);

                if (is_wp_error($response)) {
                    return $response;
                }

                $status_code = wp_remote_retrieve_response_code($response);
                $body = wp_remote_retrieve_body($response);
                $decoded = json_decode($body, true);
            }
        }

        if ($status_code >= 400) {
            $error_message = isset($decoded['message']) ? $decoded['message'] : 'API Error';
            return new WP_Error('api_error', $error_message, ['status' => $status_code]);
        }

        return $decoded;
    }

    /**
     * Register new user
     *
     * @param string $email
     * @param string $password
     * @param string $name
     * @param string $organization_name
     * @param string|null $wp_admin_url Optional WP admin URL for verification link
     * @return array|WP_Error
     */
    public function register($email, $password, $name, $organization_name, $wp_admin_url = null) {
        $data = [
            'email' => $email,
            'password' => $password,
            'confirmPassword' => $password,
            'name' => $name,
            'organizationName' => $organization_name,
            'acceptTerms' => true,
            // Sign-up source, in the API's attribution shape; same values as
            // cookiepilot_tracked_url(). Names the plugin only, never the site.
            'attribution' => [
                'utmSource' => 'wordpress-plugin',
                'utmMedium' => 'plugin',
            ],
        ];

        if ($wp_admin_url) {
            $data['wpAdminUrl'] = $wp_admin_url;
        }

        return $this->request('POST', '/api/wp/register', $data);
    }

    /**
     * Verify email with token
     *
     * @param string $token Verification token
     * @return array|WP_Error
     */
    public function verify_email($token) {
        return $this->request('POST', '/api/wp/verify-email', [
            'token' => $token,
        ]);
    }

    /**
     * Resend verification email
     *
     * @param string $email User email
     * @param string|null $wp_admin_url Optional WP admin URL for verification link
     * @return array|WP_Error
     */
    public function resend_verification($email, $wp_admin_url = null) {
        $data = [
            'email' => $email,
        ];

        if ($wp_admin_url) {
            $data['wpAdminUrl'] = $wp_admin_url;
        }

        return $this->request('POST', '/api/wp/resend-verification', $data);
    }

    /**
     * Login user
     *
     * @param string $email
     * @param string $password
     * @return array|WP_Error
     */
    public function login($email, $password) {
        return $this->request('POST', '/api/wp/login', [
            'email' => $email,
            'password' => $password,
        ]);
    }

    /**
     * Refresh access token
     *
     * @return array|WP_Error
     */
    public function refresh_token() {
        $refresh_token = CookiePilot_Settings::get('refresh_token');
        if (empty($refresh_token)) {
            return new WP_Error('no_refresh_token', 'No refresh token available');
        }

        $result = $this->request('POST', '/api/wp/refresh', [
            'refreshToken' => $refresh_token,
        ]);

        if (!is_wp_error($result) && isset($result['data'])) {
            CookiePilot_Settings::set('access_token', $result['data']['accessToken']);
            CookiePilot_Settings::set('refresh_token', $result['data']['refreshToken']);
        }

        return $result;
    }

    /**
     * Get current user info
     *
     * @return array|WP_Error
     */
    public function get_me() {
        return $this->request('GET', '/api/wp/me', [], true);
    }

    /**
     * Get domains
     *
     * @return array|WP_Error
     */
    public function get_domains() {
        return $this->request('GET', '/api/wp/domains', [], true);
    }

    /**
     * Create domain
     *
     * @param string $hostname
     * @return array|WP_Error
     */
    public function create_domain($hostname) {
        return $this->request('POST', '/api/wp/domains', [
            'hostname' => $hostname,
        ], true);
    }

    /**
     * Get domain with config
     *
     * @param string $domain_id
     * @return array|WP_Error
     */
    public function get_domain($domain_id) {
        // In agency mode, use the API key endpoint
        if (CookiePilot_Settings::is_agency_mode()) {
            return $this->request('GET', '/api/wp/agency/domain', [], true);
        }
        return $this->request('GET', '/api/wp/domains/' . $domain_id, [], true);
    }

    /**
     * Update domain config
     *
     * @param string $domain_id
     * @param array $config
     * @return array|WP_Error
     */
    public function update_config($domain_id, $config) {
        // In agency mode, use the API key endpoint
        if (CookiePilot_Settings::is_agency_mode()) {
            return $this->request('PUT', '/api/wp/agency/domain/config', $config, true);
        }
        return $this->request('PUT', '/api/wp/domains/' . $domain_id . '/config', $config, true);
    }

    /**
     * Activate agency token
     *
     * @param string $token Agency install token
     * @param string $hostname Site hostname
     * @return array|WP_Error
     */
    public function activate_agency_token($token, $hostname) {
        return $this->request('POST', '/api/wp/activate-token', [
            'token' => $token,
            'hostname' => $hostname,
        ]);
    }

    /**
     * Get domain for agency mode (uses API key authentication)
     *
     * @return array|WP_Error
     */
    public function get_agency_domain() {
        return $this->request('GET', '/api/wp/agency/domain', [], true);
    }

    /**
     * Update domain config for agency mode (uses API key authentication)
     *
     * @param array $config
     * @return array|WP_Error
     */
    public function update_agency_config($config) {
        return $this->request('PUT', '/api/wp/agency/domain/config', $config, true);
    }

    /**
     * Get Stripe checkout URL
     *
     * @param string $plan PRO or ENTERPRISE
     * @param string $interval monthly or yearly
     * @return array|WP_Error
     */
    public function get_checkout_url($plan, $interval) {
        return $this->request('POST', '/api/wp/billing/checkout', [
            'plan' => $plan,
            'interval' => $interval,
        ], true);
    }

    /**
     * Get subscription info
     *
     * @return array|WP_Error
     */
    public function get_subscription() {
        return $this->request('GET', '/api/wp/billing/subscription', [], true);
    }

    /**
     * Get Stripe customer portal URL
     *
     * @return array|WP_Error
     */
    public function get_portal_url() {
        return $this->request('POST', '/api/wp/billing/portal', [], true);
    }
}
