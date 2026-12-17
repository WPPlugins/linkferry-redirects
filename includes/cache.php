<?php
/**
 * Page caches serve a stored copy of a page without running WordPress, so a redirect for that
 * page never fires until the copy is gone. Every change to a rule therefore purges the old
 * address from the caches, through one action any cache can listen to.
 */

namespace CommerceConsulting\LinkFerry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Scheme, host and port of the site, without its path. */
function home_origin(): string {
	$parts = wp_parse_url( home_url() );
	return ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
}

function home_host(): string {
	return (string) wp_parse_url( home_url(), PHP_URL_HOST );
}

/**
 * The absolute URLs a cache may hold for these sources: as typed and percent-encoded, with and
 * without the trailing slash, and with the query for a source that has one.
 *
 * @param list<string> $sources
 * @return list<string>
 */
function purge_urls( array $sources ): array {
	$origin = home_origin();
	$urls   = array();
	foreach ( $sources as $source ) {
		[ $path, $query ] = split_source( $source );
		foreach ( array_unique( array( $path, encoded_path( $path ) ) ) as $spelling ) {
			$bare  = rtrim( $spelling, '/' );
			$forms = '' === $bare ? array( '/' ) : array( $bare, $bare . '/' );
			foreach ( $forms as $form ) {
				$urls[] = $origin . $form;
				if ( '' !== $query ) {
					$urls[] = $origin . $form . '?' . $query;
				}
			}
		}
	}
	return array_values( array_unique( $urls ) );
}

/**
 * Purges the sources from every page cache that listens.
 *
 * @param list<string> $sources
 */
function purge_sources( array $sources ): void {
	if ( ! $sources ) {
		return;
	}
	/**
	 * Fires with the absolute URLs to drop from page caches after redirect rules change.
	 *
	 * @param list<string> $urls
	 */
	do_action( 'linkferry_purge_urls', purge_urls( $sources ) );
}

/**
 * Names of the page caches this site runs that are purged.
 *
 * @return list<string>
 */
function active_caches(): array {
	$caches = array();
	if ( defined( 'LSCWP_V' ) ) {
		$caches[] = 'LiteSpeed Cache';
	}
	if ( function_exists( 'wpsc_delete_url_cache' ) ) {
		$caches[] = 'WP Super Cache';
	}
	if ( function_exists( 'w3tc_flush_url' ) ) {
		$caches[] = 'W3 Total Cache';
	}
	/**
	 * Names of the page caches purged when rules change, for the notice after a save.
	 *
	 * @param list<string> $caches
	 */
	return apply_filters( 'linkferry_active_caches', $caches );
}

/**
 * Keeps the response itself out of every cache: page caches on the server, and browsers, proxies
 * and CDNs through the no-cache headers. A stored redirect would outlive its rule, so a rule that
 * is switched off or deleted must stop redirecting at once, for permanent redirects too.
 */
function do_not_cache(): void {
	nocache_headers();
	// Both names belong to the caches that read them: DONOTCACHEPAGE is the convention WP Super
	// Cache, W3 Total Cache and WP Rocket honour, the action is LiteSpeed Cache's API.
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
	}
	do_action( 'litespeed_control_set_nocache', 'linkferry redirect' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
}

add_action(
	'linkferry_purge_urls',
	static function ( array $urls ) {
		if ( ! defined( 'LSCWP_V' ) ) {
			return;
		}
		// The notice after a save names the purge; LiteSpeed would add one more per URL.
		if ( ! defined( 'LITESPEED_PURGE_SILENT' ) ) {
			define( 'LITESPEED_PURGE_SILENT', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- LiteSpeed Cache's own switch.
		}
		foreach ( $urls as $url ) {
			do_action( 'litespeed_purge_url', $url ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's purge API.
		}
	}
);

add_action(
	'linkferry_purge_urls',
	static function ( array $urls ) {
		if ( ! function_exists( 'wpsc_delete_url_cache' ) ) {
			return;
		}
		$home = untrailingslashit( (string) get_option( 'home' ) );
		foreach ( $urls as $url ) {
			// WP Super Cache keeps no single page for an address with a query.
			if ( str_contains( $url, '?' ) ) {
				continue;
			}
			wpsc_delete_url_cache( $url );
			// By default the call above only marks the files for a rebuild, and the next visitor
			// within seconds gets the old page back. Delete the files outright.
			if ( function_exists( 'wpsc_delete_files' ) && function_exists( 'get_supercache_dir' ) && str_starts_with( $url, $home ) ) {
				$dir = substr( $url, strlen( $home ) );
				if ( function_exists( 'wpsc_normalize_uri_case' ) ) {
					$dir = wpsc_normalize_uri_case( $dir );
				}
				if ( '' !== trim( $dir, '/' ) ) {
					wpsc_delete_files( get_supercache_dir() . ltrim( $dir, '/' ) );
				}
			}
		}
	}
);

add_action(
	'linkferry_purge_urls',
	static function ( array $urls ) {
		if ( ! function_exists( 'w3tc_flush_url' ) ) {
			return;
		}
		foreach ( $urls as $url ) {
			w3tc_flush_url( $url );
		}
	}
);
