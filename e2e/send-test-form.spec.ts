import { test, expect } from '@playwright/test';
import { login } from './helpers';

test( 'choose a configured test method by keyboard on a narrow screen', async ( { page, request } ) => {
	await login( page );
	await page.goto( '/wp-admin/admin.php?page=euromail' );
	await expect( page.locator( '#euromail-send-test-css' ) ).toHaveCount( 0 );
	await page.selectOption( '#euromail_backend', 'api' );
	await page.fill( '#euromail_api_key', 'em_live_e2etest' );
	await page.fill( '#euromail_smtp_host', '' );
	await page.uncheck( '#euromail_force_from_enabled' );
	await page.click( 'input[name="euromail_settings_submit"]' );
	await page.waitForLoadState( 'networkidle' );

	await request.post( 'http://localhost:8825/_reset' );
	await page.setViewportSize( { width: 360, height: 800 } );
	await page.goto( '/wp-admin/admin.php?page=euromail-test' );
	await expect( page.locator( '#euromail-send-test-css' ) ).toHaveCount( 1 );
	const form = page.locator( 'form.euromail-test' );
	await expect( form ).toHaveCSS( 'max-width', '640px' );
	expect( await form.evaluate( el => el.scrollWidth <= el.clientWidth && el.getBoundingClientRect().right <= window.innerWidth ) ).toBe( true );

	const to = 'test-form@example.com';
	await page.getByLabel( 'Recipient email' ).fill( to );
	const format = page.getByRole( 'group', { name: 'Format' } );
	const method = page.getByRole( 'group', { name: 'Sending method' } );
	await expect( method.getByRole( 'radio', { name: /^SMTP only/ } ) ).toBeDisabled();
	await expect( method.getByRole( 'radio', { name: /^Site default/ } ) ).toBeChecked();
	await format.getByRole( 'radio', { name: 'HTML' } ).press( 'ArrowRight' );
	await expect( format.getByRole( 'radio', { name: 'Plain text' } ) ).toBeChecked();
	await method.getByRole( 'radio', { name: /^Site default/ } ).press( 'ArrowRight' );
	await expect( method.getByRole( 'radio', { name: /^EuroMail API only/ } ) ).toBeChecked();
	await page.getByRole( 'button', { name: 'Send test email' } ).click();
	await expect( page.locator( '.notice-success' ) ).toContainText( 'Delivery is not confirmed.' );
	const { requests } = await ( await request.get( 'http://localhost:8825/_requests' ) ).json();
	const matching = requests.filter( ( entry: { body: { to: string[] } } ) => entry.body.to?.includes( to ) );
	expect( matching ).toHaveLength( 1 );
	expect( matching[ 0 ].body.text_body ).toBeTruthy();
	expect( matching[ 0 ].body.html_body ).toBeFalsy();
} );
