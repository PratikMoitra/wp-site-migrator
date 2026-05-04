<?php
/**
 * Plugin dependency detector — scans installed plugins for API-dependent
 * services and reports what the target site needs to function.
 *
 * On export: records which API plugins are active and their config keys.
 * On import: compares against the target and prompts about missing plugins.
 *
 * @package SiteMigrator\Migration
 */

declare(strict_types=1);

namespace SiteMigrator\Migration;

final class PluginDependencyDetector {

    /**
     * Known API-dependent plugin signatures.
     *
     * Each entry defines a plugin basename pattern, human name, category,
     * and the wp_options keys that store its API configuration.
     */
    private const KNOWN_PLUGINS = [
        // Payment Gateways
        [
            'basename' => 'woocommerce-gateway-stripe/woocommerce-gateway-stripe.php',
            'name'     => 'Stripe Gateway',
            'type'     => 'payment',
            'required' => true,
            'options'  => [ 'woocommerce_stripe_settings' ],
            'env_keys' => [ 'test_publishable_key', 'test_secret_key', 'publishable_key', 'secret_key' ],
        ],
        [
            'basename' => 'woocommerce-payments/woocommerce-payments.php',
            'name'     => 'WooPayments',
            'type'     => 'payment',
            'required' => true,
            'options'  => [ 'woocommerce_woocommerce_payments_settings' ],
            'env_keys' => [ 'test_mode' ],
        ],
        [
            'basename' => 'woo-razorpay/woo-razorpay.php',
            'name'     => 'Razorpay for WooCommerce',
            'type'     => 'payment',
            'required' => true,
            'options'  => [ 'woocommerce_razorpay_settings' ],
            'env_keys' => [ 'key_id', 'key_secret', 'payment_action' ],
        ],
        [
            'basename' => 'payment-gateway-cashfree/payment-gateway-cashfree.php',
            'name'     => 'Cashfree Payments',
            'type'     => 'payment',
            'required' => true,
            'options'  => [ 'woocommerce_cashfree_settings' ],
            'env_keys' => [ 'app_id', 'secret_key', 'test_mode' ],
        ],
        [
            'basename' => 'woocommerce-paypal-payments/woocommerce-paypal-payments.php',
            'name'     => 'PayPal Payments',
            'type'     => 'payment',
            'required' => true,
            'options'  => [ 'woocommerce-ppcp-settings' ],
            'env_keys' => [ 'client_id', 'client_secret', 'sandbox_on' ],
        ],
        // Shipping
        [
            'basename' => 'woo-shiprocket/woo-shiprocket.php',
            'name'     => 'Shiprocket',
            'type'     => 'shipping',
            'required' => false,
            'options'  => [ 'shiprocket_settings' ],
            'env_keys' => [ 'email', 'password', 'token' ],
        ],
        [
            'basename' => 'delhivery-woocommerce-shipping/delhivery-woocommerce.php',
            'name'     => 'Delhivery Shipping',
            'type'     => 'shipping',
            'required' => false,
            'options'  => [ 'woocommerce_delhivery_settings' ],
            'env_keys' => [ 'api_token' ],
        ],
        // Marketing / Analytics
        [
            'basename' => 'google-analytics-for-wordpress/googleanalytics.php',
            'name'     => 'MonsterInsights',
            'type'     => 'analytics',
            'required' => false,
            'options'  => [ 'monsterinsights_site_profile' ],
            'env_keys' => [ 'ua', 'v4' ],
        ],
        [
            'basename' => 'facebook-for-woocommerce/facebook-for-woocommerce.php',
            'name'     => 'Facebook for WooCommerce',
            'type'     => 'marketing',
            'required' => false,
            'options'  => [ 'wc_facebook_options' ],
            'env_keys' => [ 'pixel_id', 'access_token', 'catalog_id' ],
        ],
        [
            'basename' => 'mailchimp-for-woocommerce/mailchimp-woocommerce.php',
            'name'     => 'Mailchimp for WooCommerce',
            'type'     => 'marketing',
            'required' => false,
            'options'  => [ 'mailchimp-woocommerce' ],
            'env_keys' => [ 'mailchimp_api_key', 'store_id' ],
        ],
        // SEO
        [
            'basename' => 'wordpress-seo/wp-seo.php',
            'name'     => 'Yoast SEO',
            'type'     => 'seo',
            'required' => false,
            'options'  => [ 'wpseo' ],
            'env_keys' => [],
        ],
        [
            'basename' => 'seo-by-rank-math/rank-math.php',
            'name'     => 'Rank Math SEO',
            'type'     => 'seo',
            'required' => false,
            'options'  => [ 'rank-math-options-general' ],
            'env_keys' => [],
        ],
        // Email
        [
            'basename' => 'wp-mail-smtp/wp_mail_smtp.php',
            'name'     => 'WP Mail SMTP',
            'type'     => 'email',
            'required' => false,
            'options'  => [ 'wp_mail_smtp' ],
            'env_keys' => [ 'smtp_host', 'smtp_user', 'smtp_pass' ],
        ],
        // Security
        [
            'basename' => 'wordfence/wordfence.php',
            'name'     => 'Wordfence Security',
            'type'     => 'security',
            'required' => false,
            'options'  => [ 'wordfence_apiKey' ],
            'env_keys' => [],
        ],
        // Caching
        [
            'basename' => 'wp-rocket/wp-rocket.php',
            'name'     => 'WP Rocket',
            'type'     => 'performance',
            'required' => false,
            'options'  => [ 'wp_rocket_settings' ],
            'env_keys' => [],
        ],
    ];

    /**
     * Scan the current site for API-dependent plugins and their state.
     *
     * @return array<int, array{
     *   basename: string,
     *   name: string,
     *   type: string,
     *   required: bool,
     *   active: bool,
     *   configured: bool,
     *   has_test_keys: bool,
     *   env_keys_present: string[]
     * }>
     */
    public static function scan(): array {
        $active_plugins = get_option( 'active_plugins', [] );
        $results        = [];

        foreach ( self::KNOWN_PLUGINS as $plugin ) {
            $is_active = in_array( $plugin['basename'], $active_plugins, true );

            // Also check by directory name for renamed plugins.
            if ( ! $is_active ) {
                $dir = dirname( $plugin['basename'] );
                foreach ( $active_plugins as $ap ) {
                    if ( str_starts_with( $ap, $dir . '/' ) ) {
                        $is_active = true;
                        break;
                    }
                }
            }

            $configured     = false;
            $has_test_keys  = false;
            $keys_present   = [];

            // Check if the plugin's options exist.
            foreach ( $plugin['options'] as $option_key ) {
                $value = get_option( $option_key );
                if ( $value !== false && ! empty( $value ) ) {
                    $configured = true;

                    // Check for environment-specific keys.
                    if ( is_array( $value ) ) {
                        foreach ( $plugin['env_keys'] as $ek ) {
                            if ( isset( $value[ $ek ] ) && $value[ $ek ] !== '' ) {
                                $keys_present[] = $ek;
                                if ( str_starts_with( $ek, 'test_' ) || $ek === 'sandbox' || $ek === 'test_mode' || $ek === 'sandbox_on' ) {
                                    $has_test_keys = ( $value[ $ek ] === 'yes' || $value[ $ek ] === true || $value[ $ek ] === '1' );
                                }
                            }
                        }
                    }
                }
            }

            $results[] = [
                'basename'         => $plugin['basename'],
                'name'             => $plugin['name'],
                'type'             => $plugin['type'],
                'required'         => $plugin['required'],
                'active'           => $is_active,
                'configured'       => $configured,
                'has_test_keys'    => $has_test_keys,
                'env_keys_present' => $keys_present,
            ];
        }

        return $results;
    }

    /**
     * Compare source plugin requirements against target site.
     *
     * @param array $source_plugins Plugin scan from the source site.
     * @return array{missing: array, misconfigured: array, warnings: string[]}
     */
    public static function compare( array $source_plugins ): array {
        $target_plugins  = self::scan();
        $target_by_name  = [];
        foreach ( $target_plugins as $tp ) {
            $target_by_name[ $tp['basename'] ] = $tp;
        }

        $missing       = [];
        $misconfigured = [];
        $warnings      = [];

        foreach ( $source_plugins as $sp ) {
            if ( ! $sp['active'] ) continue;

            $tp = $target_by_name[ $sp['basename'] ] ?? null;

            if ( $tp === null || ! $tp['active'] ) {
                $missing[] = $sp;
                $severity  = $sp['required'] ? '🔴 CRITICAL' : '🟡 WARNING';
                $warnings[] = "{$severity}: {$sp['name']} ({$sp['type']}) is active on source but missing/inactive on target.";
                continue;
            }

            if ( $sp['configured'] && ! $tp['configured'] ) {
                $misconfigured[] = $sp;
                $warnings[] = "⚙️ CONFIG: {$sp['name']} is configured on source but not on target. API keys may need setup.";
            }
        }

        return [
            'missing'       => $missing,
            'misconfigured' => $misconfigured,
            'warnings'      => $warnings,
        ];
    }

    /**
     * Generate a human-readable dependency report.
     */
    public static function generate_report( array $source_plugins ): string {
        $comparison = self::compare( $source_plugins );
        $output     = "=== Plugin Dependency Report ===\n\n";

        if ( empty( $comparison['warnings'] ) ) {
            $output .= "✅ All source plugins are present and configured on this site.\n";
            return $output;
        }

        foreach ( $comparison['warnings'] as $w ) {
            $output .= "  {$w}\n";
        }

        if ( ! empty( $comparison['missing'] ) ) {
            $output .= "\n--- Required Actions ---\n";
            foreach ( $comparison['missing'] as $p ) {
                $output .= sprintf( "  Install & activate: %s (%s)\n", $p['name'], $p['basename'] );
            }
        }

        return $output;
    }
}
