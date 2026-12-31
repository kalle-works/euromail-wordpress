<?php
/**
 * Tests for Euromail_Log_Table.
 *
 * Guarantees under test:
 * - The bulk "Delete" action actually deletes the checked rows. The
 *   surrounding page form uses method="get" (it doubles as the
 *   search/status-filter form), so the checked row IDs and bulk-action
 *   nonce arrive via $_GET — a handler reading only $_POST would silently
 *   do nothing.
 * - A row NOT checked is left alone.
 *
 * @package Euromail
 */

class Test_Euromail_Log_Table extends WP_UnitTestCase {

	/** Render a protected column for focused status-cell assertions. */
	private function render_column( array $row, $column ) {
		$table    = new Euromail_Log_Table();
		$method   = new ReflectionMethod( Euromail_Log_Table::class, 'column_default' );
		$method->setAccessible( true );

		return $method->invoke( $table, $row, $column );
	}

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$_REQUEST = array();
		$_GET     = array();
		$_POST    = array();
		parent::tear_down();
	}

	public function test_guidance_uses_the_recorded_handoff_and_available_evidence() {
		$row = array(
			'status'  => 'sent',
			'backend' => 'smtp',
		);
		$this->assertStringContainsString( 'relay log', Euromail_Log_Table::delivery_guidance( $row ) );
		$this->assertStringContainsString( 'Receiving-server delivery is not confirmed', Euromail_Log_Table::delivery_guidance( $row ) );
		$row['backend'] = 'api';
		$this->assertStringNotContainsString( 'Refresh status', Euromail_Log_Table::delivery_guidance( $row ) );
		$row['api_id'] = 'copy-2';
		$this->assertStringContainsString( 'Refresh status', Euromail_Log_Table::delivery_guidance( $row ) );
		$this->assertStringContainsString( 'check the provider log if your key cannot read this email', Euromail_Log_Table::delivery_guidance( $row ) );
		$this->assertStringContainsString( 'Receiving-server delivery is not confirmed', Euromail_Log_Table::delivery_guidance( $row ) );
	}

	public function test_guidance_covers_recipient_outcomes_and_uncertainty() {
		foreach ( array(
			'unknown'    => 'Do not resend',
			'sending'    => 'no recorded result',
			'failed'     => 'Read the error',
			'delivered'  => 'Inbox placement is not confirmed',
			'opened'     => 'Automated scanners',
			'clicked'    => 'Automated scanners',
			'bounced'    => 'verify this address',
			'complained' => 'Stop sending',
			'other'      => 'provider log',
		) as $status => $hint ) {
			$this->assertStringContainsString( $hint, Euromail_Log_Table::delivery_guidance( array( 'status' => $status ) ), $status );
		}
	}

	public function test_retry_guidance_distinguishes_future_due_and_missing_times() {
		$row = array( 'status' => 'queued' );
		$this->assertStringContainsString( 'without a recorded time', Euromail_Log_Table::delivery_guidance( $row ) );
		$this->assertStringContainsString( 'Acceptance may be uncertain', Euromail_Log_Table::delivery_guidance( $row ) );
		$row['next_attempt_at'] = current_time( 'mysql' );
		$this->assertStringContainsString( 'retry is due', Euromail_Log_Table::delivery_guidance( $row ) );
		$this->assertStringContainsString( 'Acceptance may be uncertain', Euromail_Log_Table::delivery_guidance( $row ) );
		$row['next_attempt_at'] = '2099-12-01 14:00:00';
		$this->assertStringContainsString( '2099-12-01 14:00:00 (site time)', Euromail_Log_Table::delivery_guidance( $row ) );
		$this->assertStringContainsString( 'Acceptance may be uncertain', Euromail_Log_Table::delivery_guidance( $row ) );
	}

	public function test_status_cell_shows_actionable_guidance_without_opening_the_entry() {
		$html = $this->render_column(
			array(
				'status'  => 'sent',
				'backend' => 'api',
				'api_id'  => 'msg-123',
			),
			'status'
		);

		$this->assertStringContainsString( 'Sent', $html );
		$this->assertStringContainsString( 'API accepted the message for sending', $html );
		$this->assertStringContainsString( 'Receiving-server delivery is not confirmed', $html );
		$this->assertStringContainsString( 'euromail-status-guidance', $html );
	}

	private function insert_row( array $overrides = array() ) {
		$defaults = array(
			'status'          => 'sent',
			'idempotency_key' => wp_generate_uuid4(),
			'mail_to'         => 'recipient@example.com',
			'subject'         => 'Log table test',
		);

		return Euromail_Logger::create( array_merge( $defaults, $overrides ) );
	}

	public function test_bulk_delete_removes_the_checked_rows_via_get_request() {
		$to_delete_1 = $this->insert_row();
		$to_delete_2 = $this->insert_row();
		$to_keep     = $this->insert_row();

		// WP_List_Table's bulk-action form on this page submits via GET,
		// not POST — simulate that directly rather than $_POST, which is
		// exactly the distinction this fix is guarding.
		$_REQUEST['action']   = 'delete';
		$_REQUEST['log']      = array( (string) $to_delete_1, (string) $to_delete_2 );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'bulk-euromail_logs' );
		$_GET                 = $_REQUEST;

		$table = new Euromail_Log_Table();
		$table->prepare_items();

		$this->assertNull( Euromail_Logger::get( $to_delete_1 ), 'A checked row must be deleted.' );
		$this->assertNull( Euromail_Logger::get( $to_delete_2 ), 'A checked row must be deleted.' );
		$this->assertNotNull( Euromail_Logger::get( $to_keep ), 'A row that was not checked must be left alone.' );
	}

	public function test_bulk_delete_ignores_invalid_ids() {
		$keep   = $this->insert_row();
		$remove = $this->insert_row();

		$_REQUEST['action']   = 'delete';
		$_REQUEST['log']      = array( '-' . $keep, $keep . 'x', array( $keep ), (string) $remove );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'bulk-euromail_logs' );
		$_GET                 = $_REQUEST;

		$table = new Euromail_Log_Table();
		$table->prepare_items();

		$this->assertNotNull( Euromail_Logger::get( $keep ) );
		$this->assertNull( Euromail_Logger::get( $remove ) );
	}

	public function test_no_bulk_action_leaves_all_rows_untouched() {
		$id = $this->insert_row();

		$_REQUEST['action'] = '-1';
		$_GET               = $_REQUEST;

		$table = new Euromail_Log_Table();
		$table->prepare_items();

		$this->assertNotNull( Euromail_Logger::get( $id ) );
	}

	public function test_delivery_filters_keep_search_counts_and_selected_status() {
		$this->insert_row( array( 'status' => 'sent' ) );
		foreach ( array( 'delivered', 'opened', 'clicked', 'bounced', 'complained' ) as $status ) {
			$this->insert_row( array( 'status' => $status ) );
			$this->insert_row(
				array(
					'status'  => $status,
					'subject' => 'Other message',
				)
			);

			$_REQUEST = array(
				'status' => $status,
				's'      => 'Log table test',
			);
			$_GET     = $_REQUEST;
			$table    = new Euromail_Log_Table();
			$table->prepare_items();
			$this->assertCount( 1, $table->items );
			$this->assertSame( $status, $table->items[0]['status'] );
			$this->assertSame( 1, $table->get_pagination_arg( 'total_items' ) );

			ob_start();
			$table->views();
			$table->search_box( 'Search', 'test-log' );
			$html = ob_get_clean();
			$this->assertStringContainsString( Euromail_Log_Table::status_label( $status ) . ' (1)', $html );
			$this->assertStringContainsString( 'name="status" value="' . $status . '"', $html );
		}
	}
}
