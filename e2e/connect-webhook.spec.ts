import { test, expect } from '@playwright/test';
import { login } from './helpers';

const MOCK_API_URL = 'http://localhost:8825';

test( 'one click connects delivery updates and a signed test confirms it', async ( { page, request } ) => {
	await request.post( `${ MOCK_API_URL }/_reset` );
	await login( page );
	await page.goto( '/wp-admin/admin.php?page=euromail' );
	await page.selectOption( '#euromail_backend', 'api' );
	await page.fill( '#euromail_api_key', 'em_live_e2etest' );
	await page.click( 'input[name="euromail_settings_submit"]' );

	// Twice: connecting again replaces this site's webhook.
	for ( let attempt = 0; attempt < 2; attempt++ ) {
		await page.click( 'button[name="euromail_connect_webhook"]' );
		await expect( page.locator( '.notice-success, .updated' ).first() ).toContainText( 'Webhook created.' );
	}

	await expect( async () => {
		await page.goto( '/wp-admin/admin.php?page=euromail' );
		await expect( page.locator( '#euromail-delivery-updates' ) ).toContainText( 'Working. The latest signed update arrived', { timeout: 1_000 } );
	} ).toPass( { timeout: 15_000 } );

	const { data } = await ( await request.get( `${ MOCK_API_URL }/v1/webhooks` ) ).json();
	expect( data ).toHaveLength( 1 );
	expect( data[ 0 ].url ).toBe( await page.locator( '#euromail-webhook-url' ).innerText() );
} );
