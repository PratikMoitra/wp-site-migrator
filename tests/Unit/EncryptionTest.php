<?php
/**
 * Unit tests for the Encryption module.
 */

declare(strict_types=1);

namespace SiteMigrator\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiteMigrator\Security\Encryption;

final class EncryptionTest extends TestCase {

    private string $key;

    protected function setUp(): void {
        $this->key = random_bytes( 32 );
    }

    public function test_encrypt_decrypt_roundtrip(): void {
        $plaintext  = 'The quick brown fox jumps over the lazy dog.';
        $ciphertext = Encryption::encrypt( $plaintext, $this->key );

        // Ciphertext should be different from plaintext.
        $this->assertNotEquals( $plaintext, $ciphertext );

        // Decryption should return original plaintext.
        $decrypted = Encryption::decrypt( $ciphertext, $this->key );
        $this->assertSame( $plaintext, $decrypted );
    }

    public function test_encrypt_produces_different_ciphertext_each_time(): void {
        $plaintext = 'Same input, different output.';

        $ct1 = Encryption::encrypt( $plaintext, $this->key );
        $ct2 = Encryption::encrypt( $plaintext, $this->key );

        // Due to random nonces, ciphertext should differ.
        $this->assertNotEquals( $ct1, $ct2 );

        // But both should decrypt to the same plaintext.
        $this->assertSame( $plaintext, Encryption::decrypt( $ct1, $this->key ) );
        $this->assertSame( $plaintext, Encryption::decrypt( $ct2, $this->key ) );
    }

    public function test_wrong_key_fails_decryption(): void {
        $plaintext  = 'Secret message.';
        $ciphertext = Encryption::encrypt( $plaintext, $this->key );

        $wrong_key = random_bytes( 32 );

        $this->expectException( \RuntimeException::class );
        $this->expectExceptionMessageMatches( '/tampered|incorrect/' );

        Encryption::decrypt( $ciphertext, $wrong_key );
    }

    public function test_tampered_ciphertext_fails(): void {
        $plaintext  = 'Do not tamper.';
        $ciphertext = Encryption::encrypt( $plaintext, $this->key );

        // Flip a byte in the ciphertext.
        $tampered = $ciphertext;
        $tampered[ strlen( $tampered ) - 1 ] = chr( ord( $tampered[ strlen( $tampered ) - 1 ] ) ^ 0xFF );

        $this->expectException( \RuntimeException::class );
        Encryption::decrypt( $tampered, $this->key );
    }

    public function test_short_payload_rejected(): void {
        $this->expectException( \RuntimeException::class );
        $this->expectExceptionMessageMatches( '/too short/' );

        Encryption::decrypt( 'short', $this->key );
    }

    public function test_invalid_key_length_rejected(): void {
        $this->expectException( \RuntimeException::class );
        $this->expectExceptionMessageMatches( '/exactly 32 bytes/' );

        Encryption::encrypt( 'test', 'too-short-key' );
    }

    public function test_derive_key_produces_consistent_output(): void {
        $passphrase = 'my-secret-passphrase';

        $result1 = Encryption::derive_key( $passphrase );
        // Re-derive with the same salt.
        $result2 = Encryption::derive_key( $passphrase, $result1['salt'] );

        $this->assertSame( $result1['key'], $result2['key'] );
        $this->assertSame( $result1['salt'], $result2['salt'] );
    }

    public function test_derive_key_different_salts_produce_different_keys(): void {
        $passphrase = 'my-secret-passphrase';

        $result1 = Encryption::derive_key( $passphrase );
        $result2 = Encryption::derive_key( $passphrase ); // New salt generated.

        $this->assertNotEquals( $result1['key'], $result2['key'] );
    }

    public function test_file_encryption_roundtrip(): void {
        $tmp_dir    = sys_get_temp_dir();
        $input      = $tmp_dir . '/sm_test_input_' . bin2hex( random_bytes( 4 ) );
        $encrypted  = $tmp_dir . '/sm_test_enc_' . bin2hex( random_bytes( 4 ) );
        $decrypted  = $tmp_dir . '/sm_test_dec_' . bin2hex( random_bytes( 4 ) );

        try {
            // Create a test file with known content.
            $content = str_repeat( 'ABCDEFGHIJ', 100_000 ); // ~1 MB.
            file_put_contents( $input, $content );

            // Encrypt.
            Encryption::encrypt_file( $input, $encrypted, $this->key, 64 * 1024 );

            // Encrypted file should be different.
            $this->assertNotEquals( $content, file_get_contents( $encrypted ) );

            // Verify magic header.
            $header = file_get_contents( $encrypted, false, null, 0, 6 );
            $this->assertSame( "SMENC\x01", $header );

            // Decrypt.
            Encryption::decrypt_file( $encrypted, $decrypted, $this->key );

            // Should match original.
            $this->assertSame( $content, file_get_contents( $decrypted ) );
        } finally {
            @unlink( $input );
            @unlink( $encrypted );
            @unlink( $decrypted );
        }
    }

    public function test_empty_plaintext(): void {
        // Edge case: encrypting empty string should work.
        $ciphertext = Encryption::encrypt( '', $this->key );
        $this->assertNotEmpty( $ciphertext );

        $decrypted = Encryption::decrypt( $ciphertext, $this->key );
        $this->assertSame( '', $decrypted );
    }

    public function test_binary_data(): void {
        $binary = random_bytes( 1024 );

        $ciphertext = Encryption::encrypt( $binary, $this->key );
        $decrypted  = Encryption::decrypt( $ciphertext, $this->key );

        $this->assertSame( $binary, $decrypted );
    }
}
