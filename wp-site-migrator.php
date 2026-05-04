<?php
/**
 * Plugin Name: WP Site Migrator
 * Plugin URI:  https://github.com/kalakavya/wp-site-migrator
 * Description: Secure WordPress migration with encrypted backups, WooCommerce-aware sync, and modular cloud storage.
 * Version:     1.0.0
 * Author:      Kalakavya
 * Author URI:  https://kalakavya.com
 * License:     GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: wp-site-migrator
 * Domain Path: /languages
 * Requires PHP: 8.1
 * Requires at least: 6.0
 * Network:     true
 *
 * @package SiteMigrator
 */

declare(strict_types=1);

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Plugin version.
define( 'FLAVOR_MIGRATOR_VERSION', '1.0.0' );

// Plugin file path.
define( 'FLAVOR_MIGRATOR_FILE', __FILE__ );

// Plugin directory path.
define( 'FLAVOR_MIGRATOR_DIR', plugin_dir_path( __FILE__ ) );

// Plugin directory URL.
define( 'FLAVOR_MIGRATOR_URL', plugin_dir_url( __FILE__ ) );

// Minimum PHP version.
define( 'FLAVOR_MIGRATOR_MIN_PHP', '8.1' );

/**
 * Check PHP version before loading anything.
 */
if ( version_compare( PHP_VERSION, FLAVOR_MIGRATOR_MIN_PHP, '<' ) ) {
    add_action( 'admin_notices', static function (): void {
        printf(
            '<div class="notice notice-error"><p>%s</p></div>',
            esc_html(
                sprintf(
                    /* translators: %s: Required PHP version */
                    __( 'WP Site Migrator requires PHP %s or higher. Your server is running PHP %s.', 'wp-site-migrator' ),
                    FLAVOR_MIGRATOR_MIN_PHP,
                    PHP_VERSION
                )
            )
        );
    });
    return;
}

/**
 * Load Composer autoloader.
 */
$autoloader = FLAVOR_MIGRATOR_DIR . 'vendor/autoload.php';
if ( file_exists( $autoloader ) ) {
    require_once $autoloader;
} else {
    // Fallback: register a basic PSR-4 autoloader when Composer isn't available.
    spl_autoload_register( static function ( string $class ): void {
        $prefix    = 'SiteMigrator\\';
        $base_dir  = FLAVOR_MIGRATOR_DIR . 'src/';
        $prefix_len = strlen( $prefix );

        if ( strncmp( $prefix, $class, $prefix_len ) !== 0 ) {
            return;
        }

        $relative_class = substr( $class, $prefix_len );
        $file           = $base_dir . str_replace( '\\', '/', $relative_class ) . '.php';

        if ( file_exists( $file ) ) {
            require_once $file;
        }
    });
}

/**
 * Initialize the plugin on `plugins_loaded` to ensure all WP APIs are available.
 */
add_action( 'plugins_loaded', static function (): void {
    try {
        SiteMigrator\Plugin::get_instance()->boot();
    } catch ( \Throwable $e ) {
        if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            error_log( '[WP Site Migrator] Boot failure: ' . $e->getMessage() );
        }
    }
}, 10 );
