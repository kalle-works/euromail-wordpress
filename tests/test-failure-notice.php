<?php
/**
 * An administrator must learn about failed mail, once, without noise.
 *
 * @package Euromail
 */

class Test_Euromail_Failure_Notice extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		$this->login();
	}

	public function tear_down() {
		unset( $_GET['status'], $_GET['action'], $_GET['s'], $_GET['paged'] );
		$GLOBALS['current_screen'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		parent::tear_down();
	}

	private function login( $role = 'administrator' ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	private function add_row( $status, $age = 60 ) {
		return Euromail_Logger::create(
			array(
				'status'     => $status,
				'updated_at' => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', time() - $age ) ),
			)
		);
	}

	private function notice( $screen = 'dashboard' ) {
		set_current_screen( $screen );
		ob_start();
		( new Euromail_Failure_Notice() )->render();
		return ob_get_clean();
	}

	private function open_log( array $query = array() ) {
		$_GET = $query + $_GET;
		( new Euromail_Failure_Notice() )->maybe_mark_seen( WP_Screen::get( 'euromail_page_euromail-log' ) );
		foreach ( array_keys( $query ) as $key ) {
			unset( $_GET[ $key ] );
		}
	}

	public function test_counts_only_recent_outcomes_that_need_attention() {
		foreach ( array( 'failed', 'bounced', 'bounced', 'unknown', 'sent', 'delivered', 'queued' ) as $status ) {
			$this->add_row( $status );
		}
		$this->add_row( 'failed', 8 * DAY_IN_SECONDS );
		$html = $this->notice();
		$this->assertStringContainsString( '4 emails from this site need attention.', $html );
		$this->assertStringContainsString( 'Failed: 1, Bounced: 2, Acceptance unknown: 1', $html );
	}

	public function test_works_in_a_site_timezone_ahead_of_utc() {
		update_option( 'timezone_string', 'Europe/Helsinki' );
		$this->add_row( 'failed' );
		$this->assertStringContainsString( '1 email from', $this->notice() );
		Euromail_Failure_Notice::mark_seen();
		$this->assertSame( '', $this->notice() );
	}

	public function test_nothing_is_shown_without_failures_or_on_unrelated_pages_or_to_others() {
		$this->assertSame( '', $this->notice() );
		$this->add_row( 'failed' );
		$this->assertSame( '', $this->notice( 'edit-post' ) );
		$this->assertSame( '', $this->notice( 'euromail_page_euromail-log' ) );
		$this->assertNotSame( '', $this->notice( 'toplevel_page_euromail' ) );
		$this->login( 'editor' );
		$this->assertSame( '', $this->notice() );
	}

	public function test_opening_the_log_clears_it_for_that_administrator_until_the_next_failure() {
		$id = $this->add_row( 'delivered', 3600 );
		$this->add_row( 'failed' );
		$first = get_current_user_id();
		$this->open_log();
		$this->assertSame( '', $this->notice() );

		$this->login();
		$this->assertNotSame( '', $this->notice() );

		wp_set_current_user( $first );
		update_user_option( $first, Euromail_Failure_Notice::SEEN_OPTION, time() - 30 );
		Euromail_Logger::update( $id, array( 'status' => 'bounced' ) );
		$this->assertStringContainsString( 'Bounced: 1', $this->notice(), 'A late bounce on an old row is news.' );
	}

	public function test_a_view_that_hides_failures_does_not_clear_them() {
		$this->add_row( 'failed' );
		$this->add_row( 'bounced' );
		foreach ( array( array( 'status' => 'sent' ), array( 'status' => 'failed' ), array( 's' => 'x' ), array( 'action' => 'view' ), array( 'paged' => '2' ) ) as $query ) {
			$this->open_log( $query );
			$this->assertNotSame( '', $this->notice() );
		}
	}

	public function test_a_single_kind_of_failure_links_to_its_filter_which_clears_it() {
		$this->add_row( 'bounced' );
		$this->assertStringContainsString( 'status=bounced', $this->notice() );
		$this->open_log( array( 'status' => 'bounced' ) );
		$this->assertSame( '', $this->notice() );
	}

	public function test_the_menu_carries_the_count() {
		global $menu, $submenu;
		$before = array( $menu, $submenu );
		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited
		$menu    = array( array( 'Euromail', 'manage_options', 'euromail' ), array( 'Posts', 'edit_posts', 'edit.php' ) );
		$submenu = array( 'euromail' => array( array( 'Settings', 'manage_options', 'euromail' ), array( 'Log', 'manage_options', 'euromail-log' ) ) );
		$this->add_row( 'failed' );
		( new Euromail_Failure_Notice() )->add_menu_count();
		$titles                 = array( $menu[0][0], $submenu['euromail'][1][0], $menu[1][0], $submenu['euromail'][0][0] );
		list( $menu, $submenu ) = $before;
		// phpcs:enable
		$this->assertStringContainsString( '1 email needs attention', $titles[0] );
		$this->assertStringContainsString( '1 email needs attention', $titles[1] );
		$this->assertSame( array( 'Posts', 'Settings' ), array_slice( $titles, 2 ) );
	}
}
