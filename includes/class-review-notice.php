<?php
/**
 * CookiePilot review request
 *
 * Asks administrators once for a WordPress.org review after the banner has
 * been running for 14 days. The request offers nothing in return (WordPress.org
 * guideline 9) and is shown only on the CookiePilot screen and the Dashboard
 * (guideline 11). Each administrator can postpone it or turn it off for good.
 *
 * @package CookiePilot
 */

if (!defined('ABSPATH')) {
    exit;
}

class CookiePilot_Review_Notice {
    /** Option holding the Unix time the banner started running on this site. */
    const ACTIVE_SINCE_OPTION = 'cookiepilot_banner_active_since';

    /** User meta: 'dismissed', or the Unix time until which the notice is snoozed. */
    const USER_META = 'cookiepilot_review_notice';

    const ACTION = 'cookiepilot_review_notice';

    const DELAY = 14 * DAY_IN_SECONDS;

    const SNOOZE = 30 * DAY_IN_SECONDS;

    const REVIEW_URL = 'https://wordpress.org/support/plugin/cookiepilot/reviews/#new-post';

    /** Screens where the request may appear. */
    const SCREENS = ['toplevel_page_cookiepilot', 'dashboard'];

    public function init() {
        // Start (or reset) the 14-day clock whenever the domain API key changes.
        add_action('add_option_cookiepilot_api_key', [$this, 'on_api_key_added'], 10, 2);
        add_action('update_option_cookiepilot_api_key', [$this, 'on_api_key_updated'], 10, 2);

        if (is_admin()) {
            add_action('admin_notices', [$this, 'render']);
            add_action('admin_post_' . self::ACTION, [$this, 'handle_action']);
        }
    }

    /**
     * @param string $option Option name.
     * @param mixed  $value  New value.
     */
    public function on_api_key_added($option, $value) {
        $this->sync_active_since($value);
    }

    /**
     * @param mixed $old_value Previous value.
     * @param mixed $value     New value.
     */
    public function on_api_key_updated($old_value, $value) {
        if ($old_value !== $value) {
            $this->sync_active_since($value, true);
        }
    }

    /**
     * The banner runs on the front end whenever an API key is configured
     * (see CookiePilot_Frontend). A new key restarts the clock, removing it
     * stops it.
     *
     * @param mixed $api_key Current API key.
     * @param bool  $restart Whether to overwrite an existing start time.
     */
    private function sync_active_since($api_key, $restart = false) {
        if (empty($api_key)) {
            delete_option(self::ACTIVE_SINCE_OPTION);
            return;
        }
        if ($restart || !get_option(self::ACTIVE_SINCE_OPTION)) {
            update_option(self::ACTIVE_SINCE_OPTION, time());
        }
    }

    /**
     * Unix time the banner started running, or 0 if it is not running.
     *
     * Sites connected before this feature existed have no start time yet; their
     * clock starts the first time an administrator opens a screen that could
     * show the request.
     *
     * @return int
     */
    private function active_since() {
        if (empty(CookiePilot_Settings::get('api_key'))) {
            return 0;
        }
        $since = (int) get_option(self::ACTIVE_SINCE_OPTION, 0);
        if ($since <= 0) {
            $since = time();
            update_option(self::ACTIVE_SINCE_OPTION, $since);
        }
        return $since;
    }

    /**
     * @return bool
     */
    private function should_show() {
        if (!current_user_can('manage_options')) {
            return false;
        }

        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || !in_array($screen->id, self::SCREENS, true)) {
            return false;
        }

        $state = get_user_meta(get_current_user_id(), self::USER_META, true);
        if ($state === 'dismissed') {
            return false;
        }
        if (is_numeric($state) && (int) $state > time()) {
            return false;
        }

        $since = $this->active_since();
        return $since > 0 && (time() - $since) >= self::DELAY;
    }

    public function render() {
        if (!$this->should_show()) {
            return;
        }
        ?>
        <div class="notice notice-info cookiepilot-review-notice">
            <p><strong><?php esc_html_e('Your CookiePilot banner has been running for two weeks.', 'cookiepilot'); ?></strong></p>
            <p><?php esc_html_e('If the plugin is useful to you, a short, honest review on WordPress.org helps other site owners decide whether it fits their needs.', 'cookiepilot'); ?></p>
            <p>
                <a class="button button-primary" href="<?php echo esc_url($this->action_url('review')); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Write a review on WordPress.org', 'cookiepilot'); ?></a>
                <a class="button" href="<?php echo esc_url($this->action_url('later')); ?>"><?php esc_html_e('Maybe later', 'cookiepilot'); ?></a>
                <a class="button-link" href="<?php echo esc_url($this->action_url('dismiss')); ?>"><?php esc_html_e("Don't show this again", 'cookiepilot'); ?></a>
            </p>
        </div>
        <?php
    }

    /**
     * @param string $choice review|later|dismiss
     * @return string
     */
    private function action_url($choice) {
        return wp_nonce_url(
            add_query_arg(
                [
                    'action' => self::ACTION,
                    'choice' => $choice,
                ],
                admin_url('admin-post.php')
            ),
            self::ACTION
        );
    }

    public function handle_action() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to do this.', 'cookiepilot'), '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);

        $choice = isset($_GET['choice']) ? sanitize_key(wp_unslash($_GET['choice'])) : '';
        $user_id = get_current_user_id();

        if ($choice === 'later') {
            update_user_meta($user_id, self::USER_META, time() + self::SNOOZE);
        } elseif ($choice === 'review' || $choice === 'dismiss') {
            update_user_meta($user_id, self::USER_META, 'dismissed');
        }

        if ($choice === 'review') {
            // wp_redirect, not wp_safe_redirect: the destination is wordpress.org.
            wp_redirect(self::REVIEW_URL);
            exit;
        }

        wp_safe_redirect(wp_get_referer() ?: admin_url());
        exit;
    }
}
