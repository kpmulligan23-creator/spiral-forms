<?php
defined( 'ABSPATH' ) || exit;

/**
 * Database setup and upgrades.
 */
class Spiral_Forms_Install {

	const DB_VERSION = '4';

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'spiral_forms_entries';
	}

	public static function activate() {
		self::create_tables();
		update_option( 'spiral_forms_db_version', self::DB_VERSION );
		if ( ! wp_next_scheduled( 'spiral_forms_daily' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'spiral_forms_daily' );
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( 'spiral_forms_daily' );
	}

	public static function maybe_upgrade() {
		if ( get_option( 'spiral_forms_db_version' ) !== self::DB_VERSION ) {
			self::activate();
		}
		self::merge_new_keywords();
	}

	/**
	 * Sites that saved their own spam word list don't see new defaults (the saved list wins).
	 * Add each new batch of default phrases to a saved list once, skipping ones already there.
	 * A site still on the defaults has nothing saved and gets the full new list automatically.
	 */
	public static function merge_new_keywords() {
		$added = Spiral_Forms_Spam::ADDED_KEYWORDS;
		$rev   = (int) get_option( 'spiral_forms_keywords_rev', 0 );
		$max   = max( array_keys( $added ) );
		if ( $rev >= $max ) {
			return;
		}

		$saved = get_option( Spiral_Forms_Settings::OPTION, array() );
		if ( is_array( $saved ) && isset( $saved['filter_keywords'] ) ) {
			$lines = preg_split( '/\r\n|\r|\n/', (string) $saved['filter_keywords'] );
			$lines = array_values( array_filter( array_map( 'trim', $lines ), 'strlen' ) );
			$have  = array_map( 'strtolower', $lines );
			foreach ( $added as $r => $batch ) {
				if ( $r <= $rev ) {
					continue;
				}
				foreach ( explode( "\n", $batch ) as $phrase ) {
					if ( '' !== $phrase && ! in_array( strtolower( $phrase ), $have, true ) ) {
						$lines[] = $phrase;
						$have[]  = strtolower( $phrase );
					}
				}
			}
			$saved['filter_keywords'] = implode( "\n", $lines );
			update_option( Spiral_Forms_Settings::OPTION, $saved );
		}
		update_option( 'spiral_forms_keywords_rev', $max );
	}

	private static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				form_id bigint(20) unsigned NOT NULL,
				fields longtext NOT NULL,
				is_read tinyint(1) NOT NULL DEFAULT 0,
				status varchar(20) NOT NULL DEFAULT '',
				spam_reason varchar(191) NOT NULL DEFAULT '',
				meta longtext NULL,
				ip varchar(100) NOT NULL DEFAULT '',
				user_agent varchar(255) NOT NULL DEFAULT '',
				page_url varchar(2048) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY form_id (form_id),
				KEY status (status),
				KEY created_at (created_at)
			) {$charset};"
		);
	}
}
