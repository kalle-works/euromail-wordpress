<?php
/**
 * Tells an administrator that recent mail did not go through.
 *
 * @package Euromail
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A count in the Euromail menu, and a notice on the Dashboard and the
 * plugin's own pages. Each administrator clears it for themselves by opening
 * the log or marking the failures as seen.
 */
class Euromail_Failure_Notice {

	/** Outcomes that need someone to look. 'unknown' may have been accepted. */
	const STATUSES = array( 'failed', 'bounced', 'unknown' );

	/** Older failures are left to the log. */
	const WINDOW = 7 * DAY_IN_SECONDS;

	/** Per-user, per-site option with the time the failures were last seen. */
	const SEEN_OPTION = 'euromail_failures_seen';

	/**
	 * Failure counts by status, read once per request.
	 *
	 * @var array<string,int>|null
	 */
	private $counts;

	/** Hook into WordPress. */
	public function init() {
		add_action( 'admin_menu', array( $this, 'add_menu_count' ), 20 );
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'admin_post_euromail_failures_seen', array( $this, 'handle_mark_seen' ) );
		add_action( 'current_screen', array( $this, 'maybe_mark_seen' ) );
	}

	/**
	 * Failures the current administrator has not seen.
	 *
	 * @return array<string,int> Count by status, without zeros.
	 */
	public function counts() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return array();
		}

		if ( null === $this->counts ) {
			global $wpdb;

			// The log stores site time, so compare in site time.
			$since = max( (int) get_user_option( self::SEEN_OPTION ), time() - self::WINDOW );
			$rows  = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT status, COUNT(*) AS quantity FROM ' . Euromail_Logger::table_name() . ' WHERE status IN (%s, %s, %s) AND updated_at >= %s GROUP BY status', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
					self::STATUSES[0],
					self::STATUSES[1],
					self::STATUSES[2],
					get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $since ) )
				)
			);

			$this->counts = array();
			foreach ( (array) $rows as $row ) {
				$this->counts[ $row->status ] = (int) $row->quantity;
			}
		}

		return $this->counts;
	}

	/** Add the number of unseen failures to the Euromail and Log menu items. */
	public function add_menu_count() {
		global $menu, $submenu;

		$total = array_sum( $this->counts() );
		if ( ! $total ) {
			return;
		}

		$bubble = sprintf(
			' <span class="awaiting-mod"><span aria-hidden="true">%1$s</span><span class="screen-reader-text">%2$s</span></span>',
			esc_html( number_format_i18n( $total ) ),
			/* translators: %s: number of emails */
			esc_html( sprintf( _n( '%s email needs attention', '%s emails need attention', $total, 'euromail-smtp-email-api' ), number_format_i18n( $total ) ) )
		);

		// WordPress has no function for changing a registered menu title.
		foreach ( (array) $menu as $index => $item ) {
			if ( 'euromail' === ( $item[2] ?? '' ) ) {
				$menu[ $index ][0] .= $bubble; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
		}
		foreach ( (array) ( $submenu['euromail'] ?? array() ) as $index => $item ) {
			if ( 'euromail-log' === ( $item[2] ?? '' ) ) {
				$submenu['euromail'][ $index ][0] .= $bubble; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
		}
	}

	/** Print the notice where the site owner looks first, not on every page. */
	public function render() {
		$screen = get_current_screen();
		if ( ! $screen || ( 'dashboard' !== $screen->id && false === strpos( $screen->id, 'euromail' ) ) || self::is_log( $screen ) ) {
			return;
		}

		$counts = $this->counts();
		if ( ! $counts ) {
			return;
		}

		$parts = array();
		foreach ( self::STATUSES as $status ) {
			if ( isset( $counts[ $status ] ) ) {
				$parts[] = Euromail_Log_Table::status_label( $status ) . ': ' . number_format_i18n( $counts[ $status ] );
			}
		}

		$total   = array_sum( $counts );
		$log_url = admin_url( 'admin.php?page=euromail-log' );
		if ( 1 === count( $counts ) ) {
			$log_url = add_query_arg( 'status', key( $counts ), $log_url );
		}

		printf(
			'<div class="notice notice-warning euromail-failures"><p><strong>%1$s</strong> %2$s</p><p><a class="button" href="%3$s">%4$s</a> <a href="%5$s">%6$s</a></p></div>',
			/* translators: %s: number of emails */
			esc_html( sprintf( _n( '%s email from this site needs attention.', '%s emails from this site need attention.', $total, 'euromail-smtp-email-api' ), number_format_i18n( $total ) ) ),
			esc_html( implode( ', ', $parts ) ),
			esc_url( $log_url ),
			esc_html__( 'See what happened', 'euromail-smtp-email-api' ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=euromail_failures_seen' ), 'euromail_failures_seen' ) ),
			esc_html__( 'Mark as seen', 'euromail-smtp-email-api' )
		);
	}

	/**
	 * Opening a log list that includes the failures counts as seeing them. A
	 * search, another status or a single entry does not.
	 *
	 * @param WP_Screen $screen Current screen.
	 */
	public function maybe_mark_seen( $screen ) {
		if ( ! self::is_log( $screen ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		if ( ! empty( $_GET['action'] ) || ! empty( $_GET['s'] ) || ( ! empty( $_GET['paged'] ) && '1' !== $_GET['paged'] ) ) {
			return;
		}
		// phpcs:enable

		if ( '' === $status || array( $status ) === array_keys( $this->counts() ) ) {
			self::mark_seen();
		}
	}

	/** Handle the "Mark as seen" link. */
	public function handle_mark_seen() {
		check_admin_referer( 'euromail_failures_seen' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'euromail-smtp-email-api' ), 403 );
		}

		self::mark_seen();
		$referer = wp_get_referer();
		wp_safe_redirect( $referer ? $referer : admin_url() );
		exit;
	}

	/** Clear the notice for the current administrator. */
	public static function mark_seen() {
		// The log has one-second precision. Start after the current second, so
		// a failure that was just shown is not announced again.
		update_user_option( get_current_user_id(), self::SEEN_OPTION, time() + 1 );
	}

	/**
	 * @param WP_Screen $screen Screen.
	 * @return bool
	 */
	private static function is_log( $screen ) {
		return '_page_euromail-log' === substr( $screen->id, -strlen( '_page_euromail-log' ) );
	}
}
