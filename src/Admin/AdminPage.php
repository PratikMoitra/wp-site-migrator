<?php
/**
 * WordPress Admin page registration for WP Site Migrator.
 *
 * @package SiteMigrator\Admin
 */

declare(strict_types=1);

namespace SiteMigrator\Admin;

use SiteMigrator\Security\AccessControl;

final class AdminPage {

    private const MENU_SLUG = 'wp-site-migrator';

    /**
     * Register admin hooks.
     */
    public function register(): void {
        add_action( 'admin_menu', [ $this, 'add_menu_page' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
    }

    /**
     * Add the plugin menu page.
     */
    public function add_menu_page(): void {
        add_management_page(
            __( 'Site Migrator', 'wp-site-migrator' ),
            __( 'Site Migrator', 'wp-site-migrator' ),
            'export',
            self::MENU_SLUG,
            [ $this, 'render_page' ],
        );
    }

    /**
     * Enqueue admin scripts and styles.
     */
    public function enqueue_assets( string $hook ): void {
        if ( ! str_contains( $hook, self::MENU_SLUG ) ) {
            return;
        }

        wp_enqueue_style(
            'sm-admin',
            FLAVOR_MIGRATOR_URL . 'assets/css/admin.css',
            [],
            FLAVOR_MIGRATOR_VERSION
        );

        wp_enqueue_script(
            'sm-admin',
            FLAVOR_MIGRATOR_URL . 'assets/js/admin.js',
            [ 'wp-api-fetch', 'wp-i18n' ],
            FLAVOR_MIGRATOR_VERSION,
            true
        );

        wp_localize_script( 'sm-admin', 'smMigrator', [
            'restUrl'  => rest_url( 'site-migrator/v1/' ),
            'nonce'    => wp_create_nonce( 'wp_rest' ),
            'adminUrl' => admin_url(),
        ]);
    }

    /**
     * Render the admin page.
     */
    public function render_page(): void {
        if ( ! current_user_can( 'export' ) ) {
            wp_die( esc_html__( 'You do not have permission to access this page.', 'wp-site-migrator' ) );
        }

        ?>
        <div class="wrap" id="sm-migrator-app">
            <h1><?php esc_html_e( 'WP Site Migrator', 'wp-site-migrator' ); ?></h1>

            <!-- Environment Status Banner -->
            <div id="sm-env-banner" class="sm-env-banner">
                <span id="sm-env-badge" class="sm-env-badge">Loading...</span>
                <span id="sm-env-details"></span>
                <div class="sm-env-actions">
                    <button type="button" class="button button-small" id="sm-switch-staging"><?php esc_html_e( 'Switch to Staging', 'wp-site-migrator' ); ?></button>
                    <button type="button" class="button button-small" id="sm-switch-production"><?php esc_html_e( 'Switch to Production', 'wp-site-migrator' ); ?></button>
                </div>
            </div>

            <div class="sm-dashboard">
                <!-- Export Section -->
                <div class="sm-card" id="sm-export-card">
                    <h2><?php esc_html_e( 'Export Site', 'wp-site-migrator' ); ?></h2>
                    <p><?php esc_html_e( 'Create a backup of your site including database, media, plugins, and themes.', 'wp-site-migrator' ); ?></p>

                    <form id="sm-export-form">
                        <fieldset>
                            <label>
                                <input type="checkbox" name="include_database" value="1" checked>
                                <?php esc_html_e( 'Database', 'wp-site-migrator' ); ?>
                            </label>
                            <label>
                                <input type="checkbox" name="include_media" value="1" checked>
                                <?php esc_html_e( 'Media uploads', 'wp-site-migrator' ); ?>
                            </label>
                            <label>
                                <input type="checkbox" name="include_plugins" value="1" checked>
                                <?php esc_html_e( 'Plugins', 'wp-site-migrator' ); ?>
                            </label>
                            <label>
                                <input type="checkbox" name="include_themes" value="1" checked>
                                <?php esc_html_e( 'Themes', 'wp-site-migrator' ); ?>
                            </label>
                        </fieldset>

                        <fieldset>
                            <label>
                                <input type="checkbox" name="encrypt" value="1" id="sm-encrypt-toggle">
                                <?php esc_html_e( 'Encrypt backup', 'wp-site-migrator' ); ?>
                            </label>
                            <div id="sm-passphrase-field" style="display:none;">
                                <label for="sm-passphrase"><?php esc_html_e( 'Passphrase:', 'wp-site-migrator' ); ?></label>
                                <input type="password" id="sm-passphrase" name="passphrase" autocomplete="new-password">
                            </div>
                        </fieldset>

                        <button type="submit" class="button button-primary" id="sm-export-btn">
                            <?php esc_html_e( 'Export Site', 'wp-site-migrator' ); ?>
                        </button>

                        <div id="sm-export-progress" style="display:none;">
                            <progress max="100" value="0" id="sm-progress-bar"></progress>
                            <span id="sm-progress-text"></span>
                        </div>
                    </form>
                </div>

                <!-- Import Section -->
                <div class="sm-card" id="sm-import-card">
                    <h2><?php esc_html_e( 'Import Site', 'wp-site-migrator' ); ?></h2>
                    <p><?php esc_html_e( 'Restore your site from a backup file.', 'wp-site-migrator' ); ?></p>

                    <form id="sm-import-form" enctype="multipart/form-data">
                        <input type="file" name="backup_file" id="sm-backup-file" accept=".zip,.smbackup">
                        <div id="sm-import-passphrase-field" style="display:none;">
                            <label for="sm-import-passphrase"><?php esc_html_e( 'Passphrase:', 'wp-site-migrator' ); ?></label>
                            <input type="password" id="sm-import-passphrase" name="passphrase" autocomplete="off">
                        </div>
                        <button type="submit" class="button button-secondary" id="sm-import-btn">
                            <?php esc_html_e( 'Import Site', 'wp-site-migrator' ); ?>
                        </button>
                    </form>
                </div>

                <!-- Backups List -->
                <div class="sm-card" id="sm-backups-card">
                    <h2><?php esc_html_e( 'Existing Backups', 'wp-site-migrator' ); ?></h2>
                    <div id="sm-backups-list">
                        <p><?php esc_html_e( 'Loading...', 'wp-site-migrator' ); ?></p>
                    </div>
                </div>

                <!-- API Plugins & Dependencies -->
                <div class="sm-card" id="sm-plugins-card">
                    <h2><?php esc_html_e( 'API Plugins & Dependencies', 'wp-site-migrator' ); ?></h2>
                    <p><?php esc_html_e( 'Plugins that require API keys or environment-specific configuration. These are checked during import/export.', 'wp-site-migrator' ); ?></p>
                    <div id="sm-plugins-list">
                        <p><?php esc_html_e( 'Scanning...', 'wp-site-migrator' ); ?></p>
                    </div>
                </div>

                <!-- Payment Gateways Status -->
                <div class="sm-card" id="sm-gateways-card">
                    <h2><?php esc_html_e( 'Payment Gateways', 'wp-site-migrator' ); ?></h2>
                    <p><?php esc_html_e( 'Current payment gateway modes. Automatically switched when importing between staging and production.', 'wp-site-migrator' ); ?></p>
                    <div id="sm-gateways-list">
                        <p><?php esc_html_e( 'Loading...', 'wp-site-migrator' ); ?></p>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }
}
