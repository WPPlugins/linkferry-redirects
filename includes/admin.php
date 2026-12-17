<?php
/**
 * The Tools, Redirects screen: the list of rules, the add and edit form, and import and export.
 * Every change goes through rules.php, which checks it and purges the caches.
 */

namespace CommerceConsulting\LinkFerry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const PAGE = 'linkferry-redirects';

/** The capability needed to manage rules. */
function capability(): string {
	/**
	 * The capability needed to see and change redirect rules.
	 *
	 * @param string $capability Default manage_options.
	 */
	return (string) apply_filters( 'linkferry_capability', 'manage_options' );
}

function page_url( array $args = array() ): string {
	return add_query_arg( array_merge( array( 'page' => PAGE ), $args ), admin_url( 'tools.php' ) );
}

/** @return array<int, string> */
function code_labels(): array {
	return array(
		301 => __( '301 Moved permanently', 'linkferry-redirects' ),
		302 => __( '302 Found (temporary)', 'linkferry-redirects' ),
		307 => __( '307 Temporary redirect', 'linkferry-redirects' ),
		410 => __( '410 Gone', 'linkferry-redirects' ),
	);
}

add_action(
	'admin_menu',
	static function () {
		$hook = add_management_page(
			__( 'Redirects', 'linkferry-redirects' ),
			__( 'Redirects', 'linkferry-redirects' ),
			capability(),
			PAGE,
			__NAMESPACE__ . '\render_page'
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, __NAMESPACE__ . '\handle_request' );
		}
	}
);

add_filter(
	'plugin_action_links_' . plugin_basename( LINKFERRY_DIR . 'linkferry-redirects.php' ),
	static function ( array $links ): array {
		array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( page_url() ), esc_html__( 'Redirects', 'linkferry-redirects' ) ) );
		return $links;
	}
);

/** Form state kept for this request when a save or an import is refused. */
function form_state( ?array $state = null ): array {
	static $current = array();
	if ( null !== $state ) {
		$current = $state;
	}
	return $current;
}

/**
 * @param list<array{0: string, 1: string}> $notices Type (success, warning, error) and text.
 */
function add_notices( array $notices ): void {
	$key = 'linkferry_notices_' . get_current_user_id();
	set_transient( $key, array_merge( ( get_transient( $key ) ?: array() ), $notices ), MINUTE_IN_SECONDS );
}

/** @param list<array{0: string, 1: string}> $extra Notices for this request only. */
function render_notices( array $extra = array() ): void {
	$key     = 'linkferry_notices_' . get_current_user_id();
	$notices = array_merge( ( get_transient( $key ) ?: array() ), $extra );
	delete_transient( $key );
	foreach ( $notices as [ $type, $text ] ) {
		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $type ), esc_html( $text ) );
	}
}

/** The success notice for a change, naming the caches that were cleared when the change purged any address. */
function changed_notice( string $text ): array {
	$caches = did_action( 'linkferry_purge_urls' ) ? active_caches() : array();
	if ( $caches ) {
		/* translators: %s: names of page cache plugins, such as "LiteSpeed Cache". */
		$text .= ' ' . sprintf( __( 'Cached copies of the old addresses were cleared from %s.', 'linkferry-redirects' ), implode( ', ', $caches ) );
	}
	return array( 'success', $text );
}

/** @param list<string> $warnings */
function warning_notices( array $warnings ): array {
	return array_map( static fn( string $text ): array => array( 'warning', $text ), $warnings );
}

/** Done and redirect back to the list. */
function back_to_list(): void {
	wp_safe_redirect( page_url() );
	exit;
}

/** Runs before the screen is drawn: saves, imports, exports, switches and deletes. */
function handle_request(): void {
	if ( ! current_user_can( capability() ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to manage redirects.', 'linkferry-redirects' ), 403 );
	}

	$post_action = isset( $_POST['linkferry_action'] ) ? sanitize_key( wp_unslash( $_POST['linkferry_action'] ) ) : '';
	if ( 'save' === $post_action ) {
		check_admin_referer( 'linkferry_save' );
		handle_save();
	} elseif ( 'import' === $post_action ) {
		check_admin_referer( 'linkferry_import' );
		handle_import();
	} elseif ( 'log_on' === $post_action || 'log_off' === $post_action ) {
		check_admin_referer( 'linkferry_log' );
		set_log_enabled( 'log_on' === $post_action );
		add_notices( array( array( 'success', 'log_on' === $post_action ? __( 'The 404 log is on.', 'linkferry-redirects' ) : __( 'The 404 log is off. Its entries are kept until you clear them or they expire.', 'linkferry-redirects' ) ) ) );
		wp_safe_redirect( page_url( array( 'view' => '404' ) ) );
		exit;
	} elseif ( 'log_clear' === $post_action ) {
		check_admin_referer( 'linkferry_log' );
		clear_404_log();
		add_notices( array( array( 'success', __( 'The 404 log is cleared.', 'linkferry-redirects' ) ) ) );
		wp_safe_redirect( page_url( array( 'view' => '404' ) ) );
		exit;
	}

	$do = isset( $_GET['linkferry_do'] ) ? sanitize_key( wp_unslash( $_GET['linkferry_do'] ) ) : '';
	$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
	if ( 'export' === $do ) {
		check_admin_referer( 'linkferry_export' );
		send_export();
	}
	if ( in_array( $do, array( 'enable', 'disable', 'delete' ), true ) && $id ) {
		check_admin_referer( 'linkferry_' . $do . '_' . $id );
		apply_to( $do, array( $id ) );
		back_to_list();
	}

	require_once LINKFERRY_DIR . 'includes/class-rules-table.php';
	$table  = new Rules_Table();
	$action = $table->current_action();
	if ( in_array( $action, array( 'enable', 'disable', 'delete' ), true ) ) {
		check_admin_referer( 'bulk-rules' );
		$ids = isset( $_GET['rule'] ) ? array_map( 'absint', (array) wp_unslash( $_GET['rule'] ) ) : array();
		if ( $ids ) {
			apply_to( $action, $ids );
		}
		back_to_list();
	}
}

/**
 * Switches or deletes rules and leaves a notice.
 *
 * @param list<int> $ids
 */
function apply_to( string $action, array $ids ): void {
	if ( 'delete' === $action ) {
		$count = delete_rules( $ids );
		/* translators: %d: number of rules. */
		add_notices( array( changed_notice( sprintf( _n( '%d rule deleted.', '%d rules deleted.', $count, 'linkferry-redirects' ), $count ) ) ) );
		return;
	}
	$result = set_enabled( $ids, 'enable' === $action );
	if ( $result['errors'] ) {
		add_notices( array_map( static fn( string $text ): array => array( 'error', $text ), $result['errors'] ) );
		return;
	}
	$count = $result['count'];
	$text  = 'enable' === $action
		/* translators: %d: number of rules. */
		? sprintf( _n( '%d rule enabled.', '%d rules enabled.', $count, 'linkferry-redirects' ), $count )
		/* translators: %d: number of rules. */
		: sprintf( _n( '%d rule disabled.', '%d rules disabled.', $count, 'linkferry-redirects' ), $count );
	add_notices( array( changed_notice( $text ) ) );
}

function handle_save(): void {
	// Nonce checked in handle_request(). The source keeps its percent escapes, which
	// sanitize_text_field() would strip; validate_rule() cleans it and every other field.
	// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	$id     = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
	$type   = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : 'exact';
	$source = isset( $_POST['source'] ) ? wp_unslash( $_POST['source'] ) : '';
	$input  = array(
		'type'    => $type,
		'source'  => 'regex' === $type ? trim( $source ) : sanitize_source( $source ),
		'target'  => isset( $_POST['target'] ) ? trim( wp_unslash( $_POST['target'] ) ) : '',
		'code'    => isset( $_POST['code'] ) ? absint( $_POST['code'] ) : 0,
		'query'   => isset( $_POST['query'] ) ? sanitize_key( wp_unslash( $_POST['query'] ) ) : '',
		'enabled' => ! empty( $_POST['enabled'] ),
		'note'    => isset( $_POST['note'] ) ? sanitize_text_field( wp_unslash( $_POST['note'] ) ) : '',
	);
	// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

	$result = save_rule( $input, $id );
	if ( $result['errors'] ) {
		form_state(
			array(
				'view'   => 'edit',
				'id'     => $id,
				'input'  => $input,
				'errors' => $result['errors'],
			)
		);
		return;
	}
	add_notices( array_merge( array( changed_notice( __( 'Rule saved.', 'linkferry-redirects' ) ) ), warning_notices( $result['warnings'] ) ) );
	back_to_list();
}

function handle_import(): void {
	$errors = array();
	// Nonce checked in handle_request(); the upload is read as text and parsed, never stored.
	// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	$file = isset( $_FILES['linkferry_csv'] ) && is_array( $_FILES['linkferry_csv'] ) ? $_FILES['linkferry_csv'] : array();
	// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	$tmp = (string) ( $file['tmp_name'] ?? '' );
	if ( UPLOAD_ERR_OK !== ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) || '' === $tmp || ! is_uploaded_file( $tmp ) ) {
		$errors[] = __( 'Choose a CSV file to import.', 'linkferry-redirects' );
	} elseif ( (int) ( $file['size'] ?? 0 ) > 2 * MB_IN_BYTES ) {
		$errors[] = __( 'The file is larger than 2 MB.', 'linkferry-redirects' );
	} else {
		$result = import_contents( read_file( $tmp ) );
		if ( ! $result['errors'] ) {
			/* translators: %d: number of rules. */
			$text = sprintf( _n( '%d rule imported.', '%d rules imported.', $result['count'], 'linkferry-redirects' ), $result['count'] );
			add_notices( array_merge( array( changed_notice( $text ) ), warning_notices( $result['warnings'] ) ) );
			back_to_list();
		}
		$errors = $result['errors'];
	}
	form_state(
		array(
			'view'   => 'import',
			'errors' => $errors,
		)
	);
}

function send_export(): void {
	nocache_headers();
	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="redirects-' . gmdate( 'Y-m-d' ) . '.csv"' );
	// CSV for download, built by to_csv(); spreadsheet formulas are escaped there.
	echo export_csv(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	exit;
}

function render_page(): void {
	$state = form_state();
	$view  = $state['view'] ?? ( isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	echo '<div class="wrap">';
	if ( 'edit' === $view ) {
		render_form( $state );
	} elseif ( 'import' === $view ) {
		render_import( $state );
	} elseif ( '404' === $view ) {
		render_log();
	} else {
		render_list();
	}
	echo '</div>';
}

function render_list(): void {
	require_once LINKFERRY_DIR . 'includes/class-rules-table.php';
	$table = new Rules_Table();
	$table->prepare_items();
	printf(
		'<h1 class="wp-heading-inline">%1$s</h1> <a href="%2$s" class="page-title-action">%3$s</a> <a href="%4$s" class="page-title-action">%5$s</a> <a href="%6$s" class="page-title-action">%7$s</a><hr class="wp-header-end">',
		esc_html__( 'Redirects', 'linkferry-redirects' ),
		esc_url( page_url( array( 'view' => 'edit' ) ) ),
		esc_html__( 'Add rule', 'linkferry-redirects' ),
		esc_url( page_url( array( 'view' => 'import' ) ) ),
		esc_html__( 'Import and export', 'linkferry-redirects' ),
		esc_url( page_url( array( 'view' => '404' ) ) ),
		esc_html__( '404 log', 'linkferry-redirects' )
	);
	render_notices();
	$table->views();
	echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( PAGE ) . '">';
	$table->search_box( __( 'Search rules', 'linkferry-redirects' ), 'linkferry-search' );
	$table->display();
	echo '</form>';
}

/** @param array<string, mixed> $state */
function render_form( array $state ): void {
	$id   = (int) ( $state['id'] ?? ( isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$rule = $id ? get_rule( $id ) : null;
	if ( $id && ! $rule ) {
		echo '<h1>' . esc_html__( 'Redirects', 'linkferry-redirects' ) . '</h1>';
		render_notices( array( array( 'error', __( 'That rule no longer exists.', 'linkferry-redirects' ) ) ) );
		return;
	}
	$prefill = ! $id && isset( $_GET['source'] ) ? sanitize_source( rawurldecode( sanitize_text_field( wp_unslash( $_GET['source'] ) ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$values  = $state['input'] ?? array(
		'type'    => $rule['match_type'] ?? 'exact',
		'source'  => $rule['source'] ?? $prefill,
		'target'  => $rule['target'] ?? '',
		'code'    => (int) ( $rule['status_code'] ?? 301 ),
		'query'   => $rule['query_mode'] ?? 'pass',
		'enabled' => $rule ? (bool) $rule['enabled'] : true,
		'note'    => $rule['note'] ?? '',
	);

	printf( '<h1>%s</h1>', esc_html( $id ? __( 'Edit rule', 'linkferry-redirects' ) : __( 'Add rule', 'linkferry-redirects' ) ) );
	render_notices( array_map( static fn( string $text ): array => array( 'error', $text ), $state['errors'] ?? array() ) );
	echo '<form method="post" action="' . esc_url( page_url( array( 'view' => 'edit' ) ) ) . '">';
	wp_nonce_field( 'linkferry_save' );
	echo '<input type="hidden" name="linkferry_action" value="save"><input type="hidden" name="id" value="' . esc_attr( (string) $id ) . '">';
	echo '<table class="form-table" role="presentation"><tbody>';

	echo '<tr><th scope="row"><label for="linkferry-match">' . esc_html__( 'Match', 'linkferry-redirects' ) . '</label></th><td><select name="type" id="linkferry-match">';
	$match_labels = array(
		'exact' => __( 'One address', 'linkferry-redirects' ),
		'regex' => __( 'A pattern (regular expression)', 'linkferry-redirects' ),
	);
	foreach ( $match_labels as $match => $label ) {
		printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $match ), selected( (string) ( $values['type'] ?? 'exact' ), $match, false ), esc_html( $label ) );
	}
	echo '</select><p class="description">' . esc_html__( 'A pattern starts with ^ and matches the path in lowercase, such as ^/old-blog/(.*). Use $1 to $9 in the new address for the parts in brackets. Addresses with a rule of their own are tried first, then patterns in the order they were added. A pattern always passes the visitor\'s query on.', 'linkferry-redirects' ) . '</p></td></tr>';

	printf(
		'<tr><th scope="row"><label for="linkferry-source">%1$s</label></th><td><input name="source" id="linkferry-source" type="text" class="large-text code" required value="%2$s" placeholder="/old-page/"><p class="description">%3$s</p></td></tr>',
		esc_html__( 'Old address', 'linkferry-redirects' ),
		esc_attr( (string) $values['source'] ),
		esc_html__( 'The path on this site, such as /old-page/. A full address works too; only its path and query are kept. Case and a trailing slash do not matter. For a pattern, the pattern itself.', 'linkferry-redirects' )
	);

	echo '<tr><th scope="row"><label for="linkferry-code">' . esc_html__( 'Type', 'linkferry-redirects' ) . '</label></th><td><select name="code" id="linkferry-code">';
	foreach ( code_labels() as $code => $label ) {
		printf( '<option value="%1$d"%2$s>%3$s</option>', (int) $code, selected( (int) $values['code'], $code, false ), esc_html( $label ) );
	}
	echo '</select><p class="description">' . esc_html__( '301 for a page that moved for good. 302 or 307 while the move is temporary. 410 for a page that is gone with no replacement.', 'linkferry-redirects' ) . '</p></td></tr>';

	printf(
		'<tr><th scope="row"><label for="linkferry-target">%1$s</label></th><td><input name="target" id="linkferry-target" type="text" class="large-text code" value="%2$s" placeholder="/new-page/"><p class="description">%3$s</p></td></tr>',
		esc_html__( 'New address', 'linkferry-redirects' ),
		esc_attr( (string) $values['target'] ),
		esc_html__( 'A path on this site, such as /new-page/, or a full address on any site. Leave empty for 410.', 'linkferry-redirects' )
	);

	echo '<tr><th scope="row">' . esc_html__( 'Query string', 'linkferry-redirects' ) . '</th><td><fieldset>';
	$modes = array(
		'pass'  => __( 'Match the path whatever the query, and pass the visitor\'s query on to the new address', 'linkferry-redirects' ),
		'exact' => __( 'Match only this exact query, such as /old/?id=5 (parameters in any order)', 'linkferry-redirects' ),
	);
	foreach ( $modes as $mode => $label ) {
		printf( '<label><input type="radio" name="query" value="%1$s"%2$s> %3$s</label><br>', esc_attr( $mode ), checked( $values['query'], $mode, false ), esc_html( $label ) );
	}
	echo '</fieldset></td></tr>';

	printf(
		'<tr><th scope="row">%1$s</th><td><label><input type="checkbox" name="enabled" value="1"%2$s> %3$s</label><p class="description">%4$s</p></td></tr>',
		esc_html__( 'Status', 'linkferry-redirects' ),
		checked( (bool) $values['enabled'], true, false ),
		esc_html__( 'Enabled', 'linkferry-redirects' ),
		esc_html__( 'A disabled rule is kept but never applied.', 'linkferry-redirects' )
	);
	printf(
		'<tr><th scope="row"><label for="linkferry-note">%1$s</label></th><td><input name="note" id="linkferry-note" type="text" class="large-text" maxlength="255" value="%2$s"><p class="description">%3$s</p></td></tr>',
		esc_html__( 'Note', 'linkferry-redirects' ),
		esc_attr( (string) $values['note'] ),
		esc_html__( 'For your own reference; visitors never see it.', 'linkferry-redirects' )
	);

	echo '</tbody></table>';
	submit_button( $id ? __( 'Update rule', 'linkferry-redirects' ) : __( 'Add rule', 'linkferry-redirects' ) );
	echo '</form><p><a href="' . esc_url( page_url() ) . '">' . esc_html__( 'Back to the list', 'linkferry-redirects' ) . '</a></p>';
}

/** @param array<string, mixed> $state */
function render_import( array $state ): void {
	echo '<h1>' . esc_html__( 'Import and export', 'linkferry-redirects' ) . '</h1>';
	render_notices( array_map( static fn( string $text ): array => array( 'error', $text ), $state['errors'] ?? array() ) );

	echo '<h2>' . esc_html__( 'Import', 'linkferry-redirects' ) . '</h2>';
	echo '<p>' . esc_html__( 'A CSV file whose first row names the columns: source, target, code, query, type, enabled and note. Only source is required; code defaults to 301, query to pass, type to exact (use regex for a pattern, which is never guessed from the source) and enabled to yes. Commas or semicolons both work.', 'linkferry-redirects' ) . '</p>';
	echo '<p>' . esc_html__( 'Every row is checked first. If any row has a problem, nothing is imported and each problem is listed with its line.', 'linkferry-redirects' ) . '</p>';
	echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( page_url( array( 'view' => 'import' ) ) ) . '">';
	wp_nonce_field( 'linkferry_import' );
	echo '<input type="hidden" name="linkferry_action" value="import"><p><input type="file" name="linkferry_csv" accept=".csv,text/csv" required></p>';
	submit_button( __( 'Import rules', 'linkferry-redirects' ), 'primary', 'submit', false );
	echo '</form>';

	echo '<h2>' . esc_html__( 'Export', 'linkferry-redirects' ) . '</h2>';
	echo '<p>' . esc_html__( 'All rules as a CSV file in the same columns, plus their hits and last hit time, which an import ignores.', 'linkferry-redirects' ) . '</p>';
	printf(
		'<p><a class="button" href="%1$s">%2$s</a></p>',
		esc_url( wp_nonce_url( page_url( array( 'linkferry_do' => 'export' ) ), 'linkferry_export' ) ),
		esc_html__( 'Download CSV', 'linkferry-redirects' )
	);
	echo '<p><a href="' . esc_url( page_url() ) . '">' . esc_html__( 'Back to the list', 'linkferry-redirects' ) . '</a></p>';
}

function render_log(): void {
	echo '<h1>' . esc_html__( '404 log', 'linkferry-redirects' ) . '</h1>';
	render_notices();
	$on = log_enabled();
	echo '<p>' . esc_html(
		sprintf(
			/* translators: 1: the most addresses kept, 2: days after which an address that was not asked for again is removed. */
			__( 'Addresses visitors asked for that do not exist, with how often and when last. Nothing about the visitor is stored. At most %1$d addresses are kept, and one that is not asked for again within %2$d days is removed. Visitors who are logged in are not counted, and neither are pages that a cache or the server answers without WordPress.', 'linkferry-redirects' ),
			LOG_CAP,
			LOG_DAYS
		)
	) . '</p>';

	echo '<form method="post" action="' . esc_url( page_url( array( 'view' => '404' ) ) ) . '">';
	wp_nonce_field( 'linkferry_log' );
	echo '<p><strong>' . esc_html( $on ? __( 'The log is on.', 'linkferry-redirects' ) : __( 'The log is off.', 'linkferry-redirects' ) ) . '</strong> ';
	printf(
		'<button type="submit" name="linkferry_action" value="%1$s" class="button">%2$s</button> ',
		esc_attr( $on ? 'log_off' : 'log_on' ),
		esc_html( $on ? __( 'Switch off', 'linkferry-redirects' ) : __( 'Switch on', 'linkferry-redirects' ) )
	);
	printf(
		'<button type="submit" name="linkferry_action" value="log_clear" class="button">%s</button></p></form>',
		esc_html__( 'Clear the log', 'linkferry-redirects' )
	);

	$log = get_404_rows();
	if ( ! $log['items'] ) {
		echo '<p>' . esc_html__( 'No missing addresses recorded yet.', 'linkferry-redirects' ) . '</p>';
	} else {
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Address', 'linkferry-redirects' ) . '</th><th>' . esc_html__( 'Requests', 'linkferry-redirects' ) . '</th><th>' . esc_html__( 'Last asked for', 'linkferry-redirects' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $log['items'] as $row ) {
			printf(
				'<tr><td><code>%1$s</code></td><td>%2$s</td><td>%3$s</td><td><a href="%4$s">%5$s</a></td></tr>',
				esc_html( $row['path'] ),
				esc_html( number_format_i18n( (int) $row['hits'] ) ),
				esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( $row['last_seen'] . ' UTC' ) ) ),
				esc_url(
					page_url(
						array(
							'view'   => 'edit',
							'source' => rawurlencode( $row['path'] ),
						)
					)
				),
				esc_html__( 'Create a redirect', 'linkferry-redirects' )
			);
		}
		echo '</tbody></table>';
		if ( $log['total'] > count( $log['items'] ) ) {
			/* translators: 1: number shown, 2: number recorded. */
			echo '<p>' . esc_html( sprintf( __( 'Showing the %1$d most requested of %2$d.', 'linkferry-redirects' ), count( $log['items'] ), $log['total'] ) ) . '</p>';
		}
	}
	echo '<p><a href="' . esc_url( page_url() ) . '">' . esc_html__( 'Back to the list', 'linkferry-redirects' ) . '</a></p>';
}
