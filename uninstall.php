<?php
/**
 * Removes the rules table and the plugin's options, on every site of a network.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

function linkferry_uninstall_site(): void {
	global $wpdb;
	foreach ( array( 'linkferry_rules', 'linkferry_404' ) as $linkferry_table ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $linkferry_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
	}
	wp_clear_scheduled_hook( 'linkferry_prune_404' );
	delete_option( 'linkferry_db_version' );
	delete_option( 'linkferry_has_rules' );
	delete_option( 'linkferry_has_regex' );
	delete_option( 'linkferry_log_404' );
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $linkferry_site ) {
		switch_to_blog( (int) $linkferry_site );
		linkferry_uninstall_site();
		restore_current_blog();
	}
} else {
	linkferry_uninstall_site();
}
