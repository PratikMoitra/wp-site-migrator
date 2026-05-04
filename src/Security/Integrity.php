<?php
/**
 * HMAC-SHA256 integrity verification for backup archives.
 *
 * Every backup produces a manifest file containing the HMAC of each archived
 * component (database dump, file listing, package metadata). On import the
 * manifest is verified BEFORE any data is applied to the site.
 *
 * @package SiteMigrator\Security
 */

declare(strict_types=1);

namespace SiteMigrator\Security;

use RuntimeException;

final class Integrity {

    private const ALGO = 'sha256';

    /**
     * Generate an HMAC for a string payload.
     *
     * @param string $data The data to sign.
     * @param string $key  The HMAC key (should be the site secret key).
     * @return string Hex-encoded HMAC.
     */
    public static function sign( string $data, string $key ): string {
        return hash_hmac( self::ALGO, $data, $key );
    }

    /**
     * Verify an HMAC for a string payload (timing-safe).
     *
     * @param string $data     The data to verify.
     * @param string $expected The expected HMAC (hex-encoded).
     * @param string $key      The HMAC key.
     * @return bool True if the HMAC is valid.
     */
    public static function verify( string $data, string $expected, string $key ): bool {
        $actual = self::sign( $data, $key );
        return hash_equals( $expected, $actual );
    }

    /**
     * Compute the HMAC of a file using streamed reading (memory-efficient).
     *
     * @param string $file_path Path to the file to hash.
     * @param string $key       The HMAC key.
     * @return string Hex-encoded HMAC.
     * @throws RuntimeException If the file cannot be read.
     */
    public static function sign_file( string $file_path, string $key ): string {
        if ( ! is_readable( $file_path ) ) {
            throw new RuntimeException( "Cannot read file for integrity signing: {$file_path}" );
        }

        $context = hash_init( 'sha256', HASH_HMAC, $key );
        $handle  = fopen( $file_path, 'rb' );

        if ( $handle === false ) {
            throw new RuntimeException( "Failed to open file for integrity signing: {$file_path}" );
        }

        try {
            while ( ! feof( $handle ) ) {
                $chunk = fread( $handle, 8192 );
                if ( $chunk !== false && $chunk !== '' ) {
                    hash_update( $context, $chunk );
                }
            }
        } finally {
            fclose( $handle );
        }

        return hash_final( $context );
    }

    /**
     * Verify the HMAC of a file (timing-safe).
     *
     * @param string $file_path Path to the file to verify.
     * @param string $expected  The expected HMAC (hex-encoded).
     * @param string $key       The HMAC key.
     * @return bool True if the file integrity is intact.
     */
    public static function verify_file( string $file_path, string $expected, string $key ): bool {
        try {
            $actual = self::sign_file( $file_path, $key );
            return hash_equals( $expected, $actual );
        } catch ( RuntimeException ) {
            return false;
        }
    }

    /**
     * Create a manifest array of HMACs for a list of files.
     *
     * @param array<string, string> $files Map of label => file path.
     * @param string                $key   HMAC key.
     * @return array<string, string> Map of label => hex HMAC.
     */
    public static function create_manifest( array $files, string $key ): array {
        $manifest = [];
        foreach ( $files as $label => $path ) {
            $manifest[ $label ] = self::sign_file( $path, $key );
        }
        return $manifest;
    }

    /**
     * Verify all files in a manifest.
     *
     * @param array<string, string> $manifest Map of label => expected HMAC.
     * @param array<string, string> $files    Map of label => file path.
     * @param string                $key      HMAC key.
     * @return array{valid: bool, failures: string[]} Verification result.
     */
    public static function verify_manifest( array $manifest, array $files, string $key ): array {
        $failures = [];

        foreach ( $manifest as $label => $expected_hmac ) {
            if ( ! isset( $files[ $label ] ) ) {
                $failures[] = "Missing file for manifest entry: {$label}";
                continue;
            }

            if ( ! self::verify_file( $files[ $label ], $expected_hmac, $key ) ) {
                $failures[] = "Integrity check failed for: {$label}";
            }
        }

        return [
            'valid'    => empty( $failures ),
            'failures' => $failures,
        ];
    }
}
