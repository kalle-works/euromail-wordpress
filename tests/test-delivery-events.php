<?php
/**
 * The log must say what euromail.dev actually reported.
 *
 * Payloads follow the service's own producers: 'sent' is the receiving
 * server's acceptance, 'delivered' is never sent, and CC/BCC copies share
 * the To recipient's email_id.
 *
 * @package Euromail
 */

class Test_Euromail_Delivery_Events extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		update_option( 'euromail_webhook_secret', 'shh' );
		update_option( 'euromail_api_key', 'em_live_test' );
		delete_option( 'euromail_webhook_last_received' );
	}

	public function tear_down() {
		remove_all_filters( 'euromail_refresh_status_client' );
		unset( $_GET['action'], $_GET['id'] );
		parent::tear_down();
	}

	private function insert_row( array $overrides = array() ) {
		return Euromail_Logger::create(
			$overrides + array(
				'status'  => 'sent',
				'backend' => 'api',
				'api_id'  => 'email-1',
				'mail_to' => 'to@example.com',
				'subject' => 'Order',
			)
		);
	}

	private function receive( array $payload ) {
		$body    = wp_json_encode( $payload + array( 'email_id' => 'email-1' ) );
		$request = new WP_REST_Request( 'POST', '/euromail/v1/webhook' );
		$request->set_header( 'X-Euromail-Signature', 't=' . time() . ',v1=' . hash_hmac( 'sha256', time() . '.' . $body, 'shh' ) );
		$request->set_body( $body );
		return ( new Euromail_Webhook_Controller() )->handle( $request )->get_status();
	}

	private function refresh( $id, $status, array $events, array $email = array() ) {
		add_filter(
			'euromail_refresh_status_client',
			function () use ( $status, $events, $email ) {
				$details = EuroMail\Types\EmailDetails::fromArray(
					array(
						'email'  => $email + array(
							'id'     => 'email-1',
							'status' => $status,
						),
						'events' => $events,
					)
				);
				return (object) array(
					'emails' => new class( $details ) {
						private $details;
						public function __construct( $details ) {
							$this->details = $details;
						}
						public function get() {
							return $this->details;
						}
					},
				);
			}
		);
		$this->assertSame( 'refreshed', ( new Euromail_Admin() )->refresh_status_from_api( $id ) );
	}

	private function events( $id ) {
		return json_decode( Euromail_Logger::get( $id )['events'], true );
	}

	private function detail_page( $id ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['action'] = 'view';
		$_GET['id']     = (string) $id;
		ob_start();
		( new Euromail_Admin() )->render_log_page();
		return ob_get_clean();
	}

	public function test_receiving_server_acceptance_marks_the_row_delivered() {
		$id = $this->insert_row();
		$this->assertSame(
			200,
			$this->receive(
				array(
					'event'         => 'sent',
					'timestamp'     => '2026-12-01T10:00:00Z',
					'smtp_response' => '250 2.0.0 OK <gsmtp>',
				)
			)
		);
		$this->assertSame( 'delivered', Euromail_Logger::get( $id )['status'] );

		$html = $this->detail_page( $id );
		$this->assertStringContainsString( 'Accepted by the receiving server', $html );
		$this->assertStringContainsString( '250 2.0.0 OK &lt;gsmtp&gt;', $html );
	}

	public function test_a_bounce_after_acceptance_wins_and_shows_the_reason() {
		$id = $this->insert_row();
		$this->receive(
			array(
				'event'     => 'sent',
				'timestamp' => '2026-12-01T10:00:00Z',
			)
		);
		$this->receive(
			array(
				'event'           => 'bounced',
				'timestamp'       => '2026-12-01T10:05:00Z',
				'smtp_response'   => '250 OK',
				'diagnostic_code' => '550 5.1.1 No such user',
			)
		);
		$row = Euromail_Logger::get( $id );
		$this->assertSame( 'bounced', $row['status'] );
		$this->assertSame( '550 5.1.1 No such user', Euromail_Log_Table::failure_reason( $row ) );
		$this->assertStringContainsString( '550 5.1.1 No such user', $this->detail_page( $id ) );
	}

	/** @dataProvider copy_events */
	public function test_a_copy_never_changes_the_to_recipient( $event ) {
		$id = $this->insert_row( array( 'status' => 'delivered' ) );
		$this->receive(
			array(
				'event'          => $event,
				'timestamp'      => '2026-12-01T10:00:00Z',
				'to'             => 'copy@example.com',
				'recipient_type' => 'bcc',
				'reason'         => '550 Unknown',
			)
		);
		$row = Euromail_Logger::get( $id );
		$this->assertSame( 'delivered', $row['status'] );
		$this->assertSame( '', Euromail_Log_Table::failure_reason( array( 'status' => 'failed' ) + $row ) );
		$this->assertStringContainsString( 'BCC: copy@example.com', $this->detail_page( $id ) );
	}

	public function copy_events() {
		return array( array( 'bounced' ), array( 'failed' ), array( 'opened' ), array( 'clicked' ), array( 'complained' ) );
	}

	public function test_refresh_reads_the_reply_and_ignores_copies() {
		$id = $this->insert_row();
		$this->refresh(
			$id,
			'sent',
			array(
				array(
					'event_type'  => 'cc_bounced',
					'created_at'  => '2026-12-01T10:00:02Z',
					'raw_payload' => array(
						'recipient'      => 'copy@example.com',
						'recipient_type' => 'cc',
					),
				),
				array(
					'event_type' => 'sent',
					'created_at' => '2026-12-01T10:00:00Z',
				),
			),
			array( 'smtp_response' => '250 Queued as ABC' )
		);
		$this->assertSame( 'delivered', Euromail_Logger::get( $id )['status'] );
		$html = $this->detail_page( $id );
		$this->assertStringContainsString( '250 Queued as ABC', $html );
		$this->assertStringContainsString( 'CC: copy@example.com', $html );
	}

	public function test_refresh_applies_events_the_email_status_leaves_out() {
		foreach ( array( 'opened', 'complained' ) as $type ) {
			$id = $this->insert_row();
			$this->refresh(
				$id,
				'sent',
				array(
					array(
						'event_type' => $type,
						'created_at' => '2026-12-01T10:00:00Z',
					),
				)
			);
			$this->assertSame( $type, Euromail_Logger::get( $id )['status'] );
			remove_all_filters( 'euromail_refresh_status_client' );
		}
	}

	public function test_refresh_shows_why_a_message_was_never_sent() {
		$id = $this->insert_row();
		$this->refresh(
			$id,
			'rejected',
			array(
				array(
					'event_type' => 'rejected',
					'created_at' => '2026-12-01T10:00:00Z',
				),
			),
			array( 'error_message' => 'recipient is suppressed' )
		);
		$row = Euromail_Logger::get( $id );
		$this->assertSame( 'failed', $row['status'] );
		$this->assertSame( 'recipient is suppressed', Euromail_Log_Table::failure_reason( $row ) );
	}

	public function test_a_queued_email_is_not_reported_as_delivered() {
		$id = $this->insert_row();
		$this->refresh( $id, 'processing', array() );
		$this->assertSame( 'sent', Euromail_Logger::get( $id )['status'] );
	}

	public function test_the_same_event_from_both_sources_is_listed_once_with_its_explanation() {
		$id = $this->insert_row();
		$this->refresh(
			$id,
			'sent',
			array(
				array(
					'event_type' => 'sent',
					'created_at' => '2026-12-01T10:00:00.100Z',
				),
			)
		);
		$this->receive(
			array(
				'event'         => 'sent',
				'timestamp'     => '2026-12-01T10:00:01.200Z',
				'smtp_response' => '250 OK',
			)
		);
		$this->assertCount( 1, $this->events( $id ) );
		$this->assertSame( '250 OK', Euromail_Delivery_Event::detail( $this->events( $id )[0] ) );
	}

	public function test_separate_links_and_separate_moments_stay_separate() {
		$id = $this->insert_row();
		foreach ( array( array( '10:00:00', 'https://a.example' ), array( '10:00:01', 'https://b.example' ), array( '10:01:00', 'https://a.example' ) ) as $click ) {
			$this->receive(
				array(
					'event'     => 'clicked',
					'timestamp' => "2026-12-01T{$click[0]}Z",
					'link_url'  => $click[1],
				)
			);
		}
		$this->assertCount( 3, $this->events( $id ) );
	}

	public function test_mail_this_site_did_not_send_is_not_sent_back_for_retry() {
		$own = array(
			'source' => 'wordpress',
			'site'   => home_url(),
		);
		foreach ( array(
			array( null, 200 ),
			array( array( 'order' => 1 ), 200 ),
			array( array( 'site' => 'https://other.example' ) + $own, 200 ),
			array( $own, 503 ),
		) as $case ) {
			$this->assertSame(
				$case[1],
				$this->receive(
					array(
						'event'     => 'sent',
						'timestamp' => gmdate( 'c' ),
						'metadata'  => $case[0],
						'email_id'  => 'unknown',
					)
				)
			);
		}
	}

	public function test_upgrade_corrects_rows_that_already_hold_the_acceptance() {
		$event    = array(
			array(
				'type'      => 'sent',
				'timestamp' => '2026-12-01T10:00:00Z',
				'raw'       => array( 'event' => 'sent' ),
			),
		);
		$accepted = $this->insert_row( array( 'events' => wp_json_encode( $event ) ) );
		$waiting  = $this->insert_row();
		$copy     = $this->insert_row( array( 'events' => wp_json_encode( array( array( 'type' => 'cc_sent' ) ) ) ) );
		$bounced  = $this->insert_row(
			array(
				'status' => 'bounced',
				'events' => wp_json_encode( $event ),
			)
		);
		update_option( 'euromail_db_version', '1.2.0' );
		( new Euromail_Plugin() )->init();
		$this->assertSame( 'delivered', Euromail_Logger::get( $accepted )['status'] );
		$this->assertSame( 'sent', Euromail_Logger::get( $waiting )['status'] );
		$this->assertSame( 'sent', Euromail_Logger::get( $copy )['status'] );
		$this->assertSame( 'bounced', Euromail_Logger::get( $bounced )['status'] );
		$this->assertSame( Euromail_Activator::DB_VERSION, get_option( 'euromail_db_version' ) );
	}
}
