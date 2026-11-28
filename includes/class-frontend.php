<?php
/**
 * CookiePilot Frontend Handler
 *
 * @package CookiePilot
 */

if (!defined('ABSPATH')) {
    exit;
}

class CookiePilot_Frontend {
    /**
     * Script handle for the CMP bundle.
     */
    const CMP_HANDLE = 'cookiepilot-cmp';

    /**
     * Initialize frontend hooks.
     *
     * Two-part injection, matching Google's documented Consent Mode order
     * (https://developers.google.com/tag-platform/security/guides/consent):
     *   1. The consent-default stub runs FIRST in <head>, before any Google tag.
     *   2. The CMP bundle loads async and updates consent after the user chooses.
     */
    public function init() {
        // 1) Inline GCM default stub — printed as early as possible in <head>
        //    (priority 0) so denied defaults exist before GTM/GA/Ads.
        add_action('wp_head', [$this, 'print_consent_stub'], 0);

        // 2) CMP bundle — registered through the WordPress enqueue system
        //    (WordPress.org requirement) and rendered async via the filter below.
        add_action('wp_enqueue_scripts', [$this, 'enqueue_cmp'], 5);
        add_filter('script_loader_tag', [$this, 'filter_cmp_script_tag'], 10, 3);

        // 3) Preconnect to the CDN and the API, so both TLS connections are
        //    open before the bundle asks for its config.
        add_filter('wp_resource_hints', [$this, 'add_resource_hints'], 10, 2);
    }

    /**
     * Add preconnect hints for the CMP bundle (CDN) and its config request
     * (API, fetched with CORS and no credentials, hence crossorigin).
     *
     * @param array  $urls          Resource hints for the relation type.
     * @param string $relation_type dns-prefetch, preconnect, prefetch or prerender.
     * @return array
     */
    public function add_resource_hints($urls, $relation_type) {
        if ($relation_type !== 'preconnect' || !$this->should_inject()) {
            return $urls;
        }

        $urls[] = ['href' => COOKIEPILOT_CDN_URL];
        $urls[] = ['href' => COOKIEPILOT_API_URL, 'crossorigin' => 'anonymous'];

        return $urls;
    }

    /**
     * Detect the active CMS language and normalise to a 2-letter code.
     *
     * WPML and Polylang both answer the `wpml_current_language` filter; we fall
     * back to WordPress core locale so single-language installs work too. This
     * is passed to the widget as data-locale so banner texts match the page.
     *
     * @return string|null Two-letter lowercase code (e.g. "pl"), or null.
     */
    private function detect_locale() {
        $cms_locale = apply_filters('wpml_current_language', null);

        if (empty($cms_locale) && function_exists('determine_locale')) {
            $cms_locale = determine_locale();
        }
        if (empty($cms_locale)) {
            $cms_locale = get_locale();
        }

        if (empty($cms_locale)) {
            return null;
        }

        return strtolower(substr($cms_locale, 0, 2));
    }

    /**
     * Whether the consent scripts should load on this request.
     *
     * Defaults to "inject everywhere a key is configured" — the banner and the
     * GCM stub MUST run on every page, including the WooCommerce checkout/cart,
     * for GDPR/PKE compliance. The `cookiepilot_should_inject` filter is exposed
     * only as an escape hatch for edge cases (e.g. a headless checkout) and is
     * deliberately not used to drop the banner on store pages by default.
     *
     * @return bool
     */
    private function should_inject() {
        if (is_admin()) {
            return false;
        }

        $should = !empty(CookiePilot_Settings::get('api_key'));

        /**
         * Filter whether the CookiePilot consent scripts load on this request.
         *
         * @param bool        $should  Whether to inject (api key present, not admin).
         * @param string|null $context Current WooCommerce page type, or null.
         */
        return (bool) apply_filters(
            'cookiepilot_should_inject',
            $should,
            CookiePilot_WooCommerce::current_context()
        );
    }

    /**
     * Print the inline Google Consent Mode default stub at the very top of
     * <head>. Uses wp_print_inline_script_tag() (WP 5.7+) so the output is
     * CSP-nonce aware and review-friendly, with a raw fallback for older cores.
     */
    public function print_consent_stub() {
        if (!$this->should_inject()) {
            return;
        }

        /**
         * Whether to print the inline Google Consent Mode default stub.
         *
         * Defaults to true: the denied-by-default stub is the GDPR-safe baseline
         * and is always on in WordPress. The per-domain Consent Mode behaviour is
         * configured in the CookiePilot dashboard; this filter is the escape hatch
         * for sites that set Consent Mode defaults through another tag manager.
         *
         * @param bool $print Whether to print the stub.
         */
        if (!apply_filters('cookiepilot_print_gcm_stub', true)) {
            return;
        }

        $js = $this->get_gcm_stub_js();

        if (function_exists('wp_print_inline_script_tag')) {
            wp_print_inline_script_tag($js);
        } else {
            echo "<script>{$js}</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static trusted inline script
        }
    }

    /**
     * Register/enqueue the CMP bundle (rendered async via filter_cmp_script_tag).
     */
    public function enqueue_cmp() {
        if (!$this->should_inject()) {
            return;
        }

        // Fixed ?ver=2, not the plugin version: the CDN keeps the bundle fresh
        // itself (short cache). The one-time change from no ?ver gives sites a new
        // url, because builds before 2026-11 were cached as immutable for a year
        // under the old one. Loaded in <head>.
        wp_enqueue_script(
            self::CMP_HANDLE,
            COOKIEPILOT_CDN_URL . '/cookiepilot.js',
            [],
            '2',
            false
        );
    }

    /**
     * Render the CMP bundle tag as: <script async src=... data-cpkey=... data-locale=...>.
     * The widget self-initialises from these data attributes.
     *
     * @param string $tag    The full <script> tag.
     * @param string $handle The script handle.
     * @param string $src    The script src.
     * @return string
     */
    public function filter_cmp_script_tag($tag, $handle, $src) {
        if ($handle !== self::CMP_HANDLE) {
            return $tag;
        }

        $api_key = CookiePilot_Settings::get('api_key');
        if (empty($api_key)) {
            return $tag;
        }

        $attributes = sprintf('async data-cpkey="%s"', esc_attr($api_key));

        $locale = $this->detect_locale();
        if ($locale) {
            $attributes .= sprintf(' data-locale="%s"', esc_attr($locale));
        }

        // WooCommerce page-type hint. The GCM stub already runs synchronously
        // before any tag, so consent defaults are correct on checkout/cart; this
        // attribute simply lets the widget (and debugging) reason about store
        // context without changing the always-on load order.
        $page_type = CookiePilot_WooCommerce::current_context();
        if ($page_type) {
            $attributes .= sprintf(' data-page-type="%s"', esc_attr($page_type));
        }

        return sprintf(
            '<script %s src="%s"></script>' . "\n",
            $attributes, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_attr() above
            esc_url($src)
        );
    }

    /**
     * The inline Google Consent Mode v2 stub (without the <script> wrapper).
     *
     * Sets every storage type to "denied" (except security_storage) before any
     * tag loads, defines gtag, and — for returning visitors — replays their
     * stored consent from the cookiepilot_consent cookie so Consent Mode is
     * correct on the very first paint. wait_for_update gives the async CMP time
     * to respond, per Google's async guidance.
     *
     * @return string
     */
    private function get_gcm_stub_js() {
        return <<<'JS'
"use strict";(function(){window.dataLayer=window.dataLayer||[];var d={ad_storage:"denied",ad_user_data:"denied",ad_personalization:"denied",analytics_storage:"denied",functionality_storage:"denied",personalization_storage:"denied",security_storage:"granted",wait_for_update:500},h=false;try{for(var i=0;i<window.dataLayer.length;i++){var x=window.dataLayer[i];if(x&&x[0]==="consent"&&x[1]==="default"){h=true;break}}}catch(err){}if(!h&&window.dataLayer.length)window.dataLayer.unshift(["consent","default",d]);window.gtag=function(){window.dataLayer.push(arguments)};if(!h)window.gtag("consent","default",d);var a=document.cookie.match(/(?:^|;\s*)cookiepilot_consent=([^;]+)/);if(a){try{var e=JSON.parse(decodeURIComponent(a[1]));window.gtag("consent","update",{analytics_storage:e.analytics?"granted":"denied",ad_storage:e.marketing?"granted":"denied",ad_user_data:e.marketing?"granted":"denied",ad_personalization:e.marketing?"granted":"denied",functionality_storage:e.preferences?"granted":"denied",personalization_storage:e.preferences?"granted":"denied",security_storage:"granted"})}catch(err){}}})();
JS;
    }
}
