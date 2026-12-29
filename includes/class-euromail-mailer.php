<?php
/**
 * Intercepts wp_mail() and routes it through the configured backend chain.
 *
 * @package Euromail
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hooked onto the `pre_wp_mail` filter. Also used directly by Euromail_Queue
 * to retry a previously-queued send.
 */
class Euromail_Mailer {

	/**
	 * `pre_wp_mail` filter callback.
	 *
	 * @param mixed $null Result from earlier filters, or null to continue.
	 * @param array $atts wp_mail() arguments: to, subject, message, headers, attachments.
	 * @return mixed True on success, false on failure, or null to let core wp_mail() proceed.
	 */
	public function pre_wp_mail( $null, array $atts ) { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.nullFound -- matches the pre_wp_mail filter's own parameter name in WordPress core.
		$order_columns = Euromail_WooCommerce::take_order_columns();

		if ( null !== $null ) {
			return $null;
		}

		if ( ! Euromail_Settings::is_configured() ) {
			// Never break an unconfigured site: let core wp_mail() proceed.
			return null;
		}

		try {
			$email = Euromail_Email_Normalizer::normalize( $atts );
		} catch ( Exception $e ) {
			$this->log_normalize_failure( $atts, $e, $order_columns );
			do_action( 'wp_mail_failed', new WP_Error( 'euromail_normalize_failed', $e->getMessage() ) );

			return false;
		}

		if ( empty( $this->get_backends() ) ) {
			// Configured, but no backend is able to send (e.g. the SDK is
			// not installed yet, or SMTP is selected but not configured).
			// Fall back to core wp_mail() rather than silently failing.
			return null;
		}

		$idempotency_key = wp_generate_uuid4();

		// Never write a message or attachment to the database for a metadata-only send.
		$payload = Euromail_Settings::get( 'euromail_queue_enabled' ) ? wp_json_encode( $email ) : null;
		$log_id  = Euromail_Logger::create(
			array(
				'status'          => 'sending',
				'idempotency_key' => $idempotency_key,
				'mail_from'       => $email['from'],
				'mail_to'         => implode( ', ', $email['to'] ),
				'subject'         => $email['subject'],
				'payload'         => $payload,
			) + $order_columns
		);

		$result = $this->attempt_send( $email, $idempotency_key, $log_id );

		if ( $result['success'] ) {
			self::record_acceptance( $log_id, $email, $result, 1 );

			do_action( 'wp_mail_succeeded', $atts );

			return true;
		}

		if ( $payload && $log_id && $result['retryable'] && Euromail_Queue::MAX_ATTEMPTS > 1 ) {
			$this->update_log(
				$log_id,
				array(
					'status'          => 'queued',
					'backend'         => $result['backend'],
					'error'           => $result['error'],
					'attempts'        => 1,
					'next_attempt_at' => Euromail_Queue::next_attempt_at( 1, $result['retry_after'] ),
				)
			);
		} else {
			self::finalize_log(
				$log_id,
				$result['uncertain'] ? 'unknown' : 'failed',
				$email,
				array(
					'error'    => $result['error'],
					'attempts' => 1,
				)
			);
		}

		do_action( 'wp_mail_failed', new WP_Error( 'euromail_send_failed', $result['error'] ) );

		return false;
	}

	/**
	 * Attempt a send, switching transports only before possible acceptance of one
	 * canonical email. Shared by the initial pre_wp_mail() attempt and by
	 * Euromail_Queue's retries, so both go through identical backend
	 * selection and error classification.
	 *
	 * @param array  $email           Canonical email array.
	 * @param string $idempotency_key Idempotency key (reused as-is across retries).
	 * @param int    $log_id          Current row, if logging succeeded.
	 * @param string $pinned          Retry only on this transport after a lost response.
	 * @return array{success: bool, backend: string|null, message_id: string|null, retryable: bool, error: string, retry_after: int|null, uncertain: bool}
	 */
	public function attempt_send( array $email, $idempotency_key, $log_id = 0, $pinned = '' ) {
		$backends = $this->get_backends();
		if ( $pinned ) {
			$backends = array_intersect_key( $backends, array( $pinned => true ) );
		}

		if ( empty( $backends ) ) {
			return array(
				'success'     => false,
				'backend'     => $pinned ? $pinned : null,
				'uncertain'   => (bool) $pinned,
				'message_id'  => null,
				'api_id'      => null,
				'retryable'   => true,
				'error'       => 'no backend configured',
				'retry_after' => null,
			);
		}

		$last_error    = '';
		$any_retryable = false;
		$retry_after   = null;

		$uncertain = (bool) $pinned;
		foreach ( $backends as $name => $backend ) {
			// The API has no CID field. Only a configured SMTP route can send inline files.
			if ( 'api' === $name && array_column( $email['attachments'] ?? array(), 'cid' ) ) {
				$last_error = __( 'Embedded images require SMTP. Configure SMTP or remove the inline images.', 'euromail-smtp-email-api' );
				continue;
			}
			$transport = array( 'backend' => $name );
			if ( 'api' === $name ) {
				$transport['api_context'] = Euromail_Settings::api_context();
			}
			// A crash after SMTP DATA must not result in a blind replay by cron.
			if ( $log_id && in_array( $name, array( 'api', 'smtp' ), true ) &&
				! Euromail_Logger::update( $log_id, $transport ) ) {
				$last_error    = __( 'Unable to record the sending method.', 'euromail-smtp-email-api' );
				$any_retryable = true;
				break;
			}
			try {
				$result = $backend->send( $email, $idempotency_key );

				return array(
					'success'     => true,
					'copies'      => $result['copies'] ?? array(),
					'uncertain'   => false,
					'backend'     => $name,
					'message_id'  => isset( $result['message_id'] ) ? $result['message_id'] : null,
					// Only the API backend's SentEmail carries a distinct
					// API id (SMTP has no such concept); absent for SMTP.
					'api_id'      => isset( $result['api_id'] ) ? $result['api_id'] : null,
					'retryable'   => false,
					'error'       => '',
					'retry_after' => null,
				);
			} catch ( Throwable $e ) {
				// A backend (or the SDK/HTTP/SMTP layer beneath it) may
				// throw anything, including Errors, not just Exceptions.
				// wp_mail() must never fatal because of it.
				$last_error = $name . ': ' . ( $e->getCode() ? $e->getCode() . ' ' : '' ) . $e->getMessage();

				// Only a known pre-submission failure permits switching providers.
				// API replays must use the same idempotency key and API transport.
				$retryable = self::is_retryable_exception( $e );
				if ( $e instanceof Euromail_Smtp_Exception ) {
					if ( $e->is_uncertain() ) {
						$uncertain     = true;
						$any_retryable = false;
						break;
					}
				} elseif ( 'smtp' === $name ) {
					$uncertain     = true;
					$any_retryable = false;
					break;
				} elseif ( 'api' === $name ) {
					$code = $e instanceof EuroMail\Exceptions\EuroMailException ? $e->getStatusCode() : null;
					if ( 401 !== $code ) {
						$uncertain     = $uncertain || ! $code || $code >= 500 || $code < 400 || 408 === $code;
						$pinned        = $uncertain ? 'api' : '';
						$any_retryable = $retryable;
						$retry_after   = self::retry_after_from_exception( $e );
						break;
					}
				}
				if ( $retryable ) {
					$any_retryable = true;
					$retry_after   = self::retry_after_from_exception( $e );
				}
			}
		}

		return array(
			'success'     => false,
			'backend'     => $pinned ? $pinned : null,
			'uncertain'   => $uncertain,
			'message_id'  => null,
			'api_id'      => null,
			'retryable'   => $any_retryable,
			'error'       => $last_error,
			'retry_after' => $retry_after,
		);
	}

	/**
	 * Classify a Throwable from a backend as worth retrying or not.
	 *
	 * @param Throwable $e Exception/Error thrown by a backend's send().
	 * @return bool
	 */
	public static function is_retryable_exception( Throwable $e ) {
		if ( EUROMAIL_SDK_LOADED && $e instanceof EuroMail\Exceptions\EuroMailException ) {
			return $e->isRetryable();
		}

		if ( $e instanceof Euromail_Smtp_Exception ) {
			return $e->is_retryable();
		}

		// The caller handles ambiguous SMTP outcomes separately.
		return true;
	}

	/**
	 * Extract a backend-provided "wait this long" hint, when there is one.
	 *
	 * @param Throwable $e Exception/Error thrown by a backend's send().
	 * @return int|null
	 */
	private static function retry_after_from_exception( Throwable $e ) {
		if ( EUROMAIL_SDK_LOADED && $e instanceof EuroMail\Exceptions\EuroMailException ) {
			return $e->getRetryAfter();
		}

		return null;
	}

	/**
	 * Update a log row, skipping gracefully when the initial insert failed
	 * (log_id 0) instead of trying to update a row that doesn't exist.
	 *
	 * @param int   $log_id Row ID returned by Euromail_Logger::create().
	 * @param array $data   Column values to change.
	 */
	private function update_log( $log_id, array $data ) {
		if ( $log_id > 0 ) {
			Euromail_Logger::update( $log_id, $data );
		}
	}

	/**
	 * The submission row holds the first recipient and the real retry key.
	 * Additional recipients are independently trackable metadata-only rows.
	 *
	 * @param int   $log_id Original log row.
	 * @param array $email Canonical message.
	 * @param array $result Accepted transport result.
	 * @param int   $attempts Number of attempts.
	 */
	public static function record_acceptance( $log_id, array $email, array $result, $attempts ) {
		if ( ! $log_id ) {
			return;
		}

		$fields = array(
			'backend'         => $result['backend'],
			'message_id'      => $result['message_id'],
			'api_id'          => $result['api_id'],
			'attempts'        => $attempts,
			'error'           => null,
			'next_attempt_at' => null,
		);
		if ( count( $result['copies'] ) > 1 ) {
			$fields['mail_to'] = $result['copies'][0]['mail_to'];
			$order_columns     = array_filter( array_intersect_key( (array) Euromail_Logger::get( $log_id ), array_flip( array( 'order_id', 'email_type' ) ) ) );
			foreach ( array_slice( $result['copies'], 1 ) as $copy ) {
				$child = Euromail_Logger::create_recipient_copy(
					$copy + $order_columns + array(
						'status'    => 'sent',
						'backend'   => 'api',
						'parent_id' => $log_id,
						'attempts'  => $attempts,
						'mail_from' => $email['from'],
						'subject'   => $email['subject'],
					)
				);
				if ( ! $child ) {
					$fields['error'] = __( 'The API accepted this submission. Some recipient tracking records could not be saved.', 'euromail-smtp-email-api' );
				}
			}
		}
		// A second API worker can finish after a webhook has already advanced
		// the submission row. Record acceptance only once; never demote a
		// receiving-server outcome back to provider acceptance.
		$where = 'api' === $result['backend'] && ! empty( $result['api_id'] ) ? array( 'api_id' => null ) : array();
		self::finalize_log( $log_id, 'sent', $email, $fields, $where );
	}

	/**
	 * Finalize a log row's transition to a terminal state ('sent' or
	 * 'failed'), applying euromail_store_body exactly once: on keeps the
	 * payload with attachment content stripped, off nulls it outright.
	 * Both the initial pre_wp_mail() attempt and Euromail_Queue's own
	 * terminal transitions call through here — this rule has already
	 * regressed independently in each of those two call sites once
	 * before, so it now lives in exactly one place.
	 *
	 * @param int    $log_id Row ID. A value <= 0 is a no-op, matching update_log().
	 * @param string $status 'sent' or 'failed'.
	 * @param array  $email  Canonical email array, for payload redaction.
	 * @param array  $fields Additional column values for this transition (backend, message_id, attempts, error, next_attempt_at, ...). Must not set 'status' or 'payload'; those are always this method's own.
	 * @param array  $where  Extra conditions for a guarded update.
	 */
	public static function finalize_log( $log_id, $status, array $email, array $fields, array $where = array() ) {
		if ( $log_id <= 0 ) {
			return;
		}

		$store_body = (bool) Euromail_Settings::get( 'euromail_store_body' );

		$fields['status']  = $status;
		$fields['payload'] = $store_body ? wp_json_encode( self::redact_payload_for_storage( $email ) ) : null;

		Euromail_Logger::update( $log_id, $fields, $where );
	}

	/**
	 * Strip attachment content (base64) from a canonical email before it is
	 * stored for an audited terminal-state row (sent or failed alike).
	 * Attachment bytes never linger in the database once a row's outcome is
	 * final; filename/content_type/path/size are kept for reference, and a
	 * resend of a row with a 'path' still on disk re-reads the bytes from
	 * there.
	 *
	 * @param array $email Canonical email array.
	 * @return array
	 */
	public static function redact_payload_for_storage( array $email ) {
		if ( ! empty( $email['attachments'] ) ) {
			$email['attachments'] = array_map(
				function ( $attachment ) {
					unset( $attachment['content'] );
					return $attachment;
				},
				$email['attachments']
			);
		}

		return $email;
	}

	/**
	 * Record a log row for an email that failed to normalize, before any
	 * backend was attempted.
	 *
	 * @param array     $atts          Raw wp_mail() arguments.
	 * @param Exception $e             The normalizer exception.
	 * @param array     $order_columns Link to a WooCommerce order, if any.
	 */
	private function log_normalize_failure( array $atts, Exception $e, array $order_columns ) {
		$to = isset( $atts['to'] ) ? $atts['to'] : '';

		Euromail_Logger::create(
			array(
				'status'          => 'failed',
				'idempotency_key' => wp_generate_uuid4(),
				'mail_from'       => '',
				'mail_to'         => is_array( $to ) ? implode( ', ', $to ) : (string) $to,
				'subject'         => isset( $atts['subject'] ) ? (string) $atts['subject'] : '',
				'error'           => $e->getMessage(),
				'attempts'        => 1,
			) + $order_columns
		);
	}

	/** Whether the selected chain can handle a test without falling back to core. */
	public function has_backends() {
		return ! empty( $this->get_backends() );
	}

	/**
	 * Build the ordered list of send backends to try, keyed by name.
	 *
	 * The primary backend is whichever `euromail_backend` selects ('api' or
	 * 'smtp'); when `euromail_fallback_enabled` is on and the other backend
	 * is configured, it's appended as a second attempt.
	 *
	 * Filterable via `euromail_backends` so tests — and the Send Test
	 * page's backend-override radio — can inject or replace the chain
	 * without touching this class.
	 *
	 * @return array<string, object> Backend name => object exposing send( array $email, string $idempotency_key ): array.
	 */
	private function get_backends() {
		$backends = array();
		$primary  = Euromail_Settings::get( 'euromail_backend' );
		$fallback = (bool) Euromail_Settings::get( 'euromail_fallback_enabled' );

		$order = ( 'smtp' === $primary ) ? array( 'smtp', 'api' ) : array( 'api', 'smtp' );

		foreach ( $order as $index => $name ) {
			$is_primary = ( 0 === $index );

			if ( ! $is_primary && ! $fallback ) {
				continue;
			}

			if ( 'api' === $name && Euromail_Settings::is_api_configured() && class_exists( 'Euromail_Api_Backend' ) ) {
				$backends['api'] = new Euromail_Api_Backend();
			} elseif ( 'smtp' === $name && Euromail_Settings::is_smtp_configured() && class_exists( 'Euromail_Smtp_Backend' ) ) {
				$backends['smtp'] = new Euromail_Smtp_Backend();
			}
		}

		/**
		 * Filters the ordered backend chain used to send an email.
		 *
		 * @param array<string, object> $backends Backend name => backend instance.
		 */
		return apply_filters( 'euromail_backends', $backends );
	}
}
