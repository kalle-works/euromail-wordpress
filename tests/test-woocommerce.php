<?php
/**
 * An order must show its own emails, and never anyone else's.
 *
 * WooCommerce is not installed here. The stand-ins below have only what the
 * plugin calls.
 *
 * @package Euromail
 */

if ( ! class_exists( 'WC_Order' ) ) {
	class WC_Order {
		public static $orders = array();
		public $id;
		public $billing_email;

		public function __construct( $id, $billing_email = 'buyer@example.com' ) {
			$this->id            = $id;
			$this->billing_email = $billing_email;
			self::$orders[ $id ] = $this;
		}

		public function get_id() {
			return $this->id;
		}

		public function get_billing_email() {
			return $this->billing_email;
		}
	}

	class WC_Email {
		public $id;
		public $object;

		public function __construct( $id, $about = null ) {
			$this->id     = $id;
			$this->object = $about;
		}

		public function get_title() {
			return 'Title of ' . $this->id;
		}

		public function is_customer_email() {
			return 0 === strpos( $this->id, 'customer_' );
		}
	}

	require_once __DIR__ . '/woocommerce-functions.php';
}

class Test_Euromail_WooCommerce extends WP_UnitTestCase {

	/** Recipients the fake API accepts, or null to fail. */
	private $accept = true;

	public function set_up() {
		parent::set_up();
		update_option( 'euromail_api_key', 'em_test_key' );
		add_filter( 'euromail_backends', array( $this, 'fake_backends' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function fake_backends() {
		return array( 'api' => $this );
	}

	/** Stands in for Euromail_Api_Backend. */
	public function send( array $email ) {
		if ( ! $this->accept ) {
			throw new Euromail_Smtp_Exception( 'refused', false );
		}

		$copies = array();
		foreach ( $email['to'] as $to ) {
			$copies[] = array(
				'mail_to'    => $to,
				'api_id'     => wp_generate_uuid4(),
				'message_id' => wp_generate_uuid4(),
			);
		}

		return $copies[0] + array( 'copies' => $copies );
	}

	/** Do what WC_Email::send() does around wp_mail(). */
	private function send_woocommerce_email( $type, $about, $to = 'buyer@example.com', array $attachments = array() ) {
		$email  = new WC_Email( $type, $about );
		$params = apply_filters( 'woocommerce_mail_callback_params', array( $to, 'Subject', 'Body', '', $attachments ), $email );
		$sent   = wp_mail( ...$params );
		do_action( 'woocommerce_email_sent', $sent, $type, $email );
	}

	private function rows() {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . Euromail_Logger::table_name() . ' ORDER BY id', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	private function panel( $order ) {
		ob_start();
		( new Euromail_WooCommerce() )->render_order_panel( $order );
		return ob_get_clean();
	}

	private function add_row( array $data ) {
		return Euromail_Logger::create(
			$data + array(
				'backend'    => 'api',
				'order_id'   => 7,
				'email_type' => 'customer_processing_order',
				'mail_to'    => 'buyer@example.com',
			)
		);
	}

	public function test_links_an_order_email_to_its_order() {
		$this->send_woocommerce_email( 'customer_processing_order', new WC_Order( 7 ) );
		$row = $this->rows()[0];
		$this->assertSame( '7', $row['order_id'] );
		$this->assertSame( 'customer_processing_order', $row['email_type'] );
	}

	public function test_every_recipient_of_an_order_email_is_linked() {
		$this->send_woocommerce_email( 'new_order', new WC_Order( 7 ), 'a@example.com, b@example.com' );
		$this->assertSame( array( '7', '7' ), array_column( $this->rows(), 'order_id' ) );
		$this->assertSame( array( 'new_order', 'new_order' ), array_column( $this->rows(), 'email_type' ) );
	}

	public function test_a_failed_order_email_is_linked() {
		$this->accept = false;
		$this->send_woocommerce_email( 'customer_processing_order', new WC_Order( 7 ) );
		$this->assertSame( array( 'failed', '7' ), array( $this->rows()[0]['status'], $this->rows()[0]['order_id'] ) );
	}

	public function test_an_order_email_that_cannot_be_prepared_is_linked() {
		$this->send_woocommerce_email( 'customer_processing_order', new WC_Order( 7 ), 'buyer@example.com', array( '/missing/invoice.pdf' ) );
		$this->assertSame( array( 'failed', '7' ), array( $this->rows()[0]['status'], $this->rows()[0]['order_id'] ) );
	}

	public function test_other_mail_is_not_linked() {
		wp_mail( 'x@example.com', 'Before', 'Body' );
		$this->send_woocommerce_email( 'customer_processing_order', new WC_Order( 7 ) );
		wp_mail( 'x@example.com', 'After', 'Body' );
		$this->send_woocommerce_email( 'customer_new_account', new stdClass() );
		$this->assertSame( array( null, '7', null, null ), array_column( $this->rows(), 'order_id' ) );
	}

	public function test_mail_after_an_email_that_another_mailer_took_is_not_linked() {
		$take = function () {
			return true;
		};
		add_filter( 'pre_wp_mail', $take, 5 );
		$this->send_woocommerce_email( 'customer_processing_order', new WC_Order( 7 ) );
		remove_filter( 'pre_wp_mail', $take, 5 );
		wp_mail( 'x@example.com', 'After', 'Body' );

		// A store can also replace wp_mail() itself through WooCommerce.
		$email = new WC_Email( 'customer_processing_order', new WC_Order( 7 ) );
		apply_filters( 'woocommerce_mail_callback_params', array(), $email );
		do_action( 'woocommerce_email_sent', true, $email->id, $email );
		wp_mail( 'x@example.com', 'After', 'Body' );

		$this->assertSame( array( null, null ), array_column( $this->rows(), 'order_id' ) );
	}

	public function test_a_preview_is_not_linked() {
		add_filter( 'woocommerce_is_email_preview', '__return_true' );
		$this->send_woocommerce_email( 'customer_processing_order', new WC_Order( 12345 ) );
		$this->assertNull( $this->rows()[0]['order_id'] );
	}

	public function test_panel_shows_only_this_order() {
		$this->add_row( array( 'status' => 'delivered' ) );
		$this->add_row(
			array(
				'status'   => 'delivered',
				'order_id' => 8,
				'mail_to'  => 'other@example.com',
			)
		);
		$html = $this->panel( new WC_Order( 7 ) );
		$this->assertStringContainsString( 'Title of customer_processing_order', $html );
		$this->assertStringContainsString( 'Delivered', $html );
		$this->assertStringNotContainsString( 'other@example.com', $html );
		$this->assertStringContainsString( 'No emails in the log for this order.', $this->panel( new WC_Order( 9 ) ) );
	}

	public function test_panel_accepts_the_post_that_legacy_order_storage_passes() {
		$post = self::factory()->post->create_and_get();
		new WC_Order( $post->ID );
		$this->add_row(
			array(
				'status'   => 'delivered',
				'order_id' => $post->ID,
			)
		);
		$this->assertStringContainsString( 'Delivered', $this->panel( $post ) );
	}

	public function test_a_bounce_shows_the_reason_and_the_next_step() {
		$this->add_row(
			array(
				'status' => 'bounced',
				'events' => wp_json_encode(
					array(
						array(
							'type'      => 'bounced',
							'timestamp' => '2026-12-25T10:00:00Z',
							'raw'       => array( 'reason' => '550 <buyer@example.com>: No such user' ),
						),
					)
				),
			)
		);
		$html = $this->panel( new WC_Order( 7, 'Buyer@example.com' ) );
		$this->assertStringContainsString( '550 &lt;buyer@example.com&gt;: No such user', $html );
		$this->assertStringContainsString( 'Ask them for a working address', $html );

		$html = $this->panel( new WC_Order( 7, 'corrected@example.com' ) );
		$this->assertStringContainsString( 'is different now', $html );
		$this->assertStringNotContainsString( 'Ask them for a working address', $html );
	}

	public function test_a_bounce_to_the_shop_does_not_blame_the_customer() {
		$this->add_row(
			array(
				'status'     => 'bounced',
				'email_type' => 'new_order',
				'mail_to'    => 'shop@example.com',
			)
		);
		$html = $this->panel( new WC_Order( 7 ) );
		$this->assertStringContainsString( 'WooCommerce email settings', $html );
		$this->assertStringNotContainsString( 'The customer did not get', $html );
	}

	public function test_sent_never_claims_delivery() {
		$this->add_row(
			array(
				'status'  => 'sent',
				'backend' => 'smtp',
			)
		);
		$this->assertStringContainsString( 'SMTP does not report whether it arrived', $this->panel( new WC_Order( 7 ) ) );

		global $wpdb;
		$wpdb->update( Euromail_Logger::table_name(), array( 'backend' => 'api' ), array( 'order_id' => 7 ) );
		$this->assertStringContainsString( 'Connect delivery updates', $this->panel( new WC_Order( 7 ) ) );
		update_option( Euromail_Webhook_Connection::LAST_RECEIVED_OPTION, time() );
		$this->assertStringContainsString( 'Waiting for the recipient', $this->panel( new WC_Order( 7 ) ) );
	}

	public function test_a_shop_manager_sees_the_status_without_the_log_link() {
		$this->add_row( array( 'status' => 'delivered' ) );
		$this->assertStringContainsString( 'euromail-log', $this->panel( new WC_Order( 7 ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$html = $this->panel( new WC_Order( 7 ) );
		$this->assertStringContainsString( 'Delivered', $html );
		$this->assertStringNotContainsString( 'euromail-log', $html );
	}
}
