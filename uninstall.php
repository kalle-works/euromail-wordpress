<?php
/**
 * Uninstall routine.
 *
 * Only removes data when the site owner opted in via the "Delete data on
 * uninstall" setting.
 *
 * @package Euromail
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! get_option( 'euromail_delete_data_on_uninstall' ) ) {
	return;
}

global $wpdb;

$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'euromail_log' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

$euromail_options = array(
	'euromail_db_version',
	'euromail_backend',
	'euromail_api_key',
	'euromail_api_base_url',
	'euromail_force_from_enabled',
	'euromail_force_from_email',
	'euromail_force_from_name',
	'euromail_transactional_default',
	'euromail_tracking_default',
	'euromail_fallback_enabled',
	'euromail_log_retention_days',
	'euromail_queue_enabled',
	'euromail_webhook_secret',
	'euromail_webhook_last_received',
	'euromail_store_body',
	'euromail_delete_data_on_uninstall',
	'euromail_smtp_host',
	'euromail_smtp_port',
	'euromail_smtp_encryption',
	'euromail_smtp_auth',
	'euromail_smtp_username',
	'euromail_smtp_password',
);

foreach ( $euromail_options as $euromail_option ) {
	delete_option( $euromail_option );
}

delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . 'euromail_failures_seen', '', true );
