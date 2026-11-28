<?php
/**
 * CookiePilot × WP Consent API bridge
 *
 * WP Consent API (wordpress.org/plugins/wp-consent-api) is the shared consent
 * layer that Google Site Kit (Consent Mode), WooCommerce (order attribution),
 * WP Statistics, Burst and others read through wp_has_consent(). A consent
 * plugin has to (1) register itself, (2) declare the consent type and (3)
 * write each decision with wp_set_consent(). Without that, those plugins
 * either never see the visitor's choice or treat the site as having no CMP.
 *
 * Category mapping (WP Consent API → CookiePilot):
 *   functional           → always allowed ("Necessary"). In PHP from the first
 *                          request; in the browser once the visitor decided,
 *                          because nothing is written to the device before that.
 *   preferences          → preferences
 *   statistics           → analytics
 *   statistics-anonymous → analytics (we cannot know the site's tools are anonymous)
 *   marketing            → marketing
 *
 * The CookiePilot cookie is the single source of truth: server-side answers
 * come from it through the wp_has_consent filter, and the browser re-syncs
 * the wp_consent_* cookies from it on every page view.
 *
 * @package CookiePilot
 */

if (!defined('ABSPATH')) {
    exit;
}

class CookiePilot_WP_Consent_API {
    /** Script handle WP Consent API registers for its front-end bundle. */
    const SCRIPT_HANDLE = 'wp-consent-api';

    /**
     * WP Consent API category → CookiePilot category (null = always allowed).
     */
    const CATEGORY_MAP = [
        'functional' => null,
        'preferences' => 'preferences',
        'statistics' => 'analytics',
        'statistics-anonymous' => 'analytics',
        'marketing' => 'marketing',
    ];

    /**
     * Google Consent Mode signals per WP Consent API category, the same split
     * as the CookiePilot stub and widget. Handed to Site Kit, whose default
     * maps "functional" to functionality_storage — that would grant it to
     * visitors who declined Preferences.
     */
    const SITE_KIT_CATEGORY_MAP = [
        'statistics' => ['analytics_storage'],
        'marketing' => ['ad_storage', 'ad_user_data', 'ad_personalization'],
        'functional' => ['security_storage'],
        'preferences' => ['functionality_storage', 'personalization_storage'],
    ];

    /** @var bool */
    private $inline_added = false;

    /**
     * Is WP Consent API loaded? It defines its functions on plugins_loaded
     * priority 9, before this plugin initialises (priority 10).
     *
     * @return bool
     */
    public static function is_api_active() {
        return function_exists('wp_has_consent') && function_exists('wp_set_consent');
    }

    /**
     * Is the bridge on? Needs WP Consent API, a connected CookiePilot key
     * (otherwise there is no banner to collect consent) and the
     * `cookiepilot_wp_consent_api_integration` filter (default true).
     *
     * @return bool
     */
    public static function is_enabled() {
        if (!self::is_api_active()) {
            return false;
        }

        $enabled = !empty(CookiePilot_Settings::get('api_key'));

        /**
         * Whether CookiePilot should pass the visitor's consent to WP Consent API.
         *
         * Return false to connect WP Consent API to CookiePilot yourself.
         *
         * @param bool $enabled True when WP Consent API is active and the site is connected.
         */
        return (bool) apply_filters('cookiepilot_wp_consent_api_integration', $enabled);
    }

    /**
     * Consent type declared to WP Consent API: "optin" (GDPR / ePrivacy —
     * nothing optional runs before the visitor agrees) unless filtered.
     *
     * @return string optin|optout
     */
    public static function consent_type() {
        /**
         * Consent type CookiePilot declares to WP Consent API.
         *
         * @param string $type "optin" (default) or "optout".
         */
        $type = (string) apply_filters('cookiepilot_wp_consent_type', 'optin');

        return $type === 'optout' ? 'optout' : 'optin';
    }

    /**
     * Basename used in WP Consent API's registration filter.
     *
     * @return string
     */
    public static function plugin_basename() {
        return plugin_basename(COOKIEPILOT_PLUGIN_DIR . 'cookiepilot.php');
    }

    /**
     * Register the hooks. Runs on plugins_loaded on every request (WooCommerce
     * and others also ask wp_has_consent() from admin-ajax and REST).
     */
    public function init() {
        // Declare conformance. WP Consent API only reads this in Site Health,
        // so it is safe to add even when the bridge itself is off.
        add_filter('wp_consent_api_registered_' . self::plugin_basename(), '__return_true');

        if (!self::is_enabled()) {
            return;
        }

        add_filter('wp_get_consent_type', [$this, 'filter_consent_type'], 20);
        add_filter('wp_has_consent', [$this, 'filter_has_consent'], 20, 2);
        add_filter('googlesitekit_consent_category_map', [$this, 'filter_site_kit_category_map'], 20);

        // After WP Consent API has enqueued its script (PHP_INT_MAX - 100).
        add_action('wp_enqueue_scripts', [$this, 'add_inline_script'], PHP_INT_MAX);
    }

    /** @return string */
    public function filter_consent_type($type = '') {
        return self::consent_type();
    }

    /**
     * Answer wp_has_consent() from the CookiePilot cookie, so a stale
     * wp_consent_* cookie (e.g. after the CookiePilot one expired) never
     * counts as consent.
     *
     * @param bool   $has_consent WP Consent API's own answer.
     * @param string $category    WP Consent API category.
     * @return bool
     */
    public function filter_has_consent($has_consent, $category = '') {
        $category = (string) $category;
        if (!array_key_exists($category, self::CATEGORY_MAP)) {
            // Unknown categories are coerced to "functional" by WP Consent API;
            // keep its answer for anything we do not map.
            return (bool) $has_consent;
        }

        if (!CookiePilot_Consent::has_decision()) {
            // No decision yet: optin denies everything optional, optout allows it.
            // Strictly necessary functionality never needs consent.
            return $category === 'functional' || self::consent_type() === 'optout';
        }

        $ours = self::CATEGORY_MAP[$category];

        return $ours === null || CookiePilot_Consent::has($ours);
    }

    /**
     * @param array $map Site Kit's category → Consent Mode signals map.
     * @return array
     */
    public function filter_site_kit_category_map($map = []) {
        $map = is_array($map) ? $map : [];

        return array_merge($map, self::SITE_KIT_CATEGORY_MAP);
    }

    /**
     * Attach the bridge after WP Consent API's own script.
     */
    public function add_inline_script() {
        if ($this->inline_added) {
            return;
        }

        if (wp_script_is(self::SCRIPT_HANDLE, 'enqueued') || wp_script_is(self::SCRIPT_HANDLE, 'registered')) {
            wp_add_inline_script(self::SCRIPT_HANDLE, self::get_inline_js(), 'after');
            $this->inline_added = true;
        }
    }

    /**
     * Runs right after WP Consent API's script (footer):
     *   1. declares the consent type;
     *   2. syncs the wp_consent_* cookies from the CookiePilot cookie. Before
     *      the visitor decides nothing new is written; leftover values are
     *      only corrected to the no-decision answer (optin deny, optout allow);
     *   3. writes every later banner decision (cookiepilot:consent);
     *   4. dispatches wp_consent_type_defined on DOMContentLoaded, after the
     *      other footer scripts (WooCommerce, Site Kit) attached listeners.
     *
     * @return string
     */
    public static function get_inline_js() {
        $js = <<<'JS'
(function () {
  "use strict";
  var COOKIE = __COOKIE__, TYPE = __TYPE__, MAP = __MAP__;
  window.wp_consent_type = TYPE;
  function cookie(name) {
    var m = document.cookie.match(new RegExp("(?:^|;\\s*)" + name.replace(/[.\-]/g, "\\$&") + "=([^;]*)"));
    return m ? m[1] : null;
  }
  function read() {
    var raw = cookie(COOKIE);
    if (!raw) return null;
    try { var c = JSON.parse(decodeURIComponent(raw)); return c && typeof c === "object" ? c : null; } catch (e) { return null; }
  }
  function sync(c) {
    if (typeof window.wp_set_consent !== "function") return;
    var prefix = (window.consent_api && window.consent_api.cookie_prefix) || "wp_consent";
    for (var k in MAP) {
      if (!Object.prototype.hasOwnProperty.call(MAP, k)) continue;
      var value;
      if (c) value = MAP[k] === null || c[MAP[k]] ? "allow" : "deny";
      else {
        // No decision: only correct a leftover value, so it matches what
        // wp_has_consent() answers without one (optin: deny, optout: allow).
        var left = cookie(prefix + "_" + k), none = TYPE === "optout" ? "allow" : "deny";
        if (!left || left === none) continue;
        value = none;
      }
      window.wp_set_consent(k, value);
    }
  }
  sync(read());
  window.addEventListener("cookiepilot:consent", function (e) {
    sync((e && e.detail) || {});
  });
  function defined() {
    try { document.dispatchEvent(new CustomEvent("wp_consent_type_defined")); } catch (e) {}
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", defined);
  else defined();
})();
JS;

        return str_replace(
            ['__COOKIE__', '__TYPE__', '__MAP__'],
            [
                wp_json_encode(CookiePilot_Consent::cookie_name()),
                wp_json_encode(self::consent_type()),
                wp_json_encode(self::CATEGORY_MAP),
            ],
            $js
        );
    }
}
