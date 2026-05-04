<?php
declare(strict_types=1);

namespace SiteMigrator\WooCommerce;

final class OrderPreserver {

    private const HPOS_TABLES = [
        'wc_orders', 'wc_orders_meta', 'wc_order_operational_data',
        'wc_order_addresses', 'woocommerce_order_items', 'woocommerce_order_itemmeta',
    ];

    /**
     * Export WooCommerce orders to a dedicated SQL file.
     */
    public function export_orders( string $output_path ): array {
        global $wpdb;
        $handle = fopen( $output_path, 'wb' );
        if ( ! $handle ) throw new \RuntimeException( "Cannot create orders dump: {$output_path}" );

        $exported = [];
        $count    = 0;

        try {
            fwrite( $handle, "-- WooCommerce Orders Export\nSET foreign_key_checks = 0;\n\n" );

            foreach ( self::HPOS_TABLES as $suffix ) {
                $table = $wpdb->prefix . $suffix;
                if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) ) !== $table ) continue;
                $n = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
                if ( $n === 0 ) continue;
                if ( $suffix === 'wc_orders' ) $count = $n;
                $this->dump_table( $handle, $table );
                $exported[] = $table;
            }

            if ( empty( $exported ) ) {
                $count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ('shop_order','shop_order_refund')" );
                if ( $count > 0 ) {
                    $this->dump_query( $handle, $wpdb->posts, "SELECT * FROM {$wpdb->posts} WHERE post_type IN ('shop_order','shop_order_refund')" );
                    $exported[] = $wpdb->posts;
                }
            }

            fwrite( $handle, "\nSET foreign_key_checks = 1;\n" );
        } finally {
            fclose( $handle );
        }
        return [ 'tables_exported' => $exported, 'order_count' => $count ];
    }

    /**
     * Get order summary.
     */
    public function get_order_summary(): array {
        global $wpdb;
        $table = $wpdb->prefix . 'wc_orders';
        if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) ) === $table ) {
            $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
            $statuses = $wpdb->get_results( "SELECT status, COUNT(*) as count FROM {$table} GROUP BY status", ARRAY_A );
        } else {
            $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'shop_order'" );
            $statuses = $wpdb->get_results( "SELECT post_status as status, COUNT(*) as count FROM {$wpdb->posts} WHERE post_type = 'shop_order' GROUP BY post_status", ARRAY_A );
        }
        $map = [];
        foreach ( $statuses as $r ) $map[ $r['status'] ] = (int) $r['count'];
        return [ 'total' => $total, 'statuses' => $map ];
    }

    private function dump_table( $h, string $table ): void {
        global $wpdb;
        fwrite( $h, "\n-- Table: {$table}\n" );
        $offset = 0;
        while ( true ) {
            $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` LIMIT 500 OFFSET %d", $offset ), ARRAY_A );
            if ( empty( $rows ) ) break;
            $cols = '`' . implode( '`, `', array_keys( $rows[0] ) ) . '`';
            foreach ( $rows as $row ) {
                $vals = array_map( fn( $v ) => $v === null ? 'NULL' : "'" . $wpdb->_real_escape( $v ) . "'", $row );
                fwrite( $h, "INSERT INTO `{$table}` ({$cols}) VALUES (" . implode( ',', $vals ) . ");\n" );
            }
            $offset += 500;
        }
    }

    private function dump_query( $h, string $table, string $q ): void {
        global $wpdb;
        $rows = $wpdb->get_results( $q, ARRAY_A );
        if ( empty( $rows ) ) return;
        $cols = '`' . implode( '`, `', array_keys( $rows[0] ) ) . '`';
        foreach ( $rows as $row ) {
            $vals = array_map( fn( $v ) => $v === null ? 'NULL' : "'" . $wpdb->_real_escape( $v ) . "'", $row );
            fwrite( $h, "INSERT INTO `{$table}` ({$cols}) VALUES (" . implode( ',', $vals ) . ");\n" );
        }
    }
}
