<?php
/**
 * Local filesystem storage adapter.
 *
 * Stores backup archives in a protected directory within wp-content.
 *
 * @package SiteMigrator\Storage
 */

declare(strict_types=1);

namespace SiteMigrator\Storage;

use RuntimeException;

final class LocalStorage implements StorageInterface {

    public function __construct(
        private readonly string $base_dir
    ) {
        if ( ! is_dir( $this->base_dir ) ) {
            throw new RuntimeException( "Storage directory does not exist: {$this->base_dir}" );
        }
    }

    public function put( string $source_path, string $destination ): string {
        $target = $this->resolve( $destination );

        // Ensure the parent directory exists.
        $parent = dirname( $target );
        if ( ! is_dir( $parent ) ) {
            wp_mkdir_p( $parent );
        }

        if ( ! copy( $source_path, $target ) ) {
            throw new RuntimeException( "Failed to store backup: {$source_path} -> {$target}" );
        }

        // Restrict file permissions (owner read/write only).
        chmod( $target, 0600 );

        return $destination;
    }

    public function get( string $identifier, string $destination ): bool {
        $source = $this->resolve( $identifier );

        if ( ! file_exists( $source ) ) {
            return false;
        }

        return copy( $source, $destination );
    }

    public function delete( string $identifier ): bool {
        $path = $this->resolve( $identifier );

        if ( ! file_exists( $path ) ) {
            return true; // Already gone.
        }

        return unlink( $path );
    }

    public function exists( string $identifier ): bool {
        return file_exists( $this->resolve( $identifier ) );
    }

    public function list_backups(): array {
        $backups = [];

        $iterator = new \DirectoryIterator( $this->base_dir );
        foreach ( $iterator as $file ) {
            if ( $file->isDot() || $file->isDir() ) {
                continue;
            }

            // Only list backup files (skip index.php, .htaccess, etc.).
            $ext = strtolower( $file->getExtension() );
            if ( ! in_array( $ext, [ 'zip', 'smbackup' ], true ) ) {
                continue;
            }

            $backups[] = [
                'name'     => $file->getFilename(),
                'size'     => $file->getSize(),
                'modified' => $file->getMTime(),
            ];
        }

        // Sort by modified time (newest first).
        usort( $backups, static fn( array $a, array $b ) => $b['modified'] <=> $a['modified'] );

        return $backups;
    }

    public function available_space(): ?int {
        $free = disk_free_space( $this->base_dir );
        return $free !== false ? (int) $free : null;
    }

    /**
     * Resolve a relative identifier to an absolute path within the base directory.
     *
     * Prevents path traversal attacks.
     *
     * @param string $identifier Relative path.
     * @return string Absolute path.
     * @throws RuntimeException If the resolved path escapes the base directory.
     */
    private function resolve( string $identifier ): string {
        // Sanitize: strip any path traversal attempts.
        $sanitized = basename( $identifier );
        $absolute  = $this->base_dir . DIRECTORY_SEPARATOR . $sanitized;

        // Double-check the resolved path is within our directory.
        $real_base = realpath( $this->base_dir );
        $real_path = realpath( dirname( $absolute ) );

        if ( $real_base === false || $real_path === false || ! str_starts_with( $real_path, $real_base ) ) {
            throw new RuntimeException( 'Path traversal detected in storage identifier.' );
        }

        return $absolute;
    }
}
