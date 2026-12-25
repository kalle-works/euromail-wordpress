import { test, expect } from '@playwright/test';
import { login } from './helpers';

const MOCK_API_URL = 'http://localhost:8825';

test( 'the Send Test page delivers through the mock API with the expected payload', async ( { page, request } ) => {
	await login( page );

	await page.goto( '/wp-admin/admin.php?page=euromail' );
	await page.selectOption( '#euromail_backend', 'api' );
	await page.uncheck( '#euromail_force_from_enabled' );
	await page.fill( '#euromail_api_key', 'em_live_e2etest' );
	await page.click( 'input[name="euromail_settings_submit"]' );
	await page.waitForLoadState( 'networkidle' );

	await request.post( `${ MOCK_API_URL }/_reset` );

	await expect( page.getByRole( 'heading', { name: 'Check your first email' } ) ).toBeVisible();
	await expect( page.locator( '.wrap' ) ).toContainText( 'API key configured.' );
	await page.getByRole( 'link', { name: 'Send a test with saved settings' } ).click();
	await page.fill( '#euromail_test_to', 'recipient@example.com' );
	await page.click( 'input[name="euromail_send_test_submit"]' );

	await expect( page.locator( '.notice-success' ) ).toContainText( 'Test email sent. The sending service accepted the message. Delivery is not confirmed.' );

	const response = await request.get( `${ MOCK_API_URL }/_requests` );
	const { requests } = await response.json();

	expect( requests.length ).toBeGreaterThan( 0 );

	const last = requests[ requests.length - 1 ];

	expect( last.body.to ).toContain( 'recipient@example.com' );
	expect( last.body.subject ).toMatch( /^Euromail test email \[[a-f0-9]{8}-[a-f0-9]{4}\]$/ );
	expect( last.body.html_body ).toBeTruthy();
	expect( typeof last.body.idempotency_key ).toBe( 'string' );
	expect( last.headers.authorization ).toBe( 'Bearer em_live_e2etest' );
	const entry = page.locator( '.notice-success a' );
	await expect( entry ).toHaveAccessibleName( /^Log entry #\d+$/ );
	await entry.click();
	await expect( page.locator( '.euromail-delivery-guidance' ) ).toContainText( 'Use Refresh status to check this recipient' );
	await expect( page.locator( '.form-table' ) ).toContainText( last.body.subject );
	await expect( page.locator( '.form-table' ) ).toContainText( last.body.idempotency_key );
} );
