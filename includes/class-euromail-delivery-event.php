<?php
/**
 * Reads delivery events the way euromail.dev reports them.
 *
 * @package Euromail
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Webhooks and GET /v1/emails/{id} describe the same moments with different
 * field names. This class is the one place that knows both shapes. Stored
 * events keep the service's own payload under 'raw'.
 */
class Euromail_Delivery_Event {

	/**
	 * A webhook and an API record of one moment are written separately, so
	 * their timestamps can differ by a little.
	 */
	const SAME_MOMENT_SECONDS = 5;

	/**
	 * Translate a service event or status into this log's vocabulary.
	 *
	 * The service says 'sent' when the receiving mail server has accepted the
	 * message, and never sends a separate 'delivered'. In this log 'sent'
	 * only means that the sending service took the message.
	 *
	 * @param string $type Event type or email status from the service.
	 * @return string
	 */
	public static function log_status( $type ) {
		$map = array(
			'sent'     => 'delivered',
			'rejected' => 'failed',
		);

		return $map[ $type ] ?? $type;
	}

	/**
	 * The status an event gives its log row. Empty for a CC or BCC copy: it
	 * shares the message ID, but the row belongs to the To recipient.
	 *
	 * @param array $event Stored event.
	 * @return string
	 */
	public static function row_status( array $event ) {
		return '' === self::copy_type( $event ) ? self::log_status( self::type( $event ) ) : '';
	}

	/**
	 * Event type without the cc_/bcc_ prefix the API uses for copies.
	 *
	 * @param array $event Stored event.
	 * @return string
	 */
	public static function type( array $event ) {
		return (string) preg_replace( '/^b?cc_/', '', self::text( $event, 'type' ) );
	}

	/**
	 * @param array $event Stored event.
	 * @return string 'cc', 'bcc', or empty for the To recipient.
	 */
	public static function copy_type( array $event ) {
		if ( preg_match( '/^(b?cc)_/', self::text( $event, 'type' ), $matches ) ) {
			return $matches[1];
		}

		$kind = self::text( self::raw( $event ), 'recipient_type' );
		return in_array( $kind, array( 'cc', 'bcc' ), true ) ? $kind : '';
	}

	/**
	 * Address of the CC or BCC recipient a copy event is about.
	 *
	 * @param array $event Stored event.
	 * @return string
	 */
	public static function copy_recipient( array $event ) {
		if ( '' === self::copy_type( $event ) ) {
			return '';
		}

		$raw    = self::raw( $event );
		$nested = isset( $raw['raw_payload'] ) && is_array( $raw['raw_payload'] ) ? $raw['raw_payload'] : array();
		return self::first( $nested + $raw, array( 'recipient', 'to' ) );
	}

	/**
	 * What the receiving server or the service said about this event.
	 *
	 * @param array $event Stored event.
	 * @return string Empty when no explanation was recorded.
	 */
	public static function detail( array $event ) {
		$raw = self::raw( $event );

		switch ( self::type( $event ) ) {
			case 'sent':
			case 'delivered':
				return self::first( $raw, array( 'smtp_response' ) );
			case 'clicked':
				return self::first( $raw, array( 'link_url' ) );
			case 'bounced':
			case 'failed':
			case 'rejected':
			case 'deferred':
				return self::first( $raw, array( 'diagnostic_code', 'reason' ) );
			default:
				return '';
		}
	}

	/**
	 * @param array $event Stored event.
	 * @return string Translated name for the timeline.
	 */
	public static function label( array $event ) {
		$labels = array(
			'queued'       => __( 'Queued by Euromail', 'euromail-smtp-email-api' ),
			'processing'   => __( 'Sending started', 'euromail-smtp-email-api' ),
			'sent'         => __( 'Accepted by the receiving server', 'euromail-smtp-email-api' ),
			'delivered'    => __( 'Accepted by the receiving server', 'euromail-smtp-email-api' ),
			'deferred'     => __( 'Delayed, will be tried again', 'euromail-smtp-email-api' ),
			'bounced'      => __( 'Bounced', 'euromail-smtp-email-api' ),
			'failed'       => __( 'Failed', 'euromail-smtp-email-api' ),
			'rejected'     => __( 'Not sent', 'euromail-smtp-email-api' ),
			'opened'       => __( 'Opened', 'euromail-smtp-email-api' ),
			'opened_proxy' => __( 'Images loaded by a mail provider', 'euromail-smtp-email-api' ),
			'clicked'      => __( 'Clicked', 'euromail-smtp-email-api' ),
			'complained'   => __( 'Marked as spam', 'euromail-smtp-email-api' ),
			'unsubscribed' => __( 'Unsubscribed', 'euromail-smtp-email-api' ),
		);
		$type   = self::type( $event );

		return $labels[ $type ] ?? $type;
	}

	/**
	 * @param array $event Stored event.
	 * @return string Time in the site's timezone, or the value as received.
	 */
	public static function local_time( array $event ) {
		$value = self::text( $event, 'timestamp' );
		$time  = self::time( $event );

		return $time ? wp_date( 'Y-m-d H:i:s', $time ) : $value;
	}

	/**
	 * Order events by when they happened, since webhooks can arrive late.
	 *
	 * @param array $events Stored events.
	 * @return array
	 */
	public static function chronological( array $events ) {
		$keyed = array();
		foreach ( array_values( array_filter( $events, 'is_array' ) ) as $index => $event ) {
			$keyed[] = array( self::time( $event ), $index, $event );
		}
		// PHP 7.4 does not keep equal elements in order without the index.
		usort(
			$keyed,
			function ( $a, $b ) {
				return array( $a[0], $a[1] ) <=> array( $b[0], $b[1] );
			}
		);

		return array_column( $keyed, 2 );
	}

	/**
	 * Whether two records describe one event for one recipient.
	 *
	 * @param array $a Stored event.
	 * @param array $b Stored event.
	 * @return bool
	 */
	public static function same( array $a, array $b ) {
		if ( self::log_status( self::type( $a ) ) !== self::log_status( self::type( $b ) ) ||
			self::copy_type( $a ) !== self::copy_type( $b ) ||
			0 !== strcasecmp( self::copy_recipient( $a ), self::copy_recipient( $b ) ) ||
			self::first( self::raw( $a ), array( 'link_url' ) ) !== self::first( self::raw( $b ), array( 'link_url' ) ) ) {
			return false;
		}

		if ( self::text( $a, 'timestamp' ) === self::text( $b, 'timestamp' ) ) {
			return true;
		}

		$first  = self::time( $a );
		$second = self::time( $b );
		return $first && $second && abs( $first - $second ) <= self::SAME_MOMENT_SECONDS;
	}

	/**
	 * Why the To recipient did not get the message, from the latest event
	 * that says so.
	 *
	 * @param array $events Stored events.
	 * @return string
	 */
	public static function failure_reason( array $events ) {
		foreach ( array_reverse( self::chronological( $events ) ) as $event ) {
			if ( in_array( self::row_status( $event ), array( 'bounced', 'failed' ), true ) && '' !== self::detail( $event ) ) {
				return self::detail( $event );
			}
		}

		return '';
	}

	/**
	 * @param array $event Stored event.
	 * @return int Unix time, or 0 if unreadable.
	 */
	private static function time( array $event ) {
		return (int) strtotime( self::text( $event, 'timestamp' ) );
	}

	/**
	 * @param array $event Stored event.
	 * @return array Service payload.
	 */
	private static function raw( array $event ) {
		return isset( $event['raw'] ) && is_array( $event['raw'] ) ? $event['raw'] : array();
	}

	/**
	 * @param array    $source Data to read.
	 * @param string[] $keys   Candidate keys, best first.
	 * @return string First non-empty value.
	 */
	private static function first( array $source, array $keys ) {
		foreach ( $keys as $key ) {
			if ( '' !== self::text( $source, $key ) ) {
				return self::text( $source, $key );
			}
		}

		return '';
	}

	/**
	 * @param array  $source Data to read.
	 * @param string $key    Key.
	 * @return string
	 */
	private static function text( array $source, $key ) {
		return isset( $source[ $key ] ) && is_scalar( $source[ $key ] ) ? (string) $source[ $key ] : '';
	}
}
