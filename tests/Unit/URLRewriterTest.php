<?php
/**
 * Unit tests for the URLRewriter module.
 */

declare(strict_types=1);

namespace SiteMigrator\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiteMigrator\Migration\URLRewriter;

final class URLRewriterTest extends TestCase {

    public function test_rewrite_simple_urls(): void {
        $sql = $this->create_temp_sql( implode( "\n", [
            "INSERT INTO wp_options VALUES ('siteurl', 'https://production.example.com');",
            "INSERT INTO wp_options VALUES ('home', 'https://production.example.com');",
            "INSERT INTO wp_options VALUES ('other', 'https://other.com');",
        ]));

        try {
            $count = URLRewriter::rewrite_sql_file(
                $sql,
                'https://production.example.com',
                'https://staging.example.com'
            );

            $this->assertGreaterThan( 0, $count );

            $content = file_get_contents( $sql );
            $this->assertStringContainsString( 'staging.example.com', $content );
            $this->assertStringNotContainsString( 'production.example.com', $content );
            $this->assertStringContainsString( 'other.com', $content ); // Untouched.
        } finally {
            @unlink( $sql );
        }
    }

    public function test_rewrite_json_escaped_urls(): void {
        $json_url = str_replace( '/', '\\/', 'https://production.example.com/wp-content' );
        $sql = $this->create_temp_sql(
            "INSERT INTO wp_postmeta VALUES (1, 'data', '{\"url\":\"{$json_url}\"}');"
        );

        try {
            URLRewriter::rewrite_sql_file(
                $sql,
                'https://production.example.com',
                'https://staging.example.com'
            );

            $content = file_get_contents( $sql );
            $expected_json = str_replace( '/', '\\/', 'https://staging.example.com' );
            $this->assertStringContainsString( $expected_json, $content );
        } finally {
            @unlink( $sql );
        }
    }

    public function test_same_url_returns_zero(): void {
        $sql = $this->create_temp_sql( "INSERT INTO wp_options VALUES ('siteurl', 'https://same.com');" );

        try {
            $count = URLRewriter::rewrite_sql_file( $sql, 'https://same.com', 'https://same.com' );
            $this->assertSame( 0, $count );
        } finally {
            @unlink( $sql );
        }
    }

    public function test_serialized_length_fix(): void {
        // s:35:"https://production.example.com/path" — after URL change, length must update.
        $sql = $this->create_temp_sql(
            "INSERT INTO wp_options VALUES ('data', 's:35:\"https://production.example.com/path\";');"
        );

        try {
            URLRewriter::rewrite_sql_file(
                $sql,
                'https://production.example.com',
                'https://staging.example.com'
            );

            $content = file_get_contents( $sql );
            // New URL is "https://staging.example.com/path" = 32 chars.
            $this->assertStringContainsString( 's:32:"https://staging.example.com/path"', $content );
        } finally {
            @unlink( $sql );
        }
    }

    private function create_temp_sql( string $content ): string {
        $tmp = tempnam( sys_get_temp_dir(), 'sm_url_test_' );
        file_put_contents( $tmp, $content );
        return $tmp;
    }
}
