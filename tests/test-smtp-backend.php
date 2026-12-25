<?php
/**
 * Tests for Euromail_Smtp_Backend, without ever opening a real socket.
 *
 * Guarantees under test:
 * - The canonical email is mapped correctly onto PHPMailer: from/name,
 *   to/cc/bcc/reply-to (including "Name <addr>" forms), subject, HTML vs.
 *   plain body, custom headers, and attachments (from their base64 content).
 * - A successful send returns PHPMailer's own Message-ID.
 * - A PHPMailer failure is thrown back out as Euromail_Smtp_Exception,
 *   classified retryable or not from the error text, not left as a raw
 *   PHPMailer\PHPMailer\Exception.
 *
 * @package Euromail
 */

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

/**
 * A PHPMailer that never touches the network: postSend() is the single
 * method PHPMailer calls to actually push bytes over the wire (regardless
 * of isSMTP()/isMail()/isSendmail()), so overriding it is the standard way
 * to unit test PHPMailer-based code. Everything else — header/MIME
 * building, address validation, Message-ID generation — still runs for
 * real.
 */
class Euromail_Test_Non_Sending_PHPMailer extends PHPMailer {

	/**
	 * @var string|null
	 */
	public $forced_failure_message;

	public function postSend() {
		if ( null !== $this->forced_failure_message ) {
			throw new PHPMailerException( $this->forced_failure_message );
		}

		return true;
	}
}

class Test_Euromail_Smtp_Backend extends WP_UnitTestCase {

	public function tear_down() {
		delete_option( 'euromail_smtp_host' );
		delete_option( 'euromail_smtp_port' );
		delete_option( 'euromail_smtp_auth' );

		parent::tear_down();
	}

	private function base_email( array $overrides = array() ) {
		return array_merge(
			array(
				'from'        => 'sender@example.com',
				'from_name'   => 'Sender Name',
				'to'          => array( 'a@example.com', 'Jane Doe <b@example.com>' ),
				'cc'          => array(),
				'bcc'         => array(),
				'reply_to'    => '',
				'subject'     => 'Hello',
				'text_body'   => 'Body text',
				'headers'     => array(),
				'attachments' => array(),
			),
			$overrides
		);
	}

	/**
	 * Builds a backend whose PHPMailer never touches the network, plus a
	 * holder object that ends up with a `mailer` property pointing at the
	 * PHPMailer instance once send() has actually run — objects are
	 * handle-like in PHP, so mutating $holder->mailer inside the factory
	 * closure is visible to the caller without any reference gymnastics.
	 *
	 * @param string|null $forced_failure_message When set, postSend() throws with this message instead of "succeeding".
	 * @return array{0: Euromail_Smtp_Backend, 1: object}
	 */
	private function make_backend_and_holder( $forced_failure_message = null ) {
		update_option( 'euromail_smtp_host', 'smtp.example.com' );
		update_option( 'euromail_smtp_auth', '0' );

		$holder         = new stdClass();
		$holder->mailer = null;

		$factory = function () use ( $holder, $forced_failure_message ) {
			$mail                         = new Euromail_Test_Non_Sending_PHPMailer( true );
			$mail->forced_failure_message = $forced_failure_message;
			$holder->mailer               = $mail;
			return $mail;
		};

		return array( new Euromail_Smtp_Backend( $factory ), $holder );
	}


	public function test_inline_image_is_sent_with_its_original_content_id() {
		list( $backend, $holder ) = $this->make_backend_and_holder();
		$path                     = tempnam( sys_get_temp_dir(), 'logo' );
		try {
			file_put_contents( $path, 'image fixture' );
			$email = Euromail_Email_Normalizer::normalize(
				array(
					'to'      => 'buyer@example.com',
					'headers' => array( 'From: sender@example.com', 'Content-Type: text/html' ),
					'message' => '<img src="cid:logo">',
					'embeds'  => array( 'logo' => $path ),
				)
			);
			$backend->send( $email, 'test' );
			$mime = $holder->mailer->getSentMIMEMessage();
			$this->assertStringContainsString( 'Content-ID: <logo>', $mime );
			$this->assertStringContainsString( 'Content-Disposition: inline', $mime );
		} finally {
			unlink( $path );
		}
	}

	/** PHPMailer's own parser raises a notice here without the IMAP extension, which PHPUnit turns into a failure. */
	public function test_reads_names_and_skips_invalid_addresses() {
		list( $backend, $holder ) = $this->make_backend_and_holder();
		$backend->send(
			$this->base_email(
				array(
					'to'       => array( '"Virtanen, Aino" <aino@example.com>', 'not-an-address', '<bare@example.com>' ),
					'reply_to' => 'First <a@example.com>, "Last, B" <b@example.com>',
				)
			),
			'idem-key'
		);
		$this->assertSame( array( array( 'aino@example.com', 'Virtanen, Aino' ), array( 'bare@example.com', '' ) ), $holder->mailer->getToAddresses() );
		$this->assertSame( array( array( 'a@example.com', 'First' ), array( 'b@example.com', 'Last, B' ) ), array_values( $holder->mailer->getReplyToAddresses() ) );
	}

	public function test_maps_from_to_cc_bcc_reply_to_and_subject() {
		list( $backend, $holder ) = $this->make_backend_and_holder();

		$backend->send(
			$this->base_email(
				array(
					'cc'       => array( 'cc@example.com' ),
					'bcc'      => array( 'bcc@example.com' ),
					'reply_to' => 'Reply Person <reply@example.com>',
				)
			),
			'idem-key'
		);

		$captured = $holder->mailer;

		$this->assertSame( 'sender@example.com', $captured->From );
		$this->assertSame( 'Sender Name', $captured->FromName );
		$this->assertSame( 'Hello', $captured->Subject );

		$to = $captured->getToAddresses();
		$this->assertCount( 2, $to );
		$this->assertSame( 'a@example.com', $to[0][0] );
		$this->assertSame( 'b@example.com', $to[1][0] );
		$this->assertSame( 'Jane Doe', $to[1][1] );

		$cc = $captured->getCcAddresses();
		$this->assertSame( 'cc@example.com', $cc[0][0] );

		$bcc = $captured->getBccAddresses();
		$this->assertSame( 'bcc@example.com', $bcc[0][0] );

		$reply_to = $captured->getReplyToAddresses();
		$this->assertSame( 'reply@example.com', $reply_to[0][0] );
		$this->assertSame( 'Reply Person', $reply_to[0][1] );
	}

	public function test_html_body_switches_content_type_to_html() {
		list( $backend, $holder ) = $this->make_backend_and_holder();

		$backend->send(
			$this->base_email(
				array(
					'html_body' => '<p>Hi</p>',
					'text_body' => null,
				)
			),
			'idem-key'
		);

		$captured = $holder->mailer;
		$this->assertSame( 'text/html', $captured->ContentType );
		$this->assertSame( '<p>Hi</p>', $captured->Body );
	}

	public function test_text_body_keeps_content_type_plain() {
		list( $backend, $holder ) = $this->make_backend_and_holder();

		$backend->send( $this->base_email( array( 'text_body' => 'Plain body' ) ), 'idem-key' );

		$captured = $holder->mailer;
		$this->assertSame( 'text/plain', $captured->ContentType );
		$this->assertSame( 'Plain body', $captured->Body );
	}

	public function test_custom_headers_are_added() {
		list( $backend, $holder ) = $this->make_backend_and_holder();

		$backend->send( $this->base_email( array( 'headers' => array( 'X-Custom' => 'custom-value' ) ) ), 'idem-key' );

		$captured = $holder->mailer;

		$found = false;
		foreach ( $captured->getCustomHeaders() as $header ) {
			if ( 'X-Custom' === $header[0] && 'custom-value' === $header[1] ) {
				$found = true;
			}
		}
		$this->assertTrue( $found, 'Custom header must be added to the PHPMailer instance.' );
	}

	public function test_attachment_is_added_from_its_base64_content() {
		list( $backend, $holder ) = $this->make_backend_and_holder();

		$backend->send(
			$this->base_email(
				array(
					'attachments' => array(
						array(
							'filename'     => 'file.txt',
							'content_type' => 'text/plain',
							'content'      => base64_encode( 'attachment bytes' ),
						),
					),
				)
			),
			'idem-key'
		);

		$attachments = $holder->mailer->getAttachments();
		$this->assertCount( 1, $attachments );
		$this->assertSame( 'file.txt', $attachments[0][2] );
	}

	public function test_successful_send_returns_the_phpmailer_message_id() {
		list( $backend, $holder ) = $this->make_backend_and_holder();

		$result = $backend->send( $this->base_email(), 'idem-key' );

		$this->assertNotNull( $result['message_id'] );
		$this->assertSame( trim( $holder->mailer->getLastMessageID(), '<>' ), $result['message_id'] );
	}

	public function test_permanent_smtp_failure_is_thrown_as_a_non_retryable_exception() {
		list( $backend, $holder ) = $this->make_backend_and_holder( 'SMTP Error: The following recipients failed: invalid address' );

		try {
			$backend->send( $this->base_email(), 'idem-key' );
			$this->fail( 'Expected a Euromail_Smtp_Exception.' );
		} catch ( Euromail_Smtp_Exception $e ) {
			$this->assertFalse( $e->is_retryable() );
		}
	}

	public function test_lost_data_reply_is_uncertain_and_must_not_replay() {
		list( $backend ) = $this->make_backend_and_holder( 'SMTP Error: data not accepted. Connection closed.' );
		try {
			$backend->send( $this->base_email(), 'idem-key' );
			$this->fail( 'Expected an SMTP exception.' );
		} catch ( Euromail_Smtp_Exception $e ) {
			$this->assertTrue( $e->is_uncertain() );
			$this->assertFalse( $e->is_retryable() );
		}
	}

	public function test_retryable_smtp_failure_is_thrown_as_a_retryable_exception() {
		list( $backend, $holder ) = $this->make_backend_and_holder( 'SMTP connect() failed. 421 Service not available' );

		try {
			$backend->send( $this->base_email(), 'idem-key' );
			$this->fail( 'Expected a Euromail_Smtp_Exception.' );
		} catch ( Euromail_Smtp_Exception $e ) {
			$this->assertTrue( $e->is_retryable() );
		}
	}

	public function test_auth_failure_with_a_4xx_code_is_retryable() {
		list( $backend, $holder ) = $this->make_backend_and_holder( 'SMTP Error: Could not authenticate. 454 4.7.0 Temporary authentication failure' );

		try {
			$backend->send( $this->base_email(), 'idem-key' );
			$this->fail( 'Expected a Euromail_Smtp_Exception.' );
		} catch ( Euromail_Smtp_Exception $e ) {
			$this->assertTrue( $e->is_retryable(), 'A 4xx SMTP auth reply is transient and must be retried, not treated as a permanently bad credential.' );
		}
	}

	public function test_auth_failure_with_a_5xx_code_is_permanent() {
		list( $backend, $holder ) = $this->make_backend_and_holder( 'SMTP Error: Could not authenticate. 535 5.7.8 Authentication credentials invalid' );

		try {
			$backend->send( $this->base_email(), 'idem-key' );
			$this->fail( 'Expected a Euromail_Smtp_Exception.' );
		} catch ( Euromail_Smtp_Exception $e ) {
			$this->assertFalse( $e->is_retryable(), 'A 5xx SMTP auth reply is a genuinely rejected credential and must not be retried.' );
		}
	}

	public function test_auth_failure_with_no_parsable_code_defaults_to_retryable() {
		list( $backend, $holder ) = $this->make_backend_and_holder( 'SMTP Error: Could not authenticate.' );

		try {
			$backend->send( $this->base_email(), 'idem-key' );
			$this->fail( 'Expected a Euromail_Smtp_Exception.' );
		} catch ( Euromail_Smtp_Exception $e ) {
			$this->assertTrue( $e->is_retryable(), 'A locally-generated PHPMailer message with no server reply code must default to retryable, not be assumed permanent.' );
		}
	}
}
