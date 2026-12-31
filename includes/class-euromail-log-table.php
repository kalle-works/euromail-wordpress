<?php
/**
 * Delivery log list table, shown on the Euromail Log admin page.
 *
 * @package Euromail
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class Euromail_Log_Table extends WP_List_Table {

	/**
	 * Rows per page.
	 */
	const PER_PAGE = 20;

	/**
	 * Every status a row can be in, for the status filter views.
	 *
	 * @var string[]
	 */
	const STATUSES = array( 'sending', 'queued', 'sent', 'delivered', 'opened', 'clicked', 'bounced', 'complained', 'failed', 'unknown' );

	private $counts     = array();
	private $status     = '';
	private $has_search = false;

	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'euromail_log',
				'plural'   => 'euromail_logs',
				'ajax'     => false,
			)
		);
	}

	/**
	 * @return array<string,string>
	 */
	public function get_columns() {
		return array(
			'cb'         => '<input type="checkbox" />',
			'created_at' => __( 'Date', 'euromail-smtp-email-api' ),
			'status'     => __( 'Status', 'euromail-smtp-email-api' ),
			'backend'    => __( 'Backend', 'euromail-smtp-email-api' ),
			'mail_to'    => __( 'To', 'euromail-smtp-email-api' ),
			'subject'    => __( 'Subject', 'euromail-smtp-email-api' ),
			'attempts'   => __( 'Attempts', 'euromail-smtp-email-api' ),
		);
	}

	/**
	 * @return array<string,array{0:string,1:bool}>
	 */
	protected function get_sortable_columns() {
		return array(
			'created_at' => array( 'created_at', true ),
			'status'     => array( 'status', false ),
		);
	}

	/**
	 * @return string
	 */
	protected function get_primary_column_name() {
		return 'subject';
	}

	/**
	 * @return array<string,string>
	 */
	protected function get_bulk_actions() {
		return array(
			'delete' => __( 'Delete', 'euromail-smtp-email-api' ),
		);
	}

	public function no_items() {
		if ( $this->has_search || '' !== $this->status ) {
			esc_html_e( 'No emails match these filters.', 'euromail-smtp-email-api' );
			printf( ' <a href="%s">%s</a>', esc_url( admin_url( 'admin.php?page=euromail-log' ) ), esc_html__( 'Clear filters', 'euromail-smtp-email-api' ) );
			return;
		}

		esc_html_e( 'No emails logged yet.', 'euromail-smtp-email-api' );
	}

	/**
	 * Counts follow the search term. Changing status starts on page one.
	 */
	protected function get_views() {
		$base_url = remove_query_arg( array( 'status', 'paged', 'action', 'action2', 'log', '_wpnonce', '_wp_http_referer' ) );
		$views    = array();

		foreach ( array_merge( array( '' ), self::STATUSES ) as $status ) {
			$all   = '' === $status;
			$count = $all ? array_sum( $this->counts ) : ( $this->counts[ $status ] ?? 0 );
			if ( ! $all && ! $count && $this->status !== $status ) {
				continue;
			}

			$views[ $all ? 'all' : $status ] = sprintf(
				'<a href="%s"%s>%s (%d)</a>',
				esc_url( $all ? $base_url : add_query_arg( 'status', $status, $base_url ) ),
				$this->status === $status ? ' class="current" aria-current="page"' : '',
				esc_html( $all ? __( 'All', 'euromail-smtp-email-api' ) : self::status_label( $status ) ),
				$count
			);
		}

		return $views;
	}

	/** Preserve the active status across searches. */
	public function search_box( $text, $input_id ) {
		if ( '' !== $this->status ) {
			printf( '<input type="hidden" name="status" value="%s" />', esc_attr( $this->status ) );
		}
		parent::search_box( $text, $input_id );
	}

	public static function status_label( $status ) {
		$labels = array(
			'sending'    => __( 'Sending', 'euromail-smtp-email-api' ),
			'sent'       => __( 'Sent', 'euromail-smtp-email-api' ),
			'queued'     => __( 'Queued', 'euromail-smtp-email-api' ),
			'unknown'    => __( 'Acceptance unknown', 'euromail-smtp-email-api' ),
			'failed'     => __( 'Failed', 'euromail-smtp-email-api' ),
			'delivered'  => __( 'Delivered', 'euromail-smtp-email-api' ),
			'opened'     => __( 'Opened', 'euromail-smtp-email-api' ),
			'clicked'    => __( 'Clicked', 'euromail-smtp-email-api' ),
			'bounced'    => __( 'Bounced', 'euromail-smtp-email-api' ),
			'complained' => __( 'Complained', 'euromail-smtp-email-api' ),
		);

		return isset( $labels[ $status ] ) ? $labels[ $status ] : ucfirst( $status );
	}

	/**
	 * Explain the evidence for this log row, independent of today's settings.
	 *
	 * @param array $row Stored log entry.
	 * @return string Plain text for display in the admin.
	 */
	public static function delivery_guidance( array $row ) {
		switch ( $row['status'] ) {
			case 'sent':
				if ( 'smtp' === $row['backend'] ) {
					return __( 'The SMTP relay accepted the message. Receiving-server delivery is not confirmed. Check the relay log for each recipient using the send time and Message ID, if available.', 'euromail-smtp-email-api' );
				}
				if ( 'api' === $row['backend'] && ! empty( $row['api_id'] ) ) {
					return __( 'The API accepted the message for sending. Receiving-server delivery is not confirmed. Use Refresh status to check this recipient, or check the provider log if your key cannot read this email.', 'euromail-smtp-email-api' );
				}
				return __( 'The sending service accepted the message. Receiving-server delivery is not confirmed. Check its log by recipient and send time before sending again.', 'euromail-smtp-email-api' );
			case 'sending':
				return __( 'The send has no recorded result yet. Check the provider log and reload this entry before trying again to avoid duplicates.', 'euromail-smtp-email-api' );
			case 'queued':
				if ( empty( $row['next_attempt_at'] ) ) {
					return __( 'A retry is queued without a recorded time. Acceptance may be uncertain. Check WP-Cron and the provider log before sending another copy.', 'euromail-smtp-email-api' );
				}
				if ( $row['next_attempt_at'] <= current_time( 'mysql' ) ) {
					return __( 'The retry is due. Acceptance may be uncertain. Wait for WP-Cron; if the entry stays queued, check scheduled tasks and the provider log before sending again.', 'euromail-smtp-email-api' );
				}
				/* translators: %s: earliest retry time in the WordPress site timezone. */
				return sprintf( __( 'WP-Cron can retry from %s (site time). Acceptance may be uncertain. Wait for the retry to avoid a duplicate.', 'euromail-smtp-email-api' ), $row['next_attempt_at'] );
			case 'unknown':
				return __( 'The provider may already have accepted this message. Do not resend until you check the provider log for the recipient and send time.', 'euromail-smtp-email-api' );
			case 'failed':
				return __( 'The send failed. Read the error below and check the sender, recipient and connection settings. Fix the cause before trying again.', 'euromail-smtp-email-api' );
			case 'delivered':
				return __( 'The receiving mail server accepted the message. Inbox placement is not confirmed. If it is missing, ask the recipient to check spam, quarantine and mailbox rules.', 'euromail-smtp-email-api' );
			case 'opened':
			case 'clicked':
				return __( 'A tracking event was recorded. Automated scanners can trigger these events, so they cannot confirm a person read the email.', 'euromail-smtp-email-api' );
			case 'bounced':
				return __( 'The provider reported a bounce. Check the reason and verify this address before sending to it again.', 'euromail-smtp-email-api' );
			case 'complained':
				return __( 'The provider recorded a spam complaint. Stop sending to this address and check the suppression list.', 'euromail-smtp-email-api' );
			default:
				return __( 'Check the provider log for this recipient and send time before sending again.', 'euromail-smtp-email-api' );
		}
	}

	/**
	 * @param array $item Row.
	 * @return string
	 */
	public function column_cb( $item ) {
		return sprintf( '<input type="checkbox" name="log[]" value="%d" />', (int) $item['id'] );
	}

	/**
	 * Subject column doubles as the primary column, carrying the
	 * Resend/Delete row actions.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_subject( $item ) {
		$subject = '' !== $item['subject'] ? $item['subject'] : __( '(no subject)', 'euromail-smtp-email-api' );

		$nonce_action = 'euromail_log_action_' . $item['id'];
		$actions      = array();

		$view_url = add_query_arg(
			array(
				'page'   => 'euromail-log',
				'action' => 'view',
				'id'     => $item['id'],
			),
			admin_url( 'admin.php' )
		);

		$actions['view'] = sprintf( '<a href="%s">%s</a>', esc_url( $view_url ), esc_html__( 'View', 'euromail-smtp-email-api' ) );

		if ( empty( $item['api_id'] ) && in_array( $item['status'], array( 'failed', 'queued' ), true ) && ! empty( $item['payload'] ) ) {
			$resend_url = wp_nonce_url(
				add_query_arg(
					array(
						'page'   => 'euromail-log',
						'action' => 'resend',
						'id'     => $item['id'],
					),
					admin_url( 'admin.php' )
				),
				$nonce_action
			);

			$actions['resend'] = sprintf( '<a href="%s">%s</a>', esc_url( $resend_url ), esc_html__( 'Resend', 'euromail-smtp-email-api' ) );
		}

		$delete_url = wp_nonce_url(
			add_query_arg(
				array(
					'page'   => 'euromail-log',
					'action' => 'delete',
					'id'     => $item['id'],
				),
				admin_url( 'admin.php' )
			),
			$nonce_action
		);

		$actions['delete'] = sprintf(
			'<a href="%s" onclick="return confirm(\'%s\');">%s</a>',
			esc_url( $delete_url ),
			esc_js( __( 'Delete this log entry? This cannot be undone.', 'euromail-smtp-email-api' ) ),
			esc_html__( 'Delete', 'euromail-smtp-email-api' )
		);

		return esc_html( $subject ) . $this->row_actions( $actions );
	}

	/**
	 * @param array  $item        Row.
	 * @param string $column_name Column key.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'backend':
				return '' !== (string) $item['backend'] ? esc_html( $item['backend'] ) : '&#8212;';

			case 'status':
				$reason   = self::failure_reason( $item );
				$guidance = self::delivery_guidance( $item );
				return esc_html( self::status_label( $item['status'] ) ) .
					( '' !== $reason ? '<br /><span class="description">' . esc_html( self::shorten( $reason, 140 ) ) . '</span>' : '' ) .
					'<br /><span class="description euromail-status-guidance">' . esc_html( self::shorten( $guidance, 220 ) ) . '</span>';

			case 'created_at':
			case 'mail_to':
			case 'attempts':
				return esc_html( $item[ $column_name ] );

			default:
				return isset( $item[ $column_name ] ) ? esc_html( $item[ $column_name ] ) : '';
		}
	}

	/**
	 * Why a message that did not arrive failed, if the log knows.
	 *
	 * @param array $row Stored log entry.
	 * @return string
	 */
	public static function failure_reason( array $row ) {
		if ( ! in_array( $row['status'], array( 'failed', 'bounced', 'queued', 'unknown' ), true ) ) {
			return '';
		}

		$events = json_decode( (string) ( $row['events'] ?? '' ), true );
		$reason = Euromail_Delivery_Event::failure_reason( is_array( $events ) ? $events : array() );

		return '' !== $reason ? $reason : (string) ( $row['error'] ?? '' );
	}

	/**
	 * Mail servers write addresses as <name@example.com>, which
	 * wp_html_excerpt() would remove as a tag.
	 *
	 * @param string $text   Plain text. Escape the result.
	 * @param int    $length Most characters to keep.
	 * @return string
	 */
	public static function shorten( $text, $length ) {
		return mb_strlen( $text ) > $length ? mb_substr( $text, 0, $length ) . '…' : $text;
	}

	public function prepare_items() {
		$columns  = $this->get_columns();
		$hidden   = array();
		$sortable = $this->get_sortable_columns();

		$this->_column_headers = array( $columns, $hidden, $sortable );

		$this->process_bulk_delete();

		global $wpdb;
		$table = Euromail_Logger::table_name();

		$where        = array();
		$where_values = array();

		$search = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( '' !== $search ) {
			$like           = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]        = '(mail_to LIKE %s OR subject LIKE %s)';
			$where_values[] = $like;
			$where_values[] = $like;
		}

		$status_filter = isset( $_REQUEST['status'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$this->status     = in_array( $status_filter, self::STATUSES, true ) ? $status_filter : '';
		$this->has_search = '' !== $search;

		// Count all matching states in one query, before narrowing the rows.
		$groups = $this->has_search
			? $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) AS quantity FROM {$table} WHERE (mail_to LIKE %s OR subject LIKE %s) GROUP BY status", $like, $like ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			: $wpdb->get_results( "SELECT status, COUNT(*) AS quantity FROM {$table} GROUP BY status" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$this->counts = array();
		foreach ( $groups as $group ) {
			$this->counts[ $group->status ] = (int) $group->quantity;
		}

		if ( '' !== $this->status ) {
			$where[]        = 'status = %s';
			$where_values[] = $status_filter;
		}

		$where_sql = $where ? ( 'WHERE ' . implode( ' AND ', $where ) ) : '';

		$sortable_columns = array( 'created_at', 'status' );
		$orderby          = isset( $_REQUEST['orderby'] ) && in_array( wp_unslash( $_REQUEST['orderby'] ), $sortable_columns, true ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			? sanitize_text_field( wp_unslash( $_REQUEST['orderby'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			: 'created_at';
		$order            = isset( $_REQUEST['order'] ) && 'asc' === strtolower( sanitize_text_field( wp_unslash( $_REQUEST['order'] ) ) ) ? 'ASC' : 'DESC'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$total_items = '' === $this->status ? array_sum( $this->counts ) : ( $this->counts[ $this->status ] ?? 0 );

		$current_page = $this->get_pagenum();
		$offset       = ( $current_page - 1 ) * self::PER_PAGE;

		$items_sql    = "SELECT * FROM {$table} {$where_sql} ORDER BY {$orderby} {$order}, id {$order} LIMIT %d OFFSET %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$query_values = array_merge( $where_values, array( self::PER_PAGE, $offset ) );

		$this->items = $wpdb->get_results( $wpdb->prepare( $items_sql, $query_values ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$this->set_pagination_args(
			array(
				'total_items' => $total_items,
				'per_page'    => self::PER_PAGE,
				'total_pages' => (int) ceil( $total_items / self::PER_PAGE ),
			)
		);
	}

	/**
	 * Handle the bulk "Delete" action. The surrounding form on the Log
	 * page uses method="get" (it doubles as the search/status-filter
	 * form), so the checked row IDs and bulk-action nonce arrive in
	 * $_GET, not $_POST — reading only $_POST here meant this action
	 * never actually deleted anything. $_REQUEST covers both.
	 */
	private function process_bulk_delete() {
		if ( 'delete' !== $this->current_action() ) {
			return;
		}

		if ( empty( $_REQUEST['log'] ) || ! is_array( $_REQUEST['log'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return;
		}

		check_admin_referer( 'bulk-' . $this->_args['plural'] );

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$ids = array_map( 'sanitize_text_field', wp_unslash( $_REQUEST['log'] ) );
		foreach ( $ids as $id ) {
			$log_id = (int) $id;
			if ( $log_id > 0 && (string) $log_id === $id ) {
				Euromail_Logger::delete( $log_id );
			}
		}
	}
}
