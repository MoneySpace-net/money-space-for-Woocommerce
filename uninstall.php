<?php
/**
 * Runs when the plugin is deleted from wp-admin (Plugins -> Delete).
 *
 * Settings and MoneySpace credentials are kept, so a store that installs the
 * plugin again keeps its configuration. The debug log table is removed (it can
 * hold order data), with its options and the plugin's scheduled events.
 *
 * @package MoneySpace
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

global $wpdb;

$moneyspace_logs_table = $wpdb->prefix . 'ms_logs';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix, no user input.
$wpdb->query( "DROP TABLE IF EXISTS `{$moneyspace_logs_table}`" );

delete_option( 'moneyspace_ms_logs_table_ready' );
delete_option( 'moneyspace_ms_logs_data_version' );
delete_option( 'moneyspace_files_cleanup' );

wp_clear_scheduled_hook( 'moneyspace_ms_logs_cleanup' );
wp_unschedule_hook( 'moneyspace_tmw_recheck' );
