<?php
/**
 * Send Test form availability must match the transport guards.
 *
 * @package Euromail
 */

class Test_Euromail_Send_Test_Form extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		delete_option( 'euromail_api_key' );
		delete_option( 'euromail_smtp_host' );
		update_option( 'euromail_backend', 'api' );
		update_option( 'euromail_fallback_enabled', '0' );
	}

	private function render_form() {
		$before = did_filter( 'wp_mail' );
		ob_start();
		( new Euromail_Admin() )->render_send_test_page();
		$html = ob_get_clean();
		$this->assertSame( $before, did_filter( 'wp_mail' ) );
		return $html;
	}

	public function test_no_method_available_disables_submit() {
		$html = $this->render_form();
		$this->assertStringContainsString( 'Open settings', $html );
		$this->assertSame( 3, preg_match_all( '/name="euromail_test_backend"[^>]*disabled=/', $html ) );
		$this->assertSame( 1, preg_match( '/name="euromail_send_test_submit"[^>]*disabled=/', $html ) );
	}

	public function test_only_explicit_smtp_is_available_until_fallback_enabled() {
		update_option( 'euromail_smtp_host', 'smtp.example.org' );
		update_option( 'euromail_smtp_auth', '0' );
		$html = $this->render_form();
		$this->assertSame( 1, preg_match( '/value="default"[^>]*disabled=/', $html ) );
		$this->assertSame( 1, preg_match( '/value="api"[^>]*disabled=/', $html ) );
		$this->assertSame( 0, preg_match( '/value="smtp"[^>]*disabled=/', $html ) );
		$this->assertSame( 0, preg_match( '/name="euromail_test_backend"[^>]*checked=/', $html ) );
		$this->assertSame( 0, preg_match( '/name="euromail_send_test_submit"[^>]*disabled=/', $html ) );

		update_option( 'euromail_fallback_enabled', '1' );
		$html = $this->render_form();
		$this->assertSame( 1, preg_match( '/value="default"[^>]*checked=/', $html ) );
		$this->assertSame( 0, preg_match( '/value="default"[^>]*disabled=/', $html ) );
	}
}
