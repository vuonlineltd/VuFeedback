<?php
/**
 * VuFeedback hub: the bridge between a WordPress site and the Vu CRM.
 *
 * WordPress only (this file is required from vufeedback.php, which exits first
 * on a direct request, so it never loads on a plain HTML site). The hub is
 * switched on entirely in wp-config.php:
 *
 *   define('VUFEEDBACK_HUB_URL',    'https://crm…/vu_amends/events');
 *   define('VUFEEDBACK_HUB_KEY',    'vfk_…');
 *   define('VUFEEDBACK_HUB_SECRET', '…');
 *
 * With all three set, every comment and reply a reviewer leaves is sent to the
 * CRM (an "amend"), and the CRM owns the status from then on: it pushes status
 * changes and its own replies back through the REST routes below. Without the
 * constants the plugin behaves as 1.5.0 did, only with the new tables and the
 * new status words.
 *
 * What this file holds:
 *   - the tables (created on activation and checked on every admin load),
 *   - the one-off migration of 1.x comments from the option into the tables,
 *   - the outbox (events waiting to go to the CRM) and the drain that sends
 *     them, signed, with backoff,
 *   - the REST routes the CRM calls back on (Application Password + a cap),
 *   - an optional Abilities API mirror of the same three operations.
 *
 * @package VuFeedback
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const VUFB_HUB_DB_VERSION = '2.0.3';

/* Delivery backoff: minutes-as-seconds between tries. After the last one the
 * event is marked failed. 1m, 5m, 30m, 2h, 6h. */
const VUFB_HUB_BACKOFF = array( 60, 300, 1800, 7200, 21600 );

/**
 * Whether the hub is configured. True only when all three constants are
 * non-empty strings; anything missing leaves the plugin in its 1.5.0 behaviour.
 *
 * @return bool
 */
function vufb_hub_connected() {
	foreach ( array( 'VUFEEDBACK_HUB_URL', 'VUFEEDBACK_HUB_KEY', 'VUFEEDBACK_HUB_SECRET' ) as $c ) {
		if ( ! defined( $c ) || ! is_string( constant( $c ) ) || '' === constant( $c ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Clip a string to a max length without needing mbstring.
 *
 * @param string $text Text.
 * @param int    $max  Max characters.
 * @return string
 */
function vufb_hub_clip( $text, $max ) {
	if ( function_exists( 'mb_substr' ) ) {
		return mb_substr( $text, 0, $max );
	}
	return substr( $text, 0, $max );
}

/* ------------------------------------------------------------------------
 * Install: tables, migration, the sync capability.
 * --------------------------------------------------------------------- */

/**
 * Create (or update) the three tables with dbDelta.
 *
 * @return void
 */
function vufb_hub_install_tables() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$charset_collate = $wpdb->get_charset_collate();
	$pins            = vufb_table_name( 'pins' );
	$replies         = vufb_table_name( 'replies' );
	$outbox          = vufb_table_name( 'outbox' );

	dbDelta(
		"CREATE TABLE $pins (
  id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  pin_uuid CHAR(36) NOT NULL,
  page_url TEXT,
  page_path VARCHAR(500),
  title VARCHAR(200),
  author VARCHAR(80),
  type VARCHAR(20),
  priority VARCHAR(20),
  body TEXT,
  selector TEXT,
  snippet VARCHAR(160),
  rx DOUBLE,
  ry DOUBLE,
  doc_x INT,
  doc_y INT,
  viewport VARCHAR(40),
  offset_xy VARCHAR(64),
  ua VARCHAR(300),
  queried_object_id BIGINT(20) NULL,
  is_product TINYINT(1) DEFAULT 0,
  status VARCHAR(32) NOT NULL DEFAULT 'with_the_team',
  public_id CHAR(36) NULL,
  create_event_id CHAR(36) NULL,
  hub_eligible TINYINT(1) DEFAULT 0,
  attachments LONGTEXT,
  created_at DATETIME,
  updated_at DATETIME,
  PRIMARY KEY  (id),
  UNIQUE KEY pin_uuid (pin_uuid),
  KEY updated_at (updated_at)
) $charset_collate;"
	);

	dbDelta(
		"CREATE TABLE $replies (
  id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  pin_uuid CHAR(36) NOT NULL,
  direction VARCHAR(4) NOT NULL DEFAULT 'up',
  body TEXT,
  confirming TINYINT(1) DEFAULT 0,
  author VARCHAR(80),
  event_id CHAR(36) NULL,
  created_at DATETIME,
  PRIMARY KEY  (id),
  KEY pin_uuid (pin_uuid)
) $charset_collate;"
	);

	dbDelta(
		"CREATE TABLE $outbox (
  id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  event_id CHAR(36) NOT NULL,
  kind VARCHAR(32) NOT NULL,
  pin_uuid CHAR(36) NULL,
  payload LONGTEXT,
  status VARCHAR(16) NOT NULL DEFAULT 'pending',
  attempts INT DEFAULT 0,
  next_attempt_at DATETIME NULL,
  last_error VARCHAR(500),
  created_at DATETIME,
  delivered_at DATETIME NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY event_id (event_id),
  KEY status (status)
) $charset_collate;"
	);
}

/**
 * Stop WordPress autoloading the comments option on every request. A large
 * autoloaded option was exhausting 128M during block registration on upgrade.
 *
 * @return void
 */
function vufb_hub_force_pins_not_autoloaded() {
	static $done = false;
	if ( $done || get_option( 'vufeedback_autoload_fixed' ) ) {
		$done = true;
		return;
	}
	global $wpdb;
	$n = (int) $wpdb->query(
		"UPDATE {$wpdb->options} SET autoload = 'no' WHERE option_name IN ('vufeedback_pins','vufeedback_config','vufeedback_slack','vufeedback_slack_state') AND autoload NOT IN ('no','off')"
	);
	if ( $n > 0 ) {
		wp_cache_delete( 'alloptions', 'options' );
	}
	update_option( 'vufeedback_autoload_fixed', 1, false );
	$done = true;
}

/**
 * One pin from the 1.x option shape into the pins/replies tables.
 *
 * @param array $p Option pin.
 * @return void
 */
function vufb_hub_migrate_one_pin( array $p ) {
	static $status_map = null;
	if ( null === $status_map ) {
		$status_map = array(
			'open'     => 'with_the_team',
			'progress' => 'with_the_team',
			'resolved' => 'done_please_check',
		);
	}

	$uuid = wp_generate_uuid4();
	$page = (string) ( $p['page'] ?? '' );
	$url  = ( $page && preg_match( '#^https?://#i', $page ) ) ? $page : home_url( $page );
	$when = ! empty( $p['created'] ) ? gmdate( 'Y-m-d H:i:s', strtotime( $p['created'] ) ?: time() ) : gmdate( 'Y-m-d H:i:s' );

	vufb_table_insert_pin(
		array(
			'pin_uuid'     => $uuid,
			'page_url'     => $url,
			'page_path'    => $page,
			'title'        => vufb_hub_clip( (string) ( $p['title'] ?? '' ), 200 ),
			'author'       => vufb_hub_clip( (string) ( $p['author'] ?? '' ), 80 ),
			'type'         => vufb_hub_clip( (string) ( $p['type'] ?? 'change' ), 20 ),
			'priority'     => vufb_hub_clip( (string) ( $p['priority'] ?? 'normal' ), 20 ),
			'body'         => (string) ( $p['text'] ?? '' ),
			'selector'     => (string) ( $p['selector'] ?? '' ),
			'snippet'      => vufb_hub_clip( (string) ( $p['snippet'] ?? '' ), 160 ),
			'rx'           => (float) ( $p['rx'] ?? 0.5 ),
			'ry'           => (float) ( $p['ry'] ?? 0.5 ),
			'doc_x'        => (int) ( $p['docX'] ?? 0 ),
			'doc_y'        => (int) ( $p['docY'] ?? 0 ),
			'viewport'     => vufb_hub_clip( (string) ( $p['viewport'] ?? '' ), 40 ),
			'offset_xy'    => (int) ( $p['docX'] ?? 0 ) . ',' . (int) ( $p['docY'] ?? 0 ),
			'ua'           => vufb_hub_clip( (string) ( $p['ua'] ?? '' ), 300 ),
			'status'       => $status_map[ $p['status'] ?? '' ] ?? 'with_the_team',
			'hub_eligible' => 0,
			'attachments'  => wp_json_encode( $p['attachments'] ?? array() ),
			'created_at'   => $when,
			'updated_at'   => $when,
		)
	);
	foreach ( (array) ( $p['replies'] ?? array() ) as $r ) {
		vufb_table_add_reply(
			$uuid,
			array(
				'direction'  => 'up',
				'body'       => (string) ( $r['text'] ?? '' ),
				'confirming' => 0,
				'author'     => vufb_hub_clip( (string) ( $r['author'] ?? '' ), 80 ),
				'created_at' => ! empty( $r['created'] ) ? gmdate( 'Y-m-d H:i:s', strtotime( $r['created'] ) ?: time() ) : $when,
			)
		);
	}
}

/**
 * Move a few 1.x comments into the tables per cron tick. Never runs during
 * plugin load / init / admin_init — those paths OOM'd 128M hosts.
 *
 * The option stays the live source until the migrated flag is set, so the site
 * keeps working while batches run.
 *
 * @return void
 */
function vufb_hub_migrate_batch() {
	global $wpdb;
	if ( get_option( 'vufeedback_pins_migrated' ) ) {
		return;
	}
	if ( ! vufb_hub_tables_ready() ) {
		return;
	}

	// Hosts often pin PHP at 128M; try to climb for this background job only.
	if ( function_exists( 'wp_raise_memory_limit' ) ) {
		wp_raise_memory_limit( 'admin' );
	}
	if ( function_exists( 'ini_set' ) ) {
		@ini_set( 'memory_limit', '512M' ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed
	}

	$raw_len = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT LENGTH(option_value) FROM {$wpdb->options} WHERE option_name = %s",
			'vufeedback_pins'
		)
	);
	if ( $raw_len < 10 ) {
		update_option( 'vufeedback_pins_migrated', 1, false );
		delete_option( 'vufeedback_pins_migrate_at' );
		return;
	}

	$old = vufb_db_get( 'vufeedback_pins' );
	if ( ! is_array( $old ) || ! $old ) {
		update_option( 'vufeedback_pins_migrated', 1, false );
		delete_option( 'vufeedback_pins_migrate_at' );
		return;
	}

	$count = count( $old );
	$at    = (int) get_option( 'vufeedback_pins_migrate_at', 0 );
	if ( 0 === $at ) {
		$pins_table    = vufb_table_name( 'pins' );
		$replies_table = vufb_table_name( 'replies' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from vufb_table_name().
		$wpdb->query( "TRUNCATE TABLE $replies_table" );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "TRUNCATE TABLE $pins_table" );
	}

	$batch = 3;
	$slice = array_slice( $old, $at, $batch );
	unset( $old );
	foreach ( $slice as $p ) {
		if ( is_array( $p ) ) {
			vufb_hub_migrate_one_pin( $p );
		}
	}
	$moved = count( $slice );
	unset( $slice, $p );

	$at += $moved;
	if ( $at >= $count || 0 === $moved ) {
		update_option( 'vufeedback_pins_migrated', 1, false );
		delete_option( 'vufeedback_pins_migrate_at' );
		return;
	}

	update_option( 'vufeedback_pins_migrate_at', $at, false );
	if ( ! wp_next_scheduled( 'vufb_hub_migrate_batch' ) ) {
		wp_schedule_single_event( time() + 2, 'vufb_hub_migrate_batch' );
	}
}

/**
 * Give the administrator role the capability the REST routes need.
 *
 * @return void
 */
function vufb_hub_add_cap() {
	$role = get_role( 'administrator' );
	if ( $role && ! $role->has_cap( 'vufeedback_sync' ) ) {
		$role->add_cap( 'vufeedback_sync' );
	}
}

/**
 * Lightweight install: tables, capability, cron. Never loads or migrates the
 * comments option in-request (unserializing it OOMs 128M hosts, and WP-Cron
 * migrate batches did the same on the next page view).
 *
 * Sites that already have comments keep the 1.5.0 option as live storage
 * (`vufeedback_pins_migrated` stays off). Empty sites use the new tables.
 *
 * @return void
 */
function vufb_hub_install() {
	vufb_hub_force_pins_not_autoloaded();
	vufb_hub_install_tables();
	vufb_hub_add_cap();
	vufb_hub_schedule_cron();
	update_option( 'vufeedback_db_version', VUFB_HUB_DB_VERSION, false );

	// Cancel any migrate jobs left by 2.0.1/2.0.2 — they load the whole option.
	wp_clear_scheduled_hook( 'vufb_hub_migrate_batch' );

	if ( get_option( 'vufeedback_pins_migrated' ) ) {
		return;
	}

	global $wpdb;
	$raw_len = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT LENGTH(option_value) FROM {$wpdb->options} WHERE option_name = %s",
			'vufeedback_pins'
		)
	);
	if ( $raw_len < 10 ) {
		update_option( 'vufeedback_pins_migrated', 1, false );
	}
	// Non-empty option: leave migrated off so list/add keep using the option.
}

/**
 * Run the light install when the stored schema version is behind. Hooked to
 * admin_init and the ajax API — never to front-end init.
 *
 * @return void
 */
function vufb_hub_maybe_install() {
	if ( ! vufb_using_db() ) {
		return;
	}
	if ( get_option( 'vufeedback_db_version' ) !== VUFB_HUB_DB_VERSION ) {
		vufb_hub_install();
	}
}

/**
 * Wrap event data in the CRM envelope (§2 of the amend hub brief).
 *
 * @param string      $event    amend.created|amend.replied|amend.attached|amend.round_finished.
 * @param string      $event_id The event's id (also the idempotency key).
 * @param array       $data     The event's payload.
 * @param string|null $pin_uuid Pin id for subject, or null for round_finished.
 * @return array
 */
function vufb_hub_wrap( $event, $event_id, array $data, $pin_uuid = null ) {
	$out = array(
		'event_id'       => $event_id,
		'event'          => $event,
		'occurred_at'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
		'source'         => 'vufeedback',
		'schema_version' => 1,
		'site'           => array( 'url' => home_url( '/' ) ),
		'data'           => $data,
	);
	if ( $pin_uuid ) {
		$out['subject'] = array(
			'type' => 'pin',
			'id'   => $pin_uuid,
		);
	}
	return $out;
}

/**
 * Keep a screenshot only when the CRM would accept it. Invalid values become
 * empty so the pin is still stored.
 *
 * @param mixed $raw Client data URL, or anything else.
 * @return string Valid data URL, or ''.
 */
function vufb_hub_screenshot( $raw ) {
	if ( ! is_string( $raw ) ) {
		return '';
	}
	$raw = trim( $raw );
	if ( '' === $raw ) {
		return '';
	}
	if ( ! preg_match( '#^data:image/(jpeg|jpg|png|webp);base64,([a-z0-9+/=\r\n]+)$#i', $raw, $m ) ) {
		return '';
	}
	$b64   = preg_replace( '/\s+/', '', $m[2] );
	$bytes = base64_decode( $b64, true );
	if ( ! is_string( $bytes ) || '' === $bytes || strlen( $bytes ) > 400000 ) {
		return '';
	}
	if ( ! function_exists( 'getimagesizefromstring' ) ) {
		return '';
	}
	$info = @getimagesizefromstring( $bytes );
	if ( ! is_array( $info ) || empty( $info['mime'] ) ) {
		return '';
	}
	$mime = (string) $info['mime'];
	$kind = strtolower( $m[1] );
	$ok   = ( 'image/jpeg' === $mime && in_array( $kind, array( 'jpeg', 'jpg' ), true ) )
		|| ( 'image/png' === $mime && 'png' === $kind )
		|| ( 'image/webp' === $mime && 'webp' === $kind );
	if ( ! $ok ) {
		return '';
	}
	$prefix = 'image/jpeg' === $mime ? 'data:image/jpeg;base64,' : 'data:' . $mime . ';base64,';
	return $prefix . $b64;
}

/**
 * Drop screenshot from a created envelope when the signed JSON would exceed
 * the CRM's 786432-byte body limit.
 *
 * @param array $envelope Envelope.
 * @return array
 */
function vufb_hub_fit_created( array $envelope ) {
	$json = wp_json_encode( $envelope );
	if ( is_string( $json ) && strlen( $json ) > 786432 && isset( $envelope['data']['screenshot'] ) ) {
		unset( $envelope['data']['screenshot'] );
	}
	return $envelope;
}

/**
 * The amend.created envelope for a comment row.
 *
 * @param array       $row        Comment row.
 * @param string|null $email      Reviewer email, or null.
 * @param string      $event_id   Event id.
 * @param string      $screenshot Optional JPEG/PNG/WebP data URL.
 * @return array
 */
function vufb_hub_envelope_created( array $row, $email, $event_id, $screenshot = '', array $files = array() ) {
	// The CRM wants the viewport width only; the full "1440x900" stays in the DB.
	$width = $row['viewport'] ? (string) (int) explode( 'x', (string) $row['viewport'] )[0] : '';
	$data  = array(
		'source_pin_id'     => $row['pin_uuid'],
		'page_url'          => $row['page_url'],
		'selector'          => $row['selector'],
		'snippet'           => vufb_hub_clip( (string) $row['snippet'], 120 ),
		'viewport'          => $width,
		'offset'            => (string) $row['offset_xy'],
		'queried_object_id' => null !== $row['queried_object_id'] && '' !== $row['queried_object_id'] ? (int) $row['queried_object_id'] : null,
		'is_product'        => (bool) (int) $row['is_product'],
		'body'              => vufb_hub_clip( (string) $row['body'], 5000 ),
		'reviewer_email'    => $email,
		'files'             => $files,
	);
	$shot = vufb_hub_screenshot( $screenshot );
	if ( '' !== $shot ) {
		$data['screenshot'] = $shot;
	}
	return vufb_hub_fit_created( vufb_hub_wrap( 'amend.created', $event_id, $data, $row['pin_uuid'] ) );
}

/**
 * The amend.replied envelope.
 *
 * @param array       $row        Comment row.
 * @param string      $body       Reply text.
 * @param string      $author     Reply author (kept locally; not sent to the CRM).
 * @param bool        $confirming Whether this reply confirms the change looks right.
 * @param string|null $email      Reviewer email, or null.
 * @param string      $event_id   Event id.
 * @return array
 */
function vufb_hub_envelope_replied( array $row, $body, $author, $confirming, $email, $event_id, array $files = array() ) {
	unset( $author );
	$data = array(
		'source_pin_id'  => $row['pin_uuid'],
		'body'           => vufb_hub_clip( (string) $body, 5000 ),
		'reviewer_email' => $email,
		'confirming'     => (bool) $confirming,
		'files'          => $files,
	);
	return vufb_hub_wrap( 'amend.replied', $event_id, $data, $row['pin_uuid'] );
}

/**
 * The amend.attached envelope: files added after the comment or reply was sent,
 * or files that did not fit on amend.created.
 *
 * @param array       $row      Comment row.
 * @param array       $files    At least one CRM file object.
 * @param string      $body     Short note, or ''.
 * @param string|null $email    Reviewer email, or null.
 * @param string      $event_id Event id.
 * @return array
 */
function vufb_hub_envelope_attached( array $row, array $files, $body, $email, $event_id ) {
	$data = array(
		'source_pin_id'  => $row['pin_uuid'],
		'body'           => vufb_hub_clip( (string) $body, 5000 ),
		'reviewer_email' => $email,
		'files'          => $files,
	);
	return vufb_hub_wrap( 'amend.attached', $event_id, $data, $row['pin_uuid'] );
}

/**
 * Original filename only, as the CRM stores it.
 *
 * @param string $name Client filename, possibly a path.
 * @return string
 */
function vufb_hub_file_name( $name ) {
	$name = str_replace( '\\', '/', (string) $name );
	$base = basename( $name );
	$base = preg_replace( '/[\x00-\x1F\x7F]/', '', $base );
	$base = is_string( $base ) ? trim( $base ) : '';
	if ( '' === $base || '.' === $base || '..' === $base ) {
		$base = 'file';
	}
	return function_exists( 'mb_substr' ) ? mb_substr( $base, 0, 80 ) : substr( $base, 0, 80 );
}

/**
 * True when a PDF is the kind the CRM will accept.
 *
 * @param string $bytes File bytes.
 * @return bool
 */
function vufb_hub_pdf_ok( $bytes ) {
	if ( ! is_string( $bytes ) || strncmp( $bytes, '%PDF-', 5 ) !== 0 ) {
		return false;
	}
	if ( preg_match( '/\/(?:JavaScript|JS|Launch|OpenAction|AA|EmbeddedFile|RichMedia|SubmitForm|ImportData)\b/i', $bytes ) ) {
		return false;
	}
	return false === stripos( $bytes, 'javascript:' );
}

/**
 * Shrink a photo to a JPEG that fits the CRM's 200000-byte file limit.
 *
 * @param string $bytes Image bytes.
 * @return string JPEG bytes, or ''.
 */
function vufb_hub_shrink_jpeg( $bytes ) {
	if ( ! function_exists( 'imagecreatefromstring' ) || ! function_exists( 'imagejpeg' ) ) {
		return '';
	}
	$im = @imagecreatefromstring( $bytes );
	if ( ! $im ) {
		return '';
	}
	if ( function_exists( 'imagepalettetotruecolor' ) ) {
		@imagepalettetotruecolor( $im );
	}
	$w      = imagesx( $im );
	$h      = imagesy( $im );
	$canvas = imagecreatetruecolor( max( 1, $w ), max( 1, $h ) );
	$white  = imagecolorallocate( $canvas, 255, 255, 255 );
	imagefilledrectangle( $canvas, 0, 0, $w, $h, $white );
	imagecopy( $canvas, $im, 0, 0, 0, 0, $w, $h );
	imagedestroy( $im );
	$im = $canvas;

	for ( $pass = 0; $pass < 8; $pass++ ) {
		foreach ( array( 82, 72, 62, 52, 42 ) as $quality ) {
			ob_start();
			imagejpeg( $im, null, $quality );
			$out = ob_get_clean();
			if ( is_string( $out ) && '' !== $out && strlen( $out ) <= 200000 ) {
				imagedestroy( $im );
				return $out;
			}
		}
		$nw   = max( 1, (int) floor( imagesx( $im ) * 0.75 ) );
		$nh   = max( 1, (int) floor( imagesy( $im ) * 0.75 ) );
		$next = imagecreatetruecolor( $nw, $nh );
		imagecopyresampled( $next, $im, 0, 0, 0, 0, $nw, $nh, imagesx( $im ), imagesy( $im ) );
		imagedestroy( $im );
		$im = $next;
	}
	imagedestroy( $im );
	return '';
}

/**
 * One CRM file object, or null when the file must stay on the site.
 *
 * @param string $path      Stored file path.
 * @param string $orig_name Original filename.
 * @return array{name:string,data:string}|null
 */
function vufb_hub_prepare_file( $path, $orig_name ) {
	if ( ! is_string( $path ) || ! is_file( $path ) ) {
		return null;
	}
	$bytes = file_get_contents( $path );
	if ( ! is_string( $bytes ) || '' === $bytes ) {
		return null;
	}
	$name = vufb_hub_file_name( $orig_name );

	if ( strncmp( $bytes, '%PDF-', 5 ) === 0 ) {
		if ( ! vufb_hub_pdf_ok( $bytes ) || strlen( $bytes ) > 200000 ) {
			return null;
		}
		return array(
			'name' => $name,
			'data' => 'data:application/pdf;base64,' . base64_encode( $bytes ),
		);
	}

	if ( ! function_exists( 'getimagesizefromstring' ) ) {
		return null;
	}
	$info = @getimagesizefromstring( $bytes );
	if ( ! is_array( $info ) || empty( $info['mime'] ) ) {
		return null;
	}
	$mime = (string) $info['mime'];
	if ( ! in_array( $mime, array( 'image/jpeg', 'image/png', 'image/webp', 'image/gif' ), true ) ) {
		return null;
	}

	if ( strlen( $bytes ) > 200000 ) {
		$jpeg = vufb_hub_shrink_jpeg( $bytes );
		if ( '' === $jpeg ) {
			return null;
		}
		$stem = preg_replace( '/\.[^.]+$/', '', $name );
		return array(
			'name' => ( is_string( $stem ) && '' !== $stem ? $stem : 'file' ) . '.jpg',
			'data' => 'data:image/jpeg;base64,' . base64_encode( $jpeg ),
		);
	}

	return array(
		'name' => $name,
		'data' => 'data:' . $mime . ';base64,' . base64_encode( $bytes ),
	);
}

/**
 * Decoded size of a CRM file object.
 *
 * @param array $file File object.
 * @return int
 */
function vufb_hub_file_bytes( array $file ) {
	$data = isset( $file['data'] ) ? (string) $file['data'] : '';
	$pos  = strpos( $data, ',' );
	if ( false === $pos ) {
		return 0;
	}
	$raw = base64_decode( preg_replace( '/\s+/', '', substr( $data, $pos + 1 ) ), true );
	return is_string( $raw ) ? strlen( $raw ) : 0;
}

/**
 * CRM-safe files from newly stored site attachments.
 *
 * @param array $attachments Attachment rows just saved on the pin.
 * @return array
 */
function vufb_hub_files_from_attachments( array $attachments ) {
	$dir   = function_exists( 'vufb_files_dir' ) ? vufb_files_dir() : '';
	$files = array();
	foreach ( $attachments as $a ) {
		if ( ! is_array( $a ) || empty( $a['id'] ) ) {
			continue;
		}
		$prepared = vufb_hub_prepare_file( $dir . '/' . $a['id'], isset( $a['name'] ) ? (string) $a['name'] : '' );
		if ( null !== $prepared ) {
			$files[] = $prepared;
		}
	}
	return $files;
}

/**
 * Take the next batch that meets the 3-file and 400000-byte limits.
 *
 * @param array $files Remaining files, consumed in place.
 * @return array
 */
function vufb_hub_take_file_batch( array &$files ) {
	$batch = array();
	$total = 0;
	$rest  = array();
	foreach ( $files as $file ) {
		$len = vufb_hub_file_bytes( $file );
		if ( $len < 1 || $len > 200000 ) {
			continue;
		}
		if ( count( $batch ) < 3 && ( $total + $len ) <= 400000 ) {
			$batch[] = $file;
			$total  += $len;
		} else {
			$rest[] = $file;
		}
	}
	$files = $rest;
	return $batch;
}

/**
 * Byte length of the JSON the drain will sign.
 *
 * @param array $envelope Envelope.
 * @return int
 */
function vufb_hub_json_len( array $envelope ) {
	$json = wp_json_encode( $envelope );
	return is_string( $json ) ? strlen( $json ) : 0;
}

/**
 * Put as many files as fit on this event. Create keeps the screenshot when
 * screenshot plus files would exceed 786432 bytes, and leaves those files
 * for amend.attached.
 *
 * @param array $envelope Envelope, already wrapped.
 * @param array $files    Candidate files.
 * @return array{0:array,1:array} Envelope and leftover files.
 */
function vufb_hub_fit_files( array $envelope, array $files ) {
	$event = isset( $envelope['event'] ) ? (string) $envelope['event'] : '';
	$batch = vufb_hub_take_file_batch( $files );
	$envelope['data']['files'] = $batch;

	$has_shot = ( 'amend.created' === $event && ! empty( $envelope['data']['screenshot'] ) );
	if ( $has_shot && vufb_hub_json_len( $envelope ) > 786432 ) {
		$files                      = array_merge( $batch, $files );
		$envelope['data']['files']  = array();
		$batch                      = array();
	}

	while ( $batch && vufb_hub_json_len( $envelope ) > 786432 ) {
		$dropped = array_pop( $batch );
		array_unshift( $files, $dropped );
		$envelope['data']['files'] = $batch;
	}

	if ( vufb_hub_json_len( $envelope ) > 786432 && isset( $envelope['data']['screenshot'] ) ) {
		unset( $envelope['data']['screenshot'] );
	}

	return array( $envelope, $files );
}

/**
 * Queue leftover CRM files as one or more amend.attached events.
 *
 * @param array       $row   Comment row.
 * @param string|null $email Reviewer email, or null.
 * @param array       $files Leftover files.
 * @param string      $body  Short note, or ''.
 * @return void
 */
function vufb_hub_enqueue_attached( array $row, $email, array $files, $body = '' ) {
	while ( $files ) {
		$event_id = wp_generate_uuid4();
		$envelope = vufb_hub_envelope_attached( $row, array(), $body, $email, $event_id );
		list( $envelope, $files ) = vufb_hub_fit_files( $envelope, $files );
		if ( empty( $envelope['data']['files'] ) ) {
			break;
		}
		vufb_outbox_enqueue( 'amend.attached', $row['pin_uuid'], $envelope, $event_id );
	}
}

/**
 * Queue amend.created, putting files on it when they fit with the screenshot.
 *
 * @param array       $row        Comment row.
 * @param string|null $email      Reviewer email, or null.
 * @param string      $event_id   Create event id.
 * @param string      $screenshot Screenshot data URL, or ''.
 * @param array       $files      CRM-safe files chosen with the comment.
 * @return void
 */
function vufb_hub_enqueue_created( array $row, $email, $event_id, $screenshot, array $files = array() ) {
	$envelope = vufb_hub_envelope_created( $row, $email, $event_id, $screenshot, array() );
	list( $envelope, $leftover ) = vufb_hub_fit_files( $envelope, $files );
	vufb_outbox_enqueue( 'amend.created', $row['pin_uuid'], $envelope, $event_id );
	if ( $leftover ) {
		vufb_hub_enqueue_attached( $row, $email, $leftover, '' );
	}
}

/**
 * Queue amend.replied with the files chosen with that reply.
 *
 * @param array       $row        Comment row.
 * @param string      $body       Reply text.
 * @param string      $author     Author (local only).
 * @param bool        $confirming Confirming flag.
 * @param string|null $email      Reviewer email, or null.
 * @param string      $event_id   Reply event id.
 * @param array       $files      CRM-safe files.
 * @return void
 */
function vufb_hub_enqueue_replied( array $row, $body, $author, $confirming, $email, $event_id, array $files = array() ) {
	$envelope = vufb_hub_envelope_replied( $row, $body, $author, $confirming, $email, $event_id, array() );
	list( $envelope, $leftover ) = vufb_hub_fit_files( $envelope, $files );
	vufb_outbox_enqueue( 'amend.replied', $row['pin_uuid'], $envelope, $event_id );
	if ( $leftover ) {
		vufb_hub_enqueue_attached( $row, $email, $leftover, '' );
	}
}

/**
 * Pending create/reply events waiting for the files chosen with that message.
 *
 * @return array
 */
function vufb_hub_pending_all() {
	$all = get_option( 'vufeedback_hub_pending', array() );
	return is_array( $all ) ? $all : array();
}

/**
 * @param array $all Pending map.
 * @return void
 */
function vufb_hub_pending_save( array $all ) {
	if ( $all ) {
		update_option( 'vufeedback_hub_pending', $all, false );
	} else {
		delete_option( 'vufeedback_hub_pending' );
	}
}

/**
 * Hold amend.created until the files chosen with the comment are stored.
 *
 * @param string      $uuid       Pin id.
 * @param string      $event_id   Create event id.
 * @param string|null $email      Reviewer email, or null.
 * @param string      $screenshot Screenshot data URL, or ''.
 * @return void
 */
function vufb_hub_hold_created( $uuid, $event_id, $email, $screenshot ) {
	$all                    = vufb_hub_pending_all();
	$item                   = isset( $all[ $uuid ] ) && is_array( $all[ $uuid ] ) ? $all[ $uuid ] : array();
	$item['at']             = time();
	$item['create']         = array(
		'event_id'   => $event_id,
		'email'      => $email,
		'screenshot' => $screenshot,
	);
	$all[ $uuid ]           = $item;
	vufb_hub_pending_save( $all );
}

/**
 * Hold amend.replied until the files chosen with that reply are stored.
 *
 * @param string      $uuid       Pin id.
 * @param string      $event_id   Reply event id.
 * @param string      $body       Reply text.
 * @param string      $author     Author.
 * @param bool        $confirming Confirming flag.
 * @param string|null $email      Reviewer email, or null.
 * @return void
 */
function vufb_hub_hold_replied( $uuid, $event_id, $body, $author, $confirming, $email ) {
	$all          = vufb_hub_pending_all();
	$item         = isset( $all[ $uuid ] ) && is_array( $all[ $uuid ] ) ? $all[ $uuid ] : array();
	$item['at']   = time();
	$replies      = isset( $item['replies'] ) && is_array( $item['replies'] ) ? $item['replies'] : array();
	$replies[]    = array(
		'event_id'   => $event_id,
		'body'       => $body,
		'author'     => $author,
		'confirming' => (bool) $confirming,
		'email'      => $email,
	);
	$item['replies'] = $replies;
	$all[ $uuid ]    = $item;
	vufb_hub_pending_save( $all );
}

/**
 * Drop held events for a pin (delete, or nothing left to send).
 *
 * @param string $uuid Pin id.
 * @return void
 */
function vufb_hub_pending_clear( $uuid ) {
	$all = vufb_hub_pending_all();
	if ( isset( $all[ $uuid ] ) ) {
		unset( $all[ $uuid ] );
		vufb_hub_pending_save( $all );
	}
}

/**
 * Send a held create or reply, with files when they are ready.
 *
 * @param array $row   Comment row.
 * @param array $files CRM-safe files from this upload, or empty.
 * @return bool True when a held message was released.
 */
function vufb_hub_release_pending( array $row, array $files = array() ) {
	$uuid = $row['pin_uuid'];
	$all  = vufb_hub_pending_all();
	if ( empty( $all[ $uuid ] ) || ! is_array( $all[ $uuid ] ) ) {
		return false;
	}
	$item = $all[ $uuid ];
	$sent = false;

	if ( ! empty( $item['create'] ) && is_array( $item['create'] ) ) {
		$hold = $item['create'];
		vufb_hub_enqueue_created( $row, $hold['email'] ?? null, $hold['event_id'], $hold['screenshot'] ?? '', $files );
		unset( $item['create'] );
		$files = array();
		$sent  = true;
	} elseif ( ! empty( $item['replies'][0] ) && is_array( $item['replies'][0] ) ) {
		$hold = array_shift( $item['replies'] );
		vufb_hub_enqueue_replied( $row, $hold['body'], $hold['author'], ! empty( $hold['confirming'] ), $hold['email'] ?? null, $hold['event_id'], $files );
		$files = array();
		$sent  = true;
	}

	if ( empty( $item['create'] ) && empty( $item['replies'] ) ) {
		unset( $all[ $uuid ] );
	} else {
		$all[ $uuid ] = $item;
	}
	vufb_hub_pending_save( $all );
	return $sent;
}

/**
 * After a site upload: put the new files on the waiting message, or send
 * amend.attached when that message was already delivered.
 *
 * @param array       $row         Comment row.
 * @param array       $attachments Newly stored attachments.
 * @param string|null $email       Reviewer email, or null.
 * @return void
 */
function vufb_hub_after_upload( array $row, array $attachments, $email ) {
	if ( empty( $row['hub_eligible'] ) ) {
		return;
	}
	$files = vufb_hub_files_from_attachments( $attachments );
	if ( vufb_hub_release_pending( $row, $files ) ) {
		return;
	}
	if ( $files ) {
		vufb_hub_enqueue_attached( $row, $email, $files, '' );
	}
}

/**
 * If an upload never arrives, still send the comment or reply without files.
 *
 * @return void
 */
function vufb_hub_flush_stale_pending() {
	$all = vufb_hub_pending_all();
	if ( ! $all ) {
		return;
	}
	foreach ( $all as $uuid => $item ) {
		if ( ! is_array( $item ) || ( time() - (int) ( $item['at'] ?? 0 ) ) < 45 ) {
			continue;
		}
		$row = function_exists( 'vufb_table_get_pin' ) ? vufb_table_get_pin( $uuid ) : null;
		if ( ! $row ) {
			vufb_hub_pending_clear( $uuid );
			continue;
		}
		while ( vufb_hub_release_pending( $row, array() ) ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedWhile
		}
	}
}

/**
 * The amend.round_finished envelope.
 *
 * @param string      $page_url Page the reviewer finished on.
 * @param string|null $email    Reviewer email, or null.
 * @param string      $event_id Event id.
 * @return array
 */
function vufb_hub_envelope_round_finished( $page_url, $email, $event_id ) {
	$data = array(
		'reviewer_email' => $email,
		'page_url'       => $page_url,
	);
	return vufb_hub_wrap( 'amend.round_finished', $event_id, $data, null );
}

/**
 * Put an event in the outbox. Does nothing if an event with that id is already
 * there (INSERT IGNORE on the unique event_id), so it is safe to call twice.
 *
 * @param string      $kind     Event kind.
 * @param string|null $pin_uuid The comment it belongs to, or null.
 * @param array       $envelope The full envelope.
 * @param string      $event_id Event id.
 * @return void
 */
function vufb_outbox_enqueue( $kind, $pin_uuid, array $envelope, $event_id ) {
	global $wpdb;
	$outbox = vufb_table_name( 'outbox' );
	$wpdb->query(
		$wpdb->prepare(
			"INSERT IGNORE INTO $outbox (event_id, kind, pin_uuid, payload, status, attempts, next_attempt_at, last_error, created_at)
			 VALUES (%s, %s, %s, %s, 'pending', 0, NULL, '', %s)",
			$event_id,
			$kind,
			$pin_uuid,
			wp_json_encode( $envelope ),
			gmdate( 'Y-m-d H:i:s' )
		)
	);
}

/* ------------------------------------------------------------------------
 * Delivery.
 * --------------------------------------------------------------------- */

/**
 * Sign and POST one envelope to the CRM.
 *
 * @param string $body     The JSON body, exactly as signed.
 * @param string $event_id Event id (the idempotency key).
 * @return array{0:int,1:string,2:string} HTTP code (0 on transport error), body, error message.
 */
function vufb_hub_send( $body, $event_id ) {
	$ts  = (string) time();
	$sig = 'v1=' . hash_hmac( 'sha256', $ts . '.' . $body, VUFEEDBACK_HUB_SECRET );
	$res = wp_remote_post(
		VUFEEDBACK_HUB_URL,
		array(
			'timeout'     => 10,
			'redirection' => 0,
			'headers'     => array(
				'Content-Type'         => 'application/json; charset=utf-8',
				'X-Vu-Timestamp'       => $ts,
				'X-Vu-Signature'       => $sig,
				'X-Vu-Key'             => VUFEEDBACK_HUB_KEY,
				'X-Vu-Idempotency-Key' => $event_id,
				'X-Vu-Source'          => 'vufeedback',
			),
			'body'        => $body,
		)
	);
	if ( is_wp_error( $res ) ) {
		return array( 0, '', $res->get_error_message() );
	}
	return array( (int) wp_remote_retrieve_response_code( $res ), (string) wp_remote_retrieve_body( $res ), '' );
}

/**
 * Take the hub drain lock (one option row, inserted atomically). A lock older
 * than two minutes is from a crashed drain and is cleared.
 *
 * @return bool
 */
function vufb_hub_lock() {
	global $wpdb;
	$got = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('vufeedback_hub_lock', %s, 'off')", (string) time() ) );
	if ( 1 === $got ) {
		return true;
	}
	$since = (int) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'vufeedback_hub_lock'" );
	if ( $since && time() - $since > 120 ) {
		$wpdb->delete( $wpdb->options, array( 'option_name' => 'vufeedback_hub_lock' ) );
		return 1 === $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('vufeedback_hub_lock', %s, 'off')", (string) time() ) );
	}
	return false;
}

/**
 * Release the hub drain lock.
 *
 * @return void
 */
function vufb_hub_unlock() {
	global $wpdb;
	$wpdb->delete( $wpdb->options, array( 'option_name' => 'vufeedback_hub_lock' ) );
}

/**
 * Send everything in the outbox that is due. Runs from WP-Cron every minute,
 * and once after a reviewer adds a comment or reply (see api.php). One drain at
 * a time (the lock); a comment's amend.created always goes before its replies.
 *
 * @return void
 */
function vufb_hub_drain() {
	if ( ! vufb_using_db() || ! vufb_hub_connected() || ! vufb_hub_tables_ready() ) {
		return;
	}
	if ( ! vufb_hub_lock() ) {
		return;
	}

	vufb_hub_flush_stale_pending();

	global $wpdb;
	$outbox = vufb_table_name( 'outbox' );
	$pins   = vufb_table_name( 'pins' );
	$now    = gmdate( 'Y-m-d H:i:s' );

	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT * FROM $outbox WHERE status = 'pending' AND (next_attempt_at IS NULL OR next_attempt_at <= %s) ORDER BY created_at ASC, id ASC LIMIT 50",
			$now
		),
		ARRAY_A
	);

	foreach ( (array) $rows as $row ) {
		// A reply or round-finished for a comment whose create event hasn't
		// landed yet waits, so the CRM always sees the comment first.
		if ( 'amend.created' !== $row['kind'] && ! empty( $row['pin_uuid'] ) ) {
			$create = $wpdb->get_var( $wpdb->prepare( "SELECT create_event_id FROM $pins WHERE pin_uuid = %s", $row['pin_uuid'] ) );
			if ( $create ) {
				$create_status = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM $outbox WHERE event_id = %s", $create ) );
				if ( 'delivered' !== $create_status ) {
					continue;
				}
			}
		}

		list( $code, $resp, $err ) = vufb_hub_send( $row['payload'], $row['event_id'] );

		$delivered = ( 200 === $code || 202 === $code || 409 === $code );
		$fatal     = ( 401 === $code || 422 === $code || ( $code >= 400 && $code < 500 && 409 !== $code ) );

		if ( $delivered ) {
			$wpdb->update(
				$outbox,
				array(
					'status'       => 'delivered',
					'delivered_at' => gmdate( 'Y-m-d H:i:s' ),
					'last_error'   => '',
				),
				array( 'id' => $row['id'] )
			);
			// The CRM returns the amend's public id on create; keep it so the
			// comment can no longer be deleted here and replies can reference it.
			if ( 'amend.created' === $row['kind'] && ! empty( $row['pin_uuid'] ) ) {
				$data   = json_decode( $resp, true );
				$public = is_array( $data ) ? ( $data['public_id'] ?? ( $data['data']['public_id'] ?? ( $data['id'] ?? null ) ) ) : null;
				if ( $public ) {
					$wpdb->update( $pins, array( 'public_id' => substr( (string) $public, 0, 36 ) ), array( 'pin_uuid' => $row['pin_uuid'] ) );
				}
			}
			continue;
		}

		$attempts = (int) $row['attempts'] + 1;
		$error    = $err ? $err : ( 'HTTP ' . $code . ' ' . vufb_hub_clip( (string) $resp, 300 ) );

		if ( $fatal || $attempts > count( VUFB_HUB_BACKOFF ) ) {
			$wpdb->update(
				$outbox,
				array(
					'status'     => 'failed',
					'attempts'   => $attempts,
					'last_error' => vufb_hub_clip( $error, 500 ),
				),
				array( 'id' => $row['id'] )
			);
			error_log( 'VuFeedback hub: event ' . $row['event_id'] . ' failed: ' . $error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			continue;
		}

		// Retryable (5xx or a transport error): try again later.
		$wpdb->update(
			$outbox,
			array(
				'attempts'        => $attempts,
				'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + VUFB_HUB_BACKOFF[ $attempts - 1 ] ),
				'last_error'      => vufb_hub_clip( $error, 500 ),
			),
			array( 'id' => $row['id'] )
		);
	}

	// Housekeeping: delivered events older than 30 days are of no further use.
	$wpdb->query( $wpdb->prepare( "DELETE FROM $outbox WHERE status = 'delivered' AND delivered_at < %s", gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) );

	vufb_hub_unlock();
}

/**
 * Finish the response to the reviewer, then drain once. Called from a shutdown
 * hook so the reviewer never waits on the CRM.
 *
 * @return void
 */
function vufb_hub_after_response_drain() {
	if ( function_exists( 'fastcgi_finish_request' ) ) {
		fastcgi_finish_request();
	}
	vufb_hub_drain();
}

/**
 * Ask for one drain after the current request has been answered.
 *
 * @return void
 */
function vufb_hub_schedule_drain() {
	static $scheduled = false;
	if ( $scheduled ) {
		return;
	}
	$scheduled = true;
	register_shutdown_function( 'vufb_hub_after_response_drain' );
}

/* ------------------------------------------------------------------------
 * Cron.
 * --------------------------------------------------------------------- */

add_filter(
	'cron_schedules', // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected
	function ( $schedules ) {
		if ( ! isset( $schedules['vufb_minute'] ) ) {
			$schedules['vufb_minute'] = array(
				'interval' => 60,
				'display'  => 'Every minute (VuFeedback)',
			);
		}
		return $schedules;
	}
);

add_action( 'vufb_hub_drain', 'vufb_hub_drain' );
add_action( 'vufb_hub_migrate_batch', 'vufb_hub_migrate_batch' );

/**
 * Schedule the once-a-minute drain if it isn't already.
 *
 * @return void
 */
function vufb_hub_schedule_cron() {
	if ( ! wp_next_scheduled( 'vufb_hub_drain' ) ) {
		wp_schedule_event( time() + 60, 'vufb_minute', 'vufb_hub_drain' );
	}
}

/* ------------------------------------------------------------------------
 * Inbound: the CRM calls these back. Idempotent on event_id.
 * --------------------------------------------------------------------- */

/**
 * Whether an inbound CRM event has already been applied.
 *
 * @param string $id event_id.
 * @return bool
 */
function vufb_hub_event_applied( $id ) {
	return in_array( (string) $id, (array) get_option( 'vufeedback_applied_events', array() ), true );
}

/**
 * Remember an applied inbound event (keeping the last 500).
 *
 * @param string $id event_id.
 * @return void
 */
function vufb_hub_mark_event( $id ) {
	$seen   = (array) get_option( 'vufeedback_applied_events', array() );
	$seen[] = (string) $id;
	if ( count( $seen ) > 500 ) {
		$seen = array_slice( $seen, -500 );
	}
	update_option( 'vufeedback_applied_events', $seen, false );
}

/**
 * The four statuses the CRM may set.
 *
 * @return string[]
 */
function vufb_hub_statuses() {
	return array( 'with_the_team', 'needs_your_answer', 'done_please_check', 'wont_do' );
}

/**
 * Register the REST routes the CRM calls.
 *
 * @return void
 */
function vufb_hub_register_rest() {
	$permission = function () {
		return current_user_can( 'vufeedback_sync' );
	};

	register_rest_route(
		'vufeedback/v1',
		'/pins',
		array(
			'methods'             => 'GET',
			'permission_callback' => $permission,
			'callback'            => 'vufb_hub_rest_list',
			'args'                => array(
				'since' => array( 'required' => false ),
			),
		)
	);

	register_rest_route(
		'vufeedback/v1',
		'/pins/(?P<uuid>[a-f0-9-]{36})/status',
		array(
			'methods'             => 'POST',
			'permission_callback' => $permission,
			'callback'            => 'vufb_hub_rest_status',
		)
	);

	register_rest_route(
		'vufeedback/v1',
		'/pins/(?P<uuid>[a-f0-9-]{36})/replies',
		array(
			'methods'             => 'POST',
			'permission_callback' => $permission,
			'callback'            => 'vufb_hub_rest_reply',
		)
	);
}
add_action( 'rest_api_init', 'vufb_hub_register_rest' );

/**
 * GET /pins?since= — comments changed at or after `since` (ISO-8601), oldest
 * first.
 *
 * @param WP_REST_Request $req Request.
 * @return WP_REST_Response
 */
function vufb_hub_rest_list( $req ) {
	$since = (string) $req->get_param( 'since' );
	return new WP_REST_Response( array( 'pins' => vufb_table_pins( $since ?: null ) ), 200 );
}

/**
 * POST /pins/{uuid}/status {event_id,status} — the CRM sets a status.
 *
 * @param WP_REST_Request $req Request.
 * @return WP_REST_Response
 */
function vufb_hub_rest_status( $req ) {
	$uuid     = $req->get_param( 'uuid' );
	$body     = (array) $req->get_json_params();
	$event_id = (string) ( $body['event_id'] ?? '' );
	$status   = (string) ( $body['status'] ?? '' );

	if ( '' === $event_id || ! in_array( $status, vufb_hub_statuses(), true ) ) {
		return new WP_REST_Response( array( 'error' => 'event_id and a valid status are required' ), 422 );
	}
	if ( vufb_hub_event_applied( $event_id ) ) {
		return new WP_REST_Response( array( 'ok' => true, 'duplicate' => true ), 200 );
	}
	$row = vufb_table_get_pin( $uuid );
	if ( ! $row ) {
		return new WP_REST_Response( array( 'error' => 'not found' ), 404 );
	}

	vufb_table_update_pin( $uuid, array( 'status' => $status ) );
	vufb_hub_mark_event( $event_id );
	return new WP_REST_Response( array( 'ok' => true, 'status' => $status ), 200 );
}

/**
 * POST /pins/{uuid}/replies {event_id,body} — the CRM adds a reply (shown to
 * the reviewer as a down reply).
 *
 * @param WP_REST_Request $req Request.
 * @return WP_REST_Response
 */
function vufb_hub_rest_reply( $req ) {
	$uuid     = $req->get_param( 'uuid' );
	$body     = (array) $req->get_json_params();
	$event_id = (string) ( $body['event_id'] ?? '' );
	$text     = (string) ( $body['body'] ?? '' );

	if ( '' === $event_id || '' === trim( $text ) ) {
		return new WP_REST_Response( array( 'error' => 'event_id and body are required' ), 422 );
	}
	if ( vufb_hub_event_applied( $event_id ) ) {
		return new WP_REST_Response( array( 'ok' => true, 'duplicate' => true ), 200 );
	}
	$row = vufb_table_get_pin( $uuid );
	if ( ! $row ) {
		return new WP_REST_Response( array( 'error' => 'not found' ), 404 );
	}

	vufb_table_add_reply(
		$uuid,
		array(
			'direction'  => 'down',
			'body'       => vufb_hub_clip( $text, 4000 ),
			'confirming' => 0,
			'author'     => vufb_hub_clip( (string) ( $body['author'] ?? 'Vu' ), 80 ),
			'event_id'   => $event_id,
		)
	);
	vufb_hub_mark_event( $event_id );
	return new WP_REST_Response( array( 'ok' => true ), 200 );
}

/* ------------------------------------------------------------------------
 * Abilities API (optional). Same three operations, not exposed over MCP.
 * --------------------------------------------------------------------- */

/**
 * Register the hub operations as abilities, if the Abilities API is present.
 *
 * @return void
 */
function vufb_hub_register_abilities() {
	if ( ! function_exists( 'wp_register_ability' ) ) {
		return;
	}
	$meta = array( 'mcp' => array( 'public' => false ) );

	wp_register_ability(
		'vufeedback/list-pins',
		array(
			'label'               => 'List VuFeedback comments',
			'description'         => 'List feedback comments, optionally changed since a time.',
			'permission_callback' => function () {
				return current_user_can( 'vufeedback_sync' );
			},
			'execute_callback'    => function ( $input ) {
				return array( 'pins' => vufb_table_pins( isset( $input['since'] ) ? (string) $input['since'] : null ) );
			},
			'meta'                => $meta,
		)
	);

	wp_register_ability(
		'vufeedback/set-status',
		array(
			'label'               => 'Set a VuFeedback comment status',
			'description'         => 'Set the status of a feedback comment.',
			'permission_callback' => function () {
				return current_user_can( 'vufeedback_sync' );
			},
			'execute_callback'    => function ( $input ) {
				$uuid   = (string) ( $input['uuid'] ?? '' );
				$status = (string) ( $input['status'] ?? '' );
				$event  = (string) ( $input['event_id'] ?? wp_generate_uuid4() );
				if ( ! in_array( $status, vufb_hub_statuses(), true ) || ! vufb_table_get_pin( $uuid ) ) {
					return new WP_Error( 'vufeedback_bad_request', 'Unknown comment or status.' );
				}
				if ( ! vufb_hub_event_applied( $event ) ) {
					vufb_table_update_pin( $uuid, array( 'status' => $status ) );
					vufb_hub_mark_event( $event );
				}
				return array( 'ok' => true );
			},
			'meta'                => $meta,
		)
	);

	wp_register_ability(
		'vufeedback/add-reply',
		array(
			'label'               => 'Add a VuFeedback reply',
			'description'         => 'Add a reply to a feedback comment.',
			'permission_callback' => function () {
				return current_user_can( 'vufeedback_sync' );
			},
			'execute_callback'    => function ( $input ) {
				$uuid  = (string) ( $input['uuid'] ?? '' );
				$text  = (string) ( $input['body'] ?? '' );
				$event = (string) ( $input['event_id'] ?? wp_generate_uuid4() );
				if ( '' === trim( $text ) || ! vufb_table_get_pin( $uuid ) ) {
					return new WP_Error( 'vufeedback_bad_request', 'Unknown comment or empty reply.' );
				}
				if ( ! vufb_hub_event_applied( $event ) ) {
					vufb_table_add_reply(
						$uuid,
						array(
							'direction' => 'down',
							'body'      => vufb_hub_clip( $text, 4000 ),
							'author'    => vufb_hub_clip( (string) ( $input['author'] ?? 'Vu' ), 80 ),
							'event_id'  => $event,
						)
					);
					vufb_hub_mark_event( $event );
				}
				return array( 'ok' => true );
			},
			'meta'                => $meta,
		)
	);
}
add_action( 'abilities_api_init', 'vufb_hub_register_abilities' );
