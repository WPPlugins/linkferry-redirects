<?php
/**
 * Where a target lands, and whether a set of rules sends a visitor round in a circle.
 *
 * Pure functions: no WordPress, no database.
 */

namespace CommerceConsulting\LinkFerry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Hosts compared without case and without a leading www. */
function same_host( string $a, string $b ): bool {
	$bare = static fn( string $host ): string => (string) preg_replace( '/^www\./', '', strtolower( $host ) );
	return $bare( $a ) === $bare( $b );
}

/**
 * The rule keys a visitor sent to this target could match on this site: the target's path (a rule
 * that passes the query on) and its path with its query (a rule for that exact query). Empty for
 * a target on another site.
 *
 * @return list<string>
 */
function target_keys( string $target, string $home_host ): array {
	$target = trim( $target );
	if ( '' === $target || str_starts_with( $target, '//' ) ) {
		return array();
	}
	if ( '/' !== $target[0] ) {
		$parts = wp_parse_url( $target );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! same_host( $parts['host'], $home_host ) ) {
			return array();
		}
		$target = ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
	}
	$hash = strpos( $target, '#' );
	if ( false !== $hash ) {
		$target = substr( $target, 0, $hash );
	}
	return array( rule_key( $target, 'pass' ), rule_key( $target, 'exact' ) );
}

/**
 * The first circle found among the rules, as the keys walked from where it starts back to the
 * same key, or null when every walk ends.
 *
 * @param list<array{key: string, targets: list<string>}> $rules Enabled rules only.
 * @return list<string>|null
 */
function find_cycle( array $rules ): ?array {
	$graph = array();
	foreach ( $rules as $rule ) {
		$graph[ $rule['key'] ] = $rule['targets'];
	}
	$state = array();
	$stack = array();

	$visit = static function ( string $key ) use ( &$visit, &$graph, &$state, &$stack ): ?array {
		$state[ $key ] = 1;
		$stack[]       = $key;
		foreach ( $graph[ $key ] as $next ) {
			if ( ! isset( $graph[ $next ] ) ) {
				continue;
			}
			$seen = $state[ $next ] ?? 0;
			if ( 1 === $seen ) {
				$start = (int) array_search( $next, $stack, true );
				return array_merge( array_slice( $stack, $start ), array( $next ) );
			}
			if ( 0 === $seen ) {
				$found = $visit( $next );
				if ( null !== $found ) {
					return $found;
				}
			}
		}
		array_pop( $stack );
		$state[ $key ] = 2;
		return null;
	};

	foreach ( array_keys( $graph ) as $key ) {
		if ( 0 === ( $state[ $key ] ?? 0 ) ) {
			$found = $visit( (string) $key );
			if ( null !== $found ) {
				return $found;
			}
		}
	}
	return null;
}

/**
 * The rule keys among $known that a target lands on: a chain, which works, but costs the visitor
 * one more redirect.
 *
 * @param list<string> $targets From target_keys().
 * @param list<string> $known   Keys of the enabled rules.
 * @return list<string>
 */
function chained_keys( array $targets, array $known ): array {
	return array_values( array_intersect( array_unique( $targets ), $known ) );
}
