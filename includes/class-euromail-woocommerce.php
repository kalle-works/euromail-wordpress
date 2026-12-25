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
	 * Order columns for the WooCommerce email that is being sent now.
	 *
	 * @var array
	 */
	private static $current = array();

	/** Hook into WooCommerce. None of these fire without it. */
	public function init() {
		add_action( 'before_woocommerce_init', array( $this, 'declare_compatibility' ) );
		add_filter( 'woocommerce_mail_callback_params', array( $this, 'start_email' ), PHP_INT_MAX, 2 );
		add_action( 'woocommerce_email_sent', array( $this, 'end_email' ), 1, 0 );
		add_action( 'add_meta_boxes', array( $this, 'add_order_panel' ), 40 ); // After WooCommerce's own panels.
	}

	/** Orders are read through WooCommerce, so either order storage works. */
	public function declare_compatibility() {
		if ( class_exists( 'Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', EUROMAIL_PLUGIN_FILE, true );
		}
	}

	/**
	 * Remember the order just before WooCommerce calls wp_mail().
	 *
	 * @param array $params wp_mail() arguments, returned unchanged.
	 * @param mixed $email  WC_Email being sent.
	 * @return array
	 */
	public function start_email( $params, $email = null ) {
		self::$current = array();

		$order = is_object( $email ) && isset( $email->object ) ? $email->object : null;
		if ( ! $order instanceof WC_Order || ! $order->get_id() ||
			apply_filters( 'woocommerce_is_email_preview', false ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter.
			return $params;
		}

		self::$current = array(
			'order_id'   => $order->get_id(),
			'email_type' => substr( (string) $email->id, 0, 100 ),
		);

		return $params;
	}

	/** Forget the order, also when another mailer handled the message. */
	public function end_email() {
		self::$current = array();
	}

	/**
	 * Columns that link the message being sent to its order. Only the first
	 * message gets them, so mail that another plugin sends meanwhile is not
	 * attached to the order.
	 *
	 * @return array Empty for mail that is not about an order.
	 */
	public static function take_order_columns() {
		$columns       = self::$current;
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
				return $to_customer ? __( 'The customer\'s mail server accepted it. If they cannot find it, ask them to check their spam folder.', 'euromail-smtp-email-api' ) : '';

			case 'sent':
				if ( 'api' !== $row['backend'] ) {
					return __( 'The SMTP server took the message. SMTP does not report whether it arrived.', 'euromail-smtp-email-api' );
				}
				return Euromail_Webhook_Connection::last_received()
					? __( 'Waiting for the recipient\'s mail server to answer.', 'euromail-smtp-email-api' )
					: __( 'Euromail took the message. Connect delivery updates in the Euromail settings to see whether it arrived.', 'euromail-smtp-email-api' );

			case 'queued':
				return __( 'Not sent yet. It will be tried again automatically.', 'euromail-smtp-email-api' );

			case 'unknown':
				return __( 'It may have been sent. Check with your mail service before sending it again, so the recipient does not get it twice.', 'euromail-smtp-email-api' );

			case 'failed':
				return $to_customer
					? __( 'The customer did not get this email. Fix the problem, then send the order details again from Order actions.', 'euromail-smtp-email-api' )
					: __( 'This email was not sent.', 'euromail-smtp-email-api' );

			case 'bounced':
				if ( ! $to_customer ) {
					return __( 'Check the recipient of this email in the WooCommerce email settings.', 'euromail-smtp-email-api' );
				}
				return 0 === strcasecmp( trim( $row['mail_to'] ), trim( $order->get_billing_email() ) )
					? __( 'The customer did not get this email. Ask them for a working address, change the billing email on this order, then send the order details again from Order actions.', 'euromail-smtp-email-api' )
					: __( 'The customer did not get this email. The billing email on this order is different now.', 'euromail-smtp-email-api' );

			case 'complained':
				return __( 'The recipient marked it as spam.', 'euromail-smtp-email-api' );

			default:
				return '';
		}
	}
}
