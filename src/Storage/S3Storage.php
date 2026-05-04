<?php
/**
 * AWS S3 (and S3-compatible) storage adapter.
 *
 * Uses WordPress HTTP API (wp_remote_*) with AWS Signature V4 authentication.
 * No external SDK required — works with any S3-compatible service
 * (AWS, DigitalOcean Spaces, MinIO, Backblaze B2, etc.).
 *
 * @package SiteMigrator\Storage
 */

declare(strict_types=1);

namespace SiteMigrator\Storage;

use RuntimeException;

final class S3Storage implements StorageInterface {

    private const CHUNK_SIZE = 8 * 1024 * 1024; // 8 MB upload chunks.

    public function __construct(
        private readonly string $access_key,
        private readonly string $secret_key,
        private readonly string $bucket,
        private readonly string $region = 'us-east-1',
        private readonly string $endpoint = '', // Custom endpoint for S3-compatible services.
        private readonly string $prefix = 'backups/', // Key prefix (folder).
    ) {}

    /**
     * Create from WordPress options.
     */
    public static function from_options(): ?self {
        $settings = get_option( 'sm_s3_settings', [] );
        if ( empty( $settings['access_key'] ) || empty( $settings['bucket'] ) ) {
            return null;
        }

        return new self(
            $settings['access_key'],
            $settings['secret_key'] ?? '',
            $settings['bucket'],
            $settings['region'] ?? 'us-east-1',
            $settings['endpoint'] ?? '',
            $settings['prefix'] ?? 'backups/',
        );
    }

    public function put( string $source_path, string $destination ): string {
        $key  = $this->prefix . basename( $destination );
        $body = file_get_contents( $source_path );

        if ( $body === false ) {
            throw new RuntimeException( "Cannot read file for S3 upload: {$source_path}" );
        }

        $url     = $this->build_url( $key );
        $headers = $this->sign_request( 'PUT', $key, $body );

        $response = wp_remote_request( $url, [
            'method'  => 'PUT',
            'headers' => $headers,
            'body'    => $body,
            'timeout' => 300,
        ]);

        if ( is_wp_error( $response ) ) {
            throw new RuntimeException( 'S3 upload failed: ' . $response->get_error_message() );
        }

        $code = wp_remote_retrieve_response_code( $response );
        if ( $code < 200 || $code >= 300 ) {
            throw new RuntimeException( "S3 upload returned HTTP {$code}: " . wp_remote_retrieve_body( $response ) );
        }

        return $key;
    }

    public function get( string $identifier, string $destination ): bool {
        $key     = $this->normalize_key( $identifier );
        $url     = $this->build_url( $key );
        $headers = $this->sign_request( 'GET', $key );

        $response = wp_remote_get( $url, [
            'headers' => $headers,
            'timeout' => 300,
            'stream'  => true,
            'filename' => $destination,
        ]);

        if ( is_wp_error( $response ) ) {
            return false;
        }

        return wp_remote_retrieve_response_code( $response ) === 200;
    }

    public function delete( string $identifier ): bool {
        $key     = $this->normalize_key( $identifier );
        $url     = $this->build_url( $key );
        $headers = $this->sign_request( 'DELETE', $key );

        $response = wp_remote_request( $url, [
            'method'  => 'DELETE',
            'headers' => $headers,
            'timeout' => 30,
        ]);

        if ( is_wp_error( $response ) ) {
            return false;
        }

        $code = wp_remote_retrieve_response_code( $response );
        return $code === 204 || $code === 200 || $code === 404;
    }

    public function exists( string $identifier ): bool {
        $key     = $this->normalize_key( $identifier );
        $url     = $this->build_url( $key );
        $headers = $this->sign_request( 'HEAD', $key );

        $response = wp_remote_request( $url, [
            'method'  => 'HEAD',
            'headers' => $headers,
            'timeout' => 15,
        ]);

        if ( is_wp_error( $response ) ) {
            return false;
        }

        return wp_remote_retrieve_response_code( $response ) === 200;
    }

    public function list_backups(): array {
        $url     = $this->build_url( '' ) . '?list-type=2&prefix=' . urlencode( $this->prefix );
        $headers = $this->sign_request( 'GET', '', '', $url );

        $response = wp_remote_get( $url, [
            'headers' => $headers,
            'timeout' => 30,
        ]);

        if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) {
            return [];
        }

        $xml = simplexml_load_string( wp_remote_retrieve_body( $response ) );
        if ( $xml === false ) {
            return [];
        }

        $backups = [];
        foreach ( $xml->Contents as $object ) {
            $key  = (string) $object->Key;
            $name = str_replace( $this->prefix, '', $key );

            // Only list backup files.
            $ext = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
            if ( ! in_array( $ext, [ 'zip', 'smbackup' ], true ) ) {
                continue;
            }

            $backups[] = [
                'name'     => $name,
                'size'     => (int) $object->Size,
                'modified' => strtotime( (string) $object->LastModified ),
            ];
        }

        usort( $backups, static fn( $a, $b ) => $b['modified'] <=> $a['modified'] );
        return $backups;
    }

    public function available_space(): ?int {
        return null; // S3 has effectively unlimited space.
    }

    /**
     * Build the full URL for an S3 object.
     */
    private function build_url( string $key ): string {
        if ( $this->endpoint !== '' ) {
            return rtrim( $this->endpoint, '/' ) . '/' . $this->bucket . '/' . ltrim( $key, '/' );
        }

        return "https://{$this->bucket}.s3.{$this->region}.amazonaws.com/" . ltrim( $key, '/' );
    }

    /**
     * Normalize a storage identifier to an S3 key.
     */
    private function normalize_key( string $identifier ): string {
        if ( str_starts_with( $identifier, $this->prefix ) ) {
            return $identifier;
        }
        return $this->prefix . basename( $identifier );
    }

    /**
     * Sign an S3 request using AWS Signature Version 4.
     *
     * This is a simplified implementation that covers the common cases.
     *
     * @return array<string, string> Headers to include in the request.
     */
    private function sign_request( string $method, string $key, string $body = '', string $full_url = '' ): array {
        $date      = gmdate( 'Ymd\THis\Z' );
        $date_short = gmdate( 'Ymd' );
        $host      = $this->endpoint !== ''
            ? wp_parse_url( $this->endpoint, PHP_URL_HOST )
            : "{$this->bucket}.s3.{$this->region}.amazonaws.com";

        $content_hash = hash( 'sha256', $body );
        $scope        = "{$date_short}/{$this->region}/s3/aws4_request";

        // Canonical request.
        $canonical_uri = '/' . ltrim( $key, '/' );
        if ( $this->endpoint !== '' ) {
            $canonical_uri = '/' . $this->bucket . $canonical_uri;
        }

        $canonical_headers = "host:{$host}\nx-amz-content-sha256:{$content_hash}\nx-amz-date:{$date}\n";
        $signed_headers    = 'host;x-amz-content-sha256;x-amz-date';

        $canonical_request = implode( "\n", [
            $method,
            $canonical_uri,
            '', // query string (empty for PUT/DELETE).
            $canonical_headers,
            $signed_headers,
            $content_hash,
        ]);

        // String to sign.
        $string_to_sign = "AWS4-HMAC-SHA256\n{$date}\n{$scope}\n" . hash( 'sha256', $canonical_request );

        // Signing key.
        $date_key      = hash_hmac( 'sha256', $date_short, "AWS4{$this->secret_key}", true );
        $region_key    = hash_hmac( 'sha256', $this->region, $date_key, true );
        $service_key   = hash_hmac( 'sha256', 's3', $region_key, true );
        $signing_key   = hash_hmac( 'sha256', 'aws4_request', $service_key, true );

        $signature = hash_hmac( 'sha256', $string_to_sign, $signing_key );

        return [
            'Authorization'        => "AWS4-HMAC-SHA256 Credential={$this->access_key}/{$scope}, SignedHeaders={$signed_headers}, Signature={$signature}",
            'x-amz-date'           => $date,
            'x-amz-content-sha256' => $content_hash,
            'Host'                 => $host,
        ];
    }
}
