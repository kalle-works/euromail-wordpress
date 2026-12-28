<?php
/**
 * Euromail configuration and connection Site Health test.
 *
 * @package Euromail
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers an async Site Health test: good when the plugin is configured
 * and (API backend) the API is reachable with the stored key, or (SMTP
 * backend) the SMTP configuration is complete.
 */
class Euromail_Site_Health {

	/**
	 * The test slug, registered with Site Health and used to build the
	 * `wp_ajax_health-check-{slug}` hook name. Core's own site-health.js
	 * computes that action name as
	 * `'health-check-' + this.test.replace( '_', '-' )` — a *non-global*
	 * replace, so it only swaps the FIRST underscore. A slug containing an
	 * underscore (e.g. the previous 'euromail_can_send') therefore made the
	 * JS-computed action name ('health-check-euromail-can_send') diverge
	 * from a hook registered against the raw slug
	 * ('wp_ajax_health-check-euromail_can_send') — the async test's AJAX
	 * request would 400 with no matching handler. A slug with NO
	 * underscores at all makes that replace() a no-op, so this can never
	 * drift out of sync again.
	 *
	 * @var string
	 */
	const SLUG = 'euromail-can-send';

	/**
	 * Hook into WordPress.
	 */
	public function init() {
		add_filter( 'site_status_tests', array( $this, 'register_test' ) );
		add_action( 'wp_ajax_health-check-' . self::SLUG, array( $this, 'ajax_run_test' ) );
	}

	/**
	 * Register the async test with Site Health. `async_direct_test` lets
	 * WP_Site_Health's own weekly `wp_site_health_scheduled_check` cron
	 * invoke the test directly (perform_test() calls it as a plain
	 * callable) — without it, this test would only ever run when an admin
	 * happened to load wp-admin/site-health.php and its JS fired the async
	 * AJAX request, never on the scheduled background check.
	 *
	 * @param array $tests Existing tests.
	 * @return array
	 */
	public function register_test( array $tests ) {
		$tests['async'][ self::SLUG ] = array(
			'label'             => __( 'Euromail configuration and connection', 'euromail-smtp-email-api' ),
			'test'              => self::SLUG,
			'async_direct_test' => array( $this, 'run_test' ),
		);

		return $tests;
	}

	/**
	 * AJAX handler Site Health's JS calls for the async test.
	 */
	public function ajax_run_test() {
		check_ajax_referer( 'health-check-site-status' );

		if ( ! current_user_can( 'view_site_health_checks' ) ) {
			wp_send_json_error();
		}

		wp_send_json_success( $this->run_test() );
	}

	/**
	 * Run the test and build its Site Health result shape.
	 *
	 * @return array
	 */
	public function run_test() {
		$result = array(
			'label'       => __( 'Euromail API connection verified', 'euromail-smtp-email-api' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Email', 'euromail-smtp-email-api' ),
				'color' => 'blue',
			),
			'description' => sprintf( '<p>%s</p>', esc_html__( 'The API accepted the account request. Sending has not been tested. Use Send Test to verify your settings.', 'euromail-smtp-email-api' ) ),
			'actions'     => sprintf(
				'<p><a href="%s">%s</a></p>',
				esc_url( admin_url( 'admin.php?page=euromail' ) ),
				esc_html__( 'Open Euromail settings', 'euromail-smtp-email-api' )
			),
			'test'        => self::SLUG,
		);

		if ( ! Euromail_Settings::is_configured() ) {
			return $this->fail(
				$result,
				'recommended',
				__( 'Euromail is not configured', 'euromail-smtp-email-api' ),
				__( 'wp_mail() is not yet routed through Euromail. Add an API key or SMTP settings to start sending through it.', 'euromail-smtp-email-api' )
			);
		}

		$backend = Euromail_Settings::get( 'euromail_backend' );

		if ( 'smtp' === $backend ) {
			if ( ! Euromail_Settings::is_smtp_configured() ) {
				return $this->fail(
					$result,
					'critical',
					__( 'Euromail SMTP settings are incomplete', 'euromail-smtp-email-api' ),
					__( 'The SMTP backend is selected, but the host, username, or password is missing.', 'euromail-smtp-email-api' )
				);
			}

			$result['label']       = __( 'Euromail SMTP settings are complete', 'euromail-smtp-email-api' );
			$result['description'] = '<p>' . esc_html__( 'Connection and authentication have not been tested. Use Send Test with SMTP to verify your settings.', 'euromail-smtp-email-api' ) . '</p>';
			return $result;
		}

		if ( ! Euromail_Settings::is_api_configured() ) {
			return $this->fail(
				$result,
				'critical',
				__( 'Euromail API key is missing', 'euromail-smtp-email-api' ),
				__( 'The API backend is selected, but no API key is configured.', 'euromail-smtp-email-api' )
			);
		}

		if ( ! EUROMAIL_SDK_LOADED ) {
			return $this->fail(
				$result,
				'critical',
				__( 'The Euromail SDK is not installed', 'euromail-smtp-email-api' ),
				__( 'The API backend is selected, but the euromail/euromail-php library is missing.', 'euromail-smtp-email-api' )
			);
		}

		/**
		 * Filters the SDK client used for the Site Health check, letting
		 * tests inject a fake client instead of making a real network
		 * request.
		 *
		 * @param object|null $client Default null.
		 */
		$client = apply_filters( 'euromail_site_health_client', null );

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
			$access = Euromail_Key_Check::access( $client );
		} catch ( Throwable $e ) {
			return $this->fail(
				$result,
				'critical',
				__( 'Euromail API verification failed', 'euromail-smtp-email-api' ),
				$e->getMessage()
			);
		}

		if ( Euromail_Key_Check::LIMITED === $access ) {
			$result['label']       = __( 'Euromail recognizes the API key', 'euromail-smtp-email-api' );
			$result['description'] = '<p>' . esc_html__( 'The key has limited permissions, and this check cannot tell whether they include sending. Use Send Test to find out.', 'euromail-smtp-email-api' ) . '</p>';
		}

		$result['actions'] = sprintf(
			'<p><a href="%s">%s</a></p>',
			esc_url( admin_url( 'admin.php?page=euromail-test' ) ),
			esc_html__( 'Open Send Test', 'euromail-smtp-email-api' )
		);

		return $result;
	}

	/**
	 * Overwrite a passing result with a failing one.
	 *
	 * @param array  $result      Base result array.
	 * @param string $status      'recommended' or 'critical'.
	 * @param string $label       Short label.
	 * @param string $description Actionable explanation.
	 * @return array
	 */
	private function fail( array $result, $status, $label, $description ) {
		$result['status']      = $status;
		$result['label']       = $label;
		$result['description'] = sprintf( '<p>%s</p>', esc_html( $description ) );

		return $result;
	}
}
