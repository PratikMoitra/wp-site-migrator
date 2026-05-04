<?php
/**
 * WP REST API controller for backup operations.
 *
 * All endpoints require the 'export' capability and use WordPress nonces for
 * CSRF protection (handled automatically by wp-api-fetch when using X-WP-Nonce).
 *
 * @package SiteMigrator\Admin
 */

declare(strict_types=1);

namespace SiteMigrator\Admin;

use SiteMigrator\Backup\BackupManager;
use SiteMigrator\Migration\EnvironmentProfile;
use SiteMigrator\Migration\PluginDependencyDetector;
use SiteMigrator\Security\AccessControl;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_Error;

final class RestController extends WP_REST_Controller {

    protected $namespace = 'site-migrator/v1';

    public function __construct(
        private readonly BackupManager $backup_manager,
        private readonly AccessControl $access_control
    ) {}

    /**
     * Register all REST routes.
     */
    public function register_routes(): void {
        register_rest_route( $this->namespace, '/export', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ $this, 'handle_export' ],
            'permission_callback' => [ $this->access_control, 'rest_permission_check' ],
            'args'                => [
                'include_database' => [ 'type' => 'boolean', 'default' => true ],
                'include_media'    => [ 'type' => 'boolean', 'default' => true ],
                'include_plugins'  => [ 'type' => 'boolean', 'default' => true ],
                'include_themes'   => [ 'type' => 'boolean', 'default' => true ],
                'encrypt'          => [ 'type' => 'boolean', 'default' => false ],
                'passphrase'       => [ 'type' => 'string',  'default' => '' ],
            ],
        ]);

        register_rest_route( $this->namespace, '/backups', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ $this, 'handle_list_backups' ],
            'permission_callback' => [ $this->access_control, 'rest_permission_check' ],
        ]);

        register_rest_route( $this->namespace, '/backups/(?P<filename>[a-zA-Z0-9._-]+)', [
            'methods'             => WP_REST_Server::DELETABLE,
            'callback'            => [ $this, 'handle_delete_backup' ],
            'permission_callback' => [ $this->access_control, 'rest_permission_check' ],
            'args'                => [
                'filename' => [
                    'required'          => true,
                    'type'              => 'string',
                    'sanitize_callback' => 'sanitize_file_name',
                ],
            ],
        ]);

        register_rest_route( $this->namespace, '/status', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ $this, 'handle_status' ],
            'permission_callback' => [ $this->access_control, 'rest_permission_check' ],
        ]);

        // Environment profile endpoint.
        register_rest_route( $this->namespace, '/environment', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ $this, 'handle_environment' ],
            'permission_callback' => [ $this->access_control, 'rest_permission_check' ],
        ]);

        // Plugin dependency scan endpoint.
        register_rest_route( $this->namespace, '/plugins/scan', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ $this, 'handle_plugin_scan' ],
            'permission_callback' => [ $this->access_control, 'rest_permission_check' ],
        ]);

        // Switch environment mode (staging/production).
        register_rest_route( $this->namespace, '/environment/switch', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ $this, 'handle_environment_switch' ],
            'permission_callback' => [ $this->access_control, 'rest_permission_check' ],
            'args'                => [
                'target' => [ 'type' => 'string', 'required' => true, 'enum' => [ 'staging', 'production', 'local' ] ],
            ],
        ]);
    }

    /**
     * Handle export request.
     */
    public function handle_export( WP_REST_Request $request ): WP_REST_Response|WP_Error {
        try {
            $result = $this->backup_manager->export([
                'include_database' => $request->get_param( 'include_database' ),
                'include_media'    => $request->get_param( 'include_media' ),
                'include_plugins'  => $request->get_param( 'include_plugins' ),
                'include_themes'   => $request->get_param( 'include_themes' ),
                'encrypt'          => $request->get_param( 'encrypt' ),
                'passphrase'       => $request->get_param( 'passphrase' ),
            ]);

            return new WP_REST_Response([
                'success'  => true,
                'filename' => $result['filename'],
                'size'     => $result['size'],
                'size_hr'  => size_format( $result['size'] ),
                'encrypted' => $result['encrypted'],
            ], 200 );
        } catch ( \Throwable $e ) {
            return new WP_Error(
                'sm_export_failed',
                $e->getMessage(),
                [ 'status' => 500 ]
            );
        }
    }

    /**
     * Handle list backups request.
     */
    public function handle_list_backups( WP_REST_Request $request ): WP_REST_Response {
        $backups = $this->backup_manager->list_backups();

        $formatted = array_map( static fn( array $b ) => [
            'name'     => $b['name'],
            'size'     => $b['size'],
            'size_hr'  => size_format( $b['size'] ),
            'modified' => gmdate( 'c', $b['modified'] ),
        ], $backups );

        return new WP_REST_Response( $formatted, 200 );
    }

    /**
     * Handle delete backup request.
     */
    public function handle_delete_backup( WP_REST_Request $request ): WP_REST_Response|WP_Error {
        $filename = $request->get_param( 'filename' );

        $deleted = $this->backup_manager->delete_backup( $filename );

        if ( ! $deleted ) {
            return new WP_Error( 'sm_delete_failed', 'Failed to delete backup.', [ 'status' => 500 ] );
        }

        return new WP_REST_Response( [ 'success' => true ], 200 );
    }

    /**
     * Handle status check.
     */
    public function handle_status( WP_REST_Request $request ): WP_REST_Response {
        global $wp_version;

        return new WP_REST_Response([
            'plugin_version' => FLAVOR_MIGRATOR_VERSION,
            'wp_version'     => $wp_version,
            'php_version'    => PHP_VERSION,
            'max_upload'     => wp_max_upload_size(),
            'max_upload_hr'  => size_format( wp_max_upload_size() ),
            'environment'    => EnvironmentProfile::detect_environment(),
        ], 200 );
    }

    /**
     * Handle environment profile request — returns current environment snapshot
     * including payment gateway states and detected plugins.
     */
    public function handle_environment( WP_REST_Request $request ): WP_REST_Response {
        return new WP_REST_Response( EnvironmentProfile::capture(), 200 );
    }

    /**
     * Handle plugin dependency scan — returns all API-dependent plugins
     * and their configuration state.
     */
    public function handle_plugin_scan( WP_REST_Request $request ): WP_REST_Response {
        $plugins = PluginDependencyDetector::scan();

        // Group by type for the UI.
        $grouped = [];
        foreach ( $plugins as $p ) {
            $grouped[ $p['type'] ][] = $p;
        }

        return new WP_REST_Response([
            'plugins' => $plugins,
            'grouped' => $grouped,
            'summary' => [
                'total'      => count( $plugins ),
                'active'     => count( array_filter( $plugins, fn( $p ) => $p['active'] ) ),
                'configured' => count( array_filter( $plugins, fn( $p ) => $p['configured'] ) ),
            ],
        ], 200 );
    }

    /**
     * Handle environment switch — toggle between staging/production modes.
     * Switches payment gateways, emails, debug flags.
     */
    public function handle_environment_switch( WP_REST_Request $request ): WP_REST_Response|WP_Error {
        $target = $request->get_param( 'target' );

        try {
            $applied = EnvironmentProfile::apply_environment_defaults( $target );
            $recommendations = EnvironmentProfile::recommend_actions(
                EnvironmentProfile::capture(),
                $target
            );

            return new WP_REST_Response([
                'success'         => true,
                'target'          => $target,
                'actions_applied' => $applied,
                'recommendations' => $recommendations,
            ], 200 );
        } catch ( \Throwable $e ) {
            return new WP_Error( 'sm_switch_failed', $e->getMessage(), [ 'status' => 500 ] );
        }
    }
}
