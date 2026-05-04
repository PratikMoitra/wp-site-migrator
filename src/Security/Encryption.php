<?php
/**
 * AES-256-GCM encryption wrapper for backup archives.
 *
 * GCM mode provides both confidentiality AND authenticity (no need for separate HMAC
 * on the ciphertext). The 12-byte nonce is prepended to the ciphertext so it can be
 * extracted during decryption.
 *
 * Wire format: [12-byte nonce][16-byte GCM tag][ciphertext]
 *
 * @package SiteMigrator\Security
 */

declare(strict_types=1);

namespace SiteMigrator\Security;

use RuntimeException;

final class Encryption {

    private const CIPHER  = 'aes-256-gcm';
    private const NONCE_LEN = 12; // GCM recommended IV size.
    private const TAG_LEN   = 16; // GCM authentication tag size.
    private const KEY_LEN   = 32; // 256 bits.

    /**
     * Derive a 256-bit encryption key from a user-supplied passphrase.
     *
     * Uses PBKDF2-SHA256 with a random salt. The salt is returned alongside the key
     * so it can be stored in the archive manifest.
     *
     * @param string $passphrase User-supplied passphrase.
     * @param string|null $salt  Optional pre-existing salt (for decryption).
     * @return array{key: string, salt: string}
     */
    public static function derive_key( string $passphrase, ?string $salt = null ): array {
        self::assert_openssl();

        if ( $salt === null ) {
            $salt = random_bytes( 16 );
        }

        $key = hash_pbkdf2( 'sha256', $passphrase, $salt, iterations: 100_000, length: self::KEY_LEN, binary: true );

        return [
            'key'  => $key,
            'salt' => $salt,
        ];
    }

    /**
     * Encrypt a plaintext string.
     *
     * @param string $plaintext Data to encrypt.
     * @param string $key       32-byte encryption key.
     * @return string Wire-format ciphertext (nonce + tag + encrypted data).
     * @throws RuntimeException On encryption failure.
     */
    public static function encrypt( string $plaintext, string $key ): string {
        self::assert_openssl();
        self::assert_key_length( $key );

        $nonce = random_bytes( self::NONCE_LEN );
        $tag   = '';

        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            '', // No additional authenticated data.
            self::TAG_LEN
        );

        if ( $ciphertext === false ) {
            throw new RuntimeException( 'Encryption failed: ' . openssl_error_string() );
        }

        // Wire format: nonce || tag || ciphertext
        return $nonce . $tag . $ciphertext;
    }

    /**
     * Decrypt a wire-format ciphertext.
     *
     * @param string $payload Wire-format data (nonce + tag + ciphertext).
     * @param string $key     32-byte encryption key.
     * @return string Decrypted plaintext.
     * @throws RuntimeException On decryption/authentication failure.
     */
    public static function decrypt( string $payload, string $key ): string {
        self::assert_openssl();
        self::assert_key_length( $key );

        $min_len = self::NONCE_LEN + self::TAG_LEN + 1;
        if ( strlen( $payload ) < $min_len ) {
            throw new RuntimeException( 'Encrypted payload is too short to be valid.' );
        }

        $nonce      = substr( $payload, 0, self::NONCE_LEN );
        $tag        = substr( $payload, self::NONCE_LEN, self::TAG_LEN );
        $ciphertext = substr( $payload, self::NONCE_LEN + self::TAG_LEN );

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag
        );

        if ( $plaintext === false ) {
            throw new RuntimeException( 'Decryption failed: data may be tampered with or the key is incorrect.' );
        }

        return $plaintext;
    }

    /**
     * Encrypt a file in-place using streamed chunked encryption.
     *
     * Each chunk is independently encrypted with its own nonce, allowing random-access
     * decryption and memory-efficient processing of multi-GB files.
     *
     * @param string $input_path  Source file path.
     * @param string $output_path Destination file path.
     * @param string $key         32-byte encryption key.
     * @param int    $chunk_size  Chunk size in bytes (default 4 MB).
     * @throws RuntimeException On I/O or encryption failure.
     */
    public static function encrypt_file( string $input_path, string $output_path, string $key, int $chunk_size = 4 * 1024 * 1024 ): void {
        self::assert_openssl();
        self::assert_key_length( $key );

        $input  = fopen( $input_path, 'rb' );
        $output = fopen( $output_path, 'wb' );

        if ( $input === false || $output === false ) {
            throw new RuntimeException( "Cannot open files for encryption: {$input_path} -> {$output_path}" );
        }

        try {
            // Write a header so we know this is an encrypted archive.
            fwrite( $output, "SMENC\x01" ); // Magic bytes + version 1.
            fwrite( $output, pack( 'N', $chunk_size ) ); // 4-byte big-endian chunk size.

            while ( ! feof( $input ) ) {
                $chunk = fread( $input, $chunk_size );
                if ( $chunk === false || $chunk === '' ) {
                    break;
                }

                $encrypted = self::encrypt( $chunk, $key );
                // Write 4-byte length prefix so we know how much to read during decryption.
                fwrite( $output, pack( 'N', strlen( $encrypted ) ) );
                fwrite( $output, $encrypted );
            }
        } finally {
            fclose( $input );
            fclose( $output );
        }
    }

    /**
     * Decrypt a file that was encrypted with encrypt_file().
     *
     * @param string $input_path  Encrypted file path.
     * @param string $output_path Destination plaintext file path.
     * @param string $key         32-byte encryption key.
     * @throws RuntimeException On I/O, format, or decryption failure.
     */
    public static function decrypt_file( string $input_path, string $output_path, string $key ): void {
        self::assert_openssl();
        self::assert_key_length( $key );

        $input  = fopen( $input_path, 'rb' );
        $output = fopen( $output_path, 'wb' );

        if ( $input === false || $output === false ) {
            throw new RuntimeException( "Cannot open files for decryption: {$input_path} -> {$output_path}" );
        }

        try {
            // Verify magic header.
            $header = fread( $input, 6 );
            if ( $header !== "SMENC\x01" ) {
                throw new RuntimeException( 'Not a valid encrypted archive or unsupported version.' );
            }

            // Read chunk size (not used during decryption, but included for forward compatibility).
            fread( $input, 4 );

            while ( ! feof( $input ) ) {
                $len_bytes = fread( $input, 4 );
                if ( $len_bytes === false || strlen( $len_bytes ) < 4 ) {
                    break;
                }

                $encrypted_len = unpack( 'N', $len_bytes )[1];
                $encrypted     = fread( $input, $encrypted_len );

                if ( $encrypted === false || strlen( $encrypted ) !== $encrypted_len ) {
                    throw new RuntimeException( 'Truncated encrypted chunk detected.' );
                }

                $plaintext = self::decrypt( $encrypted, $key );
                fwrite( $output, $plaintext );
            }
        } finally {
            fclose( $input );
            fclose( $output );
        }
    }

    private static function assert_openssl(): void {
        if ( ! extension_loaded( 'openssl' ) ) {
            throw new RuntimeException( 'The OpenSSL PHP extension is required for encryption.' );
        }

        if ( ! in_array( self::CIPHER, openssl_get_cipher_methods(), true ) ) {
            throw new RuntimeException( 'AES-256-GCM cipher is not available in this OpenSSL build.' );
        }
    }

    private static function assert_key_length( string $key ): void {
        if ( strlen( $key ) !== self::KEY_LEN ) {
            throw new RuntimeException(
                sprintf( 'Encryption key must be exactly %d bytes, got %d.', self::KEY_LEN, strlen( $key ) )
            );
        }
    }
}
