<?php
/**
 * Hand-rolled admin pages: Settings and Send Test.
 *
 * @package Euromail
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the Euromail admin menu and renders its pages.
 */
class Euromail_Admin {

	/**
	 * Filename of the attachment that blocked the most recent resend, set
	 * by resend_log_row() right before it returns the
	 * 'resend_missing_attachment' notice key. A side channel so
	 * maybe_handle_log_row_action() can carry the specific filename into
	 * the redirect's query string, while process_log_row_action() keeps
	 * its existing, tested contract of returning a plain notice-key
	 * string.
	 *
	 * @var string|null
	 */
	private $last_resend_missing_attachment;

	/**
	 * Hook suffix of the Log page, as returned by add_submenu_page() — the
	 * `load-{$log_page_hook}` action is where resend/delete/refresh_status
	 * are handled, since it fires before admin-header.php sends any
	 * output (unlike the page's own render callback).
	 *
	 * @var string
	 */
	public $log_page_hook;

	/**
	 * Hook suffix returned when the Send Test page is registered.
	 *
	 * @var string|false
	 */
	private $test_page_hook;

	/**
	 * Hook into WordPress.
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'add_menu_pages' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_euromail_verify_key', array( $this, 'ajax_verify_key' ) );
	}

	/**
	 * Register the top-level menu and its submenus.
	 */
	public function add_menu_pages() {
		add_menu_page(
			__( 'Euromail', 'euromail-smtp-email-api' ),
			__( 'Euromail', 'euromail-smtp-email-api' ),
			'manage_options',
			'euromail',
			array( $this, 'render_settings_page' ),
			'dashicons-email-alt'
		);

		add_submenu_page(
			'euromail',
			__( 'Settings', 'euromail-smtp-email-api' ),
			__( 'Settings', 'euromail-smtp-email-api' ),
			'manage_options',
			'euromail',
			array( $this, 'render_settings_page' )
		);

		$this->test_page_hook = add_submenu_page(
			'euromail',
			__( 'Send Test', 'euromail-smtp-email-api' ),
			__( 'Send Test', 'euromail-smtp-email-api' ),
			'manage_options',
			'euromail-test',
			array( $this, 'render_send_test_page' )
		);

		$this->log_page_hook = add_submenu_page(
			'euromail',
			__( 'Log', 'euromail-smtp-email-api' ),
			__( 'Log', 'euromail-smtp-email-api' ),
			'manage_options',
			'euromail-log',
			array( $this, 'render_log_page' )
		);

		// Resend/delete/refresh_status all redirect after acting, so they
		// must run before admin-header.php sends any output — the render
		// callback above runs too late for that; `load-{hook}` runs early
		// enough. See maybe_handle_log_page_actions().
		add_action( "load-{$this->log_page_hook}", array( $this, 'maybe_handle_log_page_actions' ) );

		add_submenu_page(
			'euromail',
			__( 'Domains', 'euromail-smtp-email-api' ),
			__( 'Domains', 'euromail-smtp-email-api' ),
			'manage_options',
			'euromail-domains',
			array( $this, 'render_domains_page' )
		);
	}

	/**
	 * Load plugin assets only where needed.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_assets( $hook ) {
		if ( $this->test_page_hook && $hook === $this->test_page_hook ) {
			wp_enqueue_style( 'euromail-send-test', EUROMAIL_PLUGIN_URL . 'assets/send-test.css', array(), EUROMAIL_VERSION );
		}

		if ( false === strpos( $hook, 'euromail' ) ) {
			return;
		}

		wp_enqueue_script(
			'euromail-admin',
			EUROMAIL_PLUGIN_URL . 'assets/admin.js',
			array( 'jquery' ),
			EUROMAIL_VERSION,
			true
		);

		wp_localize_script(
			'euromail-admin',
			'euromailAdmin',
			array(
				'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
				'nonce'         => wp_create_nonce( 'euromail_verify_key' ),
				'verifyingText' => __( 'Verifying…', 'euromail-smtp-email-api' ),
				'verifyText'    => __( 'Verify key', 'euromail-smtp-email-api' ),
				'relayPreset'   => array(
					'host'       => 'smtp.euromail.dev',
					'port'       => 587,
					'encryption' => 'tls',
					'username'   => 'apikey',
				),
			)
		);
	}

	/**
	 * Render the Settings page.
	 */
	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( isset( $_POST['euromail_settings_submit'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$this->save_settings(); // Verifies euromail_settings_nonce itself before doing anything.
		} elseif ( isset( $_POST['euromail_connect_webhook'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$this->connect_webhook(); // Verifies euromail_connect_nonce itself before doing anything.
		}

		$api_key               = Euromail_Settings::get( 'euromail_api_key' );
		$api_key_locked        = defined( 'EUROMAIL_API_KEY' ) && '' !== EUROMAIL_API_KEY;
		$api_base_url          = Euromail_Settings::get( 'euromail_api_base_url' );
		$api_base_url_locked   = defined( 'EUROMAIL_API_BASE_URL' ) && '' !== EUROMAIL_API_BASE_URL;
		$force_from_enabled    = Euromail_Settings::get( 'euromail_force_from_enabled' );
		$force_from_email      = Euromail_Settings::get( 'euromail_force_from_email' );
		$force_from_name       = Euromail_Settings::get( 'euromail_force_from_name' );
		$transactional         = Euromail_Settings::get( 'euromail_transactional_default' );
		$tracking              = Euromail_Settings::get( 'euromail_tracking_default' );
		$fallback_enabled      = Euromail_Settings::get( 'euromail_fallback_enabled' );
		$log_retention_days    = Euromail_Settings::get( 'euromail_log_retention_days' );
		$store_body            = Euromail_Settings::get( 'euromail_store_body' );
		$delete_on_uninstall   = Euromail_Settings::get( 'euromail_delete_data_on_uninstall' );
		$backend               = Euromail_Settings::get( 'euromail_backend' );
		$smtp_host             = Euromail_Settings::get( 'euromail_smtp_host' );
		$smtp_port             = Euromail_Settings::get( 'euromail_smtp_port' );
		$smtp_encryption       = Euromail_Settings::get( 'euromail_smtp_encryption' );
		$smtp_auth             = Euromail_Settings::get( 'euromail_smtp_auth' );
		$smtp_username         = Euromail_Settings::get( 'euromail_smtp_username' );
		$smtp_password         = Euromail_Settings::get( 'euromail_smtp_password' );
		$smtp_password_locked  = defined( 'EUROMAIL_SMTP_PASSWORD' ) && '' !== EUROMAIL_SMTP_PASSWORD;
		$webhook_secret        = Euromail_Settings::get( 'euromail_webhook_secret' );
		$webhook_secret_locked = defined( 'EUROMAIL_WEBHOOK_SECRET' ) && '' !== EUROMAIL_WEBHOOK_SECRET;
		$webhook_url           = rest_url( 'euromail/v1/webhook' );
		$primary_ready         = Euromail_Settings::is_primary_configured();
		$can_test              = Euromail_Settings::is_default_configured();

		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Euromail Settings', 'euromail-smtp-email-api' ); ?></h1>

			<?php settings_errors( 'euromail_settings' ); ?>

			<h2><?php esc_html_e( 'Check your first email', 'euromail-smtp-email-api' ); ?></h2>
			<ol>
				<li>
					<a href="#euromail_backend"><?php esc_html_e( 'Choose a sending backend', 'euromail-smtp-email-api' ); ?></a>
					<?php if ( $primary_ready ) : ?>
						<?php echo 'smtp' === $backend ? esc_html__( 'SMTP settings configured. Send a test to check the connection.', 'euromail-smtp-email-api' ) : esc_html__( 'API key configured. Verify the key, then send a test to check sending.', 'euromail-smtp-email-api' ); ?>
					<?php elseif ( 'smtp' === $backend ) : ?>
						<a href="#euromail_smtp_host"><?php esc_html_e( 'Enter your SMTP host and, if authentication is enabled, your username and password.', 'euromail-smtp-email-api' ); ?></a>
					<?php else : ?>
						<a href="#euromail_api_key"><?php esc_html_e( 'Enter your API key or switch to SMTP to use your own provider.', 'euromail-smtp-email-api' ); ?></a>
					<?php endif; ?>
					<?php if ( ! $primary_ready && $can_test ) : ?>
						<strong><?php esc_html_e( 'Only the fallback is configured. A default test will use it.', 'euromail-smtp-email-api' ); ?></strong>
					<?php endif; ?>
				</li>
				<li><a href="#euromail_force_from_enabled"><?php esc_html_e( 'Check the From address', 'euromail-smtp-email-api' ); ?></a>
					<?php esc_html_e( 'Use a sender your provider allows. Save any changes before testing.', 'euromail-smtp-email-api' ); ?>
				</li>
				<li>
					<?php if ( $can_test ) : ?>
						<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=euromail-test' ) ); ?>"><?php esc_html_e( 'Send a test with saved settings', 'euromail-smtp-email-api' ); ?></a>
					<?php else : ?>
						<?php esc_html_e( 'Save the connection details to enable a default test.', 'euromail-smtp-email-api' ); ?>
					<?php endif; ?>
					<?php esc_html_e( 'Open the test log entry to see which service handled it. After a successful test, check an ordinary site email, such as a password reset for your own test account.', 'euromail-smtp-email-api' ); ?>
				</li>
			</ol>

			<form method="post" action="">
				<?php wp_nonce_field( 'euromail_settings', 'euromail_settings_nonce' ); ?>

				<table class="form-table">
					<tr>
						<th scope="row"><label for="euromail_api_key"><?php esc_html_e( 'API key', 'euromail-smtp-email-api' ); ?></label></th>
						<td>
							<input type="password"
								id="euromail_api_key"
								name="euromail_api_key"
								value=""
								class="regular-text"
								autocomplete="off"
								<?php disabled( $api_key_locked ); ?> />
							<button type="button" class="button" id="euromail-verify-key"><?php esc_html_e( 'Verify key', 'euromail-smtp-email-api' ); ?></button>
							<span id="euromail-verify-result"></span>
							<?php if ( ! $api_key_locked && '' !== $api_key ) : ?>
								<label><input type="checkbox" name="euromail_clear_api_key" value="1" /> <?php esc_html_e( 'Remove saved value', 'euromail-smtp-email-api' ); ?></label>
								<p class="description"><?php esc_html_e( 'A value is saved. Leave the field blank to keep it.', 'euromail-smtp-email-api' ); ?></p>
							<?php elseif ( $api_key_locked ) : ?>
								<p class="description"><?php esc_html_e( 'Defined in wp-config.php.', 'euromail-smtp-email-api' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="euromail_api_base_url"><?php esc_html_e( 'API base URL', 'euromail-smtp-email-api' ); ?></label></th>
						<td>
							<input type="text"
								id="euromail_api_base_url"
								name="euromail_api_base_url"
								value="<?php echo esc_attr( $api_base_url ); ?>"
								class="regular-text"
								<?php disabled( $api_base_url_locked ); ?> />
							<?php if ( $api_base_url_locked ) : ?>
								<p class="description"><?php esc_html_e( 'Defined in wp-config.php.', 'euromail-smtp-email-api' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Force From address', 'euromail-smtp-email-api' ); ?></th>
						<td>
							<label>
								<input type="checkbox" id="euromail_force_from_enabled" name="euromail_force_from_enabled" value="1" <?php checked( $force_from_enabled ); ?> />
								<?php esc_html_e( 'Override the From address on every outgoing email', 'euromail-smtp-email-api' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="euromail_force_from_email"><?php esc_html_e( 'Forced From email', 'euromail-smtp-email-api' ); ?></label></th>
						<td><input type="email" id="euromail_force_from_email" name="euromail_force_from_email" value="<?php echo esc_attr( $force_from_email ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="euromail_force_from_name"><?php esc_html_e( 'Forced From name', 'euromail-smtp-email-api' ); ?></label></th>
						<td><input type="text" id="euromail_force_from_name" name="euromail_force_from_name" value="<?php echo esc_attr( $force_from_name ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Transactional by default', 'euromail-smtp-email-api' ); ?></th>
						<td>
							<label>
								<input type="checkbox" id="euromail_transactional_default" name="euromail_transactional_default" value="1" <?php checked( $transactional ); ?> />
								<?php esc_html_e( 'Mark outgoing emails as transactional unless overridden', 'euromail-smtp-email-api' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Open/click tracking by default', 'euromail-smtp-email-api' ); ?></th>
						<td>
							<label>
								<input type="checkbox" id="euromail_tracking_default" name="euromail_tracking_default" value="1" <?php checked( $tracking ); ?> />
								<?php esc_html_e( 'Track opens and clicks unless overridden', 'euromail-smtp-email-api' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="euromail_backend"><?php esc_html_e( 'Sending backend', 'euromail-smtp-email-api' ); ?></label></th>
						<td>
							<select id="euromail_backend" name="euromail_backend">
								<option value="api" <?php selected( $backend, 'api' ); ?>><?php esc_html_e( 'Euromail API', 'euromail-smtp-email-api' ); ?></option>
								<option value="smtp" <?php selected( $backend, 'smtp' ); ?>><?php esc_html_e( 'SMTP', 'euromail-smtp-email-api' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Fallback', 'euromail-smtp-email-api' ); ?></th>
						<td>
							<label>
								<input type="checkbox" id="euromail_fallback_enabled" name="euromail_fallback_enabled" value="1" <?php checked( $fallback_enabled ); ?> />
								<?php esc_html_e( 'Use the other method only when the primary is unavailable before sending', 'euromail-smtp-email-api' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'SMTP settings', 'euromail-smtp-email-api' ); ?></th>
						<td>
							<button type="button" class="button" id="euromail-smtp-relay-preset"><?php esc_html_e( 'Use Euromail SMTP relay', 'euromail-smtp-email-api' ); ?></button>
							<p class="description"><?php esc_html_e( 'Sets the EuroMail relay and copies a newly entered API key. For a saved key, enter it again as the SMTP password.', 'euromail-smtp-email-api' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="euromail_smtp_host"><?php esc_html_e( 'SMTP host', 'euromail-smtp-email-api' ); ?></label></th>
						<td><input type="text" id="euromail_smtp_host" name="euromail_smtp_host" value="<?php echo esc_attr( $smtp_host ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="euromail_smtp_port"><?php esc_html_e( 'SMTP port', 'euromail-smtp-email-api' ); ?></label></th>
						<td><input type="number" min="1" max="65535" id="euromail_smtp_port" name="euromail_smtp_port" value="<?php echo esc_attr( $smtp_port ); ?>" class="small-text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="euromail_smtp_encryption"><?php esc_html_e( 'SMTP encryption', 'euromail-smtp-email-api' ); ?></label></th>
						<td>
							<select id="euromail_smtp_encryption" name="euromail_smtp_encryption">
								<option value="tls" <?php selected( $smtp_encryption, 'tls' ); ?>><?php esc_html_e( 'STARTTLS', 'euromail-smtp-email-api' ); ?></option>
								<option value="ssl" <?php selected( $smtp_encryption, 'ssl' ); ?>><?php esc_html_e( 'SSL/TLS', 'euromail-smtp-email-api' ); ?></option>
								<option value="none" <?php selected( $smtp_encryption, 'none' ); ?>><?php esc_html_e( 'None', 'euromail-smtp-email-api' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'SMTP authentication', 'euromail-smtp-email-api' ); ?></th>
						<td>
							<label>
								<input type="checkbox" id="euromail_smtp_auth" name="euromail_smtp_auth" value="1" <?php checked( $smtp_auth ); ?> />
								<?php esc_html_e( 'This server requires a username and password', 'euromail-smtp-email-api' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="euromail_smtp_username"><?php esc_html_e( 'SMTP username', 'euromail-smtp-email-api' ); ?></label></th>
						<td><input type="text" id="euromail_smtp_username" name="euromail_smtp_username" value="<?php echo esc_attr( $smtp_username ); ?>" class="regular-text" autocomplete="off" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="euromail_smtp_password"><?php esc_html_e( 'SMTP password', 'euromail-smtp-email-api' ); ?></label></th>
						<td>
							<input type="password"
								id="euromail_smtp_password"
								name="euromail_smtp_password"
								value=""
								class="regular-text"
								autocomplete="off"
								<?php disabled( $smtp_password_locked ); ?> />
							<?php if ( ! $smtp_password_locked && '' !== $smtp_password ) : ?>
								<label><input type="checkbox" name="euromail_clear_smtp_password" value="1" /> <?php esc_html_e( 'Remove saved value', 'euromail-smtp-email-api' ); ?></label>
								<p class="description"><?php esc_html_e( 'A value is saved. Leave the field blank to keep it.', 'euromail-smtp-email-api' ); ?></p>
							<?php elseif ( $smtp_password_locked ) : ?>
								<p class="description"><?php esc_html_e( 'Defined in wp-config.php.', 'euromail-smtp-email-api' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Delivery updates', 'euromail-smtp-email-api' ); ?></th>
						<td id="euromail-delivery-updates">
							<p><?php echo esc_html( self::webhook_state( '' !== $webhook_secret ) ); ?></p>
							<?php if ( ! $webhook_secret_locked && EUROMAIL_SDK_LOADED && '' !== $api_key ) : ?>
								<p>
									<button type="submit" class="button" form="euromail-connect-webhook" name="euromail_connect_webhook" value="1">
										<?php '' === $webhook_secret ? esc_html_e( 'Connect delivery updates', 'euromail-smtp-email-api' ) : esc_html_e( 'Reconnect delivery updates', 'euromail-smtp-email-api' ); ?>
									</button>
								</p>
								<p class="description"><?php esc_html_e( 'Creates the webhook in your Euromail account with the saved API key and stores its secret here. Save other changes on this page first.', 'euromail-smtp-email-api' ); ?></p>
							<?php elseif ( ! $webhook_secret_locked ) : ?>
								<p class="description"><?php esc_html_e( 'Save an API key to connect automatically.', 'euromail-smtp-email-api' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="euromail_webhook_secret"><?php esc_html_e( 'Webhook secret', 'euromail-smtp-email-api' ); ?></label></th>
						<td>
							<input type="password"
								id="euromail_webhook_secret"
								name="euromail_webhook_secret"
								value=""
								class="regular-text"
								autocomplete="off"
								<?php disabled( $webhook_secret_locked ); ?> />
							<?php if ( ! $webhook_secret_locked && '' !== $webhook_secret ) : ?>
								<label><input type="checkbox" name="euromail_clear_webhook_secret" value="1" /> <?php esc_html_e( 'Remove saved value', 'euromail-smtp-email-api' ); ?></label>
								<p class="description"><?php esc_html_e( 'A value is saved. Leave the field blank to keep it.', 'euromail-smtp-email-api' ); ?></p>
							<?php elseif ( $webhook_secret_locked ) : ?>
								<p class="description"><?php esc_html_e( 'Defined in wp-config.php.', 'euromail-smtp-email-api' ); ?></p>
							<?php endif; ?>
							<p class="description">
								<?php esc_html_e( 'To connect by hand, add this URL in the EuroMail dashboard and paste the resulting secret above.', 'euromail-smtp-email-api' ); ?>
								<br />
								<code id="euromail-webhook-url"><?php echo esc_html( $webhook_url ); ?></code>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="euromail_log_retention_days"><?php esc_html_e( 'Log retention (days)', 'euromail-smtp-email-api' ); ?></label></th>
						<td><input type="number" min="1" id="euromail_log_retention_days" name="euromail_log_retention_days" value="<?php echo esc_attr( $log_retention_days ); ?>" class="small-text" /></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Automatic retries', 'euromail-smtp-email-api' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="euromail_queue_enabled" value="1" <?php checked( Euromail_Settings::get( 'euromail_queue_enabled' ) ); ?> />
								<?php esc_html_e( 'Temporarily store message bodies and attachments in the database to retry transient failures. Already queued mail can finish processing. Leave this off for a single manual attempt on failed messages.', 'euromail-smtp-email-api' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Store message body', 'euromail-smtp-email-api' ); ?></th>
						<td>
							<label>
								<input type="checkbox" id="euromail_store_body" name="euromail_store_body" value="1" <?php checked( $store_body ); ?> />
								<?php esc_html_e( 'Keep bodies after sending for manual resend. Attachment contents are removed.', 'euromail-smtp-email-api' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Delete data on uninstall', 'euromail-smtp-email-api' ); ?></th>
						<td>
							<label>
								<input type="checkbox" id="euromail_delete_data_on_uninstall" name="euromail_delete_data_on_uninstall" value="1" <?php checked( $delete_on_uninstall ); ?> />
								<?php esc_html_e( 'Remove the log table and settings when the plugin is uninstalled', 'euromail-smtp-email-api' ); ?>
							</label>
						</td>
					</tr>
				</table>

				<p class="submit">
					<input type="submit" name="euromail_settings_submit" class="button-primary" value="<?php esc_attr_e( 'Save changes', 'euromail-smtp-email-api' ); ?>" />
				</p>
			</form>

			<?php // Separate from the settings form, so Enter in a field there still saves. ?>
			<form method="post" action="" id="euromail-connect-webhook">
				<?php wp_nonce_field( 'euromail_connect_webhook', 'euromail_connect_nonce' ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Handle the Settings form submission.
	 */
	private function save_settings() {
		if ( ! isset( $_POST['euromail_settings_nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['euromail_settings_nonce'] ) ), 'euromail_settings' ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! defined( 'EUROMAIL_API_KEY' ) || '' === EUROMAIL_API_KEY ) {
			if ( isset( $_POST['euromail_clear_api_key'] ) ) {
				delete_option( 'euromail_api_key' );
			} elseif ( isset( $_POST['euromail_api_key'] ) && '' !== $_POST['euromail_api_key'] ) {
				update_option( 'euromail_api_key', sanitize_text_field( wp_unslash( $_POST['euromail_api_key'] ) ) );
			}
		}

		if ( ! defined( 'EUROMAIL_API_BASE_URL' ) || '' === EUROMAIL_API_BASE_URL ) {
			update_option(
				'euromail_api_base_url',
				isset( $_POST['euromail_api_base_url'] ) ? esc_url_raw( wp_unslash( $_POST['euromail_api_base_url'] ) ) : ''
			);
		}

		$force_from_enabled = isset( $_POST['euromail_force_from_enabled'] );
		$force_from_email   = isset( $_POST['euromail_force_from_email'] ) ? sanitize_email( wp_unslash( $_POST['euromail_force_from_email'] ) ) : '';

		if ( $force_from_enabled && ! is_email( $force_from_email ) ) {
			// Refuse to enable Force From with an empty/invalid address —
			// the normalizer has its own defense against this, but the
			// setting should never be saved in a broken state to begin with.
			update_option( 'euromail_force_from_enabled', '0' );
			add_settings_error(
				'euromail_settings',
				'euromail_force_from_invalid',
				__( 'Force From was not enabled: enter a valid email address first.', 'euromail-smtp-email-api' ),
				'error'
			);
		} else {
			update_option( 'euromail_force_from_enabled', self::bool_option( $force_from_enabled ) );
			update_option( 'euromail_force_from_email', $force_from_email );
		}

		update_option(
			'euromail_force_from_name',
			isset( $_POST['euromail_force_from_name'] ) ? sanitize_text_field( wp_unslash( $_POST['euromail_force_from_name'] ) ) : ''
		);
		update_option( 'euromail_transactional_default', self::bool_option( isset( $_POST['euromail_transactional_default'] ) ) );
		update_option( 'euromail_tracking_default', self::bool_option( isset( $_POST['euromail_tracking_default'] ) ) );
		update_option( 'euromail_fallback_enabled', self::bool_option( isset( $_POST['euromail_fallback_enabled'] ) ) );

		$backend = isset( $_POST['euromail_backend'] ) ? sanitize_text_field( wp_unslash( $_POST['euromail_backend'] ) ) : 'api';
		update_option( 'euromail_backend', in_array( $backend, array( 'api', 'smtp' ), true ) ? $backend : 'api' );

		update_option(
			'euromail_smtp_host',
			isset( $_POST['euromail_smtp_host'] ) ? sanitize_text_field( wp_unslash( $_POST['euromail_smtp_host'] ) ) : ''
		);
		update_option(
			'euromail_smtp_port',
			isset( $_POST['euromail_smtp_port'] ) ? absint( $_POST['euromail_smtp_port'] ) : 587
		);

		$encryption = isset( $_POST['euromail_smtp_encryption'] ) ? sanitize_text_field( wp_unslash( $_POST['euromail_smtp_encryption'] ) ) : 'tls';
		update_option( 'euromail_smtp_encryption', in_array( $encryption, array( 'tls', 'ssl', 'none' ), true ) ? $encryption : 'tls' );

		update_option( 'euromail_smtp_auth', self::bool_option( isset( $_POST['euromail_smtp_auth'] ) ) );
		update_option(
			'euromail_smtp_username',
			isset( $_POST['euromail_smtp_username'] ) ? sanitize_text_field( wp_unslash( $_POST['euromail_smtp_username'] ) ) : ''
		);

		if ( ! defined( 'EUROMAIL_SMTP_PASSWORD' ) || '' === EUROMAIL_SMTP_PASSWORD ) {
			if ( isset( $_POST['euromail_clear_smtp_password'] ) ) {
				delete_option( 'euromail_smtp_password' );
			} elseif ( isset( $_POST['euromail_smtp_password'] ) && '' !== $_POST['euromail_smtp_password'] ) {
				update_option( 'euromail_smtp_password', sanitize_text_field( wp_unslash( $_POST['euromail_smtp_password'] ) ) );
			}
		}

		if ( ! defined( 'EUROMAIL_WEBHOOK_SECRET' ) || '' === EUROMAIL_WEBHOOK_SECRET ) {
			if ( isset( $_POST['euromail_clear_webhook_secret'] ) ) {
				delete_option( 'euromail_webhook_secret' );
			} elseif ( isset( $_POST['euromail_webhook_secret'] ) && '' !== $_POST['euromail_webhook_secret'] ) {
				update_option( 'euromail_webhook_secret', sanitize_text_field( wp_unslash( $_POST['euromail_webhook_secret'] ) ) );
			}
		}

		update_option(
			'euromail_log_retention_days',
			isset( $_POST['euromail_log_retention_days'] ) ? absint( $_POST['euromail_log_retention_days'] ) : 30
		);
		update_option( 'euromail_queue_enabled', self::bool_option( isset( $_POST['euromail_queue_enabled'] ) ) );
		update_option( 'euromail_store_body', self::bool_option( isset( $_POST['euromail_store_body'] ) ) );
		update_option( 'euromail_delete_data_on_uninstall', self::bool_option( isset( $_POST['euromail_delete_data_on_uninstall'] ) ) );

		add_settings_error( 'euromail_settings', 'euromail_settings_saved', __( 'Settings saved.', 'euromail-smtp-email-api' ), 'updated' );
	}

	/**
	 * Handle the "Connect delivery updates" button.
	 */
	private function connect_webhook() {
		if ( ! isset( $_POST['euromail_connect_nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['euromail_connect_nonce'] ) ), 'euromail_connect_webhook' ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$result = Euromail_Webhook_Connection::connect();

		if ( is_wp_error( $result ) ) {
			add_settings_error( 'euromail_settings', 'euromail_webhook', $result->get_error_message(), 'error' );
			return;
		}

		add_settings_error( 'euromail_settings', 'euromail_webhook', __( 'Webhook created. Reload this page in a minute to see whether the test update arrived.', 'euromail-smtp-email-api' ), 'updated' );
	}

	/**
	 * Say only what has been observed: a saved secret does not prove that
	 * updates reach this site.
	 *
	 * @param bool $has_secret Whether a webhook secret is configured.
	 * @return string
	 */
	private static function webhook_state( $has_secret ) {
		if ( ! $has_secret ) {
			return __( 'Not connected. The log shows that Euromail accepted a message, but not what happened next.', 'euromail-smtp-email-api' );
		}

		$last = Euromail_Webhook_Connection::last_received();
		if ( ! $last ) {
			return __( 'A secret is saved, but no signed update has arrived yet. If this does not change after a test email, check that your site accepts requests from the internet.', 'euromail-smtp-email-api' );
		}

		/* translators: %s: date and time in the site timezone */
		return sprintf( __( 'Working. The latest signed update arrived %s.', 'euromail-smtp-email-api' ), wp_date( 'Y-m-d H:i', $last ) );
	}

	/**
	 * Convert a boolean to the '1'/'0' string WordPress reliably persists
	 * and retrieves. Storing a raw PHP `false` via update_option() is not
	 * safe: WordPress's options cache can end up treating it the same as
	 * "option not set" within the same request, silently falling back to
	 * whatever default get_option() was called with instead of the value
	 * actually saved. Euromail_Settings::get() casts back to a real bool.
	 *
	 * @param bool $value Value to persist.
	 * @return string
	 */
	private static function bool_option( $value ) {
		return $value ? '1' : '0';
	}

	/**
	 * AJAX handler for the "Verify key" button.
	 *
	 * Verifies whatever key the browser posted (the field's current value,
	 * whether saved yet or not), falling back to the saved key only when
	 * the field was empty. The posted key is never written to the option —
	 * this is a read-only check.
	 */
	public function ajax_verify_key() {
		check_ajax_referer( 'euromail_verify_key', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'euromail-smtp-email-api' ) ), 403 );
		}

		$api_key = self::resolve_verification_api_key( $_POST );

		if ( '' === $api_key ) {
			wp_send_json_error( array( 'message' => __( 'No API key configured.', 'euromail-smtp-email-api' ) ) );
		}

		/**
		 * Filters the SDK client used to verify an API key, letting tests
		 * inject a fake client instead of making a real network request.
		 * Returning a non-null value here skips the plugin's own client
		 * construction entirely.
		 *
		 * @param object|null $client  Default null.
		 * @param string      $api_key The key being verified.
		 */
		$client = apply_filters( 'euromail_verify_key_client', null, $api_key );

		if ( null === $client ) {
			if ( ! EUROMAIL_SDK_LOADED ) {
				wp_send_json_error( array( 'message' => __( 'The Euromail SDK is not installed.', 'euromail-smtp-email-api' ) ) );
			}

			$client = new EuroMail\Client(
				$api_key,
				array(
					'transport'   => new Euromail_Wp_Transport(),
					'base_url'    => Euromail_Settings::get( 'euromail_api_base_url' ),
					'max_retries' => 0,
				)
			);
		}

		// The try/catch deliberately covers only the SDK call, not the
		// wp_send_json_*() calls that follow: those call wp_die()
		// internally, and in the WP AJAX test harness that throws an
		// Exception subclass to simulate it — a catch(Exception) wrapped
		// around them would swallow that and misreport success as failure.
		try {
			$access = Euromail_Key_Check::access( $client );
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
			return;
		}

		wp_send_json_success(
			array(
				'message' => Euromail_Key_Check::FULL === $access
					? __( 'Connection verified.', 'euromail-smtp-email-api' )
					: __( 'The key is valid and has limited permissions. Save it, then send a test email to check that it can send.', 'euromail-smtp-email-api' ),
			)
		);
	}

	/**
	 * Resolve which API key an AJAX verification request should check:
	 * the posted 'api_key' field when non-empty, otherwise the saved key.
	 *
	 * @param array $request Typically $_POST.
	 * @return string
	 */
	public static function resolve_verification_api_key( array $request ) {
		$submitted = isset( $request['api_key'] ) ? sanitize_text_field( wp_unslash( $request['api_key'] ) ) : '';

		return '' !== $submitted ? $submitted : (string) Euromail_Settings::get( 'euromail_api_key' );
	}

	/**
	 * Render the Send Test page.
	 */
	public function render_send_test_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$result = null;

		if ( isset( $_POST['euromail_send_test_submit'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$result = $this->send_test_email(); // Verifies euromail_send_test_nonce itself before doing anything.
		}

		$current_user = wp_get_current_user();
		$default_to   = $current_user ? $current_user->user_email : '';

		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Euromail – Send Test', 'euromail-smtp-email-api' ); ?></h1>

			<?php if ( ! Euromail_Settings::is_default_configured() ) : ?>
				<p><?php esc_html_e( 'The default connection is incomplete. Check your selected sending backend and its credentials.', 'euromail-smtp-email-api' ); ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=euromail' ) ); ?>"><?php esc_html_e( 'Open settings', 'euromail-smtp-email-api' ); ?></a>
					<?php if ( Euromail_Settings::is_configured() ) : ?>
						<?php esc_html_e( 'You can still force a test through another configured backend.', 'euromail-smtp-email-api' ); ?>
					<?php endif; ?>
				</p>
			<?php elseif ( ! Euromail_Settings::is_primary_configured() ) : ?>
				<p><?php esc_html_e( 'Only the fallback is configured. A default test will use it.', 'euromail-smtp-email-api' ); ?></p>
			<?php endif; ?>

			<?php if ( null !== $result ) : ?>
				<div class="notice <?php echo esc_attr( $result['notice'] ?? 'notice-error' ); ?>"><p>
					<?php echo esc_html( $result['message'] ); ?>
					<?php if ( ! empty( $result['log_id'] ) ) : ?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=euromail-log&action=view&id=' . (int) $result['log_id'] ) ); ?>">
							<?php
							/* translators: %d: delivery log row ID */
							printf( esc_html__( 'Log entry #%d', 'euromail-smtp-email-api' ), (int) $result['log_id'] );
							?>
						</a>
					<?php endif; ?>
				</p></div>
			<?php endif; ?>

			<?php
			$default_available = Euromail_Settings::is_configured() && ( new Euromail_Mailer() )->has_backends();
			$api_available     = $this->can_force_test( 'api' );
			$smtp_available    = $this->can_force_test( 'smtp' );
			?>
			<form class="euromail-test" method="post" action="">
				<?php wp_nonce_field( 'euromail_send_test', 'euromail_send_test_nonce' ); ?>

				<div class="euromail-test__recipient">
					<label for="euromail_test_to"><?php esc_html_e( 'Recipient email', 'euromail-smtp-email-api' ); ?></label>
					<input type="email" id="euromail_test_to" name="euromail_test_to" value="<?php echo esc_attr( $default_to ); ?>" required />
				</div>
				<fieldset>
					<legend><?php esc_html_e( 'Format', 'euromail-smtp-email-api' ); ?></legend>
					<div class="euromail-test__formats">
						<label><input type="radio" name="euromail_test_format" value="html" checked /> <?php esc_html_e( 'HTML', 'euromail-smtp-email-api' ); ?></label>
						<label><input type="radio" name="euromail_test_format" value="plain" /> <?php esc_html_e( 'Plain text', 'euromail-smtp-email-api' ); ?></label>
					</div>
				</fieldset>
				<fieldset>
					<legend><?php esc_html_e( 'Sending method', 'euromail-smtp-email-api' ); ?></legend>
					<label class="euromail-test__method">
						<input type="radio" name="euromail_test_backend" value="default" <?php checked( $default_available ); ?> <?php disabled( ! $default_available ); ?> required />
						<span><?php esc_html_e( 'Site default', 'euromail-smtp-email-api' ); ?>
							<small><?php echo $default_available ? esc_html__( 'Use your saved sending method and fallback rules.', 'euromail-smtp-email-api' ) : esc_html__( 'Default connection unavailable. Check your settings.', 'euromail-smtp-email-api' ); ?></small>
						</span>
					</label>
					<label class="euromail-test__method">
						<input type="radio" name="euromail_test_backend" value="api" <?php disabled( ! $api_available ); ?> required />
						<span><?php esc_html_e( 'EuroMail API only', 'euromail-smtp-email-api' ); ?>
							<small><?php echo $api_available ? esc_html__( 'Test the API without SMTP fallback.', 'euromail-smtp-email-api' ) : esc_html__( 'Unavailable. Check your API configuration.', 'euromail-smtp-email-api' ); ?></small>
						</span>
					</label>
					<label class="euromail-test__method">
						<input type="radio" name="euromail_test_backend" value="smtp" <?php disabled( ! $smtp_available ); ?> required />
						<span><?php esc_html_e( 'SMTP only', 'euromail-smtp-email-api' ); ?>
							<small><?php echo $smtp_available ? esc_html__( 'Test your SMTP server without API fallback.', 'euromail-smtp-email-api' ) : esc_html__( 'Unavailable. Check your SMTP configuration.', 'euromail-smtp-email-api' ); ?></small>
						</span>
					</label>
				</fieldset>
				<div class="euromail-test__actions">
					<input type="submit" name="euromail_send_test_submit" class="button button-primary" value="<?php esc_attr_e( 'Send test email', 'euromail-smtp-email-api' ); ?>" <?php disabled( ! $default_available && ! $api_available && ! $smtp_available ); ?> />
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=euromail' ) ); ?>"><?php esc_html_e( 'Edit connections', 'euromail-smtp-email-api' ); ?></a>
				</div>
			</form>
		</div>
		<?php
	}

	/**
	 * Send a test email through wp_mail() and look up the log row it produced.
	 *
	 * @return array{success: bool, message?: string, log_id?: int}
	 */
	private function send_test_email() {
		if ( ! isset( $_POST['euromail_send_test_nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['euromail_send_test_nonce'] ) ), 'euromail_send_test' ) ) {
			return array(
				'success' => false,
				'message' => __( 'Security check failed.', 'euromail-smtp-email-api' ),
			);
		}

		$to = isset( $_POST['euromail_test_to'] ) ? sanitize_email( wp_unslash( $_POST['euromail_test_to'] ) ) : '';

		if ( '' === $to || ! is_email( $to ) ) {
			return array(
				'success' => false,
				'message' => __( 'Please enter a valid email address.', 'euromail-smtp-email-api' ),
			);
		}

		$format = isset( $_POST['euromail_test_format'] ) ? sanitize_text_field( wp_unslash( $_POST['euromail_test_format'] ) ) : 'html';
		// A unique subject keeps repeated tests distinguishable in the inbox and log.
		$subject = __( 'Euromail test email', 'euromail-smtp-email-api' ) . ' [' . substr( wp_generate_uuid4(), 0, 13 ) . ']';

		if ( 'plain' === $format ) {
			$headers = 'Content-Type: text/plain; charset=UTF-8';
			$message = __( 'This is a test email sent from the Euromail WordPress plugin.', 'euromail-smtp-email-api' );
		} else {
			$headers = 'Content-Type: text/html; charset=UTF-8';
			$message = '<p>' . esc_html__( 'This is a test email sent from the Euromail WordPress plugin.', 'euromail-smtp-email-api' ) . '</p>';
		}

		$override_filter = $this->build_backend_override_filter();
		if ( false === $override_filter || ! Euromail_Settings::is_configured() ) {
			return array(
				'success' => false,
				'message' => __( 'The selected sending method is not configured. Check your Euromail settings.', 'euromail-smtp-email-api' ),
			);
		}

		if ( null !== $override_filter ) {
			add_filter( 'euromail_backends', $override_filter );
		}

		try {
			$mailer = new Euromail_Mailer();
			if ( ! $mailer->has_backends() ) {
				return array(
					'success' => false,
					'message' => __( 'No sending method is available. Check your API or SMTP settings.', 'euromail-smtp-email-api' ),
				);
			}
			$sent = wp_mail( $to, $subject, $message, $headers );
		} finally {
			if ( null !== $override_filter ) {
				remove_filter( 'euromail_backends', $override_filter );
			}
		}

		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, status, error FROM ' . Euromail_Logger::table_name() . ' WHERE mail_to = %s AND subject = %s LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
				$to,
				$subject
			)
		);

		if ( ! $row ) {
			return array(
				'success' => false,
				'notice'  => 'notice-warning',
				'message' => __( 'No matching Euromail log entry was found. Check the log before sending another test.', 'euromail-smtp-email-api' ),
			);
		}

		if ( 'queued' === $row->status ) {
			return array(
				'success' => false,
				'notice'  => 'notice-warning',
				'message' => __( 'The test email is queued for an automatic retry. Check the log before sending again.', 'euromail-smtp-email-api' ),
				'log_id'  => (int) $row->id,
			);
		}

		if ( $sent && 'sent' === $row->status ) {
			return array(
				'success' => true,
				'notice'  => 'notice-success',
				'message' => __( 'Test email sent. The sending service accepted the message. Delivery is not confirmed.', 'euromail-smtp-email-api' ),
				'log_id'  => (int) $row->id,
			);
		}

		return array(
			'success' => false,
			'notice'  => in_array( $row->status, array( 'failed', 'bounced', 'complained' ), true ) ? 'notice-error' : 'notice-info',
			/* translators: %s: recorded message status */
			'message' => sprintf( __( 'Test email status: %s.', 'euromail-smtp-email-api' ), Euromail_Log_Table::status_label( $row->status ) ) . ' ' . (string) $row->error,
			'log_id'  => (int) $row->id,
		);
	}

	/**
	 * Keep the form and the server-side override guard in sync.
	 *
	 * @param string $method Requested transport.
	 * @return bool
	 */
	private function can_force_test( $method ) {
		if ( 'api' === $method ) {
			return Euromail_Settings::is_api_configured() && class_exists( 'Euromail_Api_Backend' );
		}

		return 'smtp' === $method && Euromail_Settings::is_smtp_configured() && class_exists( 'Euromail_Smtp_Backend' );
	}

	/**
	 * Build a one-off `euromail_backends` filter callback that forces the
	 * Send Test page's chosen backend, bypassing the normal
	 * euromail_backend/euromail_fallback_enabled chain for this one send.
	 * Returns null for the "Default" choice, meaning: don't override,
	 * behave exactly as a real wp_mail() call would.
	 *
	 * @return callable|null|false False if the requested method is unavailable.
	 */
	private function build_backend_override_filter() {
		$choice = isset( $_POST['euromail_test_backend'] ) ? sanitize_text_field( wp_unslash( $_POST['euromail_test_backend'] ) ) : 'default'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- called only from send_test_email(), which verifies the nonce first.

		if ( 'default' === $choice ) {
			return null;
		}

		if ( ! $this->can_force_test( $choice ) ) {
			return false;
		}

		if ( 'api' === $choice ) {
			return function () {
				return array( 'api' => new Euromail_Api_Backend() );
			};
		}

		return function () {
			return array( 'smtp' => new Euromail_Smtp_Backend() );
		};
	}

	/**
	 * Render the read-only Domains page: the sending domains configured on
	 * euromail.dev and their verification status, via the SDK. Never
	 * fatals — an unconfigured site, a missing SDK, an insufficient-scope
	 * API key (403), or any other SDK failure all render a plain notice
	 * instead of breaking the page.
	 */
	public function render_domains_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		list( $domains, $error ) = $this->fetch_domains();

		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Euromail Domains', 'euromail-smtp-email-api' ); ?></h1>

			<?php if ( null !== $error ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( $error ); ?></p></div>
			<?php elseif ( empty( $domains ) ) : ?>
				<p><?php esc_html_e( 'No domains found.', 'euromail-smtp-email-api' ); ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Domain', 'euromail-smtp-email-api' ); ?></th>
							<th><?php esc_html_e( 'Status', 'euromail-smtp-email-api' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $domains as $domain ) : ?>
							<tr>
								<td><?php echo esc_html( $this->domain_field( $domain, array( 'domain', 'name' ), '—' ) ); ?></td>
								<td><?php echo esc_html( $this->domain_status_label( $domain ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<p class="description"><?php esc_html_e( 'Sends from an unverified domain are sandboxed and may not be delivered.', 'euromail-smtp-email-api' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Fetch the domain list via the SDK.
	 *
	 * @return array{0: array[]|null, 1: string|null} [domains, error message].
	 */
	private function fetch_domains() {
		if ( ! Euromail_Settings::is_api_configured() ) {
			return array( null, __( 'Configure an API key to view domains.', 'euromail-smtp-email-api' ) );
		}

		if ( ! EUROMAIL_SDK_LOADED ) {
			return array( null, __( 'The Euromail SDK is not installed.', 'euromail-smtp-email-api' ) );
		}

		/**
		 * Filters the SDK client used to list domains, letting tests inject
		 * a fake client instead of making a real network request.
		 *
		 * @param object|null $client Default null.
		 */
		$client = apply_filters( 'euromail_domains_client', null );

		if ( null === $client ) {
			$client = new EuroMail\Client(
				Euromail_Settings::get( 'euromail_api_key' ),
				array(
					'transport'   => new Euromail_Wp_Transport(),
					'base_url'    => Euromail_Settings::get( 'euromail_api_base_url' ),
					'max_retries' => 0,
				)
			);
		}

		try {
			$domains = $client->domains->all();

			// The SDK returns domains as raw arrays with no typed model —
			// defend against a malformed/unexpected element (e.g. a
			// string) reaching domain_field()/domain_status_label(), which
			// both require an array and would otherwise fatal the page.
			$domains = is_array( $domains ) ? array_values( array_filter( $domains, 'is_array' ) ) : array();

			return array( $domains, null );
		} catch ( EuroMail\Exceptions\AuthenticationException $e ) {
			return array( null, __( 'The configured API key does not have permission to list domains.', 'euromail-smtp-email-api' ) );
		} catch ( Throwable $e ) {
			return array( null, $e->getMessage() );
		}
	}

	/**
	 * Read the first present key from a raw domain array (the SDK returns
	 * domains as plain arrays, not a typed model).
	 *
	 * @param array    $domain  Raw domain array.
	 * @param string[] $keys    Candidate key names, in priority order.
	 * @param string   $fallback Value to use when none of $keys are present.
	 * @return string
	 */
	private function domain_field( array $domain, array $keys, $fallback ) {
		foreach ( $keys as $key ) {
			if ( isset( $domain[ $key ] ) && '' !== (string) $domain[ $key ] ) {
				return (string) $domain[ $key ];
			}
		}

		return $fallback;
	}

	/**
	 * @param array $domain Raw domain array.
	 * @return string
	 */
	private function domain_status_label( array $domain ) {
		if ( isset( $domain['status'] ) && '' !== (string) $domain['status'] ) {
			return (string) $domain['status'];
		}

		if ( isset( $domain['verified'] ) ) {
			return $domain['verified'] ? __( 'verified', 'euromail-smtp-email-api' ) : __( 'unverified', 'euromail-smtp-email-api' );
		}

		return '—';
	}

	/**
	 * Render the Log page: a WP_List_Table of delivery attempts, with
	 * status filter views, Resend/Delete row actions, and a bulk Delete
	 * action — or, for `?action=view`, a single row's full detail.
	 *
	 * Resend/Delete/Refresh status are no longer handled here: by the time
	 * this callback runs, admin-header.php has already sent output, which
	 * is too late for their wp_safe_redirect(). See
	 * maybe_handle_log_page_actions(), wired to `load-{$log_page_hook}`.
	 */
	public function render_log_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( isset( $_GET['action'], $_GET['id'] ) && in_array( sanitize_text_field( wp_unslash( $_GET['action'] ) ), array( 'view', 'refresh_status' ), true ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$this->render_log_detail_page( absint( $_GET['id'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$table = new Euromail_Log_Table();
		$table->prepare_items();

		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Euromail Log', 'euromail-smtp-email-api' ); ?></h1>

			<?php $this->render_log_notice(); ?>

			<form method="get">
				<input type="hidden" name="page" value="euromail-log" />
				<?php $table->views(); ?>
				<?php $table->search_box( __( 'Search', 'euromail-smtp-email-api' ), 'euromail-log-search' ); ?>
				<?php $table->display(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Render the detail view for a single log row: every column, the
	 * webhook events timeline, and a readable preview of the stored
	 * payload. The "Refresh status" action itself (?action=refresh_status)
	 * is handled earlier, on `load-{$log_page_hook}` — by the time this
	 * runs, a refresh request has already redirected to ?action=view.
	 *
	 * @param int $id Log row ID.
	 */
	private function render_log_detail_page( $id ) {
		$row = Euromail_Logger::get( $id );

		$back_url = admin_url( 'admin.php?page=euromail-log' );

		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Euromail Log Entry', 'euromail-smtp-email-api' ); ?></h1>

			<p><a href="<?php echo esc_url( $back_url ); ?>">&larr; <?php esc_html_e( 'Back to the log', 'euromail-smtp-email-api' ); ?></a></p>

			<?php $this->render_log_notice(); ?>

			<?php if ( ! $row ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'This log entry no longer exists.', 'euromail-smtp-email-api' ); ?></p></div>
				<?php return; ?>
			<?php endif; ?>

			<h2><?php esc_html_e( 'What happened?', 'euromail-smtp-email-api' ); ?></h2>
			<p class="euromail-delivery-guidance">
				<strong><?php echo esc_html( Euromail_Log_Table::status_label( $row['status'] ) ); ?></strong>
				<?php echo esc_html( Euromail_Log_Table::delivery_guidance( $row ) ); ?>
			</p>

			<?php if ( 'api' === $row['backend'] && ! empty( $row['api_id'] ) ) : ?>
				<p>
					<a class="button" href="<?php echo esc_url( $this->refresh_status_url( $row['id'] ) ); ?>">
						<?php esc_html_e( 'Refresh status', 'euromail-smtp-email-api' ); ?>
					</a>
				</p>
			<?php endif; ?>

			<table class="form-table">
				<tr><th scope="row"><?php esc_html_e( 'ID', 'euromail-smtp-email-api' ); ?></th><td><?php echo esc_html( $row['id'] ); ?></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Status', 'euromail-smtp-email-api' ); ?></th><td><?php echo esc_html( Euromail_Log_Table::status_label( $row['status'] ) ); ?></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Backend', 'euromail-smtp-email-api' ); ?></th><td><?php echo esc_html( '' !== (string) $row['backend'] ? $row['backend'] : '—' ); ?></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Created', 'euromail-smtp-email-api' ); ?></th><td><?php echo esc_html( $row['created_at'] ); ?></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Updated', 'euromail-smtp-email-api' ); ?></th><td><?php echo esc_html( $row['updated_at'] ); ?></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'From', 'euromail-smtp-email-api' ); ?></th><td><?php echo esc_html( $row['mail_from'] ); ?></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'To', 'euromail-smtp-email-api' ); ?></th><td><?php echo esc_html( $row['mail_to'] ); ?></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Subject', 'euromail-smtp-email-api' ); ?></th><td><?php echo esc_html( $row['subject'] ); ?></td></tr>
				<?php $order = ! empty( $row['order_id'] ) && function_exists( 'wc_get_order' ) ? wc_get_order( $row['order_id'] ) : null; ?>
				<?php if ( $order ) : ?>
					<tr><th scope="row"><?php esc_html_e( 'Order', 'euromail-smtp-email-api' ); ?></th><td><a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>">#<?php echo esc_html( $order->get_order_number() ); ?></a></td></tr>
				<?php endif; ?>
				<tr><th scope="row"><?php esc_html_e( 'Attempts', 'euromail-smtp-email-api' ); ?></th><td><?php echo esc_html( $row['attempts'] ); ?></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Next attempt', 'euromail-smtp-email-api' ); ?></th><td><?php echo esc_html( '' !== (string) $row['next_attempt_at'] ? $row['next_attempt_at'] : '—' ); ?></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Message ID', 'euromail-smtp-email-api' ); ?></th><td><?php echo esc_html( '' !== (string) $row['message_id'] ? $row['message_id'] : '—' ); ?></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'API ID', 'euromail-smtp-email-api' ); ?></th><td><?php echo esc_html( '' !== (string) $row['api_id'] ? $row['api_id'] : '—' ); ?></td></tr>
				<?php if ( ! empty( $row['parent_id'] ) ) : ?>
					<tr><th scope="row"><?php esc_html_e( 'Original submission', 'euromail-smtp-email-api' ); ?></th><td>#<?php echo esc_html( $row['parent_id'] ); ?></td></tr>
				<?php else : ?>
					<tr><th scope="row"><?php esc_html_e( 'Idempotency key', 'euromail-smtp-email-api' ); ?></th><td><code><?php echo esc_html( $row['idempotency_key'] ); ?></code></td></tr>
				<?php endif; ?>
				<tr><th scope="row"><?php esc_html_e( 'Error', 'euromail-smtp-email-api' ); ?></th><td><?php echo esc_html( '' !== (string) $row['error'] ? $row['error'] : '—' ); ?></td></tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Events', 'euromail-smtp-email-api' ); ?></th>
					<td>
						<?php $events = self::decode_events( $row['events'] ); ?>
						<?php if ( empty( $events ) ) : ?>
							<em><?php esc_html_e( 'No events recorded.', 'euromail-smtp-email-api' ); ?></em>
						<?php else : ?>
							<table class="widefat striped" style="max-width: 960px;">
								<thead>
									<tr>
										<th><?php esc_html_e( 'Time', 'euromail-smtp-email-api' ); ?></th>
										<th><?php esc_html_e( 'Event', 'euromail-smtp-email-api' ); ?></th>
										<th><?php esc_html_e( 'Details', 'euromail-smtp-email-api' ); ?></th>
									</tr>
								</thead>
								<tbody>
									<?php foreach ( Euromail_Delivery_Event::chronological( $events ) as $event ) : ?>
										<?php $copy_type = Euromail_Delivery_Event::copy_type( $event ); ?>
										<tr>
											<td><?php echo esc_html( Euromail_Delivery_Event::local_time( $event ) ); ?></td>
											<td>
												<?php echo esc_html( Euromail_Delivery_Event::label( $event ) ); ?>
												<?php if ( '' !== $copy_type ) : ?>
													<br /><span class="description"><?php echo esc_html( strtoupper( $copy_type ) . ': ' . Euromail_Delivery_Event::copy_recipient( $event ) ); ?></span>
												<?php endif; ?>
											</td>
											<td style="overflow-wrap: anywhere;"><?php echo esc_html( Euromail_Delivery_Event::detail( $event ) ); ?></td>
										</tr>
									<?php endforeach; ?>
								</tbody>
							</table>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Stored payload', 'euromail-smtp-email-api' ); ?></th>
					<td>
						<?php if ( empty( $row['payload'] ) ) : ?>
							<em><?php esc_html_e( 'Not stored.', 'euromail-smtp-email-api' ); ?></em>
						<?php else : ?>
							<pre style="max-width: 100%; overflow-x: auto; white-space: pre-wrap;"><?php echo esc_html( wp_json_encode( json_decode( $row['payload'], true ), JSON_PRETTY_PRINT ) ); ?></pre>
						<?php endif; ?>
					</td>
				</tr>
			</table>
		</div>
		<?php
	}

	/**
	 * Decode a row's stored events JSON into a display-ready array,
	 * tolerating a missing/unreadable value.
	 *
	 * @param string|null $events_json Raw 'events' column value.
	 * @return array
	 */
	private static function decode_events( $events_json ) {
		if ( empty( $events_json ) ) {
			return array();
		}

		$decoded = json_decode( $events_json, true );

		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * @param int $id Log row ID.
	 * @return string Nonce'd URL for the "Refresh status" action.
	 */
	private function refresh_status_url( $id ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'page'   => 'euromail-log',
					'action' => 'refresh_status',
					'id'     => $id,
				),
				admin_url( 'admin.php' )
			),
			'euromail_refresh_status_' . $id
		);
	}

	/**
	 * Dispatch any redirect-emitting Log page action (Resend, Delete,
	 * Refresh status) on `load-{$log_page_hook}`, fired by WordPress before
	 * admin-header.php sends any output. Calling wp_safe_redirect() from
	 * within the page's own render callback (render_log_page() /
	 * render_log_detail_page()) does not work: admin.php has already
	 * required admin-header.php — echoing the full page chrome (doctype,
	 * head, admin bar) — before invoking that callback, so the redirect
	 * header can no longer be sent. This hook runs early enough.
	 */
	public function maybe_handle_log_page_actions() {
		if ( ! isset( $_GET['action'], $_GET['id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$action = sanitize_text_field( wp_unslash( $_GET['action'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$id     = absint( $_GET['id'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( 'refresh_status' === $action ) {
			$this->maybe_handle_refresh_status( $id );
			return;
		}

		if ( in_array( $action, array( 'resend', 'delete' ), true ) ) {
			$this->maybe_handle_log_row_action();
		}
	}

	/**
	 * Handle the "Refresh status" action (a GET request from the detail
	 * page's own button), then redirect back to a clean ?action=view URL
	 * so reloading the page never repeats it.
	 *
	 * @param int $id Log row ID.
	 */
	private function maybe_handle_refresh_status( $id ) {
		if ( ! isset( $_GET['action'] ) || 'refresh_status' !== sanitize_text_field( wp_unslash( $_GET['action'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		check_admin_referer( 'euromail_refresh_status_' . $id );

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$notice = $this->refresh_status_from_api( $id );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'                => 'euromail-log',
					'action'              => 'view',
					'id'                  => $id,
					'euromail_log_notice' => $notice,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Fetch the current status/events for an API-sent row from
	 * euromail.dev and sync them onto the row. The API's status is applied
	 * through the same Euromail_Status_Promoter rules the webhook receiver
	 * uses — no demotion, bounced/complained permanent, an unrecognized
	 * status ignored — since euromail.dev's own record can itself lag
	 * behind a webhook this site already processed. Events are merged
	 * (deduped by type+timestamp), not replaced: a webhook-recorded event
	 * must survive a refresh even if the API's response for this call
	 * happens to omit it.
	 *
	 * @param int $id Log row ID.
	 * @return string Notice key: 'refreshed', 'refresh_not_available', or 'refresh_failed'.
	 */
	public function refresh_status_from_api( $id ) {
		$row = Euromail_Logger::get( $id );

		if ( ! $row || 'api' !== $row['backend'] || empty( $row['api_id'] ) ) {
			return 'refresh_not_available';
		}

		if ( ! EUROMAIL_SDK_LOADED || ! Euromail_Settings::is_api_configured() ) {
			return 'refresh_failed';
		}

		/**
		 * Filters the SDK client used by "Refresh status", letting tests
		 * inject a fake client instead of making a real network request.
		 *
		 * @param object|null $client Default null.
		 */
		$client = apply_filters( 'euromail_refresh_status_client', null );

		if ( null === $client ) {
			$client = new EuroMail\Client(
				Euromail_Settings::get( 'euromail_api_key' ),
				array(
					'transport'   => new Euromail_Wp_Transport(),
					'base_url'    => Euromail_Settings::get( 'euromail_api_base_url' ),
					'max_retries' => 0,
				)
			);
		}

		try {
			$details = $client->emails->get( $row['api_id'] );
		} catch ( Throwable $e ) {
			return 'refresh_failed';
		}

		$api_events = array();
		$status     = Euromail_Delivery_Event::log_status( (string) ( $details->status ?? '' ) );
		$record     = $details->raw['email'] ?? array();

		foreach ( (array) $details->events as $event ) {
			$event        = (array) $event;
			$api_events[] = array(
				'type'      => $event['event_type'] ?? $event['type'] ?? $event['event'] ?? '',
				'timestamp' => isset( $event['timestamp'] ) ? $event['timestamp'] : ( isset( $event['created_at'] ) ? $event['created_at'] : '' ),
				'raw'       => $event,
			);
			$index        = count( $api_events ) - 1;
			$row_status   = Euromail_Delivery_Event::row_status( $api_events[ $index ] );

			// The API keeps the receiving server's reply on the email, not on
			// the event. Webhooks carry both together, so store it that way.
			if ( 'delivered' === $row_status ) {
				$api_events[ $index ]['raw'] += array( 'smtp_response' => $record['smtp_response'] ?? null );
			} elseif ( in_array( $row_status, array( 'bounced', 'failed' ), true ) ) {
				$api_events[ $index ]['raw'] += array( 'reason' => $record['error_message'] ?? null );
			}

			// Bounces, complaints and opens after acceptance may leave the
			// email's own status at 'sent'.
			$status = Euromail_Status_Promoter::promote( $status, $row_status );
		}

		$saved = Euromail_Logger::merge_delivery_events( $row, $status, $api_events );
		return $saved ? 'refreshed' : 'refresh_failed';
	}

	/**
	 * Print a notice for the outcome of a just-completed row action, based
	 * on the `euromail_log_notice` query var set by the post-action
	 * redirect in maybe_handle_log_row_action().
	 */
	private function render_log_notice() {
		if ( ! isset( $_GET['euromail_log_notice'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$notice = sanitize_text_field( wp_unslash( $_GET['euromail_log_notice'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$messages = array(
			'deleted'                   => array( 'success', __( 'Log entry deleted.', 'euromail-smtp-email-api' ) ),
			'resent'                    => array( 'success', __( 'Email resent successfully.', 'euromail-smtp-email-api' ) ),
			'resend_queued'             => array( 'success', __( 'Resend queued for another attempt.', 'euromail-smtp-email-api' ) ),
			'resend_failed'             => array( 'error', __( 'Resend did not complete. Check the log and confirm whether the provider accepted the message.', 'euromail-smtp-email-api' ) ),
			/* translators: %s: attachment filename */
			'resend_missing_attachment' => array( 'error', __( 'Could not resend this email: attachment "%s" is missing, has changed or cannot be verified. Send a new message with the correct file.', 'euromail-smtp-email-api' ) ),
			'resend_not_allowed'        => array( 'error', __( 'Resend is unavailable for accepted, uncertain or in-progress messages.', 'euromail-smtp-email-api' ) ),
			'refreshed'                 => array( 'success', __( 'Status refreshed from Euromail.', 'euromail-smtp-email-api' ) ),
			'refresh_not_available'     => array( 'error', __( 'Could not refresh status: this entry was not sent through the Euromail API.', 'euromail-smtp-email-api' ) ),
			'refresh_failed'            => array( 'error', __( 'Could not refresh status: the Euromail API request failed.', 'euromail-smtp-email-api' ) ),
		);

		if ( ! isset( $messages[ $notice ] ) ) {
			return;
		}

		list( $type, $text ) = $messages[ $notice ];

		if ( 'resend_missing_attachment' === $notice && isset( $_GET['euromail_log_notice_detail'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$text = sprintf( $text, sanitize_text_field( wp_unslash( $_GET['euromail_log_notice_detail'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $type ), esc_html( $text ) );
	}

	/**
	 * Handle a Resend or Delete row action link, then redirect back to a
	 * clean log page URL (so reloading the page never repeats the action).
	 */
	private function maybe_handle_log_row_action() {
		if ( ! isset( $_GET['action'], $_GET['id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$action = sanitize_text_field( wp_unslash( $_GET['action'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$id     = absint( $_GET['id'] );

		if ( ! in_array( $action, array( 'resend', 'delete' ), true ) || $id <= 0 ) {
			return;
		}

		check_admin_referer( 'euromail_log_action_' . $id );

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$notice = $this->process_log_row_action( $action, $id );

		$redirect_args = array(
			'page'                => 'euromail-log',
			'euromail_log_notice' => $notice,
		);

		if ( null !== $this->last_resend_missing_attachment ) {
			$redirect_args['euromail_log_notice_detail'] = $this->last_resend_missing_attachment;
		}

		wp_safe_redirect( add_query_arg( $redirect_args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Perform a Resend or Delete row action and return the notice key for
	 * it. Split out from maybe_handle_log_row_action() so the actual
	 * behavior is testable without also triggering its redirect + exit.
	 *
	 * @param string $action 'resend' or 'delete'.
	 * @param int    $id     Log row ID.
	 * @return string Notice key: 'deleted', 'resent', 'resend_queued', 'resend_failed', 'resend_missing_attachment', or 'resend_not_allowed'.
	 */
	public function process_log_row_action( $action, $id ) {
		if ( 'delete' === $action ) {
			Euromail_Logger::delete( $id );
			return 'deleted';
		}

		return $this->resend_log_row( $id );
	}

	/**
	 * Claim the original row before submitting. Messages with retained bodies
	 * must match the original file digests. Only pending or opted-in retries
	 * may store the reconstructed attachment content.
	 *
	 * @param int $id Log row ID.
	 * @return string Notice key: 'resent', 'resend_queued', 'resend_failed', 'resend_missing_attachment', or 'resend_not_allowed'.
	 */
	private function resend_log_row( $id ) {
		$this->last_resend_missing_attachment = null;

		$row = Euromail_Logger::get( $id );

		if ( ! $row ) {
			return 'resend_failed';
		}

		// A stale link, a double-submitted request, or a race with the
		// cron worker could point this at a row that has already been
		// delivered ('sent') or is actively being processed ('sending')
		// elsewhere — resending either would risk a duplicate send or
		// stepping on an in-flight attempt. Only a row that is actually
		// done failing ('failed') or already waiting for its own retry
		// ('queued') is a valid resend target.
		if ( ! empty( $row['api_id'] ) || ! in_array( $row['status'], array( 'failed', 'queued' ), true ) ) {
			return 'resend_not_allowed';
		}

		if ( empty( $row['payload'] ) ) {
			return 'resend_failed';
		}

		$email = json_decode( $row['payload'], true );

		if ( ! is_array( $email ) ) {
			return 'resend_failed';
		}

		$missing_attachment = $this->rehydrate_attachments_for_resend( $email );

		if ( null !== $missing_attachment ) {
			$this->last_resend_missing_attachment = $missing_attachment;
			return 'resend_missing_attachment';
		}

		// Cron may have claimed this row while we read its attachment files.
		// Already pending mail may finish even after the setting is disabled.
		$allow_retry = 'queued' === $row['status'] || Euromail_Settings::get( 'euromail_queue_enabled' );
		if ( ! Euromail_Logger::claim_manual_resend( $row, $email, $allow_retry ) ) {
			return 'resend_not_allowed';
		}

		Euromail_Queue::process_claimed( $id, $email, $allow_retry );

		$row = Euromail_Logger::get( $id );

		if ( $row && 'sent' === $row['status'] ) {
			return 'resent';
		}

		return ( $row && 'queued' === $row['status'] ) ? 'resend_queued' : 'resend_failed';
	}

	/**
	 * Fill in 'content' for any attachment in a decoded payload that is
	 * missing it (a redacted terminal-row payload being resent), reading
	 * fresh bytes from its stored 'path'. Attachments that already carry
	 * content are left untouched. Mutates $email in place.
	 *
	 * @param array $email Canonical email array, modified by reference.
	 * @return string|null The filename of the first attachment whose file
	 *                      no longer exists, or null when every attachment
	 *                      could be resent.
	 */
	private function rehydrate_attachments_for_resend( array &$email ) {
		if ( empty( $email['attachments'] ) ) {
			return null;
		}

		foreach ( $email['attachments'] as &$attachment ) {
			if ( isset( $attachment['content'] ) ) {
				// Pending retries already carry the original bytes.
				continue;
			}

			$bytes = Euromail_Email_Normalizer::read_attachment( $attachment['path'] ?? '' );
			if ( false === $bytes || strlen( $bytes ) > Euromail_Email_Normalizer::MAX_ATTACHMENT_BYTES ||
				empty( $attachment['sha256'] ) || hash( 'sha256', $bytes ) !== $attachment['sha256'] ) {
				return $attachment['filename'] ?? '';
			}
			$attachment['content'] = base64_encode( $bytes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
		unset( $attachment );

		return null;
	}
}
