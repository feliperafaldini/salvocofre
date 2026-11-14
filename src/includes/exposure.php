<?php
/**
 * Public exposure self-check of the backup directory.
 *
 * Writes a throwaway file with random content into the backup directory,
 * requests its public URL and deletes it. If the web server returns the
 * content, files in that directory can be downloaded by anyone who knows
 * their names, and the plugin pages show a persistent warning.
 *
 * @package Salvocofre
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'SALVOCOFRE_EXPOSURE_TRANSIENT' ) ) {
	define( 'SALVOCOFRE_EXPOSURE_TRANSIENT', 'salvocofre_exposure_check' );
}

if ( ! defined( 'SALVOCOFRE_EXPOSURE_HOOK' ) ) {
	define( 'SALVOCOFRE_EXPOSURE_HOOK', 'salvocofre_exposure_check' );
}

if ( ! defined( 'SALVOCOFRE_EXPOSURE_TTL' ) ) {
	define( 'SALVOCOFRE_EXPOSURE_TTL', DAY_IN_SECONDS );
}

add_action( SALVOCOFRE_EXPOSURE_HOOK, 'salvocofre_run_exposure_check' );
add_action( 'current_screen', 'salvocofre_exposure_maybe_check' );
add_action( 'admin_notices', 'salvocofre_exposure_notices' );

/**
 * Public URL of a directory, or an empty string when it is outside the site.
 *
 * @param string $directory Absolute path.
 * @return string URL without a trailing slash.
 */
function salvocofre_dir_public_url( $directory ) {
	$directory = untrailingslashit( wp_normalize_path( $directory ) );
	$roots     = array(
		array( untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ), untrailingslashit( content_url() ) ),
		array( untrailingslashit( wp_normalize_path( ABSPATH ) ), untrailingslashit( site_url() ) ),
	);

	foreach ( $roots as $root ) {
		list( $path, $url ) = $root;

		if ( str_starts_with( $directory . '/', $path . '/' ) && $directory !== $path ) {
			$relative = substr( $directory, strlen( $path ) + 1 );

			return $url . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $relative ) ) );
		}
	}

	return '';
}

/**
 * Checks whether files in one directory are served over HTTP.
 *
 * @param string $directory Absolute path.
 * @return array{status:string,dir:string,url:string,code:int,error:string}
 *         Status is "exposed", "protected", "unknown" or "not_public".
 */
function salvocofre_check_dir_exposure( $directory ) {
	$result = array(
		'status' => 'unknown',
		'dir'    => $directory,
		'url'    => salvocofre_dir_public_url( $directory ),
		'code'   => 0,
		'error'  => '',
	);

	if ( '' === $result['url'] ) {
		$result['status'] = 'not_public';

		return $result;
	}

	if ( ! is_dir( $directory ) ) {
		$result['error'] = __( 'The backup directory does not exist.', 'salvocofre' );

		return $result;
	}

	$token = salvocofre_random_hex( 16 );

	if ( is_wp_error( $token ) ) {
		$result['error'] = $token->get_error_message();

		return $result;
	}

	$name    = 'salvocofre-canary-' . $token . '.txt';
	$path    = $directory . '/' . $name;
	$content = 'salvocofre-canary ' . $token;

	if ( false === file_put_contents( $path, $content ) ) {
		$result['error'] = __( 'Could not write the test file into the backup directory.', 'salvocofre' );

		return $result;
	}

	try {
		$response = wp_remote_get(
			$result['url'] . '/' . $name,
			array(
				'timeout'     => 5,
				'redirection' => 0,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ),
				'headers'     => array( 'Cache-Control' => 'no-cache' ),
			)
		);
	} finally {
		wp_delete_file( $path );
	}

	if ( is_wp_error( $response ) ) {
		// A failed request proves nothing either way: report it, never assume safety.
		$result['error'] = $response->get_error_message();

		return $result;
	}

	$result['code'] = (int) wp_remote_retrieve_response_code( $response );
	$body           = (string) wp_remote_retrieve_body( $response );

	$result['status'] = ( 200 === $result['code'] && str_contains( $body, $content ) ) ? 'exposed' : 'protected';

	return $result;
}

/**
 * Checks every backup directory and caches the combined result.
 *
 * @return array{status:string,checked:int,dirs:array}
 */
function salvocofre_run_exposure_check() {
	$dirs = array();

	foreach ( salvocofre_backup_dirs() as $directory ) {
		$dirs[] = salvocofre_check_dir_exposure( $directory );
	}

	$statuses = wp_list_pluck( $dirs, 'status' );

	if ( in_array( 'exposed', $statuses, true ) ) {
		$status = 'exposed';
	} elseif ( in_array( 'unknown', $statuses, true ) ) {
		$status = 'unknown';
	} elseif ( in_array( 'protected', $statuses, true ) ) {
		$status = 'protected';
	} else {
		$status = 'not_public';
	}

	foreach ( $dirs as $dir ) {
		if ( '' !== $dir['error'] ) {
			salvocofre_log( 'exposure check: ' . $dir['dir'] . ': ' . $dir['error'] );
		}
	}

	$result = array(
		'status'  => $status,
		'checked' => time(),
		'dirs'    => $dirs,
	);

	set_transient( SALVOCOFRE_EXPOSURE_TRANSIENT, $result, SALVOCOFRE_EXPOSURE_TTL );

	return $result;
}

/**
 * Cached result of the last check, or null when there is none.
 *
 * @return array|null
 */
function salvocofre_get_exposure_status() {
	$cached = get_transient( SALVOCOFRE_EXPOSURE_TRANSIENT );

	return is_array( $cached ) && isset( $cached['status'] ) ? $cached : null;
}

/**
 * Forgets the cached result and asks WP-Cron to check again soon.
 *
 * @return void
 */
function salvocofre_schedule_exposure_check() {
	delete_transient( SALVOCOFRE_EXPOSURE_TRANSIENT );

	if ( ! wp_next_scheduled( SALVOCOFRE_EXPOSURE_HOOK ) ) {
		wp_schedule_single_event( time(), SALVOCOFRE_EXPOSURE_HOOK );
	}
}

/**
 * Tells whether a screen belongs to the plugin.
 *
 * @param WP_Screen|null $screen Screen object.
 * @return bool
 */
function salvocofre_is_plugin_screen( $screen ) {
	if ( ! $screen instanceof WP_Screen ) {
		return false;
	}

	return in_array(
		$screen->id,
		array( 'toplevel_page_salvocofre-backups', 'settings_page_salvocofre-settings', 'tools_page_salvocofre-restore' ),
		true
	);
}

/**
 * Runs the check on a plugin screen when there is no cached result.
 *
 * Saving the settings always triggers a new check.
 *
 * @param WP_Screen $screen Current screen.
 * @return void
 */
function salvocofre_exposure_maybe_check( $screen ) {
	if ( ! salvocofre_is_plugin_screen( $screen ) || ! current_user_can( salvocofre_backup_capability() ) ) {
		return;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only flag set by options.php after a nonce-checked save.
	if ( 'settings_page_salvocofre-settings' === $screen->id && isset( $_GET['settings-updated'] ) ) {
		delete_transient( SALVOCOFRE_EXPOSURE_TRANSIENT );
	}

	if ( null === salvocofre_get_exposure_status() ) {
		salvocofre_run_exposure_check();
	}
}

/**
 * Server rule that blocks a directory on nginx.
 *
 * @param string $url Public URL of the directory.
 * @return string
 */
function salvocofre_nginx_rule( $url ) {
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );

	return 'location ~* ' . rawurldecode( $path ) . ' { deny all; }';
}

/**
 * Example wp-config.php line that moves the backups outside the web root.
 *
 * @return string
 */
function salvocofre_backup_dir_constant_example() {
	$parent = untrailingslashit( wp_normalize_path( dirname( untrailingslashit( ABSPATH ) ) ) );

	return "define( 'SALVOCOFRE_BACKUP_DIR', '" . $parent . "/salvocofre-backups' );";
}

/**
 * HTML of the exposure warning.
 *
 * @param array $status Result of salvocofre_run_exposure_check().
 * @return string Empty when there is nothing to warn about.
 */
function salvocofre_exposure_notice_html( $status ) {
	if ( ! is_array( $status ) || 'exposed' !== ( $status['status'] ?? '' ) ) {
		return '';
	}

	$html = '';

	foreach ( (array) $status['dirs'] as $dir ) {
		if ( 'exposed' !== $dir['status'] ) {
			continue;
		}

		$html .= '<div class="notice notice-error salvocofre-exposure-notice">';
		$html .= '<p><strong>' . esc_html__( 'Salvocofre Backup: backup files can be downloaded from the web.', 'salvocofre' ) . '</strong></p>';
		$html .= '<p>' . esc_html(
			sprintf(
				/* translators: %s: directory path. */
				__( 'A test file written to %s was served publicly. The web server ignores the protection files in that directory (nginx does not read .htaccess). Backups contain wp-config.php and the full database, so block the directory now.', 'salvocofre' ),
				$dir['dir']
			)
		) . '</p>';
		$html .= '<p>' . esc_html__( 'On nginx, add this rule to the server block and reload nginx:', 'salvocofre' ) . '</p>';
		$html .= '<p><code>' . esc_html( salvocofre_nginx_rule( $dir['url'] ) ) . '</code></p>';
		$html .= '<p>' . esc_html__( 'Or move the backups outside the web root by adding a line like this to wp-config.php, with a directory the web server user can write to:', 'salvocofre' ) . '</p>';
		$html .= '<p><code>' . esc_html( salvocofre_backup_dir_constant_example() ) . '</code></p>';
		$html .= '<p>' . esc_html__( 'The check runs again once a day and every time the settings are saved.', 'salvocofre' ) . '</p>';
		$html .= '</div>';
	}

	return $html;
}

/**
 * HTML of the warning about backups left in the 0.2.1 directory.
 *
 * @return string Empty when nothing was left behind.
 */
function salvocofre_migration_notice_html() {
	$count = salvocofre_legacy_backup_count();

	if ( 0 === $count ) {
		return '';
	}

	return '<div class="notice notice-warning"><p>' . esc_html(
		sprintf(
			/* translators: 1: number of files, 2: old directory, 3: new directory. */
			_n(
				'Salvocofre Backup could not move %1$d backup file from %2$s to %3$s. It is still listed and usable, and the move is retried every hour. Move it by hand to finish the upgrade.',
				'Salvocofre Backup could not move %1$d backup files from %2$s to %3$s. They are still listed and usable, and the move is retried every hour. Move them by hand to finish the upgrade.',
				$count,
				'salvocofre'
			),
			$count,
			salvocofre_legacy_backup_dir(),
			salvocofre_backup_dir()
		)
	) . '</p></div>';
}

/**
 * Prints the exposure and migration warnings on the plugin screens.
 *
 * @return void
 */
function salvocofre_exposure_notices() {
	if ( ! salvocofre_is_plugin_screen( get_current_screen() ) || ! current_user_can( salvocofre_backup_capability() ) ) {
		return;
	}

	echo salvocofre_exposure_notice_html( salvocofre_get_exposure_status() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Every part is escaped when the HTML is built.
	echo salvocofre_migration_notice_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped when built.
}
