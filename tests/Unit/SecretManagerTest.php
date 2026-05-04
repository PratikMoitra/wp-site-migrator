<?php
/**
 * Unit tests for the SecretManager module.
 */

declare(strict_types=1);

namespace SiteMigrator\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiteMigrator\Security\SecretManager;

final class SecretManagerTest extends TestCase {

    public function test_generate_unique_id_is_hex(): void {
        $id = SecretManager::generate_unique_id( 16 );
        $this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $id );
    }

    public function test_generate_unique_id_is_unique(): void {
        $ids = [];
        for ( $i = 0; $i < 100; $i++ ) {
            $ids[] = SecretManager::generate_unique_id();
        }
        $this->assertCount( 100, array_unique( $ids ), 'Generated IDs should be unique.' );
    }

    public function test_generate_unique_id_custom_length(): void {
        $id = SecretManager::generate_unique_id( 4 );
        $this->assertSame( 8, strlen( $id ) ); // 4 bytes = 8 hex chars.
    }
}
