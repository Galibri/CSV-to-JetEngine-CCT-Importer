<?php
/**
 * Plugin Name: CSV to JetEngine CCT Importer
 * Description: Safely import CSV files into JetEngine Custom Content Types (CCT).
 * Version: 2.0.0
 * Author: Asadullah Al Galib
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class CSV_CCT_Importer {
 
	// Columns that should never be mapped to from CSV
	private const PROTECTED_COLUMNS = [ 'id', '_ID', 'cct_id', 'cct_status', 'cct_created', 'cct_modified', 'cct_author_id' ];
 
	// Max rows to show in the preview table
	private const PREVIEW_ROWS = 5;
 
	public function __construct() {
		add_shortcode( 'import_cct_csv', [ $this, 'render_import_ui' ] );
		add_action( 'admin_menu', [ $this, 'add_admin_page' ] );
	}
 
	// -------------------------------------------------------------------------
	// Admin page
	// -------------------------------------------------------------------------
 
	public function add_admin_page() {
		add_menu_page(
			'CSV to JetEngine CCT Importer',
			'CCT Importer',
			'manage_options',
			'csv-cct-import',
			[ $this, 'admin_page_html' ],
			'dashicons-database-import',
			80
		);
	}
 
	public function admin_page_html() {
		echo '<div class="wrap" style="max-width:860px">';
		echo '<h1>CSV to JetEngine CCT Importer</h1>';
		echo $this->import_ui_html();
		echo '</div>';
	}
 
	public function render_import_ui() {
		return '<div class="csv-import-wrap" style="max-width:760px">' . $this->import_ui_html() . '</div>';
	}
 
	// -------------------------------------------------------------------------
	// Main UI dispatcher
	// -------------------------------------------------------------------------
 
	private function import_ui_html() {
		ob_start();
 
		$step = isset( $_POST['step'] ) ? sanitize_key( $_POST['step'] ) : 'upload_and_select';
 
		switch ( $step ) {
 
			case 'upload_and_select':
				// Either show the initial form, or process file upload and move
				// to column mapping
				if ( ! empty( $_FILES['csv_file']['tmp_name'] ) && ! empty( $_POST['selected_table'] ) ) {
					$this->handle_upload_and_show_mapping();
				} else {
					$this->render_step1_form();
				}
				break;
 
			case 'map_columns':
				// Validate nonce + inputs, then render preview
				$this->handle_mapping_and_show_preview();
				break;
 
			case 'confirm_import':
				// Validate nonce + inputs, then do the actual import
				$this->handle_confirmed_import();
				break;
 
			default:
				$this->render_step1_form();
		}
 
		return ob_get_clean();
	}
 
	// -------------------------------------------------------------------------
	// Step 1 – Upload form
	// -------------------------------------------------------------------------
 
	private function render_step1_form() {
		$cct_tables = $this->get_cct_tables();
 
		if ( empty( $cct_tables ) ) {
			echo '<div class="notice notice-warning"><p>No JetEngine CCT tables found in your database.</p></div>';
			return;
		}
 
		global $wpdb;
		echo '<form method="post" enctype="multipart/form-data">';
		wp_nonce_field( 'cct_upload_step', 'cct_nonce' );
		echo '<input type="hidden" name="step" value="upload_and_select">';
 
		echo '<h3>Step 1: Upload CSV &amp; Select CCT Table</h3>';
 
		echo '<p style="background:#f0f6fc;border-left:4px solid #2271b1;padding:10px 14px;margin-bottom:1.5em">';
		echo '<strong>Tip:</strong> The first row of your CSV should contain column headers that match your CCT field names. You will be able to map them manually in the next step.';
		echo '</p>';
 
		echo '<table class="form-table"><tbody>';
 
		echo '<tr><th scope="row"><label for="selected_table">CCT Table</label></th><td>';
		echo '<select id="selected_table" name="selected_table" required style="min-width:260px">';
		echo '<option value="">— Choose a CCT —</option>';
		foreach ( $cct_tables as $table ) {
			$slug = str_replace( $wpdb->prefix . 'jet_cct_', '', $table );
			echo '<option value="' . esc_attr( $table ) . '">' . esc_html( $slug ) . '</option>';
		}
		echo '</select>';
		echo '<p class="description">Only JetEngine CCT tables are listed.</p>';
		echo '</td></tr>';
 
		echo '<tr><th scope="row"><label for="csv_file">CSV File</label></th><td>';
		echo '<input type="file" id="csv_file" name="csv_file" accept=".csv,text/csv" required />';
		echo '<p class="description">UTF-8 encoded CSV. Max size: ' . esc_html( ini_get( 'upload_max_filesize' ) ) . '</p>';
		echo '</td></tr>';
 
		echo '<tr><th scope="row">CSV Delimiter</th><td>';
		echo '<label><input type="radio" name="delimiter" value="," checked /> Comma <code>,</code></label>&nbsp;&nbsp;';
		echo '<label><input type="radio" name="delimiter" value=";" /> Semicolon <code>;</code></label>&nbsp;&nbsp;';
		echo '<label><input type="radio" name="delimiter" value="&#9;" /> Tab</label>';
		echo '</td></tr>';
 
		echo '<tr><th scope="row">Headers</th><td>';
		echo '<label><input type="checkbox" name="has_header" value="yes" checked /> First row contains column headers</label>';
		echo '</td></tr>';
 
		echo '</tbody></table>';
 
		echo '<p class="submit"><button type="submit" class="button button-primary">Continue →</button></p>';
		echo '</form>';
	}
 
	// -------------------------------------------------------------------------
	// Step 1 → 2: Process upload, show column mapping form
	// -------------------------------------------------------------------------
 
	private function handle_upload_and_show_mapping() {
 
		// Verify nonce
		if ( ! isset( $_POST['cct_nonce'] ) || ! wp_verify_nonce( $_POST['cct_nonce'], 'cct_upload_step' ) ) {
			$this->render_error( 'Security check failed. Please try again.' );
			return;
		}
 
		// Validate & whitelist the selected table
		$selected_table = sanitize_text_field( $_POST['selected_table'] );
		if ( ! $this->is_valid_cct_table( $selected_table ) ) {
			$this->render_error( 'Invalid table selected. Please choose a valid CCT table.' );
			return;
		}
 
		$has_header = isset( $_POST['has_header'] ) && $_POST['has_header'] === 'yes';
		$delimiter  = $this->sanitize_delimiter( $_POST['delimiter'] ?? ',' );
 
		// Move uploaded file to WP uploads
		$upload = wp_handle_upload( $_FILES['csv_file'], [ 'test_form' => false, 'mimes' => [ 'csv' => 'text/csv', 'txt' => 'text/plain' ] ] );
 
		if ( isset( $upload['error'] ) || ! isset( $upload['file'] ) ) {
			$this->render_error( 'File upload failed: ' . ( $upload['error'] ?? 'unknown error' ) );
			return;
		}
 
		$file_path = $upload['file'];
		$handle    = fopen( $file_path, 'r' );
 
		if ( ! $handle ) {
			$this->render_error( 'Could not open the uploaded file.' );
			return;
		}
 
		$headers = fgetcsv( $handle, 0, $delimiter );
		fclose( $handle );
 
		if ( empty( $headers ) ) {
			unlink( $file_path );
			$this->render_error( 'The CSV file appears to be empty or unreadable.' );
			return;
		}
 
		// Store file path in a transient tied to the current user so it is
		// never exposed in a form field
		$transient_key = $this->get_transient_key();
		set_transient( $transient_key, [
			'file_path'      => $file_path,
			'selected_table' => $selected_table,
			'has_header'     => $has_header,
			'delimiter'      => $delimiter,
			'headers'        => $headers,
		], 30 * MINUTE_IN_SECONDS );
 
		$this->render_step2_mapping_form( $headers, $selected_table, $has_header );
	}
 
	// -------------------------------------------------------------------------
	// Step 2 – Column mapping form
	// -------------------------------------------------------------------------
 
	private function render_step2_mapping_form( $headers, $selected_table, $has_header ) {
		global $wpdb;
 
		$columns     = $wpdb->get_results( "SHOW COLUMNS FROM `$selected_table`", ARRAY_A );
		$db_fields   = array_column( $columns, 'Field' );
		$safe_fields = array_filter( $db_fields, fn( $f ) => ! in_array( $f, self::PROTECTED_COLUMNS, true ) );
 
		echo '<h3>Step 2: Map CSV Columns to CCT Fields</h3>';
		echo '<p>Match each CSV column to the corresponding CCT field. Choose <em>Skip</em> to ignore a column.</p>';
 
		echo '<form method="post">';
		wp_nonce_field( 'cct_map_step', 'cct_nonce' );
		echo '<input type="hidden" name="step" value="map_columns">';
 
		echo '<table class="widefat striped" style="margin-bottom:1.5em">';
		echo '<thead><tr><th>CSV Column</th><th>Map to CCT Field</th></tr></thead><tbody>';
 
		foreach ( $headers as $i => $header ) {
			$label = $has_header ? esc_html( $header ) : 'Column ' . ( $i + 1 );
			echo '<tr>';
			echo '<td><strong>' . $label . '</strong></td>';
			echo '<td><select name="column_map[' . (int) $i . ']" style="min-width:200px">';
			echo '<option value="">— Skip —</option>';
 
			foreach ( $safe_fields as $field ) {
				// Auto-select when header name matches field name (case-insensitive)
				$auto = $has_header && strtolower( trim( $header ) ) === strtolower( $field );
				echo '<option value="' . esc_attr( $field ) . '"' . ( $auto ? ' selected' : '' ) . '>'
				     . esc_html( ucwords( str_replace( '_', ' ', $field ) ) )
				     . ' (' . esc_html( $field ) . ')'
				     . '</option>';
			}
 
			echo '</select></td>';
			echo '</tr>';
		}
 
		echo '</tbody></table>';
 
		echo '<p class="submit"><button type="submit" class="button button-primary">Preview Import →</button></p>';
		echo '</form>';
	}
 
	// -------------------------------------------------------------------------
	// Step 2 → 3: Validate mapping, show preview
	// -------------------------------------------------------------------------
 
	private function handle_mapping_and_show_preview() {
 
		if ( ! isset( $_POST['cct_nonce'] ) || ! wp_verify_nonce( $_POST['cct_nonce'], 'cct_map_step' ) ) {
			$this->render_error( 'Security check failed. Please try again.' );
			return;
		}
 
		$state = $this->get_transient_state();
		if ( ! $state ) {
			$this->render_error( 'Session expired or file not found. Please start over.' );
			$this->render_step1_form();
			return;
		}
 
		$column_map = $this->sanitize_column_map( $_POST['column_map'] ?? [], $state['selected_table'] );
 
		if ( empty( array_filter( $column_map ) ) ) {
			$this->render_error( 'Please map at least one column before continuing.' );
			$this->render_step2_mapping_form( $state['headers'], $state['selected_table'], $state['has_header'] );
			return;
		}
 
		// Update transient with the validated column map
		$state['column_map'] = $column_map;
		set_transient( $this->get_transient_key(), $state, 30 * MINUTE_IN_SECONDS );
 
		$this->render_step3_preview( $state );
	}
 
	// -------------------------------------------------------------------------
	// Step 3 – Preview screen
	// -------------------------------------------------------------------------
 
	private function render_step3_preview( $state ) {
		global $wpdb;
 
		$file_path   = $state['file_path'];
		$column_map  = $state['column_map'];
		$has_header  = $state['has_header'];
		$delimiter   = $state['delimiter'];
		$table       = $state['selected_table'];
 
		$handle = fopen( $file_path, 'r' );
		if ( ! $handle ) {
			$this->render_error( 'Could not open the uploaded file for preview.' );
			return;
		}
 
		if ( $has_header ) fgetcsv( $handle, 0, $delimiter ); // skip header row
 
		// Collect up to PREVIEW_ROWS rows + count total
		$preview_rows = [];
		$total        = 0;
 
		while ( ( $row = fgetcsv( $handle, 0, $delimiter ) ) !== false ) {
			$total++;
			if ( count( $preview_rows ) < self::PREVIEW_ROWS ) {
				$mapped = [];
				foreach ( $column_map as $csv_index => $db_field ) {
					if ( $db_field ) {
						$mapped[ $db_field ] = $row[ $csv_index ] ?? '';
					}
				}
				$preview_rows[] = $mapped;
			}
		}
		fclose( $handle );
 
		if ( $total === 0 ) {
			$this->render_error( 'No data rows found in the CSV file (excluding header).' );
			return;
		}
 
		global $wpdb;
		$slug = str_replace( $wpdb->prefix . 'jet_cct_', '', $table );
 
		echo '<h3>Step 3: Preview &amp; Confirm Import</h3>';
 
		echo '<div style="background:#f0f6fc;border-left:4px solid #2271b1;padding:10px 14px;margin-bottom:1.5em">';
		echo '<strong>Importing into CCT:</strong> <code>' . esc_html( $slug ) . '</code> &nbsp;|&nbsp; ';
		echo '<strong>Total rows to import:</strong> ' . number_format( $total );
		if ( $total > self::PREVIEW_ROWS ) {
			echo ' <em>(showing first ' . self::PREVIEW_ROWS . ' below)</em>';
		}
		echo '</div>';
 
		// Preview table
		$fields = array_values( array_filter( $column_map ) );
		echo '<div style="overflow-x:auto">';
		echo '<table class="widefat striped" style="margin-bottom:1.5em;font-size:13px">';
		echo '<thead><tr>';
		foreach ( $fields as $f ) {
			echo '<th>' . esc_html( ucwords( str_replace( '_', ' ', $f ) ) ) . '</th>';
		}
		echo '<th>cct_status</th>';
		echo '</tr></thead><tbody>';
 
		foreach ( $preview_rows as $row ) {
			echo '<tr>';
			foreach ( $fields as $f ) {
				echo '<td>' . esc_html( mb_strimwidth( $row[ $f ] ?? '', 0, 80, '…' ) ) . '</td>';
			}
			echo '<td><span style="color:#0a6b0a">publish</span></td>';
			echo '</tr>';
		}
 
		echo '</tbody></table>';
		echo '</div>';
 
		if ( $total > self::PREVIEW_ROWS ) {
			echo '<p style="color:#666;font-size:13px">… and ' . number_format( $total - self::PREVIEW_ROWS ) . ' more rows.</p>';
		}
 
		// Confirm form
		echo '<form method="post">';
		wp_nonce_field( 'cct_confirm_import', 'cct_nonce' );
		echo '<input type="hidden" name="step" value="confirm_import">';
 
		echo '<p>';
		echo '<button type="submit" class="button button-primary" style="margin-right:8px">✅ Confirm &amp; Import ' . number_format( $total ) . ' Records</button>';
		echo '<a href="' . esc_url( remove_query_arg( 'step' ) ) . '" class="button">← Start Over</a>';
		echo '</p>';
		echo '</form>';
	}
 
	// -------------------------------------------------------------------------
	// Step 4 – Perform the actual import
	// -------------------------------------------------------------------------
 
	private function handle_confirmed_import() {
		global $wpdb;
 
		if ( ! isset( $_POST['cct_nonce'] ) || ! wp_verify_nonce( $_POST['cct_nonce'], 'cct_confirm_import' ) ) {
			$this->render_error( 'Security check failed. Please try again.' );
			return;
		}
 
		$state = $this->get_transient_state();
		if ( ! $state ) {
			$this->render_error( 'Session expired or file not found. Please start over.' );
			$this->render_step1_form();
			return;
		}
 
		$file_path      = $state['file_path'];
		$column_map     = $state['column_map'];
		$selected_table = $state['selected_table'];
		$has_header     = $state['has_header'];
		$delimiter      = $state['delimiter'];
 
		// Final guard: re-validate table is a real CCT table
		if ( ! $this->is_valid_cct_table( $selected_table ) ) {
			$this->render_error( 'Invalid target table. Import aborted.' );
			return;
		}
 
		if ( ! file_exists( $file_path ) ) {
			$this->render_error( 'The uploaded file could not be found. Please start over.' );
			$this->render_step1_form();
			return;
		}
 
		$handle = fopen( $file_path, 'r' );
		if ( ! $handle ) {
			$this->render_error( 'Could not open the file for reading.' );
			return;
		}
 
		if ( $has_header ) fgetcsv( $handle, 0, $delimiter );
 
		$imported = 0;
		$failed   = 0;
		$now      = current_time( 'mysql' );
 
		while ( ( $row = fgetcsv( $handle, 0, $delimiter ) ) !== false ) {
			$data = [
				'cct_status'   => 'publish',   // Required by JetEngine to appear in queries
				'cct_created'  => $now,         // Actual JetEngine CCT column name
				'cct_modified' => $now,         // Actual JetEngine CCT column name
			];
 
			foreach ( $column_map as $csv_index => $db_field ) {
				if ( $db_field && isset( $row[ $csv_index ] ) ) {
					$data[ $db_field ] = sanitize_text_field( $row[ $csv_index ] );
				}
			}
 
			$result = $wpdb->insert( $selected_table, $data );
 
			if ( $result === false ) {
				$failed++;
			} else {
				$imported++;
			}
		}
 
		fclose( $handle );
		unlink( $file_path );
		delete_transient( $this->get_transient_key() );
 
		// Results
		global $wpdb;
		$slug = str_replace( $wpdb->prefix . 'jet_cct_', '', $selected_table );
 
		echo '<div class="notice notice-success" style="padding:14px 18px">';
		echo '<h3 style="margin-top:0">✅ Import Complete</h3>';
		echo '<p><strong>' . number_format( $imported ) . ' records</strong> successfully imported into CCT: <code>' . esc_html( $slug ) . '</code>.</p>';
		if ( $failed > 0 ) {
			echo '<p style="color:#b32d2e">⚠️ ' . number_format( $failed ) . ' rows could not be inserted (check DB error log for details).</p>';
		}
		echo '</div>';
 
		echo '<p><a href="' . esc_url( remove_query_arg( 'step' ) ) . '" class="button">← Import Another File</a></p>';
	}
 
	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------
 
	/**
	 * Get all tables that are confirmed JetEngine CCT tables.
	 * Cross-checks SHOW TABLES against registered CCT slugs when JetEngine is active.
	 */
	private function get_cct_tables() {
		global $wpdb;
 
		$all_tables = $wpdb->get_col( 'SHOW TABLES' );
		$prefix     = $wpdb->prefix . 'jet_cct_';
 
		$cct_tables = array_values( array_filter( $all_tables, fn( $t ) => str_starts_with( $t, $prefix ) ) );
 
		// If JetEngine is active, further restrict to registered CCT slugs
		if ( function_exists( 'jet_engine' ) && isset( jet_engine()->cct ) ) {
			$registered = [];
			foreach ( jet_engine()->cct->get_items() as $item ) {
				$slug         = $item['slug'] ?? '';
				$registered[] = $prefix . $slug;
			}
			if ( ! empty( $registered ) ) {
				$cct_tables = array_intersect( $cct_tables, $registered );
			}
		}
 
		return array_values( $cct_tables );
	}
 
	/**
	 * Confirm a given table name is a valid CCT table (whitelist check).
	 */
	private function is_valid_cct_table( $table ) {
		return in_array( $table, $this->get_cct_tables(), true );
	}
 
	/**
	 * Sanitize and whitelist a column_map array against the actual DB columns
	 * of the target table so arbitrary field names can never be injected.
	 */
	private function sanitize_column_map( $raw_map, $table ) {
		global $wpdb;
 
		$columns     = $wpdb->get_results( "SHOW COLUMNS FROM `$table`", ARRAY_A );
		$valid_fields = array_column( $columns, 'Field' );
		// Remove protected columns from the allowed set
		$valid_fields = array_diff( $valid_fields, self::PROTECTED_COLUMNS );
 
		$safe = [];
		foreach ( $raw_map as $index => $field ) {
			$index = (int) $index;
			$field = sanitize_key( $field );
			$safe[ $index ] = in_array( $field, $valid_fields, true ) ? $field : '';
		}
 
		return $safe;
	}
 
	/**
	 * Allow only known safe delimiters.
	 */
	private function sanitize_delimiter( $raw ) {
		return in_array( $raw, [ ',', ';', "\t" ], true ) ? $raw : ',';
	}
 
	/**
	 * A user-scoped transient key so different admins don't share state.
	 */
	private function get_transient_key() {
		return 'cct_import_' . get_current_user_id();
	}
 
	/**
	 * Retrieve and validate the current import session state.
	 */
	private function get_transient_state() {
		$state = get_transient( $this->get_transient_key() );
 
		if ( ! $state || ! isset( $state['file_path'], $state['selected_table'] ) ) {
			return null;
		}
 
		// Double-check the table is still valid
		if ( ! $this->is_valid_cct_table( $state['selected_table'] ) ) {
			return null;
		}
 
		return $state;
	}
 
	/**
	 * Render a standard error notice.
	 */
	private function render_error( $message ) {
		echo '<div class="notice notice-error"><p><strong>Error:</strong> ' . esc_html( $message ) . '</p></div>';
	}
}
 
new CSV_CCT_Importer();
