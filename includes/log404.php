<?php
/**
 * The 404 log: which addresses visitors asked for that do not exist, so a redirect can be made
 * for them. Off until an administrator switches it on. One row per address, with how often and
 * when it was last asked for; no visitor data of any kind is stored. The table is capped and old
 * rows are removed daily, so bots probing for random addresses cannot grow it.
 *
 * An address that a page cache or the server answers with its own stored 404 never reaches
 * WordPress and is not logged.
 */

namespace CommerceConsulting\LinkFerry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const LOG_CAP         = 1000;
const LOG_DAYS        = 30;
const LOG_PATH_LENGTH = 500;
const LOG_CRON        = 'linkferry_prune_404';

// The log has its own table and a request-time write by design.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

function log_table(): string {
	global $wpdb;
	return $wpdb->prefix . 'linkferry_404';
}

function log_enabled(): bool {
	return '1' === get_option( 'linkferry_log_404' );
}

/**
 * Whether this request's 404 is the plugin's own 410 for a rule, which is not a missing address.
 * Set by serve_gone(), read when the 404 would be logged.
 */
function gone_served( ?bool $set = null ): bool {
	static $served = false;
	if ( null !== $set ) {
		$served = $set;
	}
	return $served;
}

add_action( 'template_redirect', __NAMESPACE__ . '\log_404', 999 );

function log_404(): void {
	if ( ! log_enabled() || ! is_404() || gone_served() || is_user_logged_in() ) {
		return;
	}
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
	if ( 'GET' !== $method ) {
		return;
	}
	// Only read to find the path; sanitize_source() strips everything but path and query.
	$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_source( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	if ( '' === $uri || is_reserved( $uri, reserved_paths() ) ) {
		return;
	}
	$path = request_keys( $uri )['pass'];
	if ( strlen( $path ) > LOG_PATH_LENGTH ) {
		return;
	}
	record_404( $path );
}

/** Counts one more request for the address, adding it unless the log is full. */
function record_404( string $path ): void {
	global $wpdb;
	$table = log_table();
	$hash  = md5( $path );
	$now   = now();
	$wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = hits + 1, last_seen = %s WHERE path_hash = %s', $table, $now, $hash ) );
	if ( $wpdb->rows_affected > 0 ) {
		return;
	}
	if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ) >= LOG_CAP ) {
		return;
	}
	$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (path_hash, path, hits, first_seen, last_seen) VALUES (%s, %s, 1, %s, %s)', $table, $hash, $path, $now, $now ) );
}

/**
 * The most asked-for missing addresses.
 *
 * @return array{items: list<array<string, string>>, total: int}
 */
function get_404_rows( int $limit = 200 ): array {
	global $wpdb;
	$table = log_table();
	return array(
		'items' => $wpdb->get_results( $wpdb->prepare( 'SELECT path, hits, first_seen, last_seen FROM %i ORDER BY hits DESC, last_seen DESC LIMIT %d', $table, $limit ), ARRAY_A ),
		'total' => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ),
	);
}

/** Empties the log. */
function clear_404_log(): void {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', log_table() ) );
}

/** Removes an address from the log, such as one that now has a rule of its own. */
function forget_404( string $key ): void {
	global $wpdb;
	if ( '' !== $key && '/' === $key[0] ) {
		$wpdb->delete( log_table(), array( 'path_hash' => md5( split_source( $key )[0] ) ) );
	}
}

/** Removes the rows not asked for in the last LOG_DAYS days. */
function prune_404(): void {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE last_seen < %s', log_table(), gmdate( 'Y-m-d H:i:s', time() - LOG_DAYS * DAY_IN_SECONDS ) ) );
}

add_action( LOG_CRON, __NAMESPACE__ . '\prune_404' );

/** Switches logging on or off, and the daily clean-up with it. */
function set_log_enabled( bool $on ): void {
	update_option( 'linkferry_log_404', $on ? '1' : '0', true );
	if ( $on && ! wp_next_scheduled( LOG_CRON ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', LOG_CRON );
	} elseif ( ! $on ) {
		wp_clear_scheduled_hook( LOG_CRON );
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
