<?php
/**
 * CSV in and out. Columns are found by the header row, in any order; nothing is guessed from the
 * content of a cell. A small parser of its own, so a file never has to be opened as a stream.
 *
 * Pure functions: no WordPress, no database.
 */

namespace CommerceConsulting\LinkFerry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const CSV_COLUMNS = array( 'source', 'target', 'code', 'query', 'type', 'enabled', 'note' );

/**
 * The rows of a CSV file, each with its line number and the known columns by name.
 *
 * @return array{rows: list<array{line: int, fields: array<string, string>}>, errors: list<string>}
 */
function parse_csv( string $contents ): array {
	$contents = str_replace( array( "\r\n", "\r" ), "\n", (string) preg_replace( '/^\xEF\xBB\xBF/', '', $contents ) );
	if ( '' === trim( $contents ) ) {
		return array(
			'rows'   => array(),
			'errors' => array( __( 'The file is empty.', 'linkferry-redirects' ) ),
		);
	}

	$first     = strtok( ltrim( $contents, "\n" ), "\n" );
	$delimiter = substr_count( (string) $first, ';' ) > substr_count( (string) $first, ',' ) ? ';' : ',';
	$records   = array_values(
		array_filter(
			csv_records( $contents, $delimiter ),
			static fn( array $record ): bool => '' !== trim( implode( '', $record[1] ) )
		)
	);

	$header  = array_map( static fn( string $name ): string => strtolower( trim( $name ) ), $records[0][1] );
	$columns = array_intersect( $header, CSV_COLUMNS );
	if ( ! in_array( 'source', $columns, true ) ) {
		return array(
			'rows'   => array(),
			'errors' => array( __( 'The first row must name the columns, including source.', 'linkferry-redirects' ) ),
		);
	}

	$rows = array();
	foreach ( array_slice( $records, 1 ) as [ $line, $cells ] ) {
		$fields = array();
		foreach ( $columns as $index => $name ) {
			$fields[ $name ] = trim( $cells[ $index ] ?? '' );
		}
		$rows[] = array(
			'line'   => $line,
			'fields' => $fields,
		);
	}
	return array(
		'rows'   => $rows,
		'errors' => array(),
	);
}

/**
 * Records of a CSV text with "\n" line ends, each with the line it starts on. Quoted cells may hold
 * the delimiter, line breaks and doubled quotes.
 *
 * @return list<array{0: int, 1: list<string>}>
 */
function csv_records( string $text, string $delimiter ): array {
	$records = array();
	$cells   = array();
	$cell    = '';
	$quoted  = false;
	$line    = 1;
	$start   = 1;
	$length  = strlen( $text );
	for ( $i = 0; $i < $length; $i++ ) {
		$char = $text[ $i ];
		if ( $quoted ) {
			if ( '"' === $char ) {
				if ( '"' === ( $text[ $i + 1 ] ?? '' ) ) {
					$cell .= '"';
					++$i;
				} else {
					$quoted = false;
				}
			} else {
				$line += "\n" === $char ? 1 : 0;
				$cell .= $char;
			}
		} elseif ( '"' === $char ) {
			$quoted = true;
		} elseif ( $delimiter === $char ) {
			$cells[] = $cell;
			$cell    = '';
		} elseif ( "\n" === $char ) {
			$cells[]   = $cell;
			$records[] = array( $start, $cells );
			$cells     = array();
			$cell      = '';
			$start     = ++$line;
		} else {
			$cell .= $char;
		}
	}
	if ( '' !== $cell || $cells ) {
		$cells[]   = $cell;
		$records[] = array( $start, $cells );
	}
	return $records;
}

/** A cell that a spreadsheet would run as a formula, made inert with a leading apostrophe. */
function csv_cell( string $value ): string {
	return '' !== $value && str_contains( "=+-@\t\r", $value[0] ) ? "'" . $value : $value;
}

/**
 * A CSV text with a header row; cells are escaped for spreadsheets and quoted where needed.
 *
 * @param list<string>       $columns
 * @param list<list<string>> $rows
 */
function to_csv( array $columns, array $rows ): string {
	$quote = static fn( string $value ): string => preg_match( '/[",\n\r;]/', $value ) ? '"' . str_replace( '"', '""', $value ) . '"' : $value;
	$lines = array( implode( ',', array_map( $quote, $columns ) ) );
	foreach ( $rows as $row ) {
		$lines[] = implode( ',', array_map( static fn( $cell ): string => $quote( csv_cell( (string) $cell ) ), $row ) );
	}
	return implode( "\n", $lines ) . "\n";
}
