<?php
/**
 * Environment profile — defines staging vs production configuration.
 *
 * Stores per-environment settings including payment gateway modes, API keys,
 * debug flags, and plugin requirements. Profiles are serialized into the
 * backup manifest so the target site can auto-configure on import.
 *
 * @package SiteMigrator\Migration
 */

declare(strict_types=1);

namespace SiteMigrator\Migration;

final class EnvironmentProfile {

    public const ENV_PRODUCTION = 'production';
    public const ENV_STAGING    = 'staging';
    public const ENV_LOCAL      = 'local';

    /**
     * Build a profile snapshot of the current environment.
     */
    public static function capture(): array {
        return [
            'environment'      => self::detect_environment(),
            'site_url'         => get_site_url(),
            'home_url'         => get_home_url(),
            'is_ssl'           => is_ssl(),
            'debug_mode'       => defined( 'WP_DEBUG' ) && WP_DEBUG,
            'payment_gateways' => self::capture_payment_gateways(),
            'api_plugins'      => PluginDependencyDetector::scan(),
            'smtp_configured'  => self::is_smtp_configured(),
            'cron_disabled'    => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
            'table_prefix'     => $GLOBALS['wpdb']->prefix ?? 'wp_',
            'php_version'      => PHP_VERSION,
            'captured_at'      => gmdate( 'c' ),
        ];
    }

    /**
     * Generate recommended actions when importing from one environment to another.
     *
     * @param array $source_profile The source environment profile.
     * @param string $target_env    The target environment type.
     * @return array<int, array{action: string, description: string, severity: string, auto: bool}>
     */
    public static function recommend_actions( array $source_profile, string $target_env ): array {
        $actions     = [];
        $source_env  = $source_profile['environment'] ?? 'unknown';

        // Production → Staging: switch payments to test mode.
        if ( $source_env === self::ENV_PRODUCTION && $target_env === self::ENV_STAGING ) {
            $actions[] = [
                'action'      => 'switch_payments_to_test',
                'description' => 'Switch all payment gateways to test/sandbox mode to prevent real charges.',
                'severity'    => 'critical',
                'auto'        => true,
            ];
            $actions[] = [
                'action'      => 'disable_transactional_emails',
                'description' => 'Disable customer-facing emails to prevent sending to real customers from staging.',
                'severity'    => 'critical',
                'auto'        => true,
            ];
            $actions[] = [
                'action'      => 'enable_debug_mode',
                'description' => 'Enable WP_DEBUG and WP_DEBUG_LOG for staging diagnostics.',
                'severity'    => 'recommended',
                'auto'        => true,
            ];
            $actions[] = [
                'action'      => 'update_robots_txt',
                'description' => 'Add "Disallow: /" to robots.txt to prevent search engine indexing.',
                'severity'    => 'recommended',
                'auto'        => true,
            ];
        }

        // Staging → Production: ensure payments are LIVE.
        if ( $source_env === self::ENV_STAGING && $target_env === self::ENV_PRODUCTION ) {
            $actions[] = [
                'action'      => 'verify_payments_live',
                'description' => 'VERIFY all payment gateways are in live mode — DO NOT go live with test credentials.',
                'severity'    => 'critical',
                'auto'        => false, // Must be manually confirmed.
            ];
            $actions[] = [
                'action'      => 'enable_transactional_emails',
                'description' => 'Re-enable customer-facing emails.',
                'severity'    => 'critical',
                'auto'        => false,
            ];
            $actions[] = [
                'action'      => 'disable_debug_mode',
                'description' => 'Disable WP_DEBUG to prevent error display to visitors.',
                'severity'    => 'recommended',
                'auto'        => true,
            ];
        }

        // Check for missing API plugins.
        $required = $source_profile['api_plugins'] ?? [];
        foreach ( $required as $plugin ) {
            if ( ! ( $plugin['active'] ?? false ) ) continue;
            $actions[] = [
                'action'      => 'check_plugin_dependency',
                'description' => sprintf(
                    'The source site uses "%s" (%s). Ensure it is installed and configured on the target.',
                    $plugin['name'],
                    $plugin['type']
                ),
                'severity'    => $plugin['required'] ? 'critical' : 'recommended',
                'auto'        => false,
                'plugin'      => $plugin,
            ];
        }

        return $actions;
    }

    /**
     * Apply automatic actions for environment transition.
     *
     * @param string $target_env Target environment type.
     * @return string[] List of actions applied.
     */
    public static function apply_environment_defaults( string $target_env ): array {
        $applied = [];

        if ( $target_env === self::ENV_STAGING ) {
            // Switch payment gateways to test mode.
            $switched = self::switch_payment_mode( 'test' );
            if ( $switched > 0 ) {
                $applied[] = "Switched {$switched} payment gateway(s) to test/sandbox mode.";
            }

            // Disable customer emails.
            update_option( 'woocommerce_email_enabled', 'no' );
            $applied[] = 'Disabled WooCommerce transactional emails.';

            // Discourage search engines.
            update_option( 'blog_public', '0' );
            $applied[] = 'Discouraged search engine indexing.';

            // Set a staging indicator.
            update_option( 'sm_environment', self::ENV_STAGING );
            $applied[] = 'Marked site as staging environment.';
        }

        if ( $target_env === self::ENV_PRODUCTION ) {
            update_option( 'blog_public', '1' );
            update_option( 'sm_environment', self::ENV_PRODUCTION );
            $applied[] = 'Marked site as production. Payment gateways require MANUAL verification.';
        }

        return $applied;
    }

    /**
     * Detect the current environment type.
     */
    public static function detect_environment(): string {
        // Check explicit setting first.
        $explicit = get_option( 'sm_environment' );
        if ( $explicit && in_array( $explicit, [ self::ENV_PRODUCTION, self::ENV_STAGING, self::ENV_LOCAL ], true ) ) {
            return $explicit;
        }

        // Heuristic detection.
        $url = get_site_url();

        if ( str_contains( $url, 'localhost' ) || str_contains( $url, '127.0.0.1' ) || str_contains( $url, '.local' ) || str_contains( $url, '.test' ) ) {
            return self::ENV_LOCAL;
        }

        if ( str_contains( $url, 'staging' ) || str_contains( $url, 'stage' ) || str_contains( $url, 'dev.' ) || str_contains( $url, 'test.' ) ) {
            return self::ENV_STAGING;
        }

        return self::ENV_PRODUCTION;
    }

    /**
     * Capture the state of all WooCommerce payment gateways.
     */
    private static function capture_payment_gateways(): array {
        if ( ! class_exists( 'WC_Payment_Gateways' ) ) {
            return [];
        }

        $gateways = \WC_Payment_Gateways::instance()->payment_gateways();
        $result   = [];

        foreach ( $gateways as $gateway ) {
            $settings = get_option( 'woocommerce_' . $gateway->id . '_settings', [] );
            $result[] = [
                'id'       => $gateway->id,
                'title'    => $gateway->get_title(),
                'enabled'  => $gateway->enabled === 'yes',
                'testmode' => $settings['testmode'] ?? $settings['sandbox'] ?? 'unknown',
            ];
        }

        return $result;
    }

    /**
     * Switch all WooCommerce payment gateways to test or live mode.
     *
     * @param string $mode 'test' or 'live'.
     * @return int Number of gateways switched.
     */
    private static function switch_payment_mode( string $mode ): int {
        if ( ! class_exists( 'WC_Payment_Gateways' ) ) {
            return 0;
        }

        $gateways = \WC_Payment_Gateways::instance()->payment_gateways();
        $switched = 0;
        $value    = $mode === 'test' ? 'yes' : 'no';

        foreach ( $gateways as $gateway ) {
            $option_key = 'woocommerce_' . $gateway->id . '_settings';
            $settings   = get_option( $option_key, [] );

            if ( ! is_array( $settings ) ) continue;

            $changed = false;

            // Handle various gateway test mode option names.
            foreach ( [ 'testmode', 'sandbox', 'test_mode', 'sandbox_mode' ] as $key ) {
                if ( isset( $settings[ $key ] ) ) {
                    $settings[ $key ] = $value;
                    $changed = true;
                }
            }

            if ( $changed ) {
                update_option( $option_key, $settings );
                $switched++;
            }
        }

        return $switched;
    }

    /**
     * Check if SMTP is configured (common plugins).
     */
    private static function is_smtp_configured(): bool {
        return is_plugin_active( 'wp-mail-smtp/wp_mail_smtp.php' )
            || is_plugin_active( 'fluent-smtp/fluent-smtp.php' )
            || is_plugin_active( 'post-smtp/postman-smtp.php' )
            || defined( 'WPMS_ON' );
    }
}
