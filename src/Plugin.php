<?php
/**
 * Main Plugin orchestrator — singleton that wires all subsystems together.
 *
 * @package SiteMigrator
 */

declare(strict_types=1);

namespace SiteMigrator;

use SiteMigrator\Admin\AdminPage;
use SiteMigrator\Admin\RestController;
use SiteMigrator\Backup\BackupManager;
use SiteMigrator\Security\AccessControl;
use SiteMigrator\Security\SecretManager;
use SiteMigrator\Storage\LocalStorage;

final class Plugin {

    private static ?self $instance = null;
    private bool $booted = false;

    private function __construct() {}

    public static function get_instance(): self {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Wire all hooks and subsystems.
     */
    public function boot(): void {
        if ( $this->booted ) {
            return;
        }
        $this->booted = true;

        // Ensure the secret key exists on first run.
        SecretManager::ensure_secret_key();

        // Ensure backup directory exists with proper protections.
        $this->ensure_backup_directory();

        // Register admin hooks.
        if ( is_admin() ) {
            $admin = new AdminPage();
            $admin->register();
        }

        // Register REST API endpoints (available in admin AND cron/CLI contexts).
        add_action( 'rest_api_init', static function (): void {
            $controller = new RestController(
                new BackupManager( new LocalStorage( self::backup_dir() ) ),
                new AccessControl()
            );
            $controller->register_routes();
        });

        // Register WP-CLI commands when running in CLI mode.
        if ( defined( 'WP_CLI' ) && \WP_CLI ) {
            $this->register_cli_commands();
        }

        // Register uninstall hook.
        register_uninstall_hook( FLAVOR_MIGRATOR_FILE, [ self::class, 'uninstall' ] );
    }

    /**
     * Get the backup storage directory (inside wp-content, with a randomized name).
     */
    public static function backup_dir(): string {
        $dir = WP_CONTENT_DIR . DIRECTORY_SEPARATOR . 'sm-backups';
        return $dir;
    }

    /**
     * Create and protect the backup directory.
     */
    private function ensure_backup_directory(): void {
        $dir = self::backup_dir();

        if ( ! is_dir( $dir ) ) {
            wp_mkdir_p( $dir );
        }

        // Write an index.php to prevent directory listing.
        $index_file = $dir . DIRECTORY_SEPARATOR . 'index.php';
        if ( ! file_exists( $index_file ) ) {
            file_put_contents( $index_file, "<?php\n// Silence is golden.\n", LOCK_EX );
        }

        // Write .htaccess to block direct access (Apache).
        $htaccess_file = $dir . DIRECTORY_SEPARATOR . '.htaccess';
        if ( ! file_exists( $htaccess_file ) ) {
            file_put_contents(
                $htaccess_file,
                "Order deny,allow\nDeny from all\n",
                LOCK_EX
            );
        }
    }

    /**
     * Register WP-CLI commands.
     */
    private function register_cli_commands(): void {
        \WP_CLI::add_command( 'site-migrator export', function ( array $args, array $assoc_args ): void {
            $manager = new BackupManager( new LocalStorage( self::backup_dir() ) );

            \WP_CLI::log( 'Starting full-site export...' );

            try {
                $result = $manager->export([
                    'include_database' => ! ( $assoc_args['no-db'] ?? false ),
                    'include_media'    => ! ( $assoc_args['no-media'] ?? false ),
                    'include_plugins'  => ! ( $assoc_args['no-plugins'] ?? false ),
                    'include_themes'   => ! ( $assoc_args['no-themes'] ?? false ),
                    'encrypt'          => (bool) ( $assoc_args['encrypt'] ?? false ),
                ]);

                \WP_CLI::success( sprintf( 'Export complete: %s (%s)', $result['filename'], size_format( $result['size'] ) ) );
            } catch ( \Throwable $e ) {
                \WP_CLI::error( $e->getMessage() );
            }
        });

        \WP_CLI::add_command( 'site-migrator import', function ( array $args, array $assoc_args ): void {
            if ( empty( $args[0] ) ) {
                \WP_CLI::error( 'Please provide the backup file path.' );
            }

            $manager = new BackupManager( new LocalStorage( self::backup_dir() ) );

            \WP_CLI::log( 'Starting import...' );
            \WP_CLI::confirm( 'This will OVERWRITE the current site. Continue?' );

            try {
                $manager->import( $args[0], $assoc_args['password'] ?? null );
                \WP_CLI::success( 'Import complete. Please flush caches and verify.' );
            } catch ( \Throwable $e ) {
                \WP_CLI::error( $e->getMessage() );
            }
        });
    }

    /**
     * Clean up on plugin uninstall.
     */
    public static function uninstall(): void {
        delete_option( 'sm_secret_key' );
        delete_option( 'sm_settings' );
        // Note: We intentionally do NOT delete backups on uninstall for safety.
    }

    // Prevent cloning and unserialization.
    private function __clone() {}
    public function __wakeup(): never {
        throw new \RuntimeException( 'Cannot unserialize singleton.' );
    }
}
