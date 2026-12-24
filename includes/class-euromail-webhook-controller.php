<?php
/**
 * REST receiver for euromail.dev delivery event webhooks.
 *
 * @package Euromail
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers POST /wp-json/euromail/v1/webhook and applies incoming delivery
 * events (sent/deferred/bounced/failed/opened/clicked/complained) to the
 * matching log row.
 */
class Euromail_Webhook_Controller {

	/** Allow a short race between API acceptance and the local log write. */
	const UNMATCHED_RETRY_WINDOW = 120;

	/**
	 * Hook into WordPress.
	 */
	public function init() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the webhook REST route.
	 */
	public function register_routes() {
		register_rest_route(
			'euromail/v1',
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => '__return_true', // Authenticated via the signature header, not WordPress capabilities.
			)
		);
	}

	/**
	 * Handle an incoming webhook request.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function handle( WP_REST_Request $request ) {
		$secret = (string) Euromail_Settings::get( 'euromail_webhook_secret' );

		if ( '' === $secret ) {
			return new WP_REST_Response(
				array( 'message' => __( 'Euromail: no webhook secret configured.', 'euromail-smtp-email-api' ) ),
				501
			);
		}

		/**
		 * Filters whether the Euromail SDK is considered loaded, for this
		 * check only. Defaults to the real EUROMAIL_SDK_LOADED constant;
		 * lets tests exercise the "SDK unavailable" path without needing
		 * to redefine that load-time constant.
		 *
		 * @param bool $sdk_loaded Default EUROMAIL_SDK_LOADED.
		 */
		if ( ! apply_filters( 'euromail_webhook_sdk_loaded', EUROMAIL_SDK_LOADED ) ) {
			// Distinct from an invalid signature (401): the secret is
			// configured, but there is no way to verify anything against
			// it, so this is a server misconfiguration the sender should
			// retry, not a rejected/untrusted request.
			return new WP_REST_Response(
				array( 'message' => __( 'Euromail: the Euromail SDK is not installed; cannot verify webhook signatures.', 'euromail-smtp-email-api' ) ),
				503
			);
		}

		$body      = (string) $request->get_body();
		$signature = (string) $request->get_header( 'X-Euromail-Signature' );

		if ( '' === $signature || ! EuroMail\Webhooks\WebhookSignature::verify( $body, $signature, $secret, 300 ) ) {
			return new WP_REST_Response(
				array( 'message' => __( 'Euromail: invalid webhook signature.', 'euromail-smtp-email-api' ) ),
				401
			);
		}

		Euromail_Webhook_Connection::record_received();

		$payload = json_decode( $body, true );

		if ( ! is_array( $payload ) ) {
			// Correctly signed but unparseable body: nothing to apply, but
			// the signature was genuine, so this is not the sender's fault
			// to retry over.
			return new WP_REST_Response( array( 'received' => true ), 200 );
		}

		// The event type MUST come from the signed body, never from the
		// X-Euromail-Event header: the header is not covered by the HMAC
		// signature, so a party able to intercept/replay a genuinely signed
		// request could otherwise swap in an arbitrary header value (e.g.
		// turning a signed 'delivered' event into a forged 'complained'
		// one) without invalidating the signature. The header may still be
		// used for logging/diagnostics, never for deciding anything.
		$event_type = isset( $payload['event'] ) ? sanitize_key( (string) $payload['event'] ) : '';

		$api_id = isset( $payload['email_id'] ) ? (string) $payload['email_id'] : '';

		if ( '' === $api_id ) {
			return new WP_REST_Response( array( 'received' => true ), 200 );
		}

		$row = Euromail_Logger::get_by_api_id( $api_id );

		if ( ! $row ) {
			return $this->handle_unmatched_event( $payload, $signature );
		}

		$event = array(
			'type'      => $event_type,
			'timestamp' => $payload['timestamp'] ?? current_time( 'mysql' ),
			'raw'       => $payload,
		);
		if ( ! Euromail_Logger::merge_delivery_events( $row, Euromail_Delivery_Event::row_status( $event ), array( $event ) ) ) {
			return new WP_REST_Response(
				array( 'message' => __( 'Euromail: could not save this delivery update. Please retry.', 'euromail-smtp-email-api' ) ),
				503
			);
		}

		return new WP_REST_Response( array( 'received' => true ), 200 );
	}

	/**
	 * EuroMail signs every attempt afresh. Use the original event time to
	 * bound retries. Older producers without timestamps get a first-seen cap.
	 *
	 * @param array  $payload Signed event.
	 * @param string $signature Verified signature header.
	 * @return WP_REST_Response
	 */
	private function handle_unmatched_event( array $payload, $signature ) {
		// Every current event carries the metadata of its send, null if there
		// was none. Asking for a retry of mail this site did not send would
		// count as failures, and ten in a row deactivate the webhook.
		if ( array_key_exists( 'metadata', $payload ) && ! self::is_own_metadata( $payload['metadata'] ) ) {
			return new WP_REST_Response( array( 'received' => true ), 200 );
		}

		$now      = time();
		$occurred = isset( $payload['timestamp'] ) && is_string( $payload['timestamp'] ) ? strtotime( $payload['timestamp'] ) : false;
		if ( ! $occurred || $occurred > $now ) {
			$key      = 'euromail_first_' . hash( 'sha256', wp_json_encode( $payload ) );
			$occurred = get_transient( $key );
			if ( false === $occurred ) {
				$occurred = preg_match( '/(?:^|,)\s*t=(\d+)/', $signature, $matches ) ? min( $now, (int) $matches[1] ) : $now;
				set_transient( $key, $occurred, DAY_IN_SECONDS );
			}
		}

		if ( $now - $occurred < self::UNMATCHED_RETRY_WINDOW ) {
			return new WP_REST_Response(
				array( 'message' => __( 'Euromail: no matching log row yet. Please retry.', 'euromail-smtp-email-api' ) ),
				503
			);
		}
		return new WP_REST_Response( array( 'received' => true ), 200 );
	}

	/**
	 * Whether this site attached the metadata when it sent the message.
	 *
	 * @param mixed $metadata Metadata from a signed event.
	 * @return bool
	 */
	private static function is_own_metadata( $metadata ) {
		return is_array( $metadata ) &&
			is_string( $metadata['source'] ?? null ) && 0 === strcasecmp( 'WordPress', $metadata['source'] ) &&
			is_string( $metadata['site'] ?? null ) && untrailingslashit( $metadata['site'] ) === untrailingslashit( home_url() );
	}
}
