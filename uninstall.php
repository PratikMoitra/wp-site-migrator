<?php
/**
 * Uninstall handler for WP Site Migrator.
 *
 * This file runs when the plugin is deleted through the WordPress admin.
 * We clean up options but intentionally preserve backup files.
 *
 * @package SiteMigrator
 */

declare(strict_types=1);

// Safety check: only run during WordPress uninstall.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

// Clean up plugin options.
delete_option( 'sm_secret_key' );
delete_option( 'sm_settings' );

// Clean up transients.
global $wpdb;
$wpdb->query(
    $wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
        $wpdb->esc_like( '_transient_sm_rate_' ) . '%'
    )
);
$wpdb->query(
    $wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
        $wpdb->esc_like( '_transient_timeout_sm_rate_' ) . '%'
    )
);

// NOTE: We intentionally do NOT delete backup files in wp-content/sm-backups/
// to prevent accidental data loss when the plugin is removed.
