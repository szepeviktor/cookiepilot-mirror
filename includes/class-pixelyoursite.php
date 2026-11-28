<?php
/**
 * CookiePilot × PixelYourSite consent bridge
 *
 * PixelYourSite (free and Pro) ships consent support only for a fixed list of
 * consent plugins. With any other CMP it treats every visitor as having
 * consented: pixels load, its Google tag gets Consent Mode "granted", its own
 * cookies (pys_*, pbid, _fbp) are written and server-side events (Meta
 * Conversions API and, in Pro, the other platforms' APIs) are sent before or
 * after a refusal. CookiePilot's script autoblocking cannot reach the
 * server-side part.
 *
 * This class connects the visitor's CookiePilot decision to PixelYourSite's
 * documented filters and front-end options:
 *   - PHP filters for the pixels, PYS cookies, Consent Mode signals and the
 *     server-side consent check (pys_check_consent_by_gdpr);
 *   - an inline script before PYS's own script that applies the consent
 *     cookie to pysOptions, so full-page caches cannot serve another
 *     visitor's consent state;
 *   - an inline script after it that reacts to the banner decision
 *     (cookiepilot:consent) and loads the allowed pixels without a reload.
 *
 * Categories: GA4 / GTM follow "analytics"; everything else (Meta, Google Ads,
 * TikTok, Pinterest, Bing, Reddit, OpenAI, external ID) follows "marketing".
 *
 * @package CookiePilot
 */

if (!defined('ABSPATH')) {
    exit;
}

class CookiePilot_PixelYourSite {
    /** PYS pixel slugs gated by the analytics category; everything else is marketing. */
    const ANALYTICS_PIXELS = ['ga', 'gtm'];

    /** PYS pixels with a pys_disable_{slug}_by_gdpr filter that follow the marketing category. */
    // awin and click_ids exist only in PYS Pro (12.x).
    const MARKETING_PIXELS = ['facebook', 'google_ads', 'tiktok', 'pinterest', 'bing', 'reddit', 'openai', 'awin', 'click_ids', 'externalID'];

    /** Script handles PixelYourSite registers for its front-end bundle. */
    const SCRIPT_HANDLES = ['pys'];

    /** @var bool */
    private $inline_added = false;

    /**
     * Is PixelYourSite (free or Pro) loaded? Same symbols as the WooCommerce
     * tracking-plugin detector.
     *
     * @return bool
     */
    public static function is_pys_active() {
        return defined('PYS_FREE_VERSION')
            || defined('PYS_VERSION')
            || class_exists('PixelYourSite\\PYS');
    }

    /**
     * Is the bridge on for this site? Needs PixelYourSite, a connected
     * CookiePilot key (otherwise there is no banner to collect consent) and
     * the `cookiepilot_pixelyoursite_integration` filter (default true).
     *
     * @return bool
     */
    public static function is_enabled() {
        if (!self::is_pys_active()) {
            return false;
        }

        $enabled = !empty(CookiePilot_Settings::get('api_key'));

        /**
         * Whether CookiePilot should pass the visitor's consent to PixelYourSite.
         *
         * Return false to manage PixelYourSite's consent filters yourself.
         *
         * @param bool $enabled True when PixelYourSite is active and the site is connected.
         */
        return (bool) apply_filters('cookiepilot_pixelyoursite_integration', $enabled);
    }

    /**
     * Name of the CookiePilot consent cookie (see CookiePilot_Consent).
     *
     * @return string
     */
    public static function cookie_name() {
        return CookiePilot_Consent::cookie_name();
    }

    /**
     * The visitor's analytics/marketing decision on this request
     * (see CookiePilot_Consent::get()).
     *
     * @return array{analytics:bool,marketing:bool}
     */
    public static function consent() {
        $consent = CookiePilot_Consent::get();
        return ['analytics' => $consent['analytics'], 'marketing' => $consent['marketing']];
    }

    /**
     * Has the visitor accepted the given category?
     *
     * @param string $category analytics|marketing
     * @return bool
     */
    public static function has_consent($category) {
        $consent = self::consent();
        return !empty($consent[$category]);
    }

    /**
     * CookiePilot category for a PixelYourSite pixel slug.
     *
     * @param string $pixel PYS pixel slug.
     * @return string
     */
    public static function category_for($pixel) {
        return in_array($pixel, self::ANALYTICS_PIXELS, true) ? 'analytics' : 'marketing';
    }

    /**
     * Register the hooks. Runs on plugins_loaded, after PixelYourSite has
     * defined its constants, and on every request (admin-ajax and REST carry
     * PYS's browser-to-server events, so is_admin() must not switch it off).
     */
    public function init() {
        if (!self::is_enabled()) {
            return;
        }

        // Browser pixels: PYS reads these filters into pysOptions.gdpr (true = disable).
        add_filter('pys_disable_analytics_by_gdpr', [$this, 'filter_disable_analytics'], 20);
        foreach (self::MARKETING_PIXELS as $slug) {
            add_filter('pys_disable_' . $slug . '_by_gdpr', [$this, 'filter_disable_marketing'], 20);
        }

        // Server-side events (Meta CAPI etc.) and the _fbp/_fbc cookies PYS mints in PHP.
        // With a consent plugin PYS does not recognise, this is the only check it applies.
        add_filter('pys_check_consent_by_gdpr', [$this, 'filter_check_consent'], 20, 2);

        // PYS first-party cookies (pys_*, pbid, traffic source, landing page).
        add_filter('pys_disable_all_cookie', [$this, 'filter_disable_marketing'], 20);

        // Consent Mode values PYS sends with its own Google tag (it defaults to "granted").
        add_filter('pys_analytics_storage_mode', [$this, 'filter_analytics_granted'], 20);
        add_filter('pys_ad_storage_mode', [$this, 'filter_marketing_granted'], 20);
        add_filter('pys_ad_user_data_mode', [$this, 'filter_marketing_granted'], 20);
        add_filter('pys_ad_personalization_mode', [$this, 'filter_marketing_granted'], 20);

        // Hooking the *_mode filters above makes PYS treat Google pixels as fit for
        // "restricted mode" (send with denied signals). Without consent nothing goes.
        add_filter('pys_pixel_restricted_mode', [$this, 'filter_restricted_mode'], 20, 2);

        // Front-end bridge, after PYS has enqueued its script (priority 10).
        add_action('wp_enqueue_scripts', [$this, 'add_inline_scripts'], 20);
    }

    /** @return bool True disables the analytics pixels. */
    public function filter_disable_analytics($disabled = false) {
        return (bool) $disabled || !self::has_consent('analytics');
    }

    /** @return bool True disables the marketing pixels / PYS cookies. */
    public function filter_disable_marketing($disabled = false) {
        return (bool) $disabled || !self::has_consent('marketing');
    }

    /**
     * @param bool   $consented PYS's own answer.
     * @param string $pixel     PYS pixel slug.
     * @return bool
     */
    public function filter_check_consent($consented, $pixel = '') {
        return (bool) $consented && self::has_consent(self::category_for((string) $pixel));
    }

    /**
     * @param bool   $restricted PYS's own answer.
     * @param string $pixel      PYS pixel slug.
     * @return bool
     */
    public function filter_restricted_mode($restricted, $pixel = '') {
        return (bool) $restricted && self::has_consent(self::category_for((string) $pixel));
    }

    /** @return bool True = "granted". */
    public function filter_analytics_granted($granted = true) {
        return self::has_consent('analytics');
    }

    /** @return bool True = "granted". */
    public function filter_marketing_granted($granted = true) {
        return self::has_consent('marketing');
    }

    /**
     * Attach the bridge to PixelYourSite's front-end script.
     */
    public function add_inline_scripts() {
        if ($this->inline_added) {
            return;
        }

        foreach (self::SCRIPT_HANDLES as $handle) {
            if (wp_script_is($handle, 'enqueued') || wp_script_is($handle, 'registered')) {
                wp_add_inline_script($handle, self::get_before_js(), 'before');
                wp_add_inline_script($handle, self::get_after_js(), 'after');
                $this->inline_added = true;
                return;
            }
        }
    }

    /**
     * Runs after pysOptions is printed and before PYS's script. Defines
     * window.cookiepilotPys.apply() and applies the consent cookie, so that a
     * cached page never carries another visitor's consent state.
     *
     * @return string
     */
    public static function get_before_js() {
        $js = <<<'JS'
(function () {
  "use strict";
  var COOKIE = __COOKIE__, MARKETING = __MARKETING__;
  function read() {
    var name = COOKIE.replace(/[.\-]/g, "\\$&");
    var m = document.cookie.match(new RegExp("(?:^|;\\s*)" + name + "=([^;]+)"));
    if (!m) return {};
    try { return JSON.parse(decodeURIComponent(m[1])) || {}; } catch (e) { return {}; }
  }
  // Writes the decision into pysOptions; returns the Consent Mode values, or null without PYS.
  function apply(c) {
    var o = window.pysOptions;
    if (!o || !o.gdpr) return null;
    var an = !!c.analytics, mk = !!c.marketing, i, k;
    o.gdpr.analytics_disabled_by_api = !an;
    for (i = 0; i < MARKETING.length; i++) o.gdpr[MARKETING[i] + "_disabled_by_api"] = !mk;
    if (o.cookie) { o.cookie.disabled_all_cookie = !mk; o.cookie.externalID_disabled_by_api = !mk; }
    var v = {
      analytics_storage: an ? "granted" : "denied",
      ad_storage: mk ? "granted" : "denied",
      ad_user_data: mk ? "granted" : "denied",
      ad_personalization: mk ? "granted" : "denied"
    };
    for (k in v) if (o.gdpr[k] && o.gdpr[k].enabled) o.gdpr[k].value = v[k];
    return v;
  }
  window.cookiepilotPys = { read: read, apply: apply };
  apply(read());
})();
JS;

        return str_replace(
            ['__COOKIE__', '__MARKETING__'],
            [wp_json_encode(self::cookie_name()), wp_json_encode(self::MARKETING_PIXELS)],
            $js
        );
    }

    /**
     * Runs after PYS's script. On the banner decision: update pysOptions,
     * send a Consent Mode update to PYS's Google tag / GTM container if they
     * already run, and let PYS load the pixels that are now allowed. A
     * withdrawal reloads the page: pixels already running cannot be unloaded,
     * and on the next request the PHP filters keep them off.
     *
     * @return string
     */
    public static function get_after_js() {
        return <<<'JS'
(function () {
  "use strict";
  function layerName(u, fn, fallback) {
    try { if (u && typeof u[fn] === "function") return u[fn](); } catch (e) {}
    return fallback;
  }
  window.addEventListener("cookiepilot:consent", function (e) {
    var bridge = window.cookiepilotPys, o = window.pysOptions;
    if (!bridge || !o || !o.gdpr) return;
    var c = (e && e.detail) || {};
    var hadMarketing = !o.gdpr.facebook_disabled_by_api, hadAnalytics = !o.gdpr.analytics_disabled_by_api;
    var newlyAllowed = (c.marketing && !hadMarketing) || (c.analytics && !hadAnalytics);
    var withdrawn = (hadMarketing && !c.marketing) || (hadAnalytics && !c.analytics);
    var v = bridge.apply(c);
    if (!v) return;
    if (withdrawn) { window.location.reload(); return; }
    // PYS's Google tag and GTM container already running on this page: send them the decision.
    var u = window.pys && window.pys.Utils;
    var names = [
      layerName(u, "resolveGaDataLayerName", (o.GATags && o.GATags.ga_datalayer_name) || "dataLayerPYS"),
      layerName(u, "resolveGtmDataLayerName", "dataLayer")
    ];
    for (var i = 0; i < names.length; i++) {
      var layer = names[i] && names.indexOf(names[i]) === i ? window[names[i]] : null;
      if (layer && layer.some && layer.some(function (x) { return x && x[0] === "consent"; })) {
        (function () { layer.push(arguments); })("consent", "update", v);
      }
    }
    // Load what is now allowed. With PYS's AJAX mode on it re-reads the filters from the server.
    if (newlyAllowed && u && typeof u.loadPixels === "function") {
      u.loadPixels();
    }
  });
})();
JS;
    }
}
