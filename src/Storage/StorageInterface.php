<?php
/**
 * Contract for backup storage adapters.
 *
 * Implementations may store backups on local disk, AWS S3, Google Drive, etc.
 * All methods work with file paths rather than file contents to support
 * multi-GB files without memory issues.
 *
 * @package SiteMigrator\Storage
 */

declare(strict_types=1);

namespace SiteMigrator\Storage;

interface StorageInterface {

    /**
     * Store a file in the backup storage.
     *
     * @param string $source_path Absolute path to the file to store.
     * @param string $destination Relative path/name in the storage backend.
     * @return string The final storage identifier (path, URL, key, etc.).
     */
    public function put( string $source_path, string $destination ): string;

    /**
     * Retrieve a file from the backup storage.
     *
     * @param string $identifier  Storage identifier returned by put().
     * @param string $destination Absolute local path to write the file to.
     * @return bool True on success.
     */
    public function get( string $identifier, string $destination ): bool;

    /**
     * Delete a file from the backup storage.
     *
     * @param string $identifier Storage identifier.
     * @return bool True if deleted (or didn't exist).
     */
    public function delete( string $identifier ): bool;

    /**
     * Check if a file exists in the storage.
     *
     * @param string $identifier Storage identifier.
     * @return bool
     */
    public function exists( string $identifier ): bool;

    /**
     * List all backup files in the storage.
     *
     * @return array<int, array{name: string, size: int, modified: int}>
     */
    public function list_backups(): array;

    /**
     * Get the available space in the storage backend (in bytes).
     *
     * @return int|null Bytes available, or null if unknown.
     */
    public function available_space(): ?int;
}
