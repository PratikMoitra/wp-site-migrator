<?php
/**
 * Streamed database exporter using wpdb.
 *
 * Exports all tables matching the current prefix as a series of INSERT
 * statements, batched for memory efficiency. Includes CREATE TABLE statements
 * for complete portability.
 *
 * @package SiteMigrator\Backup
 */

declare(strict_types=1);

namespace SiteMigrator\Backup;

use RuntimeException;

final class DatabaseExporter {

    /** Number of rows per INSERT batch. */
    private const BATCH_SIZE = 100;

    /**
     * Export the WordPress database to a SQL file.
     *
     * @param string $output_path Path to write the SQL dump.
     * @throws RuntimeException On failure.
     */
    public function export( string $output_path ): void {
        global $wpdb;

        $handle = fopen( $output_path, 'wb' );
        if ( $handle === false ) {
            throw new RuntimeException( "Cannot create database dump file: {$output_path}" );
        }

        try {
            // Header.
            fwrite( $handle, "-- WP Site Migrator Database Export\n" );
            fwrite( $handle, "-- Generated: " . gmdate( 'c' ) . "\n" );
            fwrite( $handle, "-- WordPress: " . get_bloginfo( 'version' ) . "\n" );
            fwrite( $handle, "-- PHP: " . PHP_VERSION . "\n" );
            fwrite( $handle, "-- MySQL: " . $wpdb->db_version() . "\n\n" );
            fwrite( $handle, "SET NAMES utf8mb4;\n" );
            fwrite( $handle, "SET foreign_key_checks = 0;\n" );
            fwrite( $handle, "SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\n\n" );

            // Get all tables with the current prefix.
            $tables = $wpdb->get_col(
                $wpdb->prepare(
                    "SHOW TABLES LIKE %s",
                    $wpdb->esc_like( $wpdb->prefix ) . '%'
                )
            );

            if ( empty( $tables ) ) {
                throw new RuntimeException( 'No database tables found with prefix: ' . $wpdb->prefix );
            }

            foreach ( $tables as $table ) {
                $this->export_table( $handle, $table );
            }

            fwrite( $handle, "\nSET foreign_key_checks = 1;\n" );
        } finally {
            fclose( $handle );
        }
    }

    /**
     * Export a single table (CREATE + INSERT statements).
     *
     * @param resource $handle File handle.
     * @param string   $table  Table name.
     */
    private function export_table( $handle, string $table ): void {
        global $wpdb;

        // Table header.
        fwrite( $handle, "\n-- --------------------------------------------------------\n" );
        fwrite( $handle, "-- Table: {$table}\n" );
        fwrite( $handle, "-- --------------------------------------------------------\n\n" );

        // DROP + CREATE.
        fwrite( $handle, "DROP TABLE IF EXISTS `{$table}`;\n" );

        $create_result = $wpdb->get_row( "SHOW CREATE TABLE `{$table}`", ARRAY_N );
        if ( $create_result && isset( $create_result[1] ) ) {
            fwrite( $handle, $create_result[1] . ";\n\n" );
        }

        // Count rows.
        $row_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
        if ( $row_count === 0 ) {
            return;
        }

        // Export rows in batches.
        $offset = 0;
        while ( $offset < $row_count ) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM `{$table}` LIMIT %d OFFSET %d",
                    self::BATCH_SIZE,
                    $offset
                ),
                ARRAY_A
            );

            if ( empty( $rows ) ) {
                break;
            }

            $columns = array_keys( $rows[0] );
            $col_list = '`' . implode( '`, `', $columns ) . '`';

            fwrite( $handle, "INSERT INTO `{$table}` ({$col_list}) VALUES\n" );

            $value_rows = [];
            foreach ( $rows as $row ) {
                $values = [];
                foreach ( $row as $value ) {
                    if ( $value === null ) {
                        $values[] = 'NULL';
                    } else {
                        $values[] = "'" . $wpdb->_real_escape( $value ) . "'";
                    }
                }
                $value_rows[] = '(' . implode( ', ', $values ) . ')';
            }

            fwrite( $handle, implode( ",\n", $value_rows ) . ";\n\n" );

            $offset += self::BATCH_SIZE;
        }
    }
}
