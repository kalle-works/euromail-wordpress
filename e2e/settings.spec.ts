import { test, expect } from '@playwright/test';
import { login } from './helpers';

test.describe( 'Euromail settings page', () => {
	test.beforeEach( async ( { page } ) => {
		await login( page );
	} );

	test( 'a valid API key verifies successfully', async ( { page } ) => {
		await page.goto( '/wp-admin/admin.php?page=euromail' );
		await page.selectOption( '#euromail_backend', 'api' );

		await page.fill( '#euromail_api_key', 'em_live_e2etest' );
		await page.click( 'input[name="euromail_settings_submit"]' );
		await page.waitForLoadState( 'networkidle' );

		await page.click( '#euromail-verify-key' );
		await expect( page.locator( '#euromail-verify-result' ) ).toHaveText( 'Connection verified.', { timeout: 10000 } );
	} );

	test( 'an invalid API key fails verification', async ( { page } ) => {
		await page.goto( '/wp-admin/admin.php?page=euromail' );
		await page.selectOption( '#euromail_backend', 'api' );

		await page.fill( '#euromail_api_key', 'em_live_wrongkey' );
		await page.click( 'input[name="euromail_settings_submit"]' );
		await page.waitForLoadState( 'networkidle' );

		await page.click( '#euromail-verify-key' );
		await expect( page.locator( '#euromail-verify-result' ) ).toHaveText( 'Invalid API key', { timeout: 10000 } );
	} );

	test( 'editing the API key clears the previous result, including late replies', async ( { page } ) => {
		await page.goto( '/wp-admin/admin.php?page=euromail' );
		await page.selectOption( '#euromail_backend', 'api' );
		const key = page.locator( '#euromail_api_key' );
		const verify = page.locator( '#euromail-verify-key' );
		const result = page.locator( '#euromail-verify-result' );

		await key.fill( 'em_live_e2etest' );
		await verify.click();
		await expect( result ).toHaveText( 'Connection verified.' );
		await key.fill( 'em_live_wrongkey' );
		await expect( result ).toBeEmpty();

		// Hold the mock-backed response until the user replaces the rejected key.
		await page.route( '**/admin-ajax.php', async ( route ) => {
			const data = new URLSearchParams( route.request().postData() || '' );
			if ( data.get( 'action' ) !== 'euromail_verify_key' ) {
				return route.continue();
			}
			const response = await route.fetch();
			await key.fill( 'em_live_e2etest' );
			await route.fulfill( { response } );
		} );
		await verify.click();
		await expect( key ).toHaveValue( 'em_live_e2etest' );
		await expect( verify ).toBeEnabled();
		await expect( result ).toBeEmpty();

		await page.unroute( '**/admin-ajax.php' );
		await verify.click();
		await expect( result ).toHaveText( 'Connection verified.' );
	} );

	test( 'typing a new valid key and clicking Verify without saving verifies the typed key', async ( { page } ) => {
		await page.goto( '/wp-admin/admin.php?page=euromail' );
		await page.selectOption( '#euromail_backend', 'api' );

		// Establish a known "saved" state that is deliberately wrong, so a
		// successful verification below can only be explained by the typed
		// value being used, not the saved one.
		await page.fill( '#euromail_api_key', 'em_live_wrongkey' );
		await page.click( 'input[name="euromail_settings_submit"]' );
		await page.waitForLoadState( 'networkidle' );

		// Type a valid key WITHOUT saving, and verify.
		await page.fill( '#euromail_api_key', 'em_live_e2etest' );
		await page.click( '#euromail-verify-key' );

		await expect( page.locator( '#euromail-verify-result' ) ).toHaveText( 'Connection verified.', { timeout: 10000 } );

		// Reload and confirm the saved key is still the wrong one: verifying
		// must never have saved the typed value.
		await page.reload();
		await expect( page.locator( '#euromail_api_key' ) ).toHaveValue( '' );
		await page.click( '#euromail-verify-key' );
		await expect( page.locator( '#euromail-verify-result' ) ).toHaveText( 'Invalid API key', { timeout: 10000 } );
	} );
} );
