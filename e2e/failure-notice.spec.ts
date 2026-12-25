import { test, expect } from '@playwright/test';
import { login } from './helpers';

const MOCK_API_URL = 'http://localhost:8825';

test( 'the Dashboard reports a failed email until the administrator opens the log', async ( { page, request } ) => {
	await request.post( `${ MOCK_API_URL }/_reset` );
	await login( page );
	await page.goto( '/wp-admin/admin.php?page=euromail' );
	await page.selectOption( '#euromail_backend', 'api' );
	await page.uncheck( '#euromail_fallback_enabled' );
	await page.uncheck( 'input[name="euromail_queue_enabled"]' );
	await page.fill( '#euromail_api_key', 'em_live_e2etest' );
	await page.click( 'input[name="euromail_settings_submit"]' );
	await page.goto( '/wp-admin/admin.php?page=euromail-log' );

	await request.post( `${ MOCK_API_URL }/_mode`, { data: { status: 429 } } );
	await page.goto( '/wp-admin/admin.php?page=euromail-test' );
	await page.waitForTimeout( 1_100 ); // The log has one-second precision.
	await page.click( 'input[name="euromail_send_test_submit"]' );
	await request.post( `${ MOCK_API_URL }/_mode`, { data: { status: 200 } } );

	const notice = page.locator( '.euromail-failures' );
	await page.goto( '/wp-admin/' );
	await expect( notice ).toContainText( '1 email from this site needs attention.' );
	await expect( page.locator( '#toplevel_page_euromail .awaiting-mod' ).first() ).toContainText( '1' );

	await notice.getByRole( 'link', { name: 'See what happened' } ).click();
	await expect( page.locator( '.wp-list-table tbody tr' ).first() ).toContainText( 'Too many requests' );

	await page.goto( '/wp-admin/' );
	await expect( notice ).toHaveCount( 0 );
	await expect( page.locator( '#toplevel_page_euromail .awaiting-mod' ) ).toHaveCount( 0 );
} );
