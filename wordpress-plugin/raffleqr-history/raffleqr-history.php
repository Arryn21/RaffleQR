<?php
/**
 * Plugin Name:       RaffleQR History
 * Description:       Saves past RaffleQR drawings to this site's database, so signed-in staff see the same history in every browser.
 * Version:           1.0.0
 * Requires at least: 5.3
 * Requires PHP:      7.4
 * Author:            Vishal
 * License:           GPL-2.0-or-later
 * Text Domain:       raffleqr-history
 */

defined( 'ABSPATH' ) || exit;

const RAFFLEQR_VERSION    = '1.1.0';
const RAFFLEQR_DB_VERSION = '2';
const RAFFLEQR_NS         = 'raffleqr/v1';
const RAFFLEQR_MAX_LIST   = 300;      // drawings returned to the app
const RAFFLEQR_MAX_BYTES  = 1048576;  // largest single drawing accepted (1 MB of JSON)

function raffleqr_table() {
	global $wpdb;
	return $wpdb->prefix . 'raffleqr_drawings';
}

/** Drawings started by signed-in staff, with the public key phones check against. */
function raffleqr_events_table() {
	global $wpdb;
	return $wpdb->prefix . 'raffleqr_events';
}

const RAFFLEQR_TOPIC_RE = 'hallraffle-[a-z0-9]{12,32}';
const RAFFLEQR_KEY_RE   = '/^[A-Za-z0-9_-]{87}\.[A-Za-z0-9_-]{87}$/';

/* ---------- database table ---------- */

function raffleqr_install() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$table   = raffleqr_table();
	$collate = $wpdb->get_charset_collate();
	dbDelta(
		"CREATE TABLE $table (
			id varchar(100) NOT NULL,
			title varchar(120) NOT NULL DEFAULT '',
			started_at bigint(20) unsigned NOT NULL DEFAULT 0,
			updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
			data longtext NOT NULL,
			updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY started_at (started_at)
		) $collate;"
	);
	$events = raffleqr_events_table();
	dbDelta(
		"CREATE TABLE $events (
			topic varchar(48) NOT NULL,
			pubkey varchar(180) NOT NULL,
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (topic)
		) $collate;"
	);
	update_option( 'raffleqr_db_version', RAFFLEQR_DB_VERSION, false );
}
register_activation_hook( __FILE__, 'raffleqr_install' );

add_action(
	'plugins_loaded',
	function () {
		if ( get_option( 'raffleqr_db_version' ) !== RAFFLEQR_DB_VERSION ) {
			raffleqr_install();
		}
	}
);

/* ---------- who may read and change drawings ---------- */

/**
 * Editors and administrators by default. A site can change this with:
 * add_filter( 'raffleqr_capability', fn() => 'manage_options' );
 */
function raffleqr_can_manage() {
	return current_user_can( apply_filters( 'raffleqr_capability', 'edit_pages' ) );
}

/* ---------- cleaning incoming data ---------- */

function raffleqr_text( $value, $max ) {
	if ( ! is_scalar( $value ) ) {
		return '';
	}
	$value = sanitize_text_field( (string) $value );
	return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
}

function raffleqr_ms( $value ) {
	return is_numeric( $value ) ? max( 0, (int) $value ) : 0;
}

/** Keep only the fields the app uses, with the same limits the app applies. */
function raffleqr_clean_record( $id, $body ) {
	$entries = array();
	foreach ( array_slice( is_array( $body['entries'] ?? null ) ? $body['entries'] : array(), 0, 2000 ) as $name ) {
		$name = raffleqr_text( $name, 60 );
		if ( '' !== $name ) {
			$entries[] = $name;
		}
	}
	$winners = array();
	foreach ( array_slice( is_array( $body['winners'] ?? null ) ? $body['winners'] : array(), 0, 500 ) as $i => $w ) {
		if ( ! is_array( $w ) ) {
			continue;
		}
		$winners[] = array(
			'n'       => isset( $w['n'] ) && is_numeric( $w['n'] ) ? (int) $w['n'] : $i + 1,
			'name'    => raffleqr_text( $w['name'] ?? '', 60 ),
			'prize'   => raffleqr_text( $w['prize'] ?? '', 60 ),
			'at'      => raffleqr_ms( $w['at'] ?? 0 ),
			'claimed' => ! empty( $w['claimed'] ),
		);
	}
	$title = raffleqr_text( $body['title'] ?? '', 60 );
	return array(
		'id'        => $id,
		'title'     => '' !== $title ? $title : 'Hall Raffle',
		'startedAt' => raffleqr_ms( $body['startedAt'] ?? 0 ),
		'updatedAt' => raffleqr_ms( $body['updatedAt'] ?? 0 ),
		'entries'   => $entries,
		'winners'   => $winners,
	);
}

function raffleqr_get( $id ) {
	global $wpdb;
	$table = raffleqr_table();
	$data  = $wpdb->get_var( $wpdb->prepare( "SELECT data FROM $table WHERE id = %s", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$rec   = $data ? json_decode( $data, true ) : null;
	return is_array( $rec ) ? $rec : null;
}

/* ---------- REST routes ---------- */

function raffleqr_status() {
	$out = array(
		'plugin'    => 'raffleqr',
		'signedIn'  => is_user_logged_in(),
		'canManage' => raffleqr_can_manage(),
	);
	if ( $out['canManage'] ) {
		$out['version'] = RAFFLEQR_VERSION; // only staff need to know which version runs
	}
	return $out;
}

/** Staff starting a drawing record its public key, so phones on this site can tell it's genuine. */
function raffleqr_event_register( WP_REST_Request $req ) {
	global $wpdb;
	$body = $req->get_json_params();
	$key  = is_array( $body ) && isset( $body['key'] ) && is_string( $body['key'] ) ? $body['key'] : '';
	if ( ! preg_match( RAFFLEQR_KEY_RE, $key ) ) {
		return new WP_Error( 'raffleqr_bad_key', 'Send the drawing key as "key".', array( 'status' => 400 ) );
	}
	$ok = $wpdb->replace(
		raffleqr_events_table(),
		array(
			'topic'      => $req['topic'],
			'pubkey'     => $key,
			'created_by' => get_current_user_id(),
			'created_at' => time(),
		),
		array( '%s', '%s', '%d', '%d' )
	);
	if ( false === $ok ) {
		return new WP_Error( 'raffleqr_db', 'The database refused the save.', array( 'status' => 500 ) );
	}
	return array( 'registered' => true );
}

/** Public: does this topic + key belong to a drawing staff started here? Says nothing else. */
function raffleqr_event_check( WP_REST_Request $req ) {
	global $wpdb;
	$key = (string) $req->get_param( 'key' );
	if ( ! preg_match( RAFFLEQR_KEY_RE, $key ) ) {
		return array( 'valid' => false );
	}
	$table  = raffleqr_events_table();
	$stored = $wpdb->get_var( $wpdb->prepare( "SELECT pubkey FROM $table WHERE topic = %s", $req['topic'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	return array( 'valid' => is_string( $stored ) && hash_equals( $stored, $key ) );
}

function raffleqr_list() {
	global $wpdb;
	$table = raffleqr_table();
	$rows  = $wpdb->get_col( $wpdb->prepare( "SELECT data FROM $table ORDER BY started_at DESC LIMIT %d", RAFFLEQR_MAX_LIST ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$list  = array();
	foreach ( $rows as $data ) {
		$rec = json_decode( $data, true );
		if ( is_array( $rec ) ) {
			$list[] = $rec;
		}
	}
	return array( 'drawings' => $list );
}

function raffleqr_put( WP_REST_Request $req ) {
	global $wpdb;
	$body = $req->get_json_params();
	if ( ! is_array( $body ) ) {
		return new WP_Error( 'raffleqr_bad_body', 'Send the drawing as JSON.', array( 'status' => 400 ) );
	}
	$id  = $req['id'];
	$rec = raffleqr_clean_record( $id, $body );
	$old = raffleqr_get( $id );

	if ( $old ) {
		// Two laptops can run the same drawing; the newest save wins.
		if ( ( $old['updatedAt'] ?? 0 ) > $rec['updatedAt'] ) {
			return array( 'drawing' => $old, 'stale' => true );
		}
		if ( ! empty( $old['startedAt'] ) ) {
			$rec['startedAt'] = $rec['startedAt'] ? min( $rec['startedAt'], $old['startedAt'] ) : $old['startedAt'];
		}
	}

	$json = wp_json_encode( $rec );
	if ( false === $json || strlen( $json ) > RAFFLEQR_MAX_BYTES ) {
		return new WP_Error( 'raffleqr_too_big', 'This drawing is too large to save.', array( 'status' => 413 ) );
	}
	$ok = $wpdb->replace(
		raffleqr_table(),
		array(
			'id'         => $id,
			'title'      => $rec['title'],
			'started_at' => $rec['startedAt'],
			'updated_at' => $rec['updatedAt'],
			'data'       => $json,
			'updated_by' => get_current_user_id(),
		),
		array( '%s', '%s', '%d', '%d', '%s', '%d' )
	);
	if ( false === $ok ) {
		return new WP_Error( 'raffleqr_db', 'The database refused the save.', array( 'status' => 500 ) );
	}
	return array( 'drawing' => $rec );
}

function raffleqr_delete( WP_REST_Request $req ) {
	global $wpdb;
	$wpdb->delete( raffleqr_table(), array( 'id' => $req['id'] ), array( '%s' ) );
	return array( 'deleted' => true, 'id' => $req['id'] );
}

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			RAFFLEQR_NS,
			'/status',
			array(
				'methods'             => 'GET',
				'callback'            => 'raffleqr_status',
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			RAFFLEQR_NS,
			'/drawings',
			array(
				'methods'             => 'GET',
				'callback'            => 'raffleqr_list',
				'permission_callback' => 'raffleqr_can_manage',
			)
		);
		register_rest_route(
			RAFFLEQR_NS,
			'/drawings/(?P<id>[A-Za-z0-9:_-]{1,100})',
			array(
				array(
					'methods'             => 'POST, PUT',
					'callback'            => 'raffleqr_put',
					'permission_callback' => 'raffleqr_can_manage',
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => 'raffleqr_delete',
					'permission_callback' => 'raffleqr_can_manage',
				),
			)
		);
		register_rest_route(
			RAFFLEQR_NS,
			'/events/(?P<topic>' . RAFFLEQR_TOPIC_RE . ')',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => 'raffleqr_event_check',
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => 'POST, PUT',
					'callback'            => 'raffleqr_event_register',
					'permission_callback' => 'raffleqr_can_manage',
				),
			)
		);
	}
);

/* Hosts and CDNs sometimes cache REST answers; these must always be fresh and never shared. */
add_filter(
	'rest_post_dispatch',
	function ( $response, $server, $request ) {
		if ( $response instanceof WP_REST_Response && 0 === strpos( $request->get_route(), '/' . RAFFLEQR_NS ) ) {
			$response->header( 'Cache-Control', 'no-store, private' );
		}
		return $response;
	},
	10,
	3
);
