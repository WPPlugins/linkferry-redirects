<?php
/**
 * Redirects when a page's address changes. WordPress already redirects a renamed post, but not a
 * renamed page, or the children of a page that was renamed or moved under another parent: their
 * old addresses just stop working. This adds a 301 rule for each, through the same save as a rule
 * typed by hand, so the loop check and the cache purge apply.
 *
 * Only published pages (any published, viewable post type with parents) are handled. Switched off
 * with the linkferry_auto_redirects filter.
 */

namespace CommerceConsulting\LinkFerry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const AUTO_REDIRECT_CHILDREN = 500;

/**
 * Where a child of a moved page used to be: its address now, with the new parent's path swapped
 * for the old one. Null when the child is not under the new parent's path.
 */
function moved_child_path( string $old_parent, string $new_parent, string $child_now ): ?string {
	$new_parent = rtrim( $new_parent, '/' ) . '/';
	$old_parent = rtrim( $old_parent, '/' ) . '/';
	if ( ! str_starts_with( $child_now, $new_parent ) ) {
		return null;
	}
	return $old_parent . substr( $child_now, strlen( $new_parent ) );
}

add_action( 'post_updated', __NAMESPACE__ . '\redirect_changed_addresses', 10, 3 );

/**
 * @param int      $post_id Post ID.
 * @param \WP_Post $after   The post as saved.
 * @param \WP_Post $before  The post as it was.
 */
function redirect_changed_addresses( int $post_id, \WP_Post $after, \WP_Post $before ): void {
	if ( 'publish' !== $after->post_status || 'publish' !== $before->post_status ) {
		return;
	}
	if ( ! is_post_type_hierarchical( $after->post_type ) || ! is_post_type_viewable( $after->post_type ) ) {
		return;
	}
	if ( $after->post_name === $before->post_name && $after->post_parent === $before->post_parent ) {
		return;
	}
	/**
	 * Whether to add redirects when a published page's address changes.
	 *
	 * @param bool     $enabled Default true.
	 * @param \WP_Post $after   The page as saved.
	 * @param \WP_Post $before  The page as it was.
	 */
	if ( ! apply_filters( 'linkferry_auto_redirects', true, $after, $before ) ) {
		return;
	}

	$new_path = address_path( (string) get_permalink( $after ) );
	$old_path = address_path( (string) get_permalink( $before ) );
	if ( '' === $new_path || '' === $old_path || '/' === $new_path || '/' === $old_path || $new_path === $old_path ) {
		return;
	}

	$pairs = array( $old_path => $new_path );
	$kids  = get_pages(
		array(
			'child_of'    => $post_id,
			'post_type'   => $after->post_type,
			'post_status' => 'publish',
			'number'      => AUTO_REDIRECT_CHILDREN,
		)
	);
	foreach ( (array) $kids as $child ) {
		$child_now = address_path( (string) get_permalink( $child ) );
		$child_old = moved_child_path( $old_path, $new_path, $child_now );
		if ( null !== $child_old && $child_old !== $child_now ) {
			$pairs[ $child_old ] = $child_now;
		}
	}
	foreach ( $pairs as $old => $new ) {
		add_automatic_rule( $old, $new );
	}
}

/** The path and query of an address, from the domain root, or an empty string. */
function address_path( string $url ): string {
	$parts = wp_parse_url( $url );
	if ( ! is_array( $parts ) || empty( $parts['path'] ) ) {
		return '';
	}
	return $parts['path'];
}

/**
 * Adds the 301 from an old address to a new one. An address that already has a rule is left
 * alone; an enabled rule that sends visitors away from the new address is switched off, because
 * the page is back there.
 */
function add_automatic_rule( string $old, string $new ): void {
	if ( null !== find_by_key( rule_key( $old, 'pass' ) ) ) {
		return;
	}
	$back = find_by_key( rule_key( $new, 'pass' ) );
	if ( $back && 'exact' === $back['match_type'] && $back['enabled'] ) {
		set_enabled( array( (int) $back['id'] ), false );
	}
	save_rule(
		array(
			'type'    => 'exact',
			'source'  => $old,
			'target'  => $new,
			'code'    => 301,
			'query'   => 'pass',
			'enabled' => true,
			'note'    => __( 'Added automatically when the page address changed.', 'linkferry-redirects' ),
		)
	);
}
