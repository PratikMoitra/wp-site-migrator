<?php
/**
 * Backup orchestrator — coordinates export and import operations.
 *
 * Handles the full lifecycle: database dump → file collection → archiving →
 * optional encryption → integrity manifest → storage.
 *
 * @package SiteMigrator\Backup
 */

declare(strict_types=1);

namespace SiteMigrator\Backup;

use RuntimeException;
use SiteMigrator\Migration\ConfigSwapper;
use SiteMigrator\Migration\EnvironmentProfile;
use SiteMigrator\Migration\PluginDependencyDetector;
use SiteMigrator\Migration\URLRewriter;
use SiteMigrator\Security\Encryption;
use SiteMigrator\Security\Integrity;
use SiteMigrator\Security\SecretManager;
use SiteMigrator\Storage\StorageInterface;

final class BackupManager {

    public function __construct(
        private readonly StorageInterface $storage
    ) {}

    /**
     * Perform a full-site export.
     *
     * @param array{
     *   include_database?: bool,
     *   include_media?: bool,
     *   include_plugins?: bool,
     *   include_themes?: bool,
     *   encrypt?: bool,
     *   passphrase?: string,
     *   target_environment?: string,
     *   target_url?: string,
     *   progress_callback?: callable(string, int, int): void
     * } $options Export options.
     *
     * @return array{filename: string, size: int, encrypted: bool, manifest: array}
     * @throws RuntimeException On failure.
     */
    public function export( array $options = [] ): array {
        $include_db      = $options['include_database'] ?? true;
        $include_media   = $options['include_media'] ?? true;
        $include_plugins = $options['include_plugins'] ?? true;
        $include_themes  = $options['include_themes'] ?? true;
        $encrypt         = $options['encrypt'] ?? false;
        $passphrase      = $options['passphrase'] ?? '';
        $progress        = $options['progress_callback'] ?? null;

        // Create a temporary working directory.
        $work_dir = $this->create_temp_dir();

        try {
            $this->report_progress( $progress, 'Initializing export...', 0, 100 );

            // Step 1: Capture environment profile + plugin dependencies.
            $this->report_progress( $progress, 'Scanning environment & plugins...', 2, 100 );
            $env_profile = EnvironmentProfile::capture();

            // Step 2: Package metadata (includes environment profile).
            $package = $this->build_package_metadata( $options );
            $package['environment_profile'] = $env_profile;
            $package_file = $work_dir . DIRECTORY_SEPARATOR . 'package.json';
            file_put_contents( $package_file, wp_json_encode( $package, JSON_PRETTY_PRINT ), LOCK_EX );

            $this->report_progress( $progress, 'Package metadata created.', 5, 100 );

            // Step 2: Export database.
            $db_file = null;
            if ( $include_db ) {
                $this->report_progress( $progress, 'Exporting database...', 10, 100 );
                $db_exporter = new DatabaseExporter();
                $db_file     = $work_dir . DIRECTORY_SEPARATOR . 'database.sql';
                $db_exporter->export( $db_file );
                $this->report_progress( $progress, 'Database exported.', 30, 100 );
            }

            // Step 3: Collect files.
            $files_to_archive = [];

            if ( $include_media ) {
                $upload_dir = wp_upload_dir();
                if ( ! empty( $upload_dir['basedir'] ) && is_dir( $upload_dir['basedir'] ) ) {
                    $files_to_archive['uploads'] = $upload_dir['basedir'];
                }
            }

            if ( $include_plugins ) {
                $plugins_dir = WP_PLUGIN_DIR;
                if ( is_dir( $plugins_dir ) ) {
                    $files_to_archive['plugins'] = $plugins_dir;
                }
            }

            if ( $include_themes ) {
                $themes_dir = get_theme_root();
                if ( is_dir( $themes_dir ) ) {
                    $files_to_archive['themes'] = $themes_dir;
                }
            }

            $this->report_progress( $progress, 'Creating archive...', 40, 100 );

            // Step 4: Create ZIP archive.
            $archiver      = new Archiver();
            $archive_name  = SecretManager::generate_backup_filename();
            $archive_path  = $work_dir . DIRECTORY_SEPARATOR . $archive_name;

            $archiver->create( $archive_path, $files_to_archive, $package_file, $db_file );

            $this->report_progress( $progress, 'Archive created.', 70, 100 );

            // Step 5: Create integrity manifest.
            $secret_key = SecretManager::get_secret_key();
            $manifest   = [
                'archive' => Integrity::sign_file( $archive_path, $secret_key ),
                'version' => FLAVOR_MIGRATOR_VERSION,
                'created' => gmdate( 'c' ),
                'options' => $options,
            ];

            // Step 6: Optional encryption.
            if ( $encrypt && $passphrase !== '' ) {
                $this->report_progress( $progress, 'Encrypting backup...', 75, 100 );

                $key_data       = Encryption::derive_key( $passphrase );
                $encrypted_path = $archive_path . '.enc';

                Encryption::encrypt_file( $archive_path, $encrypted_path, $key_data['key'] );

                // Replace the archive with the encrypted version.
                unlink( $archive_path );
                rename( $encrypted_path, $archive_path );

                // Store the salt (NOT the key!) in the manifest.
                $manifest['encryption'] = [
                    'algorithm' => 'aes-256-gcm',
                    'kdf'       => 'pbkdf2-sha256',
                    'salt'      => base64_encode( $key_data['salt'] ),
                ];

                // Re-sign the encrypted archive.
                $manifest['archive'] = Integrity::sign_file( $archive_path, $secret_key );

                $this->report_progress( $progress, 'Backup encrypted.', 85, 100 );
            }

            // Step 7: Write manifest alongside the archive.
            $manifest_path = $archive_path . '.manifest.json';
            file_put_contents( $manifest_path, wp_json_encode( $manifest, JSON_PRETTY_PRINT ), LOCK_EX );

            // Step 8: Move to storage.
            $this->report_progress( $progress, 'Storing backup...', 90, 100 );
            $stored_name = $this->storage->put( $archive_path, basename( $archive_path ) );
            $this->storage->put( $manifest_path, basename( $manifest_path ) );

            $size = filesize( $archive_path );

            $this->report_progress( $progress, 'Export complete!', 100, 100 );

            return [
                'filename'  => $stored_name,
                'size'      => $size ?: 0,
                'encrypted' => $encrypt && $passphrase !== '',
                'manifest'  => $manifest,
            ];
        } finally {
            // Clean up temp directory.
            $this->remove_temp_dir( $work_dir );
        }
    }

    /**
     * Import a backup archive.
     *
     * @param string      $backup_path Path to the backup archive.
     * @param string|null $passphrase  Passphrase for encrypted backups.
     * @throws RuntimeException On failure.
     */
    public function import( string $backup_path, ?string $passphrase = null ): void {
        if ( ! file_exists( $backup_path ) ) {
            throw new RuntimeException( "Backup file not found: {$backup_path}" );
        }

        // Step 1: Look for and verify manifest.
        $manifest_path = $backup_path . '.manifest.json';
        if ( file_exists( $manifest_path ) ) {
            $manifest   = json_decode( file_get_contents( $manifest_path ), true );
            $secret_key = SecretManager::get_secret_key();

            if ( ! Integrity::verify_file( $backup_path, $manifest['archive'] ?? '', $secret_key ) ) {
                throw new RuntimeException(
                    'Backup integrity check FAILED. The archive may have been tampered with. Aborting import.'
                );
            }
        }

        // Step 2: Decrypt if needed.
        $work_dir     = $this->create_temp_dir();
        $archive_path = $backup_path;

        try {
            if ( isset( $manifest['encryption'] ) ) {
                if ( $passphrase === null || $passphrase === '' ) {
                    throw new RuntimeException( 'This backup is encrypted. Please provide a passphrase.' );
                }

                $salt     = base64_decode( $manifest['encryption']['salt'] );
                $key_data = Encryption::derive_key( $passphrase, $salt );

                $decrypted_path = $work_dir . DIRECTORY_SEPARATOR . 'decrypted.smbackup';
                Encryption::decrypt_file( $backup_path, $decrypted_path, $key_data['key'] );

                $archive_path = $decrypted_path;
            }

            // Step 3: Extract and apply.
            $archiver = new Archiver();
            $archiver->extract( $archive_path, $work_dir );

            // Step 4: Read package metadata and environment profile.
            $package_file = $work_dir . DIRECTORY_SEPARATOR . 'package.json';
            $package      = [];
            $env_profile  = [];
            if ( file_exists( $package_file ) ) {
                $package     = json_decode( file_get_contents( $package_file ), true ) ?? [];
                $env_profile = $package['environment_profile'] ?? [];
            }

            // Step 5: Plugin dependency check — log warnings.
            if ( ! empty( $env_profile['api_plugins'] ) ) {
                $dep_check = PluginDependencyDetector::compare( $env_profile['api_plugins'] );
                if ( ! empty( $dep_check['warnings'] ) ) {
                    foreach ( $dep_check['warnings'] as $warning ) {
                        if ( defined( 'WP_CLI' ) && \WP_CLI ) {
                            \WP_CLI::warning( $warning );
                        } else {
                            error_log( '[WP Site Migrator] ' . $warning );
                        }
                    }
                }
            }

            // Step 6: Import database if present.
            $db_file = $work_dir . DIRECTORY_SEPARATOR . 'database.sql';
            if ( file_exists( $db_file ) ) {
                // URL rewriting (source → target).
                $source_url = $package['site_url'] ?? '';
                $target_url = get_site_url();
                if ( $source_url !== '' && $source_url !== $target_url ) {
                    URLRewriter::rewrite_sql_file( $db_file, $source_url, $target_url );
                    // Also rewrite home_url if different.
                    $source_home = $package['home_url'] ?? '';
                    $target_home = get_home_url();
                    if ( $source_home !== '' && $source_home !== $source_url && $source_home !== $target_home ) {
                        URLRewriter::rewrite_sql_file( $db_file, $source_home, $target_home );
                    }
                }

                // Table prefix rewriting.
                $source_prefix = $package['table_prefix'] ?? 'wp_';
                $target_prefix = $GLOBALS['wpdb']->prefix ?? 'wp_';
                if ( $source_prefix !== $target_prefix ) {
                    ConfigSwapper::rewrite_table_prefix( $db_file, $source_prefix, $target_prefix );
                }

                $db_importer = new DatabaseImporter();
                $db_importer->import( $db_file );
            }

            // Step 7: Restore files.
            $this->restore_files( $work_dir );

            // Step 8: Apply environment-specific defaults.
            $target_env = EnvironmentProfile::detect_environment();
            $source_env = $env_profile['environment'] ?? 'unknown';

            if ( $source_env !== $target_env ) {
                $applied = EnvironmentProfile::apply_environment_defaults( $target_env );
                foreach ( $applied as $action ) {
                    if ( defined( 'WP_CLI' ) && \WP_CLI ) {
                        \WP_CLI::log( "  ✓ {$action}" );
                    } else {
                        error_log( '[WP Site Migrator] ' . $action );
                    }
                }
            }

            // Step 9: Flush caches.
            wp_cache_flush();

        } finally {
            $this->remove_temp_dir( $work_dir );
        }
    }

    /**
     * List available backups.
     *
     * @return array
     */
    public function list_backups(): array {
        return $this->storage->list_backups();
    }

    /**
     * Delete a backup.
     *
     * @param string $filename Backup filename.
     * @return bool
     */
    public function delete_backup( string $filename ): bool {
        // Delete both the archive and its manifest.
        $this->storage->delete( $filename . '.manifest.json' );
        return $this->storage->delete( $filename );
    }

    /**
     * Build package metadata.
     */
    private function build_package_metadata( array $options ): array {
        global $wp_version, $wpdb;

        return [
            'plugin_version' => FLAVOR_MIGRATOR_VERSION,
            'wp_version'     => $wp_version,
            'php_version'    => PHP_VERSION,
            'mysql_version'  => $wpdb->db_version(),
            'site_url'       => get_site_url(),
            'home_url'       => get_home_url(),
            'table_prefix'   => $wpdb->prefix,
            'active_plugins' => get_option( 'active_plugins', [] ),
            'active_theme'   => get_option( 'template' ),
            'multisite'      => is_multisite(),
            'created_at'     => gmdate( 'c' ),
            'export_options' => $options,
        ];
    }

    /**
     * Restore files from extracted archive to their correct locations.
     */
    private function restore_files( string $extracted_dir ): void {
        $mappings = [
            'uploads' => wp_upload_dir()['basedir'] ?? '',
            'plugins' => WP_PLUGIN_DIR,
            'themes'  => get_theme_root(),
        ];

        foreach ( $mappings as $key => $target_dir ) {
            $source_dir = $extracted_dir . DIRECTORY_SEPARATOR . $key;
            if ( ! is_dir( $source_dir ) || empty( $target_dir ) ) {
                continue;
            }

            $this->recursive_copy( $source_dir, $target_dir );
        }
    }

    /**
     * Recursively copy a directory.
     */
    private function recursive_copy( string $source, string $destination ): void {
        if ( ! is_dir( $destination ) ) {
            wp_mkdir_p( $destination );
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator( $source, \RecursiveDirectoryIterator::SKIP_DOTS ),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ( $iterator as $item ) {
            $target = $destination . DIRECTORY_SEPARATOR . $iterator->getSubPathname();

            if ( $item->isDir() ) {
                if ( ! is_dir( $target ) ) {
                    wp_mkdir_p( $target );
                }
            } else {
                copy( $item->getPathname(), $target );
            }
        }
    }

    /**
     * Create a secure temporary directory.
     */
    private function create_temp_dir(): string {
        $temp_dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sm_' . SecretManager::generate_unique_id( 8 );

        if ( ! mkdir( $temp_dir, 0700, true ) ) {
            throw new RuntimeException( "Failed to create temporary directory: {$temp_dir}" );
        }

        return $temp_dir;
    }

    /**
     * Recursively remove a temporary directory.
     */
    private function remove_temp_dir( string $dir ): void {
        if ( ! is_dir( $dir ) ) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator( $dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ( $iterator as $item ) {
            if ( $item->isDir() ) {
                rmdir( $item->getPathname() );
            } else {
                unlink( $item->getPathname() );
            }
        }

        rmdir( $dir );
    }

    /**
     * Report progress if a callback is provided.
     */
    private function report_progress( ?callable $callback, string $message, int $current, int $total ): void {
        if ( $callback !== null ) {
            $callback( $message, $current, $total );
        }
    }
}
