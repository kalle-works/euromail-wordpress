import { test, Page } from '@playwright/test';
import * as fs from 'fs';
import * as path from 'path';
import * as crypto from 'crypto';
import { execFileSync } from 'child_process';
import { login } from './helpers';

/**
 * Captures the five wordpress.org listing screenshots into .wordpress-org/,
 * deployed as SVN assets by release.yml (ASSETS_DIR). Not part of the test
 * suite — deliberately named so it doesn't match playwright.config.ts's
 * `*.spec.ts` testMatch glob, which is also why running it needs its own
 * config rather than the normal one:
 *
 *   npx playwright test --config=e2e/playwright.screenshots.config.ts
 */

const MOCK_API_URL = 'http://localhost:8825';
const WEBHOOK_URL = 'http://localhost:8888/wp-json/euromail/v1/webhook';
const WEBHOOK_SECRET = 'screenshot-capture-secret';
const OUTPUT_DIR = path.join( __dirname, '..', '.wordpress-org' );

function wp( ...args: string[] ): string {
	return execFileSync( 'npx', [ 'wp-env', 'run', 'cli', 'wp', '--', ...args ], {
		cwd: path.join( __dirname, '..' ),
		encoding: 'utf8',
		timeout: 180_000,
	} );
}

function sign( body: string, secret: string, timestamp = Math.floor( Date.now() / 1000 ) ): string {
	const signature = crypto.createHmac( 'sha256', secret ).update( `${ timestamp }.${ body }` ).digest( 'hex' );
	return `t=${ timestamp },v1=${ signature }`;
}

async function apiIdFor( page: Page, recipientHint: string ): Promise<string> {
	await page.goto( '/wp-admin/admin.php?page=euromail-log' );
	const row = page.locator( '.wp-list-table tbody tr', { hasText: recipientHint } );
	const href = await row.getByRole( 'link', { name: 'View' } ).getAttribute( 'href' );
	if ( ! href ) {
		throw new Error( `Could not find a log row for ${ recipientHint }` );
	}
	await page.goto( href );
	return page.locator( 'table.form-table tr', { hasText: 'API ID' } ).locator( 'td' ).innerText();
}

async function postWebhook( request: any, event: string, apiId: string ) {
	const body = JSON.stringify( { event, email_id: apiId, timestamp: new Date().toISOString(), smtp_response: '250 2.0.0 OK' } );
	const response = await request.post( WEBHOOK_URL, {
		headers: { 'Content-Type': 'application/json', 'X-Euromail-Signature': sign( body, WEBHOOK_SECRET ) },
		data: body,
	} );
	if ( response.status() !== 200 ) {
		throw new Error( `Webhook POST for "${ event }" failed with status ${ response.status() }` );
	}
}

test( 'capture wordpress.org listing screenshots', async ( { page, request } ) => {
	fs.mkdirSync( OUTPUT_DIR, { recursive: true } );
	await page.setViewportSize( { width: 1400, height: 900 } );

	// This dev wp-env database accumulates rows from every e2e run against
	// it; start from an empty log so the listing screenshots show only the
	// rows this script itself creates, not weeks of leftover test data.
	wp( 'eval', 'global $wpdb; $wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}euromail_log" );' );

	await login( page );
	await request.post( `${ MOCK_API_URL }/_reset` );

	// --- Screenshot 1: Settings, fully configured. ---
	await page.goto( '/wp-admin/admin.php?page=euromail' );
	await page.selectOption( '#euromail_backend', 'api' );
	await page.uncheck( '#euromail_force_from_enabled' );
	await page.fill( '#euromail_api_key', 'em_live_e2etest' );
	await page.check( '#euromail_fallback_enabled' );
	await page.check( 'input[name="euromail_queue_enabled"]' );
	await page.fill( '#euromail_webhook_secret', WEBHOOK_SECRET );
	await page.click( 'input[name="euromail_settings_submit"]' );
	await page.waitForLoadState( 'networkidle' );
	await page.waitForTimeout( 300 );
	await page.screenshot( { path: path.join( OUTPUT_DIR, 'screenshot-1.png' ), fullPage: true } );

	// --- Row 1: accepted by the receiving server, then opened. ---
	await page.goto( '/wp-admin/admin.php?page=euromail-test' );
	await page.fill( '#euromail_test_to', 'amelia@example.com' );
	await page.click( 'input[name="euromail_send_test_submit"]' );
	await page.waitForSelector( '.notice-success' );

	const apiId1 = await apiIdFor( page, 'amelia@example.com' );
	await postWebhook( request, 'sent', apiId1 );
	await postWebhook( request, 'opened', apiId1 );

	// --- Row 2: queued, via a simulated rate limit. ---
	await request.post( `${ MOCK_API_URL }/_mode`, { data: { status: 429 } } );
	await page.goto( '/wp-admin/admin.php?page=euromail-test' );
	await page.fill( '#euromail_test_to', 'ben@example.com' );
	await page.click( 'input[name="euromail_send_test_submit"]' );
	await page.waitForSelector( '.notice-warning' );
	await request.post( `${ MOCK_API_URL }/_mode`, { data: { status: 200 } } );

	// --- Row 3: a plain successful send. ---
	await page.goto( '/wp-admin/admin.php?page=euromail-test' );
	await page.fill( '#euromail_test_to', 'chidi@example.com' );
	await page.click( 'input[name="euromail_send_test_submit"]' );
	await page.waitForSelector( '.notice-success' );

	// --- Screenshot 2: Log list, mixed statuses (Sent / Queued / Opened). ---
	await page.goto( '/wp-admin/admin.php?page=euromail-log' );
	await page.waitForLoadState( 'networkidle' );
	await page.waitForTimeout( 300 );
	await page.screenshot( { path: path.join( OUTPUT_DIR, 'screenshot-2.png' ), fullPage: true } );

	// --- Screenshot 3: Log detail, events timeline (row 1 — has two webhook events). ---
	const row1 = page.locator( '.wp-list-table tbody tr', { hasText: 'amelia@example.com' } );
	const row1Href = await row1.getByRole( 'link', { name: 'View' } ).getAttribute( 'href' );
	if ( ! row1Href ) {
		throw new Error( 'Could not find the amelia@example.com log row.' );
	}
	await page.goto( row1Href );
	await page.waitForLoadState( 'networkidle' );
	await page.waitForTimeout( 300 );
	await page.screenshot( { path: path.join( OUTPUT_DIR, 'screenshot-3.png' ), fullPage: true } );

	// --- Screenshot 4: Send Test page, showing a successful send. ---
	await page.goto( '/wp-admin/admin.php?page=euromail-test' );
	await page.fill( '#euromail_test_to', 'dan@example.com' );
	await page.click( 'input[name="euromail_send_test_submit"]' );
	await page.waitForSelector( '.notice-success' );
	await page.waitForLoadState( 'networkidle' );
	await page.waitForTimeout( 300 ); // Let the post-reload layout fully settle before capturing.
	await page.screenshot( { path: path.join( OUTPUT_DIR, 'screenshot-4.png' ), fullPage: true } );

	// --- Screenshot 5: WooCommerce order diagnostics with synthetic data. ---
	// Keep the fixture in the mounted plugin tree so this remains reproducible
	// even when wp-env decorates or redirects WP-CLI output.
	let activatedWooCommerce = false;
	try {
		wp( 'plugin', 'is-installed', 'woocommerce' );
	} catch {
		wp( 'plugin', 'install', 'woocommerce', '--version=11.4.1' );
	}
	try {
		wp( 'plugin', 'is-active', 'woocommerce' );
	} catch {
		wp( 'plugin', 'activate', 'woocommerce' );
		activatedWooCommerce = true;
	}
	const fixtureFilename = `.woocommerce-screenshot-${ Date.now() }.json`;
	const fixturePath = path.join( __dirname, fixtureFilename );
	let fixture: { url: string; id: number } | null = null;
	try {
		wp( 'eval', `
		$order = wc_create_order();
		$order->set_billing_email( "aino@example.com" );
		$order->set_billing_first_name( "Aino" );
		$order->save();
		Euromail_Logger::create( array(
			'status' => 'delivered', 'backend' => 'api', 'api_id' => 'screenshot-delivered',
			'mail_to' => 'aino@example.com', 'subject' => 'Processing order',
			'order_id' => $order->get_id(), 'email_type' => 'customer_processing_order',
			'events' => wp_json_encode( array( array( 'type' => 'sent', 'smtp_response' => '250 2.0.0 OK' ) ) ),
		) );
		Euromail_Logger::create( array(
			'status' => 'bounced', 'backend' => 'api', 'api_id' => 'screenshot-bounced',
			'mail_to' => 'shop@example.com', 'subject' => 'New order',
			'order_id' => $order->get_id(), 'email_type' => 'new_order',
			'error' => '550 mailbox unavailable',
		) );
		file_put_contents( EUROMAIL_PLUGIN_DIR . 'e2e/${ fixtureFilename }', wp_json_encode( array( 'url' => $order->get_edit_order_url(), 'id' => $order->get_id() ) ) );
		` );
		fixture = JSON.parse( fs.readFileSync( fixturePath, 'utf8' ) );
	} finally {
		fs.rmSync( fixturePath, { force: true } );
	}
	if ( ! fixture ) {
		throw new Error( 'Could not create the WooCommerce screenshot fixture.' );
	}
	try {
		await page.goto( fixture.url );
		await page.waitForLoadState( 'networkidle' );
		await page.waitForTimeout( 300 );
		await page.screenshot( { path: path.join( OUTPUT_DIR, 'screenshot-5.png' ), fullPage: true } );
	} finally {
		wp( 'eval', `wc_get_order( ${ fixture.id } )->delete( true );` );
		if ( activatedWooCommerce ) {
			wp( 'plugin', 'deactivate', 'woocommerce' );
		}
	}

	// The "ben@example.com" row is left 'queued' with a real next_attempt_at
	// — left in place, the shared dev environment's own retry cron would
	// pick it up and fire an unexpected extra request against the mock API
	// the next time any other e2e spec runs (this bit a real run of
	// retry-queue.spec.ts while building this script). Leave the log empty
	// again, the same way it started.
	wp( 'eval', 'global $wpdb; $wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}euromail_log" );' );

	// eslint-disable-next-line no-console
	console.log( `Screenshots written to ${ OUTPUT_DIR }` );
} );
