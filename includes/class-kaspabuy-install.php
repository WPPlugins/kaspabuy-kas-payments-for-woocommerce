<?php
/**
 * Address history installation.
 *
 * @package KaspaBuy
 */

defined( 'ABSPATH' ) || exit;

/** Install and check the existing address history schema. */
class KaspaBuy_Install {
	const TABLE_VERSION = '1.3';

	/** Upgrade the table on an authorized administrative request. */
	public static function maybe_install() {
		if ( ! wp_doing_ajax() && current_user_can( 'activate_plugins' ) && self::TABLE_VERSION !== get_option( 'kaspa_db_version' ) ) {
			self::install();
		}
	}

	/** Preserve existing rows and check both uniqueness constraints. */
	public static function install() {
		global $wpdb;

		$table_name      = $wpdb->prefix . 'kaspa_addresses';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			kpub VARCHAR(120) NOT NULL,
			address VARCHAR(100) NOT NULL,
			kno INT NOT NULL DEFAULT 0,
			order_id BIGINT UNSIGNED NOT NULL,
			used_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY kpub_kno (kpub,kno),
			UNIQUE KEY address_unique (address),
			KEY order_id (order_id)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
		// Do not mark a failed or partial upgrade as ready for new payments.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify actual unique keys immediately after dbDelta, before marking the custom schema ready.
		$indexes = $wpdb->get_results( "SHOW INDEX FROM {$wpdb->prefix}kaspa_addresses WHERE Non_unique = 0", ARRAY_A );
		$unique  = array();
		foreach ( (array) $indexes as $index ) {
			$unique[ $index['Key_name'] ][ (int) $index['Seq_in_index'] ] = $index['Column_name'];
		}
		if ( array(
			1 => 'kpub',
			2 => 'kno',
		) !== ( $unique['kpub_kno'] ?? null ) || array( 1 => 'address' ) !== ( $unique['address_unique'] ?? null ) ) {
			wp_die( esc_html__( 'KaspaBuy could not verify the address history indexes. Please check the database before accepting payments.', 'kaspabuy-kas-payments-for-woocommerce' ) );
		}

		update_option( 'kaspa_db_version', self::TABLE_VERSION );
	}
}
