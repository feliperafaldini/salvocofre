<?php
/**
 * Backup runner: builds the SQL dump and the site archive.
 *
 * @package Salvocofre
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'admin_post_salvocofre_run_backup', 'salvocofre_handle_run_backup' );

/**
 * Capability required to run a backup.
 *
 * @return string
 */
function salvocofre_backup_capability() {
	return (string) apply_filters( 'salvocofre_backup_capability', 'manage_options' );
}

/**
 * Handles the "Backup now" form submission.
 *
 * @return void
 */
function salvocofre_handle_run_backup() {
	if ( ! current_user_can( salvocofre_backup_capability() ) ) {
		wp_die( '', 403 );
	}

	check_admin_referer( 'salvocofre_run_backup', 'salvocofre_backup_nonce' );

	// A manual run must never overlap a scheduled one: both write the same files.
	$lock = salvocofre_cron_acquire_lock();

	if ( is_wp_error( $lock ) ) {
		wp_safe_redirect(
			salvocofre_backups_page_url(
				array( 'salvocofre_notice' => 'busy' )
			)
		);
		exit;
	}

	$started = microtime( true );

	try {
		$result = salvocofre_create_backup();
	} finally {
		// WP_Error, redirects and exceptions all leave through here.
		salvocofre_cron_release_lock();
	}

	// Only a run that held the lock reaches this point, so no mail for "busy".
	salvocofre_send_status_email( $result, microtime( true ) - $started );

	if ( is_wp_error( $result ) ) {
		salvocofre_log( $result->get_error_code() . ': ' . $result->get_error_message() );

		// Only the error code travels in the URL: messages may hold absolute paths.
		wp_safe_redirect(
			salvocofre_backups_page_url(
				array(
					'salvocofre_notice' => 'error',
					'salvocofre_error'  => $result->get_error_code(),
				)
			)
		);
		exit;
	}

	wp_safe_redirect(
		salvocofre_backups_page_url(
			array(
				'salvocofre_notice' => 'created',
				'salvocofre_backup' => $result['base'],
			)
		)
	);
	exit;
}

/**
 * Creates the SQL dump and the ZIP archive.
 *
 * @param string $base Optional base name; generated when empty.
 * @return array|WP_Error Paths and sizes on success, WP_Error on failure.
 */
function salvocofre_create_backup( $base = '' ) {
	do_action( 'salvocofre_backup_started', $base );

	$result = salvocofre_create_backup_now( $base );

	if ( is_wp_error( $result ) ) {
		/**
		 * Fires when a backup run fails.
		 *
		 * @param WP_Error $error Failure details.
		 * @param string   $base  Base name requested for the run, empty when generated.
		 */
		do_action( 'salvocofre_backup_failed', $result, $base );
	} else {
		/**
		 * Fires after a backup set is written to disk.
		 *
		 * Extension points for remote destinations, monitoring and cleanup.
		 *
		 * Also fires for the safety backup taken before a restore.
		 *
		 * @param array $result Base name, paths and sizes of the new set.
		 */
		do_action( 'salvocofre_backup_completed', $result );
	}

	return $result;
}

/**
 * Writes the backup set. Extensions must hook the public wrapper.
 *
 * @param string $base Optional base name; generated when empty.
 * @return array|WP_Error
 */
function salvocofre_create_backup_now( $base = '' ) {
	if ( '' === $base ) {
		$base = salvocofre_generate_backup_base();
	} elseif ( ! salvocofre_is_valid_backup_name( $base ) ) {
		return new WP_Error( 'salvocofre_invalid_backup', __( 'Invalid backup name.', 'salvocofre' ) );
	}

	if ( is_wp_error( $base ) ) {
		return $base;
	}

	$sql_path = salvocofre_backup_path( $base, 'sql' );
	$zip_path = salvocofre_backup_path( $base, 'zip' );

	if ( is_wp_error( $sql_path ) ) {
		return $sql_path;
	}

	if ( is_wp_error( $zip_path ) ) {
		return $zip_path;
	}

	$limits = salvocofre_check_limits();

	if ( is_wp_error( $limits ) ) {
		return $limits;
	}

	$bytes = salvocofre_write_sql_dump( $sql_path );

	if ( is_wp_error( $bytes ) ) {
		return $bytes;
	}

	$zipped = salvocofre_create_zip( $sql_path, $zip_path );

	if ( is_wp_error( $zipped ) ) {
		// A half-written archive must not look like a good backup in the list.
		wp_delete_file( $zip_path );

		return $zipped;
	}

	clearstatcache( true, $zip_path );

	$zip_bytes = (int) filesize( $zip_path );

	// Retention only runs after both files are complete.
	salvocofre_apply_retention( $base );

	return array(
		'base'      => $base,
		'sql_path'  => $sql_path,
		'zip_path'  => $zip_path,
		'sql_bytes' => (int) $bytes,
		'zip_bytes' => $zip_bytes,
	);
}

/**
 * Builds a base name from the site time zone plus a random suffix.
 *
 * The suffix makes the name impossible to guess from the time of the run.
 *
 * @return string|WP_Error
 */
function salvocofre_generate_backup_base() {
	$timestamp = wp_date( 'Ymd-His' );

	if ( false === $timestamp ) {
		return new WP_Error( 'salvocofre_date_failed', __( 'Could not read the current time.', 'salvocofre' ) );
	}

	for ( $attempt = 0; $attempt < 3; $attempt++ ) {
		$suffix = salvocofre_random_hex( 8 );

		if ( is_wp_error( $suffix ) ) {
			return $suffix;
		}

		$candidate = 'salvocofre-' . $timestamp . '-' . $suffix;

		if ( salvocofre_is_valid_backup_name( $candidate ) && ! salvocofre_backup_base_exists( $candidate ) ) {
			return $candidate;
		}
	}

	return new WP_Error(
		'salvocofre_name_exhausted',
		__( 'Could not find an unused backup name. Try again in a moment.', 'salvocofre' )
	);
}

/**
 * Tells whether either file of a backup set already exists.
 *
 * @param string $base Backup base name.
 * @return bool
 */
function salvocofre_backup_base_exists( $base ) {
	foreach ( array( 'zip', 'sql' ) as $ext ) {
		$path = salvocofre_backup_path( $base, $ext );

		if ( ! is_wp_error( $path ) && file_exists( $path ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Builds a portable SQL dump of every table in the current database.
 *
 * @return string|WP_Error Dump contents on success.
 */
function salvocofre_build_sql_dump() {
	global $wpdb;

	// SHOW TABLES takes no placeholders and the list is specific to this request.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The table list feeds the dump; SHOW TABLES cannot be prepared and is not worth caching.
	$tables = $wpdb->get_col( 'SHOW TABLES' );

	if ( $wpdb->last_error ) {
		return new WP_Error( 'salvocofre_tables_failed', $wpdb->last_error );
	}

	if ( empty( $tables ) ) {
		return new WP_Error( 'salvocofre_no_tables', __( 'No tables found in the database.', 'salvocofre' ) );
	}

	/** This filter is documented in includes/dump.php */
	$tables = array_values( (array) apply_filters( 'salvocofre_dump_tables', $tables ) );

	$charset = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $wpdb->charset );
	$collate = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $wpdb->collate );

	$sql  = "-- Salvocofre Backup SQL dump\n";
	$sql .= '-- Site: ' . home_url() . "\n";
	$sql .= '-- Date: ' . gmdate( 'c' ) . "\n\n";
	$sql .= "SET SESSION sql_mode = '';\n";
	$sql .= 'SET NAMES ' . ( $charset ? $charset : 'utf8mb4' );

	if ( $collate ) {
		$sql .= ' COLLATE ' . $collate;
	}

	$sql .= ";\nSET FOREIGN_KEY_CHECKS = 0;\n";
	$sql .= "START TRANSACTION WITH CONSISTENT SNAPSHOT;\n\n";

	foreach ( $tables as $table ) {
		$wpdb->last_error = '';

		// Reading the DDL is required to rebuild the table; the identifier goes through %i.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- SHOW CREATE TABLE only reads the schema for the dump and cannot be prepared beyond the %i table name.
		$create = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $table ), ARRAY_A );

		if ( $wpdb->last_error ) {
			return new WP_Error( 'salvocofre_create_table_failed', $table . ': ' . $wpdb->last_error );
		}

		if ( empty( $create ) || empty( $create['Create Table'] ) ) {
			// Views and other non-table objects are out of scope for this iteration.
			continue;
		}

		$sql .= $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) . ";\n";
		$sql .= $create['Create Table'] . ";\n\n";

		// The dump needs every row of every table; the identifier is prepared with %i.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Caching table rows would defeat a point-in-time dump, and the table name is prepared with %i.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', $table ), ARRAY_A );

		if ( $wpdb->last_error ) {
			return new WP_Error( 'salvocofre_select_failed', $table . ': ' . $wpdb->last_error );
		}

		if ( empty( $rows ) ) {
			continue;
		}

		$columns = array_keys( $rows[0] );
		$names   = array();

		foreach ( $columns as $column ) {
			$names[] = $wpdb->prepare( '%i', $column );
		}

		$sql_columns = implode( ', ', $names );
		$table_name  = $wpdb->prepare( '%i', $table );

		foreach ( $rows as $row ) {
			$values = array();

			foreach ( $columns as $column ) {
				$values[] = salvocofre_sql_value( $row[ $column ] );
			}

			$sql .= 'INSERT INTO ' . $table_name . ' (' . $sql_columns . ') VALUES (' . implode( ', ', $values ) . ");\n";
		}

		$sql .= "\n";
	}

	$sql .= "COMMIT;\n";
	$sql .= "SET FOREIGN_KEY_CHECKS = 1;\n";

	return $sql;
}

/**
 * Converts a database value into a SQL literal.
 *
 * @param mixed $value Raw column value.
 * @return string
 */
function salvocofre_sql_value( $value ) {
	if ( null === $value ) {
		return 'NULL';
	}

	if ( ! is_string( $value ) ) {
		return (string) $value;
	}

	// Binary or non-UTF-8 payloads cannot be quoted safely; emit a hex literal instead.
	if ( ! mb_check_encoding( $value, 'UTF-8' ) ) {
		return "X'" . bin2hex( $value ) . "'";
	}

	return "'" . esc_sql( $value ) . "'";
}

/**
 * Writes the SQL dump and every site file into a ZIP archive.
 *
 * @param string $sql_path Absolute path of the SQL dump.
 * @param string $zip_path Absolute path of the ZIP archive to create.
 * @return true|WP_Error True on success.
 */
function salvocofre_create_zip( $sql_path, $zip_path ) {
	if ( ! class_exists( 'ZipArchive' ) ) {
		return new WP_Error( 'salvocofre_no_ziparchive', __( 'The ZipArchive extension is not available.', 'salvocofre' ) );
	}

	$zip    = new ZipArchive();
	$opened = $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );

	if ( true !== $opened ) {
		return new WP_Error(
			'salvocofre_zip_open',
			sprintf(
				/* translators: %d: ZipArchive error code. */
				__( 'Could not open the archive (error %d).', 'salvocofre' ),
				$opened
			)
		);
	}

	$add_errors = 0;

	if ( ! $zip->addFile( $sql_path, basename( $sql_path ) ) ) {
		$add_errors++;
	}

	$root = rtrim( ABSPATH, '/\\' );
	$skip = array_merge(
		salvocofre_backup_dirs(),
		array(
			$root . '/wp-content/cache',
			$root . '/wp-content/upgrade',
		)
	);

	/**
	 * Filters the directories left out of the archive.
	 *
	 * @param string[] $skip Absolute paths to skip.
	 * @param string   $root Installation root being archived.
	 */
	$skip = (array) apply_filters( 'salvocofre_backup_excluded_paths', $skip, $root );

	try {
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::LEAVES_ONLY
		);

		foreach ( $iterator as $file ) {
			$pathname = $file->getPathname();

			if ( salvocofre_path_is_excluded( $pathname, $skip ) || ! is_readable( $pathname ) ) {
				continue;
			}

			if ( ! $zip->addFile( $pathname, substr( $pathname, strlen( $root ) + 1 ) ) ) {
				$add_errors++;
			}
		}
	} catch ( Exception $exception ) {
		$zip->close();

		return new WP_Error( 'salvocofre_zip_iterate', $exception->getMessage() );
	}

	if ( ! $zip->close() ) {
		return new WP_Error( 'salvocofre_zip_close', __( 'Could not finish the archive.', 'salvocofre' ) );
	}

	if ( $add_errors > 0 ) {
		return new WP_Error(
			'salvocofre_zip_partial',
			sprintf(
				/* translators: %d: number of files that could not be added. */
				__( 'The archive was written but %d files could not be added.', 'salvocofre' ),
				$add_errors
			)
		);
	}

	return true;
}

/**
 * Tells whether a path is inside one of the excluded directories.
 *
 * @param string   $pathname Absolute path to test.
 * @param string[] $excluded Directories to skip.
 * @return bool
 */
function salvocofre_path_is_excluded( $pathname, array $excluded ) {
	$real = realpath( $pathname );

	if ( false === $real ) {
		return false;
	}

	foreach ( $excluded as $directory ) {
		$real_dir = realpath( $directory );

		if ( false !== $real_dir && str_starts_with( $real, $real_dir . DIRECTORY_SEPARATOR ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Logs a message only when WordPress debugging is enabled.
 *
 * @param string $message Message to log.
 * @return void
 */
function salvocofre_log( $message ) {
	if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Guarded by WP_DEBUG; this is the plugin's single log sink for admin and cron failures.
		error_log( 'salvocofre: ' . $message );
	}
}
