<?php
/**
 * Reads and writes rows in the delivery log table.
 *
 * @package Euromail
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thin wrapper around the {$wpdb->prefix}euromail_log table.
 */
class Euromail_Logger {

	/**
	 * Full, prefixed log table name.
	 *
	 * @return string
	 */
	public static function table_name() {
		global $wpdb;

		return $wpdb->prefix . 'euromail_log';
	}

	/**
	 * Insert a new log row.
	 *
	 * @param array $data Column values. Any column not provided falls back to its default.
	 * @return int Inserted row ID, or 0 on failure. Never trust a stale
	 *              $wpdb->insert_id from a previous successful insert in the
	 *              same request; the insert's own return value is checked.
	 */
	public static function create( array $data ) {
		global $wpdb;

		$now = current_time( 'mysql' );

		$defaults = array(
			'created_at'      => $now,
			'retry_until'     => time() + 7 * DAY_IN_SECONDS - 10 * MINUTE_IN_SECONDS,
			'updated_at'      => $now,
			'status'          => 'sending',
			'backend'         => null,
			'message_id'      => null,
			'api_id'          => null,
			'idempotency_key' => wp_generate_uuid4(),
			'mail_from'       => '',
			'mail_to'         => '',
			'subject'         => '',
			'payload'         => null,
			'attempts'        => 0,
			'next_attempt_at' => null,
			'error'           => null,
			'events'          => null,
		);

		$row = array_merge( $defaults, $data );

		$inserted = $wpdb->insert( self::table_name(), $row );

		return $inserted ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Record an additional API recipient exactly once per submission. A stale
	 * worker may replay the same API acceptance after the other recipients
	 * were recorded but before the submission row was finalized.
	 *
	 * @param array $data Metadata-only child row, including parent_id and api_id.
	 * @return int Existing or new child row ID, or 0 on failure.
	 */
	public static function create_recipient_copy( array $data ) {
		$parent_id = (int) $data['parent_id'];
		$api_id    = (string) $data['api_id'];
		$existing  = self::recipient_copy_id( $parent_id, $api_id );

		if ( $existing ) {
			// Includes older rows with random keys. Never replace webhook state.
			return $existing;
		}

		// Metadata-only copies are never submitted to a transport. Use a
		// reserved, deterministic key (36 characters) so the existing unique
		// index arbitrates concurrent inserts without a schema migration.
		$data['idempotency_key'] = 'copy:' . substr( hash( 'sha256', $parent_id . ':' . $api_id ), 0, 31 );

		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		try {
			$created = self::create( $data );
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}

		// If another writer won the insert, accept only the matching child,
		// not an unrelated row that happened to have the same key.
		return $created ? $created : self::recipient_copy_id( $parent_id, $api_id );
	}

	/**
	 * Find a previously recorded recipient, including rows from old versions.
	 *
	 * @param int    $parent_id Submission row ID.
	 * @param string $api_id    Recipient's API acceptance ID.
	 * @return int
	 */
	private static function recipient_copy_id( $parent_id, $api_id ) {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM ' . self::table_name() . ' WHERE parent_id = %d AND api_id = %s LIMIT 1', $parent_id, $api_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		);
	}

	/**
	 * Update an existing log row. Always bumps updated_at. A no-op (never
	 * touches the database) for id 0, since that means the row was never
	 * created in the first place.
	 *
	 * @param int   $id    Row ID.
	 * @param array $data  Column values to change.
	 * @param array $where Extra conditions for a guarded update.
	 * @return bool
	 */
	public static function update( $id, array $data, array $where = array() ) {
		$id = (int) $id;

		if ( $id <= 0 ) {
			return false;
		}

		global $wpdb;

		$data['updated_at'] = current_time( 'mysql' );

		return false !== $wpdb->update( self::table_name(), $data, array( 'id' => $id ) + $where );
	}

	/**
	 * Fetch a single log row.
	 *
	 * @param int $id Row ID.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . self::table_name() . ' WHERE id = %d', (int) $id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);

		return $row ? $row : null;
	}

	/**
	 * Permanently delete a log row.
	 *
	 * @param int $id Row ID.
	 * @return bool
	 */
	public static function delete( $id ) {
		global $wpdb;

		return false !== $wpdb->delete( self::table_name(), array( 'id' => (int) $id ), array( '%d' ) );
	}

	/**
	 * Fetch a single log row by the euromail.dev API's own id for the send
	 * (SentEmail::$id — distinct from message_id) — how a webhook event
	 * identifies which email it belongs to.
	 *
	 * @param string $api_id API id.
	 * @return array|null
	 */
	public static function get_by_api_id( $api_id ) {
		global $wpdb;

		if ( '' === (string) $api_id ) {
			return null;
		}

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . self::table_name() . ' WHERE api_id = %s LIMIT 1', (string) $api_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);

		return $row ? $row : null;
	}

	/**
	 * IDs of rows due for a retry attempt, oldest-touched first: a
	 * 'queued' row whose next_attempt_at is due, OR a 'sending' row that
	 * has been stuck there since before $stale_sending_before — its
	 * worker crashed mid-send (a fatal error, a killed process, a server
	 * restart) without ever reaching a terminal state or getting claimed
	 * back to 'queued', so it would otherwise sit invisible forever.
	 *
	 * @param int    $limit                Maximum number of IDs to return.
	 * @param string $now                  MySQL datetime to compare next_attempt_at against; defaults to now.
	 * @param string $stale_sending_before MySQL datetime; a 'sending' row last touched at or before this is considered stale. Defaults to $now.
	 * @return int[]
	 */
	public static function due_queue_ids( $limit, $now = null, $stale_sending_before = null ) {
		global $wpdb;

		if ( null === $now ) {
			$now = current_time( 'mysql' );
		}

		if ( null === $stale_sending_before ) {
			$stale_sending_before = $now;
		}

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM ' . self::table_name() . ' WHERE ( status = %s AND next_attempt_at <= %s ) OR ( status = %s AND updated_at <= %s ) ORDER BY updated_at ASC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
				'queued',
				$now,
				'sending',
				$stale_sending_before,
				(int) $limit
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * Atomically claim a row for processing by flipping its status to
	 * 'sending': either a 'queued' row (the normal case), or a 'sending'
	 * row that has been stale since before $stale_sending_before (a
	 * crashed worker's abandoned claim, reclaimed by a later run). Only
	 * one concurrent caller can win this for a given row — the UPDATE's
	 * WHERE clause is re-checked against the row's current committed
	 * state, so a second caller (an overlapping cron run, a manual
	 * `wp cron event run` racing the schedule, another process that
	 * reclaimed this same stale row microseconds earlier) affects zero
	 * rows and knows to back off.
	 *
	 * @param int         $id                   Row ID.
	 * @param string|null $stale_sending_before MySQL datetime; a 'sending' row last touched at or before this may be reclaimed. Omit to claim only queued rows.
	 * @return bool True if this call claimed the row.
	 */
	public static function claim_for_retry( $id, $stale_sending_before = null ) {
		global $wpdb;

		if ( null === $stale_sending_before ) {
			return 1 === $wpdb->update(
				self::table_name(),
				array(
					'status'     => 'sending',
					'updated_at' => current_time( 'mysql' ),
				),
				array(
					'id'     => (int) $id,
					'status' => 'queued',
				)
			);
		}

		$affected = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table_name() . " SET status = 'sending', updated_at = %s WHERE id = %d AND ( ( status = 'queued' AND next_attempt_at <= %s ) OR ( status = 'sending' AND updated_at <= %s ) )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
				current_time( 'mysql' ),
				(int) $id,
				current_time( 'mysql' ),
				$stale_sending_before
			)
		);

		return 1 === $affected;
	}

	/**
	 * Reset the budget only if the row is still the one the administrator read.
	 *
	 * @param array $row   Snapshot before loading any attachment files.
	 * @param array $email Complete retry payload.
	 * @param bool $allow_retry May this attempt store content for recovery?
	 * @return bool Whether the caller now owns this attempt.
	 */
	public static function claim_manual_resend( array $row, array $email, $allow_retry ) {
		global $wpdb;

		if ( ! empty( $row['api_id'] ) || ! in_array( $row['status'], array( 'failed', 'queued' ), true ) ) {
			return false;
		}

		$payload = $allow_retry ? wp_json_encode( $email ) : null;
		if ( false === $payload ) {
			return false;
		}

		$now = current_time( 'mysql' );
		return 1 === $wpdb->update(
			self::table_name(),
			array(
				'status'          => 'sending',
				'attempts'        => 0,
				'backend'         => 'queued' === $row['status'] && 'api' === $row['backend'] ? 'api' : null,
				'error'           => null,
				'updated_at'      => $now,
				'next_attempt_at' => null,
				'payload'         => $payload,
			),
			array(
				'id'         => $row['id'],
				'status'     => $row['status'],
				'updated_at' => $row['updated_at'],
				'attempts'   => $row['attempts'],
				'api_id'     => null,
			)
		);
	}

	/**
	 * Serialize webhook and manual refresh writes. Do any network I/O before
	 * taking the lock, then merge against the latest committed row.
	 *
	 * @param array  $row Original row.
	 * @param string $status Incoming delivery status.
	 * @param array  $events Incoming timeline entries.
	 * @return bool
	 */
	public static function merge_delivery_events( array $row, $status, array $events ) {
		$lock_key = 'euromail_log_' . $row['id'];

		/**
		 * Filters the callable used to acquire the per-row lock. Returning
		 * a non-null callable overrides the real MySQL GET_LOCK() call,
		 * letting tests exercise the lock-timeout path without real
		 * concurrency.
		 *
		 * @param callable|null $acquire Default null (real GET_LOCK()). Callable signature: function( string $key ): bool.
		 */
		$acquire = apply_filters( 'euromail_webhook_lock_acquire', null );

		if ( null === $acquire ) {
			$acquire = array( self::class, 'acquire_named_lock' );
		}

		/**
		 * Filters the callable used to release the per-row lock. See
		 * euromail_webhook_lock_acquire.
		 *
		 * @param callable|null $release Default null (real RELEASE_LOCK()). Callable signature: function( string $key ): void.
		 */
		$release = apply_filters( 'euromail_webhook_lock_release', null );

		if ( null === $release ) {
			$release = array( self::class, 'release_named_lock' );
		}

		if ( ! call_user_func( $acquire, $lock_key ) ) {
			return false;
		}

		try {
			$current = self::get( $row['id'] );
			if ( ! $current || $current['api_id'] !== $row['api_id'] ) {
				return false;
			}
			$local   = json_decode( (string) $current['events'], true );
			$merged  = self::merge_events( is_array( $local ) ? $local : array(), $events );
			$encoded = wp_json_encode( $merged );
			return false !== $encoded && self::update(
				$row['id'],
				array(
					'status' => Euromail_Status_Promoter::promote( $current['status'], $status ),
					'events' => $encoded,
				)
			);
		} finally {
			call_user_func( $release, $lock_key );
		}
	}

	/**
	 * Acquire a MySQL named lock. The real (non-test) implementation.
	 *
	 * @param string $key Lock key.
	 * @return bool
	 */
	public static function acquire_named_lock( $key ) {
		global $wpdb;

		return 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $key, 2 ) );
	}

	/**
	 * Release a MySQL named lock. The real (non-test) implementation.
	 *
	 * @param string $key Lock key.
	 */
	public static function release_named_lock( $key ) {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
	}

	/**
	 * Merge incoming events into the existing timeline without ever dropping
	 * a recorded one. The webhook and the API can report the same event. The
	 * record that explains it is kept.
	 *
	 * @param array $local_events    Row's existing decoded events.
	 * @param array $incoming_events Newly received events.
	 * @return array
	 */
	private static function merge_events( array $local_events, array $incoming_events ) {
		$merged = array_values( array_filter( $local_events, 'is_array' ) );

		foreach ( $incoming_events as $incoming ) {
			foreach ( $merged as $index => $existing ) {
				if ( Euromail_Delivery_Event::same( $existing, $incoming ) ) {
					if ( '' === Euromail_Delivery_Event::detail( $existing ) && '' !== Euromail_Delivery_Event::detail( $incoming ) ) {
						$merged[ $index ] = $incoming;
					}
					continue 2;
				}
			}

			$merged[] = $incoming;
		}

		return $merged;
	}

	/**
	 * Correct API rows that earlier versions left at 'sent' although the
	 * service had reported the receiving server's acceptance. That event is
	 * only ever sent for the To recipient.
	 */
	public static function promote_confirmed_rows() {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table_name() . " SET status = 'delivered' WHERE status = 'sent' AND backend = 'api' AND events LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
				'%' . $wpdb->esc_like( '"type":"sent"' ) . '%'
			)
		);
	}
}
