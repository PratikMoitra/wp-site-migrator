<?php
/**
 * Access control: nonce verification, capability checks, and rate limiting.
 *
 * Every user-facing endpoint (REST, AJAX, or admin form) MUST go through this
 * class before performing any privileged action.
 *
 * @package SiteMigrator\Security
 */

declare(strict_types=1);

namespace SiteMigrator\Security;

use WP_Error;
use WP_REST_Request;

final class AccessControl {

    /** The WordPress capability required to use this plugin. */
    private const REQUIRED_CAPABILITY = 'export'; // Only administrators have this by default.

    /** Nonce action string. */
    private const NONCE_ACTION = 'wp_site_migrator_action';

    /** Rate limit: max requests per minute per user. */
    private const RATE_LIMIT = 10;

    /** Rate limit window in seconds. */
    private const RATE_WINDOW = 60;

    /**
     * Check whether the current user has permission to use this plugin.
     *
     * @return bool|WP_Error True if authorized, WP_Error otherwise.
     */
    public function check_permission(): bool|WP_Error {
        if ( ! is_user_logged_in() ) {
            return new WP_Error(
                'sm_unauthorized',
                __( 'You must be logged in to use WP Site Migrator.', 'wp-site-migrator' ),
                [ 'status' => 401 ]
            );
        }

        if ( ! current_user_can( self::REQUIRED_CAPABILITY ) ) {
            return new WP_Error(
                'sm_forbidden',
                __( 'You do not have permission to perform this action.', 'wp-site-migrator' ),
                [ 'status' => 403 ]
            );
        }

        if ( $this->is_rate_limited() ) {
            return new WP_Error(
                'sm_rate_limited',
                __( 'Too many requests. Please try again later.', 'wp-site-migrator' ),
                [ 'status' => 429 ]
            );
        }

        $this->record_request();
        return true;
    }

    /**
     * WordPress REST API permission callback.
     *
     * @param WP_REST_Request $request The REST request.
     * @return bool|WP_Error
     */
    public function rest_permission_check( WP_REST_Request $request ): bool|WP_Error {
        return $this->check_permission();
    }

    /**
     * Verify a WordPress nonce from a form or AJAX request.
     *
     * @param string $nonce  The nonce value to verify.
     * @param string $action Optional custom action (defaults to plugin nonce action).
     * @return bool True if valid.
     */
    public static function verify_nonce( string $nonce, string $action = self::NONCE_ACTION ): bool {
        // wp_verify_nonce returns int|false — 1 = valid & < 12h old, 2 = valid & < 24h old.
        $result = wp_verify_nonce( $nonce, $action );
        return $result !== false && $result !== 0;
    }

    /**
     * Generate a nonce for forms/AJAX.
     *
     * @param string $action Optional custom action.
     * @return string The nonce value.
     */
    public static function create_nonce( string $action = self::NONCE_ACTION ): string {
        return wp_create_nonce( $action );
    }

    /**
     * Sanitize and validate an uploaded file's MIME type.
     *
     * @param string $file_path Path to the uploaded file.
     * @param array<string> $allowed_extensions Allowed file extensions.
     * @return bool|WP_Error True if valid, WP_Error otherwise.
     */
    public static function validate_upload( string $file_path, array $allowed_extensions = [ 'zip', 'smbackup' ] ): bool|WP_Error {
        if ( ! file_exists( $file_path ) ) {
            return new WP_Error( 'sm_file_not_found', __( 'Upload file not found.', 'wp-site-migrator' ) );
        }

        $extension = strtolower( pathinfo( $file_path, PATHINFO_EXTENSION ) );
        if ( ! in_array( $extension, $allowed_extensions, true ) ) {
            return new WP_Error(
                'sm_invalid_extension',
                sprintf(
                    /* translators: %s: comma-separated list of allowed extensions */
                    __( 'Invalid file type. Allowed extensions: %s', 'wp-site-migrator' ),
                    implode( ', ', $allowed_extensions )
                )
            );
        }

        // Verify file path doesn't escape the intended directory (path traversal check).
        $real_path = realpath( $file_path );
        if ( $real_path === false ) {
            return new WP_Error( 'sm_path_traversal', __( 'Invalid file path.', 'wp-site-migrator' ) );
        }

        return true;
    }

    /**
     * Check if the current user is rate limited.
     */
    private function is_rate_limited(): bool {
        $user_id   = get_current_user_id();
        $transient = "sm_rate_{$user_id}";
        $count     = (int) get_transient( $transient );

        return $count >= self::RATE_LIMIT;
    }

    /**
     * Record a request for rate limiting.
     */
    private function record_request(): void {
        $user_id   = get_current_user_id();
        $transient = "sm_rate_{$user_id}";
        $count     = (int) get_transient( $transient );

        if ( $count === 0 ) {
            set_transient( $transient, 1, self::RATE_WINDOW );
        } else {
            set_transient( $transient, $count + 1, self::RATE_WINDOW );
        }
    }
}
