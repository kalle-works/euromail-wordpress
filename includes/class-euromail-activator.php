<?php
/**
 * Runs on plugin activation.
 *
 * @package Euromail
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates the delivery log table and records the schema version.
 */
class Euromail_Activator {

	/**
	 * Current database schema version.
	 *
	 * @var string
	 */
	const DB_VERSION = '1.4.0';

	/**
	 * Activation entry point.
	 */
	public static function activate() {
		self::upgrade();
		self::schedule_retention_pruning();
		self::schedule_retry_queue();
	}

	/**
	 * Bring the log up to the current version. Safe to repeat.
	 */
	public static function upgrade() {
		global $wpdb;

		self::create_log_table();
		$table   = Euromail_Logger::table_name();
		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// If ALTER TABLE failed, keep logging without order metadata on the
		// old schema. Retry the upgrade on a later request.
		if ( ! in_array( 'order_id', $columns, true ) || ! in_array( 'email_type', $columns, true ) ) {
			return;
		}

		Euromail_Logger::promote_confirmed_rows();
		update_option( 'euromail_db_version', self::DB_VERSION );
	}

	/**
	 * Schedule the daily log-retention pruning cron event, if not already scheduled.
	 */
	private static function schedule_retention_pruning() {
		if ( ! wp_next_scheduled( 'euromail_prune_logs' ) ) {
			wp_schedule_event( time(), 'daily', 'euromail_prune_logs' );
		}
	}

	/**
	 * Schedule the retry-queue cron event, if not already scheduled. The
	 * euromail_minutely schedule itself is registered unconditionally in
	 * the main plugin file, not here, so it's always available by the time
	 * this runs.
	 */
	private static function schedule_retry_queue() {
		if ( ! wp_next_scheduled( 'euromail_process_retry_queue' ) ) {
			wp_schedule_event( time(), 'euromail_minutely', 'euromail_process_retry_queue' );
		}
	}

	/**
	 * Create (or upgrade) the {$wpdb->prefix}euromail_log table via dbDelta().
	 * Reached through upgrade(), from activate() and from Euromail_Plugin's
	 * runtime migration guard for a site updated in place (no
	 * deactivate/reactivate cycle). dbDelta() only adds what's missing, so calling it
	 * again on an already-current table is a safe no-op.
	 */
	public static function create_log_table() {
		global $wpdb;

		$table_name      = $wpdb->prefix . 'euromail_log';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'sending',
			backend VARCHAR(10) DEFAULT NULL,
			message_id VARCHAR(255) DEFAULT NULL,
			api_id VARCHAR(64) DEFAULT NULL,
			parent_id BIGINT UNSIGNED DEFAULT NULL,
			order_id BIGINT UNSIGNED DEFAULT NULL,
			email_type VARCHAR(100) DEFAULT NULL,
			api_context CHAR(64) DEFAULT NULL,
			retry_until BIGINT UNSIGNED DEFAULT NULL,
			idempotency_key CHAR(36) NOT NULL,
			mail_from VARCHAR(255) NOT NULL DEFAULT '',
			mail_to TEXT NOT NULL,
			subject TEXT NOT NULL,
			payload LONGTEXT DEFAULT NULL,
			attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
			next_attempt_at DATETIME DEFAULT NULL,
			error TEXT DEFAULT NULL,
			events LONGTEXT DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY status (status),
			KEY message_id (message_id),
			KEY api_id (api_id),
			KEY order_id (order_id),
			UNIQUE KEY idempotency_key (idempotency_key),
			KEY next_attempt_at (next_attempt_at)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}
}
