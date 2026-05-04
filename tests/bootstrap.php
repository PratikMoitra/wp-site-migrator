<?php
/**
 * PHPUnit bootstrap — loads autoloader for standalone tests.
 */

declare(strict_types=1);

// Load Composer autoloader if available.
$autoloader = dirname( __DIR__ ) . '/vendor/autoload.php';
if ( file_exists( $autoloader ) ) {
    require_once $autoloader;
} else {
    // Fallback PSR-4 autoloader.
    spl_autoload_register( static function ( string $class ): void {
        $prefix   = 'SiteMigrator\\';
        $base_dir = dirname( __DIR__ ) . '/src/';

        if ( strncmp( $prefix, $class, strlen( $prefix ) ) !== 0 ) {
            return;
        }

        $relative = substr( $class, strlen( $prefix ) );
        $file     = $base_dir . str_replace( '\\', '/', $relative ) . '.php';

        if ( file_exists( $file ) ) {
            require_once $file;
        }
    });
}

// Mock WordPress functions that don't exist in standalone testing.
if ( ! function_exists( 'get_option' ) ) {
    function get_option( string $key, $default = false ) { return $default; }
}
if ( ! function_exists( 'update_option' ) ) {
    function update_option( string $key, $value, ...$args ): bool { return true; }
}
if ( ! function_exists( 'delete_option' ) ) {
    function delete_option( string $key ): bool { return true; }
}
