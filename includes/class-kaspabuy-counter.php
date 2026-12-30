<?php
/**
 * Concurrency-safe reservation of HD receive-address indexes.
 *
 * @package KaspaBuy
 */

defined( 'ABSPATH' ) || exit;

/** Reserve order addresses using the existing site-specific table. */
class KaspaBuy_Counter {

	/**
	 * Read the next index, including historical truncated keys.
	 *
	 * @param string $kpub    Account public key.
	 * @param int    $minimum Configured index floor.
	 * @return int
	 * @throws RuntimeException If the history query fails.
	 */
	public static function get_next_kno( $kpub, $minimum = 0 ) {
		global $wpdb;
		// Versions before 2.3.0 stored kpub in VARCHAR(90), which could truncate
		// an otherwise valid account key. Include those prefix rows during upgrade.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The custom address ledger must reflect the latest committed index on every allocation attempt.
		$last_kno = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MAX(kno) FROM {$wpdb->prefix}kaspa_addresses
				WHERE kpub = %s
				OR (
					CHAR_LENGTH(kpub) BETWEEN 80 AND 110
					AND CHAR_LENGTH(kpub) < CHAR_LENGTH(%s)
					AND kpub = LEFT(%s, CHAR_LENGTH(kpub))
				)",
				$kpub,
				$kpub,
				$kpub
			)
		);

		if ( $wpdb->last_error ) {
			throw new RuntimeException( 'Unable to read Kaspa address history.' );
		}

		$next = null === $last_kno ? 0 : ( (int) $last_kno + 1 );
		return max( (int) $minimum, $next );
	}

	/**
	 * Find an existing reservation for a checkout retry.
	 *
	 * @param string $kpub     Account public key.
	 * @param int    $order_id WooCommerce order ID.
	 * @return array|null
	 * @throws RuntimeException If the order reservation cannot be read.
	 */
	public static function get_for_order( $kpub, $order_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Retries must see reservations committed by other checkout workers, including after a duplicate insert.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT address, kno FROM {$wpdb->prefix}kaspa_addresses
				WHERE order_id = %d
				AND (
					kpub = %s
					OR (
						CHAR_LENGTH(kpub) BETWEEN 80 AND 110
						AND CHAR_LENGTH(kpub) < CHAR_LENGTH(%s)
						AND kpub = LEFT(%s, CHAR_LENGTH(kpub))
					)
				)
				ORDER BY id ASC LIMIT 1",
				$order_id,
				$kpub,
				$kpub,
				$kpub
			),
			ARRAY_A
		);

		if ( $wpdb->last_error ) {
			throw new RuntimeException( 'Unable to read the Kaspa reservation.' );
		}

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Reserve an address. A unique database key resolves concurrent checkouts.
	 *
	 * @param string $kpub     Account public key.
	 * @param int    $minimum  Configured index floor.
	 * @param int    $order_id WooCommerce order ID.
	 * @return array
	 * @throws RuntimeException If history is unavailable or no address can be reserved.
	 */
	public static function reserve_address( $kpub, $minimum, $order_id ) {
		if ( KaspaBuy_Install::TABLE_VERSION !== get_option( 'kaspa_db_version' ) || $order_id < 1 ) {
			throw new RuntimeException( 'Address history not ready.' );
		}

		$existing = self::get_for_order( $kpub, $order_id );
		if ( $existing ) {
			return $existing;
		}

		for ( $attempt = 0; $attempt < 20; ++$attempt ) {
			$kno     = self::get_next_kno( $kpub, $minimum );
			$address = KaspaBuy_HD_Deriver::derive_receive_address( $kpub, $kno );

			if ( self::record_usage( $kpub, $address, $kno, $order_id ) ) {
				return array(
					'address' => $address,
					'kno'     => $kno,
				);
			}

			$existing = self::get_for_order( $kpub, $order_id );
			if ( $existing ) {
				return $existing;
			}
		}

		throw new RuntimeException( 'Unable to reserve a unique Kaspa receive address.' );
	}

	/**
	 * Insert a reservation without replacing any historical row.
	 *
	 * @param string $kpub     Account public key.
	 * @param string $address  Receive address.
	 * @param int    $kno      Address index.
	 * @param int    $order_id WooCommerce order ID.
	 * @return bool
	 */
	public static function record_usage( $kpub, $address, $kno, $order_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Only an insert against the custom ledger can enforce both unique keys atomically.
		return false !== $wpdb->insert(
			$wpdb->prefix . 'kaspa_addresses',
			array(
				'kpub'     => $kpub,
				'address'  => $address,
				'kno'      => $kno,
				'order_id' => $order_id,
				'used_at'  => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%d', '%d', '%s' )
		);
	}
}
