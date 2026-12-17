<?php
/**
 * WP-CLI: wp linkferry list, import, export, enable, disable and delete. Each goes through the same
 * functions as the Tools, Redirects screen, so loop checks and cache purges run the same way.
 */

namespace CommerceConsulting\LinkFerry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages LinkFerry redirect rules.
 */
class CLI {

	/**
	 * Lists the redirect rules.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @subcommand list
	 */
	public function list_( array $args, array $assoc ): void {
		$rows = array_map(
			static fn( array $rule ): array => array(
				'id'       => $rule['id'],
				'source'   => $rule['source'],
				'target'   => $rule['target'],
				'code'     => $rule['status_code'],
				'query'    => $rule['query_mode'],
				'type'     => $rule['match_type'],
				'enabled'  => $rule['enabled'] ? 'yes' : 'no',
				'hits'     => $rule['hits'],
				'last_hit' => (string) $rule['last_hit_at'],
			),
			all_rules()
		);
		\WP_CLI\Utils\format_items( $assoc['format'] ?? 'table', $rows, array( 'id', 'source', 'target', 'code', 'query', 'type', 'enabled', 'hits', 'last_hit' ) );
	}

	/**
	 * Imports rules from a CSV file: all rows, or none if any row has a problem.
	 *
	 * The first row names the columns: source, target, code, query, type, enabled, note. Only source is
	 * required. LiteSpeed Cache sends purges with the next web request, so open one page on the
	 * site before checking an imported address.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Path to the CSV file.
	 */
	public function import( array $args ): void {
		$file = $args[0];
		if ( ! is_readable( $file ) ) {
			\WP_CLI::error( "Cannot read {$file}." );
		}
		$result = import_contents( read_file( $file ) );
		foreach ( $result['errors'] as $error ) {
			\WP_CLI::warning( $error );
		}
		if ( $result['errors'] ) {
			\WP_CLI::error( 'Nothing was imported.' );
		}
		foreach ( $result['warnings'] as $warning ) {
			\WP_CLI::log( $warning );
		}
		\WP_CLI::success( sprintf( 'Imported %d rules.', $result['count'] ) );
	}

	/**
	 * Exports all rules as CSV, the same columns as the export on the Tools, Redirects screen.
	 *
	 * ## OPTIONS
	 *
	 * [<file>]
	 * : Path to write the CSV to. Without it, the CSV is printed.
	 */
	public function export( array $args ): void {
		$csv = export_csv();
		if ( ! isset( $args[0] ) ) {
			\WP_CLI::line( rtrim( $csv, "\n" ) );
			return;
		}
		if ( ! write_file( $args[0], $csv ) ) {
			\WP_CLI::error( "Cannot write {$args[0]}." );
		}
		\WP_CLI::success( sprintf( 'Exported %d rules to %s.', count( export_rows() ), $args[0] ) );
	}

	/**
	 * Switches rules on. Refused as a whole if it would send visitors round in a circle.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : IDs of the rules, as shown by wp linkferry list.
	 */
	public function enable( array $args ): void {
		$this->switch_rules( $args, true );
	}

	/**
	 * Switches rules off.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : IDs of the rules, as shown by wp linkferry list.
	 */
	public function disable( array $args ): void {
		$this->switch_rules( $args, false );
	}

	/**
	 * Deletes rules.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : IDs of the rules, as shown by wp linkferry list.
	 */
	public function delete( array $args ): void {
		$ids = $this->existing_ids( $args );
		\WP_CLI::success( sprintf( 'Deleted %d rules.', delete_rules( $ids ) ) );
	}

	private function switch_rules( array $args, bool $enabled ): void {
		$result = set_enabled( $this->existing_ids( $args ), $enabled );
		if ( $result['errors'] ) {
			\WP_CLI::error( implode( ' ', $result['errors'] ) . ' Nothing was changed.' );
		}
		\WP_CLI::success( sprintf( $enabled ? 'Enabled %d rules.' : 'Disabled %d rules.', $result['count'] ) );
	}

	/**
	 * The IDs that name existing rules. Stops on an ID that is not a number or names no rule, so a
	 * typo never half-applies a batch.
	 *
	 * @return list<int>
	 */
	private function existing_ids( array $args ): array {
		$parsed = parse_ids( $args );
		if ( $parsed['invalid'] ) {
			\WP_CLI::error( 'Not a rule ID: ' . implode( ', ', $parsed['invalid'] ) . '.' );
		}
		$found   = array_map( 'intval', array_column( get_rules( $parsed['ids'] ), 'id' ) );
		$missing = array_diff( $parsed['ids'], $found );
		if ( $missing ) {
			\WP_CLI::error( 'No rule with ID ' . implode( ', ', $missing ) . '. Nothing was changed.' );
		}
		return $parsed['ids'];
	}
}

\WP_CLI::add_command( 'linkferry', __NAMESPACE__ . '\CLI' );
