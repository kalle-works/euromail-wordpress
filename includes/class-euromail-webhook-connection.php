<?php
/**
 * Creates this site's delivery webhook on euromail.dev.
 *
 * @package Euromail
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Replaces copying a URL and a secret between two dashboards by hand.
 */
class Euromail_Webhook_Connection {

	/**
	 * Every event about an email that was sent. 'sent' is the receiving
	 * server accepting the message.
	 */
	const EVENTS = array( 'sent', 'deferred', 'bounced', 'failed', 'opened', 'clicked', 'complained' );

	/** Option holding the Unix time of the last correctly signed request. */
	const LAST_RECEIVED_OPTION = 'euromail_webhook_last_received';

	/** Minimum time between writes of LAST_RECEIVED_OPTION. */
	const RECORD_INTERVAL = 60;

	/** Address euromail.dev must call. */
	public static function url() {
		return rest_url( 'euromail/v1/webhook' );
	}

	/** Whether the secret is set in wp-config.php, where it cannot be replaced. */
	public static function is_locked() {
		return defined( 'EUROMAIL_WEBHOOK_SECRET' ) && '' !== EUROMAIL_WEBHOOK_SECRET;
	}

	/** Note that a signed request got through, at most once a minute. */
	public static function record_received() {
		if ( time() - self::last_received() >= self::RECORD_INTERVAL ) {
			update_option( self::LAST_RECEIVED_OPTION, time(), false );
		}
	}

	/**
	 * @return int Unix time, or 0 if nothing has arrived with the current secret.
	 */
	public static function last_received() {
		return (int) get_option( self::LAST_RECEIVED_OPTION, 0 );
	}

	/**
	 * Create a webhook for this site, save its secret and ask for a test
	 * event. The service shows a secret only once, so an earlier webhook for
	 * the same address is replaced.
	 *
	 * @return true|WP_Error
	 */
	public static function connect() {
		if ( self::is_locked() ) {
			return new WP_Error( 'euromail_webhook_locked', __( 'The webhook secret is defined in wp-config.php. Remove it there to connect automatically.', 'euromail-smtp-email-api' ) );
		}

		if ( ! EUROMAIL_SDK_LOADED || ! Euromail_Settings::is_api_configured() ) {
			return new WP_Error( 'euromail_webhook_no_api', __( 'Save a Euromail API key first.', 'euromail-smtp-email-api' ) );
		}

		try {
			$webhooks = self::client()->webhooks;
			$previous = self::existing_ids( $webhooks );
			$created  = self::replace( $webhooks, $previous );
		} catch ( EuroMail\Exceptions\AuthenticationException $e ) {
			return new WP_Error( 'euromail_webhook_scope', __( 'This API key cannot manage webhooks. Use a key with the webhooks:manage permission, or add the webhook in the Euromail dashboard.', 'euromail-smtp-email-api' ) );
		} catch ( Throwable $e ) {
			/* translators: %s: error message from the Euromail API */
			return new WP_Error( 'euromail_webhook_failed', sprintf( __( 'Euromail could not create the webhook: %s', 'euromail-smtp-email-api' ), $e->getMessage() ) );
		}

		if ( empty( $created['id'] ) || empty( $created['secret'] ) ) {
			return new WP_Error( 'euromail_webhook_failed', __( 'Euromail did not return a webhook secret. Add the webhook in the Euromail dashboard.', 'euromail-smtp-email-api' ) );
		}

		update_option( 'euromail_webhook_secret', $created['secret'] );
		delete_option( self::LAST_RECEIVED_OPTION );

		// The connection already works. Neither step below may undo it.
		foreach ( $previous as $id ) {
			try {
				$webhooks->delete( $id );
			} catch ( Throwable $e ) {
				continue;
			}
		}
		try {
			$webhooks->test( $created['id'] );
		} catch ( Throwable $e ) {
			return true;
		}

		return true;
	}

	/**
	 * Create the new webhook before removing any earlier one, so a failure
	 * leaves a working connection alone. A plan at its webhook limit has no
	 * room for both, so there one earlier webhook makes way.
	 *
	 * @param object   $webhooks SDK webhooks resource.
	 * @param string[] $previous Earlier webhooks for this address. A removed ID is taken off the list.
	 * @return array
	 * @throws EuroMail\Exceptions\ValidationException When the service refuses the webhook.
	 */
	private static function replace( $webhooks, array &$previous ) {
		$params = array(
			'url'    => self::url(),
			'events' => self::EVENTS,
		);

		try {
			return $webhooks->create( $params );
		} catch ( EuroMail\Exceptions\ValidationException $e ) {
			if ( ! $previous || false === stripos( $e->getMessage(), 'webhook limit' ) ) {
				throw $e;
			}
			$webhooks->delete( array_shift( $previous ) );
			return $webhooks->create( $params );
		}
	}

	/**
	 * @param object $webhooks SDK webhooks resource.
	 * @return string[] IDs of webhooks that already call this site.
	 */
	private static function existing_ids( $webhooks ) {
		$ids = array();
		foreach ( $webhooks->iterate( array( 'per_page' => 100 ) ) as $webhook ) {
			// created_for marks a webhook that belongs to an inbound route.
			if ( is_array( $webhook ) && ! empty( $webhook['id'] ) && empty( $webhook['created_for'] ) &&
				self::url() === ( $webhook['url'] ?? '' ) ) {
				$ids[] = (string) $webhook['id'];
			}
		}

		return $ids;
	}

	/** @return object SDK client. */
	private static function client() {
		/**
		 * Filters the SDK client used to connect the webhook, letting tests
		 * inject a fake client instead of making a real network request.
		 *
		 * @param object|null $client Default null.
		 */
		$client = apply_filters( 'euromail_webhook_connection_client', null );

		return $client ? $client : new EuroMail\Client(
			Euromail_Settings::get( 'euromail_api_key' ),
			array(
				'transport'   => new Euromail_Wp_Transport(),
				'base_url'    => Euromail_Settings::get( 'euromail_api_base_url' ),
				'max_retries' => 0,
			)
		);
	}
}
