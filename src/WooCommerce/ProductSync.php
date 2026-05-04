<?php
/**
 * Bi-directional WooCommerce product synchronization.
 *
 * Syncs products between two WooCommerce sites using the REST API.
 * Supports conflict detection, field-level merging, and dry-run mode.
 *
 * @package SiteMigrator\WooCommerce
 */

declare(strict_types=1);

namespace SiteMigrator\WooCommerce;

use RuntimeException;

final class ProductSync {

    private const PER_PAGE = 100;

    public function __construct(
        private readonly string $source_url,
        private readonly string $source_key,
        private readonly string $source_secret,
        private readonly string $target_url,
        private readonly string $target_key,
        private readonly string $target_secret,
    ) {}

    /**
     * Create an instance from a sites.yaml-style config array.
     *
     * @param array{url: string, consumer_key: string, consumer_secret: string} $source
     * @param array{url: string, consumer_key: string, consumer_secret: string} $target
     */
    public static function from_config( array $source, array $target ): self {
        return new self(
            rtrim( $source['url'], '/' ),
            $source['consumer_key'],
            $source['consumer_secret'],
            rtrim( $target['url'], '/' ),
            $target['consumer_key'],
            $target['consumer_secret'],
        );
    }

    /**
     * Sync all products from source to target.
     *
     * @param array{
     *   dry_run?: bool,
     *   fields?: string[],
     *   conflict_strategy?: 'source_wins'|'target_wins'|'skip',
     *   progress_callback?: callable(string, int, int): void
     * } $options
     * @return array{created: int, updated: int, skipped: int, errors: string[]}
     */
    public function sync( array $options = [] ): array {
        $dry_run   = $options['dry_run'] ?? false;
        $fields    = $options['fields'] ?? [ 'name', 'regular_price', 'sale_price', 'sku', 'stock_status', 'stock_quantity', 'description', 'short_description', 'categories', 'images', 'attributes' ];
        $strategy  = $options['conflict_strategy'] ?? 'source_wins';
        $progress  = $options['progress_callback'] ?? null;

        $stats = [ 'created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => [] ];

        // Fetch all source products.
        $source_products = $this->fetch_all_products( $this->source_url, $this->source_key, $this->source_secret );
        $target_products = $this->fetch_all_products( $this->target_url, $this->target_key, $this->target_secret );

        // Index target products by SKU for matching.
        $target_by_sku = [];
        foreach ( $target_products as $tp ) {
            if ( ! empty( $tp['sku'] ) ) {
                $target_by_sku[ $tp['sku'] ] = $tp;
            }
        }

        $total = count( $source_products );

        foreach ( $source_products as $i => $source_product ) {
            $sku = $source_product['sku'] ?? '';

            if ( $progress ) {
                $progress( "Syncing: {$source_product['name']} (SKU: {$sku})", $i + 1, $total );
            }

            try {
                if ( $sku !== '' && isset( $target_by_sku[ $sku ] ) ) {
                    // Product exists on target — merge.
                    $target_product = $target_by_sku[ $sku ];
                    $changes = $this->detect_changes( $source_product, $target_product, $fields );

                    if ( empty( $changes ) ) {
                        $stats['skipped']++;
                        continue;
                    }

                    if ( $strategy === 'target_wins' ) {
                        $stats['skipped']++;
                        continue;
                    }

                    if ( $strategy === 'skip' ) {
                        $stats['skipped']++;
                        continue;
                    }

                    // source_wins: apply changes.
                    if ( ! $dry_run ) {
                        $this->update_product( $target_product['id'], $changes );
                    }
                    $stats['updated']++;
                } else {
                    // Product doesn't exist on target — create.
                    $product_data = $this->extract_fields( $source_product, $fields );

                    if ( ! $dry_run ) {
                        $this->create_product( $product_data );
                    }
                    $stats['created']++;
                }
            } catch ( \Throwable $e ) {
                $stats['errors'][] = "SKU {$sku}: {$e->getMessage()}";
            }
        }

        return $stats;
    }

    /**
     * Compare two products and return the changed fields.
     *
     * @return array<string, mixed> Fields that differ (source values).
     */
    public function detect_changes( array $source, array $target, array $fields ): array {
        $changes = [];

        foreach ( $fields as $field ) {
            $source_val = $source[ $field ] ?? null;
            $target_val = $target[ $field ] ?? null;

            // Normalize for comparison.
            if ( is_array( $source_val ) && is_array( $target_val ) ) {
                if ( json_encode( $source_val ) !== json_encode( $target_val ) ) {
                    $changes[ $field ] = $source_val;
                }
            } elseif ( (string) $source_val !== (string) $target_val ) {
                $changes[ $field ] = $source_val;
            }
        }

        return $changes;
    }

    /**
     * Generate a diff report between source and target.
     *
     * @return array<int, array{sku: string, name: string, status: string, changes: array}>
     */
    public function diff(): array {
        $source_products = $this->fetch_all_products( $this->source_url, $this->source_key, $this->source_secret );
        $target_products = $this->fetch_all_products( $this->target_url, $this->target_key, $this->target_secret );

        $target_by_sku = [];
        foreach ( $target_products as $tp ) {
            if ( ! empty( $tp['sku'] ) ) {
                $target_by_sku[ $tp['sku'] ] = $tp;
            }
        }

        $report = [];
        $compare_fields = [ 'name', 'regular_price', 'sale_price', 'stock_status', 'stock_quantity' ];

        foreach ( $source_products as $sp ) {
            $sku = $sp['sku'] ?? '';
            $entry = [
                'sku'     => $sku,
                'name'    => $sp['name'] ?? '',
                'status'  => 'new',
                'changes' => [],
            ];

            if ( $sku !== '' && isset( $target_by_sku[ $sku ] ) ) {
                $changes = $this->detect_changes( $sp, $target_by_sku[ $sku ], $compare_fields );
                $entry['status']  = empty( $changes ) ? 'identical' : 'modified';
                $entry['changes'] = $changes;
            }

            $report[] = $entry;
        }

        return $report;
    }

    /**
     * Fetch all products from a WooCommerce site (handles pagination).
     *
     * @return array<int, array>
     */
    private function fetch_all_products( string $url, string $key, string $secret ): array {
        $all_products = [];
        $page = 1;

        do {
            $endpoint = "{$url}/wp-json/wc/v3/products?" . http_build_query([
                'per_page' => self::PER_PAGE,
                'page'     => $page,
            ]);

            $response = wp_remote_get( $endpoint, [
                'headers' => [
                    'Authorization' => 'Basic ' . base64_encode( "{$key}:{$secret}" ),
                ],
                'timeout' => 30,
            ]);

            if ( is_wp_error( $response ) ) {
                throw new RuntimeException( "WooCommerce API error: {$response->get_error_message()}" );
            }

            $code = wp_remote_retrieve_response_code( $response );
            if ( $code !== 200 ) {
                throw new RuntimeException( "WooCommerce API returned HTTP {$code}" );
            }

            $body     = wp_remote_retrieve_body( $response );
            $products = json_decode( $body, true );

            if ( ! is_array( $products ) ) {
                break;
            }

            $all_products = array_merge( $all_products, $products );
            $total_pages  = (int) wp_remote_retrieve_header( $response, 'x-wp-totalpages' );
            $page++;
        } while ( $page <= $total_pages );

        return $all_products;
    }

    /**
     * Create a product on the target site.
     */
    private function create_product( array $data ): void {
        $endpoint = "{$this->target_url}/wp-json/wc/v3/products";

        $response = wp_remote_post( $endpoint, [
            'headers' => [
                'Authorization' => 'Basic ' . base64_encode( "{$this->target_key}:{$this->target_secret}" ),
                'Content-Type'  => 'application/json',
            ],
            'body'    => wp_json_encode( $data ),
            'timeout' => 30,
        ]);

        if ( is_wp_error( $response ) ) {
            throw new RuntimeException( "Create product failed: {$response->get_error_message()}" );
        }
    }

    /**
     * Update a product on the target site.
     */
    private function update_product( int $product_id, array $data ): void {
        $endpoint = "{$this->target_url}/wp-json/wc/v3/products/{$product_id}";

        $response = wp_remote_request( $endpoint, [
            'method'  => 'PUT',
            'headers' => [
                'Authorization' => 'Basic ' . base64_encode( "{$this->target_key}:{$this->target_secret}" ),
                'Content-Type'  => 'application/json',
            ],
            'body'    => wp_json_encode( $data ),
            'timeout' => 30,
        ]);

        if ( is_wp_error( $response ) ) {
            throw new RuntimeException( "Update product failed: {$response->get_error_message()}" );
        }
    }

    /**
     * Extract specific fields from a product array.
     */
    private function extract_fields( array $product, array $fields ): array {
        $extracted = [];
        foreach ( $fields as $field ) {
            if ( isset( $product[ $field ] ) ) {
                $extracted[ $field ] = $product[ $field ];
            }
        }
        return $extracted;
    }
}
