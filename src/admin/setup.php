<?php
/**
 * Creates, protects and migrates the backup directory.
 *
 * @package Salvocofre
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'SALVOCOFRE_VERSION_OPTION' ) ) {
	define( 'SALVOCOFRE_VERSION_OPTION', 'salvocofre_version' );
}

if ( ! defined( 'SALVOCOFRE_MIGRATION_RETRY_TRANSIENT' ) ) {
	define( 'SALVOCOFRE_MIGRATION_RETRY_TRANSIENT', 'salvocofre_migration_retry' );
}

register_activation_hook( dirname( __DIR__ ) . '/salvocofre.php', 'salvocofre_run_upgrade' );
add_action( 'init', 'salvocofre_maybe_upgrade', 5 );
add_action( 'admin_init', 'salvocofre_admin_init' );

/**
 * Files written into every backup directory to block direct web access.
 *
 * @return array<string,string> File name => contents.
 */
function salvocofre_protection_files() {
	$htaccess = "# Apache 2.4\n"
		. "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
		. "# Apache 2.2\n"
		. "<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n";

	// IIS: reject every file extension in this directory.
	$web_config = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
		. "<configuration>\n"
		. "\t<system.webServer>\n"
		. "\t\t<security>\n"
		. "\t\t\t<requestFiltering>\n"
		. "\t\t\t\t<fileExtensions allowUnlisted=\"false\" />\n"
		. "\t\t\t</requestFiltering>\n"
		. "\t\t</security>\n"
		. "\t</system.webServer>\n"
		. "</configuration>\n";

	return array(
		'.htaccess'  => $htaccess,
		'index.php'  => "<?php\n// Silence is golden.\n",
		'index.html' => '',
		'web.config' => $web_config,
	);
}

/**
 * Creates a directory if needed and writes the protection files into it.
 *
 * @param string $directory Absolute path.
 * @return true|WP_Error
 */
function salvocofre_protect_dir( $directory ) {
	if ( ! wp_mkdir_p( $directory ) && ! is_dir( $directory ) ) {
		return new WP_Error( 'salvocofre_mkdir_failed', $directory );
	}

	foreach ( salvocofre_protection_files() as $name => $contents ) {
		$path = $directory . '/' . $name;

		if ( is_readable( $path ) && file_get_contents( $path ) === $contents ) {
			continue;
		}

		if ( false === file_put_contents( $path, $contents ) ) {
			return new WP_Error( 'salvocofre_protect_failed', $path );
		}
	}

	return true;
}

/**
 * Creates the backup directory and its protective files.
 *
 * @return true|WP_Error True when the directory is ready.
 */
function salvocofre_prepare_backup_dir() {
	return salvocofre_protect_dir( salvocofre_backup_dir() );
}

/**
 * Runs the upgrade routine once per plugin version.
 *
 * Activation hooks do not run on plugin updates, so this is hooked to init.
 *
 * @return void
 */
function salvocofre_maybe_upgrade() {
	if ( SALVOCOFRE_VERSION === get_option( SALVOCOFRE_VERSION_OPTION ) ) {
		return;
	}

	salvocofre_run_upgrade();
}

/**
 * Moves old backups, prepares the directory and schedules the exposure check.
 *
 * @return true|WP_Error
 */
function salvocofre_run_upgrade() {
	$migrated = salvocofre_migrate_legacy_backups();
	$prepared = salvocofre_prepare_backup_dir();

	update_option( SALVOCOFRE_VERSION_OPTION, SALVOCOFRE_VERSION );

	if ( function_exists( 'salvocofre_schedule_exposure_check' ) ) {
		salvocofre_schedule_exposure_check();
	}

	if ( is_wp_error( $migrated ) ) {
		salvocofre_log( 'migration: ' . $migrated->get_error_message() );
		set_transient( SALVOCOFRE_MIGRATION_RETRY_TRANSIENT, 1, HOUR_IN_SECONDS );

		return $migrated;
	}

	return $prepared;
}

/**
 * Moves the sets of the 0.2.1 directory into the current one.
 *
 * @return true|WP_Error
 */
function salvocofre_migrate_legacy_backups() {
	$legacy = salvocofre_legacy_backup_dir();

	if ( '' === $legacy || ! is_dir( $legacy ) ) {
		return true;
	}

	return salvocofre_migrate_backup_dir( $legacy, salvocofre_backup_dir() );
}

/**
 * Moves every file from one backup directory to another without overwriting.
 *
 * When the target does not exist the whole directory is renamed. Otherwise the
 * files are moved one by one; a file that cannot be moved, or whose name is
 * already taken in the target, stays where it is. The source directory is only
 * removed once nothing but the protection files is left in it.
 *
 * @param string $from Source directory.
 * @param string $to   Target directory.
 * @return true|WP_Error WP_Error lists the files left behind.
 */
function salvocofre_migrate_backup_dir( $from, $to ) {
	$from = untrailingslashit( $from );
	$to   = untrailingslashit( $to );

	if ( ! is_dir( $from ) || $from === $to ) {
		return true;
	}

	// The target may not exist yet, so WP_Filesystem cannot be rooted at it.
	// Both directories are local paths that PHP already writes to directly.
	require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';

	// Same defaults as WP_Filesystem(), needed when a move falls back to copy.
	if ( ! defined( 'FS_CHMOD_DIR' ) ) {
		define( 'FS_CHMOD_DIR', ( fileperms( ABSPATH ) & 0777 | 0755 ) );
	}

	if ( ! defined( 'FS_CHMOD_FILE' ) ) {
		define( 'FS_CHMOD_FILE', ( fileperms( ABSPATH . 'index.php' ) & 0777 | 0644 ) );
	}

	$filesystem = new WP_Filesystem_Direct( null );

	if ( ! file_exists( $to ) && $filesystem->move( $from, $to, false ) ) {
		clearstatcache();

		return true;
	}

	if ( ! wp_mkdir_p( $to ) && ! is_dir( $to ) ) {
		return new WP_Error( 'salvocofre_mkdir_failed', $to );
	}

	$protection = array_keys( salvocofre_protection_files() );
	$entries    = scandir( $from );
	$left       = array();

	if ( false === $entries ) {
		return new WP_Error( 'salvocofre_migration_unreadable', $from );
	}

	foreach ( $entries as $entry ) {
		if ( '.' === $entry || '..' === $entry || in_array( $entry, $protection, true ) ) {
			continue;
		}

		$source = $from . '/' . $entry;

		if ( is_link( $source ) || ! is_file( $source ) ) {
			$left[] = $entry;
			continue;
		}

		$target = $to . '/' . $entry;

		if ( file_exists( $target ) || ! $filesystem->move( $source, $target, false ) ) {
			$left[] = $entry;
			continue;
		}

		// A move can fall back to copy and fail to delete the source.
		clearstatcache( true, $source );

		if ( file_exists( $source ) ) {
			$left[] = $entry;
		}
	}

	clearstatcache();

	if ( $left ) {
		return new WP_Error(
			'salvocofre_migration_incomplete',
			sprintf(
				/* translators: 1: comma separated file names, 2: source directory, 3: target directory. */
				__( 'Could not move %1$s from %2$s to %3$s.', 'salvocofre' ),
				implode( ', ', $left ),
				$from,
				$to
			)
		);
	}

	foreach ( $protection as $name ) {
		if ( file_exists( $from . '/' . $name ) ) {
			wp_delete_file( $from . '/' . $name );
		}
	}

	$filesystem->rmdir( $from );

	return true;
}

/**
 * Number of backup files still in the 0.2.1 directory.
 *
 * @return int
 */
function salvocofre_legacy_backup_count() {
	$legacy = salvocofre_legacy_backup_dir();

	if ( '' === $legacy || ! is_dir( $legacy ) ) {
		return 0;
	}

	$entries = scandir( $legacy );

	if ( false === $entries ) {
		return 0;
	}

	$pattern = '/^' . salvocofre_backup_name_pattern() . '\.(zip|sql)\z/';

	return count( preg_grep( $pattern, $entries ) );
}

/**
 * Keeps the directory ready on every admin request and warns when it is not.
 *
 * @return void
 */
function salvocofre_admin_init() {
	$legacy = salvocofre_legacy_backup_dir();

	if ( '' !== $legacy && is_dir( $legacy ) ) {
		// Keep the old directory protected while it still holds files.
		salvocofre_protect_dir( $legacy );

		if ( false === get_transient( SALVOCOFRE_MIGRATION_RETRY_TRANSIENT ) ) {
			$migrated = salvocofre_migrate_legacy_backups();

			if ( is_wp_error( $migrated ) ) {
				salvocofre_log( 'migration: ' . $migrated->get_error_message() );
				set_transient( SALVOCOFRE_MIGRATION_RETRY_TRANSIENT, 1, HOUR_IN_SECONDS );
			}
		}
	}

	$result = salvocofre_prepare_backup_dir();

	if ( ! is_wp_error( $result ) ) {
		return;
	}

	salvocofre_log( $result->get_error_code() . ': ' . $result->get_error_message() );

	$message = sprintf(
		/* translators: %s: directory path. */
		__( 'Salvocofre Backup cannot use the backup directory %s. Backups will fail until this is fixed.', 'salvocofre' ),
		$result->get_error_message()
	);

	add_action(
		'admin_notices',
		static function () use ( $message ) {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html( $message )
			);
		}
	);
}
