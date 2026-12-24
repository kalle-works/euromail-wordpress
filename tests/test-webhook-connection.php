<?php
/**
 * Connecting delivery updates must leave a working webhook or an explanation.
 *
 * @package Euromail
 */

class Euromail_Test_Fake_Webhooks {
	public $calls    = array();
	public $existing = array();
	public $failures = array();

	public function iterate() {
		yield from $this->existing;
	}

	public function create( array $params ) {
		$this->calls[] = array( 'create', $params );
		if ( $this->failures ) {
			throw array_shift( $this->failures );
		}
		return array(
			'id'     => 'new',
			'secret' => 'fresh-secret',
		);
	}

	public function delete( $id ) {
		$this->calls[] = array( 'delete', $id );
	}

	public function test( $id ) {
		$this->calls[] = array( 'test', $id );
		throw new RuntimeException( 'queue is down' );
	}
}

class Test_Euromail_Webhook_Connection extends WP_UnitTestCase {

	private $webhooks;

	public function set_up() {
		parent::set_up();
		update_option( 'euromail_api_key', 'em_live_test' );
		update_option( 'euromail_webhook_secret', 'old-secret' );
		update_option( 'euromail_webhook_last_received', 123 );
		$this->webhooks = new Euromail_Test_Fake_Webhooks();
		add_filter(
			'euromail_webhook_connection_client',
			function () {
				return (object) array( 'webhooks' => $this->webhooks );
			}
		);
	}

	public function tear_down() {
		remove_all_filters( 'euromail_webhook_connection_client' );
		unset( $_POST['euromail_connect_webhook'], $_POST['euromail_connect_nonce'] );
		$GLOBALS['wp_settings_errors'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		parent::tear_down();
	}

	private function refusal( $status, $message ) {
		return EuroMail\Exceptions\EuroMailException::fromResponse(
			new EuroMail\Http\Response( $status, array(), wp_json_encode( array( 'error' => array( 'message' => $message ) ) ) )
		);
	}

	private function own_webhook() {
		return array(
			'id'  => 'old',
			'url' => rest_url( 'euromail/v1/webhook' ),
		);
	}

	private function names() {
		return array_column( $this->webhooks->calls, 0 );
	}

	public function test_creates_the_webhook_saves_the_secret_and_requests_a_test() {
		$this->assertTrue( Euromail_Webhook_Connection::connect() );
		$this->assertSame( 'fresh-secret', get_option( 'euromail_webhook_secret' ) );
		$this->assertSame( 0, Euromail_Webhook_Connection::last_received(), 'An earlier webhook says nothing about this one.' );
		$this->assertSame( array( 'create', 'test' ), $this->names() );
		$this->assertSame( rest_url( 'euromail/v1/webhook' ), $this->webhooks->calls[0][1]['url'] );
		$this->assertNotContains( 'delivered', $this->webhooks->calls[0][1]['events'] );
	}

	public function test_replaces_only_this_sites_own_webhook() {
		$this->webhooks->existing = array(
			$this->own_webhook(),
			array( 'id' => 'inbound', 'created_for' => 'inbound_route' ) + $this->own_webhook(), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			array(
				'id'  => 'other',
				'url' => 'https://other.example/hook',
			),
		);
		$this->assertTrue( Euromail_Webhook_Connection::connect() );
		$this->assertSame( array( 'create', 'delete', 'test' ), $this->names() );
		$this->assertSame( 'old', $this->webhooks->calls[1][1] );
	}

	public function test_a_full_plan_makes_room_by_removing_this_sites_webhook() {
		$this->webhooks->existing = array( $this->own_webhook() );
		$this->webhooks->failures = array( $this->refusal( 422, 'Webhook limit reached: your free plan allows 1 webhook(s).' ) );
		$this->assertTrue( Euromail_Webhook_Connection::connect() );
		$this->assertSame( array( 'create', 'delete', 'create', 'test' ), $this->names() );
	}

	public function test_a_refusal_keeps_the_existing_connection() {
		$this->webhooks->existing = array( $this->own_webhook() );
		$this->webhooks->failures = array( $this->refusal( 422, 'Webhook URL must use https' ) );
		$result                   = Euromail_Webhook_Connection::connect();
		$this->assertStringContainsString( 'must use https', $result->get_error_message() );
		$this->assertSame( array( 'create' ), $this->names() );
		$this->assertSame( 'old-secret', get_option( 'euromail_webhook_secret' ) );
		$this->assertSame( 123, Euromail_Webhook_Connection::last_received() );
	}

	public function test_a_key_without_permission_gets_an_actionable_message() {
		$this->webhooks->failures = array( $this->refusal( 403, 'Missing scope' ) );
		$this->assertStringContainsString( 'webhooks:manage', Euromail_Webhook_Connection::connect()->get_error_message() );
	}

	private function settings_page() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		( new Euromail_Admin() )->render_settings_page();
		return ob_get_clean();
	}

	public function test_the_button_needs_a_valid_nonce() {
		$_POST['euromail_connect_webhook'] = '1';
		$_POST['euromail_connect_nonce']   = 'forged';
		$this->settings_page();
		$this->assertSame( array(), $this->webhooks->calls );
	}

	public function test_the_page_reports_only_what_has_been_observed() {
		$this->assertStringContainsString( 'Working. The latest signed update arrived', $this->settings_page() );
		delete_option( 'euromail_webhook_last_received' );
		$this->assertStringContainsString( 'no signed update has arrived yet', $this->settings_page() );
		delete_option( 'euromail_webhook_secret' );
		$this->assertStringContainsString( 'Not connected.', $this->settings_page() );
	}

	public function test_only_a_signed_request_counts_as_received() {
		delete_option( 'euromail_webhook_last_received' );
		$body = '{"event":"test","webhook_id":"new"}';
		foreach ( array( 'wrong' => 0, 'old-secret' => 1 ) as $secret => $expected ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			$request = new WP_REST_Request( 'POST', '/euromail/v1/webhook' );
			$request->set_header( 'X-Euromail-Signature', 't=' . time() . ',v1=' . hash_hmac( 'sha256', time() . '.' . $body, $secret ) );
			$request->set_body( $body );
			( new Euromail_Webhook_Controller() )->handle( $request );
			$this->assertSame( $expected, (int) ( Euromail_Webhook_Connection::last_received() > 0 ) );
		}
	}
}
