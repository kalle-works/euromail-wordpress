import { test, expect } from '@playwright/test';
import { execFileSync } from 'child_process';
import { createHmac, randomUUID } from 'crypto';
import { readFileSync, rmSync } from 'fs';
import { join } from 'path';
import { login } from './helpers';

const MOCK_API = 'http://localhost:8825';
const WEBHOOK_SECRET = 'e2e-woocommerce-webhook-secret';

function wp( ...args: string[] ): string {
	return execFileSync( 'npx', [ 'wp-env', 'run', 'cli', 'wp', '--', ...args ], {
		encoding: 'utf8',
		timeout: 180_000,
	} );
}

let activatedForTest = false;

test.beforeAll( () => {
	test.setTimeout( 240_000 );
	// This suite must only send through the local mock API, including during
	// WooCommerce activation. Fail closed if pointed at any other service.
	wp( 'eval', `
		if ( Euromail_Settings::get("euromail_api_base_url") !== "http://host.docker.internal:8825" ) {
			throw new RuntimeException("WooCommerce tests require the local mock API");
		}
		update_option("euromail_backend", "api");
		update_option("euromail_api_key", "em_live_e2etest");
		update_option("euromail_webhook_secret", "${ WEBHOOK_SECRET }");
		update_option("euromail_fallback_enabled", "0");
		update_option("euromail_queue_enabled", "0");
		update_option("euromail_force_from_enabled", "0");
	` );
	// Use a real, reproducible WooCommerce installation in the local wp-env.
	// Don't replace or deactivate an existing developer installation.
	try {
		wp( 'plugin', 'is-installed', 'woocommerce' );
	} catch {
		wp( 'plugin', 'install', 'woocommerce', '--version=11.4.1' );
	}
	try {
		wp( 'plugin', 'is-active', 'woocommerce' );
	} catch {
		// WooCommerce's installer may emit a WordPress.org update-check
		// warning on offline runners. Keep PHP warnings in the debug log
		// during fixture activation only, and still fail on activation errors.
		wp( 'eval', `
			require_once ABSPATH . "wp-admin/includes/plugin.php";
			$display_errors = ini_set("display_errors", "0");
			try {
				$result = activate_plugin("woocommerce/woocommerce.php");
			} finally {
				ini_set("display_errors", $display_errors);
			}
			if (is_wp_error($result)) {
				WP_CLI::error($result->get_error_message() . " " . print_r($result->get_error_data(), true));
			}
			if (!is_plugin_active("woocommerce/woocommerce.php")) {
				WP_CLI::error("WooCommerce did not activate");
			}
		` );
		activatedForTest = true;
	}
	wp( 'eval', 'if ( WC_VERSION !== "11.4.1" ) { throw new RuntimeException("WooCommerce 11.4.1 is required for this suite"); }' );
} );

test.afterAll( () => {
	test.setTimeout( 180_000 );
	if ( activatedForTest ) {
		wp( 'plugin', 'deactivate', 'woocommerce' );
	}
} );

for ( const hpos of [ false, true ] ) {
	test( `WooCommerce ${ hpos ? 'HPOS' : 'classic' } order shows independent recipient outcomes`, async ( { page, request } ) => {
		test.setTimeout( 240_000 );
		await request.post( `${ MOCK_API }/_reset` );
		wp( 'option', 'update', 'woocommerce_custom_orders_table_data_sync_enabled', 'yes' );
		wp( 'option', 'update', 'woocommerce_custom_orders_table_enabled', hpos ? 'yes' : 'no' );

		const fixtureFilename = `.woocommerce-fixture-${ randomUUID() }.json`;
		const fixturePath = join( __dirname, fixtureFilename );
		// wp-env's CLI output can be decorated or redirected by its Docker
		// runner. Exchange the synthetic fixture via the mounted plugin tree.
		let fixture: { url: string; rows: { mail_to: string; api_id: string }[] };
		try {
			wp( 'eval', `
			global $wpdb;
			if ( \\Automattic\\WooCommerce\\Utilities\\OrderUtil::custom_orders_table_usage_is_enabled() !== ${ hpos ? 'true' : 'false' } ) {
				throw new RuntimeException("Unexpected order storage");
			}
			$order = wc_create_order();
			$order->set_billing_email("buyer@example.com");
			$order->set_billing_first_name("Test Buyer");
			$order->save();
			// A second recipient should have its own outcome, and a nested
			// ordinary wp_mail from another plugin must not appear on the order.
			add_filter("woocommerce_email_recipient_customer_processing_order", function($to) {
				return $to . ", copy@example.com";
			});
			add_filter("wp_mail", function($atts) {
				static $nested = false;
				if (!$nested) {
					$nested = true;
					wp_mail("unrelated@example.com", "Unrelated mail", "Body");
				}
				return $atts;
			});
			WC()->mailer()->get_emails()["WC_Email_Customer_Processing_Order"]->trigger($order->get_id(), $order);
			$rows = $wpdb->get_results($wpdb->prepare(
				"SELECT mail_to, api_id FROM " . Euromail_Logger::table_name() . " WHERE order_id = %d",
				$order->get_id()
			), ARRAY_A);
			$nested_row = $wpdb->get_row($wpdb->prepare(
				"SELECT order_id, status FROM " . Euromail_Logger::table_name() . " WHERE mail_to = %s AND subject = %s ORDER BY id DESC LIMIT 1",
				"unrelated@example.com", "Unrelated mail"
			), ARRAY_A);
			if (!$nested_row || $nested_row["order_id"] !== null || $nested_row["status"] !== "sent") {
				throw new RuntimeException("Nested mail was not logged independently");
			}
			$recipients = array_column($rows, "mail_to");
			sort($recipients);
			if ($recipients !== array("buyer@example.com", "copy@example.com") || count(array_filter(array_column($rows, "api_id"))) !== 2) {
				throw new RuntimeException("Expected two independent accepted order emails");
			}
			$fixture = wp_json_encode(array("url" => $order->get_edit_order_url(), "rows" => $rows));
			if (false === file_put_contents(EUROMAIL_PLUGIN_DIR . "e2e/${ fixtureFilename }", $fixture)) {
				throw new RuntimeException("Could not write WooCommerce fixture");
			}
			` );
			fixture = JSON.parse( readFileSync( fixturePath, 'utf8' ) );
		} finally {
			rmSync( fixturePath, { force: true } );
		}
		expect( fixture.rows.map( row => row.mail_to ).sort() ).toEqual( [ 'buyer@example.com', 'copy@example.com' ] );
		expect( fixture.rows.every( row => row.api_id ) ).toBeTruthy();

		await login( page );
		await page.goto( fixture.url );
		const panel = page.locator( '#euromail-order-emails' );
		const buyer = panel.getByRole( 'row' ).filter( { hasText: 'buyer@example.com' } );
		const copy = panel.getByRole( 'row' ).filter( { hasText: 'copy@example.com' } );
		await expect( buyer ).toContainText( 'Sent' );
		await expect( copy ).toContainText( 'Sent' );
		await expect( panel ).not.toContainText( 'unrelated@example.com' );
		await expect( panel ).not.toContainText( 'Delivered' );

		for ( const row of fixture.rows ) {
			const delivered = row.mail_to === 'buyer@example.com';
			const event = delivered ? 'sent' : 'bounced';
			const body = JSON.stringify( {
				event,
				email_id: row.api_id,
				timestamp: new Date().toISOString(),
				...( delivered ? { smtp_response: '250 2.0.0 OK' } : { reason: '550 mailbox unavailable' } ),
			} );
			const ts = Math.floor( Date.now() / 1000 );
			const signature = createHmac( 'sha256', WEBHOOK_SECRET ).update( `${ ts }.${ body }` ).digest( 'hex' );
			const response = await request.post( '/wp-json/euromail/v1/webhook', {
				headers: {
					'Content-Type': 'application/json',
					'X-Euromail-Signature': `t=${ ts },v1=${ signature }`,
					'X-Euromail-Event': event,
				},
				data: body,
			} );
			expect( response.status() ).toBe( 200 );
		}

		await page.reload();
		await expect( buyer ).toContainText( 'Delivered' );
		await expect( buyer ).toContainText( 'Inbox placement is not confirmed' );
		await expect( copy ).toContainText( 'Bounced' );
		await expect( copy ).toContainText( '550 mailbox unavailable' );
		await expect( copy ).toContainText( 'Verify the intended address before resending' );
		const logLink = await buyer.getByRole( 'link', { name: 'View log entry' } ).getAttribute( 'href' );
		expect( logLink ).toBeTruthy();
		await page.goto( logLink! );
		await expect( page.locator( 'table.form-table tr', { hasText: /^Order/ } ).getByRole( 'link' ) ).toHaveAttribute( 'href', fixture.url );
	} );
}
