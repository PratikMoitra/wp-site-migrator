<?php
/**
 * URL rewriter — safely replaces site URLs during migration.
 *
 * Handles serialized PHP data (which breaks if you use naive find-and-replace),
 * JSON-encoded URLs, and escaped URLs in the database.
 *
 * @package SiteMigrator\Migration
 */

declare(strict_types=1);

namespace SiteMigrator\Migration;

final class URLRewriter {

    /**
     * Rewrite URLs in a SQL dump file.
     *
     * @param string $sql_file   Path to the SQL file.
     * @param string $source_url Source site URL (e.g., https://production.example.com).
     * @param string $target_url Target site URL (e.g., https://staging.example.com).
     * @return int Number of replacements made.
     */
    public static function rewrite_sql_file( string $sql_file, string $source_url, string $target_url ): int {
        $source_url = rtrim( $source_url, '/' );
        $target_url = rtrim( $target_url, '/' );

        if ( $source_url === $target_url ) {
            return 0;
        }

        $temp_file = $sql_file . '.rewrite.tmp';
        $input     = fopen( $sql_file, 'rb' );
        $output    = fopen( $temp_file, 'wb' );
        $count     = 0;

        if ( ! $input || ! $output ) {
            throw new \RuntimeException( "Cannot open files for URL rewriting." );
        }

        // Build replacement pairs (order matters — longest first).
        $pairs = self::build_replacement_pairs( $source_url, $target_url );

        try {
            while ( ( $line = fgets( $input ) ) !== false ) {
                $modified = $line;

                foreach ( $pairs as [ $search, $replace ] ) {
                    $new = str_replace( $search, $replace, $modified, $n );
                    if ( $n > 0 ) {
                        $count += $n;
                        $modified = $new;
                    }
                }

                // Handle serialized data: fix string lengths after replacement.
                $modified = self::fix_serialized_lengths( $modified );

                fwrite( $output, $modified );
            }
        } finally {
            fclose( $input );
            fclose( $output );
        }

        // Atomic replace.
        rename( $temp_file, $sql_file );

        return $count;
    }

    /**
     * Build all the search/replace pairs for URL migration.
     *
     * Covers: plain URLs, escaped URLs (in JSON), double-escaped (in serialized JSON),
     * protocol-relative, and path-only variants.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    private static function build_replacement_pairs( string $source, string $target ): array {
        $pairs = [];

        // 1. Exact URL (with and without trailing slash).
        $pairs[] = [ $source . '/', $target . '/' ];
        $pairs[] = [ $source, $target ];

        // 2. Escaped URLs (JSON-encoded, e.g. https:\/\/example.com).
        $pairs[] = [
            str_replace( '/', '\\/', $source ),
            str_replace( '/', '\\/', $target ),
        ];

        // 3. Double-escaped (serialized strings containing JSON).
        $pairs[] = [
            str_replace( '/', '\\\/', $source ),
            str_replace( '/', '\\\/', $target ),
        ];

        // 4. Protocol-relative (//example.com).
        $source_relative = preg_replace( '#^https?:#', '', $source );
        $target_relative = preg_replace( '#^https?:#', '', $target );
        if ( $source_relative !== $target_relative ) {
            $pairs[] = [ $source_relative, $target_relative ];
        }

        // 5. HTTP ↔ HTTPS variants.
        $source_http  = preg_replace( '#^https:#', 'http:', $source );
        $source_https = preg_replace( '#^http:#', 'https:', $source );
        $target_final = $target; // Always map to the target as-is.

        if ( $source_http !== $source ) {
            $pairs[] = [ $source_http, $target_final ];
        }
        if ( $source_https !== $source ) {
            $pairs[] = [ $source_https, $target_final ];
        }

        return $pairs;
    }

    /**
     * Attempt to fix serialized string lengths after replacement.
     *
     * PHP serialized format: s:LENGTH:"VALUE";
     * After find-and-replace, the LENGTH may be wrong. This regex-based fixer
     * recalculates the byte length for each serialized string entry.
     */
    private static function fix_serialized_lengths( string $data ): string {
        // Match serialized string patterns: s:NUMBER:"...";
        return preg_replace_callback(
            '/s:(\d+):"(.*?)";/s',
            static function ( array $matches ): string {
                $actual_length = strlen( $matches[2] );
                return "s:{$actual_length}:\"{$matches[2]}\";";
            },
            $data
        ) ?? $data;
    }
}
