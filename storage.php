<?php
/**
 * VuFeedback storage.
 *
 * WordPress: settings and comments are kept in the database (options
 * `vufeedback_config` and `vufeedback_pins`), like any other WordPress data.
 * On WP Engine, PHP requested directly from a plugin folder cannot write files
 * at all, while database writes work everywhere; and the database is the same
 * from every server a host may route a request to. Attachments still go to
 * wp-content/uploads/vufeedback-<random>/files/.
 *
 * Plain HTML site (no WordPress): everything is kept on disk, as below.
 *
 * Both are JSON, but saved as `.php` files that begin with an exit line, so a
 * direct web request for them returns an empty page instead of the contents.
 * (Earlier versions saved `.json` files and relied on an Apache `.htaccess` to
 * hide them. nginx, which Herd and WP Engine use for static files, ignores
 * `.htaccess`, so the admin key and every comment were publicly readable.)
 *
 * Where the data lives. On WordPress: wp-content/uploads/vufeedback-<random>/.
 * The uploads folder is writable on every host, where the plugin's own folder
 * often is not (WP Engine makes plugin folders read-only to PHP, which showed
 * as "Failed: storage not writable"). The random folder name means it cannot
 * be guessed, and it also carries an Apache deny rule and an index.php. On a
 * plain HTML site there is no uploads folder, so it stays in ./data.
 *
 * Attachments live in <data>/files/ under random names that are only listed in
 * the protected pins file, so they cannot be found without a key.
 *
 * Shared by feedback.php (the API, which runs without WordPress) and
 * vufeedback.php (the WordPress settings page).
 */

const VUFB_GUARD      = "<?php exit; ?>\n";
const VUFB_PLUGIN_DATA = __DIR__ . '/data';

/**
 * Lock a data folder against browsing and direct requests.
 *
 * @param string $dir Folder.
 * @return void
 */
function vufb_protect_dir( $dir ) {
	if ( ! is_file( $dir . '/.htaccess' ) ) {
		@file_put_contents( $dir . '/.htaccess', "Require all denied\n" );
	}
	if ( ! is_file( $dir . '/index.php' ) ) {
		@file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
	}
}

/**
 * The data folder: wp-content/uploads/vufeedback-<random>/ when installed as a
 * WordPress plugin, otherwise ./data.
 *
 * @return string
 */
function vufb_locate_data_dir() {
	$plugins = dirname( __DIR__ );
	$uploads = dirname( $plugins ) . '/uploads';

	if ( 'plugins' !== basename( $plugins ) || ! is_dir( $uploads ) ) {
		return VUFB_PLUGIN_DATA;
	}

	$existing = glob( $uploads . '/vufeedback-*', GLOB_ONLYDIR ) ?: array();
	sort( $existing );
	if ( $existing ) {
		return $existing[0];
	}

	$dir = $uploads . '/vufeedback-' . bin2hex( random_bytes( 8 ) );
	if ( ! @mkdir( $dir, 0755 ) ) {
		return VUFB_PLUGIN_DATA; // Uploads not writable either: fall back, and the settings page will say so.
	}

	// Two first requests at once can each create a folder: keep the first by name.
	$existing = glob( $uploads . '/vufeedback-*', GLOB_ONLYDIR ) ?: array();
	sort( $existing );
	if ( $existing[0] !== $dir ) {
		@rmdir( $dir );
		return $existing[0];
	}

	vufb_protect_dir( $dir );
	return $dir;
}

define( 'VUFB_DATA_DIR', vufb_locate_data_dir() );
define( 'VUFB_PINS_FILE', VUFB_DATA_DIR . '/pins.php' );
define( 'VUFB_CONF_FILE', VUFB_DATA_DIR . '/config.php' );
define( 'VUFB_LOCK_DIR', VUFB_DATA_DIR . '/.lock' );

/*
 * Locking. PHP's flock() fails on network storage (WP Engine and other managed
 * hosts keep sites on NFS), which showed as "Failed: lock". Creating a
 * directory is atomic on every filesystem, NFS included, so that is the lock;
 * and every save writes a temporary file and renames it over the real one, so
 * a file is never left half-written. The temporary name ends in .php and
 * starts with the guard line, so it is never readable from the web either.
 */

/**
 * Take the lock, waiting up to five seconds. A lock older than 30 seconds is
 * left over from a crashed request and is cleared.
 *
 * @return bool
 */
function vufb_lock() {
	$start = microtime( true );
	while ( ! @mkdir( VUFB_LOCK_DIR, 0755 ) ) {
		clearstatcache( true, VUFB_LOCK_DIR );
		if ( is_dir( VUFB_LOCK_DIR ) && time() - (int) @filemtime( VUFB_LOCK_DIR ) > 30 ) {
			@rmdir( VUFB_LOCK_DIR );
			continue;
		}
		if ( ! is_dir( VUFB_LOCK_DIR ) && ! is_writable( VUFB_DATA_DIR ) ) {
			return false; // Not a busy lock: the folder cannot be written at all.
		}
		if ( microtime( true ) - $start > 5 ) {
			return false;
		}
		usleep( 50000 );
	}
	return true;
}

/**
 * Release the lock.
 *
 * @return void
 */
function vufb_unlock() {
	@rmdir( VUFB_LOCK_DIR );
}

/**
 * Write a file atomically: temporary file, then rename over the target.
 *
 * @param string $file     Target.
 * @param string $contents Contents.
 * @return bool
 */
function vufb_write( $file, $contents ) {
	$tmp = $file . '.' . bin2hex( random_bytes( 4 ) ) . '.tmp.php';
	if ( @file_put_contents( $tmp, $contents ) === false ) {
		return false;
	}
	if ( ! @rename( $tmp, $file ) ) {
		@unlink( $tmp );
		return false;
	}
	return true;
}

/**
 * Why storage isn't working, or '' if it is. Used by the settings page.
 *
 * @return string
 */
function vufb_file_storage_problem() {
	if ( ! is_dir( VUFB_DATA_DIR ) && ! @mkdir( VUFB_DATA_DIR, 0755, true ) ) {
		return 'The data folder does not exist and could not be created.';
	}
	if ( ! is_writable( VUFB_DATA_DIR ) ) {
		return VUFB_DATA_DIR === VUFB_PLUGIN_DATA && basename( dirname( __DIR__ ) ) === 'plugins'
			? 'Neither wp-content/uploads nor the plugin\'s own data folder is writable by PHP.'
			: 'The data folder is not writable by PHP.';
	}
	if ( ! vufb_lock() ) {
		return 'Could not take the save lock in the data folder.';
	}
	$probe = VUFB_DATA_DIR . '/probe.php';
	$ok    = vufb_write( $probe, VUFB_GUARD . 'ok' );
	@unlink( $probe );
	vufb_unlock();
	return $ok ? '' : 'Could not write a file in the data folder.';
}

/**
 * Decode a guarded data file's contents.
 *
 * @param string $raw File contents.
 * @return array
 */
function vufb_decode( $raw ) {
	if ( strpos( $raw, VUFB_GUARD ) === 0 ) {
		$raw = substr( $raw, strlen( VUFB_GUARD ) );
	}
	$data = json_decode( $raw, true );
	return is_array( $data ) ? $data : array();
}

/**
 * Encode data for a guarded file.
 *
 * @param array $data Data.
 * @return string
 */
function vufb_encode( array $data ) {
	return VUFB_GUARD . json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
}

/**
 * Move data saved by v1.2 and earlier (public .json files) into the guarded
 * files, then delete the old ones. Runs on every read; costs a stat when there
 * is nothing to move.
 *
 * @return void
 */
function vufb_migrate_legacy() {
	static $done = false;
	if ( $done ) {
		return;
	}
	$done = true;

	$sources = array_unique( array( VUFB_DATA_DIR, VUFB_PLUGIN_DATA ) );

	foreach ( array( 'pins' => VUFB_PINS_FILE, 'config' => VUFB_CONF_FILE ) as $name => $target ) {
		foreach ( $sources as $dir ) {
			foreach ( array( $dir . '/' . $name . '.json', $dir . '/' . $name . '.php' ) as $legacy ) {
				if ( $legacy === $target || ! is_file( $legacy ) ) {
					continue;
				}
				if ( ! is_file( $target ) ) {
					$raw  = (string) file_get_contents( $legacy );
					$data = '.json' === substr( $legacy, -5 ) ? json_decode( $raw, true ) : vufb_decode( $raw );
					if ( ! is_array( $data ) || ! vufb_write( $target, vufb_encode( $data ) ) ) {
						continue; // Not writable: leave the old file rather than lose it.
					}
				}
				@unlink( $legacy ); // May fail on a read-only plugin folder; harmless, the new copy wins.
			}
		}
	}

	// Attachments from the plugin's own folder.
	if ( VUFB_DATA_DIR !== VUFB_PLUGIN_DATA && is_dir( VUFB_PLUGIN_DATA . '/files' ) ) {
		@mkdir( VUFB_DATA_DIR . '/files', 0755 );
		foreach ( glob( VUFB_PLUGIN_DATA . '/files/*' ) ?: array() as $f ) {
			$to = VUFB_DATA_DIR . '/files/' . basename( $f );
			if ( ! is_file( $to ) ) {
				@copy( $f, $to );
			}
		}
	}
}

/**
 * Settings: review_key, admin_key, enabled.
 *
 * @return array
 */
function vufb_file_config() {
	vufb_migrate_legacy();
	$c = is_file( VUFB_CONF_FILE ) ? vufb_decode( (string) file_get_contents( VUFB_CONF_FILE ) ) : array();
	return array(
		'review_key' => (string) ( $c['review_key'] ?? '' ),
		'admin_key'  => (string) ( $c['admin_key'] ?? '' ),
		'enabled'    => (string) ( $c['enabled'] ?? '1' ),
	);
}

/**
 * Save settings.
 *
 * @param array $c Settings.
 * @return bool
 */
function vufb_file_save_config( array $c ) {
	if ( ! is_dir( VUFB_DATA_DIR ) ) {
		mkdir( VUFB_DATA_DIR, 0755, true );
	}
	return vufb_write( VUFB_CONF_FILE, vufb_encode( $c ) );
}

/**
 * All pins.
 *
 * @return array
 */
function vufb_file_pins() {
	vufb_migrate_legacy();
	return is_file( VUFB_PINS_FILE ) ? vufb_decode( (string) file_get_contents( VUFB_PINS_FILE ) ) : array();
}

/**
 * Change the pins under the lock. The callback receives the pins by reference
 * and its return value is passed back. On failure, returns a RuntimeException
 * whose message is shown to the reviewer.
 *
 * @param callable $mutate Callback.
 * @return mixed
 */
function vufb_file_save_pins( callable $mutate ) {
	vufb_migrate_legacy();
	if ( ! is_dir( VUFB_DATA_DIR ) ) {
		@mkdir( VUFB_DATA_DIR, 0755, true );
	}
	if ( ! is_writable( VUFB_DATA_DIR ) ) {
		return new RuntimeException( 'storage not writable' );
	}
	if ( ! vufb_lock() ) {
		return new RuntimeException( 'busy, please try again' );
	}
	clearstatcache( true, VUFB_PINS_FILE );
	$pins   = is_file( VUFB_PINS_FILE ) ? vufb_decode( (string) file_get_contents( VUFB_PINS_FILE ) ) : array();
	$result = $mutate( $pins );
	$saved  = vufb_write( VUFB_PINS_FILE, vufb_encode( array_values( $pins ) ) );
	vufb_unlock();
	return $saved ? $result : new RuntimeException( 'storage not writable' );
}

/* ------------------------------------------------------------------------
 * Backend switch: WordPress database when WordPress is loaded, files when not.
 * --------------------------------------------------------------------- */

/**
 * Whether WordPress is loaded, so the database can be used.
 *
 * @return bool
 */
function vufb_using_db() {
	return function_exists( 'get_option' ) && isset( $GLOBALS['wpdb'] );
}

/**
 * Read an option straight from the database, bypassing every cache, so the
 * value read under the lock is the value actually stored.
 *
 * @param string $name Option name.
 * @return array|null Null when the option does not exist.
 */
function vufb_db_get( $name ) {
	global $wpdb;
	$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );
	if ( null === $raw ) {
		return null;
	}
	$data = maybe_unserialize( $raw );
	return is_array( $data ) ? $data : array();
}

/**
 * Store an option (not autoloaded: it is only needed by VuFeedback requests).
 *
 * @param string $name Option name.
 * @param array  $data Value.
 * @return bool
 */
function vufb_db_set( $name, array $data ) {
	wp_cache_delete( $name, 'options' );
	if ( ! vufb_option_row_exists( $name ) ) {
		return (bool) add_option( $name, $data, '', false );
	}
	// Do not re-read and === compare: that doubles memory for large pin lists.
	update_option( $name, $data, false );
	return true;
}

/**
 * Whether an option row exists, without unserializing its value. Loading the
 * whole `vufeedback_pins` blob just to test presence OOMs 128M hosts.
 *
 * @param string $name Option name.
 * @return bool
 */
function vufb_option_row_exists( $name ) {
	global $wpdb;
	$id = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT option_id FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
			$name
		)
	);
	return null !== $id;
}

/**
 * One-off import of file data (1.3.x, or 1.2 .json) into the database.
 *
 * @return void
 */
function vufb_db_import_files() {
	static $done = false;
	if ( $done ) {
		return;
	}
	$done = true;

	if ( ! vufb_option_row_exists( 'vufeedback_config' ) ) {
		$c = vufb_file_config();
		if ( '' !== $c['review_key'] || '' !== $c['admin_key'] ) {
			vufb_db_set( 'vufeedback_config', $c );
		}
	}
	if ( ! vufb_option_row_exists( 'vufeedback_pins' ) ) {
		$pins = vufb_file_pins();
		if ( $pins ) {
			vufb_db_set( 'vufeedback_pins', array_values( $pins ) );
		}
	}
}

/**
 * Database lock: a single option row. Inserting it either succeeds or finds
 * it already there, atomically, on every server sharing the database.
 *
 * @return bool
 */
function vufb_db_lock() {
	global $wpdb;
	$start = microtime( true );
	do {
		$got = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('vufeedback_lock', %s, 'off')", (string) time() ) );
		if ( 1 === $got ) {
			return true;
		}
		$since = (int) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'vufeedback_lock'" );
		if ( $since && time() - $since > 30 ) {
			$wpdb->delete( $wpdb->options, array( 'option_name' => 'vufeedback_lock' ) ); // Left by a crashed request.
			continue;
		}
		usleep( 50000 );
	} while ( microtime( true ) - $start < 5 );
	return false;
}

/**
 * Release the database lock.
 *
 * @return void
 */
function vufb_db_unlock() {
	global $wpdb;
	$wpdb->delete( $wpdb->options, array( 'option_name' => 'vufeedback_lock' ) );
}

/**
 * Settings: review_key, admin_key, enabled.
 *
 * @return array
 */
function vufb_config() {
	if ( ! vufb_using_db() ) {
		return vufb_file_config();
	}
	vufb_db_import_files();
	$c = vufb_db_get( 'vufeedback_config' ) ?: array();
	return array(
		'review_key' => (string) ( $c['review_key'] ?? '' ),
		'admin_key'  => (string) ( $c['admin_key'] ?? '' ),
		'enabled'    => (string) ( $c['enabled'] ?? '1' ),
	);
}

/**
 * Save settings.
 *
 * @param array $c Settings.
 * @return bool
 */
function vufb_save_config( array $c ) {
	return vufb_using_db() ? vufb_db_set( 'vufeedback_config', $c ) : vufb_file_save_config( $c );
}

/**
 * All pins.
 *
 * On WordPress 2.0.0+ the comments live in their own tables (see hub.php);
 * before the tables exist the option is still read. Plain HTML keeps files.
 *
 * @return array
 */
function vufb_pins() {
	if ( ! vufb_using_db() ) {
		return vufb_file_pins();
	}
	// Tables alone are not enough: until migrate finishes the option is still truth.
	if ( vufb_hub_tables_ready() && get_option( 'vufeedback_pins_migrated' ) ) {
		return vufb_table_pins();
	}
	vufb_db_import_files();
	return vufb_db_get( 'vufeedback_pins' ) ?: array();
}

/* ------------------------------------------------------------------------
 * Table storage (WordPress 2.0.0+). The comments, their replies and the hub
 * outbox each have their own table, so a reply or a status change touches one
 * row instead of rewriting every comment. The tables are created on activation
 * and by vufb_hub_maybe_install(); see hub.php. These helpers only read and
 * write rows, so they are safe to load everywhere even though the tables only
 * exist on WordPress.
 * --------------------------------------------------------------------- */

/**
 * The full name of one of the plugin's tables.
 *
 * @param string $which pins|replies|outbox.
 * @return string
 */
function vufb_table_name( $which ) {
	global $wpdb;
	return $wpdb->prefix . 'vufeedback_' . $which;
}

/**
 * Whether the comments table exists, so table storage can be used.
 *
 * @return bool
 */
function vufb_hub_tables_ready() {
	if ( ! vufb_using_db() ) {
		return false;
	}
	global $wpdb;
	$table = vufb_table_name( 'pins' );
	return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
}

/**
 * A DATETIME from the database as an ISO-8601 UTC string, which is what the
 * widget and the review page expect (the old file/option storage used
 * gmdate('c')).
 *
 * @param string $dt DATETIME value (UTC).
 * @return string
 */
function vufb_iso( $dt ) {
	$t = $dt ? strtotime( $dt . ' UTC' ) : 0;
	return gmdate( 'c', $t ?: time() );
}

/**
 * One comment row, or null.
 *
 * @param string $uuid pin_uuid.
 * @return array|null
 */
function vufb_table_get_pin( $uuid ) {
	global $wpdb;
	$pins = vufb_table_name( 'pins' );
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $pins WHERE pin_uuid = %s", $uuid ), ARRAY_A );
}

/**
 * Add a comment. $fields are column => value.
 *
 * @param array $fields Columns.
 * @return string pin_uuid.
 */
function vufb_table_insert_pin( array $fields ) {
	global $wpdb;
	$wpdb->insert( vufb_table_name( 'pins' ), $fields );
	return (string) ( $fields['pin_uuid'] ?? '' );
}

/**
 * Update a comment by pin_uuid. updated_at is set unless given.
 *
 * @param string $uuid   pin_uuid.
 * @param array  $fields Columns to change.
 * @return void
 */
function vufb_table_update_pin( $uuid, array $fields ) {
	global $wpdb;
	if ( ! isset( $fields['updated_at'] ) ) {
		$fields['updated_at'] = gmdate( 'Y-m-d H:i:s' );
	}
	$wpdb->update( vufb_table_name( 'pins' ), $fields, array( 'pin_uuid' => $uuid ) );
}

/**
 * Delete a comment and its replies.
 *
 * @param string $uuid pin_uuid.
 * @return void
 */
function vufb_table_delete_pin( $uuid ) {
	global $wpdb;
	$wpdb->delete( vufb_table_name( 'replies' ), array( 'pin_uuid' => $uuid ) );
	$wpdb->delete( vufb_table_name( 'pins' ), array( 'pin_uuid' => $uuid ) );
}

/**
 * Add a reply to a comment and touch the comment's updated_at.
 *
 * @param string $uuid  pin_uuid.
 * @param array  $reply direction, body, confirming, author, event_id, created_at.
 * @return void
 */
function vufb_table_add_reply( $uuid, array $reply ) {
	global $wpdb;
	$wpdb->insert(
		vufb_table_name( 'replies' ),
		array(
			'pin_uuid'   => $uuid,
			'direction'  => 'down' === ( $reply['direction'] ?? '' ) ? 'down' : 'up',
			'body'       => (string) ( $reply['body'] ?? '' ),
			'confirming' => empty( $reply['confirming'] ) ? 0 : 1,
			'author'     => (string) ( $reply['author'] ?? '' ),
			'event_id'   => $reply['event_id'] ?? null,
			'created_at' => $reply['created_at'] ?? gmdate( 'Y-m-d H:i:s' ),
		)
	);
	$wpdb->update( vufb_table_name( 'pins' ), array( 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'pin_uuid' => $uuid ) );
}

/**
 * Whether a comment's amend.created event has reached the CRM. A public_id
 * means it certainly has; otherwise the outbox row's status is the truth.
 *
 * @param array $row Comment row.
 * @return bool
 */
function vufb_table_create_delivered( array $row ) {
	if ( ! empty( $row['public_id'] ) ) {
		return true;
	}
	if ( empty( $row['create_event_id'] ) ) {
		return false;
	}
	global $wpdb;
	$outbox = vufb_table_name( 'outbox' );
	return 'delivered' === $wpdb->get_var( $wpdb->prepare( "SELECT status FROM $outbox WHERE event_id = %s", $row['create_event_id'] ) );
}

/**
 * Attachments as the pin list returns them: id, name, size. Never a data URL.
 *
 * @param string|null $json Stored JSON.
 * @return array
 */
function vufb_table_public_attachments( $json ) {
	$out = array();
	foreach ( json_decode( $json ?: '[]', true ) ?: array() as $a ) {
		if ( ! is_array( $a ) ) {
			continue;
		}
		unset( $a['data'] );
		$out[] = $a;
	}
	return $out;
}

/**
 * A comment row as the JS-facing shape the widget and review page expect.
 *
 * @param array      $row     Comment row.
 * @param array|null $replies Reply rows, or null to fetch them.
 * @return array
 */
function vufb_table_shape( array $row, $replies = null ) {
	global $wpdb;
	if ( null === $replies ) {
		$rt      = vufb_table_name( 'replies' );
		$replies = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $rt WHERE pin_uuid = %s ORDER BY created_at ASC, id ASC", $row['pin_uuid'] ), ARRAY_A );
	}
	$out_replies = array();
	foreach ( (array) $replies as $r ) {
		$out_replies[] = array(
			'author'     => (string) $r['author'],
			'text'       => (string) $r['body'],
			'created'    => vufb_iso( $r['created_at'] ),
			'confirming' => (bool) (int) $r['confirming'],
			'direction'  => (string) $r['direction'],
		);
	}
	$delivered = vufb_table_create_delivered( $row );
	$locked    = ! empty( $row['public_id'] ) || $delivered;
	return array(
		'id'              => (string) $row['pin_uuid'],
		'created'         => vufb_iso( $row['created_at'] ),
		'status'          => (string) ( $row['status'] ?: 'with_the_team' ),
		'page'            => (string) $row['page_path'],
		'title'           => (string) $row['title'],
		'author'          => (string) $row['author'],
		'type'            => (string) $row['type'],
		'priority'        => (string) $row['priority'],
		'text'            => (string) $row['body'],
		'selector'        => (string) $row['selector'],
		'rx'              => (float) $row['rx'],
		'ry'              => (float) $row['ry'],
		'docX'            => (int) $row['doc_x'],
		'docY'            => (int) $row['doc_y'],
		'snippet'         => (string) $row['snippet'],
		'viewport'        => (string) $row['viewport'],
		'ua'              => (string) $row['ua'],
		'replies'         => $out_replies,
		'attachments'     => vufb_table_public_attachments( $row['attachments'] ),
		'public_id'       => $row['public_id'],
		'hub_eligible'    => (int) $row['hub_eligible'],
		'create_event_id' => $row['create_event_id'],
		'delivered'       => $delivered,
		'locked'          => (bool) $locked,
		'deletable'       => ! $locked,
	);
}

/**
 * Every comment as the JS-facing shape, oldest first. With $since (a DATETIME
 * or ISO string) only comments changed at or after it, for the REST sync.
 *
 * @param string|null $since Lower bound on updated_at.
 * @return array
 */
function vufb_table_pins( $since = null ) {
	global $wpdb;
	$pins = vufb_table_name( 'pins' );
	$rt   = vufb_table_name( 'replies' );

	if ( $since ) {
		$bound = gmdate( 'Y-m-d H:i:s', strtotime( $since ) ?: time() );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $pins WHERE updated_at >= %s ORDER BY created_at ASC, id ASC", $bound ), ARRAY_A );
	} else {
		$rows = $wpdb->get_results( "SELECT * FROM $pins ORDER BY created_at ASC, id ASC", ARRAY_A );
	}
	if ( ! $rows ) {
		return array();
	}

	// One query for every reply, grouped by comment.
	$uuids  = wp_list_pluck( $rows, 'pin_uuid' );
	$place  = implode( ',', array_fill( 0, count( $uuids ), '%s' ) );
	$reps   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $rt WHERE pin_uuid IN ($place) ORDER BY created_at ASC, id ASC", $uuids ), ARRAY_A );
	$by_pin = array();
	foreach ( (array) $reps as $r ) {
		$by_pin[ $r['pin_uuid'] ][] = $r;
	}

	$out = array();
	foreach ( $rows as $row ) {
		$out[] = vufb_table_shape( $row, $by_pin[ $row['pin_uuid'] ] ?? array() );
	}
	return $out;
}

/**
 * Change the pins under the lock. The callback receives the pins by reference
 * and its return value is passed back. On failure, returns a RuntimeException
 * whose message is shown to the reviewer.
 *
 * @param callable $mutate Callback.
 * @return mixed
 */
function vufb_save_pins( callable $mutate ) {
	if ( ! vufb_using_db() ) {
		return vufb_file_save_pins( $mutate );
	}
	vufb_db_import_files();
	if ( ! vufb_db_lock() ) {
		return new RuntimeException( 'busy, please try again' );
	}
	$pins   = vufb_db_get( 'vufeedback_pins' ) ?: array();
	$result = $mutate( $pins );
	$saved  = vufb_db_set( 'vufeedback_pins', array_values( $pins ) );
	vufb_db_unlock();
	return $saved ? $result : new RuntimeException( 'could not save to the database' );
}

/**
 * Why comments can't be saved, or '' if they can. Settings page.
 *
 * @return string
 */
function vufb_storage_problem() {
	if ( ! vufb_using_db() ) {
		return vufb_file_storage_problem();
	}
	if ( ! vufb_db_lock() ) {
		return 'Could not take the save lock in the database.';
	}
	vufb_db_unlock();
	return '';
}

/**
 * Whether attachments can be saved, or why not. Settings page.
 *
 * @return string
 */
function vufb_attachments_problem() {
	$dir = VUFB_DATA_DIR . '/files';
	if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) ) {
		return 'The attachments folder could not be created.';
	}
	return is_writable( $dir ) ? '' : 'The attachments folder is not writable.';
}
