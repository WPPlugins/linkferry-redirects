<?php
/**
 * Stored rules: saving with the checks that need the other rules (duplicates, circles, chains),
 * switching on and off, deleting, importing, and the lookup a request makes.
 */

namespace CommerceConsulting\LinkFerry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Queries go to the plugin's own table, so the core object caches do not apply; the request path
// avoids the database entirely while no rule is enabled.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

function now(): string {
	return gmdate( 'Y-m-d H:i:s' );
}

/**
 * Paths a rule may not take over: wp-admin, the login page and the REST API, under the site's
 * own path too when WordPress lives in a folder.
 *
 * @return list<string>
 */
function reserved_paths(): array {
	$bases = array_unique(
		array(
			'',
			untrailingslashit( (string) wp_parse_url( site_url(), PHP_URL_PATH ) ),
			untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) ),
		)
	);
	$paths = array();
	foreach ( $bases as $base ) {
		array_push( $paths, $base . '/wp-admin', $base . '/wp-login.php', $base . '/' . rest_get_url_prefix() );
	}
	return array_values( array_unique( $paths ) );
}

/**
 * @param array<string, mixed> $input
 * @return array{rule: array<string, mixed>|null, errors: list<string>}
 */
function check_rule( array $input ): array {
	$checked = validate_rule( $input, home_host(), reserved_paths() );
	if ( $checked['rule'] && '' !== $checked['rule']['target'] ) {
		// Checked as typed first, so esc_url_raw() cannot turn "new-page" into "http://new-page".
		$checked['rule']['target'] = esc_url_raw( $checked['rule']['target'], array( 'http', 'https' ) );
		if ( '' === $checked['rule']['target'] ) {
			$checked = array(
				'rule'   => null,
				'errors' => array( __( 'The new address must start with / or with http:// or https://.', 'linkferry-redirects' ) ),
			);
		}
	}
	return $checked;
}

/** @return array<string, string>|null */
function get_rule( int $id ): ?array {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', table(), $id ), ARRAY_A );
	return $row ? $row : null;
}

/**
 * @param list<int> $ids
 * @return list<array<string, string>>
 */
function get_rules( array $ids ): array {
	return array_values( array_filter( array_map( __NAMESPACE__ . '\get_rule', array_unique( array_map( 'intval', $ids ) ) ) ) );
}

/** The rule stored under this key, if any. */
function find_by_key( string $key ): ?array {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE source_hash = %s', table(), md5( $key ) ), ARRAY_A );
	return $row && $row['source_key'] === $key ? $row : null;
}

/**
 * The enabled rules as nodes for the circle check.
 *
 * @param list<int> $exclude Rule ids left out, such as the one being edited.
 * @return list<array{key: string, targets: list<string>, source: string}>
 */
function enabled_nodes( array $exclude = array() ): array {
	global $wpdb;
	$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT id, source, source_key, match_type, target FROM %i WHERE enabled = %d', table(), 1 ), ARRAY_A );
	$host  = home_host();
	$nodes = array();
	foreach ( $rows as $row ) {
		if ( in_array( (int) $row['id'], $exclude, true ) ) {
			continue;
		}
		$nodes[] = node( $row, $host );
	}
	return $nodes;
}

/** @return array{key: string, targets: list<string>, source: string} */
function node( array $rule, string $host ): array {
	$is_pattern = 'regex' === ( $rule['match_type'] ?? 'exact' );
	$node       = array(
		'key'     => (string) $rule['source_key'],
		// A new address that uses $1 to $9 is not known before a visitor arrives.
		'targets' => $is_pattern && has_substitution( (string) $rule['target'] ) ? array() : target_keys( (string) $rule['target'], $host ),
		'source'  => (string) $rule['source'],
	);
	if ( $is_pattern ) {
		$node['pattern'] = (string) $rule['source'];
	}
	return $node;
}

/**
 * The circle as the sources a visitor would pass through, or null when there is none.
 *
 * @param list<array{key: string, targets: list<string>, source: string}> $nodes
 */
function cycle_error( array $nodes ): ?string {
	$nodes = expand_pattern_targets( $nodes );
	$cycle = find_cycle( $nodes );
	if ( null === $cycle ) {
		return null;
	}
	$sources = array_column( $nodes, 'source', 'key' );
	return sprintf(
		/* translators: %s: the addresses in the circle, joined by arrows. */
		__( 'Visitors would be sent round in a circle: %s.', 'linkferry-redirects' ),
		implode( ' → ', array_map( static fn( string $key ): string => $sources[ $key ] ?? $key, $cycle ) )
	);
}

/**
 * Chains the new rules make with the existing ones, in both directions: each works, and costs the
 * visitor one more redirect.
 *
 * @param list<array{key: string, targets: list<string>, source: string}> $new
 * @param list<array{key: string, targets: list<string>, source: string}> $existing
 * @return list<string>
 */
function chain_warnings( array $new, array $existing ): array {
	$all      = array_merge( $existing, $new );
	$sources  = array_column( $all, 'source', 'key' );
	$keys     = array_column( $all, 'key' );
	$warnings = array();
	foreach ( $all as $node ) {
		$is_new = in_array( $node, $new, true );
		foreach ( chained_keys( $node['targets'], $keys ) as $next ) {
			if ( $next === $node['key'] || ( ! $is_new && ! in_array( $next, array_column( $new, 'key' ), true ) ) ) {
				continue;
			}
			$warnings[] = sprintf(
				/* translators: 1: an old address, 2: the old address its new address is redirected from again. */
				__( '%1$s leads to %2$s, which is redirected again, so visitors take one more step.', 'linkferry-redirects' ),
				$node['source'],
				$sources[ $next ]
			);
		}
	}
	return array_values( array_unique( $warnings ) );
}

/** WP Super Cache keeps no single page for an address with a query, so it cannot be purged alone. */
function query_cache_warning( array $rule ): array {
	if ( ! function_exists( 'wpsc_delete_url_cache' ) || 'exact' !== $rule['query_mode'] || '' === split_source( $rule['source'] )[1] ) {
		return array();
	}
	return array( __( 'WP Super Cache cannot clear one address with a query. If it cached this one, delete its cache under Settings, WP Super Cache.', 'linkferry-redirects' ) );
}

/**
 * Cached copies of the addresses a pattern matches cannot be listed, so they are not cleared.
 *
 * @return list<string>
 */
function pattern_cache_warning( array $rule ): array {
	if ( 'regex' !== $rule['match_type'] || ! active_caches() ) {
		return array();
	}
	return array( __( 'Cached pages that match a pattern are not cleared automatically. After adding or changing a pattern, clear your page cache once.', 'linkferry-redirects' ) );
}

/**
 * A pattern whose new address uses $1 to $9 cannot be checked for circles before it runs.
 *
 * @return list<string>
 */
function pattern_loop_warning( array $rule ): array {
	if ( 'regex' !== $rule['match_type'] || ! $rule['enabled'] || ! has_substitution( (string) $rule['target'] ) ) {
		return array();
	}
	return array( __( 'The new address uses $1 to $9, so a circle through this pattern cannot be checked when you save. Visitors are never sent to an address the same pattern matches.', 'linkferry-redirects' ) );
}

/** Rules that are patterns, enabled or not. */
function count_patterns( int $except = 0 ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE match_type = %s AND id <> %d', table(), 'regex', $except ) );
}

/**
 * The sources of exact rules among these rules; a pattern has no address to clear from a cache.
 *
 * @param list<array<string, string>> $rules
 * @return list<string>
 */
function exact_sources( array $rules ): array {
	return array_values(
		array_unique(
			array_column(
				array_filter( $rules, static fn( array $rule ): bool => 'regex' !== ( $rule['match_type'] ?? 'exact' ) && '' !== $rule['source'] ),
				'source'
			)
		)
	);
}

/** @return array<string, mixed> The database row for a checked rule. */
function row( array $rule ): array {
	return array(
		'match_type'  => $rule['match_type'],
		'source'      => $rule['source'],
		'source_key'  => $rule['source_key'],
		'source_hash' => md5( $rule['source_key'] ),
		'query_mode'  => $rule['query_mode'],
		'target'      => $rule['target'],
		'status_code' => $rule['status_code'],
		'enabled'     => $rule['enabled'] ? 1 : 0,
		'note'        => $rule['note'],
		'updated_at'  => now(),
	);
}

/**
 * Adds a rule, or changes the one with this id.
 *
 * @param array<string, mixed> $input
 * @return array{id: int, errors: list<string>, warnings: list<string>}
 */
function save_rule( array $input, int $id = 0 ): array {
	global $wpdb;
	$existing = $id ? get_rule( $id ) : null;
	if ( $id && ! $existing ) {
		return array(
			'id'       => 0,
			'errors'   => array( __( 'That rule no longer exists.', 'linkferry-redirects' ) ),
			'warnings' => array(),
		);
	}

	$checked = check_rule( $input );
	$errors  = $checked['errors'];
	$rule    = $checked['rule'];
	$warning = array();
	if ( $rule ) {
		$other = find_by_key( $rule['source_key'] );
		if ( 'regex' === $rule['match_type'] && count_patterns( $id ) >= MAX_REGEX_RULES ) {
			/* translators: %d: the most pattern rules that can be saved. */
			$errors[] = sprintf( __( 'At most %d pattern rules can be saved. Use exact rules, or delete a pattern.', 'linkferry-redirects' ), MAX_REGEX_RULES );
		} elseif ( $other && (int) $other['id'] !== $id ) {
			/* translators: %s: an old address. */
			$errors[] = sprintf( __( 'Another rule already redirects %s.', 'linkferry-redirects' ), $other['source'] );
		} elseif ( $rule['enabled'] ) {
			$nodes = enabled_nodes( $id ? array( $id ) : array() );
			$self  = node( $rule, home_host() );
			$cycle = cycle_error( array_merge( $nodes, array( $self ) ) );
			if ( null !== $cycle ) {
				$errors[] = $cycle;
			} else {
				$warning = chain_warnings( array( $self ), $nodes );
			}
		}
	}
	if ( $errors ) {
		return array(
			'id'       => $id,
			'errors'   => $errors,
			'warnings' => array(),
		);
	}

	$data = row( $rule );
	if ( $id ) {
		$saved = $wpdb->update( table(), $data, array( 'id' => $id ) );
	} else {
		$data['created_at'] = $data['updated_at'];
		$saved              = $wpdb->insert( table(), $data );
		$id                 = (int) $wpdb->insert_id;
	}
	if ( false === $saved ) {
		return array(
			'id'       => $id,
			'errors'   => array( __( 'The rule could not be saved.', 'linkferry-redirects' ) ),
			'warnings' => array(),
		);
	}

	refresh_flag();
	if ( 'exact' === $rule['match_type'] && 'pass' === $rule['query_mode'] ) {
		forget_404( $rule['source_key'] );
	}
	purge_sources( exact_sources( array( $existing ?? array( 'source' => '' ), $rule ) ) );
	return array(
		'id'       => $id,
		'errors'   => array(),
		'warnings' => array_merge( $warning, query_cache_warning( $rule ), pattern_cache_warning( $rule ), pattern_loop_warning( $rule ) ),
	);
}

/**
 * Switches rules on or off. Switching on is refused as a whole when it would close a circle.
 *
 * @param list<int> $ids
 * @return array{count: int, errors: list<string>}
 */
function set_enabled( array $ids, bool $enabled ): array {
	global $wpdb;
	$rules = get_rules( $ids );
	if ( $enabled && $rules ) {
		$ids   = array_map( static fn( array $rule ): int => (int) $rule['id'], $rules );
		$host  = home_host();
		$cycle = cycle_error( array_merge( enabled_nodes( $ids ), array_map( static fn( array $rule ): array => node( $rule, $host ), $rules ) ) );
		if ( null !== $cycle ) {
			return array(
				'count'  => 0,
				'errors' => array( $cycle ),
			);
		}
	}
	foreach ( $rules as $rule ) {
		$wpdb->update(
			table(),
			array(
				'enabled'    => $enabled ? 1 : 0,
				'updated_at' => now(),
			),
			array( 'id' => (int) $rule['id'] )
		);
	}
	refresh_flag();
	purge_sources( exact_sources( $rules ) );
	return array(
		'count'  => count( $rules ),
		'errors' => array(),
	);
}

/**
 * @param list<int> $ids
 * @return int How many rules were deleted.
 */
function delete_rules( array $ids ): int {
	global $wpdb;
	$rules = get_rules( $ids );
	foreach ( $rules as $rule ) {
		$wpdb->delete( table(), array( 'id' => (int) $rule['id'] ) );
	}
	refresh_flag();
	purge_sources( exact_sources( $rules ) );
	return count( $rules );
}

/**
 * Adds every row of an import, or none: any error in any row, a duplicate, or a circle anywhere
 * leaves the stored rules as they were.
 *
 * @param list<array{line: int, fields: array<string, string>}> $rows From parse_csv().
 * @return array{count: int, errors: list<string>, warnings: list<string>}
 */
function import_rows( array $rows ): array {
	global $wpdb;
	$errors = array();
	$rules  = array();
	$seen   = array();
	$line   = static fn( int $number, string $message ): string => sprintf(
		/* translators: 1: line number in the CSV file, 2: what is wrong on that line. */
		__( 'Line %1$d: %2$s', 'linkferry-redirects' ),
		$number,
		$message
	);

	foreach ( $rows as $row ) {
		$fields = $row['fields'];
		if ( '' === ( $fields['code'] ?? '' ) ) {
			$fields['code'] = '301';
		}
		$checked = check_rule( $fields );
		foreach ( $checked['errors'] as $error ) {
			$errors[] = $line( $row['line'], $error );
		}
		$rule = $checked['rule'];
		if ( ! $rule ) {
			continue;
		}
		$key = $rule['source_key'];
		if ( isset( $seen[ $key ] ) ) {
			/* translators: 1: an old address, 2: line number. */
			$errors[] = $line( $row['line'], sprintf( __( '%1$s is already on line %2$d.', 'linkferry-redirects' ), $rule['source'], $seen[ $key ] ) );
			continue;
		}
		$other = find_by_key( $key );
		if ( $other ) {
			/* translators: %s: an old address. */
			$errors[] = $line( $row['line'], sprintf( __( 'A rule for %s already exists.', 'linkferry-redirects' ), $other['source'] ) );
			continue;
		}
		$seen[ $key ] = $row['line'];
		$rules[]      = $rule;
	}
	if ( ! $rows ) {
		$errors[] = __( 'The file has no rules.', 'linkferry-redirects' );
	}

	$new_patterns = count( array_filter( $rules, static fn( array $rule ): bool => 'regex' === $rule['match_type'] ) );
	if ( ! $errors && $new_patterns && count_patterns() + $new_patterns > MAX_REGEX_RULES ) {
		/* translators: %d: the most pattern rules that can be saved. */
		$errors[] = sprintf( __( 'At most %d pattern rules can be saved. Nothing was imported.', 'linkferry-redirects' ), MAX_REGEX_RULES );
	}

	$warnings = array();
	if ( ! $errors ) {
		$host  = home_host();
		$nodes = enabled_nodes();
		$new   = array_map( static fn( array $rule ): array => node( $rule, $host ), array_values( array_filter( $rules, static fn( array $rule ): bool => $rule['enabled'] ) ) );
		$cycle = cycle_error( array_merge( $nodes, $new ) );
		if ( null !== $cycle ) {
			$errors[] = $cycle;
		} else {
			$warnings = chain_warnings( $new, $nodes );
		}
	}
	if ( $errors ) {
		return array(
			'count'    => 0,
			'errors'   => $errors,
			'warnings' => array(),
		);
	}

	$wpdb->query( 'START TRANSACTION' );
	foreach ( $rules as $rule ) {
		$data               = row( $rule );
		$data['created_at'] = $data['updated_at'];
		if ( false === $wpdb->insert( table(), $data ) ) {
			$wpdb->query( 'ROLLBACK' );
			return array(
				'count'    => 0,
				'errors'   => array( __( 'The rules could not be saved. Nothing was imported.', 'linkferry-redirects' ) ),
				'warnings' => array(),
			);
		}
	}
	$wpdb->query( 'COMMIT' );

	refresh_flag();
	purge_sources( exact_sources( $rules ) );
	foreach ( $rules as $rule ) {
		$warnings = array_merge( $warnings, query_cache_warning( $rule ), pattern_cache_warning( $rule ), pattern_loop_warning( $rule ) );
	}
	return array(
		'count'    => count( $rules ),
		'errors'   => array(),
		'warnings' => array_values( array_unique( $warnings ) ),
	);
}

/** Keeps the flag the request path reads, so a site without enabled rules never queries. */
function refresh_flag(): void {
	global $wpdb;
	$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE enabled = %d', table(), 1 ) );
	update_option( 'linkferry_has_rules', $count ? '1' : '0', true );
	$patterns = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE enabled = %d AND match_type = %s', table(), 1, 'regex' ) );
	update_option( 'linkferry_has_regex', $patterns ? '1' : '0', true );
	wp_cache_delete( 'regex_rules', 'linkferry' );
}

/**
 * The enabled pattern rules in the order they are tried, oldest first.
 *
 * @return list<array<string, string>>
 */
function regex_rules(): array {
	global $wpdb;
	$cached = wp_cache_get( 'regex_rules', 'linkferry' );
	if ( is_array( $cached ) ) {
		return $cached;
	}
	$rules = $wpdb->get_results(
		$wpdb->prepare(
			'SELECT id, source, source_key, match_type, query_mode, target, status_code FROM %i WHERE match_type = %s AND enabled = %d ORDER BY id ASC LIMIT %d',
			table(),
			'regex',
			1,
			MAX_REGEX_RULES
		),
		ARRAY_A
	);
	wp_cache_set( 'regex_rules', $rules, 'linkferry' );
	return $rules;
}

/**
 * The enabled rule for a request: one for its exact query first, else one for its path, else the
 * first pattern that matches. A pattern rule comes back with the captured groups under captures.
 *
 * @param array{pass: string, exact: string, query: string} $keys From request_keys().
 * @return array<string, mixed>|null
 */
function match_request( array $keys ): ?array {
	global $wpdb;
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			'SELECT id, source_key, match_type, query_mode, target, status_code FROM %i WHERE source_hash IN (%s, %s) AND enabled = %d',
			table(),
			md5( $keys['pass'] ),
			md5( $keys['exact'] ),
			1
		),
		ARRAY_A
	);
	$found = array();
	foreach ( $rows as $row ) {
		$found[ $row['source_key'] ] = $row;
	}
	$exact = $found[ $keys['exact'] ] ?? $found[ $keys['pass'] ] ?? null;
	if ( null !== $exact || '1' !== get_option( 'linkferry_has_regex' ) ) {
		return $exact;
	}
	foreach ( regex_rules() as $rule ) {
		$captures = match_pattern( $rule['source'], $keys['pass'] );
		if ( null !== $captures ) {
			$rule['captures'] = $captures;
			return $rule;
		}
	}
	return null;
}

function record_hit( int $id ): void {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = hits + 1, last_hit_at = %s WHERE id = %d', table(), now(), $id ) );
}

/**
 * A page of rules for the admin list.
 *
 * @param array{search?: string, status?: string, orderby?: string, order?: string, per_page?: int, page?: int} $args
 * @return array{items: list<array<string, string>>, total: int}
 */
function query_rules( array $args ): array {
	global $wpdb;
	$status   = (string) ( $args['status'] ?? '' );
	$enabled  = array(
		'enabled'  => 1,
		'disabled' => 0,
	)[ $status ] ?? -1;
	$search   = trim( (string) ( $args['search'] ?? '' ) );
	$like     = '%' . $wpdb->esc_like( $search ) . '%';
	$columns  = array(
		'source'      => 'source_key',
		'hits'        => 'hits',
		'last_hit_at' => 'last_hit_at',
		'status_code' => 'status_code',
		'id'          => 'id',
	);
	$orderby  = $columns[ $args['orderby'] ?? 'id' ] ?? 'id';
	$per_page = max( 1, (int) ( $args['per_page'] ?? 50 ) );
	$offset   = ( max( 1, (int) ( $args['page'] ?? 1 ) ) - 1 ) * $per_page;
	$table    = table();

	$total = (int) $wpdb->get_var(
		$wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE ( %d < 0 OR enabled = %d ) AND ( %s = '' OR source LIKE %s OR target LIKE %s OR note LIKE %s )", $table, $enabled, $enabled, $search, $like, $like, $like )
	);
	$items = 'asc' === strtolower( (string) ( $args['order'] ?? '' ) )
		? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE ( %d < 0 OR enabled = %d ) AND ( %s = '' OR source LIKE %s OR target LIKE %s OR note LIKE %s ) ORDER BY %i ASC, id DESC LIMIT %d OFFSET %d", $table, $enabled, $enabled, $search, $like, $like, $like, $orderby, $per_page, $offset ), ARRAY_A )
		: $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE ( %d < 0 OR enabled = %d ) AND ( %s = '' OR source LIKE %s OR target LIKE %s OR note LIKE %s ) ORDER BY %i DESC, id DESC LIMIT %d OFFSET %d", $table, $enabled, $enabled, $search, $like, $like, $like, $orderby, $per_page, $offset ), ARRAY_A );
	return array(
		'items' => $items,
		'total' => $total,
	);
}

/** @return array{all: int, enabled: int, disabled: int} */
function count_rules(): array {
	global $wpdb;
	$enabled = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE enabled = %d', table(), 1 ) );
	$all     = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', table() ) );
	return array(
		'all'      => $all,
		'enabled'  => $enabled,
		'disabled' => $all - $enabled,
	);
}

/** @return list<array<string, string>> Every rule, oldest first, for export. */
function all_rules(): array {
	global $wpdb;
	return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id ASC', table() ), ARRAY_A );
}

/** The export columns: the import columns, then the counts, which an import ignores. */
const EXPORT_COLUMNS = array( 'source', 'target', 'code', 'query', 'type', 'enabled', 'note', 'hits', 'last_hit_at' );

/** @return list<list<string>> */
function export_rows(): array {
	return array_map(
		static fn( array $rule ): array => array(
			$rule['source'],
			$rule['target'],
			$rule['status_code'],
			$rule['query_mode'],
			$rule['match_type'],
			$rule['enabled'] ? 'yes' : 'no',
			$rule['note'],
			$rule['hits'],
			(string) $rule['last_hit_at'],
		),
		all_rules()
	);
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/** Reads a local file through the WordPress filesystem API. */
function read_file( string $path ): string {
	global $wp_filesystem;
	require_once ABSPATH . 'wp-admin/includes/file.php';
	WP_Filesystem();
	return $wp_filesystem ? (string) $wp_filesystem->get_contents( $path ) : '';
}

function write_file( string $path, string $contents ): bool {
	global $wp_filesystem;
	require_once ABSPATH . 'wp-admin/includes/file.php';
	WP_Filesystem();
	return $wp_filesystem && $wp_filesystem->put_contents( $path, $contents );
}

/** All rules as CSV, the same file the admin export downloads. */
function export_csv(): string {
	return to_csv( EXPORT_COLUMNS, export_rows() );
}

/**
 * Parses a CSV text and imports it, all rows or none.
 *
 * @return array{count: int, errors: list<string>, warnings: list<string>}
 */
function import_contents( string $contents ): array {
	$parsed = parse_csv( $contents );
	if ( $parsed['errors'] ) {
		return array(
			'count'    => 0,
			'errors'   => $parsed['errors'],
			'warnings' => array(),
		);
	}
	return import_rows( $parsed['rows'] );
}
