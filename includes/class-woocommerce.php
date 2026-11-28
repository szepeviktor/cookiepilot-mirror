<?php
/**
 * CookiePilot WooCommerce Integration Helper
 *
 * Pure detection helpers — no hooks of its own. Two consumers:
 *   1. CookiePilot_Frontend, to tag the CMP bundle with the current store
 *      page type (data-page-type) so load order can be reasoned about.
 *   2. CookiePilot_Admin, to surface a WooCommerce panel + pre-consent
 *      tracker checklist in the React admin app.
 *
 * Everything is guarded with class_exists()/function_exists() so the plugin
 * stays inert (and never fatals) on stores without WooCommerce.
 *
 * @package CookiePilot
 */

if (!defined('ABSPATH')) {
    exit;
}

class CookiePilot_WooCommerce {
    /**
     * Is WooCommerce active on this site?
     *
     * @return bool
     */
    public static function is_active() {
        return class_exists('WooCommerce');
    }

    /**
     * Classify the current request into a WooCommerce page type.
     *
     * Used purely as a forward-compatible hint (data-page-type) and for
     * documentation — the consent banner and the GCM stub always load,
     * including on checkout, which is what GDPR/PKE require. The conditional
     * tags only resolve on the front-end after WooCommerce has booted, so we
     * defend every call with function_exists().
     *
     * @return string|null One of checkout|cart|account|product|shop, or null.
     */
    public static function current_context() {
        if (!self::is_active() || is_admin()) {
            return null;
        }

        if (function_exists('is_checkout') && is_checkout()) {
            return 'checkout';
        }
        if (function_exists('is_cart') && is_cart()) {
            return 'cart';
        }
        if (function_exists('is_account_page') && is_account_page()) {
            return 'account';
        }
        if (function_exists('is_product') && is_product()) {
            return 'product';
        }
        if (
            (function_exists('is_shop') && is_shop()) ||
            (function_exists('is_product_category') && is_product_category()) ||
            (function_exists('is_product_tag') && is_product_tag())
        ) {
            return 'shop';
        }

        return null;
    }

    /**
     * Known WooCommerce tracking plugins we can recognise. Each entry: the
     * detection check (class/constant/function present) plus whether that
     * plugin already routes its tags through Google Consent Mode, so the admin
     * UI can tell the operator what still needs attention.
     *
     * Detection is done via PHP symbols (loaded classes/constants) rather than
     * is_plugin_active() so it works on the front-end without pulling in
     * wp-admin/includes/plugin.php.
     *
     * @return array<int, array{id:string,name:string,handlesConsent:bool,integrated:bool}>
     */
    public static function detected_tracking_plugins() {
        $candidates = [
            [
                'id' => 'google-for-woocommerce',
                'name' => 'Google for WooCommerce (GA4 / Google Ads)',
                // Google's own plugin wires GA4 to Consent Mode out of the box.
                'handlesConsent' => true,
                'check' => function () {
                    return defined('WC_GLA_VERSION')
                        || class_exists('WC_Google_Analytics_Integration')
                        || defined('WC_GOOGLE_ANALYTICS_INTEGRATION_VERSION');
                },
            ],
            [
                'id' => 'facebook-for-woocommerce',
                'name' => 'Facebook for WooCommerce (Meta Pixel)',
                'handlesConsent' => false,
                'check' => function () {
                    return class_exists('WC_Facebookcommerce')
                        || defined('WC_FACEBOOK_PLUGIN_VERSION');
                },
            ],
            [
                'id' => 'pixelyoursite',
                'name' => 'PixelYourSite (Meta / Google Ads / GA4)',
                // CookiePilot_PixelYourSite passes the visitor's consent to PYS
                // (pixels, its cookies, Conversions API). Autoblocking alone
                // cannot stop PYS's server-side events.
                'handlesConsent' => CookiePilot_PixelYourSite::is_enabled(),
                'integrated' => CookiePilot_PixelYourSite::is_enabled(),
                'check' => ['CookiePilot_PixelYourSite', 'is_pys_active'],
            ],
            [
                'id' => 'gtm4wp',
                'name' => 'GTM4WP (Google Tag Manager for WordPress)',
                'handlesConsent' => false,
                'check' => function () {
                    return defined('GTM4WP_VERSION') || class_exists('GTM4WP_Core');
                },
            ],
        ];

        $detected = [];
        foreach ($candidates as $candidate) {
            $check = $candidate['check'];
            if (is_callable($check) && $check()) {
                $detected[] = [
                    'id' => $candidate['id'],
                    'name' => $candidate['name'],
                    'handlesConsent' => (bool) $candidate['handlesConsent'],
                    'integrated' => !empty($candidate['integrated']),
                ];
            }
        }

        return $detected;
    }

    /**
     * Compact summary for the REST API / wp_localize_script, consumed by the
     * React admin app's WooCommerce panel.
     *
     * `context` is intentionally null in the admin (no store page is being
     * rendered) — it is meaningful only on the front-end.
     *
     * @return array{active:bool,context:?string,trackingPlugins:array}
     */
    public static function summary_for_api() {
        $active = self::is_active();

        return [
            'active' => $active,
            'context' => self::current_context(),
            'trackingPlugins' => $active ? self::detected_tracking_plugins() : [],
        ];
    }
}
