<?php
/**
 * Checks an API key against the service without sending anything.
 *
 * @package Euromail
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reading the account needs a key with full access. A scoped key can receive
 * HTTP 403 with INSUFFICIENT_SCOPE, an answer the service gives only after
 * recognising the key. It does not establish whether the key can send.
 */
class Euromail_Key_Check {

	const FULL    = 'full';
	const LIMITED = 'limited';

	/**
	 * @param object $client SDK client built with the key to check.
	 * @return string self::FULL or self::LIMITED.
	 * @throws Throwable When the service refuses the key or cannot be reached.
	 */
	public static function access( $client ) {
		try {
			$client->account->get();
		} catch ( EuroMail\Exceptions\AuthenticationException $e ) {
			if ( 403 === $e->getStatusCode() && 'INSUFFICIENT_SCOPE' === $e->getErrorCode() ) {
				return self::LIMITED;
			}
			throw $e;
		}

		return self::FULL;
	}
}
