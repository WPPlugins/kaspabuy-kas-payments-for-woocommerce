<?php
/**
 * Short, site-specific MySQL/MariaDB advisory locks.
 *
 * @package KaspaBuy
 */

defined( 'ABSPATH' ) || exit;

/**
 * Serialize address/settings changes and concurrent checks of the same order.
 */
final class KaspaBuy_Lock {

	/**
	 * A connection-scoped lock cannot expire halfway through a payment hook.
	 *
	 * @param string $scope Internal resource identifier.
	 * @param int    $wait     Maximum wait in seconds.
	 * @return string|false Lock name on success.
	 */
	public static function acquire( $scope, $wait = 0 ) {
		global $wpdb;
		$name = 'kaspabuy_' . substr( hash( 'sha256', DB_NAME . ':' . $wpdb->prefix . ':' . $scope ), 0, 48 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- GET_LOCK must run on the live database connection for every acquisition.
		$held = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, $wait ) );
		return '1' === (string) $held ? $name : false;
	}

	/**
	 * Release before sending any response (wp_die can exit without finally).
	 *
	 * @param string $name Lock name returned by acquire.
	 */
	public static function release( $name ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- RELEASE_LOCK must run on the connection that holds the lock.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
	}
}
