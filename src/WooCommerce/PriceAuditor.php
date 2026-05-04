<?php
/**
 * WooCommerce price auditor — compares pricing between staging and production.
 *
 * @package SiteMigrator\WooCommerce
 */

declare(strict_types=1);

namespace SiteMigrator\WooCommerce;

final class PriceAuditor {

    public function __construct(
        private readonly string $site_a_url,
        private readonly string $site_a_key,
        private readonly string $site_a_secret,
        private readonly string $site_b_url,
        private readonly string $site_b_key,
        private readonly string $site_b_secret,
        private readonly string $site_a_label = 'Production',
        private readonly string $site_b_label = 'Staging',
    ) {}

    /**
     * Generate a pricing comparison report.
     *
     * @return array{
     *   summary: array{total_a: int, total_b: int, matched: int, mismatched: int, missing: int},
     *   mismatches: array<int, array{sku: string, name: string, field: string, site_a: string, site_b: string}>,
     *   missing_from_a: string[],
     *   missing_from_b: string[],
     * }
     */
    public function audit(): array {
        $products_a = $this->fetch_products( $this->site_a_url, $this->site_a_key, $this->site_a_secret );
        $products_b = $this->fetch_products( $this->site_b_url, $this->site_b_key, $this->site_b_secret );

        $by_sku_a = $this->index_by_sku( $products_a );
        $by_sku_b = $this->index_by_sku( $products_b );

        $mismatches     = [];
        $missing_from_a = [];
        $missing_from_b = [];
        $matched        = 0;

        $price_fields = [ 'regular_price', 'sale_price' ];

        foreach ( $by_sku_a as $sku => $pa ) {
            if ( ! isset( $by_sku_b[ $sku ] ) ) {
                $missing_from_b[] = $sku;
                continue;
            }

            $pb = $by_sku_b[ $sku ];
            $has_mismatch = false;

            foreach ( $price_fields as $field ) {
                $val_a = $pa[ $field ] ?? '';
                $val_b = $pb[ $field ] ?? '';
                if ( $val_a !== $val_b ) {
                    $mismatches[] = [
                        'sku'                       => $sku,
                        'name'                      => $pa['name'] ?? '',
                        'field'                     => $field,
                        $this->site_a_label         => $val_a,
                        $this->site_b_label         => $val_b,
                    ];
                    $has_mismatch = true;
                }
            }

            if ( ! $has_mismatch ) {
                $matched++;
            }
        }

        foreach ( $by_sku_b as $sku => $pb ) {
            if ( ! isset( $by_sku_a[ $sku ] ) ) {
                $missing_from_a[] = $sku;
            }
        }

        return [
            'summary' => [
                'total_a'    => count( $by_sku_a ),
                'total_b'    => count( $by_sku_b ),
                'matched'    => $matched,
                'mismatched' => count( $mismatches ),
                'missing'    => count( $missing_from_a ) + count( $missing_from_b ),
            ],
            'mismatches'     => $mismatches,
            'missing_from_a' => $missing_from_a,
            'missing_from_b' => $missing_from_b,
        ];
    }

    /**
     * Generate a human-readable text report.
     */
    public function generate_report(): string {
        $audit  = $this->audit();
        $output = "=== Price Audit Report ===\n";
        $output .= sprintf( "%s products: %d\n", $this->site_a_label, $audit['summary']['total_a'] );
        $output .= sprintf( "%s products: %d\n", $this->site_b_label, $audit['summary']['total_b'] );
        $output .= sprintf( "Matched: %d | Mismatched: %d | Missing: %d\n\n", $audit['summary']['matched'], $audit['summary']['mismatched'], $audit['summary']['missing'] );

        if ( ! empty( $audit['mismatches'] ) ) {
            $output .= "--- Price Mismatches ---\n";
            foreach ( $audit['mismatches'] as $m ) {
                $output .= sprintf( "  SKU: %s (%s) — %s: %s=%s vs %s=%s\n",
                    $m['sku'], $m['name'], $m['field'],
                    $this->site_a_label, $m[ $this->site_a_label ],
                    $this->site_b_label, $m[ $this->site_b_label ]
                );
            }
        }

        if ( ! empty( $audit['missing_from_b'] ) ) {
            $output .= "\n--- Missing from {$this->site_b_label} ---\n";
            foreach ( $audit['missing_from_b'] as $sku ) {
                $output .= "  {$sku}\n";
            }
        }

        if ( ! empty( $audit['missing_from_a'] ) ) {
            $output .= "\n--- Missing from {$this->site_a_label} ---\n";
            foreach ( $audit['missing_from_a'] as $sku ) {
                $output .= "  {$sku}\n";
            }
        }

        return $output;
    }

    private function fetch_products( string $url, string $key, string $secret ): array {
        $all  = [];
        $page = 1;
        do {
            $ep = "{$url}/wp-json/wc/v3/products?" . http_build_query( [ 'per_page' => 100, 'page' => $page ] );
            $resp = wp_remote_get( $ep, [
                'headers' => [ 'Authorization' => 'Basic ' . base64_encode( "{$key}:{$secret}" ) ],
                'timeout' => 30,
            ]);
            if ( is_wp_error( $resp ) || wp_remote_retrieve_response_code( $resp ) !== 200 ) break;
            $products = json_decode( wp_remote_retrieve_body( $resp ), true );
            if ( ! is_array( $products ) || empty( $products ) ) break;
            $all   = array_merge( $all, $products );
            $pages = (int) wp_remote_retrieve_header( $resp, 'x-wp-totalpages' );
            $page++;
        } while ( $page <= $pages );
        return $all;
    }

    private function index_by_sku( array $products ): array {
        $map = [];
        foreach ( $products as $p ) {
            if ( ! empty( $p['sku'] ) ) $map[ $p['sku'] ] = $p;
        }
        return $map;
    }
}
