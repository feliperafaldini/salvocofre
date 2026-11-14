<?php
/**
 * Uninstall routine.
 *
 * @package Salvocofre
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$salvocofre_options = array(
	'salvocofre_retention_count',
	'salvocofre_delete_backups_on_uninstall',
	'salvocofre_schedule_enabled',
	'salvocofre_schedule_frequency',
	'salvocofre_last_run',
	'salvocofre_last_result',
	'salvocofre_db_size_cache',
	'salvocofre_email_on_success',
	'salvocofre_backup_dir_name',
	'salvocofre_version',
);

$salvocofre_remove_backups = (bool) get_option( 'salvocofre_delete_backups_on_uninstall', false );
$salvocofre_dir_name       = (string) get_option( 'salvocofre_backup_dir_name', '' );

foreach ( $salvocofre_options as $salvocofre_option ) {
	delete_option( $salvocofre_option );
}

delete_transient( 'salvocofre_cron_lock' );
delete_transient( 'salvocofre_exposure_check' );
delete_transient( 'salvocofre_migration_retry' );
wp_clear_scheduled_hook( 'salvocofre_exposure_check' );

// Backups are only removed when the site owner explicitly opted in.
if ( ! $salvocofre_remove_backups ) {
	return;
}

require_once ABSPATH . 'wp-admin/includes/file.php';

// Only directories created by the plugin are removed as a whole.
$salvocofre_backup_dirs = array( WP_CONTENT_DIR . '/salvocofre-backups' );

if ( 1 === preg_match( '/^salvocofre-backups-[0-9a-f]{32}\z/', $salvocofre_dir_name ) ) {
	$salvocofre_backup_dirs[] = WP_CONTENT_DIR . '/' . $salvocofre_dir_name;
}

foreach ( $salvocofre_backup_dirs as $salvocofre_backup_dir ) {
	if ( ! is_dir( $salvocofre_backup_dir ) ) {
		continue;
	}

	if ( WP_Filesystem( false, $salvocofre_backup_dir, true ) ) {
		global $wp_filesystem;

		$wp_filesystem->delete( $salvocofre_backup_dir, true );
	}
}

// A directory chosen with SALVOCOFRE_BACKUP_DIR may hold other files: only the
// backup sets and the protection files written by the plugin are deleted.
if ( defined( 'SALVOCOFRE_BACKUP_DIR' ) && is_string( SALVOCOFRE_BACKUP_DIR ) && is_dir( SALVOCOFRE_BACKUP_DIR ) ) {
	$salvocofre_custom_dir = rtrim( SALVOCOFRE_BACKUP_DIR, '/\\' );
	$salvocofre_entries    = scandir( $salvocofre_custom_dir );

	foreach ( false === $salvocofre_entries ? array() : $salvocofre_entries as $salvocofre_entry ) {
		$salvocofre_is_set        = 1 === preg_match( '/^salvocofre-[0-9]{8}-[0-9]{6}(?:-[0-9]{1,2}|-[0-9a-f]{16,32})?\.(zip|sql)\z/', $salvocofre_entry );
		$salvocofre_is_protection = in_array( $salvocofre_entry, array( '.htaccess', 'index.php', 'index.html', 'web.config' ), true );

		if ( ( $salvocofre_is_set || $salvocofre_is_protection ) && is_file( $salvocofre_custom_dir . '/' . $salvocofre_entry ) ) {
			wp_delete_file( $salvocofre_custom_dir . '/' . $salvocofre_entry );
		}
	}

	@rmdir( $salvocofre_custom_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Only succeeds when the directory is empty, which is the intent.
}
