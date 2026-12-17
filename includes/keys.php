<?php
/**
 * Source keys: one normalised spelling of an address, so that /Old/Page/, /old/page and its
 * percent-encoded form all find the same rule with one indexed lookup.
 *
 * A key is the decoded, lowercased path without its trailing slash. A rule that passes the query
 * on has the path as its key; a rule that matches one exact query has the path, a question mark
 * and the query with its parameters sorted. A path never contains a question mark, so the two
 * kinds never collide, and one path can carry one rule of each.
 *
 * Pure functions: no WordPress, no database.
 */

namespace CommerceConsulting\LinkFerry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The address as a rule stores it: path and query, without scheme, host, fragment, whitespace or
 * control characters, always starting with a slash. Empty when nothing is left.
 */
function sanitize_source( string $input ): string {
	$value = trim( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $input ) );
	$hash  = strpos( $value, '#' );
	if ( false !== $hash ) {
		$value = substr( $value, 0, $hash );
	}
	if ( '' === $value ) {
		return '';
	}
	if ( preg_match( '#^(?:[a-z][a-z0-9+.-]*:)?//[^/?]*(.*)$#i', $value, $match ) ) {
		$value = '' === $match[1] || '?' === $match[1][0] ? '/' . $match[1] : $match[1];
	}
	return '/' === $value[0] ? $value : '/' . $value;
}

/**
 * Path and query of an address, split at the first question mark.
 *
 * @return array{0: string, 1: string}
 */
function split_source( string $source ): array {
	$mark = strpos( $source, '?' );
	if ( false === $mark ) {
		return array( $source, '' );
	}
	return array( substr( $source, 0, $mark ), substr( $source, $mark + 1 ) );
}

/** The decoded, lowercased path without its trailing slash; the root stays '/'. */
function path_key( string $path ): string {
	$path = mb_strtolower( mb_scrub( rawurldecode( $path ), 'UTF-8' ), 'UTF-8' );
	$path = rtrim( $path, '/' );
	if ( '' === $path ) {
		return '/';
	}
	return '/' === $path[0] ? $path : '/' . $path;
}

/** The query with each parameter decoded and the parameters sorted, so their order does not matter. */
function query_key( string $query ): string {
	$pairs = array();
	foreach ( explode( '&', $query ) as $part ) {
		if ( '' === $part ) {
			continue;
		}
		$pieces  = explode( '=', $part, 2 );
		$pairs[] = array( urldecode( $pieces[0] ), isset( $pieces[1] ) ? urldecode( $pieces[1] ) : null );
	}
	usort(
		$pairs,
		static fn( array $a, array $b ): int => strcmp( $a[0], $b[0] ) ?: strcmp( (string) $a[1], (string) $b[1] )
	);
	return implode(
		'&',
		array_map(
			static fn( array $pair ): string => rawurlencode( $pair[0] ) . ( null === $pair[1] ? '' : '=' . rawurlencode( $pair[1] ) ),
			$pairs
		)
	);
}

/** The key a rule is stored under, for query mode 'pass' or 'exact'. */
function rule_key( string $source, string $query_mode ): string {
	[ $path, $query ] = split_source( $source );
	$key              = path_key( $path );
	return 'exact' === $query_mode ? $key . '?' . query_key( $query ) : $key;
}

/**
 * The two keys a request can match: the path alone (rules that pass the query on) and the path
 * with its query (rules for one exact query), plus the raw query for passing it on.
 *
 * @return array{pass: string, exact: string, query: string}
 */
function request_keys( string $request_uri ): array {
	[ $path, $query ] = split_source( $request_uri );
	$key              = path_key( $path );
	return array(
		'pass'  => $key,
		'exact' => $key . '?' . query_key( $query ),
		'query' => $query,
	);
}

/**
 * The query to forward: the one the server received when it is known, else the one in the request
 * address. A cache plugin can remove tracking parameters from the request address before this
 * plugin runs, and a visitor's own parameters should reach the new address. The server's value is
 * cleaned the same way as the request address.
 */
function forwarded_query( string $request_query, string $server_query ): string {
	$original = split_source( sanitize_source( '/?' . $server_query ) )[1];
	return '' === $original ? $request_query : $original;
}

/** The target with the visitor's query added, before any fragment. */
function append_query( string $target, string $query ): string {
	if ( '' === $query ) {
		return $target;
	}
	$fragment = '';
	$hash     = strpos( $target, '#' );
	if ( false !== $hash ) {
		$fragment = substr( $target, $hash );
		$target   = substr( $target, 0, $hash );
	}
	$separator = str_contains( $target, '?' ) ? '&' : '?';
	if ( str_ends_with( $target, '?' ) || str_ends_with( $target, '&' ) ) {
		$separator = '';
	}
	return $target . $separator . $query . $fragment;
}

/**
 * The path as a browser sends it: each segment percent-encoded with uppercase escapes. Page caches
 * file a page under the address it was requested by, so a purge asks for this spelling as well as
 * the one the rule was typed with.
 */
function encoded_path( string $path ): string {
	return implode( '/', array_map( 'rawurlencode', explode( '/', rawurldecode( $path ) ) ) );
}
