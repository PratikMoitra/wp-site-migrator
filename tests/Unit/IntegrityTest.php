<?php
/**
 * Unit tests for the Integrity module.
 */

declare(strict_types=1);

namespace SiteMigrator\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiteMigrator\Security\Integrity;

final class IntegrityTest extends TestCase {

    private string $key;

    protected function setUp(): void {
        $this->key = random_bytes( 32 );
    }

    public function test_sign_and_verify(): void {
        $data = 'Important backup data.';
        $hmac = Integrity::sign( $data, $this->key );

        $this->assertNotEmpty( $hmac );
        $this->assertTrue( Integrity::verify( $data, $hmac, $this->key ) );
    }

    public function test_verify_fails_with_tampered_data(): void {
        $data = 'Original data.';
        $hmac = Integrity::sign( $data, $this->key );

        $this->assertFalse( Integrity::verify( 'Tampered data.', $hmac, $this->key ) );
    }

    public function test_verify_fails_with_wrong_key(): void {
        $data      = 'Sensitive payload.';
        $hmac      = Integrity::sign( $data, $this->key );
        $wrong_key = random_bytes( 32 );

        $this->assertFalse( Integrity::verify( $data, $hmac, $wrong_key ) );
    }

    public function test_sign_file_and_verify_file(): void {
        $tmp = tempnam( sys_get_temp_dir(), 'sm_integrity_test_' );

        try {
            file_put_contents( $tmp, str_repeat( 'Testing integrity check. ', 10000 ) );

            $hmac = Integrity::sign_file( $tmp, $this->key );
            $this->assertNotEmpty( $hmac );
            $this->assertTrue( Integrity::verify_file( $tmp, $hmac, $this->key ) );

            // Tamper with the file.
            file_put_contents( $tmp, 'tampered', FILE_APPEND );
            $this->assertFalse( Integrity::verify_file( $tmp, $hmac, $this->key ) );
        } finally {
            @unlink( $tmp );
        }
    }

    public function test_create_and_verify_manifest(): void {
        $files = [];
        $paths = [];

        try {
            for ( $i = 0; $i < 3; $i++ ) {
                $tmp = tempnam( sys_get_temp_dir(), "sm_manifest_{$i}_" );
                file_put_contents( $tmp, "File content #{$i}" );
                $files["file_{$i}"] = $tmp;
                $paths[]            = $tmp;
            }

            $manifest = Integrity::create_manifest( $files, $this->key );
            $this->assertCount( 3, $manifest );

            $result = Integrity::verify_manifest( $manifest, $files, $this->key );
            $this->assertTrue( $result['valid'] );
            $this->assertEmpty( $result['failures'] );

            // Tamper with one file.
            file_put_contents( $paths[1], 'tampered!' );
            $result = Integrity::verify_manifest( $manifest, $files, $this->key );
            $this->assertFalse( $result['valid'] );
            $this->assertCount( 1, $result['failures'] );
        } finally {
            foreach ( $paths as $p ) {
                @unlink( $p );
            }
        }
    }

    public function test_verify_manifest_missing_file(): void {
        $manifest = [ 'missing' => 'abc123' ];
        $files    = []; // No files provided.

        $result = Integrity::verify_manifest( $manifest, $files, $this->key );
        $this->assertFalse( $result['valid'] );
        $this->assertStringContainsString( 'Missing file', $result['failures'][0] );
    }

    public function test_sign_file_nonexistent_throws(): void {
        $this->expectException( \RuntimeException::class );
        Integrity::sign_file( '/nonexistent/file.txt', $this->key );
    }

    public function test_hmac_is_hex_encoded(): void {
        $hmac = Integrity::sign( 'test', $this->key );
        $this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $hmac ); // SHA-256 = 64 hex chars.
    }
}
