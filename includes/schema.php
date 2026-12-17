<?php
/**
 * The rules table. One row per rule, found on each request by the hash of its source key: an
 * index on the key itself could only cover its first 191 characters, which cannot keep long
 * addresses unique.
 */

namespace CommerceConsulting\LinkFerry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function table(): string {
	global $wpdb;
	return $wpdb->prefix . 'linkferry_rules';
}

/** Creates or upgrades the table and records the schema version. */
function install(): void {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$table   = table();
	$charset = $wpdb->get_charset_collate();
	dbDelta(
		"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			source text NOT NULL,
			source_key text NOT NULL,
			source_hash char(32) NOT NULL,
			match_type varchar(10) NOT NULL DEFAULT 'exact',
			query_mode varchar(10) NOT NULL DEFAULT 'pass',
			target text NOT NULL,
			status_code smallint(5) unsigned NOT NULL DEFAULT 301,
			enabled tinyint(1) unsigned NOT NULL DEFAULT 1,
			hits bigint(20) unsigned NOT NULL DEFAULT 0,
			last_hit_at datetime DEFAULT NULL,
			note varchar(255) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY source_hash (source_hash),
			KEY enabled (enabled),
			KEY match_type (match_type, enabled)
		) {$charset};"
	);
	$log_table = log_table();
	dbDelta(
		"CREATE TABLE {$log_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			path_hash char(32) NOT NULL,
			path varchar(500) NOT NULL,
			hits bigint(20) unsigned NOT NULL DEFAULT 1,
			first_seen datetime NOT NULL,
			last_seen datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY path_hash (path_hash),
			KEY last_seen (last_seen)
		) {$charset};"
	);
	update_option( 'linkferry_db_version', DB_VERSION, false );
	if ( false === get_option( 'linkferry_has_rules' ) ) {
		add_option( 'linkferry_has_rules', '0' );
	}
	if ( false === get_option( 'linkferry_has_regex' ) ) {
		add_option( 'linkferry_has_regex', '0' );
	}
	if ( false === get_option( 'linkferry_log_404' ) ) {
		add_option( 'linkferry_log_404', '0' );
	}
}

// Sites that never ran the activation hook (other sites of a network, an updated plugin) get the
// table the first time an administrator opens wp-admin.
add_action(
	'admin_init',
	static function () {
		if ( DB_VERSION !== get_option( 'linkferry_db_version' ) ) {
			install();
		}
	}
);
