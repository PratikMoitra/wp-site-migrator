<?php
/**
 * Database importer — executes SQL dump files against the WordPress database.
 *
 * Processes the SQL file line-by-line to handle multi-GB dumps without
 * loading the entire file into memory.
 *
 * @package SiteMigrator\Backup
 */

declare(strict_types=1);

namespace SiteMigrator\Backup;

use RuntimeException;

final class DatabaseImporter {

    /**
     * Import a SQL dump file into the WordPress database.
     *
     * @param string $sql_file Path to the SQL file.
     * @throws RuntimeException On failure.
     */
    public function import( string $sql_file ): void {
        global $wpdb;

        if ( ! file_exists( $sql_file ) || ! is_readable( $sql_file ) ) {
            throw new RuntimeException( "SQL file not found or not readable: {$sql_file}" );
        }

        $handle = fopen( $sql_file, 'rb' );
        if ( $handle === false ) {
            throw new RuntimeException( "Cannot open SQL file: {$sql_file}" );
        }

        // Disable foreign key checks during import.
        $wpdb->query( 'SET foreign_key_checks = 0' );
        $wpdb->query( 'SET NAMES utf8mb4' );

        $statement = '';
        $line_num  = 0;

        try {
            while ( ( $line = fgets( $handle ) ) !== false ) {
                $line_num++;
                $trimmed = trim( $line );

                // Skip comments and empty lines.
                if ( $trimmed === '' || str_starts_with( $trimmed, '--' ) || str_starts_with( $trimmed, '/*' ) ) {
                    continue;
                }

                $statement .= $line;

                // Execute when we hit a semicolon at the end of a line.
                if ( str_ends_with( $trimmed, ';' ) ) {
                    $result = $wpdb->query( $statement );

                    if ( $result === false ) {
                        $error = $wpdb->last_error;
                        // Log but don't abort — some errors (like duplicate key on re-import) are acceptable.
                        if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
                            error_log( "[WP Site Migrator] SQL error at line {$line_num}: {$error}" );
                        }
                    }

                    $statement = '';
                }
            }

            // Execute any remaining statement.
            if ( trim( $statement ) !== '' ) {
                $wpdb->query( $statement );
            }
        } finally {
            fclose( $handle );
            $wpdb->query( 'SET foreign_key_checks = 1' );
        }
    }
}
