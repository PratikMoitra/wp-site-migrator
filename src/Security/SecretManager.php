<?php
/**
 * Cryptographically-safe secret key management.
 *
 * Generates and stores a per-site secret key used for HMAC signing and as a
 * base for encryption key derivation. Keys are stored in wp_options and are
 * generated using PHP's CSPRNG (random_bytes).
 *
 * @package SiteMigrator\Security
 */

declare(strict_types=1);

namespace SiteMigrator\Security;

final class SecretManager {

    /** WordPress option key for the site-specific secret. */
    private const OPTION_KEY = 'sm_secret_key';

    /** Length of the secret key in bytes (256 bits). */
    private const KEY_LENGTH = 32;

    /**
     * Ensure a secret key exists, generating one if it doesn't.
     *
     * Called once during plugin boot.
     */
    public static function ensure_secret_key(): void {
        if ( get_option( self::OPTION_KEY ) === false ) {
            self::rotate_secret_key();
        }
    }

    /**
     * Get the current secret key.
     *
     * @return string Binary secret key (32 bytes).
     * @throws \RuntimeException If no key is available.
     */
    public static function get_secret_key(): string {
        $encoded = get_option( self::OPTION_KEY );

        if ( $encoded === false || ! is_string( $encoded ) ) {
            throw new \RuntimeException( 'Site secret key is not configured. Please deactivate and reactivate the plugin.' );
        }

        $decoded = base64_decode( $encoded, true );

        if ( $decoded === false || strlen( $decoded ) !== self::KEY_LENGTH ) {
            throw new \RuntimeException( 'Stored secret key is corrupt. Please rotate it via the plugin settings.' );
        }

        return $decoded;
    }

    /**
     * Generate and store a new secret key.
     *
     * @return void
     */
    public static function rotate_secret_key(): void {
        $key = random_bytes( self::KEY_LENGTH );
        update_option( self::OPTION_KEY, base64_encode( $key ), autoload: false );
    }

    /**
     * Generate a unique, unpredictable identifier for backups/storage folders.
     *
     * Unlike the original plugin's `uniqid()` (timestamp-based), this uses the CSPRNG.
     *
     * @param int $bytes Number of random bytes (output will be 2x this in hex).
     * @return string Hex-encoded random string.
     */
    public static function generate_unique_id( int $bytes = 16 ): string {
        return bin2hex( random_bytes( $bytes ) );
    }

    /**
     * Generate a human-readable backup filename with cryptographic randomness.
     *
     * Format: {domain}-{date}-{random}.smbackup
     *
     * @return string
     */
    public static function generate_backup_filename(): string {
        $domain = wp_parse_url( get_site_url(), PHP_URL_HOST ) ?? 'site';
        $domain = sanitize_file_name( $domain );
        $date   = gmdate( 'Ymd-His' );
        $random = self::generate_unique_id( 4 ); // 8 hex chars = 4 billion+ possibilities.

        return sprintf( '%s-%s-%s.smbackup', $domain, $date, $random );
    }
}
