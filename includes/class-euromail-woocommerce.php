<?php
/**
 * Shows on a WooCommerce order what happened to its emails.
 *
 * @package Euromail
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce notes that an email was sent. This links each log row to its
 * order, so the order also shows whether the message arrived.
 */
class Euromail_WooCommerce {

	/** Rows shown on one order, newest first. */
	const MAX_ROWS = 50;

	/**
	 * Order columns and the expected wp_mail stack depth during one callback.
	 *
	 * @var array
	 */
	private static $current = array();

	/** Hook into WooCommerce. None of these fire without it. */
	public function init() {
		add_action( 'before_woocommerce_init', array( $this, 'declare_compatibility' ) );
		add_filter( 'woocommerce_mail_callback', array( $this, 'wrap_mail_callback' ), PHP_INT_MAX, 2 );
		add_action( 'add_meta_boxes', array( $this, 'add_order_panel' ), 40 ); // After WooCommerce's own panels.
	}

	/** Orders are read through WooCommerce, so either order storage works. */
	public function declare_compatibility() {
		if ( class_exists( 'Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', EUROMAIL_PLUGIN_FILE, true );
		}
	}

	/**
	 * Scope the order to WooCommerce's actual call to wp_mail(). A different
	 * mail callback owns its own sends and cannot be attributed reliably.
	 *
	 * @param callable $callback WooCommerce's selected mail callback.
	 * @param mixed    $email    WC_Email being sent.
	 * @return callable
	 */
	public function wrap_mail_callback( $callback, $email = null ) {
		$order = is_object( $email ) && isset( $email->object ) ? $email->object : null;
		if ( ! is_string( $callback ) || 0 !== strcasecmp( ltrim( $callback, '\\' ), 'wp_mail' ) ||
			! $order instanceof WC_Order || ! $order->get_id() || ! self::schema_ready() ||
			apply_filters( 'woocommerce_is_email_preview', false ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter.
			return $callback;
		}

		$columns = array(
			'order_id'   => $order->get_id(),
			'email_type' => substr( (string) $email->id, 0, 100 ),
		);

		return static function ( ...$params ) use ( $callback, $columns ) {
			$previous      = self::$current;
			self::$current = array(
				'columns' => $columns,
				'depth'   => self::mail_depth() + 1,
			);
			try {
				return $callback( ...$params );
			} finally {
				self::$current = $previous;
			}
		};
	}

	/**
	 * Count wp_mail calls so a nested send in a wp_mail filter does not
	 * consume the order context. No arguments or message content are read.
	 *
	 * @return int
	 */
	private static function mail_depth() {
		$depth = 0;
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Scope tracking only; no arguments or logging.
			if ( empty( $frame['class'] ) && 0 === strcasecmp( $frame['function'], 'wp_mail' ) ) {
				++$depth;
			}
		}
		return $depth;
	}

	/** Track only once the log has been upgraded successfully. */
	private static function schema_ready() {
		return Euromail_Activator::DB_VERSION === get_option( 'euromail_db_version' );
	}

	/**
	 * Columns that link the message being sent to its order. Only the first
	 * message gets them, so mail that another plugin sends meanwhile is not
	 * attached to the order.
	 *
	 * @return array Empty for mail that is not about an order.
	 */
	public static function take_order_columns() {
		if ( empty( self::$current ) || self::$current['depth'] !== self::mail_depth() ) {
			return array();
		}

		$columns       = self::$current['columns'];
		self::$current = array();

		return $columns;
	}

	/** Add the panel to the order screen, with either order storage. */
	public function add_order_panel() {
		if ( ! function_exists( 'wc_get_page_screen_id' ) ) {
			return;
		}

		add_meta_box(
			'euromail-order-emails',
			__( 'Email delivery', 'euromail-smtp-email-api' ),
			array( $this, 'render_order_panel' ),
			wc_get_page_screen_id( 'shop-order' ),
			'normal',
			'high'
		);
	}

	/**
	 * @param WP_Post|WC_Order $post_or_order The order, as its storage passes it.
	 */
	public function render_order_panel( $post_or_order ) {
		if ( ! self::schema_ready() ) {
			echo '<p>' . esc_html__( 'Order email history is unavailable until the Euromail log database update completes.', 'euromail-smtp-email-api' ) . '</p>';
			return;
		}

		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		$rows  = $order ? self::rows( $order->get_id() ) : array();

		if ( ! $rows ) {
			$days = max( 1, (int) Euromail_Settings::get( 'euromail_log_retention_days' ) );
			printf(
				'<p>%s</p>',
				esc_html(
					sprintf(
						/* translators: %s: number of days */
						_n( 'No emails in the log for this order. The log keeps emails for %s day.', 'No emails in the log for this order. The log keeps emails for %s days.', $days, 'euromail-smtp-email-api' ),
						number_format_i18n( $days )
					)
				)
			);
			return;
		}

		$emails = self::email_types();
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th scope="col" style="width: 25%;"><?php esc_html_e( 'Email', 'euromail-smtp-email-api' ); ?></th>
					<th scope="col" style="width: 30%;"><?php esc_html_e( 'To', 'euromail-smtp-email-api' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'euromail-smtp-email-api' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<?php
					$type   = $emails[ $row['email_type'] ] ?? null;
					$reason = Euromail_Log_Table::failure_reason( $row );
					$advice = self::advice( $row, $order, $type ? $type->is_customer_email() : 0 === strpos( (string) $row['email_type'], 'customer_' ) );
					?>
					<tr>
						<td>
							<strong><?php echo esc_html( $type ? $type->get_title() : $row['subject'] ); ?></strong>
							<br /><?php echo esc_html( $row['created_at'] ); ?>
							<?php if ( current_user_can( 'manage_options' ) ) : ?>
								<br /><a href="<?php echo esc_url( admin_url( 'admin.php?page=euromail-log&action=view&id=' . (int) $row['id'] ) ); ?>"><?php esc_html_e( 'View log entry', 'euromail-smtp-email-api' ); ?></a>
							<?php endif; ?>
						</td>
						<td style="overflow-wrap: anywhere;"><?php echo esc_html( $row['mail_to'] ); ?></td>
						<td style="overflow-wrap: anywhere;">
							<strong><?php echo esc_html( Euromail_Log_Table::status_label( $row['status'] ) ); ?></strong>
							<?php if ( '' !== $reason ) : ?>
								<br /><?php echo esc_html( Euromail_Log_Table::shorten( $reason, 300 ) ); ?>
							<?php endif; ?>
							<?php if ( '' !== $advice ) : ?>
								<br /><span class="description"><?php echo esc_html( $advice ); ?></span>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php if ( count( $rows ) === self::MAX_ROWS ) : ?>
			<p class="description"><?php esc_html_e( 'Showing the 50 newest email records for this order.', 'euromail-smtp-email-api' ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Log rows for one order, newest first.
	 *
	 * @param int $order_id Order ID.
	 * @return array[]
	 */
	private static function rows( $order_id ) {
		global $wpdb;

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, created_at, status, backend, mail_to, subject, email_type, error, events FROM ' . Euromail_Logger::table_name() . ' WHERE order_id = %d ORDER BY id DESC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
				$order_id,
				self::MAX_ROWS
			),
			ARRAY_A
		);
	}

	/**
	 * @return WC_Email[] Registered WooCommerce emails by ID.
	 */
	private static function email_types() {
		$types = array();
		foreach ( WC()->mailer()->get_emails() as $email ) {
			$types[ $email->id ] = $email;
		}

		return $types;
	}

	/**
	 * What the status means for this order, and what to do about it.
	 *
	 * @param array    $row         Log row.
	 * @param WC_Order $order       Order.
	 * @param bool     $to_customer Whether the email was for the customer.
	 * @return string
	 */
	private static function advice( array $row, $order, $to_customer ) {
		switch ( $row['status'] ) {
			case 'delivered':
				return __( 'The recipient\'s mail server accepted the message. Inbox placement is not confirmed.', 'euromail-smtp-email-api' );

			case 'sent':
				if ( 'api' !== $row['backend'] ) {
					return __( 'The SMTP server accepted the message. SMTP does not report whether it arrived; check the sending provider for delivery details.', 'euromail-smtp-email-api' );
				}
				return Euromail_Webhook_Connection::last_received()
					? __( 'Euromail accepted the message. No receiving-server delivery confirmation is recorded; check the log or the provider for updates.', 'euromail-smtp-email-api' )
					: __( 'Euromail took the message. Connect delivery updates in the Euromail settings to see whether it arrived.', 'euromail-smtp-email-api' );

			case 'queued':
				return __( 'An automatic retry is pending. Acceptance may be uncertain. Avoid sending another copy until the retry finishes.', 'euromail-smtp-email-api' );

			case 'sending':
				return __( 'A send may still be in progress. Check the log before sending another copy.', 'euromail-smtp-email-api' );

			case 'unknown':
				return __( 'It may have been sent. Check with your mail service before sending it again, so the recipient does not get it twice.', 'euromail-smtp-email-api' );

			case 'failed':
				return $to_customer
					? __( 'The send failed. Fix the problem before resending the appropriate order notification if it is still needed.', 'euromail-smtp-email-api' )
					: __( 'The send failed. Check the reason before resending.', 'euromail-smtp-email-api' );

			case 'bounced':
				if ( ! $to_customer ) {
					return __( 'Check the recipient of this email in the WooCommerce email settings.', 'euromail-smtp-email-api' );
				}
				return 0 === strcasecmp( trim( $row['mail_to'] ), trim( $order->get_billing_email() ) )
					? __( 'Ask the customer for a working address. Correct the billing email on this order before resending the appropriate notification.', 'euromail-smtp-email-api' )
					: __( 'The logged recipient differs from the current billing email. Verify the intended address before resending.', 'euromail-smtp-email-api' );

			case 'complained':
				return __( 'The provider reported a spam complaint. Resolve it before sending again.', 'euromail-smtp-email-api' );

			case 'opened':
			case 'clicked':
				return __( 'A tracking event was reported. It may have been generated automatically.', 'euromail-smtp-email-api' );

			default:
				return '';
		}
	}
}
