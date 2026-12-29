import { test, expect } from '@playwright/test';
import { login } from './helpers';

const MOCK_API_URL = 'http://localhost:8825';

for ( const { key, canSend } of [
	{ key: 'em_live_sendonly', canSend: true },
	{ key: 'em_live_readonly', canSend: false },
] ) {
	test( `a scoped key (${ canSend ? 'send-only' : 'read-only' }) verifies without claiming it can send`, async ( { page, request } ) => {
		await login( page );
		await page.goto( '/wp-admin/admin.php?page=euromail' );
		await page.selectOption( '#euromail_backend', 'api' );
		await page.uncheck( '#euromail_force_from_enabled' );
		await page.fill( '#euromail_api_key', key );
		await request.post( `${ MOCK_API_URL }/_reset` );
		await page.click( '#euromail-verify-key' );
		await expect( page.locator( '#euromail-verify-result' ) ).toHaveText( 'The key is valid and has limited permissions. Save it, then send a test email to check that it can send.', { timeout: 10000 } );

		await page.click( 'input[name="euromail_settings_submit"]' );
		await page.waitForLoadState( 'networkidle' );

		// Check the real Site Health AJAX response, including the SDK's parsing
		// of the API's 403 permission_error, and the next step it recommends.
		const healthResponse = page.waitForResponse( ( response ) => {
			const data = new URLSearchParams( response.request().postData() || '' );
			return response.url().includes( 'admin-ajax.php' ) && data.get( 'action' ) === 'health-check-euromail-can-send';
		}, { timeout: 45000 } );
		await page.goto( '/wp-admin/site-health.php' );
		const health = await ( await healthResponse ).json();
		expect( health.success ).toBe( true );
		expect( health.data ).toMatchObject( {
			status: 'good',
			label: 'Euromail recognizes the API key',
		} );
		expect( health.data.description ).toContain( 'cannot tell whether they include sending' );
		expect( health.data.actions ).toContain( 'page=euromail-test' );
		await page.goto( '/wp-admin/admin.php?page=euromail-test' );
		await page.check( 'input[name="euromail_test_backend"][value="api"]' );
		const to = `scoped-${ canSend ? 'send' : 'read' }@example.com`;
		await page.fill( '#euromail_test_to', to );
		await page.click( 'input[name="euromail_send_test_submit"]' );
		if ( canSend ) {
			await expect( page.locator( '.notice-success' ) ).toContainText( 'The sending service accepted the message. Delivery is not confirmed.' );
		} else {
			await expect( page.locator( '.notice-error' ) ).toContainText( 'Missing required scope: emails:send' );
		}

		const { requests } = await ( await request.get( `${ MOCK_API_URL }/_requests` ) ).json();
		// Previous specs can leave retries in the shared test site's queue.
		// Count only this test's send attempt.
		const attempts = requests.filter( ( entry: { body: { to: string[] } } ) => entry.body.to?.includes( to ) );
		expect( attempts ).toHaveLength( 1 );
		expect( attempts[0].headers.authorization ).toBe( `Bearer ${ key }` );
	} );
}
