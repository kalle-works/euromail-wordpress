<?php
/**
 * Exception thrown by the SMTP backend, carrying whether the failure is
 * worth retrying.
 *
 * @package Euromail
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Euromail_Smtp_Exception extends Exception {

	/**
	 * @var bool
	 */
	private $retryable;

	/** @var bool */
	private $uncertain;

	/**
	 * @param string $message   Error message.
	 * @param bool   $retryable Whether the same send is worth retrying later.
	 * @param bool   $uncertain The server may have accepted the message.
	 */
	public function __construct( $message, $retryable = true, $uncertain = false ) {
		parent::__construct( $message );

		$this->retryable = (bool) $retryable;
		$this->uncertain = (bool) $uncertain;
	}

	/**
	 * @return bool
	 */
	public function is_uncertain() {
		return $this->uncertain;
	}

	public function is_retryable() {
		return $this->retryable;
	}
}
