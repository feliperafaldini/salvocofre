<?php
/**
 * Security hardening checks: backup names, backup directory, migration from
 * the 0.2.1 directory, protection files and the public exposure self-check.
 *
 * Run inside the WordPress container:
 *   php /tmp/salvocofre-tests/test-security.php
 *
 * @package Salvocofre
 */

require '/var/www/html/wp-load.php';
require __DIR__ . '/assert.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';

$GLOBALS['salvocofre_security_cleanup'] = array();

/**
 * Removes a directory tree created by the test.
 *
 * @param string $dir Absolute path.
 * @return void
 */
function salvocofre_security_rmtree( $dir ) {
	if ( ! is_dir( $dir ) || is_link( $dir ) ) {
		return;
	}

	@chmod( $dir, 0755 );

	foreach ( (array) scandir( $dir ) as $entry ) {
		if ( '.' === $entry || '..' === $entry ) {
			continue;
		}

		$path = $dir . '/' . $entry;

		if ( is_dir( $path ) && ! is_link( $path ) ) {
			salvocofre_security_rmtree( $path );
		} else {
			@unlink( $path );
		}
	}

	@rmdir( $dir );
}

register_shutdown_function(
	static function () {
		foreach ( (array) $GLOBALS['salvocofre_security_cleanup'] as $dir ) {
			salvocofre_security_rmtree( $dir );
		}
	}
);

/**
 * Creates a tracked temporary directory.
 *
 * @param string $parent Parent directory.
 * @return string
 */
function salvocofre_security_dir( $parent ) {
	$dir = rtrim( $parent, '/' ) . '/salvocofre-sectest-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) );

	mkdir( $dir, 0755, true );
	$GLOBALS['salvocofre_security_cleanup'][] = $dir;

	return $dir;
}

/**
 * Fake HTTP response for pre_http_request.
 *
 * @param int    $code HTTP status.
 * @param string $body Response body.
 * @return array
 */
function salvocofre_security_response( $code, $body ) {
	return array(
		'headers'  => array(),
		'body'     => $body,
		'response' => array(
			'code'    => $code,
			'message' => '',
		),
		'cookies'  => array(),
		'filename' => null,
	);
}

/**
 * Installs a pre_http_request mock and returns it so it can be removed.
 *
 * @param callable $responder Receives the URL, returns the response.
 * @return callable
 */
function salvocofre_security_mock_http( $responder ) {
	$GLOBALS['salvocofre_security_requests'] = array();

	$filter = static function ( $pre, $args, $url ) use ( $responder ) {
		$GLOBALS['salvocofre_security_requests'][] = $url;

		return $responder( $url );
	};

	add_filter( 'pre_http_request', $filter, 10, 3 );

	return $filter;
}

/**
 * Serves a file of wp-content as a server without protection would.
 *
 * @param string $url Requested URL.
 * @return array
 */
function salvocofre_security_serve_file( $url ) {
	$relative = substr( $url, strlen( content_url() ) );
	$path     = WP_CONTENT_DIR . rawurldecode( $relative );

	if ( is_file( $path ) ) {
		return salvocofre_security_response( 200, (string) file_get_contents( $path ) );
	}

	return salvocofre_security_response( 404, 'Not found' );
}

/**
 * Canary files left in a directory.
 *
 * @param string $dir Directory.
 * @return array
 */
function salvocofre_security_canaries( $dir ) {
	return (array) glob( $dir . '/salvocofre-canary-*' );
}

// ---------------------------------------------------------------------------
echo "backup names\n";

$salvocofre_name_a = salvocofre_generate_backup_base();
$salvocofre_name_b = salvocofre_generate_backup_base();

salvocofre_assert( is_string( $salvocofre_name_a ) && 1 === preg_match( '/^salvocofre-[0-9]{8}-[0-9]{6}-[0-9a-f]{16}\z/', $salvocofre_name_a ), 'new names carry a 16 hex character random suffix (' . ( is_string( $salvocofre_name_a ) ? $salvocofre_name_a : 'error' ) . ')' );
salvocofre_assert( $salvocofre_name_a !== $salvocofre_name_b, 'two names generated in the same second differ' );
salvocofre_assert( salvocofre_is_valid_backup_name( $salvocofre_name_a ), 'generated names pass validation' );

$salvocofre_valid = array(
	'salvocofre-20261024-153000',
	'salvocofre-20261024-153000-2',
	'salvocofre-20261024-153000-0123456789abcdef',
	'salvocofre-20261024-153000-0123456789abcdef0123456789abcdef',
);

foreach ( $salvocofre_valid as $salvocofre_name ) {
	salvocofre_assert( salvocofre_is_valid_backup_name( $salvocofre_name ), 'accepts ' . $salvocofre_name );
}

$salvocofre_invalid = array(
	'../salvocofre-20261024-153000'                       => 'leading traversal',
	'salvocofre-20261024-153000/../../wp-config'          => 'embedded traversal',
	'salvocofre-20261024-153000-0123456789abcdef/..'      => 'traversal after a valid name',
	"salvocofre-20261024-153000\n"                        => 'a trailing newline',
	"salvocofre-20261024-153000\0.zip"                    => 'a null byte',
	'salvocofre-20261024-153000-0123456789ABCDEF'         => 'uppercase hex',
	'salvocofre-20261024-153000-0123456789abcde'          => 'a 15 character suffix',
	'salvocofre-20261024-153000-0123456789abcdeg'         => 'a non-hex suffix',
	'salvocofre-20261024-153000-'                         => 'an empty suffix',
	'salvocofre-2026102-153000-0123456789abcdef'          => 'a short date',
	'Salvocofre-20261024-153000'                          => 'a capitalised prefix',
	'salvocofre-20261024-153000-0123456789abcdef.sql'     => 'a file extension',
	' salvocofre-20261024-153000'                         => 'leading whitespace',
);

foreach ( $salvocofre_invalid as $salvocofre_name => $salvocofre_reason ) {
	salvocofre_assert( ! salvocofre_is_valid_backup_name( $salvocofre_name ), 'rejects ' . $salvocofre_reason );
	salvocofre_assert( is_wp_error( salvocofre_backup_path( $salvocofre_name, 'zip' ) ), 'builds no path for ' . $salvocofre_reason );
}

salvocofre_assert( ! salvocofre_is_valid_backup_name( array( 'salvocofre-20261024-153000' ) ), 'rejects a non-string value' );

// ---------------------------------------------------------------------------
echo "\nbackup directory\n";

$salvocofre_dir_name = salvocofre_backup_dir_name();

salvocofre_assert( 1 === preg_match( '/^salvocofre-backups-[0-9a-f]{32}\z/', $salvocofre_dir_name ), 'directory name has a 32 hex character suffix' );
salvocofre_assert( salvocofre_backup_dir_name() === $salvocofre_dir_name, 'directory name is stable' );
salvocofre_assert( WP_CONTENT_DIR . '/' . $salvocofre_dir_name === salvocofre_backup_dir(), 'default directory lives in wp-content' );
salvocofre_assert( is_dir( salvocofre_backup_dir() ), 'directory exists after the upgrade routine' );

$salvocofre_autoload = $GLOBALS['wpdb']->get_var(
	$GLOBALS['wpdb']->prepare( 'SELECT autoload FROM %i WHERE option_name = %s', $GLOBALS['wpdb']->options, SALVOCOFRE_BACKUP_DIR_OPTION )
);

salvocofre_assert( in_array( $salvocofre_autoload, array( 'no', 'off' ), true ), 'directory option is not autoloaded (' . $salvocofre_autoload . ')' );
salvocofre_assert( SALVOCOFRE_VERSION === get_option( SALVOCOFRE_VERSION_OPTION ), 'stored version matches the plugin' );

$salvocofre_php     = escapeshellarg( PHP_BINARY );
$salvocofre_snippet = 'define( "SALVOCOFRE_BACKUP_DIR", "/tmp/salvocofre-custom-dir/" ); require "/var/www/html/wp-load.php"; echo salvocofre_backup_dir(), "|", salvocofre_legacy_backup_dir(), "|", salvocofre_backup_dir_is_custom() ? "custom" : "default";';
$salvocofre_output  = (string) shell_exec( $salvocofre_php . ' -r ' . escapeshellarg( $salvocofre_snippet ) . ' 2>/dev/null' );

salvocofre_assert( '/tmp/salvocofre-custom-dir||custom' === trim( $salvocofre_output ), 'SALVOCOFRE_BACKUP_DIR overrides the directory and disables the legacy lookup (' . trim( $salvocofre_output ) . ')' );

// ---------------------------------------------------------------------------
echo "\nprotection files\n";

$salvocofre_protect = salvocofre_security_dir( sys_get_temp_dir() );

salvocofre_assert( true === salvocofre_protect_dir( $salvocofre_protect ), 'writes the protection files' );

foreach ( array( '.htaccess', 'index.php', 'index.html', 'web.config' ) as $salvocofre_file ) {
	salvocofre_assert( is_file( $salvocofre_protect . '/' . $salvocofre_file ), 'writes ' . $salvocofre_file );
}

$salvocofre_htaccess = (string) file_get_contents( $salvocofre_protect . '/.htaccess' );
$salvocofre_config   = simplexml_load_string( (string) file_get_contents( $salvocofre_protect . '/web.config' ) );

salvocofre_assert( str_contains( $salvocofre_htaccess, 'Require all denied' ), '.htaccess has the Apache 2.4 rule' );
salvocofre_assert( str_contains( $salvocofre_htaccess, 'Deny from all' ), '.htaccess has the Apache 2.2 rule' );
salvocofre_assert( false !== $salvocofre_config, 'web.config is well-formed XML' );
salvocofre_assert(
	false !== $salvocofre_config && 'false' === (string) $salvocofre_config->{'system.webServer'}->security->requestFiltering->fileExtensions['allowUnlisted'],
	'web.config denies every file extension'
);
salvocofre_assert( '' === file_get_contents( $salvocofre_protect . '/index.html' ), 'index.html is empty' );
salvocofre_assert( true === salvocofre_protect_dir( $salvocofre_protect ), 'is idempotent' );

foreach ( array( '.htaccess', 'index.php', 'index.html', 'web.config' ) as $salvocofre_file ) {
	salvocofre_assert( is_file( salvocofre_backup_dir() . '/' . $salvocofre_file ), 'live backup directory has ' . $salvocofre_file );
}

// ---------------------------------------------------------------------------
echo "\nlisting and retention with old and new names\n";

$salvocofre_mixed = salvocofre_security_dir( sys_get_temp_dir() );
$salvocofre_filter = static function () use ( $salvocofre_mixed ) {
	return $salvocofre_mixed;
};

add_filter( 'salvocofre_backup_dir', $salvocofre_filter );

$salvocofre_retention_before = get_option( 'salvocofre_retention_count', '__missing__' );

$salvocofre_sets = array(
	'salvocofre-19990301-000001'                  => 1000000100,
	'salvocofre-19990301-000002-3'                => 1000000200,
	'salvocofre-19990301-000003-aaaaaaaaaaaaaaaa' => 1000000300,
	'salvocofre-19990301-000004-bbbbbbbbbbbbbbbb' => 1000000400,
);

foreach ( $salvocofre_sets as $salvocofre_base => $salvocofre_mtime ) {
	foreach ( array( 'zip', 'sql' ) as $salvocofre_ext ) {
		file_put_contents( $salvocofre_mixed . '/' . $salvocofre_base . '.' . $salvocofre_ext, $salvocofre_ext . ':' . $salvocofre_base );
		touch( $salvocofre_mixed . '/' . $salvocofre_base . '.' . $salvocofre_ext, $salvocofre_mtime );
	}
}

// Files that look close to a set but must never be listed.
file_put_contents( $salvocofre_mixed . '/salvocofre-19990301-000005-AAAAAAAAAAAAAAAA.zip', 'x' );
file_put_contents( $salvocofre_mixed . '/salvocofre-19990301-000006.zip.php', 'x' );

$salvocofre_list = salvocofre_get_backups();

salvocofre_assert( array_keys( array_reverse( $salvocofre_sets, true ) ) === array_keys( $salvocofre_list ), 'lists old and new names together, newest first' );
salvocofre_assert( true === $salvocofre_list['salvocofre-19990301-000004-bbbbbbbbbbbbbbbb']['complete'], 'a new-format set is complete' );
salvocofre_assert( true === $salvocofre_list['salvocofre-19990301-000001']['complete'], 'an old-format set is complete' );

update_option( 'salvocofre_retention_count', 2 );

$salvocofre_deleted = salvocofre_apply_retention( 'salvocofre-19990301-000004-bbbbbbbbbbbbbbbb' );

sort( $salvocofre_deleted );

salvocofre_assert( array( 'salvocofre-19990301-000001', 'salvocofre-19990301-000002-3' ) === $salvocofre_deleted, 'retention prunes the oldest sets across both formats' );
salvocofre_assert( file_exists( $salvocofre_mixed . '/salvocofre-19990301-000003-aaaaaaaaaaaaaaaa.zip' ), 'retention keeps the newer new-format set' );
salvocofre_assert( true === salvocofre_delete_backup( 'salvocofre-19990301-000003-aaaaaaaaaaaaaaaa' ), 'deletes a new-format set' );
salvocofre_assert( ! file_exists( $salvocofre_mixed . '/salvocofre-19990301-000003-aaaaaaaaaaaaaaaa.sql' ), 'removes both files of the new-format set' );
salvocofre_assert( file_exists( $salvocofre_mixed . '/salvocofre-19990301-000006.zip.php' ), 'never touches unrelated files' );

if ( '__missing__' === $salvocofre_retention_before ) {
	delete_option( 'salvocofre_retention_count' );
} else {
	update_option( 'salvocofre_retention_count', $salvocofre_retention_before );
}

remove_filter( 'salvocofre_backup_dir', $salvocofre_filter );

// ---------------------------------------------------------------------------
echo "\ndirectory migration\n";

$salvocofre_base_old = 'salvocofre-19990401-000001';

// Target missing: the whole directory is renamed.
$salvocofre_parent = salvocofre_security_dir( sys_get_temp_dir() );
$salvocofre_from   = $salvocofre_parent . '/old';
$salvocofre_to     = $salvocofre_parent . '/new';

mkdir( $salvocofre_from );
salvocofre_protect_dir( $salvocofre_from );
file_put_contents( $salvocofre_from . '/' . $salvocofre_base_old . '.zip', 'zip-data' );
file_put_contents( $salvocofre_from . '/' . $salvocofre_base_old . '.sql', 'sql-data' );
file_put_contents( $salvocofre_from . '/salvocofre.zip', 'v010-data' );

salvocofre_assert( true === salvocofre_migrate_backup_dir( $salvocofre_from, $salvocofre_to ), 'renames the directory when the target is missing' );
salvocofre_assert( ! is_dir( $salvocofre_from ), 'old directory is gone' );
salvocofre_assert( 'zip-data' === @file_get_contents( $salvocofre_to . '/' . $salvocofre_base_old . '.zip' ), 'zip content survives the rename' );
salvocofre_assert( 'v010-data' === @file_get_contents( $salvocofre_to . '/salvocofre.zip' ), 'unrelated files move too' );

// Target exists: files are moved one by one, then the old directory goes.
$salvocofre_from = $salvocofre_parent . '/old2';

mkdir( $salvocofre_from );
salvocofre_protect_dir( $salvocofre_from );
file_put_contents( $salvocofre_from . '/salvocofre-19990401-000002.zip', 'zip-2' );
file_put_contents( $salvocofre_from . '/salvocofre-19990401-000002.sql', 'sql-2' );

salvocofre_assert( true === salvocofre_migrate_backup_dir( $salvocofre_from, $salvocofre_to ), 'merges into an existing target' );
salvocofre_assert( 'sql-2' === @file_get_contents( $salvocofre_to . '/salvocofre-19990401-000002.sql' ), 'merged file keeps its content' );
salvocofre_assert( ! is_dir( $salvocofre_from ), 'empty old directory is removed after the merge' );

// Name already taken in the target: nothing is overwritten, nothing is lost.
$salvocofre_from = $salvocofre_parent . '/old3';

mkdir( $salvocofre_from );
file_put_contents( $salvocofre_from . '/' . $salvocofre_base_old . '.zip', 'other-zip' );

$salvocofre_result = salvocofre_migrate_backup_dir( $salvocofre_from, $salvocofre_to );

salvocofre_assert( is_wp_error( $salvocofre_result ), 'reports a name collision' );
salvocofre_assert( 'zip-data' === file_get_contents( $salvocofre_to . '/' . $salvocofre_base_old . '.zip' ), 'collision leaves the target file untouched' );
salvocofre_assert( 'other-zip' === file_get_contents( $salvocofre_from . '/' . $salvocofre_base_old . '.zip' ), 'collision leaves the source file in place' );

// Source not writable: the file cannot leave, so it must still be readable somewhere.
$salvocofre_from = $salvocofre_parent . '/old4';

mkdir( $salvocofre_from );
mkdir( $salvocofre_parent . '/new4' );
file_put_contents( $salvocofre_from . '/salvocofre-19990401-000004.zip', 'locked-zip' );
chmod( $salvocofre_from, 0555 );

$salvocofre_result = salvocofre_migrate_backup_dir( $salvocofre_from, $salvocofre_parent . '/new4' );
clearstatcache();

salvocofre_assert( is_wp_error( $salvocofre_result ), 'reports a file that could not leave a read-only directory' );
salvocofre_assert( is_dir( $salvocofre_from ), 'keeps the read-only source directory' );

salvocofre_assert(
	'locked-zip' === @file_get_contents( $salvocofre_from . '/salvocofre-19990401-000004.zip' )
	|| 'locked-zip' === @file_get_contents( $salvocofre_parent . '/new4/salvocofre-19990401-000004.zip' ),
	'a failed move loses no data'
);

chmod( $salvocofre_from, 0755 );

// Real upgrade path: 0.2.1 directory in wp-content, version option behind.
$salvocofre_legacy = WP_CONTENT_DIR . '/salvocofre-backups';

if ( is_dir( $salvocofre_legacy ) ) {
	salvocofre_assert( true, 'SKIP upgrade path: ' . $salvocofre_legacy . ' already exists' );
} else {
	$GLOBALS['salvocofre_security_cleanup'][] = $salvocofre_legacy;

	$salvocofre_legacy_base = 'salvocofre-19990501-000001';
	$salvocofre_moved       = array();

	mkdir( $salvocofre_legacy );
	salvocofre_protect_dir( $salvocofre_legacy );
	file_put_contents( $salvocofre_legacy . '/' . $salvocofre_legacy_base . '.zip', 'legacy-zip' );
	file_put_contents( $salvocofre_legacy . '/' . $salvocofre_legacy_base . '.sql', 'legacy-sql' );

	salvocofre_assert( in_array( $salvocofre_legacy, salvocofre_backup_dirs(), true ), 'old directory is read while it exists' );
	salvocofre_assert( isset( salvocofre_get_backups()[ $salvocofre_legacy_base ] ), 'sets in the old directory are listed' );
	salvocofre_assert( $salvocofre_legacy . '/' . $salvocofre_legacy_base . '.zip' === salvocofre_backup_path( $salvocofre_legacy_base, 'zip' ), 'paths resolve into the old directory' );
	salvocofre_assert( 2 === salvocofre_legacy_backup_count(), 'counts the files left in the old directory' );
	salvocofre_assert( str_contains( salvocofre_migration_notice_html(), 'could not move 2 backup files' ), 'warns while files remain in the old directory' );

	update_option( SALVOCOFRE_VERSION_OPTION, '0.2.1' );
	salvocofre_maybe_upgrade();
	clearstatcache();

	salvocofre_assert( SALVOCOFRE_VERSION === get_option( SALVOCOFRE_VERSION_OPTION ), 'upgrade stores the new version' );
	salvocofre_assert( ! is_dir( $salvocofre_legacy ), 'upgrade moves the sets and removes the old directory' );
	salvocofre_assert( 'legacy-zip' === @file_get_contents( salvocofre_backup_dir() . '/' . $salvocofre_legacy_base . '.zip' ), 'migrated zip keeps its content' );
	salvocofre_assert( isset( salvocofre_get_backups()[ $salvocofre_legacy_base ] ), 'migrated set is still listed' );
	salvocofre_assert( '' === salvocofre_migration_notice_html(), 'no migration warning once everything moved' );
	salvocofre_assert( false !== wp_next_scheduled( SALVOCOFRE_EXPOSURE_HOOK ), 'upgrade schedules an exposure check' );

	salvocofre_delete_backup( $salvocofre_legacy_base );
}

// ---------------------------------------------------------------------------
echo "\nexposure self-check\n";

$salvocofre_public = salvocofre_security_dir( WP_CONTENT_DIR );
$salvocofre_url    = content_url( basename( $salvocofre_public ) );

salvocofre_assert( $salvocofre_url === salvocofre_dir_public_url( $salvocofre_public ), 'maps a wp-content directory to its URL' );
salvocofre_assert( '' === salvocofre_dir_public_url( '/opt/elsewhere' ), 'a directory outside the site has no URL' );

$salvocofre_mock   = salvocofre_security_mock_http( 'salvocofre_security_serve_file' );
$salvocofre_result = salvocofre_check_dir_exposure( $salvocofre_public );
remove_filter( 'pre_http_request', $salvocofre_mock, 10 );

salvocofre_assert( 'exposed' === $salvocofre_result['status'], 'a server that returns the canary is reported as exposed' );
salvocofre_assert( 1 === count( $GLOBALS['salvocofre_security_requests'] ) && str_starts_with( $GLOBALS['salvocofre_security_requests'][0], $salvocofre_url . '/salvocofre-canary-' ), 'requests the canary URL once' );
salvocofre_assert( array() === salvocofre_security_canaries( $salvocofre_public ), 'deletes the canary after the check' );

$salvocofre_cases = array(
	'protected' => array(
		'a 403 response is protected',
		static function () {
			return salvocofre_security_response( 403, 'Forbidden' );
		},
	),
	'protected ' => array(
		'a 200 page without the canary is protected',
		static function () {
			return salvocofre_security_response( 200, '<html>Page not found</html>' );
		},
	),
	'unknown'   => array(
		'a failed request is unknown, not protected',
		static function () {
			return new WP_Error( 'http_request_failed', 'cURL error 60: SSL certificate problem' );
		},
	),
);

foreach ( $salvocofre_cases as $salvocofre_expected => $salvocofre_case ) {
	$salvocofre_mock   = salvocofre_security_mock_http( $salvocofre_case[1] );
	$salvocofre_result = salvocofre_check_dir_exposure( $salvocofre_public );
	remove_filter( 'pre_http_request', $salvocofre_mock, 10 );

	salvocofre_assert( trim( $salvocofre_expected ) === $salvocofre_result['status'], $salvocofre_case[0] );
	salvocofre_assert( array() === salvocofre_security_canaries( $salvocofre_public ), 'canary deleted (' . $salvocofre_case[0] . ')' );
}

salvocofre_assert( str_contains( $salvocofre_result['error'], 'SSL certificate problem' ), 'keeps the request error for the log' );

$salvocofre_mock   = salvocofre_security_mock_http( 'salvocofre_security_serve_file' );
$salvocofre_result = salvocofre_check_dir_exposure( salvocofre_security_dir( sys_get_temp_dir() ) );
remove_filter( 'pre_http_request', $salvocofre_mock, 10 );

salvocofre_assert( 'not_public' === $salvocofre_result['status'], 'a directory outside the web root is not public' );
salvocofre_assert( array() === $GLOBALS['salvocofre_security_requests'], 'makes no request for a directory outside the web root' );

// Full run through the filtered backup directory, cache and notice.
$salvocofre_filter = static function () use ( $salvocofre_public ) {
	return $salvocofre_public;
};

add_filter( 'salvocofre_backup_dir', $salvocofre_filter );

$salvocofre_mock   = salvocofre_security_mock_http( 'salvocofre_security_serve_file' );
$salvocofre_status = salvocofre_run_exposure_check();
remove_filter( 'pre_http_request', $salvocofre_mock, 10 );

salvocofre_assert( 'exposed' === $salvocofre_status['status'], 'combined status is exposed' );
salvocofre_assert( 'exposed' === ( salvocofre_get_exposure_status()['status'] ?? '' ), 'result is cached in a transient' );

$salvocofre_timeout = (int) get_option( '_transient_timeout_' . SALVOCOFRE_EXPOSURE_TRANSIENT );

salvocofre_assert( $salvocofre_timeout > time() + DAY_IN_SECONDS - 60 && $salvocofre_timeout <= time() + DAY_IN_SECONDS, 'cache lasts one day' );

$salvocofre_notice = salvocofre_exposure_notice_html( $salvocofre_status );
$salvocofre_path   = wp_parse_url( $salvocofre_url, PHP_URL_PATH );

salvocofre_assert( str_contains( $salvocofre_notice, 'location ~* ' . $salvocofre_path . ' { deny all; }' ), 'notice gives the nginx rule for the real directory' );
salvocofre_assert( str_contains( $salvocofre_notice, 'SALVOCOFRE_BACKUP_DIR' ), 'notice suggests SALVOCOFRE_BACKUP_DIR' );
salvocofre_assert( '' === salvocofre_exposure_notice_html( array( 'status' => 'protected', 'dirs' => array() ) ), 'no notice when protected' );

// Saving the settings forces a new check.
wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
set_transient( SALVOCOFRE_EXPOSURE_TRANSIENT, array( 'status' => 'protected', 'checked' => 1, 'dirs' => array() ), DAY_IN_SECONDS );

$_GET['settings-updated'] = 'true';
$salvocofre_mock          = salvocofre_security_mock_http(
	static function () {
		return salvocofre_security_response( 403, 'Forbidden' );
	}
);

salvocofre_exposure_maybe_check( WP_Screen::get( 'settings_page_salvocofre-settings' ) );
remove_filter( 'pre_http_request', $salvocofre_mock, 10 );
unset( $_GET['settings-updated'] );

$salvocofre_status = salvocofre_get_exposure_status();

salvocofre_assert( 1 === count( $GLOBALS['salvocofre_security_requests'] ), 'settings save runs the check again' );
salvocofre_assert( 1 !== ( $salvocofre_status['checked'] ?? 1 ) && 'protected' === $salvocofre_status['status'], 'settings save replaces the cached result' );

$salvocofre_mock = salvocofre_security_mock_http( 'salvocofre_security_serve_file' );
salvocofre_exposure_maybe_check( WP_Screen::get( 'settings_page_salvocofre-settings' ) );
salvocofre_exposure_maybe_check( WP_Screen::get( 'dashboard' ) );
remove_filter( 'pre_http_request', $salvocofre_mock, 10 );

salvocofre_assert( array() === $GLOBALS['salvocofre_security_requests'], 'a cached result is reused and other screens never check' );

salvocofre_schedule_exposure_check();

salvocofre_assert( null === salvocofre_get_exposure_status(), 'scheduling a check clears the cache' );

remove_filter( 'salvocofre_backup_dir', $salvocofre_filter );
delete_transient( SALVOCOFRE_EXPOSURE_TRANSIENT );

salvocofre_report();
