<?php
/**
 * The redirect itself. It runs on parse_request, the first point at which WordPress handles a
 * front-end request: never in wp-admin, ajax, cron or WP-CLI, and before the main query and
 * before WordPress's own canonical and old-slug redirects. So it fires for an address whose page
 * still exists, not only for one that would be a 404.
 */

namespace CommerceConsulting\LinkFerry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'parse_request', __NAMESPACE__ . '\maybe_redirect', 0 );

function maybe_redirect( \WP $wp ): void {
	if ( '1' !== get_option( 'linkferry_has_rules' ) || isset( $wp->query_vars['rest_route'] ) ) {
		return;
	}
	// Only read to find a matching rule; sanitize_source() strips everything but path and query.
	$uri    = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_source( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	if ( '' === $uri || is_reserved( $uri, reserved_paths() ) ) {
		return;
	}
	$keys = request_keys( $uri );
	$rule = match_request( $keys );
	if ( ! $rule ) {
		return;
	}

	$code   = (int) $rule['status_code'];
	$target = 'regex' === $rule['match_type'] ? substitute_target( $rule['target'], $rule['captures'] ) : $rule['target'];
	if ( 410 !== $code && ( '' === $target || leads_back( $rule, $target ) ) ) {
		return;
	}

	do_not_cache();
	/**
	 * Whether to count this redirect in the rule's hits and last hit time. One UPDATE per redirect.
	 *
	 * @param bool                 $count
	 * @param array<string, mixed> $rule
	 */
	if ( apply_filters( 'linkferry_count_hits', true, $rule ) ) {
		record_hit( (int) $rule['id'] );
	}

	if ( 410 === $code ) {
		serve_gone();
		return;
	}

	$location = 'pass' === $rule['query_mode'] ? append_query( $target, forwarded_query( $keys['query'], server_query() ) ) : $target;
	if ( '/' === $location[0] ) {
		$location = home_origin() . $location;
	}
	$host = (string) wp_parse_url( $location, PHP_URL_HOST );
	add_filter(
		'allowed_redirect_hosts',
		static fn( array $hosts ): array => array_merge( $hosts, array( $host ) )
	);
	wp_safe_redirect( $location, $code, 'LinkFerry' );
	exit;
}

/**
 * The query string as the web server received it. LiteSpeed Cache removes the names on its Drop
 * Query String list from $_SERVER and $_GET before this plugin runs, but the server's own value is
 * left as it was. Read only when LiteSpeed Cache is active, because a server rewrite on another
 * setup can change that value. Empty when it cannot be read; the caller then keeps the request
 * address's query. Cleaned by forwarded_query() before use.
 */
function server_query(): string {
	if ( ! defined( 'LSCWP_V' ) ) {
		return '';
	}
	$value = filter_input( INPUT_SERVER, 'QUERY_STRING', FILTER_UNSAFE_RAW ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	if ( ! is_string( $value ) || '' === $value ) {
		$value = getenv( 'QUERY_STRING' );
	}
	return is_string( $value ) ? $value : '';
}

/**
 * Whether the new address is one this same rule would redirect again: an exact rule's own key, or
 * an address the pattern matches. The visitor stays where they are rather than going round.
 *
 * @param array<string, mixed> $rule
 */
function leads_back( array $rule, string $target ): bool {
	$keys = target_keys( $target, home_host() );
	if ( 'regex' !== $rule['match_type'] ) {
		return in_array( $rule['source_key'], $keys, true );
	}
	foreach ( $keys as $key ) {
		if ( null !== match_pattern( $rule['source'], split_source( $key )[0] ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Lets WordPress go on to its normal not-found page, theme and all, and answers 410 Gone instead
 * of 404. WordPress's own canonical and old-slug redirects must not send the visitor elsewhere.
 */
function serve_gone(): void {
	gone_served( true );
	add_filter( 'redirect_canonical', '__return_false' );
	remove_action( 'template_redirect', 'wp_old_slug_redirect' );
	add_action(
		'wp',
		static function () {
			global $wp_query;
			$wp_query->set_404();
			status_header( 410 );
		},
		PHP_INT_MAX
	);
}
