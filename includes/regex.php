<?php
/**
 * Rules whose old address is a pattern. A pattern is written without delimiters or flags, starts
 * with ^, and is matched against the same decoded, lowercased path key an exact rule uses, so
 * /Old/Page/ and /old/page reach it alike. $1 to $9 in the new address stand for the captured
 * groups; $$ is a literal dollar sign.
 *
 * Pure functions: no WordPress, no database. Messages go through the translation functions.
 */

namespace CommerceConsulting\LinkFerry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const PATTERN_LENGTH   = 255;
const MAX_REGEX_RULES  = 100;
const REGEX_KEY_PREFIX = 'regex:';

/** The pattern with a delimiter that cannot occur in an address, and the unicode flag. */
function compile_pattern( string $pattern ): string {
	return "\x01" . $pattern . "\x01u";
}

/** The key a pattern rule is stored under. It never starts with a slash, so it cannot meet an exact key. */
function pattern_key( string $pattern ): string {
	return REGEX_KEY_PREFIX . $pattern;
}

function is_pattern_key( string $key ): bool {
	return str_starts_with( $key, REGEX_KEY_PREFIX );
}

/**
 * Why a pattern cannot be saved, or null when it can.
 *
 * It must compile, start with ^, stay clear of the home page and of the paths WordPress keeps for
 * itself, and finish a trial match on long input without running into the PCRE limits, which is
 * how a pattern that backtracks without end shows itself.
 *
 * @param list<string> $reserved Path prefixes that are never redirected.
 */
function validate_pattern( string $pattern, array $reserved = array( '/wp-admin', '/wp-login.php', '/wp-json' ) ): ?string {
	if ( '' === $pattern ) {
		return __( 'Enter the pattern.', 'linkferry-redirects' );
	}
	if ( strlen( $pattern ) > PATTERN_LENGTH ) {
		return __( 'The pattern is too long.', 'linkferry-redirects' );
	}
	if ( ! str_starts_with( $pattern, '^' ) ) {
		return __( 'The pattern must start with ^, so that it matches from the beginning of the address.', 'linkferry-redirects' );
	}
	if ( preg_match( '/[\x00-\x1F\x7F\s]/', $pattern ) ) {
		return __( 'The pattern cannot contain spaces or control characters.', 'linkferry-redirects' );
	}
	// A pattern that does not compile makes PHP raise a warning; the result is what is needed here.
	$compiled = compile_pattern( $pattern );
	if ( false === @preg_match( $compiled, '/' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Testing whether the user's pattern compiles.
		return __( 'The pattern is not valid.', 'linkferry-redirects' );
	}
	$probes = array( '/', '/wp-admin', '/wp-login.php', '/wp-json' );
	foreach ( array_merge( $probes, $reserved ) as $probe ) {
		if ( 1 === preg_match( $compiled, $probe ) ) {
			return __( 'The pattern matches the home page or a WordPress admin, login or REST address. Make it more specific.', 'linkferry-redirects' );
		}
	}
	foreach ( array( '/' . str_repeat( 'a', 4000 ) . '!', str_repeat( '/ab', 1500 ) . '!' ) as $long ) {
		preg_match( $compiled, $long );
		if ( PREG_NO_ERROR !== preg_last_error() ) {
			return __( 'The pattern is too expensive to run: it can take very long on some addresses. Make it simpler.', 'linkferry-redirects' );
		}
	}
	return null;
}

/**
 * The captures when the pattern matches the path key, with group 0 the whole match, or null.
 * A PCRE error counts as no match, so a pattern can never take a request down.
 *
 * @return list<string>|null
 */
function match_pattern( string $pattern, string $path_key ): ?array {
	$captures = array();
	if ( 1 !== preg_match( compile_pattern( $pattern ), $path_key, $captures ) ) {
		return null;
	}
	return array_map( 'strval', $captures );
}

/** Whether the new address uses $1 to $9, which cannot be known before a visitor arrives. */
function has_substitution( string $target ): bool {
	return 1 === preg_match( '/\$[1-9]/', str_replace( '$$', '', $target ) );
}

/**
 * The new address with $1 to $9 replaced by the captured groups, each percent-encoded one path
 * segment at a time, and $$ by a dollar sign. A group that did not take part gives nothing.
 *
 * @param list<string> $captures From match_pattern().
 */
function substitute_target( string $target, array $captures ): string {
	return (string) preg_replace_callback(
		'/\$([$1-9])/',
		static function ( array $found ) use ( $captures ): string {
			if ( '$' === $found[1] ) {
				return '$';
			}
			return implode( '/', array_map( 'rawurlencode', explode( '/', $captures[ (int) $found[1] ] ?? '' ) ) );
		},
		$target
	);
}

/**
 * Adds the edges a pattern rule creates to the circle check: a rule whose new address is matched by
 * a pattern leads to that pattern rule. A pattern rule whose new address uses $n has no known
 * targets and leaves the check; the runtime check stops it instead.
 *
 * @param list<array{key: string, targets: list<string>, source: string, pattern?: string}> $nodes
 * @return list<array{key: string, targets: list<string>, source: string, pattern?: string}>
 */
function expand_pattern_targets( array $nodes ): array {
	$patterns = array_filter( $nodes, static fn( array $node ): bool => isset( $node['pattern'] ) );
	if ( ! $patterns ) {
		return $nodes;
	}
	foreach ( $nodes as $index => $node ) {
		foreach ( $node['targets'] as $target ) {
			$path = split_source( $target )[0];
			foreach ( $patterns as $candidate ) {
				if ( null !== match_pattern( $candidate['pattern'], $path ) ) {
					$nodes[ $index ]['targets'][] = $candidate['key'];
				}
			}
		}
		$nodes[ $index ]['targets'] = array_values( array_unique( $nodes[ $index ]['targets'] ) );
	}
	return $nodes;
}
