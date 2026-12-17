<?php
/**
 * Checks one rule as typed in the form or read from a CSV row, and returns it normalised for
 * storage. Rules that only make sense against the others (duplicates, circles) are checked where
 * the stored rules are known.
 *
 * Pure functions: no database. Messages go through the translation functions.
 */

namespace CommerceConsulting\LinkFerry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const STATUS_CODES  = array( 301, 302, 307, 410 );
const QUERY_MODES   = array( 'pass', 'exact' );
const MATCH_TYPES   = array( 'exact', 'regex' );
const SOURCE_LENGTH = 2000;
const NOTE_LENGTH   = 255;

/**
 * @param array<string, mixed> $input    type, source, target, code, query, enabled, note. A type of regex makes the source a pattern.
 * @param string               $home_host The site's host, to tell its own addresses from others.
 * @param list<string>         $reserved Path prefixes that are never redirected.
 * @return array{rule: array{match_type: string, source: string, source_key: string, query_mode: string, target: string, status_code: int, enabled: bool, note: string}|null, errors: list<string>}
 */
function validate_rule( array $input, string $home_host, array $reserved = array( '/wp-admin', '/wp-login.php', '/wp-json' ) ): array {
	$errors = array();

	$type = strtolower( trim( (string) ( $input['type'] ?? '' ) ) );
	$type = '' === $type ? 'exact' : $type;
	if ( ! in_array( $type, MATCH_TYPES, true ) ) {
		$errors[] = __( 'Match is exact or regex.', 'linkferry-redirects' );
		$type     = 'exact';
	}

	if ( 'regex' === $type ) {
		$source = trim( (string) ( $input['source'] ?? '' ) );
		$error  = validate_pattern( $source, $reserved );
		if ( null !== $error ) {
			$errors[] = $error;
		}
	} else {
		$source = sanitize_source( (string) ( $input['source'] ?? '' ) );
		if ( '' === $source ) {
			$errors[] = __( 'Enter the old address.', 'linkferry-redirects' );
		} elseif ( is_reserved( $source, $reserved ) ) {
			$errors[] = __( 'WordPress admin, login and REST API addresses cannot be redirected.', 'linkferry-redirects' );
		} elseif ( strlen( $source ) > SOURCE_LENGTH ) {
			$errors[] = __( 'The old address is too long.', 'linkferry-redirects' );
		}
	}

	$code = (int) trim( (string) ( $input['code'] ?? '' ) );
	if ( ! in_array( $code, STATUS_CODES, true ) ) {
		$errors[] = __( 'Choose 301, 302, 307 or 410.', 'linkferry-redirects' );
	}

	$mode = strtolower( trim( (string) ( $input['query'] ?? '' ) ) );
	$mode = '' === $mode ? 'pass' : $mode;
	if ( ! in_array( $mode, QUERY_MODES, true ) ) {
		$errors[] = __( 'Query handling is pass or exact.', 'linkferry-redirects' );
	} elseif ( 'regex' === $type && 'exact' === $mode ) {
		$errors[] = __( 'A pattern always passes the visitor\'s query on; exact query matching is for exact addresses.', 'linkferry-redirects' );
	}

	$target = trim( (string) ( $input['target'] ?? '' ) );
	if ( 410 === $code ) {
		$target = '';
	} elseif ( in_array( $code, STATUS_CODES, true ) ) {
		if ( '' === $target ) {
			$errors[] = __( 'Enter the new address.', 'linkferry-redirects' );
		} elseif ( ! is_valid_target( $target ) ) {
			$errors[] = __( 'The new address must start with / or with http:// or https://.', 'linkferry-redirects' );
		} elseif ( ! $errors && 'exact' === $type && in_array( rule_key( $source, $mode ), target_keys( $target, $home_host ), true ) ) {
			$errors[] = __( 'The new address is the same as the old one.', 'linkferry-redirects' );
		}
	}

	$enabled = parse_enabled( $input['enabled'] ?? true );
	if ( null === $enabled ) {
		$errors[] = __( 'Enabled is yes or no.', 'linkferry-redirects' );
	}

	$note = mb_substr( trim( (string) preg_replace( '/[\x00-\x1F\x7F]/', ' ', (string) ( $input['note'] ?? '' ) ) ), 0, NOTE_LENGTH );

	if ( $errors ) {
		return array(
			'rule'   => null,
			'errors' => $errors,
		);
	}
	return array(
		'rule'   => array(
			'match_type'  => $type,
			'source'      => $source,
			'source_key'  => 'regex' === $type ? pattern_key( $source ) : rule_key( $source, $mode ),
			'query_mode'  => $mode,
			'target'      => $target,
			'status_code' => $code,
			'enabled'     => (bool) $enabled,
			'note'        => $note,
		),
		'errors' => array(),
	);
}

/** Whether the source's path is one of the reserved prefixes or below one. */
function is_reserved( string $source, array $reserved ): bool {
	$path = strtolower( split_source( $source )[0] );
	foreach ( $reserved as $prefix ) {
		$prefix = strtolower( rtrim( $prefix, '/' ) );
		if ( $path === $prefix || str_starts_with( $path, $prefix . '/' ) ) {
			return true;
		}
	}
	return false;
}

/** A site path, or an http(s) URL with a host, with no whitespace or control characters. */
function is_valid_target( string $target ): bool {
	if ( preg_match( '/[\s\x00-\x1F\x7F]/', $target ) ) {
		return false;
	}
	if ( '/' === $target[0] ) {
		return ! str_starts_with( $target, '//' );
	}
	return 1 === preg_match( '#^https?://[^/?\#]+#i', $target );
}

/** True, false, or null when the value is not a yes or a no. */
function parse_enabled( mixed $value ): ?bool {
	if ( is_bool( $value ) ) {
		return $value;
	}
	$value = strtolower( trim( (string) $value ) );
	if ( in_array( $value, array( '', '1', 'yes', 'y', 'true', 'on', 'enabled' ), true ) ) {
		return true;
	}
	if ( in_array( $value, array( '0', 'no', 'n', 'false', 'off', 'disabled' ), true ) ) {
		return false;
	}
	return null;
}

/**
 * Rule IDs from command arguments: positive whole numbers, each once, in the order given.
 *
 * @param list<string> $args
 * @return array{ids: list<int>, invalid: list<string>}
 */
function parse_ids( array $args ): array {
	$ids     = array();
	$invalid = array();
	foreach ( $args as $arg ) {
		$arg = trim( (string) $arg );
		if ( 1 === preg_match( '/^[1-9][0-9]*$/', $arg ) ) {
			$ids[] = (int) $arg;
		} else {
			$invalid[] = $arg;
		}
	}
	return array(
		'ids'     => array_values( array_unique( $ids ) ),
		'invalid' => $invalid,
	);
}
